<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StoreDropLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'target_key' => ['nullable', 'string', 'max:120'],
            'batch_id' => ['nullable', 'uuid'],
            'max_uploads' => ['nullable', 'integer', 'min:1', 'max:100'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ];
    }
}
