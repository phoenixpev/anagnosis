<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * @api
 */
class OcrRecordPendingApproval
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $targetKey,
        public readonly string $extractionId,
        public readonly ?string $scanId = null,
        public readonly ?string $userId = null,
    ) {}
}
