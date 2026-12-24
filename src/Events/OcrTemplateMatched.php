<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Phoenixpev\Anagnosis\Data\TemplateMatchResult;

/**
 * @api
 */
class OcrTemplateMatched
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $scanId,
        public readonly TemplateMatchResult $match,
        public readonly ?string $userId = null,
    ) {}
}
