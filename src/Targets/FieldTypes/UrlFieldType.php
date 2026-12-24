<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\FieldTypes;

use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * URL field parser with strict scheme allowlisting to block javascript:/data: payloads.
 *
 * @api
 */
final class UrlFieldType implements OcrFieldType
{
    /** @var list<string> */
    private const array DEFAULT_SCHEMES = ['http', 'https'];

    public function name(): string
    {
        return 'url';
    }

    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue
    {
        if ($raw === null) {
            return ParsedFieldValue::ok($raw, null);
        }

        if (! is_string($raw)) {
            return ParsedFieldValue::fail($raw, 'Expected a URL string.');
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return ParsedFieldValue::ok($raw, null);
        }

        $candidate = $trimmed;
        if (($options['allow_scheme_less'] ?? false) === true && ! str_contains($candidate, '://') && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}(?:\/.*)?$/i', $candidate) === 1) {
            $candidate = 'https://'.$candidate;
        }

        if (filter_var($candidate, FILTER_VALIDATE_URL) === false) {
            return ParsedFieldValue::fail($raw, "Could not parse '{$trimmed}' as a valid URL.");
        }

        $scheme = parse_url($candidate, PHP_URL_SCHEME);
        $host = parse_url($candidate, PHP_URL_HOST);

        $allowedSchemes = $this->resolveSchemes($options);

        if (! is_string($scheme) || ! in_array(strtolower($scheme), $allowedSchemes, true) || ! is_string($host) || $host === '') {
            $allowed = implode(', ', $allowedSchemes);

            return ParsedFieldValue::fail($raw, "URL '{$trimmed}' must use an allowed scheme ({$allowed}).");
        }

        return ParsedFieldValue::ok($raw, $candidate);
    }

    public function defaultRules(array $options): array
    {
        return ['url'];
    }

    public function describeForFrontend(array $options): array
    {
        return [
            'type' => $this->name(),
            'input_type' => 'url',
            'schemes' => $this->resolveSchemes($options),
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function resolveSchemes(array $options): array
    {
        $configured = $options['schemes'] ?? null;

        if (! is_array($configured) || $configured === []) {
            return self::DEFAULT_SCHEMES;
        }

        $schemes = [];
        foreach ($configured as $scheme) {
            if (is_string($scheme) && $scheme !== '') {
                $schemes[] = strtolower($scheme);
            }
        }

        return $schemes !== [] ? $schemes : self::DEFAULT_SCHEMES;
    }
}
