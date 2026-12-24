<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class DraftTemplateRequest extends FormRequest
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
            'scan_id' => ['required', 'string', 'max:128'],
            'target_key' => ['nullable', 'string', 'max:120'],
            'target_schema' => ['nullable', 'array'],
            'name' => ['nullable', 'string', 'max:191'],
            'slug' => ['nullable', 'string', 'max:120'],
            'provider' => ['nullable', 'string', 'max:64'],
            'ai_consent_confirmed' => ['nullable', 'boolean'],
            'ai_consent_provider' => ['nullable', 'string', 'max:64'],
            'ai_consent_policy_hash' => ['nullable', 'string', 'max:128'],
            'sensitive_values' => ['nullable', 'array'],
            'redaction_zones' => ['nullable', 'array'],
        ];
    }
}
