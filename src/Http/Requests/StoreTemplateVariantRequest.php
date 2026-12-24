<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StoreTemplateVariantRequest extends FormRequest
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
            'label' => ['required', 'string', 'max:191'],
            'definition' => ['required', 'array'],
            'visual_hashes' => ['nullable', 'array'],
            'regression_snapshots' => ['nullable', 'array', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
