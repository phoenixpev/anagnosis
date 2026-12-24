<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Data\ShiftVector;
use Phoenixpev\Anagnosis\Data\TemplateCandidateScore;
use Phoenixpev\Anagnosis\Data\TemplateMatchResult;
use Phoenixpev\Anagnosis\Enums\TemplateMode;
use Phoenixpev\Anagnosis\Events\OcrTemplateApplied;
use Phoenixpev\Anagnosis\Events\OcrTemplateMatched;

/**
 * 100% deterministic, zero-AI multi-signal template scorer and matcher.
 *
 * Scores candidates using:
 * - `text_score` (anchor & fuzzy phrase matching via normalized Levenshtein / similar_text)
 * - `layout_score` (relative anchor geometry residual after shift alignment)
 * - `visual_score` (64-bit dHash Hamming similarity when available)
 * - `structure_score` (page aspect ratio + expected page count)
 *
 * Enforces instant veto (`score = 0.0`) whenever any `negative_anchor` matches.
 *
 * @api
 */
final class TemplateMatcher
{
    private const float DEFAULT_AUTO_APPLY_THRESHOLD = 0.85;

    private const float DEFAULT_SUGGEST_THRESHOLD = 0.60;

    private const float DEFAULT_ANCHOR_TOLERANCE = 0.80;

    private const float DEFAULT_NEGATIVE_ANCHOR_TOLERANCE = 0.85;

    private const float WEIGHT_TEXT = 0.45;

    private const float WEIGHT_LAYOUT = 0.25;

    private const float WEIGHT_VISUAL = 0.15;

    private const float WEIGHT_STRUCTURE = 0.15;

    private readonly ?float $autoApplyThresholdOverride;

    private readonly ?float $suggestThresholdOverride;

    public function __construct(
        private readonly ShiftAligner $aligner = new ShiftAligner,
        private readonly VisualHasher $visualHasher = new VisualHasher,
        ?float $autoApplyThreshold = null,
        ?float $suggestThreshold = null,
    ) {
        $this->autoApplyThresholdOverride = $autoApplyThreshold !== null ? $this->clampRatio($autoApplyThreshold) : null;
        $this->suggestThresholdOverride = $suggestThreshold !== null ? $this->clampRatio($suggestThreshold) : null;
    }

    /**
     * Score all active candidate templates against an `OcrResult`.
     *
     * @param  iterable<OcrTemplateData>  $templates
     * @param  array<string, mixed>|null  $documentVisualHashes
     * @param  array<string, mixed>  $extractedFields  Optional extracted fields forwarded to `OcrTemplateApplied`
     */
    public function match(
        OcrResult $result,
        iterable $templates,
        ?array $documentVisualHashes = null,
        ?string $documentImagePath = null,
        bool $dispatchEvents = false,
        ?string $userId = null,
        array $extractedFields = [],
    ): TemplateMatchResult {
        $resolvedDocHashes = $documentVisualHashes;
        if ($resolvedDocHashes === null && $documentImagePath !== null && $documentImagePath !== '') {
            $resolvedDocHashes = $this->visualHasher->hashFile($documentImagePath);
        }

        $autoApplyThreshold = $this->autoApplyThreshold();
        $suggestThreshold = $this->suggestThreshold();
        $pageCache = $this->buildPageCache($result);

        /** @var list<array{candidate: TemplateCandidateScore, template: OcrTemplateData, shift: ShiftVector, requiredFailed: bool}> $scored */
        $scored = [];

        foreach ($templates as $template) {
            if (! $template->isActive) {
                continue;
            }

            $evaluation = $this->evaluateTemplate($result, $template, $resolvedDocHashes, $pageCache, $autoApplyThreshold);
            $scored[] = $evaluation;
        }

        if ($scored === []) {
            return new TemplateMatchResult(decision: 'none');
        }

        usort(
            $scored,
            static function (array $a, array $b): int {
                $scoreCmp = $b['candidate']->score <=> $a['candidate']->score;
                if ($scoreCmp !== 0) {
                    return $scoreCmp;
                }

                $textCmp = $b['candidate']->textScore <=> $a['candidate']->textScore;
                if ($textCmp !== 0) {
                    return $textCmp;
                }

                return strcmp($a['candidate']->templateId, $b['candidate']->templateId);
            },
        );

        $candidates = array_map(
            static fn (array $entry): TemplateCandidateScore => $entry['candidate'],
            $scored,
        );

        $best = $scored[0];
        $bestCandidate = $best['candidate'];

        if (
            ! $bestCandidate->negativeAnchorTriggered
            && ! $best['requiredFailed']
            && $bestCandidate->score >= $autoApplyThreshold
        ) {
            $matchResult = new TemplateMatchResult(
                decision: 'auto_applied',
                appliedTemplateId: $bestCandidate->templateId,
                appliedTemplateName: $bestCandidate->name,
                score: $bestCandidate->score,
                shift: $best['shift'],
                candidates: $candidates,
            );
        } elseif (! $bestCandidate->negativeAnchorTriggered && $bestCandidate->score >= $suggestThreshold) {
            $matchResult = new TemplateMatchResult(
                decision: 'suggested',
                appliedTemplateId: null,
                appliedTemplateName: null,
                score: $bestCandidate->score,
                shift: $best['shift'],
                candidates: $candidates,
            );
        } else {
            $matchResult = new TemplateMatchResult(
                decision: 'none',
                appliedTemplateId: null,
                appliedTemplateName: null,
                score: $bestCandidate->score,
                shift: null,
                candidates: $candidates,
            );
        }

        if ($dispatchEvents && $matchResult->decision !== 'none') {
            OcrTemplateMatched::dispatch($result->id, $matchResult, $userId);

            if ($matchResult->decision === 'auto_applied') {
                OcrTemplateApplied::dispatch(
                    $result->id,
                    $bestCandidate->templateId,
                    $best['template']->version,
                    'auto_applied',
                    $extractedFields,
                    $userId,
                );
            }
        }

        return $matchResult;
    }

    /**
     * Compute the anchor-derived ShiftVector for a specific template applied to an `OcrResult`.
     */
    public function shiftForTemplate(OcrResult $result, OcrTemplateData $template): ShiftVector
    {
        return $this->evaluateTemplate(
            $result,
            $template,
            null,
            $this->buildPageCache($result),
            $this->autoApplyThreshold(),
        )['shift'];
    }

    /**
     * Locate the best fuzzy word-span matching `$needle` on a single OCR page.
     *
     * Shared by `TemplateExtractor` for `anchor_relative` lookups.
     *
     * @return array{text: string, bbox: BoundingBox, similarity: float, words: list<OcrWord>}|null
     */
    public function findBestTextSpan(
        string $needle,
        OcrPageResult $page,
        ?BoundingBox $expectedBbox = null,
    ): ?array {
        return $this->findBestTextSpanIndexed(
            $needle,
            $this->buildPageIndex($page),
            $expectedBbox,
            0.0,
        );
    }

    /**
     * @param  array{
     *     lines: list<array{
     *         entries: list<array{word: OcrWord, lower: string, len: int}>,
     *         prefixLen: list<int>,
     *         prefixNonEmpty: list<int>
     *     }>,
     *     fallbackLines: list<array{text: string, normalized: string, len: int, bbox: BoundingBox, words: list<OcrWord>}>
     * }  $pageIndex
     * @return array{text: string, bbox: BoundingBox, similarity: float, words: list<OcrWord>}|null
     */
    private function findBestTextSpanIndexed(
        string $needle,
        array $pageIndex,
        ?BoundingBox $expectedBbox,
        float $minSimilarity,
    ): ?array {
        $normalizedNeedle = $this->normalizeForComparison($needle);
        if ($normalizedNeedle === '') {
            return null;
        }

        $needleLen = strlen($normalizedNeedle);
        $needleCount = count(explode(' ', $normalizedNeedle));
        $maxBonus = $expectedBbox !== null ? 0.02 : 0.0;

        $best = null;
        $bestRank = -1.0;

        foreach ($pageIndex['lines'] as $line) {
            $entries = $line['entries'];
            $lineLength = count($entries);
            if ($lineLength === 0) {
                continue;
            }

            $prefixLen = $line['prefixLen'];
            $prefixNonEmpty = $line['prefixNonEmpty'];
            $minWindow = max(1, $needleCount - 1);
            $maxWindow = min($lineLength, $needleCount + 2);

            for ($window = $minWindow; $window <= $maxWindow; $window++) {
                $maxStart = $lineLength - $window;

                for ($start = 0; $start <= $maxStart; $start++) {
                    $end = $start + $window;
                    $nonEmptyCount = $prefixNonEmpty[$end] - $prefixNonEmpty[$start];
                    if ($nonEmptyCount === 0) {
                        continue;
                    }

                    $requiredSimilarity = $minSimilarity;
                    if ($bestRank >= 0.0) {
                        $requiredSimilarity = max($requiredSimilarity, $bestRank - $maxBonus);
                    }

                    // Lower-length bound: outer punctuation trimming can only shrink $candLen further.
                    $rawSpanLen = ($prefixLen[$end] - $prefixLen[$start]) + ($nonEmptyCount - 1);
                    if ($requiredSimilarity > 0.0 && $rawSpanLen < $needleLen) {
                        $rawUpperBound = (2.0 * $rawSpanLen) / ($needleLen + $rawSpanLen);
                        if ($rawUpperBound + 1e-6 < $requiredSimilarity) {
                            continue;
                        }
                    }

                    $joined = '';
                    for ($idx = $start; $idx < $end; $idx++) {
                        $token = $entries[$idx]['lower'];
                        if ($token === '') {
                            continue;
                        }

                        $joined = $joined === '' ? $token : $joined.' '.$token;
                    }

                    $normalizedCandidate = trim($joined, ":;., \t\n\r");
                    if ($normalizedCandidate === '') {
                        continue;
                    }

                    $candLen = strlen($normalizedCandidate);
                    if ($requiredSimilarity > 0.0 && $normalizedCandidate !== $normalizedNeedle) {
                        $upperBound = (2.0 * min($needleLen, $candLen)) / ($needleLen + $candLen);
                        if ($upperBound + 1e-6 < $requiredSimilarity) {
                            continue;
                        }
                    }

                    $similarity = $this->stringSimilarity($normalizedNeedle, $normalizedCandidate);
                    if ($similarity <= 0.0 || $similarity < $minSimilarity) {
                        continue;
                    }

                    $words = [];
                    for ($idx = $start; $idx < $end; $idx++) {
                        $words[] = $entries[$idx]['word'];
                    }

                    $bbox = $this->unionWordBoxes($words);
                    $rank = $similarity;

                    if ($expectedBbox !== null) {
                        $dist = hypot(
                            $bbox->centerX() - $expectedBbox->centerX(),
                            $bbox->centerY() - $expectedBbox->centerY(),
                        );
                        // Small proximity bonus breaks ties cleanly without overriding stronger text matches.
                        $rank += max(0.0, 0.02 * (1.0 - min(1.0, $dist / 0.50)));
                    }

                    if ($rank > $bestRank) {
                        $bestRank = $rank;
                        $best = [
                            'text' => implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $words)),
                            'bbox' => $bbox,
                            'similarity' => $similarity,
                            'words' => $words,
                        ];
                    }
                }
            }
        }

        // Fallback check against line text when a page carries line strings without word entries.
        if ($best === null && $pageIndex['fallbackLines'] !== []) {
            foreach ($pageIndex['fallbackLines'] as $line) {
                if (str_contains($line['normalized'], $normalizedNeedle)) {
                    $similarity = 1.0;
                } else {
                    $requiredSimilarity = $best !== null ? max($minSimilarity, $best['similarity']) : $minSimilarity;
                    if ($requiredSimilarity > 0.0) {
                        $upperBound = (2.0 * min($needleLen, $line['len'])) / ($needleLen + $line['len']);
                        if ($upperBound + 1e-6 < $requiredSimilarity) {
                            continue;
                        }
                    }

                    $similarity = $this->stringSimilarity($normalizedNeedle, $line['normalized']);
                }

                if ($similarity < $minSimilarity) {
                    continue;
                }

                if ($best === null || $similarity > $best['similarity']) {
                    $best = [
                        'text' => $line['text'],
                        'bbox' => $line['bbox'],
                        'similarity' => $similarity,
                        'words' => $line['words'],
                    ];
                }
            }
        }

        return $best;
    }

    /**
     * Normalized fuzzy similarity in `[0.0, 1.0]` using Levenshtein and `similar_text`.
     */
    public function stringSimilarity(string $a, string $b): float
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

        // PHP's levenshtein() operates on bytes and returns -1 for strings longer than 255 bytes.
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

    /**
     * @param  array<string, mixed>|null  $documentVisualHashes
     * @param  array<int, array{
     *     lines: list<array{
     *         entries: list<array{word: OcrWord, lower: string, len: int}>,
     *         prefixLen: list<int>,
     *         prefixNonEmpty: list<int>
     *     }>,
     *     fallbackLines: list<array{text: string, normalized: string, len: int, bbox: BoundingBox, words: list<OcrWord>}>
     * }>  $pageCache
     * @return array{candidate: TemplateCandidateScore, template: OcrTemplateData, shift: ShiftVector, requiredFailed: bool}
     */
    private function evaluateTemplate(
        OcrResult $result,
        OcrTemplateData $template,
        ?array $documentVisualHashes,
        array $pageCache,
        float $autoApplyThreshold,
    ): array {
        $templateId = $template->id !== null && $template->id !== '' ? $template->id : $template->slug;
        $zones = $this->extractZones($template);

        $positiveAnchors = [];
        $negativeAnchors = [];

        foreach ($zones as $zone) {
            $type = is_string($zone['type'] ?? null) ? $zone['type'] : '';
            if ($type === 'anchor') {
                $positiveAnchors[] = $zone;
            } elseif ($type === 'negative_anchor') {
                $negativeAnchors[] = $zone;
            }
        }

        /** @var list<string> $matchedAnchors */
        $matchedAnchors = [];
        /** @var list<string> $failedAnchors */
        $failedAnchors = [];

        // Enforce negative_anchor instant veto before computing any positive score.
        foreach ($negativeAnchors as $negativeZone) {
            $anchorText = is_string($negativeZone['text'] ?? null) ? $negativeZone['text'] : '';
            if (trim($anchorText) === '') {
                continue;
            }

            $tolerance = $this->readTolerance($negativeZone, self::DEFAULT_NEGATIVE_ANCHOR_TOLERANCE);
            $targetPages = $this->resolveTargetPages($result, $negativeZone);
            $expectedBbox = is_array($negativeZone['bbox'] ?? null)
                ? BoundingBox::fromArray(self::stringKeyedArray($negativeZone['bbox']))
                : null;

            foreach ($targetPages as $page) {
                $pageIndex = $pageCache[spl_object_id($page)] ?? $this->buildPageIndex($page);
                $span = $this->findBestTextSpanIndexed($anchorText, $pageIndex, $expectedBbox, $tolerance);
                if ($span !== null && $span['similarity'] >= $tolerance) {
                    $label = is_string($negativeZone['label'] ?? null) && $negativeZone['label'] !== ''
                        ? $negativeZone['label']
                        : $anchorText;
                    $failedAnchors[] = $label;

                    return [
                        'candidate' => new TemplateCandidateScore(
                            templateId: $templateId,
                            name: $template->name,
                            score: 0.0,
                            textScore: 0.0,
                            layoutScore: 0.0,
                            visualScore: 0.0,
                            structureScore: 0.0,
                            matchedAnchors: [],
                            failedAnchors: $failedAnchors,
                            negativeAnchorTriggered: true,
                        ),
                        'template' => $template,
                        'shift' => ShiftVector::identity(),
                        'requiredFailed' => true,
                    ];
                }
            }
        }

        $totalWeight = 0.0;
        $weightedTextSum = 0.0;
        $requiredFailed = false;

        /** @var list<array{template: BoundingBox, matched: BoundingBox}> $anchorPairs */
        $anchorPairs = [];

        foreach ($positiveAnchors as $anchorZone) {
            $anchorText = is_string($anchorZone['text'] ?? null) ? $anchorZone['text'] : '';
            if (trim($anchorText) === '') {
                continue;
            }

            $weightRaw = $anchorZone['weight'] ?? 1.0;
            $weight = is_int($weightRaw) || is_float($weightRaw) || is_numeric($weightRaw)
                ? max(0.0, (float) $weightRaw)
                : 1.0;
            if ($weight <= 0.0) {
                continue;
            }

            $required = (bool) ($anchorZone['required'] ?? false);
            $tolerance = $this->readTolerance($anchorZone, self::DEFAULT_ANCHOR_TOLERANCE);
            $expectedBbox = is_array($anchorZone['bbox'] ?? null)
                ? BoundingBox::fromArray(self::stringKeyedArray($anchorZone['bbox']))
                : null;
            $targetPages = $this->resolveTargetPages($result, $anchorZone);

            $bestSpan = null;
            foreach ($targetPages as $page) {
                $pageIndex = $pageCache[spl_object_id($page)] ?? $this->buildPageIndex($page);
                $span = $this->findBestTextSpanIndexed($anchorText, $pageIndex, $expectedBbox, $tolerance);
                if ($span !== null && ($bestSpan === null || $span['similarity'] > $bestSpan['similarity'])) {
                    $bestSpan = $span;
                }
            }

            $totalWeight += $weight;
            $label = is_string($anchorZone['label'] ?? null) && $anchorZone['label'] !== ''
                ? $anchorZone['label']
                : $anchorText;

            if ($bestSpan !== null && $bestSpan['similarity'] >= $tolerance) {
                $weightedTextSum += $weight * $bestSpan['similarity'];
                $matchedAnchors[] = $label;

                if ($expectedBbox !== null) {
                    $anchorPairs[] = [
                        'template' => $expectedBbox,
                        'matched' => $bestSpan['bbox'],
                    ];
                }
            } else {
                $failedAnchors[] = $label;
                if ($required) {
                    $requiredFailed = true;
                }
            }
        }

        $textScore = $totalWeight > 0.0 ? $weightedTextSum / $totalWeight : null;
        $shift = $this->aligner->compute($anchorPairs);
        $layoutScore = $this->computeLayoutScore($anchorPairs, $shift);

        $templateHashes = is_array($template->definition['visual_hashes'] ?? null)
            ? self::stringKeyedArray($template->definition['visual_hashes'])
            : [];
        $visualScore = ($templateHashes !== [] && $documentVisualHashes !== null)
            ? $this->visualHasher->compareHashMaps($templateHashes, $documentVisualHashes)
            : null;

        $structureScore = $this->computeStructureScore($result, $template);

        $weightedScore = 0.0;
        $activeWeight = 0.0;

        $signals = [
            ['score' => $textScore, 'weight' => self::WEIGHT_TEXT],
            ['score' => $layoutScore, 'weight' => self::WEIGHT_LAYOUT],
            ['score' => $visualScore, 'weight' => self::WEIGHT_VISUAL],
            ['score' => $structureScore, 'weight' => self::WEIGHT_STRUCTURE],
        ];

        foreach ($signals as $signal) {
            if ($signal['score'] === null) {
                continue;
            }

            $weightedScore += $signal['score'] * $signal['weight'];
            $activeWeight += $signal['weight'];
        }

        $finalScore = $activeWeight > 0.0 ? ($weightedScore / $activeWeight) : 0.0;

        if ($requiredFailed) {
            $finalScore = min($finalScore, max(0.0, $autoApplyThreshold - 0.01));
        }

        $finalScore = round($this->clampRatio($finalScore), 4);

        return [
            'candidate' => new TemplateCandidateScore(
                templateId: $templateId,
                name: $template->name,
                score: $finalScore,
                textScore: round($textScore ?? 0.0, 4),
                layoutScore: round($layoutScore ?? 0.0, 4),
                visualScore: round($visualScore ?? 0.0, 4),
                structureScore: round($structureScore ?? 0.0, 4),
                matchedAnchors: $matchedAnchors,
                failedAnchors: $failedAnchors,
                negativeAnchorTriggered: false,
            ),
            'template' => $template,
            'shift' => $shift,
            'requiredFailed' => $requiredFailed,
        ];
    }

    /**
     * @param  list<array{template: BoundingBox, matched: BoundingBox}>  $anchorPairs
     */
    private function computeLayoutScore(array $anchorPairs, ShiftVector $shift): ?float
    {
        $count = count($anchorPairs);
        if ($count === 0) {
            return null;
        }

        if ($count === 1) {
            $distance = hypot($shift->dx, $shift->dy);

            return $this->clampRatio(1.0 - ($distance / 0.50));
        }

        $totalScore = 0.0;
        foreach ($anchorPairs as $pair) {
            $shifted = $this->aligner->alignBox($pair['template'], $shift);
            $residual = hypot(
                $shifted->centerX() - $pair['matched']->centerX(),
                $shifted->centerY() - $pair['matched']->centerY(),
            );
            $totalScore += $this->clampRatio(1.0 - ($residual / 0.15));
        }

        return $totalScore / $count;
    }

    private function computeStructureScore(OcrResult $result, OcrTemplateData $template): ?float
    {
        $subScores = [];

        $expectedRatioRaw = $template->definition['page_aspect_ratio'] ?? null;
        $firstPage = $result->pages[0] ?? null;

        if (
            (is_int($expectedRatioRaw) || is_float($expectedRatioRaw) || is_numeric($expectedRatioRaw))
            && (float) $expectedRatioRaw > 0.0
            && $firstPage !== null
            && $firstPage->widthPx > 0
            && $firstPage->heightPx > 0
        ) {
            $expectedRatio = (float) $expectedRatioRaw;
            $actualRatio = $firstPage->widthPx / $firstPage->heightPx;
            $relativeDiff = abs($actualRatio - $expectedRatio) / max($actualRatio, $expectedRatio);
            $subScores[] = $this->clampRatio(1.0 - ($relativeDiff / 0.30));
        }

        $expectedPageCount = $template->definition['expected_page_count'] ?? null;
        $actualPageCount = count($result->pages);
        if (is_int($expectedPageCount) && $expectedPageCount > 0 && $actualPageCount > 0) {
            if ($template->mode === TemplateMode::PerPage) {
                $subScores[] = 1.0;
            } else {
                $subScores[] = min($actualPageCount, $expectedPageCount) / max($actualPageCount, $expectedPageCount);
            }
        }

        if ($subScores === []) {
            return null;
        }

        return array_sum($subScores) / count($subScores);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractZones(OcrTemplateData $template): array
    {
        $rawZones = $template->definition['zones'] ?? [];
        if (! is_array($rawZones)) {
            return [];
        }

        $zones = [];
        foreach ($rawZones as $rawZone) {
            if (is_array($rawZone)) {
                $zones[] = self::stringKeyedArray($rawZone);
            }
        }

        return $zones;
    }

    /**
     * @param  array<string, mixed>  $zone
     * @return list<OcrPageResult>
     */
    private function resolveTargetPages(OcrResult $result, array $zone): array
    {
        $pageTarget = $zone['page_target'] ?? null;
        if (is_int($pageTarget) && $pageTarget > 0) {
            $page = $result->page($pageTarget);

            return $page !== null ? [$page] : [];
        }

        return $result->pages;
    }

    /**
     * @return list<list<OcrWord>>
     */
    private function extractLinesAsWordLists(OcrPageResult $page): array
    {
        if ($page->lines !== []) {
            $linesWithWords = [];
            foreach ($page->lines as $line) {
                if ($line->words !== []) {
                    $sorted = $line->words;
                    usort($sorted, static fn (OcrWord $a, OcrWord $b): int => $a->bbox->x <=> $b->bbox->x);
                    $linesWithWords[] = $sorted;
                }
            }

            if ($linesWithWords !== []) {
                return $linesWithWords;
            }
        }

        if ($page->words === []) {
            return [];
        }

        $words = $page->words;
        $heights = array_map(static fn (OcrWord $w): float => $w->bbox->h, $words);
        sort($heights, SORT_NUMERIC);
        $medianHeight = $heights[intdiv(count($heights), 2)];
        $rowTolerance = max(0.01, $medianHeight * 0.65);

        usort(
            $words,
            static fn (OcrWord $a, OcrWord $b): int => $a->bbox->centerY() <=> $b->bbox->centerY()
                ?: $a->bbox->x <=> $b->bbox->x,
        );

        /** @var list<array{cy: float, words: list<OcrWord>}> $rows */
        $rows = [];
        foreach ($words as $word) {
            $cy = $word->bbox->centerY();
            $placed = false;

            foreach ($rows as $index => $row) {
                if (abs($cy - $row['cy']) <= $rowTolerance) {
                    $rows[$index]['words'][] = $word;
                    $count = count($rows[$index]['words']);
                    $rows[$index]['cy'] = (($row['cy'] * ($count - 1)) + $cy) / $count;
                    $placed = true;
                    break;
                }
            }

            if (! $placed) {
                $rows[] = ['cy' => $cy, 'words' => [$word]];
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $rowWords = $row['words'];
            usort($rowWords, static fn (OcrWord $a, OcrWord $b): int => $a->bbox->x <=> $b->bbox->x);
            $result[] = $rowWords;
        }

        return $result;
    }

    /**
     * @param  list<OcrWord>  $words
     */
    private function unionWordBoxes(array $words): BoundingBox
    {
        $box = $words[0]->bbox;
        $count = count($words);

        for ($i = 1; $i < $count; $i++) {
            $box = $box->union($words[$i]->bbox);
        }

        return $box->clamp();
    }

    private function normalizeForComparison(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $collapsed = trim((string) preg_replace('/\s+/u', ' ', $lower));

        return trim($collapsed, ":;., \t\n\r");
    }

    /**
     * @param  array<string, mixed>  $zone
     */
    private function readTolerance(array $zone, float $default): float
    {
        $raw = $zone['fuzzy_tolerance'] ?? $default;

        return is_int($raw) || is_float($raw) || is_numeric($raw)
            ? $this->clampRatio((float) $raw)
            : $default;
    }

    /**
     * @return array<int, array{
     *     lines: list<array{
     *         entries: list<array{word: OcrWord, lower: string, len: int}>,
     *         prefixLen: list<int>,
     *         prefixNonEmpty: list<int>
     *     }>,
     *     fallbackLines: list<array{text: string, normalized: string, len: int, bbox: BoundingBox, words: list<OcrWord>}>
     * }>
     */
    private function buildPageCache(OcrResult $result): array
    {
        $cache = [];

        foreach ($result->pages as $page) {
            $cache[spl_object_id($page)] = $this->buildPageIndex($page);
        }

        return $cache;
    }

    /**
     * @return array{
     *     lines: list<array{
     *         entries: list<array{word: OcrWord, lower: string, len: int}>,
     *         prefixLen: list<int>,
     *         prefixNonEmpty: list<int>
     *     }>,
     *     fallbackLines: list<array{text: string, normalized: string, len: int, bbox: BoundingBox, words: list<OcrWord>}>
     * }
     */
    private function buildPageIndex(OcrPageResult $page): array
    {
        $lines = [];

        foreach ($this->extractLinesAsWordLists($page) as $lineWords) {
            $entries = [];
            $prefixLen = [0];
            $prefixNonEmpty = [0];
            $accLen = 0;
            $accNonEmpty = 0;

            foreach ($lineWords as $word) {
                $lower = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $word->text)), 'UTF-8');
                $len = strlen($lower);
                $entries[] = ['word' => $word, 'lower' => $lower, 'len' => $len];
                $accLen += $len;
                $accNonEmpty += $len > 0 ? 1 : 0;
                $prefixLen[] = $accLen;
                $prefixNonEmpty[] = $accNonEmpty;
            }

            $lines[] = [
                'entries' => $entries,
                'prefixLen' => $prefixLen,
                'prefixNonEmpty' => $prefixNonEmpty,
            ];
        }

        $fallbackLines = [];
        foreach ($page->lines as $line) {
            $normalizedLine = $this->normalizeForComparison($line->text);
            if ($normalizedLine === '') {
                continue;
            }

            $fallbackLines[] = [
                'text' => $line->text,
                'normalized' => $normalizedLine,
                'len' => strlen($normalizedLine),
                'bbox' => $line->bbox,
                'words' => $line->words,
            ];
        }

        return [
            'lines' => $lines,
            'fallbackLines' => $fallbackLines,
        ];
    }

    private function autoApplyThreshold(): float
    {
        return $this->autoApplyThresholdOverride
            ?? $this->clampRatio(self::resolveConfigFloat('ocr.templates.auto_apply_threshold', self::DEFAULT_AUTO_APPLY_THRESHOLD));
    }

    private function suggestThreshold(): float
    {
        return $this->suggestThresholdOverride
            ?? $this->clampRatio(self::resolveConfigFloat('ocr.templates.suggest_threshold', self::DEFAULT_SUGGEST_THRESHOLD));
    }

    private function clampRatio(float $value): float
    {
        return max(0.0, min(1.0, $value));
    }

    private static function resolveConfigFloat(string $key, float $default): float
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return $default;
        }

        $value = config($key, $default);

        return is_int($value) || is_float($value) || is_numeric($value) ? (float) $value : $default;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }
}
