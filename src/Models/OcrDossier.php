<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property string $title
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @api
 */
class OcrDossier extends Model
{
    use HasUuids;

    protected $table = 'ocr_dossiers';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'owner_type',
        'owner_id',
        'title',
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
     * @return HasMany<OcrDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(OcrDocument::class, 'dossier_id');
    }
}
