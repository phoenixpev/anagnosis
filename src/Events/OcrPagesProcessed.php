<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Phoenixpev\Anagnosis\Enums\DataLocality;

/**
 * Usage-metering event dispatched once all pages in a scan finish processing.
 *
 * @api
 */
class OcrPagesProcessed
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param  array<string, int|float>  $stageTimingsMs
     */
    public function __construct(
        public readonly string $scanId,
        public readonly int $pageCount,
        public readonly string $driver,
        public readonly DataLocality $dataLocality,
        public readonly ?string $userId = null,
        public readonly ?string $fileHash = null,
        public readonly array $stageTimingsMs = [],
    ) {}
}
