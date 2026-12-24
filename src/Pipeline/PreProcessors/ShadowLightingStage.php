<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Normalizes uneven local illumination and shadows via morphological background estimation
 * on a downscaled luminance grid followed by bilinear division.
 *
 * @api
 */
final class ShadowLightingStage implements PreProcessStage
{
    public function __construct(
        private readonly int $gridMaxSide = 80,
        private readonly int $blurRadius = 3,
        private readonly float $targetBackground = 245.0,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['shadow_lighting'] ?? null) === false) {
            return $next($context->withStage('shadow_lighting', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('shadow_lighting', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('shadow_lighting', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('shadow_lighting', ['applied' => false, 'reason' => 'decode_failed']));
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            if ($width < 8 || $height < 8) {
                return $next($context->withStage('shadow_lighting', ['applied' => false, 'reason' => 'too_small']));
            }

            $bgGrid = $this->estimateBackgroundGrid($image, $width, $height);
            $gridH = count($bgGrid);
            $gridW = $gridH > 0 ? count($bgGrid[0]) : 0;

            if ($gridW < 2 || $gridH < 2) {
                return $next($context->withStage('shadow_lighting', ['applied' => false, 'reason' => 'grid_failed']));
            }

            $scaleX = ($gridW - 1) / max(1, $width - 1);
            $scaleY = ($gridH - 1) / max(1, $height - 1);

            for ($y = 0; $y < $height; $y++) {
                $gy = $y * $scaleY;
                $y0 = (int) floor($gy);
                $y1 = min($gridH - 1, $y0 + 1);
                $fy = $gy - $y0;

                for ($x = 0; $x < $width; $x++) {
                    $rgb = imagecolorat($image, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }

                    $gx = $x * $scaleX;
                    $x0 = (int) floor($gx);
                    $x1 = min($gridW - 1, $x0 + 1);
                    $fx = $gx - $x0;

                    $top = $bgGrid[$y0][$x0] + (($bgGrid[$y0][$x1] - $bgGrid[$y0][$x0]) * $fx);
                    $bottom = $bgGrid[$y1][$x0] + (($bgGrid[$y1][$x1] - $bgGrid[$y1][$x0]) * $fx);
                    $bg = max(20.0, $top + (($bottom - $top) * $fy));

                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;

                    $gain = $this->targetBackground / $bg;
                    $nr = max(0, min(255, (int) round($r * $gain)));
                    $ng = max(0, min(255, (int) round($g * $gain)));
                    $nb = max(0, min(255, (int) round($b * $gain)));

                    imagesetpixel($image, $x, $y, ($nr << 16) | ($ng << 8) | $nb);
                }
            }

            unset($bgGrid);
            $this->saveImage($image, $context->imagePath, $context->mimeType);
        } finally {
            unset($image);
        }

        return $next($context->withStage('shadow_lighting', [
            'applied' => true,
            'grid_max_side' => $this->gridMaxSide,
            'blur_radius' => $this->blurRadius,
        ]));
    }

    /**
     * @return list<list<float>>
     */
    private function estimateBackgroundGrid(\GdImage $image, int $width, int $height): array
    {
        $maxSide = max(16, min(160, $this->gridMaxSide));
        if ($width >= $height) {
            $gw = max(1, min($maxSide, $width));
            $gh = max(4, (int) round($height * ($gw / $width)));
        } else {
            $gh = max(1, min($maxSide, $height));
            $gw = max(4, (int) round($width * ($gh / $height)));
        }

        $small = imagecreatetruecolor($gw, $gh);
        if (! $small instanceof \GdImage) {
            return [];
        }

        try {
            imagecopyresampled($small, $image, 0, 0, 0, 0, $gw, $gh, $width, $height);

            /** @var list<list<float>> $grid */
            $grid = [];
            for ($y = 0; $y < $gh; $y++) {
                $row = [];
                for ($x = 0; $x < $gw; $x++) {
                    $rgb = imagecolorat($small, $x, $y);
                    if (! is_int($rgb)) {
                        $row[] = 255.0;

                        continue;
                    }
                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;
                    $row[] = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                }
                $grid[] = $row;
            }
        } finally {
            unset($small);
        }

        // Morphological dilation removes narrow dark ink strokes so shadows define the envelope.
        $dilated = $this->dilateGrid($grid, $gw, $gh, max(1, min(4, $this->blurRadius)));
        unset($grid);

        $smoothed = $this->boxBlurGrid($dilated, $gw, $gh, max(1, min(6, $this->blurRadius)));
        unset($dilated);

        return $this->boxBlurGrid($smoothed, $gw, $gh, max(1, min(6, $this->blurRadius)));
    }

    /**
     * @param  list<list<float>>  $grid
     * @return list<list<float>>
     */
    private function dilateGrid(array $grid, int $width, int $height, int $radius): array
    {
        $out = [];
        for ($y = 0; $y < $height; $y++) {
            $yMin = max(0, $y - $radius);
            $yMax = min($height - 1, $y + $radius);
            $row = [];
            for ($x = 0; $x < $width; $x++) {
                $xMin = max(0, $x - $radius);
                $xMax = min($width - 1, $x + $radius);
                $maxVal = 0.0;
                for ($ny = $yMin; $ny <= $yMax; $ny++) {
                    for ($nx = $xMin; $nx <= $xMax; $nx++) {
                        if ($grid[$ny][$nx] > $maxVal) {
                            $maxVal = $grid[$ny][$nx];
                        }
                    }
                }
                $row[] = $maxVal;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param  list<list<float>>  $grid
     * @return list<list<float>>
     */
    private function boxBlurGrid(array $grid, int $width, int $height, int $radius): array
    {
        $temp = [];
        for ($y = 0; $y < $height; $y++) {
            $row = [];
            for ($x = 0; $x < $width; $x++) {
                $xMin = max(0, $x - $radius);
                $xMax = min($width - 1, $x + $radius);
                $sum = 0.0;
                $cnt = 0;
                for ($nx = $xMin; $nx <= $xMax; $nx++) {
                    $sum += $grid[$y][$nx];
                    $cnt++;
                }
                $row[] = $cnt > 0 ? $sum / $cnt : 255.0;
            }
            $temp[] = $row;
        }

        $out = [];
        for ($y = 0; $y < $height; $y++) {
            $yMin = max(0, $y - $radius);
            $yMax = min($height - 1, $y + $radius);
            $row = [];
            for ($x = 0; $x < $width; $x++) {
                $sum = 0.0;
                $cnt = 0;
                for ($ny = $yMin; $ny <= $yMax; $ny++) {
                    $sum += $temp[$ny][$x];
                    $cnt++;
                }
                $row[] = $cnt > 0 ? $sum / $cnt : 255.0;
            }
            $out[] = $row;
        }
        unset($temp);

        return $out;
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
