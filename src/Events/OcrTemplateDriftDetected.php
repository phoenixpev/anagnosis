<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * @api
 */
class OcrTemplateDriftDetected
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param  list<string>  $driftedFields
     */
    public function __construct(
        public readonly string $templateId,
        public readonly string $templateSlug,
        public readonly float $manualOverrideRate,
        public readonly float $threshold,
        public readonly array $driftedFields = [],
    ) {}
}
