<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

/**
 * @api
 */
class OptimisticLockConflictException extends OcrException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'This item was updated by another reviewer. Reload the latest version before saving.',
        public readonly ?string $lockedBy = null,
        public readonly ?int $expectedVersion = null,
        public readonly ?int $currentVersion = null,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: 'optimistic_lock_conflict',
            httpStatus: 409,
            context: array_filter([
                'locked_by' => $lockedBy,
                'expected_version' => $expectedVersion,
                'current_version' => $currentVersion,
                ...$context,
            ], static fn (mixed $v): bool => $v !== null),
            previous: $previous,
        );
    }

    /**
     * @return array{code: string, message: string, locked_by?: string, expected_version?: int, current_version?: int, version_lock?: int}
     */
    public function toArray(): array
    {
        $payload = [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
        ];

        if ($this->lockedBy !== null) {
            $payload['locked_by'] = $this->lockedBy;
        }

        if ($this->expectedVersion !== null) {
            $payload['expected_version'] = $this->expectedVersion;
        }

        if ($this->currentVersion !== null) {
            $payload['current_version'] = $this->currentVersion;
            $payload['version_lock'] = $this->currentVersion;
        }

        return $payload;
    }
}
