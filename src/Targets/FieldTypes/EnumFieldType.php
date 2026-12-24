<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use BackedEnum;
use Illuminate\Validation\Rule;
use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Enum parser supporting PHP BackedEnum classes and explicit value allowlists.
 *
 * @api
 */
final class EnumFieldType implements OcrFieldType
{
    public function name(): string
    {
        return 'enum';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        if ($raw instanceof BackedEnum) {
            $raw = $raw->value;
        }

        if (! is_string($raw) && ! is_int($raw)) {
            return ParsedFieldValue::fail($raw, 'Expected an allowed enum value.');
        }

        if (is_string($raw) && trim($raw) === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        $caseInsensitive = (bool) ($options['case_insensitive'] ?? true);
        $allowedMap = $this->resolveAllowedMap($options);

        if ($allowedMap === []) {
            return ParsedFieldValue::fail($raw, 'No allowed values are configured for this enum field.');
        }

        $needle = is_string($raw) ? trim($raw) : (string) $raw;

        foreach ($allowedMap as $alias => $canonical) {
            $matches = $caseInsensitive
                ? mb_strtolower($alias, 'UTF-8') === mb_strtolower($needle, 'UTF-8')
                : $alias === $needle;

            if ($matches) {
                return ParsedFieldValue::ok($raw, $canonical);
            }
        }

        $allowedList = implode(', ', array_unique(array_map(static fn (string|int $v): string => (string) $v, array_values($allowedMap))));

        return ParsedFieldValue::fail($raw, "Value '{$needle}' is not allowed. Expected one of: {$allowedList}.");
    }

    public function defaultRules(array $options): array
    {
        $enumClass = $options['enum'] ?? null;

        if (is_string($enumClass) && is_subclass_of($enumClass, BackedEnum::class)) {
            return [Rule::enum($enumClass)];
        }

        $values = array_values(array_unique(array_values($this->resolveAllowedMap($options)), SORT_REGULAR));

        return $values !== [] ? [Rule::in($values)] : [];
    }

    public function describeForFrontend(array $options): array
    {
        $allowed = array_values(array_unique(array_values($this->resolveAllowedMap($options)), SORT_REGULAR));

        return [
            'type' => $this->name(),
            'input_type' => 'select',
            'values' => $allowed,
        ];
    }

    /**
     * Map accepted input aliases (backed values + case names) to canonical backed values.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, string|int>
     */
    private function resolveAllowedMap(array $options): array
    {
        $enumClass = $options['enum'] ?? null;
        $map = [];

        if (is_string($enumClass) && is_subclass_of($enumClass, BackedEnum::class)) {
            $matchName = (bool) ($options['match_name'] ?? true);

            foreach ($enumClass::cases() as $case) {
                $map[(string) $case->value] = $case->value;
                if ($matchName) {
                    $map[$case->name] = $case->value;
                }
            }

            return $map;
        }

        $values = $options['values'] ?? null;
        if (! is_array($values)) {
            return [];
        }

        $isList = array_is_list($values);

        foreach ($values as $key => $value) {
            if ($isList && (is_string($value) || is_int($value))) {
                $map[(string) $value] = $value;
            } elseif (! $isList && (is_string($key) || is_int($key))) {
                $map[(string) $key] = $key;
                if (is_string($value) && $value !== '') {
                    $map[$value] = $key;
                }
            }
        }

        return $map;
    }
}
