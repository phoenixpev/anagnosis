<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\TemplateMode;

final class UpdateTemplateRequest extends FormRequest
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
            'slug' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9_-]{0,119}$/'],
            'name' => ['sometimes', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:2000'],
            'parent_template_id' => ['nullable', 'string', 'max:64'],
            'target_key' => ['nullable', 'string', 'max:120'],
            'ocr_profile' => ['nullable', 'string', Rule::enum(OcrProfile::class)],
            'mode' => ['nullable', 'string', Rule::enum(TemplateMode::class)],
            'schema_version' => ['nullable', 'integer', 'min:1'],
            'definition' => ['sometimes', 'array'],
            'definition.zones' => ['sometimes', 'array', 'max:500'],
            'filename_pattern' => ['nullable', 'string', 'max:255'],
            'auto_tags' => ['nullable', 'array', 'max:50'],
            'auto_tags.*' => ['string', 'max:64'],
            'auto_approve_config' => ['nullable', 'array'],
            'is_active' => ['nullable', 'boolean'],
            'sample_texts' => ['nullable', 'array'],
        ];
    }
}
