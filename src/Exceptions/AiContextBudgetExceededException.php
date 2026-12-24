<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

/**
 * @api
 */
class AiContextBudgetExceededException extends OcrException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly int $estimatedTokens,
        public readonly int $maxContextTokens,
        string $message = 'The selected content exceeds the provider context budget.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: 'ai_context_budget_exceeded',
            httpStatus: 422,
            context: [
                'estimated_tokens' => $estimatedTokens,
                'max_context_tokens' => $maxContextTokens,
                ...$context,
            ],
            previous: $previous,
        );
    }

    /**
     * @return array{code: string, message: string, estimated_tokens: int, max_context_tokens: int}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'estimated_tokens' => $this->estimatedTokens,
            'max_context_tokens' => $this->maxContextTokens,
        ];
    }
}
