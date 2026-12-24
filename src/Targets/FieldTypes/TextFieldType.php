<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Multi-line text field parser preserving paragraph line breaks.
 *
 * @api
 */
final class TextFieldType implements OcrFieldType
{
    public function name(): string
    {
        return 'text';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        if (is_bool($raw) || is_array($raw) || (is_object($raw) && ! method_exists($raw, '__toString'))) {
            return ParsedFieldValue::fail($raw, 'Expected a text block value.');
        }

        $value = str_replace(["\r\n", "\r"], "\n", (string) $raw);

        if (($options['trim'] ?? true) === true) {
            $value = trim($value);
        }

        if ($value === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        return ParsedFieldValue::ok($raw, $value);
    }

    public function defaultRules(array $options): array
    {
        $rules = ['string'];

        if (isset($options['max_length']) && is_int($options['max_length']) && $options['max_length'] > 0) {
            $rules[] = 'max:'.$options['max_length'];
        }

        return $rules;
    }

    public function describeForFrontend(array $options): array
    {
        return [
            'type' => $this->name(),
            'input_type' => 'textarea',
            'max_length' => is_int($options['max_length'] ?? null) ? $options['max_length'] : null,
        ];
    }
}
