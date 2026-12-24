<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Phoenixpev\Anagnosis\Enums\OcrProfile;

final class StoreBatchRequest extends FormRequest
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
            'scan_ids' => ['nullable', 'array', 'max:200'],
            'scan_ids.*' => ['string', 'max:128'],
            'driver' => ['nullable', 'string', 'max:64'],
            'profile' => ['nullable', 'string', Rule::enum(OcrProfile::class)],
            'target_key' => ['nullable', 'string', 'max:120'],
            'metadata' => ['nullable', 'array'],
        ];
    }
}
