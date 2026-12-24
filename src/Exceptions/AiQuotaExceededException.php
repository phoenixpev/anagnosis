<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

/**
 * @api
 */
class AiQuotaExceededException extends OcrException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'Daily AI usage quota reached.',
        public readonly ?string $quotaType = null,
        public readonly ?int $limit = null,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: 'ai_quota_exceeded',
            httpStatus: 429,
            context: array_filter([
                'quota_type' => $quotaType,
                'limit' => $limit,
                ...$context,
            ], static fn (mixed $v): bool => $v !== null),
            previous: $previous,
        );
    }
}
