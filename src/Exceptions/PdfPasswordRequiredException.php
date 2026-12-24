<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

/**
 * @api
 */
class PdfPasswordRequiredException extends OcrException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly ?string $scanId = null,
        string $message = 'This PDF is password protected.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: 'pdf_password_required',
            httpStatus: 422,
            context: array_filter(['scan_id' => $scanId, ...$context], static fn (mixed $v): bool => $v !== null),
            previous: $previous,
        );
    }

    /**
     * @return array{code: string, message: string, scan_id?: string}
     */
    public function toArray(): array
    {
        $payload = [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
        ];

        if ($this->scanId !== null) {
            $payload['scan_id'] = $this->scanId;
        }

        return $payload;
    }
}
