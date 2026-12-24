<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

/**
 * @api
 */
class BinaryNotFoundException extends OcrException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $binary,
        ?string $message = null,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message ?? "Required OCR binary '{$binary}' was not found.",
            errorCode: 'binary_not_found',
            httpStatus: 503,
            context: ['binary' => $binary, ...$context],
            previous: $previous,
        );
    }

    /**
     * @return array{code: string, message: string, binary: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'binary' => $this->binary,
        ];
    }
}
