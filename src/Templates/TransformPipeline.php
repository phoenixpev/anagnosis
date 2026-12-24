<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use InvalidArgumentException;

/**
 * Deterministic, ReDoS-guarded string transform pipeline for template extraction.
 *
 * @api
 */
final class TransformPipeline
{
    /** @var list<string> */
    public const array ALLOWED_TYPES = [
        'trim',
        'uppercase',
        'lowercase',
        'strip_whitespace',
        'digits_only',
        'collapse_spaces',
        'replace',
        'regex_extract',
        'strip_prefix',
        'strip_suffix',
        'split_take',
    ];

    private const int PCRE_BACKTRACK_LIMIT = 10000;

    /**
     * Apply an ordered list of transform definitions to an extracted string.
     *
     * @param  list<array<string, mixed>>  $transforms
     */
    public function apply(string $value, array $transforms): string
    {
        $current = $value;

        foreach ($transforms as $transform) {
            $current = $this->applyOne($current, $transform);
        }

        return $current;
    }

    /**
     * @param  array<string, mixed>  $transform
     */
    public function applyOne(string $value, array $transform): string
    {
        $type = $transform['type'] ?? null;

        if (! is_string($type) || ! in_array($type, self::ALLOWED_TYPES, true)) {
            $received = is_string($type) ? $type : get_debug_type($type);

            throw new InvalidArgumentException("Unsupported template transform type [{$received}].");
        }

        return match ($type) {
            'trim' => $this->applyTrim($value, $transform),
            'uppercase' => mb_strtoupper($value, 'UTF-8'),
            'lowercase' => mb_strtolower($value, 'UTF-8'),
            'strip_whitespace' => (string) preg_replace('/\s+/u', '', $value),
            'digits_only' => (string) preg_replace('/\D+/', '', $value),
            'collapse_spaces' => trim((string) preg_replace('/\s+/u', ' ', $value)),
            'replace' => $this->applyReplace($value, $transform),
            'regex_extract' => $this->applyRegexExtract($value, $transform),
            'strip_prefix' => $this->applyStripPrefix($value, $transform),
            'strip_suffix' => $this->applyStripSuffix($value, $transform),
            'split_take' => $this->applySplitTake($value, $transform),
        };
    }

    /**
     * Execute a ReDoS-guarded regex match against `$subject` with a tightened backtrack limit.
     *
     * @return list<string>|null
     */
    public static function safeMatch(string $pattern, string $subject): ?array
    {
        $validationError = TemplatePackValidator::validateRegex($pattern);
        if ($validationError !== null) {
            throw new InvalidArgumentException($validationError);
        }

        $compiled = TemplatePackValidator::compileRegex($pattern);
        $previousLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) self::PCRE_BACKTRACK_LIMIT);

        $warningMessage = null;
        set_error_handler(static function (int $severity, string $message) use (&$warningMessage): bool {
            $warningMessage = $message;

            return true;
        });

        try {
            $matched = preg_match($compiled, $subject, $matches);
        } finally {
            restore_error_handler();
            if ($previousLimit !== false) {
                ini_set('pcre.backtrack_limit', $previousLimit);
            }
        }

        if ($matched === false || $warningMessage !== null) {
            $errorCode = preg_last_error();

            throw new InvalidArgumentException(
                "Template regex execution failed (PCRE error code {$errorCode}).",
            );
        }

        if ($matched === 0) {
            return null;
        }

        $captured = [];
        foreach ($matches as $match) {
            $captured[] = (string) $match;
        }

        return $captured;
    }

    /**
     * @param  array<string, mixed>  $transform
     */
    private function applyTrim(string $value, array $transform): string
    {
        $characters = $transform['characters'] ?? null;

        if (is_string($characters) && $characters !== '') {
            return trim($value, $characters);
        }

        return trim($value);
    }

    /**
     * @param  array<string, mixed>  $transform
     */
    private function applyReplace(string $value, array $transform): string
    {
        $search = $transform['search'] ?? ($transform['from'] ?? '');
        $replace = $transform['replace'] ?? ($transform['to'] ?? '');
        $caseInsensitive = (bool) ($transform['case_insensitive'] ?? false);

        if (! is_string($search) || ! is_string($replace)) {
            throw new InvalidArgumentException('Replace transform search and replace values must be strings.');
        }

        if ($search === '') {
            return $value;
        }

        return $caseInsensitive
            ? str_ireplace($search, $replace, $value)
            : str_replace($search, $replace, $value);
    }

    /**
     * @param  array<string, mixed>  $transform
     */
    private function applyRegexExtract(string $value, array $transform): string
    {
        $pattern = $transform['pattern'] ?? null;

        if (! is_string($pattern)) {
            throw new InvalidArgumentException('regex_extract transform requires a string pattern.');
        }

        $groupRaw = $transform['group'] ?? null;
        $defaultRaw = $transform['default'] ?? '';
        $default = is_string($defaultRaw) ? $defaultRaw : '';

        $matches = self::safeMatch($pattern, $value);
        if ($matches === null) {
            return $default;
        }

        if (is_int($groupRaw)) {
            return $matches[$groupRaw] ?? $default;
        }

        return $matches[1] ?? ($matches[0] ?? $default);
    }

    /**
     * @param  array<string, mixed>  $transform
     */
    private function applyStripPrefix(string $value, array $transform): string
    {
        $prefix = $transform['prefix'] ?? ($transform['value'] ?? '');
        $caseInsensitive = (bool) ($transform['case_insensitive'] ?? false);

        if (! is_string($prefix) || $prefix === '') {
            return $value;
        }

        $prefixLength = mb_strlen($prefix, 'UTF-8');
        $head = mb_substr($value, 0, $prefixLength, 'UTF-8');
        $matches = $caseInsensitive
            ? mb_strtolower($head, 'UTF-8') === mb_strtolower($prefix, 'UTF-8')
            : $head === $prefix;

        return $matches ? mb_substr($value, $prefixLength, null, 'UTF-8') : $value;
    }

    /**
     * @param  array<string, mixed>  $transform
     */
    private function applyStripSuffix(string $value, array $transform): string
    {
        $suffix = $transform['suffix'] ?? ($transform['value'] ?? '');
        $caseInsensitive = (bool) ($transform['case_insensitive'] ?? false);

        if (! is_string($suffix) || $suffix === '') {
            return $value;
        }

        $valueLength = mb_strlen($value, 'UTF-8');
        $suffixLength = mb_strlen($suffix, 'UTF-8');

        if ($suffixLength > $valueLength) {
            return $value;
        }

        $tail = mb_substr($value, $valueLength - $suffixLength, $suffixLength, 'UTF-8');
        $matches = $caseInsensitive
            ? mb_strtolower($tail, 'UTF-8') === mb_strtolower($suffix, 'UTF-8')
            : $tail === $suffix;

        return $matches ? mb_substr($value, 0, $valueLength - $suffixLength, 'UTF-8') : $value;
    }

    /**
     * @param  array<string, mixed>  $transform
     */
    private function applySplitTake(string $value, array $transform): string
    {
        $delimiter = $transform['delimiter'] ?? ' ';
        $index = $transform['index'] ?? 0;

        if (! is_string($delimiter) || $delimiter === '') {
            throw new InvalidArgumentException('split_take transform requires a non-empty delimiter string.');
        }

        if (! is_int($index)) {
            throw new InvalidArgumentException('split_take transform requires an integer index.');
        }

        $parts = explode($delimiter, $value);
        $resolvedIndex = $index < 0 ? count($parts) + $index : $index;

        return $parts[$resolvedIndex] ?? '';
    }
}
