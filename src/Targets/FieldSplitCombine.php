<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use InvalidArgumentException;
use Phoenixpev\Anagnosis\Templates\TransformPipeline;

/**
 * 1-to-Many field splitter and Many-to-1 field combiner for deterministic
 * target mapping without domain-specific assumptions.
 *
 * @api
 */
final class FieldSplitCombine
{
    /**
     * Split a single string by delimiter into an associative map keyed by `$targetKeys`.
     *
     * @param  list<string>  $targetKeys
     * @return array<string, string>
     */
    public function split(
        string $value,
        array $targetKeys,
        string $delimiter = ' ',
        bool $mergeRemainderIntoLast = true,
    ): array {
        if ($targetKeys === []) {
            return [];
        }

        if ($delimiter === '') {
            throw new InvalidArgumentException('Field split delimiter must not be empty.');
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return array_fill_keys($targetKeys, '');
        }

        $targetCount = count($targetKeys);

        if ($delimiter === ' ') {
            $limit = $mergeRemainderIntoLast ? $targetCount : PHP_INT_MAX;
            $parts = preg_split('/\s+/u', $trimmed, $limit) ?: [];
        } else {
            $limit = $mergeRemainderIntoLast ? $targetCount : PHP_INT_MAX;
            $parts = explode($delimiter, $trimmed, $limit);
        }

        $result = [];
        foreach ($targetKeys as $index => $key) {
            $result[$key] = trim($parts[$index] ?? '');
        }

        return $result;
    }

    /**
     * Split a multiline string into target keys, optionally ignoring blank lines.
     *
     * @param  list<string>  $targetKeys
     * @return array<string, string>
     */
    public function splitLines(
        string $value,
        array $targetKeys,
        bool $skipEmptyLines = true,
        bool $mergeRemainderIntoLast = true,
    ): array {
        if ($targetKeys === []) {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $value) ?: [];
        $normalized = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($skipEmptyLines && $trimmed === '') {
                continue;
            }
            $normalized[] = $trimmed;
        }

        $targetCount = count($targetKeys);
        $result = [];

        foreach ($targetKeys as $index => $key) {
            if ($mergeRemainderIntoLast && $index === $targetCount - 1 && count($normalized) > $targetCount) {
                $result[$key] = implode("\n", array_slice($normalized, $index));
            } else {
                $result[$key] = $normalized[$index] ?? '';
            }
        }

        return $result;
    }

    /**
     * Split a string using a ReDoS-guarded regex pattern and map capture groups to `$targetKeys`.
     *
     * @param  list<string>  $targetKeys
     * @return array<string, string>
     */
    public function splitByPattern(string $value, string $pattern, array $targetKeys): array
    {
        if ($targetKeys === []) {
            return [];
        }

        $matches = TransformPipeline::safeMatch($pattern, $value);
        if ($matches === null) {
            return array_fill_keys($targetKeys, '');
        }

        $result = [];
        foreach ($targetKeys as $index => $key) {
            $result[$key] = trim($matches[$index + 1] ?? '');
        }

        return $result;
    }

    /**
     * Join multiple field values with `$separator`, skipping null and whitespace-only entries.
     *
     * @param  array<array-key, mixed>  $values
     */
    public function combine(array $values, string $separator = ' '): string
    {
        $parts = [];

        foreach ($values as $value) {
            if ($value === null) {
                continue;
            }

            if (is_string($value) || is_int($value) || is_float($value)) {
                $trimmed = trim((string) $value);
                if ($trimmed !== '') {
                    $parts[] = $trimmed;
                }
            }
        }

        return implode($separator, $parts);
    }

    /**
     * Render a Many-to-1 combination template (e.g. `"{first_name} {last_name}"`),
     * collapsing residual whitespace and duplicate separator punctuation around empty fields.
     *
     * @param  array<string, mixed>  $fields
     */
    public function combineTemplate(string $template, array $fields): string
    {
        $rendered = (string) preg_replace_callback(
            '/\{([a-zA-Z0-9_.-]+)\}/',
            static function (array $matches) use ($fields): string {
                $value = $fields[$matches[1]] ?? null;
                if (is_string($value) || is_int($value) || is_float($value)) {
                    return trim((string) $value);
                }

                return '';
            },
            $template,
        );

        // Clean repeated spaces and orphaned delimiter punctuation from skipped placeholders.
        $cleaned = (string) preg_replace('/[ \t]+/', ' ', $rendered);
        $cleaned = (string) preg_replace('/\s*([,|\/\-])\s*(?:[,|\/\-]\s*)+/', '$1 ', $cleaned);
        $cleaned = (string) preg_replace('/\s+([,;:.])/', '$1', $cleaned);

        return trim($cleaned, " \t\n\r\0\x0B,-|/");
    }
}
