<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class GdprEraseRequest extends FormRequest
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
            'confirm' => ['required', 'boolean'],
            'anonymize_audit_logs' => ['nullable', 'boolean'],
        ];
    }
}
