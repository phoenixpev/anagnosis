<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Phoenixpev\Anagnosis\Data\EnrichmentResult;

/**
 * Contract for deterministic post-extraction lookup and enrichment hooks (v2.0).
 *
 * @api
 */
interface EnrichmentResolver
{
    public function key(): string;

    public function isExternal(): bool;

    /**
     * @param  array<string, mixed>  $context
     */
    public function resolve(mixed $value, array $context): EnrichmentResult;
}
