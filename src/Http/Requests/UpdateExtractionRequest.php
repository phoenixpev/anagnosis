<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Phoenixpev\Anagnosis\Enums\ExtractionStatus;

final class UpdateExtractionRequest extends FormRequest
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
            'version_lock' => ['required', 'integer', 'min:1'],
            'mapped_payload' => ['nullable', 'array'],
            'validation_errors' => ['nullable', 'array'],
            'soft_warnings' => ['nullable', 'array'],
            'status' => ['nullable', 'string', Rule::enum(ExtractionStatus::class)],
        ];
    }
}
