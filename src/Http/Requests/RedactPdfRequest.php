<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class RedactPdfRequest extends FormRequest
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
            'boxes' => ['required', 'array', 'min:1', 'max:500'],
            'boxes.*' => ['required', 'array'],
            'boxes.*.page' => ['nullable', 'integer', 'min:1'],
            'boxes.*.bbox' => ['nullable', 'array'],
            'boxes.*.bbox.x' => ['required_with:boxes.*.bbox', 'numeric', 'min:0', 'max:1'],
            'boxes.*.bbox.y' => ['required_with:boxes.*.bbox', 'numeric', 'min:0', 'max:1'],
            'boxes.*.bbox.w' => ['required_with:boxes.*.bbox', 'numeric', 'gt:0', 'max:1'],
            'boxes.*.bbox.h' => ['required_with:boxes.*.bbox', 'numeric', 'gt:0', 'max:1'],
            'boxes.*.x' => ['required_without:boxes.*.bbox', 'numeric', 'min:0', 'max:1'],
            'boxes.*.y' => ['required_without:boxes.*.bbox', 'numeric', 'min:0', 'max:1'],
            'boxes.*.w' => ['required_without:boxes.*.bbox', 'numeric', 'gt:0', 'max:1'],
            'boxes.*.h' => ['required_without:boxes.*.bbox', 'numeric', 'gt:0', 'max:1'],
            'boxes.*.fill_color' => ['nullable', 'string', 'regex:/^#?[0-9a-fA-F]{6}$/'],
            'pdf_password' => ['nullable', 'string', 'max:256'],
        ];
    }
}
