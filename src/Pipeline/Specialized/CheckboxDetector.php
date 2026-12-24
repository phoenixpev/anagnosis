<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

use Phoenixpev\Anagnosis\Data\BoundingBox;

/**
 * Pure-PHP GD checkbox detector measuring interior ink-density fill ratio
 * after excluding the outer border frame.
 *
 * @api
 */
final class CheckboxDetector
{
    /**
     * @return array{checked: bool, fill_ratio: float, inner_fill_ratio: float, confidence: float}
     */
    public function detect(
        string $imagePath,
        BoundingBox $bbox,
        float $fillThreshold = 0.22,
        float $insetRatio = 0.18,
    ): array {
        if (! extension_loaded('gd') || ! is_file($imagePath)) {
            return ['checked' => false, 'fill_ratio' => 0.0, 'inner_fill_ratio' => 0.0, 'confidence' => 0.0];
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return ['checked' => false, 'fill_ratio' => 0.0, 'inner_fill_ratio' => 0.0, 'confidence' => 0.0];
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return ['checked' => false, 'fill_ratio' => 0.0, 'inner_fill_ratio' => 0.0, 'confidence' => 0.0];
        }

        try {
            $imgW = imagesx($image);
            $imgH = imagesy($image);
            $px = $bbox->clamp()->toPixels($imgW, $imgH);

            $x1 = max(0, min($imgW - 1, $px['x']));
            $y1 = max(0, min($imgH - 1, $px['y']));
            $x2 = max($x1, min($imgW - 1, $px['x'] + max(1, $px['w']) - 1));
            $y2 = max($y1, min($imgH - 1, $px['y'] + max(1, $px['h']) - 1));

            $boxW = $x2 - $x1 + 1;
            $boxH = $y2 - $y1 + 1;
            $safeInset = max(0.0, min(0.4, $insetRatio));
            $insetX = (int) floor($boxW * $safeInset);
            $insetY = (int) floor($boxH * $safeInset);

            $ix1 = min($x2, $x1 + $insetX);
            $iy1 = min($y2, $y1 + $insetY);
            $ix2 = max($ix1, $x2 - $insetX);
            $iy2 = max($iy1, $y2 - $insetY);

            $outerRatio = $this->regionInkRatio($image, $x1, $y1, $x2, $y2);
            $innerRatio = $this->regionInkRatio($image, $ix1, $iy1, $ix2, $iy2);
        } finally {
            unset($image);
        }

        $threshold = max(0.01, min(0.95, $fillThreshold));
        $checked = $innerRatio >= $threshold;
        $distance = abs($innerRatio - $threshold);
        $confidence = $checked
            ? min(1.0, 0.55 + ($distance / max(0.05, 1.0 - $threshold)) * 0.45)
            : min(1.0, 0.55 + ($distance / max(0.05, $threshold)) * 0.45);

        return [
            'checked' => $checked,
            'fill_ratio' => round($outerRatio, 4),
            'inner_fill_ratio' => round($innerRatio, 4),
            'confidence' => round($confidence, 4),
        ];
    }

    private function regionInkRatio(\GdImage $image, int $x1, int $y1, int $x2, int $y2): float
    {
        $hist = array_fill(0, 256, 0);
        $total = 0;

        for ($y = $y1; $y <= $y2; $y++) {
            for ($x = $x1; $x <= $x2; $x++) {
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
            return 0.0;
        }

        // Local 85th-percentile background tolerance for shaded or off-white forms.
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

        $cutoff = max(40, min(210, $bg - 45));
        $ink = 0;
        for ($i = 0; $i <= $cutoff; $i++) {
            $ink += $hist[$i];
        }

        return $ink / $total;
    }
}
