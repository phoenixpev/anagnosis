<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Phoenixpev\Anagnosis\Enums\BatchStatus;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property BatchStatus $status
 * @property int $total_files
 * @property int $processed_files
 * @property int $failed_files
 * @property string|null $target_key
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @api
 */
class OcrBatch extends Model
{
    use HasUuids;

    protected $table = 'ocr_batches';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'owner_type',
        'owner_id',
        'status',
        'total_files',
        'processed_files',
        'failed_files',
        'target_key',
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
            'status' => BatchStatus::class,
            'total_files' => 'integer',
            'processed_files' => 'integer',
            'failed_files' => 'integer',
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
     * @return HasMany<OcrExtraction, $this>
     */
    public function extractions(): HasMany
    {
        return $this->hasMany(OcrExtraction::class, 'batch_id');
    }

    /**
     * @return HasMany<OcrDropLink, $this>
     */
    public function dropLinks(): HasMany
    {
        return $this->hasMany(OcrDropLink::class, 'batch_id');
    }
}
