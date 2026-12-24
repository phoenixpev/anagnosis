<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

use Phoenixpev\Anagnosis\Data\BoundingBox;

/**
 * Extracts the dominant background fill hex color and WCAG 2.1 contrast ratios
 * inside a normalized region bounding box (e.g., status badges or highlighted tags).
 *
 * @api
 */
final class ColorBadgeDetector
{
    /**
     * @return array{
     *     hex: string,
     *     rgb: array{r: int, g: int, b: int},
     *     relative_luminance: float,
     *     contrast_vs_white: float,
     *     contrast_vs_black: float,
     *     best_text_hex: '#000000'|'#FFFFFF',
     *     contrast_ratio: float,
     *     is_colored: bool,
     *     coverage_ratio: float
     * }
     */
    public function detect(string $imagePath, BoundingBox $bbox): array
    {
        $fallback = [
            'hex' => '#FFFFFF',
            'rgb' => ['r' => 255, 'g' => 255, 'b' => 255],
            'relative_luminance' => 1.0,
            'contrast_vs_white' => 1.0,
            'contrast_vs_black' => 21.0,
            'best_text_hex' => '#000000',
            'contrast_ratio' => 21.0,
            'is_colored' => false,
            'coverage_ratio' => 0.0,
        ];

        if (! extension_loaded('gd') || ! is_file($imagePath)) {
            return $fallback;
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $fallback;
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $fallback;
        }

        try {
            $imgW = imagesx($image);
            $imgH = imagesy($image);
            $px = $bbox->clamp()->toPixels($imgW, $imgH);

            $x1 = max(0, min($imgW - 1, $px['x']));
            $y1 = max(0, min($imgH - 1, $px['y']));
            $x2 = max($x1, min($imgW - 1, $px['x'] + max(1, $px['w']) - 1));
            $y2 = max($y1, min($imgH - 1, $px['y'] + max(1, $px['h']) - 1));

            $stepX = max(1, (int) floor(($x2 - $x1 + 1) / 80));
            $stepY = max(1, (int) floor(($y2 - $y1 + 1) / 80));

            /** @var array<string, array{count: int, r: int, g: int, b: int}> $buckets */
            $buckets = [];
            $total = 0;

            for ($y = $y1; $y <= $y2; $y += $stepY) {
                for ($x = $x1; $x <= $x2; $x += $stepX) {
                    $rgb = imagecolorat($image, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }
                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;

                    // Quantize to 16-level buckets to resist minor JPEG compression jitter.
                    $key = sprintf('%d:%d:%d', $r >> 4, $g >> 4, $b >> 4);
                    if (! isset($buckets[$key])) {
                        $buckets[$key] = ['count' => 0, 'r' => 0, 'g' => 0, 'b' => 0];
                    }
                    $buckets[$key]['count']++;
                    $buckets[$key]['r'] += $r;
                    $buckets[$key]['g'] += $g;
                    $buckets[$key]['b'] += $b;
                    $total++;
                }
            }
        } finally {
            unset($image);
        }

        if ($total === 0 || $buckets === []) {
            return $fallback;
        }

        $bestBucket = null;
        foreach ($buckets as $bucket) {
            if ($bestBucket === null || $bucket['count'] > $bestBucket['count']) {
                $bestBucket = $bucket;
            }
        }

        if ($bestBucket === null) {
            return $fallback;
        }

        $r = max(0, min(255, (int) round($bestBucket['r'] / $bestBucket['count'])));
        $g = max(0, min(255, (int) round($bestBucket['g'] / $bestBucket['count'])));
        $b = max(0, min(255, (int) round($bestBucket['b'] / $bestBucket['count'])));

        $hex = sprintf('#%02X%02X%02X', $r, $g, $b);
        $relLuma = $this->relativeLuminance($r, $g, $b);
        $contrastWhite = (1.0 + 0.05) / ($relLuma + 0.05);
        $contrastBlack = ($relLuma + 0.05) / 0.05;
        $useBlack = $contrastBlack >= $contrastWhite;

        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $saturation = $max > 0 ? (($max - $min) / $max) : 0.0;

        return [
            'hex' => $hex,
            'rgb' => ['r' => $r, 'g' => $g, 'b' => $b],
            'relative_luminance' => round($relLuma, 4),
            'contrast_vs_white' => round($contrastWhite, 2),
            'contrast_vs_black' => round($contrastBlack, 2),
            'best_text_hex' => $useBlack ? '#000000' : '#FFFFFF',
            'contrast_ratio' => round($useBlack ? $contrastBlack : $contrastWhite, 2),
            'is_colored' => $saturation >= 0.22 && ($max - $min) >= 35,
            'coverage_ratio' => round($bestBucket['count'] / $total, 4),
        ];
    }

    private function relativeLuminance(int $r, int $g, int $b): float
    {
        return (0.2126 * $this->linearizeChannel($r))
            + (0.7152 * $this->linearizeChannel($g))
            + (0.0722 * $this->linearizeChannel($b));
    }

    private function linearizeChannel(int $value): float
    {
        $srgb = $value / 255.0;

        return $srgb <= 0.03928
            ? ($srgb / 12.92)
            : (($srgb + 0.055) / 1.055) ** 2.4;
    }
}
