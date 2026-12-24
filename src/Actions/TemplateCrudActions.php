<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWarning;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\TemplateMode;
use Phoenixpev\Anagnosis\Events\OcrTemplateSaved;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Templates\PiiAnchorGuard;
use Phoenixpev\Anagnosis\Templates\TemplatePackValidator;

/**
 * Unified template CRUD and portable Template Pack export/import domain action.
 */
final class TemplateCrudActions
{
    public function __construct(
        private readonly TemplateStore $templateStore,
        private readonly PiiAnchorGuard $piiAnchorGuard = new PiiAnchorGuard,
        private readonly TemplatePackValidator $packValidator = new TemplatePackValidator,
    ) {}

    /**
     * @return Collection<int, OcrTemplateData>
     */
    public function list(?Authenticatable $user = null): Collection
    {
        return $this->templateStore->activeFor($this->resolveOwner($user));
    }

    public function show(string $idOrSlug, ?Authenticatable $user = null): OcrTemplateData
    {
        $template = $this->templateStore->find($idOrSlug, $this->resolveOwner($user));

        if ($template === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.template_not_found'),
                errorCode: 'template_not_found',
                httpStatus: 404,
            );
        }

        return $template;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, string>  $sampleTexts
     * @return array{template: OcrTemplateData, warnings: list<OcrWarning>}
     */
    public function store(array $attributes, ?Authenticatable $user = null, array $sampleTexts = []): array
    {
        $owner = $this->resolveOwner($user);
        if ($user !== null && $owner === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $data = $this->buildTemplateData($attributes, existing: null);
        $this->assertValidTemplate($data);
        $warnings = $this->piiAnchorGuard->warnings($data, $sampleTexts);

        $saved = $this->templateStore->save($data, $owner);
        OcrTemplateSaved::dispatch($saved, true, $this->resolveUserId($user));

        return [
            'template' => $saved,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, string>  $sampleTexts
     * @return array{template: OcrTemplateData, warnings: list<OcrWarning>}
     */
    public function update(string $idOrSlug, array $attributes, ?Authenticatable $user = null, array $sampleTexts = []): array
    {
        $owner = $this->resolveOwner($user);
        $existing = $this->show($idOrSlug, $user);

        if (! $this->canMutateTemplate($existing, $user, $owner)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $data = $this->buildTemplateData($attributes, existing: $existing);
        $this->assertValidTemplate($data);
        $warnings = $this->piiAnchorGuard->warnings($data, $sampleTexts);

        $saved = $this->templateStore->save($data, $owner);
        OcrTemplateSaved::dispatch($saved, false, $this->resolveUserId($user));

        return [
            'template' => $saved,
            'warnings' => $warnings,
        ];
    }

    public function destroy(string $idOrSlug, ?Authenticatable $user = null): void
    {
        $owner = $this->resolveOwner($user);
        $existing = $this->show($idOrSlug, $user);

        if (! $this->canMutateTemplate($existing, $user, $owner)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $this->templateStore->delete($idOrSlug, $owner);
    }

    /**
     * @return array<string, mixed>
     */
    public function exportPack(string $idOrSlug, ?Authenticatable $user = null): array
    {
        $template = $this->show($idOrSlug, $user);

        $pack = [
            'format' => TemplatePackValidator::FORMAT_IDENTIFIER,
            'schema_version' => TemplatePackValidator::CURRENT_SCHEMA_VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'templates' => [$template->toPackTemplateArray()],
        ];

        $this->packValidator->assertValidPack($pack);

        return $pack;
    }

    /**
     * @param  array<string, mixed>|string  $packPayload
     * @return array{imported: list<OcrTemplateData>, warnings: list<OcrWarning>}
     */
    public function importPack(array|string $packPayload, ?Authenticatable $user = null): array
    {
        $owner = $this->resolveOwner($user);
        if ($user !== null && $owner === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        if (is_string($packPayload)) {
            try {
                $decoded = json_decode($packPayload, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.invalid_template_pack'),
                    errorCode: 'invalid_template_pack',
                    httpStatus: 422,
                );
            }

            if (! is_array($decoded)) {
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.invalid_template_pack'),
                    errorCode: 'invalid_template_pack',
                    httpStatus: 422,
                );
            }

            $pack = $decoded;
        } else {
            $pack = $packPayload;
        }

        $validationErrors = $this->packValidator->validatePack($pack);
        if ($validationErrors !== []) {
            throw new OcrException(
                message: 'Invalid template pack: '.implode('; ', $validationErrors),
                errorCode: 'invalid_template_pack',
                httpStatus: 422,
                context: ['error_count' => count($validationErrors)],
            );
        }

        $userId = $this->resolveUserId($user);
        $imported = [];
        $warnings = [];

        $rawTemplates = is_array($pack['templates'] ?? null) ? $pack['templates'] : [];
        foreach ($rawTemplates as $rawTemplate) {
            if (! is_array($rawTemplate)) {
                continue;
            }

            $stringKeyed = [];
            foreach ($rawTemplate as $k => $v) {
                if (is_string($k)) {
                    $stringKeyed[$k] = $v;
                }
            }

            $templateData = OcrTemplateData::fromArray($stringKeyed);
            foreach ($this->piiAnchorGuard->warnings($templateData) as $warning) {
                $warnings[] = $warning;
            }

            $saved = $this->templateStore->save($templateData, $owner);
            OcrTemplateSaved::dispatch($saved, true, $userId);
            $imported[] = $saved;
        }

        return [
            'imported' => $imported,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function buildTemplateData(array $attributes, ?OcrTemplateData $existing): OcrTemplateData
    {
        $name = is_string($attributes['name'] ?? null) && trim($attributes['name']) !== ''
            ? trim($attributes['name'])
            : ($existing->name ?? '');
        $slug = is_string($attributes['slug'] ?? null) && trim($attributes['slug']) !== ''
            ? trim($attributes['slug'])
            : ($existing->slug ?? Str::slug($name));

        if (! TemplatePackValidator::isValidSlug($slug)) {
            throw new OcrException(
                message: "Invalid template slug [{$slug}].",
                errorCode: 'invalid_template_slug',
                httpStatus: 422,
            );
        }

        $profileValue = is_string($attributes['ocr_profile'] ?? null)
            ? $attributes['ocr_profile']
            : ($existing?->ocrProfile->value ?? OcrProfile::Balanced->value);
        $modeValue = is_string($attributes['mode'] ?? null)
            ? $attributes['mode']
            : ($existing?->mode->value ?? TemplateMode::Standard->value);

        $definition = is_array($attributes['definition'] ?? null)
            ? $this->stringKeyed($attributes['definition'])
            : ($existing->definition ?? ['zones' => []]);

        $autoTags = $existing->autoTags ?? [];
        if (array_key_exists('auto_tags', $attributes) && is_array($attributes['auto_tags'])) {
            $autoTags = [];
            foreach ($attributes['auto_tags'] as $tag) {
                if (is_string($tag) && trim($tag) !== '') {
                    $autoTags[] = trim($tag);
                }
            }
        }

        $autoApproveConfig = array_key_exists('auto_approve_config', $attributes)
            ? (is_array($attributes['auto_approve_config']) ? $this->stringKeyed($attributes['auto_approve_config']) : null)
            : $existing?->autoApproveConfig;

        return new OcrTemplateData(
            id: $existing?->id,
            slug: $slug,
            name: $name,
            description: array_key_exists('description', $attributes)
                ? (is_string($attributes['description']) ? $attributes['description'] : null)
                : $existing?->description,
            parentTemplateId: array_key_exists('parent_template_id', $attributes)
                ? (is_string($attributes['parent_template_id']) ? $attributes['parent_template_id'] : null)
                : $existing?->parentTemplateId,
            targetKey: array_key_exists('target_key', $attributes)
                ? (is_string($attributes['target_key']) && $attributes['target_key'] !== '' ? $attributes['target_key'] : null)
                : $existing?->targetKey,
            ocrProfile: OcrProfile::tryFrom($profileValue) ?? OcrProfile::Balanced,
            mode: TemplateMode::tryFrom($modeValue) ?? TemplateMode::Standard,
            schemaVersion: is_int($attributes['schema_version'] ?? null) ? $attributes['schema_version'] : ($existing->schemaVersion ?? 1),
            version: $existing !== null ? $existing->version + 1 : 1,
            definition: $definition,
            filenamePattern: array_key_exists('filename_pattern', $attributes)
                ? (is_string($attributes['filename_pattern']) ? $attributes['filename_pattern'] : null)
                : $existing?->filenamePattern,
            autoTags: $autoTags,
            autoApproveConfig: $autoApproveConfig,
            isActive: array_key_exists('is_active', $attributes) ? (bool) $attributes['is_active'] : ($existing->isActive ?? true),
            matchCount: $existing->matchCount ?? 0,
            manualOverrideRate: $existing->manualOverrideRate ?? 0.0,
            ownerScopeKey: $existing->ownerScopeKey ?? 'global',
            ownerType: $existing?->ownerType,
            ownerId: $existing?->ownerId,
        );
    }

    private function assertValidTemplate(OcrTemplateData $data): void
    {
        $validationErrors = $this->packValidator->validateTemplate($data->toPackTemplateArray());
        if ($validationErrors !== []) {
            throw new OcrException(
                message: 'Invalid template definition: '.implode('; ', $validationErrors),
                errorCode: 'invalid_template',
                httpStatus: 422,
                context: ['error_count' => count($validationErrors)],
            );
        }
    }

    private function canMutateTemplate(OcrTemplateData $template, ?Authenticatable $user, ?Model $owner): bool
    {
        if ($owner === null) {
            return $user === null && $template->ownerScopeKey === 'global';
        }

        return $this->ownsTemplate($template, $owner);
    }

    private function ownsTemplate(OcrTemplateData $template, ?Model $owner): bool
    {
        if ($owner === null) {
            return false;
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

    private function resolveUserId(?Authenticatable $user): ?string
    {
        $id = $user?->getAuthIdentifier();

        return is_string($id) || is_int($id) ? (string) $id : null;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyed(array $input): array
    {
        $result = [];
        foreach ($input as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }
}
