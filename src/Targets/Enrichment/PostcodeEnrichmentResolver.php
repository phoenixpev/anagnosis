<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Enrichment;

use Phoenixpev\Anagnosis\Contracts\EnrichmentResolver;
use Phoenixpev\Anagnosis\Data\EnrichmentResult;

/**
 * Offline UK / US / EU postal code format normalization and validation resolver.
 *
 * Performs zero outbound network calls.
 *
 * @api
 */
final class PostcodeEnrichmentResolver implements EnrichmentResolver
{
    private const string UK_PATTERN = '/^(GIR0AA|(?:[A-PR-UWYZ][0-9]{1,2}|[A-PR-UWYZ][A-HK-Y][0-9]{1,2}|[A-PR-UWYZ][0-9][A-HJKPSTUW]|[A-PR-UWYZ][A-HK-Y][0-9][ABEHMNPRVWXY])[0-9][ABD-HJLNP-UW-Z]{2})$/';

    private const string US_PATTERN = '/^(\d{5})(\d{4})?$/';

    private const string NL_PATTERN = '/^([1-9]\d{3})([A-Z]{2})$/';

    private const string PT_PATTERN = '/^(\d{4})(\d{3})$/';

    private const string PL_PATTERN = '/^(\d{2})(\d{3})$/';

    private const string IE_PATTERN = '/^([AC-FHKNPRTV-Y]\d{2}|D6W)([0-9AC-FHKNPRTV-Y]{4})$/';

    private const string THREE_TWO_EU_PATTERN = '/^(\d{3})(\d{2})$/';

    private const string FIVE_DIGIT_PATTERN = '/^\d{5}$/';

    private const string FOUR_DIGIT_PATTERN = '/^\d{4}$/';

    /** @var list<string> */
    private const array FIVE_DIGIT_EU_COUNTRIES = ['DE', 'FR', 'ES', 'IT', 'FI'];

    /** @var list<string> */
    private const array FOUR_DIGIT_EU_COUNTRIES = ['AT', 'BE', 'BG', 'DK', 'HU', 'LU'];

    /** @var list<string> */
    private const array THREE_TWO_EU_COUNTRIES = ['CZ', 'GR', 'SE'];

    public function key(): string
    {
        return 'postcode';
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
                source: 'offline_postcode',
            );
        }

        $compact = strtoupper((string) preg_replace('/[\s\-]+/', '', trim((string) $value)));
        if ($compact === '') {
            return new EnrichmentResult(
                key: $this->key(),
                found: false,
                value: null,
                metadata: ['valid' => false, 'reason' => 'empty'],
                source: 'offline_postcode',
            );
        }

        $rawCountry = is_string($context['country'] ?? null) ? strtoupper(trim($context['country'])) : null;
        $country = $rawCountry === 'UK' ? 'GB' : ($rawCountry !== '' ? $rawCountry : null);

        $match = $country !== null && $country !== 'EU'
            ? $this->matchForCountry($compact, $country)
            : $this->autoDetect($compact, $country === 'EU');

        if ($match === null) {
            return new EnrichmentResult(
                key: $this->key(),
                found: false,
                value: null,
                metadata: [
                    'valid' => false,
                    'country' => $country,
                    'normalized' => $compact,
                    'reason' => 'unrecognized_format',
                ],
                source: 'offline_postcode',
            );
        }

        return new EnrichmentResult(
            key: $this->key(),
            found: true,
            value: $match['normalized'],
            metadata: [
                'valid' => true,
                'country' => $match['country'],
                'region' => $match['region'],
                'format' => $match['format'],
            ],
            source: 'offline_postcode',
        );
    }

    /**
     * @return array{normalized: string, country: ?string, region: 'uk'|'us'|'eu', format: string}|null
     */
    private function matchForCountry(string $compact, string $country): ?array
    {
        if ($country === 'GB') {
            return $this->matchUk($compact);
        }

        if ($country === 'US') {
            return $this->matchUs($compact);
        }

        if ($country === 'NL' && preg_match(self::NL_PATTERN, $compact, $m) === 1) {
            return [
                'normalized' => $m[1].' '.$m[2],
                'country' => 'NL',
                'region' => 'eu',
                'format' => 'nl_postcode',
            ];
        }

        if ($country === 'PT' && preg_match(self::PT_PATTERN, $compact, $m) === 1) {
            return [
                'normalized' => $m[1].'-'.$m[2],
                'country' => 'PT',
                'region' => 'eu',
                'format' => 'pt_postcode',
            ];
        }

        if ($country === 'PL' && preg_match(self::PL_PATTERN, $compact, $m) === 1) {
            return [
                'normalized' => $m[1].'-'.$m[2],
                'country' => 'PL',
                'region' => 'eu',
                'format' => 'pl_postcode',
            ];
        }

        if ($country === 'IE' && preg_match(self::IE_PATTERN, $compact, $m) === 1) {
            return [
                'normalized' => $m[1].' '.$m[2],
                'country' => 'IE',
                'region' => 'eu',
                'format' => 'ie_eircode',
            ];
        }

        if (in_array($country, self::THREE_TWO_EU_COUNTRIES, true) && preg_match(self::THREE_TWO_EU_PATTERN, $compact, $m) === 1) {
            return [
                'normalized' => $m[1].' '.$m[2],
                'country' => $country,
                'region' => 'eu',
                'format' => 'eu_3_2',
            ];
        }

        if (in_array($country, self::FIVE_DIGIT_EU_COUNTRIES, true) && preg_match(self::FIVE_DIGIT_PATTERN, $compact) === 1) {
            return [
                'normalized' => $compact,
                'country' => $country,
                'region' => 'eu',
                'format' => 'eu_5',
            ];
        }

        if (in_array($country, self::FOUR_DIGIT_EU_COUNTRIES, true) && preg_match(self::FOUR_DIGIT_PATTERN, $compact) === 1) {
            return [
                'normalized' => $compact,
                'country' => $country,
                'region' => 'eu',
                'format' => 'eu_4',
            ];
        }

        return null;
    }

    /**
     * @return array{normalized: string, country: ?string, region: 'uk'|'us'|'eu', format: string}|null
     */
    private function autoDetect(string $compact, bool $euOnly): ?array
    {
        if (! $euOnly) {
            $uk = $this->matchUk($compact);
            if ($uk !== null) {
                return $uk;
            }

            if (strlen($compact) === 9 && preg_match(self::US_PATTERN, $compact, $m) === 1 && isset($m[2])) {
                return [
                    'normalized' => $m[1].'-'.$m[2],
                    'country' => 'US',
                    'region' => 'us',
                    'format' => 'us_zip_plus4',
                ];
            }
        }

        if (preg_match(self::NL_PATTERN, $compact, $m) === 1) {
            return [
                'normalized' => $m[1].' '.$m[2],
                'country' => 'NL',
                'region' => 'eu',
                'format' => 'nl_postcode',
            ];
        }

        if (preg_match(self::PT_PATTERN, $compact, $m) === 1) {
            return [
                'normalized' => $m[1].'-'.$m[2],
                'country' => 'PT',
                'region' => 'eu',
                'format' => 'pt_postcode',
            ];
        }

        if (preg_match(self::IE_PATTERN, $compact, $m) === 1) {
            return [
                'normalized' => $m[1].' '.$m[2],
                'country' => 'IE',
                'region' => 'eu',
                'format' => 'ie_eircode',
            ];
        }

        if (preg_match(self::FIVE_DIGIT_PATTERN, $compact) === 1) {
            return [
                'normalized' => $compact,
                'country' => null,
                'region' => $euOnly ? 'eu' : 'us',
                'format' => $euOnly ? 'eu_5' : 'us_or_eu_5',
            ];
        }

        if (preg_match(self::FOUR_DIGIT_PATTERN, $compact) === 1) {
            return [
                'normalized' => $compact,
                'country' => null,
                'region' => 'eu',
                'format' => 'eu_4',
            ];
        }

        return null;
    }

    /**
     * @return array{normalized: string, country: 'GB', region: 'uk', format: 'uk_postcode'}|null
     */
    private function matchUk(string $compact): ?array
    {
        if (preg_match(self::UK_PATTERN, $compact) !== 1) {
            return null;
        }

        $outward = substr($compact, 0, -3);
        $inward = substr($compact, -3);

        return [
            'normalized' => $outward.' '.$inward,
            'country' => 'GB',
            'region' => 'uk',
            'format' => 'uk_postcode',
        ];
    }

    /**
     * @return array{normalized: string, country: 'US', region: 'us', format: 'us_zip'|'us_zip_plus4'}|null
     */
    private function matchUs(string $compact): ?array
    {
        if (preg_match(self::US_PATTERN, $compact, $m) !== 1) {
            return null;
        }

        $plus4 = $m[2] ?? '';

        return [
            'normalized' => $plus4 !== '' ? $m[1].'-'.$plus4 : $m[1],
            'country' => 'US',
            'region' => 'us',
            'format' => $plus4 !== '' ? 'us_zip_plus4' : 'us_zip',
        ];
    }
}
