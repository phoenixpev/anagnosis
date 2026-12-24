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
            'action_key' => ['nullable', 'string', 'max:120'],
            'target_key' => ['nullable', 'string', 'max:120'],
            'selected_text' => ['nullable', 'string', 'max:64000'],
            'page_numbers' => ['nullable', 'array', 'max:50'],
            'page_numbers.*' => ['integer', 'min:1'],
            'scope' => ['nullable', 'string', Rule::enum(ContextScope::class)],
            'pseudonymize_pii' => ['nullable', 'boolean'],
            'consent_by_provider' => ['nullable', 'array', 'max:5'],
            'consent_by_provider.*' => ['array'],
            'consent_by_provider.*.ai_consent_confirmed' => ['nullable', 'boolean'],
            'consent_by_provider.*.ai_consent_provider' => ['nullable', 'string', 'max:64'],
            'consent_by_provider.*.ai_consent_policy_hash' => ['nullable', 'string', 'max:128'],
            'sensitive_values' => ['nullable', 'array', 'max:100'],
            'sensitive_values.*' => ['nullable', 'string', 'max:500'],
            'redaction_zones' => ['nullable', 'array', 'max:100'],
            'redaction_zones.*' => [static function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value)) {
                    if (mb_strlen($value, 'UTF-8') > 500) {
                        $fail("The {$attribute} string may not exceed 500 characters.");
                    }

                    return;
                }

                if (! is_array($value) || count($value) > 10) {
                    $fail("The {$attribute} entry must be a string or a bounded redaction zone array.");

                    return;
                }

                foreach ($value as $key => $entry) {
                    if (is_string($entry) && mb_strlen($entry, 'UTF-8') > 500) {
                        $fail("The {$attribute}.{$key} string may not exceed 500 characters.");

                        return;
                    }

                    if ($key === 'bbox') {
                        if (! is_array($entry) || count($entry) > 4) {
                            $fail("The {$attribute}.bbox must be a bounded coordinate array.");

                            return;
                        }

                        foreach ($entry as $coord) {
                            if (! is_int($coord) && ! is_float($coord) && ! (is_string($coord) && is_numeric($coord) && strlen($coord) <= 32)) {
                                $fail("The {$attribute}.bbox coordinates must be numeric.");

                                return;
                            }
                        }

                        continue;
                    }

                    if ($key !== 'bbox' && is_array($entry)) {
                        $fail("The {$attribute}.{$key} value must not be a nested array.");

                        return;
                    }
                }
            }],
        ];
    }
}
