<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Strict boolean parser supporting common OCR checkbox tokens without guessing unknown strings.
 *
 * @api
 */
final class BooleanFieldType implements OcrFieldType
{
    /** @var list<string> */
    private const array TRUE_VALUES = ['true', '1', 'yes', 'y', 'on', 'checked', 'x', '[x]', '✓', '✔'];

    /** @var list<string> */
    private const array FALSE_VALUES = ['false', '0', 'no', 'n', 'off', 'unchecked', '[ ]', '[]'];

    public function name(): string
    {
        return 'boolean';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        if (is_bool($raw)) {
            return ParsedFieldValue::ok($raw, $raw);
        }

        if (is_int($raw)) {
            if ($raw === 1) {
                return ParsedFieldValue::ok($raw, true);
            }

            if ($raw === 0) {
                return ParsedFieldValue::ok($raw, false);
            }

            return ParsedFieldValue::fail($raw, "Could not parse '{$raw}' as a boolean (expected true/false or 1/0).");
        }

        if (! is_string($raw)) {
            return ParsedFieldValue::fail($raw, 'Expected a boolean value (yes/no or true/false).');
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        $lower = mb_strtolower($trimmed, 'UTF-8');
        $trueValues = $this->mergeValues(self::TRUE_VALUES, $options['true_values'] ?? []);
        $falseValues = $this->mergeValues(self::FALSE_VALUES, $options['false_values'] ?? []);

        if (in_array($lower, $trueValues, true)) {
            return ParsedFieldValue::ok($raw, true);
        }

        if (in_array($lower, $falseValues, true)) {
            return ParsedFieldValue::ok($raw, false);
        }

        return ParsedFieldValue::fail($raw, "Could not parse '{$trimmed}' as a boolean value (expected yes/no or true/false).");
    }

    public function defaultRules(array $options): array
    {
        return ['boolean'];
    }

    public function describeForFrontend(array $options): array
    {
        return [
            'type' => $this->name(),
            'input_type' => 'checkbox',
        ];
    }

    /**
     * @param  list<string>  $defaults
     * @return list<string>
     */
    private function mergeValues(array $defaults, mixed $custom): array
    {
        if (! is_array($custom)) {
            return $defaults;
        }

        $merged = $defaults;

        foreach ($custom as $item) {
            if (is_string($item) && $item !== '') {
                $merged[] = mb_strtolower(trim($item), 'UTF-8');
            }
        }

        return $merged;
    }
}
