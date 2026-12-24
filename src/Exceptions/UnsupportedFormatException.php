<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

/**
 * @api
 */
class UnsupportedFormatException extends OcrException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'The uploaded file format is not supported.',
        public readonly ?string $mimeType = null,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: 'unsupported_format',
            httpStatus: 415,
            context: array_filter(['mime_type' => $mimeType, ...$context], static fn (mixed $v): bool => $v !== null),
            previous: $previous,
        );
    }
}
