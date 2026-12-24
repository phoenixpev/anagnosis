<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use DateTimeImmutable;
use DateTimeInterface;
use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Strict date parser returning YYYY-MM-DD without throwing exceptions or rolling over invalid dates.
 *
 * @api
 */
final class DateFieldType implements OcrFieldType
{
    /** @var list<string> */
    private const array DAY_FIRST_FORMATS = [
        'Y-m-d',
        'd/m/Y',
        'd-m-Y',
        'd.m.Y',
        'Y/m/d',
        'j M Y',
        'd M Y',
        'j F Y',
        'd F Y',
        'F j, Y',
        'M j, Y',
        'd-M-Y',
    ];

    /** @var list<string> */
    private const array MONTH_FIRST_FORMATS = [
        'Y-m-d',
        'm/d/Y',
        'm-d-Y',
        'Y/m/d',
        'F j, Y',
        'M j, Y',
        'j M Y',
        'd M Y',
        'j F Y',
        'd F Y',
        'd-M-Y',
        'd.m.Y',
    ];

    public function name(): string
    {
        return 'date';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        if ($raw instanceof DateTimeInterface) {
            return ParsedFieldValue::ok($raw, $raw->format('Y-m-d'));
        }

        if (! is_string($raw)) {
            return ParsedFieldValue::fail($raw, 'Expected a date string (DD/MM/YYYY or YYYY-MM-DD).');
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        $formats = $this->resolveFormats($options);

        foreach ($formats as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!'.$format, $trimmed);
            $errors = DateTimeImmutable::getLastErrors();

            if (
                $parsed instanceof DateTimeImmutable
                && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                && strcasecmp($parsed->format($format), $trimmed) === 0
            ) {
                return ParsedFieldValue::ok(
                    $raw,
                    $parsed->format('Y-m-d'),
                    [],
                    ['matched_format' => $format],
                );
            }
        }

        return ParsedFieldValue::fail(
            $raw,
            "Could not parse '{$trimmed}' as a valid date (expected DD/MM/YYYY or YYYY-MM-DD).",
        );
    }

    public function defaultRules(array $options): array
    {
        return ['date_format:Y-m-d'];
    }

    public function describeForFrontend(array $options): array
    {
        return [
            'type' => $this->name(),
            'input_type' => 'date',
            'format' => is_string($options['format'] ?? null) ? $options['format'] : 'Y-m-d',
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function resolveFormats(array $options): array
    {
        $customFormats = $options['formats'] ?? null;

        if (is_array($customFormats) && $customFormats !== []) {
            return array_values(array_filter($customFormats, 'is_string'));
        }

        $explicitFormat = $options['format'] ?? null;
        if (is_string($explicitFormat) && $explicitFormat !== '') {
            return [$explicitFormat];
        }

        $dayFirst = $options['day_first'] ?? null;
        if ($dayFirst === false) {
            return self::MONTH_FIRST_FORMATS;
        }

        $locale = is_string($options['locale'] ?? null) ? $options['locale'] : '';
        if (str_starts_with(str_replace('-', '_', $locale), 'en_US')) {
            return self::MONTH_FIRST_FORMATS;
        }

        return self::DAY_FIRST_FORMATS;
    }
}
