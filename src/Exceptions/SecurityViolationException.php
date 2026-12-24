<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

/**
 * @api
 */
class SecurityViolationException extends OcrException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'The document failed security validation.',
        public readonly ?string $reason = null,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: 'security_violation',
            httpStatus: 422,
            context: array_filter(['reason' => $reason, ...$context], static fn (mixed $v): bool => $v !== null),
            previous: $previous,
        );
    }
}
