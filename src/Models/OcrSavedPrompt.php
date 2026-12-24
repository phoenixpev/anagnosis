<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Phoenixpev\Anagnosis\Enums\ContextScope;

/**
 * @property string $id
 * @property int|string $user_id
 * @property string $label
 * @property string $prompt
 * @property ContextScope $default_scope
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @api
 */
class OcrSavedPrompt extends Model
{
    use HasUuids;

    protected $table = 'ocr_saved_prompts';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'user_id',
        'label',
        'prompt',
        'default_scope',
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
            'default_scope' => ContextScope::class,
        ];
    }
}
