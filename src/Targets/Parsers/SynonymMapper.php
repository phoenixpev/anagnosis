<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Parsers;

/**
 * Case- and whitespace-insensitive canonical alias/synonym mapper with optional
 * fuzzy matching via normalized Levenshtein distance and `similar_text`.
 *
 * @api
 */
final class SynonymMapper
{
    /** @var array<string, string> Normalized alias => canonical key */
    private array $lookup = [];

    /**
     * @param  array<string, list<string>>  $aliases  Map of canonical value => list of synonyms/aliases
     */
    public function __construct(array $aliases = [])
    {
        foreach ($aliases as $canonical => $variants) {
            $normalizedCanonical = $this->normalize($canonical);
            if ($normalizedCanonical !== '') {
                $this->lookup[$normalizedCanonical] = $canonical;
            }

            foreach ($variants as $variant) {
                $normalizedVariant = $this->normalize($variant);
                if ($normalizedVariant !== '') {
                    $this->lookup[$normalizedVariant] = $canonical;
                }
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $aliases
     */
    public static function fromAliases(array $aliases): self
    {
        return new self($aliases);
    }

    /**
     * Map an input string to its canonical value using exact lookup and optional fuzzy threshold.
     */
    public function map(
        string $value,
        ?float $fuzzyThreshold = null,
        bool $returnOriginalOnMiss = false,
    ): ?string {
        $resolved = $this->resolve($value, $fuzzyThreshold);

        if ($resolved['canonical'] !== null) {
            return $resolved['canonical'];
        }

        return $returnOriginalOnMiss ? $value : null;
    }

    /**
     * Resolve an input string and report the canonical match, similarity score, and match type.
     *
     * @return array{canonical: ?string, score: float, match_type: 'exact'|'fuzzy'|'none'}
     */
    public function resolve(string $value, ?float $fuzzyThreshold = null): array
    {
        $normalized = $this->normalize($value);

        if ($normalized === '') {
            return [
                'canonical' => null,
                'score' => 0.0,
                'match_type' => 'none',
            ];
        }

        if (isset($this->lookup[$normalized])) {
            return [
                'canonical' => $this->lookup[$normalized],
                'score' => 1.0,
                'match_type' => 'exact',
            ];
        }

        if ($fuzzyThreshold === null) {
            return [
                'canonical' => null,
                'score' => 0.0,
                'match_type' => 'none',
            ];
        }

        $threshold = max(0.0, min(1.0, $fuzzyThreshold));
        $bestCanonical = null;
        $bestScore = 0.0;

        foreach ($this->lookup as $alias => $canonical) {
            $score = $this->similarity($normalized, $alias);

            if ($score > $bestScore || ($score === $bestScore && $bestCanonical !== null && strcmp($canonical, $bestCanonical) < 0)) {
                $bestScore = $score;
                $bestCanonical = $canonical;
            }
        }

        if ($bestCanonical !== null && $bestScore >= $threshold) {
            return [
                'canonical' => $bestCanonical,
                'score' => round($bestScore, 4),
                'match_type' => 'fuzzy',
            ];
        }

        return [
            'canonical' => null,
            'score' => round($bestScore, 4),
            'match_type' => 'none',
        ];
    }

    private function normalize(string $value): string
    {
        $lower = mb_strtolower($value, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $lower));
    }

    private function similarity(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }

        if ($a === '' || $b === '') {
            return 0.0;
        }

        $percent = 0.0;
        similar_text($a, $b, $percent);
        $similarScore = $percent / 100.0;

        $isAscii = preg_match('/^[\x00-\x7F]*$/', $a) === 1 && preg_match('/^[\x00-\x7F]*$/', $b) === 1;
        if ($isAscii && strlen($a) <= 255 && strlen($b) <= 255) {
            $maxLength = max(strlen($a), strlen($b));
            $distance = levenshtein($a, $b);

            if ($distance >= 0) {
                $levScore = 1.0 - ($distance / $maxLength);

                return max(0.0, min(1.0, (0.5 * $levScore) + (0.5 * $similarScore)));
            }
        }

        return max(0.0, min(1.0, $similarScore));
    }
}
