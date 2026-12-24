<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\TemplateMode;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Templates\DriftAnalyzer;
use Phoenixpev\Anagnosis\Templates\ImpactSimulator;
use Phoenixpev\Anagnosis\Templates\TemplateInheritanceResolver;

/**
 * Dry-run template impact simulation and override-rate drift/heatmap analysis.
 */
final class SimulateTemplateAction
{
    public function __construct(
        private readonly TemplateStore $templateStore,
        private readonly ImpactSimulator $impactSimulator = new ImpactSimulator,
        private readonly DriftAnalyzer $driftAnalyzer = new DriftAnalyzer,
        private readonly TemplateInheritanceResolver $inheritanceResolver = new TemplateInheritanceResolver,
    ) {}

    /**
     * @param  list<OcrResult|array<string, mixed>>  $snapshots
     * @param  array<string, mixed>|null  $candidateOverride
     * @return array<string, mixed>
     */
    public function simulate(
        string $idOrSlug,
        array $snapshots,
        ?array $candidateOverride = null,
        ?Authenticatable $user = null,
    ): array {
        $owner = $this->resolveOwner($user);
        if ($user !== null && $owner === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $baseline = $this->templateStore->find($idOrSlug, $owner);
        if ($baseline === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.template_not_found'),
                errorCode: 'template_not_found',
                httpStatus: 404,
            );
        }

        $activeTemplates = $this->templateStore->activeFor($owner);

        try {
            $resolvedBaseline = $this->inheritanceResolver->resolve(
                template: $baseline,
                templates: $activeTemplates,
                loader: fn (string $id): ?OcrTemplateData => $this->templateStore->find($id, $owner),
                evaluateConditions: false,
            );
        } catch (InvalidArgumentException $e) {
            throw new OcrException(
                message: $e->getMessage(),
                errorCode: 'template_inheritance_error',
                httpStatus: 422,
                previous: $e,
            );
        }

        $candidate = $candidateOverride !== null
            ? $this->applyCandidateOverride($resolvedBaseline, $candidateOverride)
            : $resolvedBaseline;

        return $this->impactSimulator->simulate(
            candidate: $candidate,
            snapshots: $snapshots,
            baseline: $candidateOverride !== null ? $resolvedBaseline : null,
        );
    }

    /**
     * @param  list<array{
     *     zone_id?: string,
     *     field_key?: string,
     *     page?: int,
     *     overridden?: bool,
     *     original_bbox?: array{x: float|int, y: float|int, w: float|int, h: float|int}|null,
     *     corrected_bbox?: array{x: float|int, y: float|int, w: float|int, h: float|int}|null
     * }>  $overrideRecords
     * @return array<string, mixed>
     */
    public function drift(
        string $idOrSlug,
        array $overrideRecords = [],
        bool $dispatchEvent = false,
        ?Authenticatable $user = null,
    ): array {
        $owner = $this->resolveOwner($user);
        if ($user !== null && $owner === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $template = $this->templateStore->find($idOrSlug, $owner);
        if ($template === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.template_not_found'),
                errorCode: 'template_not_found',
                httpStatus: 404,
            );
        }

        $analysis = $this->driftAnalyzer->analyze($template, $overrideRecords, $dispatchEvent);
        $analysis['match_count'] = $template->matchCount;
        $analysis['stored_manual_override_rate'] = $template->manualOverrideRate;

        return $analysis;
    }

    /**
     * @param  array<string, mixed>  $override
     */
    private function applyCandidateOverride(OcrTemplateData $baseline, array $override): OcrTemplateData
    {
        $definition = is_array($override['definition'] ?? null)
            ? $this->stringKeyedArray($override['definition'])
            : $baseline->definition;

        $profileValue = is_string($override['ocr_profile'] ?? null)
            ? $override['ocr_profile']
            : $baseline->ocrProfile->value;
        $modeValue = is_string($override['mode'] ?? null)
            ? $override['mode']
            : $baseline->mode->value;

        return new OcrTemplateData(
            id: $baseline->id,
            slug: $baseline->slug,
            name: is_string($override['name'] ?? null) && trim($override['name']) !== '' ? trim($override['name']) : $baseline->name,
            description: is_string($override['description'] ?? null) ? $override['description'] : $baseline->description,
            parentTemplateId: $baseline->parentTemplateId,
            targetKey: is_string($override['target_key'] ?? null) ? $override['target_key'] : $baseline->targetKey,
            ocrProfile: OcrProfile::tryFrom($profileValue) ?? $baseline->ocrProfile,
            mode: TemplateMode::tryFrom($modeValue) ?? $baseline->mode,
            schemaVersion: $baseline->schemaVersion,
            version: $baseline->version + 1,
            definition: $definition,
            filenamePattern: is_string($override['filename_pattern'] ?? null) ? $override['filename_pattern'] : $baseline->filenamePattern,
            autoTags: $baseline->autoTags,
            autoApproveConfig: $baseline->autoApproveConfig,
            isActive: $baseline->isActive,
            matchCount: $baseline->matchCount,
            manualOverrideRate: $baseline->manualOverrideRate,
            ownerScopeKey: $baseline->ownerScopeKey,
            ownerType: $baseline->ownerType,
            ownerId: $baseline->ownerId,
        );
    }

    private function resolveOwner(?Authenticatable $user): ?Model
    {
        if ($user === null) {
            return null;
        }

        $resolver = config('ocr.templates.owner_resolver');
        if ((bool) config('ocr.templates.multi_tenant', false) && is_callable($resolver)) {
            $resolved = $resolver($user);

            return $resolved instanceof Model ? $resolved : null;
        }

        return $user instanceof Model ? $user : null;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
