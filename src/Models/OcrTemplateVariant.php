<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $template_id
 * @property string $label
 * @property array<string, mixed> $definition
 * @property array<string, mixed>|null $visual_hashes
 * @property list<array<string, mixed>>|null $regression_snapshots
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @api
 */
class OcrTemplateVariant extends Model
{
    use HasUuids;

    protected $table = 'ocr_template_variants';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'template_id',
        'label',
        'definition',
        'visual_hashes',
        'regression_snapshots',
        'is_active',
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
            'definition' => 'array',
            'visual_hashes' => 'array',
            'regression_snapshots' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<OcrTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(OcrTemplate::class, 'template_id');
    }
}
