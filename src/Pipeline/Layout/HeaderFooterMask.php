<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Layout;

use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;

/**
 * Detects and optionally strips repeated running header/footer bands across multi-page scans.
 *
 * @api
 */
final class HeaderFooterMask
{
    /**
     * Detect normalized line signatures that recur in the top or bottom page band.
     *
     * @param  list<OcrPageResult>  $pages
     * @return array{
     *     header_lines: list<string>,
     *     footer_lines: list<string>,
     *     header_bottom_y: float,
     *     footer_top_y: float
     * }
     */
    public function detect(
        array $pages,
        float $topBandRatio = 0.12,
        float $bottomBandRatio = 0.12,
        float $minPageRatio = 0.5,
    ): array {
        $pageCount = count($pages);
        if ($pageCount < 2) {
            return [
                'header_lines' => [],
                'footer_lines' => [],
                'header_bottom_y' => 0.0,
                'footer_top_y' => 1.0,
            ];
        }

        $safeTop = max(0.01, min(0.4, $topBandRatio));
        $safeBottom = max(0.01, min(0.4, $bottomBandRatio));
        $footerThreshold = 1.0 - $safeBottom;
        $requiredPages = max(2, (int) ceil($pageCount * max(0.1, min(1.0, $minPageRatio))));

        /** @var array<string, array<int, true>> $headerPages */
        $headerPages = [];
        /** @var array<string, array<int, true>> $footerPages */
        $footerPages = [];
        /** @var array<string, float> $headerMaxY */
        $headerMaxY = [];
        /** @var array<string, float> $footerMinY */
        $footerMinY = [];

        foreach ($pages as $pageIdx => $page) {
            foreach ($page->lines as $line) {
                $sig = $this->normalizeSignature($line->text);
                if ($sig === '') {
                    continue;
                }

                if ($line->bbox->bottom() <= $safeTop || $line->bbox->centerY() <= $safeTop) {
                    $headerPages[$sig][$pageIdx] = true;
                    $headerMaxY[$sig] = max($headerMaxY[$sig] ?? 0.0, $line->bbox->bottom());
                } elseif ($line->bbox->y >= $footerThreshold || $line->bbox->centerY() >= $footerThreshold) {
                    $footerPages[$sig][$pageIdx] = true;
                    $footerMinY[$sig] = min($footerMinY[$sig] ?? 1.0, $line->bbox->y);
                }
            }
        }

        $headers = [];
        $headerBottomY = 0.0;
        foreach ($headerPages as $sig => $seenOn) {
            if (count($seenOn) >= $requiredPages) {
                $headers[] = $sig;
                $headerBottomY = max($headerBottomY, $headerMaxY[$sig]);
            }
        }

        $footers = [];
        $footerTopY = 1.0;
        foreach ($footerPages as $sig => $seenOn) {
            if (count($seenOn) >= $requiredPages) {
                $footers[] = $sig;
                $footerTopY = min($footerTopY, $footerMinY[$sig]);
            }
        }

        return [
            'header_lines' => $headers,
            'footer_lines' => $footers,
            'header_bottom_y' => round($headerBottomY, 4),
            'footer_top_y' => round($footerTopY, 4),
        ];
    }

    /**
     * Filter detected repeated header and footer lines out of multi-page OCR results.
     *
     * @param  list<OcrPageResult>  $pages
     * @return list<OcrPageResult>
     */
    public function strip(
        array $pages,
        float $topBandRatio = 0.12,
        float $bottomBandRatio = 0.12,
        float $minPageRatio = 0.5,
    ): array {
        if (count($pages) < 2) {
            return $pages;
        }

        $mask = $this->detect($pages, $topBandRatio, $bottomBandRatio, $minPageRatio);
        if ($mask['header_lines'] === [] && $mask['footer_lines'] === []) {
            return $pages;
        }

        $headerSet = array_fill_keys($mask['header_lines'], true);
        $footerSet = array_fill_keys($mask['footer_lines'], true);
        $safeTop = max(0.01, min(0.4, $topBandRatio));
        $footerThreshold = 1.0 - max(0.01, min(0.4, $bottomBandRatio));

        $result = [];
        foreach ($pages as $page) {
            $filteredBlocks = [];
            $filteredLines = [];
            $filteredWords = [];

            foreach ($page->blocks as $block) {
                $blockLines = [];
                foreach ($block->lines as $line) {
                    if ($this->isMaskedLine($line, $headerSet, $footerSet, $safeTop, $footerThreshold)) {
                        continue;
                    }
                    $blockLines[] = $line;
                }

                if ($blockLines === []) {
                    continue;
                }

                $filteredBlocks[] = new OcrBlock(
                    text: implode("\n", array_map(static fn (OcrLine $l): string => $l->text, $blockLines)),
                    confidence: $block->confidence,
                    bbox: $block->bbox,
                    lines: $blockLines,
                    blockType: $block->blockType,
                    readingDirection: $block->readingDirection,
                    columnIndex: $block->columnIndex,
                );
            }

            foreach ($page->lines as $line) {
                if ($this->isMaskedLine($line, $headerSet, $footerSet, $safeTop, $footerThreshold)) {
                    continue;
                }
                $filteredLines[] = $line;
                foreach ($line->words as $word) {
                    $filteredWords[] = $word;
                }
            }

            $avgConf = $page->averageConfidence;
            if ($filteredWords !== []) {
                $sum = array_reduce($filteredWords, static fn (float $carry, $w): float => $carry + $w->confidence, 0.0);
                $avgConf = round($sum / count($filteredWords), 4);
            } elseif ($page->words !== []) {
                $avgConf = 0.0;
            }

            $result[] = new OcrPageResult(
                pageNumber: $page->pageNumber,
                widthPx: $page->widthPx,
                heightPx: $page->heightPx,
                sourceType: $page->sourceType,
                isBlankCandidate: $page->isBlankCandidate,
                inkCoverageRatio: $page->inkCoverageRatio,
                orientationDegrees: $page->orientationDegrees,
                averageConfidence: $avgConf,
                blocks: $filteredBlocks,
                lines: $filteredLines,
                words: $filteredWords,
            );
        }

        return $result;
    }

    /**
     * @param  array<string, true>  $headerSet
     * @param  array<string, true>  $footerSet
     */
    private function isMaskedLine(
        OcrLine $line,
        array $headerSet,
        array $footerSet,
        float $safeTop,
        float $footerThreshold,
    ): bool {
        $sig = $this->normalizeSignature($line->text);
        if ($sig === '') {
            return false;
        }

        if (($line->bbox->bottom() <= $safeTop || $line->bbox->centerY() <= $safeTop) && isset($headerSet[$sig])) {
            return true;
        }

        return ($line->bbox->y >= $footerThreshold || $line->bbox->centerY() >= $footerThreshold) && isset($footerSet[$sig]);
    }

    private function normalizeSignature(string $text): string
    {
        $lower = mb_strtolower(trim($text), 'UTF-8');
        if ($lower === '') {
            return '';
        }

        // Normalize digits so running counters ("Page 1 of 5", "Page 2 of 5") match.
        $digitsNormalized = (string) preg_replace('/\d+/', '#', $lower);

        return trim((string) preg_replace('/\s+/u', ' ', $digitsNormalized));
    }
}
