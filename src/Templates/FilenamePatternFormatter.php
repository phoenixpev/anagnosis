<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Safely formats smart filenames from patterns such as `{date:Y-m-d}_{slug}_{field}`,
 * stripping path separators, traversal sequences, null bytes, Windows reserved names,
 * and enforcing a strict maximum length.
 *
 * @api
 */
final class FilenamePatternFormatter
{
    public const int DEFAULT_MAX_LENGTH = 120;

    private const int MIN_MAX_LENGTH = 16;

    private const int HARD_MAX_LENGTH = 255;

    /** @var list<string> */
    private const array WINDOWS_RESERVED_NAMES = [
        'con', 'prn', 'aux', 'nul',
        'com1', 'com2', 'com3', 'com4', 'com5', 'com6', 'com7', 'com8', 'com9',
        'lpt1', 'lpt2', 'lpt3', 'lpt4', 'lpt5', 'lpt6', 'lpt7', 'lpt8', 'lpt9',
    ];

    /**
     * Render a pattern into a single traversal-proof filename component.
     *
     * @param  array<string, mixed>  $fields
     */
    public function format(
        string $pattern,
        array $fields = [],
        ?string $slug = null,
        ?string $extension = null,
        ?DateTimeInterface $date = null,
        int $maxLength = self::DEFAULT_MAX_LENGTH,
    ): string {
        $resolvedDate = $date ?? new DateTimeImmutable('now');
        $resolvedSlug = $this->sanitizeSegment($slug ?? 'document', slugify: true);

        $rendered = (string) preg_replace_callback(
            '/\{([a-zA-Z0-9_.-]+)(?::([^}]*))?\}/',
            function (array $matches) use ($fields, $resolvedSlug, $resolvedDate): string {
                $token = $matches[1];
                $argument = $matches[2] ?? '';

                if ($token === 'date') {
                    $safeFormat = $this->sanitizeDateFormat($argument !== '' ? $argument : 'Y-m-d');

                    return $this->sanitizeSegment($resolvedDate->format($safeFormat));
                }

                if ($token === 'slug') {
                    return $resolvedSlug;
                }

                $rawValue = $fields[$token] ?? null;
                if (is_string($rawValue) || is_int($rawValue) || is_float($rawValue)) {
                    return $this->sanitizeSegment((string) $rawValue, slugify: true);
                }

                return '';
            },
            $pattern,
        );

        return $this->sanitizeFilename($rendered, $extension, $maxLength);
    }

    /**
     * Sanitize an individual token value so it cannot inject separators, traversal, or control bytes.
     */
    public function sanitizeSegment(string $value, bool $slugify = false): string
    {
        $clean = str_replace(["\0", '/', '\\'], '_', $value);
        $clean = (string) preg_replace('/[\x00-\x1F\x7F<>:"|?*]+/', '_', $clean);
        $clean = $this->collapseDotRuns($clean);

        if ($slugify) {
            $clean = (string) preg_replace('/[^\p{L}\p{N}_.-]+/u', '-', $clean);
            $clean = (string) preg_replace('/-+/', '-', $clean);
        }

        $clean = (string) preg_replace('/_+/', '_', $clean);

        return trim($clean, ' .-_');
    }

    /**
     * Sanitize a full filename (basename + optional extension) and enforce Windows reserved names and length.
     */
    public function sanitizeFilename(
        string $filename,
        ?string $extension = null,
        int $maxLength = self::DEFAULT_MAX_LENGTH,
    ): string {
        $limit = max(self::MIN_MAX_LENGTH, min(self::HARD_MAX_LENGTH, $maxLength));
        $safeExt = $this->sanitizeExtension($extension);
        $suffix = $safeExt !== '' ? '.'.$safeExt : '';
        $maxBaseLength = max(1, $limit - strlen($suffix));

        $clean = str_replace(["\0", '/', '\\'], '_', $filename);
        $clean = (string) preg_replace('/[\x00-\x1F\x7F<>:"|?*]+/', '_', $clean);
        $clean = $this->collapseDotRuns($clean);
        $clean = (string) preg_replace('/[\s]+/', '_', $clean);
        $clean = (string) preg_replace('/_+/', '_', $clean);
        $clean = (string) preg_replace('/-+/', '-', $clean);
        $clean = trim($clean, ' .-_');

        if ($safeExt !== '' && str_ends_with(strtolower($clean), '.'.$safeExt)) {
            $clean = trim(substr($clean, 0, -(strlen($safeExt) + 1)), ' .-_');
        }

        if ($clean === '') {
            $clean = 'document';
        }

        $clean = $this->guardReservedName($clean);
        $clean = $this->truncateSafely($clean, $maxBaseLength);
        $clean = trim($clean, ' .-_');

        if ($clean === '') {
            $clean = 'document';
        }

        // Re-check reserved names in case truncation exposed one (e.g. `con_something` -> `con`).
        $clean = $this->guardReservedName($clean);
        if (mb_strlen($clean, 'UTF-8') > $maxBaseLength) {
            $clean = $this->truncateSafely($clean, $maxBaseLength);
        }

        $final = $clean.$suffix;

        // Defense-in-depth invariant check.
        $final = str_replace(["\0", '/', '\\'], '_', $final);
        $final = $this->collapseDotRuns($final);

        return $final;
    }

    private function sanitizeDateFormat(string $format): string
    {
        $filtered = (string) preg_replace('/[^YymndjFHhGisAawzL\-_]/', '', $format);

        return $filtered !== '' ? $filtered : 'Y-m-d';
    }

    private function sanitizeExtension(?string $extension): string
    {
        if ($extension === null) {
            return '';
        }

        $stripped = str_replace(["\0", '/', '\\'], '', $extension);
        $clean = strtolower(ltrim(trim($stripped), '.'));
        $clean = (string) preg_replace('/[^a-z0-9]/', '', $clean);

        return substr($clean, 0, 10);
    }

    private function collapseDotRuns(string $value): string
    {
        while (str_contains($value, '..')) {
            $value = str_replace('..', '.', $value);
        }

        return $value;
    }

    private function guardReservedName(string $basename): string
    {
        $stem = strtolower(explode('.', $basename, 2)[0]);

        if (in_array($stem, self::WINDOWS_RESERVED_NAMES, true)) {
            return '_'.$basename;
        }

        return $basename;
    }

    private function truncateSafely(string $value, int $maxLength): string
    {
        if ($maxLength <= 0) {
            return '';
        }

        if (mb_strlen($value, 'UTF-8') <= $maxLength) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $maxLength, 'UTF-8'), " .-_");
    }
}
