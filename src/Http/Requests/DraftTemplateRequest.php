<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class DraftTemplateRequest extends FormRequest
{
    public const int MAX_TARGET_SCHEMA_BYTES = 16384;

    public const int MAX_TARGET_SCHEMA_DEPTH = 8;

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
            'target_schema' => [
                'nullable',
                'array',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    try {
                        $encoded = json_encode($value, JSON_THROW_ON_ERROR, self::MAX_TARGET_SCHEMA_DEPTH);
                    } catch (\JsonException) {
                        $fail("The {$attribute} field exceeds maximum nesting depth or contains invalid JSON data.");

                        return;
                    }

                    if (strlen($encoded) > self::MAX_TARGET_SCHEMA_BYTES) {
                        $fail("The {$attribute} field must not exceed ".self::MAX_TARGET_SCHEMA_BYTES.' bytes when serialized.');
                    }
                },
            ],
            'name' => ['nullable', 'string', 'max:191'],
            'slug' => ['nullable', 'string', 'max:120'],
            'provider' => ['nullable', 'string', 'max:64'],
            'ai_consent_confirmed' => ['nullable', 'boolean'],
            'ai_consent_provider' => ['nullable', 'string', 'max:64'],
            'ai_consent_policy_hash' => ['nullable', 'string', 'max:128'],
            'pseudonymize_pii' => ['nullable', 'boolean'],
            'sensitive_values' => ['nullable', 'array'],
            'redaction_zones' => ['nullable', 'array'],
        ];
    }
}
