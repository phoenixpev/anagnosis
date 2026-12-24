<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Enums\DataLocality;

/**
 * @api
 */
class AiOcrConsentGranted
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $provider,
        public readonly DataLocality $dataLocality,
        public readonly string $consentPolicyHash,
        public readonly ContextScope $scope,
        public readonly ?string $userId = null,
        public readonly ?string $scanId = null,
    ) {}
}
