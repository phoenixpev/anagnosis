<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Phoenixpev\Anagnosis\Enums\ExtractionStatus;

/**
 * @property string $id
 * @property string|null $batch_id
 * @property string $document_id
 * @property string|null $template_id
 * @property string|null $target_key
 * @property ExtractionStatus $status
 * @property array<string, mixed>|null $mapped_payload
 * @property array<string, mixed>|null $validation_errors
 * @property array<string, mixed>|null $soft_warnings
 * @property list<array<string, mixed>>|null $reviewer_notes
 * @property int|string|null $locked_by_user_id
 * @property CarbonImmutable|null $locked_at
 * @property int $version_lock
 * @property int|string|null $committed_by_user_id
 * @property int|string|null $approved_by_user_id
 * @property CarbonImmutable|null $approved_at
 * @property string|null $committed_model_type
 * @property int|string|null $committed_model_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @api
 */
class OcrExtraction extends Model
{
    use HasUuids;

    protected $table = 'ocr_extractions';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'batch_id',
        'document_id',
        'template_id',
        'target_key',
        'status',
        'mapped_payload',
        'validation_errors',
        'soft_warnings',
        'reviewer_notes',
        'locked_by_user_id',
        'locked_at',
        'version_lock',
        'committed_by_user_id',
        'approved_by_user_id',
        'approved_at',
        'committed_model_type',
        'committed_model_id',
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
            'status' => ExtractionStatus::class,
            'mapped_payload' => 'array',
            'validation_errors' => 'array',
            'soft_warnings' => 'array',
            'reviewer_notes' => 'array',
            'locked_at' => 'immutable_datetime',
            'version_lock' => 'integer',
            'approved_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<OcrBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(OcrBatch::class, 'batch_id');
    }

    /**
     * @return BelongsTo<OcrDocument, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(OcrDocument::class, 'document_id');
    }

    /**
     * @return BelongsTo<OcrTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(OcrTemplate::class, 'template_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function committedModel(): MorphTo
    {
        return $this->morphTo('committed_model');
    }

    /**
     * @return HasMany<OcrDateTrigger, $this>
     */
    public function dateTriggers(): HasMany
    {
        return $this->hasMany(OcrDateTrigger::class, 'extraction_id');
    }
}
