<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PostProcessors;

use Phoenixpev\Anagnosis\Contracts\PostProcessStage;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrWord;

/**
 * Flags words likely to be handwritten using baseline jitter, bounding-box height variance,
 * character aspect irregularity, and confidence-drop heuristics.
 *
 * @api
 */
final class HandwritingDetectorStage implements PostProcessStage
{
    public function __construct(
        private readonly float $confidenceThreshold = 0.62,
        private readonly float $heightDeviationRatio = 0.35,
        private readonly float $baselineJitterRatio = 0.25,
    ) {}

    /**
     * @param  \Closure(OcrPageResult): OcrPageResult  $next
     */
    public function handle(OcrPageResult $page, \Closure $next): OcrPageResult
    {
        $flaggedKeys = [];
        $lines = [];

        foreach ($page->lines as $line) {
            $evaluatedWords = $this->evaluateLineWords($line->words, $flaggedKeys);
            $lines[] = new OcrLine(
                text: $line->text,
                confidence: $line->confidence,
                bbox: $line->bbox,
                words: $evaluatedWords,
                readingDirection: $line->readingDirection,
            );
        }

        $blocks = [];
        foreach ($page->blocks as $block) {
            $blockLines = [];
            foreach ($block->lines as $line) {
                $blockWords = $this->evaluateLineWords($line->words, $flaggedKeys);
                $blockLines[] = new OcrLine(
                    text: $line->text,
                    confidence: $line->confidence,
                    bbox: $line->bbox,
                    words: $blockWords,
                    readingDirection: $line->readingDirection,
                );
            }

            $blocks[] = new OcrBlock(
                text: $block->text,
                confidence: $block->confidence,
                bbox: $block->bbox,
                lines: $blockLines,
                blockType: $block->blockType,
                readingDirection: $block->readingDirection,
                columnIndex: $block->columnIndex,
            );
        }

        $words = [];
        foreach ($page->words as $word) {
            $key = $this->wordKey($word);
            if (($flaggedKeys[$key] ?? false) && ! $word->isHandwrittenSuspect) {
                $words[] = $this->markSuspect($word);
            } else {
                $words[] = $word;
            }
        }

        return $next(new OcrPageResult(
            pageNumber: $page->pageNumber,
            widthPx: $page->widthPx,
            heightPx: $page->heightPx,
            sourceType: $page->sourceType,
            isBlankCandidate: $page->isBlankCandidate,
            inkCoverageRatio: $page->inkCoverageRatio,
            orientationDegrees: $page->orientationDegrees,
            averageConfidence: $page->averageConfidence,
            blocks: $blocks,
            lines: $lines,
            words: $words,
        ));
    }

    /**
     * @param  list<OcrWord>  $lineWords
     * @param  array<string, bool>  $flaggedKeys
     * @return list<OcrWord>
     */
    private function evaluateLineWords(array $lineWords, array &$flaggedKeys): array
    {
        if ($lineWords === []) {
            return [];
        }

        $heights = [];
        $baselines = [];
        foreach ($lineWords as $word) {
            $heights[] = max(0.001, $word->bbox->h);
            $baselines[] = $word->bbox->bottom();
        }

        $medianH = $this->median($heights);
        $medianBase = $this->median($baselines);
        $out = [];

        foreach ($lineWords as $word) {
            $suspect = $word->isHandwrittenSuspect || $this->isIrregular($word, $medianH, $medianBase);
            if ($suspect) {
                $flaggedKeys[$this->wordKey($word)] = true;
                $out[] = $word->isHandwrittenSuspect ? $word : $this->markSuspect($word);
            } else {
                $out[] = $word;
            }
        }

        return $out;
    }

    private function isIrregular(OcrWord $word, float $medianH, float $medianBase): bool
    {
        $charCount = max(1, mb_strlen(trim($word->text), 'UTF-8'));
        $avgCharWidth = $word->bbox->w / $charCount;
        $charAspect = $avgCharWidth / max(0.001, $word->bbox->h);

        $heightRatio = abs($word->bbox->h - $medianH) / max(0.001, $medianH);
        $baselineShift = abs($word->bbox->bottom() - $medianBase) / max(0.001, $medianH);

        $geometryScore = 0;
        if ($heightRatio >= $this->heightDeviationRatio) {
            $geometryScore++;
        }
        if ($baselineShift >= $this->baselineJitterRatio) {
            $geometryScore++;
        }
        if ($charAspect < 0.22 || $charAspect > 1.8) {
            $geometryScore++;
        }

        if ($word->confidence < 0.45) {
            return true;
        }

        return $word->confidence < $this->confidenceThreshold && $geometryScore >= 1;
    }

    private function markSuspect(OcrWord $word): OcrWord
    {
        return new OcrWord(
            text: $word->text,
            confidence: $word->confidence,
            bbox: $word->bbox,
            isHandwrittenSuspect: true,
            isStrikethrough: $word->isStrikethrough,
            isInverted: $word->isInverted,
            fontSizeEstimate: $word->fontSizeEstimate,
            isBoldEstimate: $word->isBoldEstimate,
            readingDirection: $word->readingDirection,
        );
    }

    private function wordKey(OcrWord $word): string
    {
        return sprintf(
            '%s|%.5F|%.5F|%.5F|%.5F',
            $word->text,
            $word->bbox->x,
            $word->bbox->y,
            $word->bbox->w,
            $word->bbox->h,
        );
    }

    /**
     * @param  list<float>  $values
     */
    private function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $mid = intdiv($count, 2);

        return $count % 2 === 1
            ? $values[$mid]
            : ($values[$mid - 1] + $values[$mid]) / 2.0;
    }
}
