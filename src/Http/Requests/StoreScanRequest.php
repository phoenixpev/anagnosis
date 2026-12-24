<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\PdfTextLayerMode;

final class StoreScanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('preprocess_overrides'))) {
            $decoded = json_decode((string) $this->input('preprocess_overrides'), true);
            if (is_array($decoded)) {
                $this->merge(['preprocess_overrides' => $decoded]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxKb = config('ocr.limits.max_file_size_kb', 25600);
        $safeMaxKb = is_int($maxKb) || is_numeric($maxKb) ? max(1, (int) $maxKb) : 25600;

        return [
            'file' => ['nullable', 'file', 'max:'.$safeMaxKb, 'required_without_all:files,browser_result'],
            'files' => ['nullable', 'array', 'max:25'],
            'files.*' => ['file', 'max:'.$safeMaxKb],
            'driver' => ['nullable', 'string', 'max:64'],
            'profile' => ['nullable', 'string', Rule::enum(OcrProfile::class)],
            'languages' => ['nullable', 'array', 'max:10'],
            'languages.*' => ['string', 'max:16'],
            'pdf_text_layer_mode' => ['nullable', 'string', Rule::enum(PdfTextLayerMode::class)],
            'pdf_password' => ['nullable', 'string', 'max:256'],
            'target_key' => ['nullable', 'string', 'max:120'],
            'template_id' => ['nullable', 'string', 'max:120'],
            'deferred' => ['nullable', 'boolean'],
            'async' => ['nullable', 'boolean'],
            'fixture_key' => ['nullable', 'string', 'max:191'],
            'preprocess_overrides' => ['nullable', 'array'],
            'browser_result' => ['nullable'],
            'zero_server_image' => ['nullable', 'boolean'],
            'original_filename' => ['nullable', 'string', 'max:255'],
            'ai_consent_confirmed' => ['nullable', 'boolean'],
            'ai_consent_provider' => ['nullable', 'string', 'max:120'],
            'ai_consent_policy_hash' => ['nullable', 'string', 'max:128'],
        ];
    }
}
