<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Phoenixpev\Anagnosis\Enums\OcrProfile;

final class PreprocessPreviewRequest extends FormRequest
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
            'page' => ['nullable', 'integer', 'min:1'],
            'profile' => ['nullable', 'string', Rule::enum(OcrProfile::class)],
            'overrides' => ['nullable', 'array'],
            'rotate' => ['nullable', 'numeric', 'between:-360,360'],
            'rotation' => ['nullable', 'numeric', 'between:-360,360'],
            'crop' => ['nullable', 'array'],
            'crop.x' => ['required_with:crop', 'numeric', 'between:0,1'],
            'crop.y' => ['required_with:crop', 'numeric', 'between:0,1'],
            'crop.w' => ['required_with:crop', 'numeric', 'between:0.001,1'],
            'crop.h' => ['required_with:crop', 'numeric', 'between:0.001,1'],
            'corners' => ['nullable', 'array', 'size:4'],
            'quad' => ['nullable', 'array', 'size:4'],
            'deskew' => ['nullable', 'boolean'],
            'deskew_angle' => ['nullable', 'numeric', 'between:-15,15'],
            'contrast' => ['nullable'],
            'grayscale' => ['nullable', 'boolean'],
            'sharpen' => ['nullable', 'boolean'],
            'dpi' => ['nullable', 'integer', 'between:72,600'],
        ];
    }
}
