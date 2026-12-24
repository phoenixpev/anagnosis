<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Strict integer field parser rejecting decimals and OCR letter substitutions.
 *
 * @api
 */
final class IntegerFieldType implements OcrFieldType
{
    public function name(): string
    {
        return 'integer';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        if (is_int($raw)) {
            return ParsedFieldValue::ok($raw, $raw);
        }

        if (is_float($raw)) {
            if (! is_finite($raw) || floor($raw) !== $raw) {
                return ParsedFieldValue::fail($raw, "Could not parse '{$raw}' as a whole integer.");
            }

            return ParsedFieldValue::ok($raw, (int) $raw);
        }

        if (! is_string($raw)) {
            return ParsedFieldValue::fail($raw, 'Expected a whole integer value.');
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        // Accept plain signed integers or grouped thousands (1,234 / 1 234 / 1_234).
        if (
            preg_match('/^[+-]?\d+$/', $trimmed) !== 1
            && preg_match('/^[+-]?\d{1,3}(?:[,\s_]\d{3})+$/', $trimmed) !== 1
        ) {
            return ParsedFieldValue::fail($raw, "Could not parse '{$trimmed}' as a valid integer.");
        }

        $digits = str_replace([',', ' ', '_'], '', $trimmed);

        if (filter_var($digits, FILTER_VALIDATE_INT) === false) {
            return ParsedFieldValue::fail($raw, "Integer value '{$trimmed}' is out of supported range.");
        }

        return ParsedFieldValue::ok($raw, (int) $digits);
    }

    public function defaultRules(array $options): array
    {
        $rules = ['integer'];

        if (isset($options['min']) && (is_int($options['min']) || is_float($options['min']))) {
            $rules[] = 'min:'.$options['min'];
        }

        if (isset($options['max']) && (is_int($options['max']) || is_float($options['max']))) {
            $rules[] = 'max:'.$options['max'];
        }

        return $rules;
    }

    public function describeForFrontend(array $options): array
    {
        return [
            'type' => $this->name(),
            'input_type' => 'number',
            'step' => 1,
            'min' => $options['min'] ?? null,
            'max' => $options['max'] ?? null,
        ];
    }
}
