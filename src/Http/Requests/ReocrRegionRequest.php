<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ReocrRegionRequest extends FormRequest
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
            'page' => ['nullable', 'integer', 'min:1'],
            'bbox' => ['nullable', 'array'],
            'bbox.x' => ['required_with:bbox', 'numeric', 'min:0', 'max:1'],
            'bbox.y' => ['required_with:bbox', 'numeric', 'min:0', 'max:1'],
            'bbox.w' => ['required_with:bbox', 'numeric', 'gt:0', 'max:1'],
            'bbox.h' => ['required_with:bbox', 'numeric', 'gt:0', 'max:1'],
            'x' => ['required_without:bbox', 'numeric', 'min:0', 'max:1'],
            'y' => ['required_without:bbox', 'numeric', 'min:0', 'max:1'],
            'w' => ['required_without:bbox', 'numeric', 'gt:0', 'max:1'],
            'h' => ['required_without:bbox', 'numeric', 'gt:0', 'max:1'],
            'driver' => ['nullable', 'string', 'max:64'],
            'languages' => ['nullable', 'array', 'max:10'],
            'languages.*' => ['string', 'max:16'],
            'dpi' => ['nullable', 'integer', 'min:72', 'max:1200'],
            'oem' => ['nullable', 'integer', 'min:0', 'max:3'],
            'psm' => ['nullable', 'integer', 'min:0', 'max:13'],
            'fixture_key' => ['nullable', 'string', 'max:191'],
            'overrides' => ['nullable', 'array'],
            'overrides.driver' => ['nullable', 'string', 'max:64'],
            'overrides.languages' => ['nullable', 'array', 'max:10'],
            'overrides.languages.*' => ['string', 'max:16'],
            'overrides.dpi' => ['nullable', 'integer', 'min:72', 'max:1200'],
            'overrides.oem' => ['nullable', 'integer', 'min:0', 'max:3'],
            'overrides.psm' => ['nullable', 'integer', 'min:0', 'max:13'],
            'overrides.fixture_key' => ['nullable', 'string', 'max:191'],
        ];
    }
}
