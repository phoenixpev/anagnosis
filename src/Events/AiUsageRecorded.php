<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Phoenixpev\Anagnosis\Enums\DataLocality;

/**
 * @api
 */
class AiUsageRecorded
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly DataLocality $dataLocality,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly ?string $actionKey = null,
        public readonly ?string $userId = null,
        public readonly ?string $scanId = null,
    ) {}
}
