<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Strict email field parser validating syntax without silently mutating broken OCR addresses.
 *
 * @api
 */
final class EmailFieldType implements OcrFieldType
{
    public function name(): string
    {
        return 'email';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        if (! is_string($raw)) {
            return ParsedFieldValue::fail($raw, 'Expected an email string.');
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        if (str_starts_with($trimmed, '<') && str_ends_with($trimmed, '>')) {
            $trimmed = trim(substr($trimmed, 1, -1));
        }

        $normalized = ($options['preserve_case'] ?? false) === true
            ? $trimmed
            : mb_strtolower($trimmed, 'UTF-8');

        if (filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            return ParsedFieldValue::fail($raw, "Could not parse '{$trimmed}' as a valid email.");
        }

        return ParsedFieldValue::ok($raw, $normalized);
    }

    public function defaultRules(array $options): array
    {
        return ['email'];
    }

    public function describeForFrontend(array $options): array
    {
        return [
            'type' => $this->name(),
            'input_type' => 'email',
        ];
    }
}
