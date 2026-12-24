<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Deterministic, tamper-evident SHA-256 chain-of-custody hasher.
 *
 * Links `file_hash`, `scan_id`, `template_version`, `driver`,
 * `extracted_payload_hash`, `previous_hash`, and `committed_at` inside a
 * canonical JSON preimage to prevent delimiter collisions.
 *
 * @api
 */
final class ChainOfCustodyHasher
{
    private const int SCHEMA_VERSION = 1;

    public function hash(
        string $fileHash,
        string $scanId,
        ?int $templateVersion,
        string $driver,
        string $extractedPayloadHash,
        ?string $previousHash,
        DateTimeInterface|string $committedAt,
    ): string {
        $normalizedPrevious = $previousHash !== null && trim($previousHash) !== ''
            ? strtolower(trim($previousHash))
            : null;

        $canonical = json_encode([
            'v' => self::SCHEMA_VERSION,
            'file_hash' => strtolower(trim($fileHash)),
            'scan_id' => trim($scanId),
            'template_version' => $templateVersion,
            'driver' => strtolower(trim($driver)),
            'extracted_payload_hash' => strtolower(trim($extractedPayloadHash)),
            'previous_hash' => $normalizedPrevious,
            'committed_at' => $this->normalizeTimestamp($committedAt),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash('sha256', $canonical);
    }

    public function verify(
        string $expectedHash,
        string $fileHash,
        string $scanId,
        ?int $templateVersion,
        string $driver,
        string $extractedPayloadHash,
        ?string $previousHash,
        DateTimeInterface|string $committedAt,
    ): bool {
        $normalizedExpected = strtolower(trim($expectedHash));
        if (preg_match('/^[0-9a-f]{64}$/', $normalizedExpected) !== 1) {
            return false;
        }

        $computed = $this->hash(
            fileHash: $fileHash,
            scanId: $scanId,
            templateVersion: $templateVersion,
            driver: $driver,
            extractedPayloadHash: $extractedPayloadHash,
            previousHash: $previousHash,
            committedAt: $committedAt,
        );

        return hash_equals($normalizedExpected, $computed);
    }

    /**
     * Deterministically hash an extracted payload with recursive associative key sorting.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function hashPayload(array $payload): string
    {
        $canonical = $this->canonicalizeArray($payload);
        $encoded = json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash('sha256', $encoded);
    }

    private function normalizeTimestamp(DateTimeInterface|string $committedAt): string
    {
        $utc = new DateTimeZone('UTC');

        if ($committedAt instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($committedAt)
                ->setTimezone($utc)
                ->format('Y-m-d\TH:i:s.u\Z');
        }

        $trimmed = trim($committedAt);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Chain-of-custody committed_at timestamp must not be empty.');
        }

        try {
            $parsed = new DateTimeImmutable($trimmed);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Chain-of-custody committed_at timestamp is invalid.', 0, $e);
        }

        return $parsed->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function canonicalizeArray(array $value): array
    {
        $isList = array_is_list($value);
        $result = [];

        foreach ($value as $k => $v) {
            $result[$k] = is_array($v) ? $this->canonicalizeArray($v) : $v;
        }

        if (! $isList) {
            ksort($result, SORT_STRING);
        }

        return $result;
    }
}
