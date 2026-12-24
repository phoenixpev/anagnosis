<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use DateTimeInterface;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * PII-safe event dispatched when a scheduled OCR date trigger becomes due.
 *
 * @api
 */
class OcrDateTriggerFired
{
    use Dispatchable;
    use SerializesModels;

    public readonly string $dueDate;

    /** @var array<string, mixed> */
    public readonly array $metadata;

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public readonly string $triggerId,
        public readonly string $fieldKey,
        DateTimeInterface|string $dueDate,
        public readonly int $offsetDays,
        public readonly ?string $documentId = null,
        public readonly ?string $extractionId = null,
        public readonly ?string $modelType = null,
        public readonly string|int|null $modelId = null,
        array $metadata = [],
    ) {
        $this->dueDate = $dueDate instanceof DateTimeInterface
            ? $dueDate->format('Y-m-d')
            : trim($dueDate);
        $this->metadata = (new LogRedactor)->redact($metadata);
    }
}
