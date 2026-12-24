<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * @api
 */
class OcrTemplateApplied
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param  array<string, mixed>  $extractedFields
     */
    public function __construct(
        public readonly string $scanId,
        public readonly string $templateId,
        public readonly int $templateVersion,
        public readonly string $matchDecision,
        public readonly array $extractedFields = [],
        public readonly ?string $userId = null,
    ) {}
}
