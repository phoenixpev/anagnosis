<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class GuestUploadRequest extends FormRequest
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
        $rawMax = config('ocr.limits.max_file_size_kb', 25600);
        $maxKb = is_int($rawMax) || is_numeric($rawMax) ? max(1, (int) $rawMax) : 25600;

        return [
            'file' => ['required', 'file', 'max:'.$maxKb],
        ];
    }
}
