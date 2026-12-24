<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

use Phoenixpev\Anagnosis\Data\BoundingBox;

/**
 * Pure-PHP GD signature presence detector evaluating interior stroke density,
 * horizontal/vertical transition frequency, span coverage, and box aspect ratio.
 *
 * @api
 */
final class SignatureDetector
{
    /**
     * @return array{
     *     present: bool,
     *     stroke_density: float,
     *     aspect_ratio: float,
     *     transition_density: float,
     *     horizontal_span_ratio: float,
     *     confidence: float
     * }
     */
    public function detect(string $imagePath, BoundingBox $bbox, float $insetRatio = 0.06): array
    {
        $empty = [
            'present' => false,
            'stroke_density' => 0.0,
            'aspect_ratio' => 0.0,
            'transition_density' => 0.0,
            'horizontal_span_ratio' => 0.0,
            'confidence' => 0.0,
        ];

        if (! extension_loaded('gd') || ! is_file($imagePath)) {
            return $empty;
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $empty;
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $empty;
        }

        try {
            $imgW = imagesx($image);
            $imgH = imagesy($image);
            $px = $bbox->clamp()->toPixels($imgW, $imgH);

            $x1 = max(0, min($imgW - 1, $px['x']));
            $y1 = max(0, min($imgH - 1, $px['y']));
            $x2 = max($x1, min($imgW - 1, $px['x'] + max(1, $px['w']) - 1));
            $y2 = max($y1, min($imgH - 1, $px['y'] + max(1, $px['h']) - 1));

            $boxW = max(1, $x2 - $x1 + 1);
            $boxH = max(1, $y2 - $y1 + 1);
            $aspect = $boxW / $boxH;

            $safeInset = max(0.0, min(0.25, $insetRatio));
            $ix1 = min($x2, $x1 + (int) floor($boxW * $safeInset));
            $iy1 = min($y2, $y1 + (int) floor($boxH * $safeInset));
            $ix2 = max($ix1, $x2 - (int) floor($boxW * $safeInset));
            $iy2 = max($iy1, $y2 - (int) floor($boxH * $safeInset));

            $innerW = max(1, $ix2 - $ix1 + 1);
            $innerH = max(1, $iy2 - $iy1 + 1);
            $stepX = max(1, (int) floor($innerW / 240));
            $stepY = max(1, (int) floor($innerH / 120));

            $grid = [];
            $lumaSum = 0.0;
            $samples = 0;

            for ($y = $iy1; $y <= $iy2; $y += $stepY) {
                $row = [];
                for ($x = $ix1; $x <= $ix2; $x += $stepX) {
                    $rgb = imagecolorat($image, $x, $y);
                    $luma = is_int($rgb)
                        ? (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF))
                        : 255.0;
                    $row[] = $luma;
                    $lumaSum += $luma;
                    $samples++;
                }
                $grid[] = $row;
            }
        } finally {
            unset($image);
        }

        if ($samples === 0) {
            return $empty;
        }

        $mean = $lumaSum / $samples;
        $threshold = max(40.0, min(200.0, $mean - 30.0));
        $rows = count($grid);
        $cols = count($grid[0]);

        $inkPixels = 0;
        $transitions = 0;
        $minInkCol = $cols;
        $maxInkCol = -1;

        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $isInk = $grid[$r][$c] < $threshold;
                if ($isInk) {
                    $inkPixels++;
                    if ($c < $minInkCol) {
                        $minInkCol = $c;
                    }
                    if ($c > $maxInkCol) {
                        $maxInkCol = $c;
                    }
                }
                if ($c > 0 && $isInk !== ($grid[$r][$c - 1] < $threshold)) {
                    $transitions++;
                }
                if ($r > 0 && $isInk !== ($grid[$r - 1][$c] < $threshold)) {
                    $transitions++;
                }
            }
        }

        unset($grid);

        $strokeDensity = $inkPixels / $samples;
        $transitionDensity = $transitions / max(1, $samples * 2);
        $spanRatio = $maxInkCol >= $minInkCol ? ($maxInkCol - $minInkCol + 1) / max(1, $cols) : 0.0;

        // Signatures carry sparse-to-moderate ink, cursive stroke transitions, and horizontal breadth.
        $densityOk = $strokeDensity >= 0.015 && $strokeDensity <= 0.45;
        $transitionOk = $transitionDensity >= 0.015;
        $spanOk = $spanRatio >= 0.20;
        $aspectOk = $aspect >= 1.1;

        $score = 0.0;
        if ($densityOk) {
            $score += 0.35;
        }
        if ($transitionOk) {
            $score += min(0.35, $transitionDensity * 4.0);
        }
        if ($spanOk) {
            $score += min(0.20, $spanRatio * 0.25);
        }
        if ($aspectOk) {
            $score += 0.10;
        }

        $present = $densityOk && $transitionOk && $spanOk;

        return [
            'present' => $present,
            'stroke_density' => round($strokeDensity, 4),
            'aspect_ratio' => round($aspect, 4),
            'transition_density' => round($transitionDensity, 4),
            'horizontal_span_ratio' => round($spanRatio, 4),
            'confidence' => round(max(0.0, min(1.0, $score)), 4),
        ];
    }
}
