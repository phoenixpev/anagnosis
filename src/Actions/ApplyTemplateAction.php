<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWarning;
use Phoenixpev\Anagnosis\Data\TemplateMatchResult;
use Phoenixpev\Anagnosis\Enums\TemplateMode;
use Phoenixpev\Anagnosis\Events\OcrTemplateApplied;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Templates\FallbackChainExtractor;
use Phoenixpev\Anagnosis\Templates\FilenamePatternFormatter;
use Phoenixpev\Anagnosis\Templates\PerPageSplitter;
use Phoenixpev\Anagnosis\Templates\TemplateInheritanceResolver;
use Phoenixpev\Anagnosis\Templates\TemplateMatcher;

/**
 * Explicitly applies or re-applies a template (by ID or slug) to an existing scan,
 * resolving inheritance chains, fallback extraction chains, per-page splits, and smart filenames.
 */
final class ApplyTemplateAction
{
    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
        private readonly TemplateStore $templateStore,
        private readonly TemplateMatcher $templateMatcher = new TemplateMatcher,
        private readonly TemplateInheritanceResolver $inheritanceResolver = new TemplateInheritanceResolver,
        private readonly FallbackChainExtractor $fallbackExtractor = new FallbackChainExtractor,
        private readonly PerPageSplitter $perPageSplitter = new PerPageSplitter,
        private readonly FilenamePatternFormatter $filenameFormatter = new FilenamePatternFormatter,
        private readonly ?GetScanAction $getScanAction = null,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function execute(
        string $scanId,
        string $templateIdOrSlug,
        ?Authenticatable $user = null,
        array $context = [],
    ): array {
        $owner = $this->resolveOwner($user);
        if ($user !== null && $owner === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $meta = $this->workspaceStore->getMeta($scanId);
        $result = $this->workspaceStore->getResult($scanId);
        if ($meta === null || $result === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $template = $this->templateStore->find($templateIdOrSlug, $owner);
        if ($template === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.template_not_found'),
                errorCode: 'template_not_found',
                httpStatus: 404,
            );
        }

        $activeTemplates = $this->templateStore->activeFor($owner);

        try {
            $resolvedTemplate = $this->inheritanceResolver->resolve(
                template: $template,
                templates: $activeTemplates,
                loader: fn (string $id): ?OcrTemplateData => $this->templateStore->find($id, $owner),
                context: $context,
                result: $result,
                evaluateConditions: true,
            );
        } catch (InvalidArgumentException $e) {
            throw new OcrException(
                message: $e->getMessage(),
                errorCode: 'template_inheritance_error',
                httpStatus: 422,
                previous: $e,
            );
        }

        $splitOutcome = $this->perPageSplitter->split($result, $resolvedTemplate);
        $shift = $this->templateMatcher->shiftForTemplate($result, $resolvedTemplate);

        $fields = [];
        $confidences = [];
        $extractionResults = [];
        /** @var list<OcrWarning> $warnings */
        $warnings = [];

        if ($resolvedTemplate->mode !== TemplateMode::ClassificationOnly) {
            $extracted = $this->fallbackExtractor->extractAll($result, $resolvedTemplate, $shift);
            $fields = $extracted['fields'];
            $confidences = $extracted['confidences'];
            $extractionResults = $this->serializeExtractionResults($extracted['results']);
            $warnings = $extracted['warnings'];
        }

        $matchResult = new TemplateMatchResult(
            decision: 'manual',
            appliedTemplateId: $resolvedTemplate->id ?? $resolvedTemplate->slug,
            appliedTemplateName: $resolvedTemplate->name,
            score: 1.0,
            shift: $shift,
        );

        $updatedResult = $result->withTemplateMatch($matchResult, $fields);
        if ($warnings !== []) {
            $updatedResult = $updatedResult->withWarnings([...$updatedResult->warnings, ...$warnings]);
        }

        $originalFilename = is_string($meta['originalFilename'] ?? null) ? $meta['originalFilename'] : 'document';
        $originalExt = pathinfo($originalFilename, PATHINFO_EXTENSION);
        $suggestedFilename = null;

        if ($resolvedTemplate->filenamePattern !== null && trim($resolvedTemplate->filenamePattern) !== '') {
            $suggestedFilename = $this->filenameFormatter->format(
                pattern: $resolvedTemplate->filenamePattern,
                fields: $fields,
                slug: $resolvedTemplate->slug,
                extension: $originalExt !== '' ? $originalExt : null,
            );
        }

        $segmentsMeta = array_map(
            static fn (array $segment): array => [
                'index' => $segment['index'],
                'start_page' => $segment['start_page'],
                'end_page' => $segment['end_page'],
                'original_pages' => $segment['original_pages'],
                'trigger' => $segment['trigger'],
            ],
            $splitOutcome['segments'],
        );

        $meta['templateProvenance'] = $extractionResults;
        $meta['suggestedFilename'] = $suggestedFilename;
        $meta['classification'] = $splitOutcome['classification'];
        $meta['segments'] = $segmentsMeta;

        $this->workspaceStore->putScan($scanId, $meta, $updatedResult);

        OcrTemplateApplied::dispatch(
            $scanId,
            $resolvedTemplate->id ?? $resolvedTemplate->slug,
            $resolvedTemplate->version,
            'manual',
            $fields,
            $this->resolveUserId($user),
        );

        $scanPayload = ($this->getScanAction ?? new GetScanAction($this->workspaceStore))->execute($scanId, $meta);

        return [
            ...$scanPayload,
            'result' => $updatedResult->toArray(),
            'template' => $resolvedTemplate->toArray(),
            'match' => $matchResult->toArray(),
            'mode' => $splitOutcome['mode'],
            'extracted_fields' => $fields,
            'field_confidences' => $confidences,
            'extraction_results' => $extractionResults,
            'segments' => $segmentsMeta,
            'dropped_blank_pages' => $splitOutcome['dropped_blank_pages'],
            'classification' => $splitOutcome['classification'],
            'suggested_filename' => $suggestedFilename,
            'warnings' => array_map(static fn (OcrWarning $w): array => $w->toArray(), $warnings),
        ];
    }

    /**
     * @param  array<string, array{
     *     field_key: string,
     *     zone_id: string,
     *     value: mixed,
     *     raw_text: string,
     *     confidence: ?float,
     *     page: int,
     *     bbox: ?array{x: float, y: float, w: float, h: float},
     *     winning_strategy: ?string,
     *     winning_step: ?int,
     *     attempts: list<array{step: int, strategy: string, matched: bool, confidence: ?float, reason: ?string}>,
     *     warnings: list<OcrWarning>
     * }>  $results
     * @return array<string, array<string, mixed>>
     */
    private function serializeExtractionResults(array $results): array
    {
        $serialized = [];

        foreach ($results as $key => $entry) {
            $serialized[$key] = [
                'field_key' => $entry['field_key'],
                'zone_id' => $entry['zone_id'],
                'value' => $entry['value'],
                'raw_text' => $entry['raw_text'],
                'confidence' => $entry['confidence'],
                'page' => $entry['page'],
                'bbox' => $entry['bbox'],
                'winning_strategy' => $entry['winning_strategy'],
                'winning_step' => $entry['winning_step'],
                'attempts' => $entry['attempts'],
                'warnings' => array_map(static fn (OcrWarning $w): array => $w->toArray(), $entry['warnings']),
            ];
        }

        return $serialized;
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

    private function resolveUserId(?Authenticatable $user): ?string
    {
        $id = $user?->getAuthIdentifier();

        return is_string($id) || is_int($id) ? (string) $id : null;
    }
}
