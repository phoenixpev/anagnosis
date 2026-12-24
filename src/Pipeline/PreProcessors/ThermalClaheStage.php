<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Tile-based Contrast-Limited Adaptive Histogram Equalization (CLAHE) with bilinear
 * interpolation between tile CDFs for faded thermal paper and uneven low-contrast scans.
 *
 * @api
 */
final class ThermalClaheStage implements PreProcessStage
{
    public function __construct(
        private readonly int $tilesX = 8,
        private readonly int $tilesY = 8,
        private readonly float $clipLimit = 2.0,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['thermal_clahe'] ?? null) === false) {
            return $next($context->withStage('thermal_clahe', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('thermal_clahe', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('thermal_clahe', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('thermal_clahe', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $override = $context->overrides['thermal_clahe'] ?? null;
        $clipLimit = is_int($override) || is_float($override) || is_numeric($override)
            ? max(0.5, min(10.0, (float) $override))
            : $this->clipLimit;

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            if ($width < 16 || $height < 16) {
                return $next($context->withStage('thermal_clahe', ['applied' => false, 'reason' => 'too_small']));
            }

            $txCount = max(2, min($this->tilesX, (int) floor($width / 8)));
            $tyCount = max(2, min($this->tilesY, (int) floor($height / 8)));
            $tileW = $width / $txCount;
            $tileH = $height / $tyCount;

            $cdfs = $this->buildTileCdfs($image, $width, $height, $txCount, $tyCount, $clipLimit);

            for ($y = 0; $y < $height; $y++) {
                $gy = (($y + 0.5) / $tileH) - 0.5;
                $ty0 = max(0, min($tyCount - 1, (int) floor($gy)));
                $ty1 = max(0, min($tyCount - 1, $ty0 + 1));
                $fy = max(0.0, min(1.0, $gy - $ty0));

                for ($x = 0; $x < $width; $x++) {
                    $rgb = imagecolorat($image, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }

                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;
                    $luma = max(0, min(255, (int) round((0.299 * $r) + (0.587 * $g) + (0.114 * $b))));

                    $gx = (($x + 0.5) / $tileW) - 0.5;
                    $tx0 = max(0, min($txCount - 1, (int) floor($gx)));
                    $tx1 = max(0, min($txCount - 1, $tx0 + 1));
                    $fx = max(0.0, min(1.0, $gx - $tx0));

                    $v00 = $cdfs[$ty0][$tx0][$luma];
                    $v10 = $cdfs[$ty0][$tx1][$luma];
                    $v01 = $cdfs[$ty1][$tx0][$luma];
                    $v11 = $cdfs[$ty1][$tx1][$luma];

                    $top = $v00 + (($v10 - $v00) * $fx);
                    $bottom = $v01 + (($v11 - $v01) * $fx);
                    $mapped = max(0, min(255, (int) round($top + (($bottom - $top) * $fy))));

                    if ($luma > 0) {
                        $ratio = $mapped / $luma;
                        $nr = max(0, min(255, (int) round($r * $ratio)));
                        $ng = max(0, min(255, (int) round($g * $ratio)));
                        $nb = max(0, min(255, (int) round($b * $ratio)));
                    } else {
                        $nr = $mapped;
                        $ng = $mapped;
                        $nb = $mapped;
                    }

                    imagesetpixel($image, $x, $y, ($nr << 16) | ($ng << 8) | $nb);
                }
            }

            unset($cdfs);
            $this->saveImage($image, $context->imagePath, $context->mimeType);
        } finally {
            unset($image);
        }

        return $next($context->withStage('thermal_clahe', [
            'applied' => true,
            'tiles_x' => $txCount,
            'tiles_y' => $tyCount,
            'clip_limit' => $clipLimit,
        ]));
    }

    /**
     * @return list<list<array<int, float>>>
     */
    private function buildTileCdfs(
        \GdImage $image,
        int $width,
        int $height,
        int $tilesX,
        int $tilesY,
        float $clipLimit,
    ): array {
        $tileW = $width / $tilesX;
        $tileH = $height / $tilesY;
        $cdfs = [];

        for ($ty = 0; $ty < $tilesY; $ty++) {
            $yStart = (int) floor($ty * $tileH);
            $yEnd = $ty === $tilesY - 1 ? $height : (int) floor(($ty + 1) * $tileH);
            $row = [];

            for ($tx = 0; $tx < $tilesX; $tx++) {
                $xStart = (int) floor($tx * $tileW);
                $xEnd = $tx === $tilesX - 1 ? $width : (int) floor(($tx + 1) * $tileW);
                $hist = array_fill(0, 256, 0.0);
                $total = 0;

                for ($y = $yStart; $y < $yEnd; $y++) {
                    for ($x = $xStart; $x < $xEnd; $x++) {
                        $rgb = imagecolorat($image, $x, $y);
                        if (! is_int($rgb)) {
                            continue;
                        }
                        $r = ($rgb >> 16) & 0xFF;
                        $g = ($rgb >> 8) & 0xFF;
                        $b = $rgb & 0xFF;
                        $luma = max(0, min(255, (int) round((0.299 * $r) + (0.587 * $g) + (0.114 * $b))));
                        $hist[$luma] += 1.0;
                        $total++;
                    }
                }

                if ($total === 0) {
                    $identity = [];
                    for ($i = 0; $i < 256; $i++) {
                        $identity[$i] = (float) $i;
                    }
                    $row[] = $identity;

                    continue;
                }

                $limit = max(1.0, ($clipLimit * $total) / 256.0);
                $excess = 0.0;
                for ($i = 0; $i < 256; $i++) {
                    if ($hist[$i] > $limit) {
                        $excess += $hist[$i] - $limit;
                        $hist[$i] = $limit;
                    }
                }

                $redistribute = $excess / 256.0;
                $cdf = [];
                $cumulative = 0.0;
                for ($i = 0; $i < 256; $i++) {
                    $cumulative += $hist[$i] + $redistribute;
                    $cdf[$i] = max(0.0, min(255.0, ($cumulative / $total) * 255.0));
                }

                $row[] = $cdf;
            }

            $cdfs[] = $row;
        }

        return $cdfs;
    }

    private function saveImage(\GdImage $image, string $path, string $mimeType): bool
    {
        return match (strtolower($mimeType)) {
            'image/jpeg' => imagejpeg($image, $path, 92),
            'image/webp' => function_exists('imagewebp') ? imagewebp($image, $path, 92) : imagepng($image, $path, 6),
            default => imagepng($image, $path, 6),
        };
    }
}
