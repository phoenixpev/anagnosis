<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

/**
 * @api
 */
class RedactionVerificationFailedException extends OcrException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly int $remainingGlyphCount = 0,
        string $message = 'Redaction verification failed; the output file was withheld.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: 'redaction_verification_failed',
            httpStatus: 500,
            context: ['remaining_glyph_count' => $remainingGlyphCount, ...$context],
            previous: $previous,
        );
    }
}
