<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Models\OcrTemplate;
use Phoenixpev\Anagnosis\Support\OcrSchema;
use Phoenixpev\Anagnosis\Templates\Upcasters\TemplateUpcasterPipeline;

/**
 * Eloquent-backed `TemplateStore` honoring `owner_scope_key` uniqueness,
 * multi-tenant global fallback reads, and soft-delete safety.
 *
 * @api
 */
final class DatabaseTemplateStore implements TemplateStore
{
    public function __construct(
        private readonly TemplateUpcasterPipeline $upcaster = new TemplateUpcasterPipeline,
    ) {}

    /**
     * @return Collection<int, OcrTemplateData>
     */
    public function activeFor(?Model $owner = null): Collection
    {
        $ownerScopeKey = $this->resolveOwnerScopeKey($owner);
        $visibleScopes = $this->visibleScopeKeys($ownerScopeKey);

        /** @var Builder<OcrTemplate> $query */
        $query = OcrTemplate::query()
            ->where('is_active', true)
            ->whereIn('owner_scope_key', $visibleScopes)
            ->orderBy('name')
            ->orderBy('slug');

        $items = $query->get()
            ->toBase()
            ->map(fn (OcrTemplate $model): OcrTemplateData => $this->toData($model))
            ->sortBy(static fn (OcrTemplateData $data): string => ($data->ownerScopeKey === $ownerScopeKey ? '0' : '1').'|'.$data->name.'|'.$data->slug)
            ->values();

        return $items;
    }

    public function find(string $idOrSlug, ?Model $owner = null): ?OcrTemplateData
    {
        $ownerScopeKey = $this->resolveOwnerScopeKey($owner);
        $visibleScopes = $this->visibleScopeKeys($ownerScopeKey);

        /** @var Builder<OcrTemplate> $query */
        $query = OcrTemplate::query()
            ->whereIn('owner_scope_key', $visibleScopes);
        $this->applyIdOrSlugFilter($query, $idOrSlug);

        $matches = $query->get();
        if ($matches->isEmpty()) {
            return null;
        }

        // Prefer owner-scoped record over global fallback when both share the same slug.
        $preferred = $matches->firstWhere('owner_scope_key', $ownerScopeKey) ?? $matches->first();

        return $this->toData($preferred);
    }

    public function save(OcrTemplateData $template, ?Model $owner = null): OcrTemplateData
    {
        [$ownerType, $ownerId, $ownerScopeKey] = $this->resolveOwnerAttributes($template, $owner);

        $existing = null;

        if ($template->id !== null && $template->id !== '' && Str::isUuid($template->id)) {
            $existing = OcrTemplate::withTrashed()
                ->where('owner_scope_key', $ownerScopeKey)
                ->where('id', $template->id)
                ->first();
        }

        if ($existing === null && $template->slug !== '') {
            $existing = OcrTemplate::withTrashed()
                ->where('owner_scope_key', $ownerScopeKey)
                ->where('slug', $template->slug)
                ->first();
        }

        $model = $existing ?? new OcrTemplate;
        if ($existing instanceof OcrTemplate && $existing->trashed()) {
            $model->setAttribute($model->getDeletedAtColumn(), null);
        }
        $nextVersion = $existing instanceof OcrTemplate
            ? max($existing->version + 1, $template->version)
            : max(1, $template->version);

        $model->fill([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'owner_scope_key' => $ownerScopeKey,
            'slug' => $template->slug,
            'name' => $template->name,
            'description' => $template->description,
            'parent_template_id' => $template->parentTemplateId,
            'target_key' => $template->targetKey,
            'ocr_profile' => $template->ocrProfile,
            'mode' => $template->mode,
            'schema_version' => $template->schemaVersion,
            'version' => $nextVersion,
            'definition' => $template->definition,
            'filename_pattern' => $template->filenamePattern,
            'auto_tags' => $template->autoTags,
            'auto_approve_config' => $template->autoApproveConfig,
            'is_active' => $template->isActive,
            'match_count' => $template->matchCount,
            'manual_override_rate' => $template->manualOverrideRate,
        ]);

        if (! $existing instanceof OcrTemplate && $template->id !== null && Str::isUuid($template->id)) {
            $model->id = $template->id;
        }

        $model->save();

        return $this->toData($model);
    }

    public function delete(string $idOrSlug, ?Model $owner = null): void
    {
        $ownerScopeKey = $this->resolveOwnerScopeKey($owner);

        // Constrain strictly to caller's scope so tenants can never delete global templates.
        /** @var Builder<OcrTemplate> $query */
        $query = OcrTemplate::query()->where('owner_scope_key', $ownerScopeKey);
        $this->applyIdOrSlugFilter($query, $idOrSlug);

        $model = $query->first();

        if ($model instanceof OcrTemplate) {
            $model->delete();
        }
    }

    /**
     * @param  Builder<OcrTemplate>  $query
     */
    private function applyIdOrSlugFilter(Builder $query, string $idOrSlug): void
    {
        if (! Str::isUuid($idOrSlug)) {
            $query->where('slug', $idOrSlug);

            return;
        }

        $query->where(static function (Builder $sub) use ($idOrSlug): void {
            $sub->where('id', $idOrSlug)->orWhere('slug', $idOrSlug);
        });
    }

    private function toData(OcrTemplate $model): OcrTemplateData
    {
        $ownerId = $model->owner_id !== null ? (string) $model->owner_id : null;
        $autoTags = $model->auto_tags ?? [];

        $raw = [
            'id' => $model->id,
            'slug' => $model->slug,
            'name' => $model->name,
            'description' => $model->description,
            'parent_template_id' => $model->parent_template_id,
            'target_key' => $model->target_key,
            'ocr_profile' => $model->ocr_profile->value,
            'mode' => $model->mode->value,
            'schema_version' => $model->schema_version,
            'version' => $model->version,
            'definition' => $model->definition,
            'filename_pattern' => $model->filename_pattern,
            'auto_tags' => $autoTags,
            'auto_approve_config' => $model->auto_approve_config,
            'is_active' => $model->is_active,
            'match_count' => $model->match_count,
            'manual_override_rate' => $model->manual_override_rate,
            'owner_scope_key' => $model->owner_scope_key,
            'owner_type' => $model->owner_type,
            'owner_id' => $ownerId,
        ];

        if ($model->schema_version < $this->upcaster->currentVersion()) {
            $raw = $this->upcaster->upcast($raw);
        }

        return OcrTemplateData::fromArray($raw);
    }

    private function resolveOwnerScopeKey(?Model $owner): string
    {
        if ($owner === null) {
            return OcrSchema::GLOBAL_OWNER_SCOPE_KEY;
        }

        return OcrSchema::ownerScopeKey($owner->getMorphClass(), self::normalizeOwnerId($owner->getKey()));
    }

    /**
     * @return array{0: ?string, 1: string|int|null, 2: string}
     */
    private function resolveOwnerAttributes(OcrTemplateData $template, ?Model $owner): array
    {
        if ($owner !== null) {
            $ownerType = $owner->getMorphClass();
            $ownerId = self::normalizeOwnerId($owner->getKey());

            return [$ownerType, $ownerId, OcrSchema::ownerScopeKey($ownerType, $ownerId)];
        }

        if ($template->ownerType !== null && $template->ownerType !== '' && $template->ownerId !== null && $template->ownerId !== '') {
            return [
                $template->ownerType,
                $template->ownerId,
                OcrSchema::ownerScopeKey($template->ownerType, $template->ownerId),
            ];
        }

        return [null, null, OcrSchema::GLOBAL_OWNER_SCOPE_KEY];
    }

    /**
     * @return list<string>
     */
    private function visibleScopeKeys(string $ownerScopeKey): array
    {
        if ($ownerScopeKey === OcrSchema::GLOBAL_OWNER_SCOPE_KEY) {
            return [OcrSchema::GLOBAL_OWNER_SCOPE_KEY];
        }

        return [$ownerScopeKey, OcrSchema::GLOBAL_OWNER_SCOPE_KEY];
    }

    private static function normalizeOwnerId(mixed $key): string|int|null
    {
        if (is_int($key) || is_string($key)) {
            return $key;
        }

        return null;
    }
}
