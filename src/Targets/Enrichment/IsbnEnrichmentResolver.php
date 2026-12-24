<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Enrichment;

use Phoenixpev\Anagnosis\Contracts\EnrichmentResolver;
use Phoenixpev\Anagnosis\Data\EnrichmentResult;
use Phoenixpev\Anagnosis\Targets\ValidationRules\OcrValidChecksum;

/**
 * Offline ISBN-10 / ISBN-13 normalization and check-digit enrichment resolver.
 *
 * Performs zero outbound network calls.
 *
 * @api
 */
final class IsbnEnrichmentResolver implements EnrichmentResolver
{
    public function key(): string
    {
        return 'isbn';
    }

    public function isExternal(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function resolve(mixed $value, array $context): EnrichmentResult
    {
        if (! is_string($value) && ! is_int($value)) {
            return new EnrichmentResult(
                key: $this->key(),
                found: false,
                value: null,
                metadata: ['valid' => false, 'reason' => 'invalid_type'],
                source: 'offline_isbn',
            );
        }

        $normalized = strtoupper((string) preg_replace('/[\s\-]+/', '', trim((string) $value)));
        if ($normalized === '') {
            return new EnrichmentResult(
                key: $this->key(),
                found: false,
                value: null,
                metadata: ['valid' => false, 'reason' => 'empty'],
                source: 'offline_isbn',
            );
        }

        if (OcrValidChecksum::isValidIsbn10($normalized)) {
            $isbn13 = $this->isbn10ToIsbn13($normalized);

            return new EnrichmentResult(
                key: $this->key(),
                found: true,
                value: $isbn13,
                metadata: [
                    'valid' => true,
                    'format' => 'isbn10',
                    'normalized' => $normalized,
                    'isbn10' => $normalized,
                    'isbn13' => $isbn13,
                    'prefix' => '978',
                    'check_digit' => $normalized[9],
                ],
                source: 'offline_isbn',
            );
        }

        if (OcrValidChecksum::isValidIsbn13($normalized)) {
            $isbn10 = str_starts_with($normalized, '978') ? $this->isbn13ToIsbn10($normalized) : null;

            return new EnrichmentResult(
                key: $this->key(),
                found: true,
                value: $normalized,
                metadata: [
                    'valid' => true,
                    'format' => 'isbn13',
                    'normalized' => $normalized,
                    'isbn10' => $isbn10,
                    'isbn13' => $normalized,
                    'prefix' => substr($normalized, 0, 3),
                    'check_digit' => $normalized[12],
                ],
                source: 'offline_isbn',
            );
        }

        return new EnrichmentResult(
            key: $this->key(),
            found: false,
            value: null,
            metadata: [
                'valid' => false,
                'normalized' => $normalized,
                'reason' => 'invalid_checksum_or_format',
            ],
            source: 'offline_isbn',
        );
    }

    private function isbn10ToIsbn13(string $isbn10): string
    {
        $body = '978'.substr($isbn10, 0, 9);
        $sum = 0;

        for ($i = 0; $i < 12; $i++) {
            $weight = ($i % 2) === 0 ? 1 : 3;
            $sum += ((int) $body[$i]) * $weight;
        }

        $checkDigit = (10 - ($sum % 10)) % 10;

        return $body.$checkDigit;
    }

    private function isbn13ToIsbn10(string $isbn13): string
    {
        $body = substr($isbn13, 3, 9);
        $sum = 0;

        for ($i = 0; $i < 9; $i++) {
            $sum += ((int) $body[$i]) * (10 - $i);
        }

        $remainder = (11 - ($sum % 11)) % 11;
        $checkChar = $remainder === 10 ? 'X' : (string) $remainder;

        return $body.$checkChar;
    }
}
