<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Enums\OcrProfile;

/**
 * @api
 */
class OcrStarted
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $scanId,
        public readonly string $driver,
        public readonly OcrProfile $profile,
        public readonly DataLocality $dataLocality,
        public readonly ?string $userId = null,
        public readonly ?string $fileHash = null,
    ) {}
}
