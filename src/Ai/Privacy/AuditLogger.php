<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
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
 * `ocr_audit_logs` table is not migrated so Tier 1/2/3 apps never crash, while
 * logging Tier 4 database write failures distinctly at ERROR level.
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
        #[\SensitiveParameter] ?string $ipAddress = null,
        array $metadata = [],
    ): ?string {
        $sanitizedMetadata = $this->logRedactor->redact($metadata);
        $ipHash = $this->hashIpAddress($ipAddress);
        $ownerType = $owner?->getMorphClass();
        $ownerKey = $owner?->getKey();
        $ownerId = is_int($ownerKey) || is_string($ownerKey) ? (string) $ownerKey : null;

        $tableStatus = $this->auditTableStatus();
        if ($tableStatus['status'] !== 'available') {
            $isDbFailure = $tableStatus['status'] === 'db_check_failed';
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
                level: $isDbFailure ? 'error' : 'info',
                fallbackReason: $isDbFailure ? 'db_write_failed' : 'table_missing',
                exceptionClass: $tableStatus['exception_class'],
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
        } catch (\Throwable $e) {
            $isMissingTable = $this->isMissingTableException($e);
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
                level: $isMissingTable ? 'info' : 'error',
                fallbackReason: $isMissingTable ? 'table_missing' : 'db_write_failed',
                exceptionClass: $isMissingTable ? null : $e::class,
            );

            return null;
        }
    }

    /**
     * @return array{status: 'available'|'table_missing'|'db_check_failed', exception_class: ?string}
     */
    private function auditTableStatus(): array
    {
        if (Facade::getFacadeApplication() === null) {
            return ['status' => 'table_missing', 'exception_class' => null];
        }

        try {
            $connection = OcrSchema::connection();

            return [
                'status' => Schema::connection($connection)->hasTable(self::TABLE) ? 'available' : 'table_missing',
                'exception_class' => null,
            ];
        } catch (\Throwable $e) {
            if ($this->isMissingTableException($e)) {
                return ['status' => 'table_missing', 'exception_class' => null];
            }

            return ['status' => 'db_check_failed', 'exception_class' => $e::class];
        }
    }

    private function isMissingTableException(\Throwable $e): bool
    {
        if (! $e instanceof QueryException) {
            return false;
        }

        $sqlState = $e->errorInfo[0] ?? null;
        if (is_string($sqlState) && in_array($sqlState, ['42S02', '42P01'], true)) {
            return true;
        }

        $message = strtolower($e->getMessage());

        return str_contains($message, 'no such table')
            || str_contains($message, "doesn't exist")
            || str_contains($message, 'does not exist');
    }

    private function hashIpAddress(#[\SensitiveParameter] ?string $ipAddress): ?string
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

        if ($appKey !== null) {
            return hash_hmac('sha256', $ipAddress, $appKey);
        }

        $this->logWarning('anagnosis.audit_hmac_key_missing', [
            'reason' => 'empty_app_key',
            'fallback' => 'unkeyed_sha256',
        ]);

        return hash('sha256', $ipAddress);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  'info'|'error'  $level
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
        string $level,
        string $fallbackReason,
        ?string $exceptionClass,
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
                'fallback_reason' => $fallbackReason,
                'exception_class' => $exceptionClass,
                'metadata' => $shouldRedact ? $this->logRedactor->redact($metadata) : $metadata,
            ];

            $filtered = array_filter($payload, static fn (mixed $v): bool => $v !== null);

            if (is_string($channel) && $channel !== '') {
                $level === 'error'
                    ? Log::channel($channel)->error('anagnosis.audit_summary', $filtered)
                    : Log::channel($channel)->info('anagnosis.audit_summary', $filtered);
            } else {
                $level === 'error'
                    ? Log::error('anagnosis.audit_summary', $filtered)
                    : Log::info('anagnosis.audit_summary', $filtered);
            }
        } catch (\Throwable) {
            // Silently no-op when logging infrastructure is unavailable in Tier 1/2/3 runtimes.
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        if (Facade::getFacadeApplication() === null) {
            return;
        }

        try {
            $channel = config('ocr.security.log_channel');
            $sanitized = $this->logRedactor->redact($context);

            if (is_string($channel) && $channel !== '') {
                Log::channel($channel)->warning($message, $sanitized);
            } else {
                Log::warning($message, $sanitized);
            }
        } catch (\Throwable) {
            // Never let logging failures disrupt audit hashing.
        }
    }
}
