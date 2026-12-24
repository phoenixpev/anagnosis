<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Parsers;

use InvalidArgumentException;
use Phoenixpev\Anagnosis\Targets\FieldTypes\DecimalFieldType;

/**
 * Deterministic parser for locale-ambiguous numeric strings (`1.234,56` EU,
 * `1,234.56` US, `1 234,56` FR, `1'234.56` CH, plain decimals, accounting
 * negatives `(120.50)`, trailing minus, Unicode minus, and currency symbols).
 *
 * @api
 */
final class LocaleNumberParser
{
    /** @var array<string, string> */
    private const array CURRENCY_TOKENS = [
        'US$' => 'USD',
        'CA$' => 'CAD',
        'A$' => 'AUD',
        'NZ$' => 'NZD',
        'HK$' => 'HKD',
        'S$' => 'SGD',
        'R$' => 'BRL',
        '$' => 'USD',
        '€' => 'EUR',
        '£' => 'GBP',
        '¥' => 'JPY',
        '₹' => 'INR',
        'CHF' => 'CHF',
        'USD' => 'USD',
        'EUR' => 'EUR',
        'GBP' => 'GBP',
        'JPY' => 'JPY',
        'CAD' => 'CAD',
        'AUD' => 'AUD',
        'NZD' => 'NZD',
        'INR' => 'INR',
        'SEK' => 'SEK',
        'NOK' => 'NOK',
        'DKK' => 'DKK',
        'PLN' => 'PLN',
        'BRL' => 'BRL',
        'MXN' => 'MXN',
        'ZAR' => 'ZAR',
        'SGD' => 'SGD',
        'HKD' => 'HKD',
    ];

    /** @var list<string> */
    private const array COMMA_DECIMAL_LANGUAGES = [
        'bg', 'cs', 'da', 'de', 'el', 'es', 'et', 'fi', 'fr', 'hr',
        'hu', 'id', 'it', 'lt', 'lv', 'nb', 'nl', 'nn', 'no', 'pl',
        'pt', 'ro', 'ru', 'sk', 'sl', 'sr', 'sv', 'tr', 'uk', 'vi',
    ];

    /** @var list<string> */
    private const array DOT_DECIMAL_LANGUAGES = [
        'en', 'ja', 'ko', 'zh',
    ];

    /**
     * Parse a localized numeric string into a canonical decimal string (or `null` if invalid).
     */
    public function parse(string $input, ?string $locale = null, ?int $scale = null): ?string
    {
        return $this->parseWithCurrency($input, $locale, $scale)['value'] ?? null;
    }

    /**
     * Parse a localized numeric string or throw `InvalidArgumentException` on invalid input.
     */
    public function parseOrFail(string $input, ?string $locale = null, ?int $scale = null): string
    {
        $parsed = $this->parse($input, $locale, $scale);

        if ($parsed === null) {
            throw new InvalidArgumentException("Unable to parse '{$input}' as a localized number.");
        }

        return $parsed;
    }

    /**
     * Parse a localized numeric string and return its normalized value, currency code, and sign.
     *
     * @return array{value: string, currency: ?string, is_negative: bool}|null
     */
    public function parseWithCurrency(string $input, ?string $locale = null, ?int $scale = null): ?array
    {
        $working = $this->normalizeWhitespaceAndMinus($input);
        if ($working === '') {
            return null;
        }

        $isNegative = false;
        if (str_starts_with($working, '(') && str_ends_with($working, ')')) {
            $isNegative = true;
            $working = trim(substr($working, 1, -1));
        } elseif (str_ends_with($working, '-')) {
            $isNegative = true;
            $working = trim(substr($working, 0, -1));
        }

        $currency = $this->stripCurrency($working);

        if ($isNegative && (str_starts_with($working, '+') || str_starts_with($working, '-'))) {
            return null;
        }

        if ($isNegative) {
            $working = '-'.$working;
        }

        // Remove Swiss-style apostrophe thousands separators (straight and curly).
        $working = str_replace(["'", "\u{2019}"], '', $working);

        $preferredDecimal = $this->decimalSeparatorForLocale($locale);
        $canonical = DecimalFieldType::normalizeNumericString($working, $preferredDecimal);

        if ($canonical === null) {
            return null;
        }

        if ($scale !== null && $scale >= 0) {
            $canonical = $this->formatScale($canonical, $scale);
        }

        if (preg_match('/^-0(?:\.0+)?$/', $canonical) === 1) {
            $canonical = ltrim($canonical, '-');
        }

        return [
            'value' => $canonical,
            'currency' => $currency,
            'is_negative' => str_starts_with($canonical, '-'),
        ];
    }

    public function decimalSeparatorForLocale(?string $locale): ?string
    {
        if ($locale === null || trim($locale) === '') {
            return null;
        }

        $normalized = strtolower(str_replace('-', '_', trim($locale)));
        $language = explode('_', $normalized, 2)[0];

        if (in_array($language, self::COMMA_DECIMAL_LANGUAGES, true)) {
            return ',';
        }

        if (in_array($language, self::DOT_DECIMAL_LANGUAGES, true)) {
            return '.';
        }

        return null;
    }

    private function normalizeWhitespaceAndMinus(string $input): string
    {
        $normalized = str_replace(
            ["\u{00A0}", "\u{202F}", "\u{2009}", "\u{2007}", "\u{2008}"],
            ' ',
            $input,
        );
        $normalized = str_replace(["\u{2212}", "\u{2013}"], '-', $normalized);

        return trim($normalized);
    }

    private function stripCurrency(string &$value): ?string
    {
        $value = trim($value);

        $signPrefix = '';
        if (str_starts_with($value, '+') || str_starts_with($value, '-')) {
            $signPrefix = $value[0];
            $value = trim(substr($value, 1));
        }

        $tokens = array_keys(self::CURRENCY_TOKENS);
        usort($tokens, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $detected = null;

        foreach ($tokens as $token) {
            $len = strlen($token);
            $isAlpha = ctype_alpha($token);

            if (strlen($value) >= $len && strtoupper(substr($value, 0, $len)) === strtoupper($token)) {
                $after = substr($value, $len);
                if (! $isAlpha || $after === '' || preg_match('/^[\s\d]/', $after) === 1) {
                    $detected = self::CURRENCY_TOKENS[$token];
                    $value = trim($after);
                    break;
                }
            }
        }

        if ($detected === null) {
            foreach ($tokens as $token) {
                $len = strlen($token);
                $isAlpha = ctype_alpha($token);

                if (strlen($value) >= $len && strtoupper(substr($value, -$len)) === strtoupper($token)) {
                    $before = substr($value, 0, -$len);
                    if (! $isAlpha || $before === '' || preg_match('/[\s\d]$/', $before) === 1) {
                        $detected = self::CURRENCY_TOKENS[$token];
                        $value = trim($before);
                        break;
                    }
                }
            }
        }

        $value = $signPrefix.$value;

        return $detected;
    }

    private function formatScale(string $canonical, int $scale): string
    {
        if (function_exists('bcadd') && is_numeric($canonical)) {
            return bcadd($canonical, '0', $scale);
        }

        return number_format((float) $canonical, $scale, '.', '');
    }
}
