<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrWord;

/**
 * Detects horizontal strikethrough lines crossing the vertical mid-height band
 * of word bounding boxes and sets OcrWord::$isStrikethrough accordingly.
 *
 * @api
 */
final class StrikethroughDetector
{
    public function isWordStruck(
        string $imagePath,
        BoundingBox $bbox,
        float $minCoverage = 0.72,
    ): bool {
        if (! extension_loaded('gd') || ! is_file($imagePath)) {
            return false;
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return false;
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return false;
        }

        imagepalettetotruecolor($image);

        try {
            return $this->detectOnImage($image, $bbox, $minCoverage);
        } finally {
            unset($image);
        }
    }

    /**
     * Annotate a list of OcrWord instances using a single image decode pass.
     *
     * @param  list<OcrWord>  $words
     * @return list<OcrWord>
     */
    public function annotateWords(
        string $imagePath,
        array $words,
        float $minCoverage = 0.72,
    ): array {
        if ($words === [] || ! extension_loaded('gd') || ! is_file($imagePath)) {
            return $words;
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $words;
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $words;
        }

        imagepalettetotruecolor($image);

        try {
            return array_map(
                fn (OcrWord $word): OcrWord => $this->withStrikethrough(
                    $word,
                    $word->isStrikethrough || $this->detectOnImage($image, $word->bbox, $minCoverage),
                ),
                $words,
            );
        } finally {
            unset($image);
        }
    }

    /**
     * Return a copy of the page with strikethrough flags populated on blocks, lines, and words.
     */
    public function annotatePage(
        string $imagePath,
        OcrPageResult $page,
        float $minCoverage = 0.72,
    ): OcrPageResult {
        if (! extension_loaded('gd') || ! is_file($imagePath)) {
            return $page;
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $page;
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $page;
        }

        imagepalettetotruecolor($image);

        /** @var array<string, bool> $cache */
        $cache = [];

        $checkWord = function (OcrWord $word) use ($image, $minCoverage, &$cache): OcrWord {
            if ($word->isStrikethrough) {
                return $word;
            }
            $key = sprintf('%.5F:%.5F:%.5F:%.5F', $word->bbox->x, $word->bbox->y, $word->bbox->w, $word->bbox->h);
            if (! array_key_exists($key, $cache)) {
                $cache[$key] = $this->detectOnImage($image, $word->bbox, $minCoverage);
            }

            return $cache[$key] ? $this->withStrikethrough($word, true) : $word;
        };

        try {
            $newWords = array_map($checkWord, $page->words);
            $newLines = array_map(
                static fn (OcrLine $line): OcrLine => new OcrLine(
                    text: $line->text,
                    confidence: $line->confidence,
                    bbox: $line->bbox,
                    words: array_map($checkWord, $line->words),
                    readingDirection: $line->readingDirection,
                ),
                $page->lines,
            );
            $newBlocks = array_map(
                static fn (OcrBlock $block): OcrBlock => new OcrBlock(
                    text: $block->text,
                    confidence: $block->confidence,
                    bbox: $block->bbox,
                    lines: array_map(
                        static fn (OcrLine $line): OcrLine => new OcrLine(
                            text: $line->text,
                            confidence: $line->confidence,
                            bbox: $line->bbox,
                            words: array_map($checkWord, $line->words),
                            readingDirection: $line->readingDirection,
                        ),
                        $block->lines,
                    ),
                    blockType: $block->blockType,
                    readingDirection: $block->readingDirection,
                    columnIndex: $block->columnIndex,
                ),
                $page->blocks,
            );
        } finally {
            unset($image);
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
            blocks: $newBlocks,
            lines: $newLines,
            words: $newWords,
        );
    }

    private function detectOnImage(\GdImage $image, BoundingBox $bbox, float $minCoverage): bool
    {
        $imgW = imagesx($image);
        $imgH = imagesy($image);
        $px = $bbox->clamp()->toPixels($imgW, $imgH);

        $x1 = max(0, min($imgW - 1, $px['x']));
        $y1 = max(0, min($imgH - 1, $px['y']));
        $x2 = max($x1, min($imgW - 1, $px['x'] + max(1, $px['w']) - 1));
        $y2 = max($y1, min($imgH - 1, $px['y'] + max(1, $px['h']) - 1));

        $boxW = $x2 - $x1 + 1;
        $boxH = $y2 - $y1 + 1;
        if ($boxW < 8 || $boxH < 6) {
            return false;
        }

        $stepX = max(1, intdiv($boxW, 200));
        $stepY = max(1, intdiv($boxH, 100));
        $sampledCols = intdiv($x2 - $x1, $stepX) + 1;

        // Estimate background threshold adaptively from the 85th-percentile luminance.
        $hist = array_fill(0, 256, 0);
        $total = 0;
        for ($y = $y1; $y <= $y2; $y += $stepY) {
            for ($x = $x1; $x <= $x2; $x += $stepX) {
                $rgb = imagecolorat($image, $x, $y);
                if (! is_int($rgb)) {
                    continue;
                }
                $luma = max(0, min(255, (int) round((0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF)))));
                $hist[$luma]++;
                $total++;
            }
        }

        if ($total === 0) {
            return false;
        }

        $target = (int) ceil($total * 0.85);
        $cum = 0;
        $bg = 255;
        for ($i = 0; $i < 256; $i++) {
            $cum += $hist[$i];
            if ($cum >= $target) {
                $bg = $i;
                break;
            }
        }
        $cutoff = max(45.0, min(205.0, $bg - 40.0));

        $bandTop = $y1 + (int) floor($boxH * 0.35);
        $bandBottom = $y1 + (int) ceil($boxH * 0.65);
        $bandBottom = min($y2, max($bandTop, $bandBottom));

        $rowRatios = [];
        for ($y = $y1; $y <= $y2; $y += $stepY) {
            $ink = 0;
            for ($x = $x1; $x <= $x2; $x += $stepX) {
                $rgb = imagecolorat($image, $x, $y);
                if (! is_int($rgb)) {
                    continue;
                }
                $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                if ($luma < $cutoff) {
                    $ink++;
                }
            }
            $rowRatios[$y] = $ink / $sampledCols;
        }

        $safeThreshold = max(0.50, min(0.98, $minCoverage));
        $peakY = -1;
        $peakRatio = 0.0;
        for ($y = $bandTop; $y <= $bandBottom; $y++) {
            if (($rowRatios[$y] ?? 0.0) > $peakRatio) {
                $peakRatio = $rowRatios[$y];
                $peakY = $y;
            }
        }

        if ($peakY === -1 || $peakRatio < $safeThreshold) {
            return false;
        }

        // Confirm surrounding vertical band is not solidly filled (avoid flagging dark inverted boxes).
        $flankRatios = [];
        $gap = max(2, (int) ceil($boxH * 0.18));
        foreach ([$peakY - $gap, $peakY + $gap] as $rawSampleY) {
            $sampleY = $y1 + (int) (round(($rawSampleY - $y1) / $stepY) * $stepY);
            if ($sampleY >= $y1 && $sampleY <= $y2 && isset($rowRatios[$sampleY])) {
                $flankRatios[] = $rowRatios[$sampleY];
            }
        }

        if ($flankRatios === []) {
            return false;
        }

        $flankMean = array_sum($flankRatios) / count($flankRatios);

        return ($peakRatio - $flankMean) >= 0.18;
    }

    private function withStrikethrough(OcrWord $word, bool $isStruck): OcrWord
    {
        if ($word->isStrikethrough === $isStruck) {
            return $word;
        }

        return new OcrWord(
            text: $word->text,
            confidence: $word->confidence,
            bbox: $word->bbox,
            isHandwrittenSuspect: $word->isHandwrittenSuspect,
            isStrikethrough: $isStruck,
            isInverted: $word->isInverted,
            fontSizeEstimate: $word->fontSizeEstimate,
            isBoldEstimate: $word->isBoldEstimate,
            readingDirection: $word->readingDirection,
        );
    }
}
