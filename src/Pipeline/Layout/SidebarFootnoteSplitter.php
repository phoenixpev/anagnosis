<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Layout;

use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrPageResult;

/**
 * Separates narrow margin sidebars and bottom footnote regions from main body content blocks.
 *
 * @api
 */
final class SidebarFootnoteSplitter
{
    /**
     * @return array{body: list<OcrBlock>, sidebars: list<OcrBlock>, footnotes: list<OcrBlock>}
     */
    public function split(
        OcrPageResult $page,
        float $footnoteTopY = 0.78,
        float $sidebarMaxWidth = 0.30,
    ): array {
        $blocks = $page->blocks;
        if ($blocks === []) {
            return ['body' => [], 'sidebars' => [], 'footnotes' => []];
        }

        $medianLineHeight = $this->medianLineHeight($page);
        $body = [];
        $sidebars = [];
        $footnotes = [];

        foreach ($blocks as $block) {
            if ($this->isFootnoteBlock($block, $footnoteTopY, $medianLineHeight)) {
                $footnotes[] = $block;

                continue;
            }

            if ($this->isSidebarBlock($block, $blocks, $sidebarMaxWidth)) {
                $sidebars[] = $block;

                continue;
            }

            $body[] = $block;
        }

        return [
            'body' => $body,
            'sidebars' => $sidebars,
            'footnotes' => $footnotes,
        ];
    }

    /**
     * Return a copy of the page with blockType annotated as 'sidebar' or 'footnote' where detected.
     */
    public function classify(
        OcrPageResult $page,
        float $footnoteTopY = 0.78,
        float $sidebarMaxWidth = 0.30,
    ): OcrPageResult {
        $blocks = $page->blocks;
        if ($blocks === []) {
            return $page;
        }

        $medianLineHeight = $this->medianLineHeight($page);
        $classified = [];

        foreach ($blocks as $block) {
            $blockType = $block->blockType;
            if ($this->isFootnoteBlock($block, $footnoteTopY, $medianLineHeight)) {
                $blockType = 'footnote';
            } elseif ($this->isSidebarBlock($block, $blocks, $sidebarMaxWidth)) {
                $blockType = 'sidebar';
            }

            $classified[] = new OcrBlock(
                text: $block->text,
                confidence: $block->confidence,
                bbox: $block->bbox,
                lines: $block->lines,
                blockType: $blockType,
                readingDirection: $block->readingDirection,
                columnIndex: $block->columnIndex,
            );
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
            blocks: $classified,
            lines: $page->lines,
            words: $page->words,
        );
    }

    private function isFootnoteBlock(OcrBlock $block, float $footnoteTopY, float $medianLineHeight): bool
    {
        if ($block->bbox->y < $footnoteTopY) {
            return false;
        }

        $startsWithMarker = preg_match('/^\s*(?:\*|†|‡|\[\d{1,2}\]|\d{1,2}[.)]\s)/u', $block->text) === 1;
        if ($startsWithMarker) {
            return true;
        }

        if ($medianLineHeight > 0.0 && $block->lines !== []) {
            $avgHeight = array_reduce(
                $block->lines,
                static fn (float $sum, $line): float => $sum + $line->bbox->h,
                0.0,
            ) / count($block->lines);

            if ($avgHeight <= ($medianLineHeight * 0.85)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<OcrBlock>  $allBlocks
     */
    private function isSidebarBlock(OcrBlock $block, array $allBlocks, float $sidebarMaxWidth): bool
    {
        if ($block->bbox->w > $sidebarMaxWidth) {
            return false;
        }

        $isOuterEdge = $block->bbox->right() <= 0.34 || $block->bbox->x >= 0.66;
        if (! $isOuterEdge) {
            return false;
        }

        // Require vertical overlap with a wider main-body block to avoid flagging standalone narrow lines.
        foreach ($allBlocks as $other) {
            if ($other === $block) {
                continue;
            }

            if ($other->bbox->w <= ($block->bbox->w * 1.4)) {
                continue;
            }

            $verticalOverlap = min($block->bbox->bottom(), $other->bbox->bottom()) - max($block->bbox->y, $other->bbox->y);
            if ($verticalOverlap > 0.0) {
                return true;
            }
        }

        return false;
    }

    private function medianLineHeight(OcrPageResult $page): float
    {
        $heights = [];
        foreach ($page->lines as $line) {
            if ($line->bbox->h > 0.0) {
                $heights[] = $line->bbox->h;
            }
        }

        if ($heights === []) {
            return 0.0;
        }

        sort($heights);
        $count = count($heights);
        $mid = intdiv($count, 2);

        return $count % 2 === 1
            ? $heights[$mid]
            : ($heights[$mid - 1] + $heights[$mid]) / 2.0;
    }
}
