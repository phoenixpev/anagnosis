<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Phoenixpev\Anagnosis\Models\OcrAuditLog;

/**
 * Formats Tier 4 append-only audit log entries cleanly.
 */
final class AuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var OcrAuditLog $entry */
        $entry = $this->resource;

        return [
            'id' => $entry->id,
            'user_id' => $entry->user_id,
            'owner_type' => $entry->owner_type,
            'owner_id' => $entry->owner_id,
            'action' => $entry->action->value,
            'driver' => $entry->driver,
            'ai_provider' => $entry->ai_provider,
            'data_locality' => $entry->data_locality->value,
            'consent_accepted_at' => $entry->consent_accepted_at?->toIso8601String(),
            'consent_policy_hash' => $entry->consent_policy_hash,
            'file_hash' => $entry->file_hash,
            'payload_scope' => $entry->payload_scope,
            'estimated_tokens' => $entry->estimated_tokens,
            'ip_hash' => $entry->ip_hash,
            'metadata' => $entry->metadata,
            'created_at' => $entry->created_at?->toIso8601String(),
        ];
    }
}
