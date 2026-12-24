<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

/**
 * Thrown with HTTP 403 when a fallback attempts to escalate to a lower-privacy locality
 * or require consent that the primary provider did not require.
 *
 * @api
 */
class PrivacyBoundaryEscalationException extends OcrException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'Cannot silently fall back to a lower-privacy locality.',
        public readonly ?string $primaryProvider = null,
        public readonly ?string $fallbackProvider = null,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: 'privacy_boundary_escalation',
            httpStatus: 403,
            context: array_filter([
                'primary_provider' => $primaryProvider,
                'fallback_provider' => $fallbackProvider,
                ...$context,
            ], static fn (mixed $v): bool => $v !== null),
            previous: $previous,
        );
    }
}
