<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class LearnTemplateCorrectionsRequest extends FormRequest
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
            'corrections' => ['required', 'array', 'min:1', 'max:200'],
            'corrections.*.field_key' => ['required', 'string', 'max:120'],
            'corrections.*.corrected_value' => ['required', 'string', 'max:4000'],
            'corrections.*.original_value' => ['nullable', 'string', 'max:4000'],
            'corrections.*.original_bbox' => ['nullable', 'array'],
            'corrections.*.original_bbox.x' => ['required_with:corrections.*.original_bbox', 'numeric', 'between:0,1'],
            'corrections.*.original_bbox.y' => ['required_with:corrections.*.original_bbox', 'numeric', 'between:0,1'],
            'corrections.*.original_bbox.w' => ['required_with:corrections.*.original_bbox', 'numeric', 'between:0,1'],
            'corrections.*.original_bbox.h' => ['required_with:corrections.*.original_bbox', 'numeric', 'between:0,1'],
            'corrections.*.corrected_bbox' => ['nullable', 'array'],
            'corrections.*.corrected_bbox.x' => ['required_with:corrections.*.corrected_bbox', 'numeric', 'between:0,1'],
            'corrections.*.corrected_bbox.y' => ['required_with:corrections.*.corrected_bbox', 'numeric', 'between:0,1'],
            'corrections.*.corrected_bbox.w' => ['required_with:corrections.*.corrected_bbox', 'numeric', 'between:0,1'],
            'corrections.*.corrected_bbox.h' => ['required_with:corrections.*.corrected_bbox', 'numeric', 'between:0,1'],
            'corrections.*.page' => ['nullable', 'integer', 'min:1'],
            'corrections.*.anchor_text' => ['nullable', 'string', 'max:200'],
            'corrections.*.zone_id' => ['nullable', 'string', 'max:120'],
            'corrections.*.context_text' => ['nullable', 'string', 'max:4000'],
            'apply' => ['nullable', 'boolean'],
            'increment_version' => ['nullable', 'boolean'],
        ];
    }
}
