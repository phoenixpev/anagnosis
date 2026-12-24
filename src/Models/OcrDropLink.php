<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $token_hash
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property int|string|null $created_by_user_id
 * @property string|null $target_key
 * @property string|null $batch_id
 * @property int $max_uploads
 * @property int $upload_count
 * @property CarbonImmutable $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @api
 */
class OcrDropLink extends Model
{
    use HasUuids;

    protected $table = 'ocr_drop_links';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'token_hash',
        'owner_type',
        'owner_id',
        'created_by_user_id',
        'target_key',
        'batch_id',
        'max_uploads',
        'upload_count',
        'expires_at',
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
            'max_uploads' => 'integer',
            'upload_count' => 'integer',
            'expires_at' => 'immutable_datetime',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function hasRemainingUploads(): bool
    {
        return $this->upload_count < $this->max_uploads;
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<OcrBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(OcrBatch::class, 'batch_id');
    }
}
