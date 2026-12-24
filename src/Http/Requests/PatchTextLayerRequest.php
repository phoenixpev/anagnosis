<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PatchTextLayerRequest extends FormRequest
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
            'pages' => ['nullable', 'array'],
            'pages.*.page_number' => ['required_with:pages', 'integer', 'min:1'],
            'pages.*.words' => ['required_with:pages', 'array'],
            'pages.*.lines' => ['nullable', 'array'],
            'pages.*.blocks' => ['nullable', 'array'],
            'text' => ['nullable', 'string'],
            'dpi' => ['nullable', 'integer', 'between:72,1200'],
        ];
    }
}
