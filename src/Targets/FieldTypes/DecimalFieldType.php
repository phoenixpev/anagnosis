<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Exact decimal parser supporting both US (1,234.56) and EU (1.234,56) separators without float drift.
 *
 * @api
 */
final class DecimalFieldType implements OcrFieldType
{
    public function name(): string
    {
        return 'decimal';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        $scale = isset($options['scale']) && is_int($options['scale']) && $options['scale'] >= 0
            ? $options['scale']
            : null;
        $decimalSeparator = is_string($options['decimal_separator'] ?? null)
            ? $options['decimal_separator']
            : null;

        if (is_int($raw) || is_float($raw)) {
            if (is_float($raw) && ! is_finite($raw)) {
                return ParsedFieldValue::fail($raw, 'Expected a finite decimal number.');
            }

            $normalized = $this->formatDecimal((string) $raw, $scale);

            return ParsedFieldValue::ok($raw, $normalized);
        }

        if (! is_string($raw)) {
            return ParsedFieldValue::fail($raw, 'Expected a decimal number.');
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        $canonical = self::normalizeNumericString($trimmed, $decimalSeparator);

        if ($canonical === null) {
            return ParsedFieldValue::fail($raw, "Could not parse '{$trimmed}' as a valid decimal number.");
        }

        return ParsedFieldValue::ok($raw, $this->formatDecimal($canonical, $scale));
    }

    public function defaultRules(array $options): array
    {
        $rules = ['numeric'];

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
            'scale' => is_int($options['scale'] ?? null) ? $options['scale'] : null,
            'min' => $options['min'] ?? null,
            'max' => $options['max'] ?? null,
        ];
    }

    /**
     * Normalize locale-formatted numeric text into a canonical sign+digits[.digits] string.
     */
    public static function normalizeNumericString(string $input, ?string $preferredDecimalSeparator = null): ?string
    {
        $cleaned = str_replace(["\u{00A0}", ' ', '_'], '', trim($input));

        if ($cleaned === '') {
            return null;
        }

        $sign = '';
        if (str_starts_with($cleaned, '+') || str_starts_with($cleaned, '-')) {
            $sign = $cleaned[0] === '-' ? '-' : '';
            $cleaned = substr($cleaned, 1);
        }

        if ($cleaned === '' || preg_match('/^[\d.,]+$/', $cleaned) !== 1) {
            return null;
        }

        $hasDot = str_contains($cleaned, '.');
        $hasComma = str_contains($cleaned, ',');

        if ($hasDot && $hasComma) {
            $lastDot = strrpos($cleaned, '.');
            $lastComma = strrpos($cleaned, ',');
            $decimalSep = ($lastDot !== false && $lastComma !== false && $lastComma > $lastDot) ? ',' : '.';
            $thousandsSep = $decimalSep === ',' ? '.' : ',';

            if (! self::hasValidGrouping($cleaned, $thousandsSep, $decimalSep)) {
                return null;
            }

            $cleaned = str_replace($thousandsSep, '', $cleaned);
            $cleaned = str_replace($decimalSep, '.', $cleaned);
        } elseif ($hasComma) {
            if ($preferredDecimalSeparator === ',') {
                if (substr_count($cleaned, ',') > 1) {
                    return null;
                }
                $cleaned = str_replace(',', '.', $cleaned);
            } elseif (preg_match('/^\d{1,3}(?:,\d{3})+$/', $cleaned) === 1 && $preferredDecimalSeparator !== ',') {
                $cleaned = str_replace(',', '', $cleaned);
            } elseif (substr_count($cleaned, ',') === 1) {
                $cleaned = str_replace(',', '.', $cleaned);
            } else {
                return null;
            }
        } elseif ($hasDot) {
            if (substr_count($cleaned, '.') > 1) {
                if (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $cleaned) === 1) {
                    $cleaned = str_replace('.', '', $cleaned);
                } else {
                    return null;
                }
            } elseif ($preferredDecimalSeparator === ',' && preg_match('/^\d{1,3}\.\d{3}$/', $cleaned) === 1) {
                $cleaned = str_replace('.', '', $cleaned);
            }
        }

        if (preg_match('/^\d+(?:\.\d+)?$/', $cleaned) !== 1) {
            return null;
        }

        if (str_contains($cleaned, '.')) {
            [$intPart, $fracPart] = explode('.', $cleaned, 2);
            $intPart = ltrim($intPart, '0');
            $intPart = $intPart === '' ? '0' : $intPart;
            $cleaned = $intPart.'.'.$fracPart;
        } else {
            $intPart = ltrim($cleaned, '0');
            $cleaned = $intPart === '' ? '0' : $intPart;
        }

        if ($sign === '-' && preg_match('/^0(?:\.0+)?$/', $cleaned) === 1) {
            $sign = '';
        }

        return $sign.$cleaned;
    }

    /**
     * @param  non-empty-string  $decimalSep
     */
    private static function hasValidGrouping(string $value, string $thousandsSep, string $decimalSep): bool
    {
        $parts = explode($decimalSep, $value);

        if (count($parts) !== 2 || $parts[1] === '' || ! ctype_digit($parts[1])) {
            return false;
        }

        $pattern = '/^\d{1,3}(?:'.preg_quote($thousandsSep, '/').'\d{3})+$/';

        return preg_match($pattern, $parts[0]) === 1;
    }

    private function formatDecimal(string $canonical, ?int $scale): string
    {
        if ($scale === null) {
            return $canonical;
        }

        if (function_exists('bcadd') && is_numeric($canonical)) {
            return bcadd($canonical, '0', $scale);
        }

        return number_format((float) $canonical, $scale, '.', '');
    }
}
