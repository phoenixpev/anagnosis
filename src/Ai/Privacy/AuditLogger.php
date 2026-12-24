<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Models\OcrAuditLog;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Append-only compliance and consent audit logger (Tier 4).
 *
 * Gracefully degrades to a redacted log summary (or no-op) when the optional
 * `ocr_audit_logs` table is not migrated so Tier 1/2/3 apps never crash.
 *
 * @api
 */
final class AuditLogger implements AuditLoggerContract
{
    public const string TABLE = 'ocr_audit_logs';

    public function __construct(
        private readonly LogRedactor $logRedactor = new LogRedactor,
    ) {}

    /**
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
    ): ?string {
        $sanitizedMetadata = $this->logRedactor->redact($metadata);
        $ipHash = $this->hashIpAddress($ipAddress);
        $ownerType = $owner?->getMorphClass();
        $ownerKey = $owner?->getKey();
        $ownerId = is_int($ownerKey) || is_string($ownerKey) ? (string) $ownerKey : null;

        if (! $this->auditTableAvailable()) {
            $this->logFallbackSummary(
                action: $action,
                locality: $locality,
                driver: $driver,
                aiProvider: $aiProvider,
                consentPolicyHash: $consentPolicyHash,
                fileHash: $fileHash,
                payloadScope: $payloadScope,
                estimatedTokens: $estimatedTokens,
                userId: $userId,
                metadata: $sanitizedMetadata,
            );

            return null;
        }

        try {
            $entry = new OcrAuditLog;
            $entry->id = (string) Str::uuid();
            $entry->user_id = $userId;
            $entry->owner_type = $ownerType;
            $entry->owner_id = $ownerId;
            $entry->action = $action;
            $entry->driver = $driver;
            $entry->ai_provider = $aiProvider;
            $entry->data_locality = $locality;
            $entry->consent_accepted_at = $consentAcceptedAt !== null
                ? CarbonImmutable::instance($consentAcceptedAt)
                : null;
            $entry->consent_policy_hash = $consentPolicyHash;
            $entry->file_hash = $fileHash;
            $entry->payload_scope = $payloadScope;
            $entry->estimated_tokens = $estimatedTokens;
            $entry->ip_hash = $ipHash;
            $entry->metadata = $sanitizedMetadata !== [] ? $sanitizedMetadata : null;
            $entry->created_at = CarbonImmutable::now();
            $entry->save();

            return $entry->id;
        } catch (\Throwable) {
            $this->logFallbackSummary(
                action: $action,
                locality: $locality,
                driver: $driver,
                aiProvider: $aiProvider,
                consentPolicyHash: $consentPolicyHash,
                fileHash: $fileHash,
                payloadScope: $payloadScope,
                estimatedTokens: $estimatedTokens,
                userId: $userId,
                metadata: $sanitizedMetadata,
            );

            return null;
        }
    }

    private function auditTableAvailable(): bool
    {
        if (Facade::getFacadeApplication() === null) {
            return false;
        }

        try {
            $connection = OcrSchema::connection();

            return Schema::connection($connection)->hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    private function hashIpAddress(?string $ipAddress): ?string
    {
        if ($ipAddress === null || $ipAddress === '') {
            return null;
        }

        $appKey = null;
        if (Facade::getFacadeApplication() !== null) {
            try {
                $rawKey = config('app.key');
                $appKey = is_string($rawKey) && $rawKey !== '' ? $rawKey : null;
            } catch (\Throwable) {
                $appKey = null;
            }
        }

        return $appKey !== null
            ? hash_hmac('sha256', $ipAddress, $appKey)
            : hash('sha256', $ipAddress);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function logFallbackSummary(
        AuditAction $action,
        DataLocality $locality,
        ?string $driver,
        ?string $aiProvider,
        ?string $consentPolicyHash,
        ?string $fileHash,
        ?string $payloadScope,
        ?int $estimatedTokens,
        ?string $userId,
        array $metadata,
    ): void {
        if (Facade::getFacadeApplication() === null) {
            return;
        }

        try {
            $shouldRedact = (bool) config('ocr.security.redact_logs', true);
            $channel = config('ocr.security.log_channel');

            $payload = [
                'action' => $action->value,
                'data_locality' => $locality->value,
                'driver' => $driver,
                'ai_provider' => $aiProvider,
                'consent_policy_hash' => $consentPolicyHash,
                'file_hash' => $fileHash,
                'payload_scope' => $payloadScope,
                'estimated_tokens' => $estimatedTokens,
                'user_id' => $userId,
                'metadata' => $shouldRedact ? $this->logRedactor->redact($metadata) : $metadata,
            ];

            $filtered = array_filter($payload, static fn (mixed $v): bool => $v !== null);

            if (is_string($channel) && $channel !== '') {
                Log::channel($channel)->info('anagnosis.audit_summary', $filtered);
            } else {
                Log::info('anagnosis.audit_summary', $filtered);
            }
        } catch (\Throwable) {
            // Silently no-op when logging infrastructure is unavailable in Tier 1/2/3 runtimes.
        }
    }
}
