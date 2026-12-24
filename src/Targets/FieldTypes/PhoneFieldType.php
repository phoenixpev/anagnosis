<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Telephone number parser enforcing ITU-T E.164 digit bounds and rejecting alphabetic OCR typos.
 *
 * @api
 */
final class PhoneFieldType implements OcrFieldType
{
    public function name(): string
    {
        return 'phone';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        if (! is_string($raw) && ! is_int($raw)) {
            return ParsedFieldValue::fail($raw, 'Expected a phone number.');
        }

        $trimmed = trim((string) $raw);

        if ($trimmed === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        // Allow only digits, leading +, and common visual separators.
        if (preg_match('/^\+?[\d\s().\-]+$/', $trimmed) !== 1) {
            return ParsedFieldValue::fail($raw, "Could not parse '{$trimmed}' as a valid phone number.");
        }

        $hasPlus = str_starts_with($trimmed, '+');
        $digits = (string) preg_replace('/\D+/', '', $trimmed);

        if (! $hasPlus && ($options['convert_double_zero'] ?? false) === true && str_starts_with($digits, '00')) {
            $hasPlus = true;
            $digits = substr($digits, 2);
        }

        $minDigits = isset($options['min_digits']) && is_int($options['min_digits']) ? $options['min_digits'] : 7;
        $maxDigits = isset($options['max_digits']) && is_int($options['max_digits']) ? $options['max_digits'] : 15;
        $len = strlen($digits);

        if ($len < $minDigits || $len > $maxDigits) {
            return ParsedFieldValue::fail(
                $raw,
                "Phone number '{$trimmed}' must contain between {$minDigits} and {$maxDigits} digits.",
            );
        }

        $normalized = $hasPlus ? '+'.$digits : $digits;

        return ParsedFieldValue::ok($raw, $normalized);
    }

    public function defaultRules(array $options): array
    {
        $minDigits = isset($options['min_digits']) && is_int($options['min_digits']) ? $options['min_digits'] : 7;
        $maxDigits = isset($options['max_digits']) && is_int($options['max_digits']) ? $options['max_digits'] : 15;

        return ['string', 'min:'.$minDigits, 'max:'.($maxDigits + 1)];
    }

    public function describeForFrontend(array $options): array
    {
        return [
            'type' => $this->name(),
            'input_type' => 'tel',
            'min_digits' => is_int($options['min_digits'] ?? null) ? $options['min_digits'] : 7,
            'max_digits' => is_int($options['max_digits'] ?? null) ? $options['max_digits'] : 15,
        ];
    }
}
