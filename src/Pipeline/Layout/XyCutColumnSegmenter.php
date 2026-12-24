<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Layout;

use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;

/**
 * Recursive XY-cut layout segmenter establishing natural multi-column reading order
 * (supporting both LTR and RTL column traversal).
 *
 * @api
 */
final class XyCutColumnSegmenter
{
    public function segment(
        OcrPageResult $page,
        float $minGapX = 0.03,
        float $minGapY = 0.015,
        int $maxDepth = 8,
    ): OcrPageResult {
        $blocks = $page->blocks;
        if ($blocks === [] && $page->lines !== []) {
            $blocks = array_map(
                static fn (OcrLine $line): OcrBlock => new OcrBlock(
                    text: $line->text,
                    confidence: $line->confidence,
                    bbox: $line->bbox,
                    lines: [$line],
                    readingDirection: $line->readingDirection,
                ),
                $page->lines,
            );
        }

        if (count($blocks) <= 1) {
            return $page;
        }

        $rtlCount = 0;
        foreach ($blocks as $block) {
            if ($block->readingDirection === 'rtl') {
                $rtlCount++;
            }
        }
        $isRtl = $rtlCount > (count($blocks) / 2);

        $orderedBlocks = $this->segmentBlocks($blocks, $minGapX, $minGapY, $maxDepth, $isRtl);
        $orderedLines = [];
        $orderedWords = [];

        foreach ($orderedBlocks as $block) {
            foreach ($block->lines as $line) {
                $orderedLines[] = $line;
                foreach ($line->words as $word) {
                    $orderedWords[] = $word;
                }
            }
        }

        return new OcrPageResult(
            pageNumber: $page->pageNumber,
            widthPx: $page->widthPx,
            heightPx: $page->heightPx,
            sourceType: $page->sourceType,
            isBlankCandidate: $page->isBlankCandidate,
            inkCoverageRatio: $page->inkCoverageRatio,
            orientationDegrees: $page->orientationDegrees,
            averageConfidence: $page->averageConfidence,
            blocks: $orderedBlocks,
            lines: $orderedLines !== [] ? $orderedLines : $page->lines,
            words: $orderedWords !== [] ? $orderedWords : $page->words,
        );
    }

    /**
     * @param  list<OcrBlock>  $blocks
     * @return list<OcrBlock>
     */
    public function segmentBlocks(
        array $blocks,
        float $minGapX = 0.03,
        float $minGapY = 0.015,
        int $maxDepth = 8,
        bool $rtl = false,
    ): array {
        if (count($blocks) <= 1) {
            return $blocks;
        }

        $columnCounter = 0;
        $groups = $this->cut($blocks, max(0.005, $minGapX), max(0.005, $minGapY), max(1, $maxDepth), $rtl, $columnCounter);

        $result = [];
        foreach ($groups as $columnIndex => $group) {
            usort($group, static function (OcrBlock $a, OcrBlock $b): int {
                $yDiff = $a->bbox->y <=> $b->bbox->y;

                return $yDiff !== 0 ? $yDiff : ($a->bbox->x <=> $b->bbox->x);
            });

            foreach ($group as $block) {
                $result[] = new OcrBlock(
                    text: $block->text,
                    confidence: $block->confidence,
                    bbox: $block->bbox,
                    lines: $block->lines,
                    blockType: $block->blockType,
                    readingDirection: $block->readingDirection,
                    columnIndex: $columnIndex,
                );
            }
        }

        return $result;
    }

    /**
     * @param  list<OcrBlock>  $blocks
     * @return list<list<OcrBlock>>
     */
    private function cut(
        array $blocks,
        float $minGapX,
        float $minGapY,
        int $remainingDepth,
        bool $rtl,
        int &$columnCounter,
    ): array {
        if (count($blocks) <= 1 || $remainingDepth <= 0) {
            $columnCounter++;

            return [$blocks];
        }

        // Prioritize horizontal cuts first so full-width banners/titles stay above columns.
        $ySplit = $this->findWidestHorizontalSplit($blocks, $minGapY);
        if ($ySplit !== null) {
            [$top, $bottom] = $ySplit;

            return [
                ...$this->cut($top, $minGapX, $minGapY, $remainingDepth - 1, $rtl, $columnCounter),
                ...$this->cut($bottom, $minGapX, $minGapY, $remainingDepth - 1, $rtl, $columnCounter),
            ];
        }

        $xSplit = $this->findWidestVerticalSplit($blocks, $minGapX);
        if ($xSplit !== null) {
            [$left, $right] = $xSplit;
            $first = $rtl ? $right : $left;
            $second = $rtl ? $left : $right;

            return [
                ...$this->cut($first, $minGapX, $minGapY, $remainingDepth - 1, $rtl, $columnCounter),
                ...$this->cut($second, $minGapX, $minGapY, $remainingDepth - 1, $rtl, $columnCounter),
            ];
        }

        $columnCounter++;

        return [$blocks];
    }

    /**
     * @param  list<OcrBlock>  $blocks
     * @return array{0: list<OcrBlock>, 1: list<OcrBlock>}|null
     */
    private function findWidestVerticalSplit(array $blocks, float $minGapX): ?array
    {
        $intervals = [];
        foreach ($blocks as $block) {
            $intervals[] = [$block->bbox->x, $block->bbox->right()];
        }
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [];
        foreach ($intervals as [$start, $end]) {
            if ($merged === [] || $start > $merged[count($merged) - 1][1]) {
                $merged[] = [$start, $end];
            } else {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $end);
            }
        }

        if (count($merged) < 2) {
            return null;
        }

        $bestGap = 0.0;
        $bestCut = null;
        for ($i = 0, $n = count($merged) - 1; $i < $n; $i++) {
            $gap = $merged[$i + 1][0] - $merged[$i][1];
            if ($gap >= $minGapX && $gap > $bestGap) {
                $bestGap = $gap;
                $bestCut = ($merged[$i][1] + $merged[$i + 1][0]) / 2.0;
            }
        }

        if ($bestCut === null) {
            return null;
        }

        $left = [];
        $right = [];
        foreach ($blocks as $block) {
            if ($block->bbox->centerX() <= $bestCut) {
                $left[] = $block;
            } else {
                $right[] = $block;
            }
        }

        return ($left !== [] && $right !== []) ? [$left, $right] : null;
    }

    /**
     * @param  list<OcrBlock>  $blocks
     * @return array{0: list<OcrBlock>, 1: list<OcrBlock>}|null
     */
    private function findWidestHorizontalSplit(array $blocks, float $minGapY): ?array
    {
        $intervals = [];
        foreach ($blocks as $block) {
            $intervals[] = [$block->bbox->y, $block->bbox->bottom()];
        }
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [];
        foreach ($intervals as [$start, $end]) {
            if ($merged === [] || $start > $merged[count($merged) - 1][1]) {
                $merged[] = [$start, $end];
            } else {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $end);
            }
        }

        if (count($merged) < 2) {
            return null;
        }

        $bestGap = 0.0;
        $bestCut = null;
        for ($i = 0, $n = count($merged) - 1; $i < $n; $i++) {
            $gap = $merged[$i + 1][0] - $merged[$i][1];
            if ($gap >= $minGapY && $gap > $bestGap) {
                $bestGap = $gap;
                $bestCut = ($merged[$i][1] + $merged[$i + 1][0]) / 2.0;
            }
        }

        if ($bestCut === null) {
            return null;
        }

        $top = [];
        $bottom = [];
        foreach ($blocks as $block) {
            if ($block->bbox->centerY() <= $bestCut) {
                $top[] = $block;
            } else {
                $bottom[] = $block;
            }
        }

        return ($top !== [] && $bottom !== []) ? [$top, $bottom] : null;
    }
}
