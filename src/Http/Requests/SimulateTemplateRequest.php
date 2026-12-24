<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SimulateTemplateRequest extends FormRequest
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
            'snapshots' => ['nullable', 'array', 'max:100'],
            'snapshots.*' => ['array'],
            'candidate' => ['nullable', 'array'],
            'candidate.name' => ['nullable', 'string', 'max:191'],
            'candidate.description' => ['nullable', 'string', 'max:2000'],
            'candidate.target_key' => ['nullable', 'string', 'max:120'],
            'candidate.ocr_profile' => ['nullable', 'string', 'max:64'],
            'candidate.mode' => ['nullable', 'string', 'max:64'],
            'candidate.filename_pattern' => ['nullable', 'string', 'max:191'],
            'candidate.definition' => ['nullable', 'array'],
        ];
    }
}
