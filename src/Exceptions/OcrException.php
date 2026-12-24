<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * Base PII-safe exception hierarchy for Anagnosis OCR errors.
 *
 * @api
 */
class OcrException extends \RuntimeException
{
    /** @var array<string, mixed> */
    public readonly array $context;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = '',
        public readonly string $errorCode = 'ocr_error',
        public readonly int $httpStatus = 500,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);

        $this->context = (new LogRedactor())->redact($context);
    }

    /**
     * Expose sanitized context to Laravel's exception reporter.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
        ];
    }
}
