<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Monetary amount parser extracting currency indicators and returning exact decimal strings (or minor units).
 *
 * @api
 */
final class MoneyFieldType implements OcrFieldType
{
    /** @var array<string, string> */
    private const array CURRENCY_SYMBOLS = [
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

    public function name(): string
    {
        return 'money';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        $scale = isset($options['scale']) && is_int($options['scale']) && $options['scale'] >= 0
            ? $options['scale']
            : 2;
        $defaultCurrency = is_string($options['currency'] ?? null) && $options['currency'] !== ''
            ? strtoupper($options['currency'])
            : null;
        $decimalSeparator = is_string($options['decimal_separator'] ?? null)
            ? $options['decimal_separator']
            : null;
        $asCents = (bool) ($options['as_cents'] ?? false);

        if (is_int($raw) || is_float($raw)) {
            if (is_float($raw) && ! is_finite($raw)) {
                return ParsedFieldValue::fail($raw, 'Expected a finite monetary amount.');
            }

            $formatted = $this->formatScale((string) $raw, $scale);

            return ParsedFieldValue::ok(
                $raw,
                $asCents ? $this->toMinorUnits($formatted, $scale) : $formatted,
                [],
                $defaultCurrency !== null ? ['currency' => $defaultCurrency] : [],
            );
        }

        if (! is_string($raw)) {
            return ParsedFieldValue::fail($raw, 'Expected a monetary amount.');
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        $working = $trimmed;
        $isNegative = false;

        // Accounting parentheses: (123.45)
        if (str_starts_with($working, '(') && str_ends_with($working, ')')) {
            $isNegative = true;
            $working = trim(substr($working, 1, -1));
        } elseif (str_ends_with($working, '-')) {
            $isNegative = true;
            $working = trim(substr($working, 0, -1));
        }

        $detectedCurrency = $this->stripCurrency($working);
        $currency = $detectedCurrency ?? $defaultCurrency;

        if ($isNegative && (str_starts_with($working, '+') || str_starts_with($working, '-'))) {
            return ParsedFieldValue::fail($raw, "Could not parse '{$trimmed}' as a valid monetary amount.");
        }

        if ($isNegative) {
            $working = '-'.$working;
        }

        $canonical = DecimalFieldType::normalizeNumericString($working, $decimalSeparator);

        if ($canonical === null) {
            return ParsedFieldValue::fail($raw, "Could not parse '{$trimmed}' as a valid monetary amount.");
        }

        $formatted = $this->formatScale($canonical, $scale);
        $metadata = $currency !== null ? ['currency' => $currency] : [];

        return ParsedFieldValue::ok(
            $raw,
            $asCents ? $this->toMinorUnits($formatted, $scale) : $formatted,
            [],
            $metadata,
        );
    }

    public function defaultRules(array $options): array
    {
        $rules = ($options['as_cents'] ?? false) === true ? ['integer'] : ['numeric'];

        if (isset($options['min']) && (is_int($options['min']) || is_float($options['min']) || is_string($options['min']))) {
            $rules[] = 'min:'.$options['min'];
        }

        if (isset($options['max']) && (is_int($options['max']) || is_float($options['max']) || is_string($options['max']))) {
            $rules[] = 'max:'.$options['max'];
        }

        return $rules;
    }

    public function describeForFrontend(array $options): array
    {
        return [
            'type' => $this->name(),
            'input_type' => 'text',
            'input_mode' => 'decimal',
            'currency' => is_string($options['currency'] ?? null) ? strtoupper($options['currency']) : null,
            'scale' => is_int($options['scale'] ?? null) ? $options['scale'] : 2,
            'as_cents' => (bool) ($options['as_cents'] ?? false),
        ];
    }

    private function stripCurrency(string &$value): ?string
    {
        $value = trim($value);

        // Preserve leading sign before prefix currency symbol (e.g. "-$12.34").
        $signPrefix = '';
        if (str_starts_with($value, '+') || str_starts_with($value, '-')) {
            $signPrefix = $value[0];
            $value = trim(substr($value, 1));
        }

        $tokens = array_keys(self::CURRENCY_SYMBOLS);
        usort($tokens, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $detected = null;

        foreach ($tokens as $token) {
            $len = strlen($token);
            $upperPrefix = strtoupper(substr($value, 0, $len));
            $isAlpha = ctype_alpha($token);

            if ($upperPrefix === strtoupper($token)) {
                $after = substr($value, $len);
                if (! $isAlpha || $after === '' || preg_match('/^[\s\d]/', $after) === 1) {
                    $detected = self::CURRENCY_SYMBOLS[$token];
                    $value = trim($after);
                    break;
                }
            }
        }

        if ($detected === null) {
            foreach ($tokens as $token) {
                $len = strlen($token);
                if (strlen($value) >= $len && strtoupper(substr($value, -$len)) === strtoupper($token)) {
                    $isAlpha = ctype_alpha($token);
                    $before = substr($value, 0, -$len);
                    if (! $isAlpha || $before === '' || preg_match('/[\s\d]$/', $before) === 1) {
                        $detected = self::CURRENCY_SYMBOLS[$token];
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

    private function toMinorUnits(string $formatted, int $scale): int
    {
        if ($scale === 0) {
            return (int) $formatted;
        }

        $sign = str_starts_with($formatted, '-') ? -1 : 1;
        $unsigned = ltrim($formatted, '+-');
        [$whole, $frac] = array_pad(explode('.', $unsigned, 2), 2, '');
        $frac = str_pad(substr($frac, 0, $scale), $scale, '0');

        return $sign * (int) ($whole.$frac);
    }
}
