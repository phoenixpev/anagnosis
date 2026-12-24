<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ValidateTargetRequest extends FormRequest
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
            'scan_id' => ['nullable', 'string', 'max:128'],
            'existing_model_id' => ['nullable'],
            'values' => ['required', 'array'],
            'field_confidences' => ['nullable', 'array'],
            'manually_verified_fields' => ['nullable', 'array'],
            'manually_verified_fields.*' => ['string', 'max:191'],
        ];
    }
}
