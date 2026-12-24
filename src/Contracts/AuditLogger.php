<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;

/**
 * Contract for append-only compliance and consent audit logging (Tier 4).
 *
 * @api
 */
interface AuditLogger
{
    /**
     * Persist an audit entry if Tier 4 auditing is available and return its UUID, or null otherwise.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function log(
        AuditAction $action,
        DataLocality $locality,
        ?string $driver = null,
        ?string $aiProvider = null,
        ?\DateTimeInterface $consentAcceptedAt = null,
        ?string $consentPolicyHash = null,
        ?string $fileHash = null,
        ?string $payloadScope = null,
        ?int $estimatedTokens = null,
        ?string $userId = null,
        ?Model $owner = null,
        ?string $ipAddress = null,
        array $metadata = [],
    ): ?string;
}
