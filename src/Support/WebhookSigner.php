<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Support;

use InvalidArgumentException;

/**
 * Generates and verifies HMAC-SHA256 webhook signatures using the format
 * `t=<unix_timestamp>,v1=<hex_hmac>` with constant-time comparison and
 * replay-window enforcement.
 *
 * @api
 */
final class WebhookSigner
{
    public const string SIGNATURE_HEADER = 'X-Anagnosis-Signature';

    public const int DEFAULT_TOLERANCE_SECONDS = 300;

    private const int MAX_TIMESTAMP_DIGITS = 12;

    public function sign(
        string $payload,
        #[\SensitiveParameter] string $secret,
        ?int $timestamp = null,
    ): string {
        if ($secret === '') {
            throw new InvalidArgumentException('Webhook signing secret must not be empty.');
        }

        $ts = $timestamp ?? time();
        if ($ts < 0) {
            throw new InvalidArgumentException('Webhook signature timestamp must not be negative.');
        }

        $digest = hash_hmac('sha256', "{$ts}.{$payload}", $secret);

        return "t={$ts},v1={$digest}";
    }

    public function verify(
        string $payload,
        string $signatureHeader,
        #[\SensitiveParameter] string $secret,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $now = null,
    ): bool {
        if ($secret === '' || trim($signatureHeader) === '' || $toleranceSeconds < 0) {
            return false;
        }

        $parsed = $this->parseHeader($signatureHeader);
        if ($parsed === null) {
            return false;
        }

        $currentTime = $now ?? time();
        if (abs($currentTime - $parsed['timestamp']) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$parsed['timestamp']}.{$payload}", $secret);
        $matched = false;

        foreach ($parsed['signatures'] as $candidate) {
            if (hash_equals($expected, $candidate)) {
                $matched = true;
            }
        }

        return $matched;
    }

    /**
     * @return array{timestamp: int, signatures: list<string>}|null
     */
    private function parseHeader(string $header): ?array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $segment) {
            $trimmed = trim($segment);
            if ($trimmed === '' || ! str_contains($trimmed, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $trimmed, 2);
            $key = trim($key);
            $value = trim($value);

            if ($key === 't') {
                if (
                    $value === ''
                    || strlen($value) > self::MAX_TIMESTAMP_DIGITS
                    || preg_match('/^\d+$/', $value) !== 1
                ) {
                    return null;
                }

                $parsedTs = (int) $value;
                if ($timestamp !== null && $timestamp !== $parsedTs) {
                    return null;
                }

                $timestamp = $parsedTs;

                continue;
            }

            if ($key === 'v1' && preg_match('/^[0-9a-f]{64}$/i', $value) === 1) {
                $signatures[] = strtolower($value);
            }
        }

        if ($timestamp === null || $signatures === []) {
            return null;
        }

        return [
            'timestamp' => $timestamp,
            'signatures' => $signatures,
        ];
    }
}
