<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;

/**
 * @api
 */
class OcrTemplateSaved
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly OcrTemplateData $template,
        public readonly bool $wasRecentlyCreated,
        public readonly ?string $userId = null,
    ) {}
}
