<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Enrichment;

use Phoenixpev\Anagnosis\Contracts\EnrichmentResolver;
use Phoenixpev\Anagnosis\Data\EnrichmentResult;
use Phoenixpev\Anagnosis\Support\PiiDetector;
use Phoenixpev\Anagnosis\Targets\ValidationRules\OcrValidChecksum;

/**
 * Offline IBAN (mod-97) and Luhn (mod-10) checksum enrichment resolver.
 *
 * Returns masked previews for IBANs and card-length Luhn sequences to prevent
 * raw financial identifier leakage. Performs zero outbound network calls.
 *
 * @api
 */
final class ChecksumEnrichmentResolver implements EnrichmentResolver
{
    public function __construct(
        private readonly PiiDetector $piiDetector = new PiiDetector,
    ) {}

    public function key(): string
    {
        return 'checksum';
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
                source: 'offline_checksum',
            );
        }

        $compact = strtoupper((string) preg_replace('/[\s\-]+/', '', trim((string) $value)));
        if ($compact === '') {
            return new EnrichmentResult(
                key: $this->key(),
                found: false,
                value: null,
                metadata: ['valid' => false, 'reason' => 'empty'],
                source: 'offline_checksum',
            );
        }

        $algorithm = is_string($context['algorithm'] ?? null)
            ? strtolower(trim($context['algorithm']))
            : $this->detectAlgorithm($compact);

        $luhnMin = is_int($context['luhn_min_length'] ?? null) ? max(2, $context['luhn_min_length']) : 2;
        $luhnMax = is_int($context['luhn_max_length'] ?? null) ? max($luhnMin, $context['luhn_max_length']) : 19;

        if ($algorithm === 'iban') {
            $valid = OcrValidChecksum::isValidIban($compact);
            $masked = $this->piiDetector->mask('iban', $compact);

            return new EnrichmentResult(
                key: $this->key(),
                found: $valid,
                value: $valid ? $masked : null,
                metadata: [
                    'valid' => $valid,
                    'algorithm' => 'iban',
                    'mod' => 97,
                    'country' => strlen($compact) >= 2 && ctype_alpha(substr($compact, 0, 2)) ? substr($compact, 0, 2) : null,
                    'length' => strlen($compact),
                    'masked' => $masked,
                ],
                source: 'offline_checksum',
            );
        }

        if ($algorithm === 'luhn') {
            $valid = OcrValidChecksum::isValidLuhn($compact, $luhnMin, $luhnMax);
            $isCardLength = strlen($compact) >= 13 && strlen($compact) <= 19;
            $masked = $isCardLength ? $this->piiDetector->mask('payment_card', $compact) : $compact;

            return new EnrichmentResult(
                key: $this->key(),
                found: $valid,
                value: $valid ? $masked : null,
                metadata: [
                    'valid' => $valid,
                    'algorithm' => 'luhn',
                    'mod' => 10,
                    'country' => null,
                    'length' => strlen($compact),
                    'masked' => $masked,
                ],
                source: 'offline_checksum',
            );
        }

        return new EnrichmentResult(
            key: $this->key(),
            found: false,
            value: null,
            metadata: [
                'valid' => false,
                'algorithm' => $algorithm,
                'reason' => 'unsupported_algorithm',
            ],
            source: 'offline_checksum',
        );
    }

    private function detectAlgorithm(string $compact): string
    {
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $compact) === 1) {
            return 'iban';
        }

        return 'luhn';
    }
}
