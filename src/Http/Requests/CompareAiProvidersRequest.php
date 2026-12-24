<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Phoenixpev\Anagnosis\Enums\ContextScope;

final class CompareAiProvidersRequest extends FormRequest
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
            'providers' => ['required', 'array', 'min:1', 'max:5'],
            'providers.*' => ['required', 'string', 'max:64'],
            'prompt' => ['nullable', 'string', 'max:8000'],
            'system_prompt' => ['nullable', 'string', 'max:4000'],
            'action_key' => ['nullable', 'string', 'max:120'],
            'scan_id' => ['nullable', 'string', 'max:120'],
            'target_key' => ['nullable', 'string', 'max:120'],
            'document_text' => ['nullable', 'string', 'max:64000'],
            'selected_text' => ['nullable', 'string', 'max:64000'],
            'page_numbers' => ['nullable', 'array', 'max:50'],
            'page_numbers.*' => ['integer', 'min:1'],
            'scope' => ['nullable', 'string', Rule::enum(ContextScope::class)],
            'pseudonymize_pii' => ['nullable', 'boolean'],
            'consent_by_provider' => ['nullable', 'array'],
            'consent_by_provider.*' => ['array'],
            'sensitive_values' => ['nullable', 'array'],
            'redaction_zones' => ['nullable', 'array'],
        ];
    }
}
