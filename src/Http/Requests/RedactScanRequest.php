<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class RedactScanRequest extends FormRequest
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
            'boxes' => ['required', 'array', 'min:1', 'max:200'],
            'boxes.*.page' => ['nullable', 'integer', 'min:1'],
            'boxes.*.bbox' => ['required', 'array'],
            'boxes.*.bbox.x' => ['required', 'numeric', 'between:0,1'],
            'boxes.*.bbox.y' => ['required', 'numeric', 'between:0,1'],
            'boxes.*.bbox.w' => ['required', 'numeric', 'between:0.001,1'],
            'boxes.*.bbox.h' => ['required', 'numeric', 'between:0.001,1'],
            'boxes.*.label' => ['nullable', 'string', 'max:120'],
            'boxes.*.fill_color' => ['nullable', 'string', 'regex:/^#?[0-9a-fA-F]{6}$/'],
        ];
    }
}
