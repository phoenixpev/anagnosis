<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * @api
 */
class OcrFailed
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $scanId,
        public readonly string $driver,
        public readonly string $errorCode,
        public readonly string $message,
        public readonly ?string $userId = null,
    ) {}
}
