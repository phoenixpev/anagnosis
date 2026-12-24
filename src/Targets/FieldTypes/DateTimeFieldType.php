<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Strict date-time parser avoiding loose strtotime()/Carbon coercion and silent date rollovers.
 *
 * @api
 */
final class DateTimeFieldType implements OcrFieldType
{
    /** @var list<string> */
    private const array TZ_FORMATS = [
        'Y-m-d\TH:i:s.uP',
        'Y-m-d\TH:i:sP',
        'Y-m-d H:i:sP',
        'Y-m-d\TH:i:s\Z',
        'Y-m-d\TH:i:s.u\Z',
        'Y-m-d H:i:s\Z',
    ];

    /** @var list<string> */
    private const array NAIVE_DAY_FIRST_FORMATS = [
        'Y-m-d\TH:i:s',
        'Y-m-d\TH:i',
        'Y-m-d H:i:s',
        'Y-m-d H:i',
        'd/m/Y H:i:s',
        'd/m/Y H:i',
        'd-m-Y H:i:s',
        'd-m-Y H:i',
        'd.m.Y H:i:s',
        'd.m.Y H:i',
    ];

    /** @var list<string> */
    private const array NAIVE_MONTH_FIRST_FORMATS = [
        'Y-m-d\TH:i:s',
        'Y-m-d\TH:i',
        'Y-m-d H:i:s',
        'Y-m-d H:i',
        'm/d/Y H:i:s',
        'm/d/Y H:i',
        'm-d-Y H:i:s',
        'm-d-Y H:i',
    ];

    public function name(): string
    {
        return 'datetime';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        $outputFormat = is_string($options['output_format'] ?? null) && $options['output_format'] !== ''
            ? $options['output_format']
            : null;
        $timezone = $this->resolveTimezone($options['timezone'] ?? null);

        if ($raw instanceof DateTimeInterface) {
            return ParsedFieldValue::ok(
                $raw,
                $raw->format($outputFormat ?? DateTimeInterface::ATOM),
            );
        }

        if (! is_string($raw)) {
            return ParsedFieldValue::fail($raw, 'Expected a date-time string (ISO 8601 or YYYY-MM-DD HH:MM).');
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        $customFormats = $options['formats'] ?? null;
        if (is_array($customFormats) && $customFormats !== []) {
            foreach ($customFormats as $format) {
                if (! is_string($format) || $format === '') {
                    continue;
                }

                $parsed = $this->tryParseStrict($trimmed, $format, $timezone);
                if ($parsed !== null) {
                    return ParsedFieldValue::ok(
                        $raw,
                        $parsed->format($outputFormat ?? 'Y-m-d\TH:i:sP'),
                        [],
                        ['matched_format' => $format],
                    );
                }
            }

            return ParsedFieldValue::fail(
                $raw,
                "Could not parse '{$trimmed}' as a valid date and time.",
            );
        }

        foreach (self::TZ_FORMATS as $format) {
            $parsed = $this->tryParseStrict($trimmed, $format, new DateTimeZone('UTC'), checkRoundTrip: false);
            if ($parsed !== null) {
                return ParsedFieldValue::ok(
                    $raw,
                    $parsed->format($outputFormat ?? 'Y-m-d\TH:i:sP'),
                    [],
                    ['matched_format' => $format],
                );
            }
        }

        $dayFirst = ($options['day_first'] ?? null) !== false
            && ! str_starts_with(str_replace('-', '_', is_string($options['locale'] ?? null) ? $options['locale'] : ''), 'en_US');
        $naiveFormats = $dayFirst ? self::NAIVE_DAY_FIRST_FORMATS : self::NAIVE_MONTH_FIRST_FORMATS;

        foreach ($naiveFormats as $format) {
            $parsed = $this->tryParseStrict($trimmed, $format, $timezone);
            if ($parsed !== null) {
                $defaultOutput = $timezone !== null ? 'Y-m-d\TH:i:sP' : 'Y-m-d\TH:i:s';

                return ParsedFieldValue::ok(
                    $raw,
                    $parsed->format($outputFormat ?? $defaultOutput),
                    [],
                    ['matched_format' => $format],
                );
            }
        }

        return ParsedFieldValue::fail(
            $raw,
            "Could not parse '{$trimmed}' as a valid date and time (expected ISO 8601 or YYYY-MM-DD HH:MM).",
        );
    }

    public function defaultRules(array $options): array
    {
        return ['date'];
    }

    public function describeForFrontend(array $options): array
    {
        return [
            'type' => $this->name(),
            'input_type' => 'datetime-local',
            'timezone' => is_string($options['timezone'] ?? null) ? $options['timezone'] : null,
        ];
    }

    private function tryParseStrict(
        string $value,
        string $format,
        ?DateTimeZone $timezone,
        bool $checkRoundTrip = true,
    ): ?DateTimeImmutable {
        $parsed = $timezone !== null
            ? DateTimeImmutable::createFromFormat('!'.$format, $value, $timezone)
            : DateTimeImmutable::createFromFormat('!'.$format, $value);
        $errors = DateTimeImmutable::getLastErrors();

        if (! $parsed instanceof DateTimeImmutable) {
            return null;
        }

        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        if ($checkRoundTrip && $parsed->format($format) !== $value) {
            return null;
        }

        return $parsed;
    }

    private function resolveTimezone(mixed $raw): ?DateTimeZone
    {
        if ($raw instanceof DateTimeZone) {
            return $raw;
        }

        if (is_string($raw) && $raw !== '') {
            try {
                return new DateTimeZone($raw);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }
}
