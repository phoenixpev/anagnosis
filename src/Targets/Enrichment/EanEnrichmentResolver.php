<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Enrichment;

use Phoenixpev\Anagnosis\Contracts\EnrichmentResolver;
use Phoenixpev\Anagnosis\Data\EnrichmentResult;
use Phoenixpev\Anagnosis\Targets\ValidationRules\OcrValidChecksum;

/**
 * Offline EAN-8 / EAN-13 normalization and GS1 check-digit enrichment resolver.
 *
 * Performs zero outbound network calls.
 *
 * @api
 */
final class EanEnrichmentResolver implements EnrichmentResolver
{
    public function key(): string
    {
        return 'ean';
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
                source: 'offline_ean',
            );
        }

        $digits = (string) preg_replace('/[\s\-]+/', '', trim((string) $value));
        if ($digits === '') {
            return new EnrichmentResult(
                key: $this->key(),
                found: false,
                value: null,
                metadata: ['valid' => false, 'reason' => 'empty'],
                source: 'offline_ean',
            );
        }

        if (OcrValidChecksum::isValidEan13($digits)) {
            $prefix = substr($digits, 0, 3);

            return new EnrichmentResult(
                key: $this->key(),
                found: true,
                value: $digits,
                metadata: [
                    'valid' => true,
                    'format' => 'ean13',
                    'check_digit' => $digits[12],
                    'gs1_prefix' => $prefix,
                    'gs1_range' => $this->classifyGs1Prefix($prefix),
                    'upc_a' => str_starts_with($digits, '0') ? substr($digits, 1) : null,
                ],
                source: 'offline_ean',
            );
        }

        if (OcrValidChecksum::isValidEan8($digits)) {
            $prefix = substr($digits, 0, 3);

            return new EnrichmentResult(
                key: $this->key(),
                found: true,
                value: $digits,
                metadata: [
                    'valid' => true,
                    'format' => 'ean8',
                    'check_digit' => $digits[7],
                    'gs1_prefix' => $prefix,
                    'gs1_range' => $this->classifyGs1Prefix($prefix),
                    'upc_a' => null,
                ],
                source: 'offline_ean',
            );
        }

        return new EnrichmentResult(
            key: $this->key(),
            found: false,
            value: null,
            metadata: [
                'valid' => false,
                'normalized' => $digits,
                'reason' => 'invalid_checksum_or_format',
            ],
            source: 'offline_ean',
        );
    }

    private function classifyGs1Prefix(string $prefix): string
    {
        $numeric = (int) $prefix;

        if ($numeric >= 0 && $numeric <= 139) {
            return 'GS1 US / Canada';
        }

        if ($numeric >= 200 && $numeric <= 299) {
            return 'Restricted / In-Store';
        }

        if ($numeric >= 300 && $numeric <= 379) {
            return 'GS1 France';
        }

        if ($numeric >= 400 && $numeric <= 440) {
            return 'GS1 Germany';
        }

        if (($numeric >= 450 && $numeric <= 459) || ($numeric >= 490 && $numeric <= 499)) {
            return 'GS1 Japan';
        }

        if ($numeric >= 500 && $numeric <= 509) {
            return 'GS1 UK';
        }

        if ($numeric >= 690 && $numeric <= 699) {
            return 'GS1 China';
        }

        if ($prefix === '977') {
            return 'ISSN Periodicals';
        }

        if ($prefix === '978' || $prefix === '979') {
            return 'Bookland (ISBN)';
        }

        return 'GS1 Assigned';
    }
}
