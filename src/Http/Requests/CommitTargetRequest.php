<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CommitTargetRequest extends FormRequest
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
            'acknowledge_warnings' => ['nullable', 'boolean'],
            'provenance' => ['nullable', 'array'],
            'source_scan_ids' => ['nullable', 'array'],
            'source_scan_ids.*' => ['string', 'max:128'],
            'idempotency_key' => ['nullable', 'string', 'max:191'],
            'duplicate_resolution' => ['nullable', 'string', Rule::in(['update_existing', 'skip'])],
        ];
    }
}
