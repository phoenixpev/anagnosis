<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Phoenixpev\Anagnosis\Enums\ContextScope;

final class SavedPromptRequest extends FormRequest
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
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');

        return [
            'label' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:120'],
            'prompt' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:8000'],
            'default_scope' => ['nullable', 'string', Rule::enum(ContextScope::class)],
        ];
    }
}
