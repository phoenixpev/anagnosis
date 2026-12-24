<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Phoenixpev\Anagnosis\Enums\PageSourceType;

/**
 * @api
 */
class OcrPageProcessed
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $scanId,
        public readonly int $pageNumber,
        public readonly int $totalPages,
        public readonly float $averageConfidence,
        public readonly PageSourceType $sourceType,
        public readonly bool $isBlankCandidate = false,
    ) {}
}
