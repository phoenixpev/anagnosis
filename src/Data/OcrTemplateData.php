<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\TemplateMode;

/**
 * Portable DTO representing a deterministic OCR template definition.
 *
 * @api
 */
final readonly class OcrTemplateData
{
    /**
     * @param  array<string, mixed>       $definition
     * @param  list<string>               $autoTags
     * @param  array<string, mixed>|null  $autoApproveConfig
     */
    public function __construct(
        public ?string $id,
        public string $slug,
        public string $name,
        public ?string $description = null,
        public ?string $parentTemplateId = null,
        public ?string $targetKey = null,
        public OcrProfile $ocrProfile = OcrProfile::Balanced,
        public TemplateMode $mode = TemplateMode::Standard,
        public int $schemaVersion = 1,
        public int $version = 1,
        public array $definition = [],
        public ?string $filenamePattern = null,
        public array $autoTags = [],
        public ?array $autoApproveConfig = null,
        public bool $isActive = true,
        public int $matchCount = 0,
        public float $manualOverrideRate = 0.0,
        public string $ownerScopeKey = 'global',
        public ?string $ownerType = null,
        public ?string $ownerId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'parent_template_id' => $this->parentTemplateId,
            'target_key' => $this->targetKey,
            'ocr_profile' => $this->ocrProfile->value,
            'mode' => $this->mode->value,
            'schema_version' => $this->schemaVersion,
            'version' => $this->version,
            'definition' => $this->definition,
            'filename_pattern' => $this->filenamePattern,
            'auto_tags' => $this->autoTags,
            'auto_approve_config' => $this->autoApproveConfig,
            'is_active' => $this->isActive,
            'match_count' => $this->matchCount,
            'manual_override_rate' => $this->manualOverrideRate,
            'owner_scope_key' => $this->ownerScopeKey,
            'owner_type' => $this->ownerType,
            'owner_id' => $this->ownerId,
        ];
    }

    /**
     * Portable representation used inside Template Pack exports (`schema_version: 1`).
     *
     * @return array{
     *     slug: string,
     *     name: string,
     *     description: ?string,
     *     target_key: ?string,
     *     ocr_profile: string,
     *     mode: string,
     *     schema_version: int,
     *     version: int,
     *     filename_pattern: ?string,
     *     auto_tags: list<string>,
     *     definition: array<string, mixed>
     * }
     */
    public function toPackTemplateArray(): array
    {
        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'target_key' => $this->targetKey,
            'ocr_profile' => $this->ocrProfile->value,
            'mode' => $this->mode->value,
            'schema_version' => $this->schemaVersion,
            'version' => $this->version,
            'filename_pattern' => $this->filenamePattern,
            'auto_tags' => $this->autoTags,
            'definition' => $this->definition,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $profileValue = is_string($data['ocr_profile'] ?? null)
            ? $data['ocr_profile']
            : OcrProfile::Balanced->value;
        $modeValue = is_string($data['mode'] ?? null)
            ? $data['mode']
            : TemplateMode::Standard->value;

        $definition = self::stringKeyedArray($data['definition'] ?? []);
        $autoApproveConfig = is_array($data['auto_approve_config'] ?? null)
            ? self::stringKeyedArray($data['auto_approve_config'])
            : null;

        $autoTags = [];
        $rawAutoTags = $data['auto_tags'] ?? null;
        if (is_array($rawAutoTags)) {
            foreach ($rawAutoTags as $tag) {
                if (is_string($tag)) {
                    $autoTags[] = $tag;
                }
            }
        }

        $overrideRateRaw = $data['manual_override_rate'] ?? 0.0;
        $ownerTypeRaw = $data['owner_type'] ?? null;
        $ownerType = is_string($ownerTypeRaw) ? $ownerTypeRaw : null;
        $ownerIdRaw = $data['owner_id'] ?? null;
        $ownerId = is_string($ownerIdRaw) || is_int($ownerIdRaw)
            ? (string) $ownerIdRaw
            : null;
        $scopeKeyRaw = $data['owner_scope_key'] ?? null;
        $ownerScopeKey = is_string($scopeKeyRaw) && $scopeKeyRaw !== ''
            ? $scopeKeyRaw
            : ($ownerType !== null && $ownerType !== '' && $ownerId !== null && $ownerId !== '' ? "{$ownerType}:{$ownerId}" : 'global');

        return new self(
            id: is_string($data['id'] ?? null) ? $data['id'] : null,
            slug: is_string($data['slug'] ?? null) ? $data['slug'] : '',
            name: is_string($data['name'] ?? null) ? $data['name'] : '',
            description: is_string($data['description'] ?? null) ? $data['description'] : null,
            parentTemplateId: is_string($data['parent_template_id'] ?? null) ? $data['parent_template_id'] : null,
            targetKey: is_string($data['target_key'] ?? null) ? $data['target_key'] : null,
            ocrProfile: OcrProfile::from($profileValue),
            mode: TemplateMode::from($modeValue),
            schemaVersion: is_int($data['schema_version'] ?? null) ? $data['schema_version'] : 1,
            version: is_int($data['version'] ?? null) ? $data['version'] : 1,
            definition: $definition,
            filenamePattern: is_string($data['filename_pattern'] ?? null) ? $data['filename_pattern'] : null,
            autoTags: $autoTags,
            autoApproveConfig: $autoApproveConfig,
            isActive: array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            matchCount: is_int($data['match_count'] ?? null) ? $data['match_count'] : 0,
            manualOverrideRate: is_int($overrideRateRaw) || is_float($overrideRateRaw) || is_numeric($overrideRateRaw) ? (float) $overrideRateRaw : 0.0,
            ownerScopeKey: $ownerScopeKey,
            ownerType: $ownerType,
            ownerId: $ownerId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }
}
