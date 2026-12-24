<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\TemplateMode;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property string $owner_scope_key
 * @property string $slug
 * @property string $name
 * @property string|null $description
 * @property string|null $parent_template_id
 * @property string|null $target_key
 * @property OcrProfile $ocr_profile
 * @property TemplateMode $mode
 * @property int $schema_version
 * @property int $version
 * @property array<string, mixed> $definition
 * @property string|null $filename_pattern
 * @property list<string>|null $auto_tags
 * @property array<string, mixed>|null $auto_approve_config
 * @property bool $is_active
 * @property int $match_count
 * @property float $manual_override_rate
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 *
 * @api
 */
class OcrTemplate extends Model
{
    use HasUuids;
    use SoftDeletes;

    protected $table = 'ocr_templates';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'owner_type',
        'owner_id',
        'owner_scope_key',
        'slug',
        'name',
        'description',
        'parent_template_id',
        'target_key',
        'ocr_profile',
        'mode',
        'schema_version',
        'version',
        'definition',
        'filename_pattern',
        'auto_tags',
        'auto_approve_config',
        'is_active',
        'match_count',
        'manual_override_rate',
    ];

    public function getConnectionName(): ?string
    {
        $connection = config('ocr.database.connection');

        return is_string($connection) && $connection !== '' ? $connection : parent::getConnectionName();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ocr_profile' => OcrProfile::class,
            'mode' => TemplateMode::class,
            'schema_version' => 'integer',
            'version' => 'integer',
            'definition' => 'array',
            'auto_tags' => 'array',
            'auto_approve_config' => 'array',
            'is_active' => 'boolean',
            'match_count' => 'integer',
            'manual_override_rate' => 'float',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (self $model): void {
            $model->owner_scope_key = self::computeOwnerScopeKey($model->owner_type, $model->owner_id);
        });
    }

    public static function computeOwnerScopeKey(?string $ownerType, int|string|null $ownerId): string
    {
        if ($ownerType === null || $ownerType === '' || $ownerId === null || (string) $ownerId === '') {
            return 'global';
        }

        return $ownerType.':'.$ownerId;
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<OcrTemplateVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(OcrTemplateVariant::class, 'template_id');
    }

    /**
     * @return BelongsTo<OcrTemplate, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_template_id');
    }

    /**
     * @return HasMany<OcrTemplate, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_template_id');
    }

    /**
     * @return HasMany<OcrExtraction, $this>
     */
    public function extractions(): HasMany
    {
        return $this->hasMany(OcrExtraction::class, 'template_id');
    }
}
