<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Models\OcrTemplate;
use Phoenixpev\Anagnosis\Models\OcrTemplateVariant;
use Phoenixpev\Anagnosis\Templates\TemplatePackValidator;

/**
 * Multi-tenant, fail-closed CRUD actions for OcrTemplateVariant records.
 */
final class TemplateVariantCrudActions
{
    public function __construct(
        private readonly TemplateStore $templateStore,
        private readonly TemplatePackValidator $packValidator = new TemplatePackValidator,
    ) {}

    /**
     * @return Collection<int, OcrTemplateVariant>
     */
    public function index(string $templateIdOrSlug, ?Authenticatable $user = null): Collection
    {
        [$templateModel] = $this->resolveVisibleTemplate($templateIdOrSlug, $user, requireMutationAccess: false);

        return OcrTemplateVariant::query()
            ->where('template_id', $templateModel->id)
            ->orderBy('label')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function store(string $templateIdOrSlug, array $attributes, ?Authenticatable $user = null): OcrTemplateVariant
    {
        [$templateModel, $templateData] = $this->resolveVisibleTemplate($templateIdOrSlug, $user, requireMutationAccess: true);
        $definition = is_array($attributes['definition'] ?? null) ? $this->stringKeyedArray($attributes['definition']) : [];
        $this->assertValidDefinition($templateData, $definition);

        $label = is_string($attributes['label'] ?? null) ? trim($attributes['label']) : '';
        if ($label === '') {
            throw new OcrException(
                message: 'Variant label is required.',
                errorCode: 'invalid_variant',
                httpStatus: 422,
            );
        }

        $variant = new OcrTemplateVariant([
            'template_id' => $templateModel->id,
            'label' => $label,
            'definition' => $definition,
            'visual_hashes' => is_array($attributes['visual_hashes'] ?? null) ? $this->stringKeyedArray($attributes['visual_hashes']) : null,
            'regression_snapshots' => $this->normalizeSnapshotList($attributes['regression_snapshots'] ?? null),
            'is_active' => array_key_exists('is_active', $attributes) ? (bool) $attributes['is_active'] : true,
        ]);
        $variant->save();

        return $variant;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(
        string $templateIdOrSlug,
        string $variantId,
        array $attributes,
        ?Authenticatable $user = null,
    ): OcrTemplateVariant {
        [$templateModel, $templateData] = $this->resolveVisibleTemplate($templateIdOrSlug, $user, requireMutationAccess: true);
        $variant = $this->findVariant($templateModel->id, $variantId);

        if (array_key_exists('definition', $attributes) && is_array($attributes['definition'])) {
            $definition = $this->stringKeyedArray($attributes['definition']);
            $this->assertValidDefinition($templateData, $definition);
            $variant->definition = $definition;
        }

        if (array_key_exists('label', $attributes) && is_string($attributes['label']) && trim($attributes['label']) !== '') {
            $variant->label = trim($attributes['label']);
        }

        if (array_key_exists('visual_hashes', $attributes)) {
            $variant->visual_hashes = is_array($attributes['visual_hashes'])
                ? $this->stringKeyedArray($attributes['visual_hashes'])
                : null;
        }

        if (array_key_exists('regression_snapshots', $attributes)) {
            $variant->regression_snapshots = $this->normalizeSnapshotList($attributes['regression_snapshots']);
        }

        if (array_key_exists('is_active', $attributes)) {
            $variant->is_active = (bool) $attributes['is_active'];
        }

        $variant->save();

        return $variant;
    }

    public function destroy(string $templateIdOrSlug, string $variantId, ?Authenticatable $user = null): void
    {
        [$templateModel] = $this->resolveVisibleTemplate($templateIdOrSlug, $user, requireMutationAccess: true);
        $variant = $this->findVariant($templateModel->id, $variantId);
        $variant->delete();
    }

    /**
     * @return array{0: OcrTemplate, 1: OcrTemplateData}
     */
    private function resolveVisibleTemplate(
        string $templateIdOrSlug,
        ?Authenticatable $user,
        bool $requireMutationAccess,
    ): array {
        $owner = $this->resolveOwner($user);
        if ($user !== null && $owner === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $templateData = $this->templateStore->find($templateIdOrSlug, $owner);
        if ($templateData === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.template_not_found'),
                errorCode: 'template_not_found',
                httpStatus: 404,
            );
        }

        if ($requireMutationAccess && ! $this->canMutateTemplate($templateData, $user, $owner)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        if ($templateData->id === null || ! Str::isUuid($templateData->id)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.template_not_found'),
                errorCode: 'template_not_found',
                httpStatus: 404,
            );
        }

        $templateModel = OcrTemplate::query()->find($templateData->id);
        if (! $templateModel instanceof OcrTemplate) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.template_not_found'),
                errorCode: 'template_not_found',
                httpStatus: 404,
            );
        }

        return [$templateModel, $templateData];
    }

    private function findVariant(string $templateId, string $variantId): OcrTemplateVariant
    {
        if (! Str::isUuid($variantId)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.variant_not_found'),
                errorCode: 'variant_not_found',
                httpStatus: 404,
            );
        }

        $variant = OcrTemplateVariant::query()
            ->where('template_id', $templateId)
            ->where('id', $variantId)
            ->first();

        if (! $variant instanceof OcrTemplateVariant) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.variant_not_found'),
                errorCode: 'variant_not_found',
                httpStatus: 404,
            );
        }

        return $variant;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function assertValidDefinition(OcrTemplateData $template, array $definition): void
    {
        $candidate = $template->toPackTemplateArray();
        $candidate['definition'] = $definition;
        $errors = $this->packValidator->validateTemplate($candidate);

        if ($errors !== []) {
            throw new OcrException(
                message: 'Invalid variant definition: '.implode('; ', $errors),
                errorCode: 'invalid_variant',
                httpStatus: 422,
                context: ['error_count' => count($errors)],
            );
        }
    }

    private function canMutateTemplate(OcrTemplateData $template, ?Authenticatable $user, ?Model $owner): bool
    {
        if ($owner === null) {
            return $user === null && $template->ownerScopeKey === 'global';
        }

        $key = $owner->getKey();
        if (! is_string($key) && ! is_int($key)) {
            return false;
        }

        $expectedScope = $owner->getMorphClass().':'.$key;

        return hash_equals($expectedScope, $template->ownerScopeKey);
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
     * @return list<array<string, mixed>>|null
     */
    private function normalizeSnapshotList(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $snapshots = [];
        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $snapshots[] = $this->stringKeyedArray($entry);
            }
        }

        return $snapshots;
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
