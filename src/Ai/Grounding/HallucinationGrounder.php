<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Grounding;

use Phoenixpev\Anagnosis\Data\OcrResult;

/**
 * Verifies AI-extracted field values and JSON scalars against OCR page words.
 *
 * Applies case-, whitespace-, and punctuation-normalized matching with conservative
 * edit-distance fuzziness restricted strictly to non-numeric words so altered digits,
 * identifiers, or amounts are never falsely marked as grounded.
 *
 * @api
 */
final class HallucinationGrounder
{
    public const string UNVERIFIED_BADGE = 'unverified_not_found_on_page';

    private const int MAX_CONCAT_SPAN = 6;

    /**
     * Verify AI-extracted fields (flattening nested arrays with dot notation) against OCR words.
     *
     * @param  array<string, mixed>  $extractedFields
     * @return array<string, array{
     *     grounded: bool,
     *     matched_word_confidence: ?float,
     *     matched_page: ?int,
     *     badge: ?string
     * }>
     */
    public function verify(array $extractedFields, OcrResult $result): array
    {
        $pageTokens = $this->indexResultTokens($result);
        $flattened = $this->flattenScalars($extractedFields);
        $report = [];

        foreach ($flattened as $path => $scalarText) {
            $report[$path] = $this->matchAgainstIndex($scalarText, $pageTokens);
        }

        return $report;
    }

    /**
     * Verify a single scalar value against the OCR words of an `OcrResult`.
     *
     * @return array{
     *     grounded: bool,
     *     matched_word_confidence: ?float,
     *     matched_page: ?int,
     *     badge: ?string
     * }
     */
    public function verifyValue(mixed $value, OcrResult $result): array
    {
        $text = $this->scalarToString($value);
        if ($text === null) {
            return $this->ungrounded();
        }

        return $this->matchAgainstIndex($text, $this->indexResultTokens($result));
    }

    /**
     * @param  list<array{page: ?int, tokens: list<array{raw: string, norm: string, compact: string, numeric: ?string, confidence: float}>}>  $pageIndex
     * @return array{
     *     grounded: bool,
     *     matched_word_confidence: ?float,
     *     matched_page: ?int,
     *     badge: ?string
     * }
     */
    private function matchAgainstIndex(string $value, array $pageIndex): array
    {
        $targetTokens = $this->tokenize($value);
        if ($targetTokens === []) {
            return $this->ungrounded();
        }

        $targetCompact = $this->compactForm($value);
        $targetNumeric = $this->canonicalNumeric($value);
        $windowSize = count($targetTokens);

        /** @var array{exact: bool, confidence: float, page: ?int}|null $best */
        $best = null;

        foreach ($pageIndex as $pageEntry) {
            $tokens = $pageEntry['tokens'];
            $tokenCount = count($tokens);
            $pageNumber = $pageEntry['page'];

            if ($tokenCount === 0) {
                continue;
            }

            // 1. Sliding window token-by-token match (supports exact, numeric-canonical, and alpha-only fuzzy).
            if ($windowSize <= $tokenCount) {
                $limit = $tokenCount - $windowSize;

                for ($start = 0; $start <= $limit; $start++) {
                    $allExact = true;
                    $matchedAll = true;
                    $minConfidence = 1.0;

                    for ($offset = 0; $offset < $windowSize; $offset++) {
                        $target = $targetTokens[$offset];
                        $word = $tokens[$start + $offset];
                        $matchKind = $this->compareTokens($target, $word);

                        if ($matchKind === 'none') {
                            $matchedAll = false;

                            break;
                        }

                        if ($matchKind === 'fuzzy') {
                            $allExact = false;
                        }

                        if ($word['confidence'] < $minConfidence) {
                            $minConfidence = $word['confidence'];
                        }
                    }

                    if (! $matchedAll) {
                        continue;
                    }

                    $best = $this->preferBest($best, $allExact, $minConfidence, $pageNumber);
                }
            }

            // 2. Concatenated contiguous-span fallback for split identifiers (e.g. spaced IBANs or currency symbols).
            if ($targetCompact !== '' && mb_strlen($targetCompact, 'UTF-8') >= 2) {
                $maxSpan = min(self::MAX_CONCAT_SPAN, $tokenCount);

                for ($start = 0; $start < $tokenCount; $start++) {
                    $concatCompact = '';
                    $concatRaw = '';
                    $minConfidence = 1.0;

                    for ($span = 0; $span < $maxSpan && ($start + $span) < $tokenCount; $span++) {
                        $word = $tokens[$start + $span];
                        $concatCompact .= $word['compact'];
                        $concatRaw .= $word['raw'];

                        if ($word['confidence'] < $minConfidence) {
                            $minConfidence = $word['confidence'];
                        }

                        if ($span === 0) {
                            continue;
                        }

                        if ($targetNumeric !== null) {
                            $concatNumeric = $this->canonicalNumeric($concatRaw);
                            if ($concatNumeric !== null && $concatNumeric === $targetNumeric) {
                                $best = $this->preferBest($best, true, $minConfidence, $pageNumber);

                                break;
                            }
                        } elseif ($concatCompact === $targetCompact) {
                            $best = $this->preferBest($best, true, $minConfidence, $pageNumber);

                            break;
                        }

                        if (mb_strlen($concatCompact, 'UTF-8') > mb_strlen($targetCompact, 'UTF-8') + 2) {
                            break;
                        }
                    }
                }
            }
        }

        if ($best === null) {
            return $this->ungrounded();
        }

        return [
            'grounded' => true,
            'matched_word_confidence' => round($best['confidence'], 4),
            'matched_page' => $best['page'],
            'badge' => null,
        ];
    }

    /**
     * @param  array{raw: string, norm: string, compact: string, numeric: ?string}  $target
     * @param  array{raw: string, norm: string, compact: string, numeric: ?string, confidence: float}  $word
     * @return 'exact'|'fuzzy'|'none'
     */
    private function compareTokens(array $target, array $word): string
    {
        if ($target['norm'] === $word['norm'] && $target['norm'] !== '') {
            return 'exact';
        }

        if ($target['numeric'] !== null && $word['numeric'] !== null) {
            return $target['numeric'] === $word['numeric'] ? 'exact' : 'none';
        }

        if ($target['numeric'] !== null || $word['numeric'] !== null) {
            return 'none';
        }

        if ($target['compact'] === $word['compact'] && $target['compact'] !== '') {
            return 'exact';
        }

        // Never apply fuzzy edit distance to any digit-bearing token to protect IDs, dates, and amounts.
        if ($this->containsDigit($target['norm']) || $this->containsDigit($word['norm'])) {
            return 'none';
        }

        $targetLength = mb_strlen($target['norm'], 'UTF-8');
        $wordLength = mb_strlen($word['norm'], 'UTF-8');

        $maxDistance = match (true) {
            $targetLength >= 8 => 2,
            $targetLength >= 5 => 1,
            default => 0,
        };

        if ($maxDistance === 0 || abs($targetLength - $wordLength) > $maxDistance) {
            return 'none';
        }

        $distance = $this->boundedLevenshtein($target['norm'], $word['norm'], $maxDistance);

        return $distance <= $maxDistance ? 'fuzzy' : 'none';
    }

    /**
     * @param  array{exact: bool, confidence: float, page: ?int}|null  $current
     * @return array{exact: bool, confidence: float, page: ?int}
     */
    private function preferBest(?array $current, bool $exact, float $confidence, ?int $page): array
    {
        if ($current === null) {
            return ['exact' => $exact, 'confidence' => $confidence, 'page' => $page];
        }

        if ($exact && ! $current['exact']) {
            return ['exact' => true, 'confidence' => $confidence, 'page' => $page];
        }

        if ($exact === $current['exact'] && $confidence > $current['confidence']) {
            return ['exact' => $exact, 'confidence' => $confidence, 'page' => $page];
        }

        return $current;
    }

    /**
     * @return list<array{page: ?int, tokens: list<array{raw: string, norm: string, compact: string, numeric: ?string, confidence: float}>}>
     */
    private function indexResultTokens(OcrResult $result): array
    {
        $indexed = [];

        foreach ($result->pages as $page) {
            $tokens = [];

            if ($page->words !== []) {
                foreach ($page->words as $word) {
                    $normalized = $this->normalizeToken($word->text);
                    if ($normalized['norm'] === '' && $normalized['compact'] === '') {
                        continue;
                    }

                    $tokens[] = [
                        'raw' => $normalized['raw'],
                        'norm' => $normalized['norm'],
                        'compact' => $normalized['compact'],
                        'numeric' => $normalized['numeric'],
                        'confidence' => $word->confidence,
                    ];
                }
            } else {
                $pageText = $page->text();
                foreach ($this->tokenize($pageText) as $part) {
                    $tokens[] = [
                        'raw' => $part['raw'],
                        'norm' => $part['norm'],
                        'compact' => $part['compact'],
                        'numeric' => $part['numeric'],
                        'confidence' => $page->averageConfidence,
                    ];
                }
            }

            $indexed[] = [
                'page' => $page->pageNumber,
                'tokens' => $tokens,
            ];
        }

        if ($indexed === [] && trim($result->text) !== '') {
            $tokens = [];
            foreach ($this->tokenize($result->text) as $part) {
                $tokens[] = [
                    'raw' => $part['raw'],
                    'norm' => $part['norm'],
                    'compact' => $part['compact'],
                    'numeric' => $part['numeric'],
                    'confidence' => $result->averageConfidence,
                ];
            }

            $indexed[] = [
                'page' => null,
                'tokens' => $tokens,
            ];
        }

        return $indexed;
    }

    /**
     * @return list<array{raw: string, norm: string, compact: string, numeric: ?string}>
     */
    private function tokenize(string $text): array
    {
        $parts = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($parts)) {
            return [];
        }

        $tokens = [];
        foreach ($parts as $part) {
            $normalized = $this->normalizeToken($part);
            if ($normalized['norm'] === '' && $normalized['compact'] === '') {
                continue;
            }

            $tokens[] = $normalized;
        }

        return $tokens;
    }

    /**
     * @return array{raw: string, norm: string, compact: string, numeric: ?string}
     */
    private function normalizeToken(string $raw): array
    {
        $lower = mb_strtolower(trim($raw), 'UTF-8');
        $lower = (string) preg_replace('/[\x{2018}\x{2019}]/u', "'", $lower);
        $lower = (string) preg_replace('/[\x{201C}\x{201D}]/u', '"', $lower);
        $lower = (string) preg_replace('/[\x{2010}-\x{2015}]/u', '-', $lower);

        $stripped = (string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $lower);
        $compact = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $stripped);

        return [
            'raw' => $lower,
            'norm' => $stripped,
            'compact' => $compact,
            'numeric' => $this->canonicalNumeric($lower),
        ];
    }

    private function compactForm(string $raw): string
    {
        $lower = mb_strtolower(trim($raw), 'UTF-8');

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $lower);
    }

    /**
     * Normalize numeric literals (including locale thousands/decimal separators)
     * without float rounding loss on long digit strings.
     */
    private function canonicalNumeric(string $raw): ?string
    {
        $trimmed = trim($raw);
        // Strip only currency symbols, surrounding whitespace, and sentence punctuation
        // so letter-prefixed identifiers (e.g. "AB-123" vs "CD-123") never collide.
        $cleaned = (string) preg_replace('/^[\p{Sc}\s(]+|[\p{Sc}\s.,;:!?)]+$/u', '', $trimmed);

        if ($cleaned === '' || preg_match('/^[+\-]?\d[\d.,\s]*$/', $cleaned) !== 1) {
            return null;
        }

        $sign = '';
        if ($cleaned[0] === '+' || $cleaned[0] === '-') {
            $sign = $cleaned[0] === '-' ? '-' : '';
            $cleaned = substr($cleaned, 1);
        }

        $cleaned = (string) preg_replace('/\s+/', '', $cleaned);
        if ($cleaned === '' || preg_match('/^\d/', $cleaned) !== 1) {
            return null;
        }

        $lastDot = strrpos($cleaned, '.');
        $lastComma = strrpos($cleaned, ',');
        $normalized = $cleaned;

        if ($lastDot !== false && $lastComma !== false) {
            $decimalSep = $lastComma > $lastDot ? ',' : '.';
            $thousandsSep = $decimalSep === ',' ? '.' : ',';
            $normalized = str_replace($thousandsSep, '', $cleaned);
            $normalized = str_replace($decimalSep, '.', $normalized);
        } elseif ($lastComma !== false) {
            $parts = explode(',', $cleaned);
            if (count($parts) === 2 && strlen($parts[1]) !== 3) {
                $normalized = $parts[0].'.'.$parts[1];
            } elseif (count($parts) > 1 && strlen($parts[count($parts) - 1]) === 3) {
                $normalized = implode('', $parts);
            } else {
                $normalized = str_replace(',', '.', $cleaned);
            }
        } elseif ($lastDot !== false) {
            $parts = explode('.', $cleaned);
            if (count($parts) > 2) {
                $last = array_pop($parts);
                $normalized = strlen($last) === 3
                    ? implode('', $parts).$last
                    : implode('', $parts).'.'.$last;
            }
        }

        if (preg_match('/^\d+(?:\.\d+)?$/', $normalized) !== 1) {
            return null;
        }

        if (str_contains($normalized, '.')) {
            [$intPart, $fracPart] = explode('.', $normalized, 2);
            $intPart = ltrim($intPart, '0');
            $intPart = $intPart === '' ? '0' : $intPart;
            $fracPart = rtrim($fracPart, '0');

            return $fracPart === '' ? $sign.$intPart : $sign.$intPart.'.'.$fracPart;
        }

        $intPart = ltrim($normalized, '0');

        return $sign.($intPart === '' ? '0' : $intPart);
    }

    private function containsDigit(string $value): bool
    {
        return preg_match('/\p{N}/u', $value) === 1;
    }

    private function boundedLevenshtein(string $a, string $b, int $maxDistance): int
    {
        if (strlen($a) <= 255 && strlen($b) <= 255 && preg_match('/[^\x00-\x7F]/', $a.$b) !== 1) {
            return levenshtein($a, $b);
        }

        $charsA = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY);
        $charsB = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY);

        if (! is_array($charsA) || ! is_array($charsB)) {
            return $maxDistance + 1;
        }

        $lenA = count($charsA);
        $lenB = count($charsB);

        if (abs($lenA - $lenB) > $maxDistance) {
            return $maxDistance + 1;
        }

        /** @var list<int> $previous */
        $previous = range(0, $lenB);

        for ($i = 1; $i <= $lenA; $i++) {
            /** @var list<int> $current */
            $current = [$i];
            $rowMin = $i;

            for ($j = 1; $j <= $lenB; $j++) {
                $cost = $charsA[$i - 1] === $charsB[$j - 1] ? 0 : 1;
                $value = min(
                    $previous[$j] + 1,
                    $current[$j - 1] + 1,
                    $previous[$j - 1] + $cost,
                );
                $current[$j] = $value;
                if ($value < $rowMin) {
                    $rowMin = $value;
                }
            }

            if ($rowMin > $maxDistance) {
                return $maxDistance + 1;
            }

            $previous = $current;
        }

        return $previous[$lenB];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, string>
     */
    private function flattenScalars(array $values, string $prefix = ''): array
    {
        $result = [];

        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                foreach ($this->flattenScalars($value, $path) as $nestedPath => $nestedScalar) {
                    $result[$nestedPath] = $nestedScalar;
                }

                continue;
            }

            $scalar = $this->scalarToString($value);
            if ($scalar !== null) {
                $result[$path] = $scalar;
            }
        }

        return $result;
    }

    private function scalarToString(mixed $value): ?string
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed !== '' ? $trimmed : null;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }

            return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return null;
    }

    /**
     * @return array{grounded: false, matched_word_confidence: null, matched_page: null, badge: string}
     */
    private function ungrounded(): array
    {
        return [
            'grounded' => false,
            'matched_word_confidence' => null,
            'matched_page' => null,
            'badge' => self::UNVERIFIED_BADGE,
        ];
    }
}
