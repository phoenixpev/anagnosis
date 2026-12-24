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
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property string|null $document_id
 * @property string|null $extraction_id
 * @property string $field_key
 * @property CarbonImmutable $target_date
 * @property int $offset_days
 * @property CarbonImmutable $trigger_at
 * @property CarbonImmutable|null $fired_at
 * @property array<string, mixed>|null $payload
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @api
 */
class OcrDateTrigger extends Model
{
    use HasUuids;

    protected $table = 'ocr_date_triggers';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'owner_type',
        'owner_id',
        'document_id',
        'extraction_id',
        'field_key',
        'target_date',
        'offset_days',
        'trigger_at',
        'fired_at',
        'payload',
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
            'target_date' => 'immutable_date',
            'offset_days' => 'integer',
            'trigger_at' => 'immutable_datetime',
            'fired_at' => 'immutable_datetime',
            'payload' => 'array',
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
     * @return BelongsTo<OcrDocument, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(OcrDocument::class, 'document_id');
    }

    /**
     * @return BelongsTo<OcrExtraction, $this>
     */
    public function extraction(): BelongsTo
    {
        return $this->belongsTo(OcrExtraction::class, 'extraction_id');
    }
}
