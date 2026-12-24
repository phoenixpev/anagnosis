<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Single-line string field parser with optional trimming and whitespace collapse.
 *
 * @api
 */
final class StringFieldType implements OcrFieldType
{
    public function name(): string
    {
        return 'string';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        if (is_bool($raw) || is_array($raw) || (is_object($raw) && ! method_exists($raw, '__toString'))) {
            return ParsedFieldValue::fail($raw, 'Expected a text value.');
        }

        $value = (string) $raw;

        if (($options['trim'] ?? true) === true) {
            $value = trim($value);
        }

        if (($options['collapse_whitespace'] ?? false) === true) {
            $value = (string) preg_replace('/\s+/u', ' ', $value);
        }

        if ($value === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        if (($options['uppercase'] ?? false) === true) {
            $value = mb_strtoupper($value, 'UTF-8');
        } elseif (($options['lowercase'] ?? false) === true) {
            $value = mb_strtolower($value, 'UTF-8');
        }

        return ParsedFieldValue::ok($raw, $value);
    }

    public function defaultRules(array $options): array
    {
        $rules = ['string'];

        if (isset($options['max_length']) && is_int($options['max_length']) && $options['max_length'] > 0) {
            $rules[] = 'max:'.$options['max_length'];
        }

        if (isset($options['min_length']) && is_int($options['min_length']) && $options['min_length'] >= 0) {
            $rules[] = 'min:'.$options['min_length'];
        }

        return $rules;
    }

    public function describeForFrontend(array $options): array
    {
        return [
            'type' => $this->name(),
            'input_type' => 'text',
            'max_length' => is_int($options['max_length'] ?? null) ? $options['max_length'] : null,
        ];
    }
}
