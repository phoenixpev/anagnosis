<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * @api
 */
class OcrLowConfidenceDetected
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $scanId,
        public readonly float $averageConfidence,
        public readonly float $threshold,
        public readonly ?int $pageNumber = null,
        public readonly ?string $fieldPath = null,
    ) {}
}
