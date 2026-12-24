<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * @api
 */
class OcrCommitUndone
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $targetKey,
        public readonly string $modelType,
        public readonly string $modelId,
        public readonly string $mode,
        public readonly ?string $userId = null,
    ) {}
}
