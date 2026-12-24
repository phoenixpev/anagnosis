<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Parsers;

use InvalidArgumentException;

/**
 * Deterministic converter for common physical and packaging units across
 * mass (`mg`, `g`, `kg`, `t`, `oz`, `lb`), length (`mm`, `cm`, `m`, `km`, `in`, `ft`),
 * and volume (`ml`, `cl`, `dl`, `l`) using `bcmath` when available.
 *
 * @api
 */
final class UnitConverter
{
    private const int INTERNAL_SCALE = 12;

    /** @var array<string, array{dimension: 'mass'|'length'|'volume', to_base: string}> */
    private const array UNITS = [
        // Mass (base: g)
        'mg' => ['dimension' => 'mass', 'to_base' => '0.001'],
        'g' => ['dimension' => 'mass', 'to_base' => '1'],
        'kg' => ['dimension' => 'mass', 'to_base' => '1000'],
        't' => ['dimension' => 'mass', 'to_base' => '1000000'],
        'oz' => ['dimension' => 'mass', 'to_base' => '28.349523125'],
        'lb' => ['dimension' => 'mass', 'to_base' => '453.59237'],
        // Length (base: mm)
        'mm' => ['dimension' => 'length', 'to_base' => '1'],
        'cm' => ['dimension' => 'length', 'to_base' => '10'],
        'm' => ['dimension' => 'length', 'to_base' => '1000'],
        'km' => ['dimension' => 'length', 'to_base' => '1000000'],
        'in' => ['dimension' => 'length', 'to_base' => '25.4'],
        'ft' => ['dimension' => 'length', 'to_base' => '304.8'],
        // Volume (base: ml)
        'ml' => ['dimension' => 'volume', 'to_base' => '1'],
        'cl' => ['dimension' => 'volume', 'to_base' => '10'],
        'dl' => ['dimension' => 'volume', 'to_base' => '100'],
        'l' => ['dimension' => 'volume', 'to_base' => '1000'],
    ];

    /** @var array<string, string> */
    private const array ALIASES = [
        'milligram' => 'mg',
        'milligrams' => 'mg',
        'gram' => 'g',
        'grams' => 'g',
        'gr' => 'g',
        'kilogram' => 'kg',
        'kilograms' => 'kg',
        'kilo' => 'kg',
        'kilos' => 'kg',
        'tonne' => 't',
        'tonnes' => 't',
        'metric_ton' => 't',
        'ounce' => 'oz',
        'ounces' => 'oz',
        'pound' => 'lb',
        'pounds' => 'lb',
        'lbs' => 'lb',
        'millimeter' => 'mm',
        'millimeters' => 'mm',
        'millimetre' => 'mm',
        'millimetres' => 'mm',
        'centimeter' => 'cm',
        'centimeters' => 'cm',
        'centimetre' => 'cm',
        'centimetres' => 'cm',
        'meter' => 'm',
        'meters' => 'm',
        'metre' => 'm',
        'metres' => 'm',
        'kilometer' => 'km',
        'kilometers' => 'km',
        'kilometre' => 'km',
        'kilometres' => 'km',
        'inch' => 'in',
        'inches' => 'in',
        '"' => 'in',
        'foot' => 'ft',
        'feet' => 'ft',
        "'" => 'ft',
        'milliliter' => 'ml',
        'milliliters' => 'ml',
        'millilitre' => 'ml',
        'millilitres' => 'ml',
        'centiliter' => 'cl',
        'centiliters' => 'cl',
        'centilitre' => 'cl',
        'centilitres' => 'cl',
        'deciliter' => 'dl',
        'deciliters' => 'dl',
        'decilitre' => 'dl',
        'decilitres' => 'dl',
        'liter' => 'l',
        'liters' => 'l',
        'litre' => 'l',
        'litres' => 'l',
    ];

    /**
     * Convert a numeric value from one compatible unit to another.
     */
    public function convert(
        string|int|float $value,
        string $fromUnit,
        string $toUnit,
        int $precision = 6,
        bool $trimTrailingZeros = true,
    ): string {
        if ($precision < 0) {
            throw new InvalidArgumentException('Unit conversion precision must be zero or greater.');
        }

        $numeric = $this->normalizeValue($value);
        $source = $this->normalizeUnit($fromUnit);
        $target = $this->normalizeUnit($toUnit);

        if ($source === null) {
            throw new InvalidArgumentException("Unsupported source unit '{$fromUnit}'.");
        }

        if ($target === null) {
            throw new InvalidArgumentException("Unsupported target unit '{$toUnit}'.");
        }

        $sourceMeta = self::UNITS[$source];
        $targetMeta = self::UNITS[$target];

        if ($sourceMeta['dimension'] !== $targetMeta['dimension']) {
            throw new InvalidArgumentException(
                "Incompatible unit conversion from '{$source}' ({$sourceMeta['dimension']}) to '{$target}' ({$targetMeta['dimension']}).",
            );
        }

        if ($source === $target) {
            return $this->finalize($numeric, $precision, $trimTrailingZeros);
        }

        if (function_exists('bcmul') && function_exists('bcdiv')) {
            /** @var numeric-string $bcNumeric */
            $bcNumeric = $numeric;
            /** @var numeric-string $bcFrom */
            $bcFrom = $sourceMeta['to_base'];
            /** @var numeric-string $bcTo */
            $bcTo = $targetMeta['to_base'];

            $base = bcmul($bcNumeric, $bcFrom, self::INTERNAL_SCALE);
            $converted = bcdiv($base, $bcTo, self::INTERNAL_SCALE);
            $rounded = $this->roundBc($converted, $precision);

            return $this->finalize($rounded, $precision, $trimTrailingZeros);
        }

        $floatResult = ((float) $numeric * (float) $sourceMeta['to_base']) / (float) $targetMeta['to_base'];
        $formatted = number_format($floatResult, $precision, '.', '');

        return $this->finalize($formatted, $precision, $trimTrailingZeros);
    }

    /**
     * Convert a numeric value or return `null` when input or units are invalid/incompatible.
     */
    public function tryConvert(
        string|int|float $value,
        string $fromUnit,
        string $toUnit,
        int $precision = 6,
        bool $trimTrailingZeros = true,
    ): ?string {
        try {
            return $this->convert($value, $fromUnit, $toUnit, $precision, $trimTrailingZeros);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function normalizeUnit(string $unit): ?string
    {
        $cleaned = strtolower(rtrim(trim($unit), '.'));
        $cleaned = str_replace([' ', '-'], '_', $cleaned);

        if (isset(self::UNITS[$cleaned])) {
            return $cleaned;
        }

        return self::ALIASES[$cleaned] ?? null;
    }

    /**
     * @return 'mass'|'length'|'volume'|null
     */
    public function dimension(string $unit): ?string
    {
        $normalized = $this->normalizeUnit($unit);

        return $normalized !== null ? self::UNITS[$normalized]['dimension'] : null;
    }

    public function isCompatible(string $fromUnit, string $toUnit): bool
    {
        $fromDim = $this->dimension($fromUnit);
        $toDim = $this->dimension($toUnit);

        return $fromDim !== null && $fromDim === $toDim;
    }

    /**
     * @return numeric-string
     */
    private function normalizeValue(string|int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException('Unit conversion value must be finite.');
            }

            $formatted = sprintf('%.12F', $value);

            /** @var numeric-string */
            return $this->trimZeros($formatted);
        }

        $trimmed = trim($value);
        if (preg_match('/^[+-]?\d+(?:\.\d+)?$/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Invalid numeric value '{$value}' for unit conversion.");
        }

        /** @var numeric-string */
        return ltrim($trimmed, '+');
    }

    private function roundBc(string $value, int $precision): string
    {
        if (! is_numeric($value)) {
            return '0';
        }

        $isNegative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '+-');
        $halfStep = $precision === 0
            ? '0.5'
            : '0.'.str_repeat('0', $precision).'5';

        /** @var numeric-string $bcUnsigned */
        $bcUnsigned = $unsigned;
        /** @var numeric-string $bcHalf */
        $bcHalf = $halfStep;

        $rounded = bcadd($bcUnsigned, $bcHalf, $precision);

        if ($isNegative && preg_match('/^0(?:\.0+)?$/', $rounded) !== 1) {
            return '-'.$rounded;
        }

        return $rounded;
    }

    private function finalize(string $value, int $precision, bool $trimTrailingZeros): string
    {
        if (function_exists('bcadd') && is_numeric($value)) {
            $scaled = $this->roundBc($value, $precision);
        } else {
            $scaled = number_format((float) $value, $precision, '.', '');
        }

        if (preg_match('/^-0(?:\.0+)?$/', $scaled) === 1) {
            $scaled = ltrim($scaled, '-');
        }

        return $trimTrailingZeros ? $this->trimZeros($scaled) : $scaled;
    }

    private function trimZeros(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value;
        }

        $trimmed = rtrim(rtrim($value, '0'), '.');

        return $trimmed === '' || $trimmed === '-0' ? '0' : $trimmed;
    }
}
