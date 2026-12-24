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
use Phoenixpev\Anagnosis\Enums\RetentionPolicy;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property string|null $dossier_id
 * @property string|null $ocrable_type
 * @property int|string|null $ocrable_id
 * @property string $original_filename
 * @property string $mime_type
 * @property string $disk
 * @property string|null $original_path
 * @property string|null $redacted_path
 * @property string|null $searchable_pdf_path
 * @property RetentionPolicy $retention_policy
 * @property CarbonImmutable|null $retain_until
 * @property string $file_hash
 * @property string|null $text_fingerprint
 * @property string|null $chain_of_custody_hash
 * @property int $page_count
 * @property float $average_confidence
 * @property string|null $extracted_text
 * @property string|null $extracted_markdown
 * @property array<string, mixed>|null $result_payload
 * @property array<string, mixed>|null $provenance
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @api
 */
class OcrDocument extends Model
{
    use HasUuids;

    protected $table = 'ocr_documents';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'owner_type',
        'owner_id',
        'dossier_id',
        'ocrable_type',
        'ocrable_id',
        'original_filename',
        'mime_type',
        'disk',
        'original_path',
        'redacted_path',
        'searchable_pdf_path',
        'retention_policy',
        'retain_until',
        'file_hash',
        'text_fingerprint',
        'chain_of_custody_hash',
        'page_count',
        'average_confidence',
        'extracted_text',
        'extracted_markdown',
        'result_payload',
        'provenance',
        'metadata',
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
            'retention_policy' => RetentionPolicy::class,
            'retain_until' => 'immutable_datetime',
            'page_count' => 'integer',
            'average_confidence' => 'float',
            'result_payload' => 'array',
            'provenance' => 'array',
            'metadata' => 'array',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function ocrable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<OcrDossier, $this>
     */
    public function dossier(): BelongsTo
    {
        return $this->belongsTo(OcrDossier::class, 'dossier_id');
    }

    /**
     * @return HasMany<OcrExtraction, $this>
     */
    public function extractions(): HasMany
    {
        return $this->hasMany(OcrExtraction::class, 'document_id');
    }

    /**
     * @return HasMany<OcrDateTrigger, $this>
     */
    public function dateTriggers(): HasMany
    {
        return $this->hasMany(OcrDateTrigger::class, 'document_id');
    }
}
