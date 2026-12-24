<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Layout;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrWord;

/**
 * Detects 90-degree / 270-degree rotated narrow vertical text strips from OCR geometry
 * and optionally from dark-ink strip projections in the source raster image.
 *
 * @api
 */
final class VerticalBlockRecovery
{
    private const int MAX_IMAGE_CANDIDATES = 200;

    /**
     * @return list<array{bbox: BoundingBox, orientation_degrees: 90|270, source: 'ocr'|'image', text: string, confidence: float}>
     */
    public function detect(
        OcrPageResult $page,
        ?string $imagePath = null,
        float $minAspectRatio = 2.5,
        float $maxStripWidth = 0.12,
    ): array {
        /** @var list<array{bbox: BoundingBox, orientation_degrees: 90|270, source: 'ocr'|'image', text: string, confidence: float}> $results */
        $results = [];
        /** @var list<BoundingBox> $seen */
        $seen = [];

        foreach ($page->blocks as $block) {
            if ($this->isVerticalBox($block->bbox, $minAspectRatio, $maxStripWidth)) {
                $results[] = [
                    'bbox' => $block->bbox->clamp(),
                    'orientation_degrees' => $this->guessOrientation($block->bbox),
                    'source' => 'ocr',
                    'text' => $block->text,
                    'confidence' => round($block->confidence, 4),
                ];
                $seen[] = $block->bbox;
            }
        }

        foreach ($page->lines as $line) {
            if (! $this->isVerticalBox($line->bbox, $minAspectRatio, $maxStripWidth)) {
                continue;
            }
            if ($this->overlapsAny($line->bbox, $seen)) {
                continue;
            }

            $results[] = [
                'bbox' => $line->bbox->clamp(),
                'orientation_degrees' => $this->guessOrientation($line->bbox),
                'source' => 'ocr',
                'text' => $line->text,
                'confidence' => round($line->confidence, 4),
            ];
            $seen[] = $line->bbox;
        }

        // Group narrow single-glyph or short words stacked vertically in the same column strip.
        $stackedClusters = $this->findVerticalWordClusters($page, $maxStripWidth);
        foreach ($stackedClusters as $cluster) {
            if ($this->overlapsAny($cluster['bbox'], $seen)) {
                continue;
            }
            $results[] = $cluster;
            $seen[] = $cluster['bbox'];
        }

        if ($imagePath !== null && is_file($imagePath)) {
            $excluded = array_map(static fn ($w): BoundingBox => $w->bbox, $page->words);
            foreach ($this->detectFromImage($imagePath, $excluded, $minAspectRatio, $maxStripWidth) as $entry) {
                if (! $this->overlapsAny($entry['bbox'], $seen)) {
                    $results[] = $entry;
                    $seen[] = $entry['bbox'];
                }
            }
        }

        return $results;
    }

    /**
     * Detect candidate vertical ink strips from raster pixels excluding known horizontal word boxes.
     *
     * @param  list<BoundingBox>  $existingWordBboxes
     * @return list<array{bbox: BoundingBox, orientation_degrees: 90|270, source: 'image', text: string, confidence: float}>
     */
    public function detectFromImage(
        string $imagePath,
        array $existingWordBboxes = [],
        float $minAspectRatio = 2.5,
        float $maxStripWidth = 0.12,
    ): array {
        if (! extension_loaded('gd') || ! is_file($imagePath)) {
            return [];
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return [];
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return [];
        }

        try {
            $srcW = imagesx($src);
            $srcH = imagesy($src);
            if ($srcW < 40 || $srcH < 40) {
                return [];
            }

            $scale = min(1.0, 240 / max($srcW, $srcH));
            $gridW = max(1, (int) round($srcW * $scale));
            $gridH = max(1, (int) round($srcH * $scale));

            $thumb = imagecreatetruecolor($gridW, $gridH);
            if (! $thumb instanceof \GdImage) {
                return [];
            }

            $ink = array_fill(0, $gridH, array_fill(0, $gridW, false));
            try {
                imagecopyresampled($thumb, $src, 0, 0, 0, 0, $gridW, $gridH, $srcW, $srcH);
                for ($y = 0; $y < $gridH; $y++) {
                    for ($x = 0; $x < $gridW; $x++) {
                        $rgb = imagecolorat($thumb, $x, $y);
                        if (! is_int($rgb)) {
                            continue;
                        }
                        $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                        $ink[$y][$x] = $luma < 155.0;
                    }
                }
            } finally {
                unset($thumb);
            }
        } finally {
            unset($src);
        }

        foreach ($existingWordBboxes as $bbox) {
            $px = $bbox->clamp()->toPixels($gridW, $gridH);
            $x1 = max(0, $px['x'] - 1);
            $y1 = max(0, $px['y'] - 1);
            $x2 = min($gridW - 1, $px['x'] + $px['w'] + 1);
            $y2 = min($gridH - 1, $px['y'] + $px['h'] + 1);
            for ($y = $y1; $y <= $y2; $y++) {
                for ($x = $x1; $x <= $x2; $x++) {
                    $ink[$y][$x] = false;
                }
            }
        }

        $visited = array_fill(0, $gridH, array_fill(0, $gridW, false));
        $results = [];

        for ($sy = 0; $sy < $gridH; $sy++) {
            for ($sx = 0; $sx < $gridW; $sx++) {
                if (! $ink[$sy][$sx] || $visited[$sy][$sx]) {
                    continue;
                }

                /** @var \SplStack<array{0: int, 1: int}> $stack */
                $stack = new \SplStack;
                $stack->push([$sx, $sy]);
                $visited[$sy][$sx] = true;

                $minX = $sx;
                $maxX = $sx;
                $minY = $sy;
                $maxY = $sy;
                $count = 0;

                while (! $stack->isEmpty()) {
                    [$cx, $cy] = $stack->pop();
                    $count++;
                    if ($cx < $minX) {
                        $minX = $cx;
                    }
                    if ($cx > $maxX) {
                        $maxX = $cx;
                    }
                    if ($cy < $minY) {
                        $minY = $cy;
                    }
                    if ($cy > $maxY) {
                        $maxY = $cy;
                    }

                    // Bridge vertical character gaps while staying tight horizontally.
                    for ($dy = -3; $dy <= 3; $dy++) {
                        $ny = $cy + $dy;
                        if ($ny < 0 || $ny >= $gridH) {
                            continue;
                        }
                        for ($dx = -1; $dx <= 1; $dx++) {
                            $nx = $cx + $dx;
                            if ($nx >= 0 && $nx < $gridW && $ink[$ny][$nx] && ! $visited[$ny][$nx]) {
                                $visited[$ny][$nx] = true;
                                $stack->push([$nx, $ny]);
                            }
                        }
                    }
                }

                $bw = $maxX - $minX + 1;
                $bh = $maxY - $minY + 1;
                if ($bh < 12 || $bw < 2) {
                    continue;
                }

                $bbox = BoundingBox::fromPixels((float) $minX, (float) $minY, (float) $bw, (float) $bh, $gridW, $gridH);
                if (! $this->isVerticalBox($bbox, $minAspectRatio, $maxStripWidth)) {
                    continue;
                }

                // Exclude solid vertical ruled lines (nearly 100% fill) or ultra-sparse noise.
                $density = $count / max(1, $bw * $bh);
                if ($density < 0.08 || $density > 0.85) {
                    continue;
                }

                $results[] = [
                    'bbox' => $bbox,
                    'orientation_degrees' => $this->guessOrientation($bbox),
                    'source' => 'image',
                    'text' => '',
                    'confidence' => round(min(0.9, 0.4 + $density), 4),
                ];

                if (count($results) >= self::MAX_IMAGE_CANDIDATES) {
                    break 2;
                }
            }
        }

        unset($ink, $visited);

        return $results;
    }

    /**
     * @return list<array{bbox: BoundingBox, orientation_degrees: 90|270, source: 'ocr', text: string, confidence: float}>
     */
    private function findVerticalWordClusters(OcrPageResult $page, float $maxStripWidth): array
    {
        $shortWords = [];
        foreach ($page->words as $word) {
            if ($word->bbox->w <= $maxStripWidth && mb_strlen(trim($word->text), 'UTF-8') <= 3) {
                $shortWords[] = $word;
            }
        }

        if (count($shortWords) < 3) {
            return [];
        }

        usort($shortWords, static function (OcrWord $a, OcrWord $b): int {
            $bucketA = (int) round($a->bbox->centerX() / 0.025);
            $bucketB = (int) round($b->bbox->centerX() / 0.025);

            return $bucketA <=> $bucketB ?: ($a->bbox->y <=> $b->bbox->y);
        });

        $clusters = [];
        $current = [$shortWords[0]];
        $wordCount = count($shortWords);

        for ($i = 1; $i < $wordCount; $i++) {
            $prev = $current[count($current) - 1];
            $curr = $shortWords[$i];
            if (abs($curr->bbox->centerX() - $prev->bbox->centerX()) < 0.025 && ($curr->bbox->y - $prev->bbox->bottom()) < 0.08) {
                $current[] = $curr;
            } else {
                if (count($current) >= 3) {
                    $clusters[] = $this->buildCluster($current);
                }
                $current = [$curr];
            }
        }

        if (count($current) >= 3) {
            $clusters[] = $this->buildCluster($current);
        }

        return array_values(array_filter(
            $clusters,
            fn (array $cluster): bool => $this->isVerticalBox($cluster['bbox'], 2.5, $maxStripWidth),
        ));
    }

    /**
     * @param  non-empty-list<OcrWord>  $words
     * @return array{bbox: BoundingBox, orientation_degrees: 90|270, source: 'ocr', text: string, confidence: float}
     */
    private function buildCluster(array $words): array
    {
        $bbox = $words[0]->bbox;
        $confSum = 0.0;
        $texts = [];
        foreach ($words as $word) {
            $bbox = $bbox->union($word->bbox);
            $confSum += $word->confidence;
            $texts[] = $word->text;
        }

        $clamped = $bbox->clamp();

        return [
            'bbox' => $clamped,
            'orientation_degrees' => $this->guessOrientation($clamped),
            'source' => 'ocr',
            'text' => implode(' ', $texts),
            'confidence' => round($confSum / count($words), 4),
        ];
    }

    private function isVerticalBox(BoundingBox $bbox, float $minAspectRatio, float $maxStripWidth): bool
    {
        if ($bbox->w <= 0.0 || $bbox->h <= 0.0) {
            return false;
        }

        return $bbox->w <= $maxStripWidth
            && $bbox->h >= 0.08
            && ($bbox->h / $bbox->w) >= $minAspectRatio;
    }

    /**
     * Left-margin strips typically read bottom-to-top (270 deg); right-margin top-to-bottom (90 deg).
     *
     * @return 90|270
     */
    private function guessOrientation(BoundingBox $bbox): int
    {
        return $bbox->centerX() >= 0.5 ? 90 : 270;
    }

    /**
     * @param  list<BoundingBox>  $existing
     */
    private function overlapsAny(BoundingBox $candidate, array $existing): bool
    {
        foreach ($existing as $box) {
            if ($candidate->iou($box) > 0.30 || $candidate->intersectionArea($box) >= ($candidate->area() * 0.50)) {
                return true;
            }
        }

        return false;
    }
}
