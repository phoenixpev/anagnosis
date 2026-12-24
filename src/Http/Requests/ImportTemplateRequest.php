<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ImportTemplateRequest extends FormRequest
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
            'pack' => ['nullable', 'required_without_all:pack_json,file,format'],
            'pack_json' => ['nullable', 'string'],
            'file' => ['nullable', 'file', 'mimes:json,txt', 'max:2048'],
            'format' => ['nullable', 'string'],
            'schema_version' => ['nullable', 'integer'],
            'exported_at' => ['nullable', 'string'],
            'templates' => ['nullable', 'array'],
        ];
    }
}
