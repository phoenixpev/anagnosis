<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Phoenixpev\Anagnosis\Enums\ContextScope;

final class AiAssistRequest extends FormRequest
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
            'provider' => ['nullable', 'string', 'max:64'],
            'action_key' => ['nullable', 'string', 'max:120'],
            'prompt' => ['nullable', 'string', 'max:8000'],
            'scope' => ['nullable', 'string', Rule::enum(ContextScope::class)],
            'selected_text' => ['nullable', 'string', 'max:32000'],
            'page_numbers' => ['nullable', 'array', 'max:50'],
            'page_numbers.*' => ['integer', 'min:1'],
            'target_key' => ['nullable', 'string', 'max:120'],
            'pseudonymize_pii' => ['nullable', 'boolean'],
            'stream' => ['nullable', 'boolean'],
            'ai_consent_confirmed' => ['nullable', 'boolean'],
            'ai_consent_provider' => ['nullable', 'string', 'max:64'],
            'ai_consent_policy_hash' => ['nullable', 'string', 'max:128'],
            'sensitive_values' => ['nullable', 'array'],
            'redaction_zones' => ['nullable', 'array'],
        ];
    }
}
