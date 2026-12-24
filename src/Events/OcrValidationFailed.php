<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * @api
 */
class OcrValidationFailed
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param  array<string, list<string>>                                $errors
     * @param  array<string, list<array{code: string, message: string}>>  $warnings
     */
    public function __construct(
        public readonly string $targetKey,
        public readonly ?string $scanId,
        public readonly array $errors,
        public readonly array $warnings = [],
        public readonly ?string $userId = null,
    ) {}
}
