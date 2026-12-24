<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Percentile contrast stretching with optional GD sharpening for faint or faded scans.
 *
 * @api
 */
final class ContrastStage implements PreProcessStage
{
    public function __construct(
        private readonly float $contrastLevel = 1.0,
        private readonly bool $sharpen = false,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['contrast'] ?? null) === false) {
            return $next($context->withStage('contrast', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('contrast', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('contrast', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('contrast', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $overrideLevel = $context->overrides['contrast'] ?? null;
        $level = is_int($overrideLevel) || is_float($overrideLevel) || is_numeric($overrideLevel)
            ? max(0.0, min(3.0, (float) $overrideLevel))
            : $this->contrastLevel;

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            [$low, $high] = $this->computePercentileBounds($image, $width, $height);

            $stretched = false;
            if ($high - $low >= 12 && ($low > 6 || $high < 248)) {
                $range = (float) ($high - $low);
                $lut = [];
                for ($i = 0; $i < 256; $i++) {
                    $normalized = ($i - $low) / $range;
                    $clamped = max(0.0, min(1.0, $normalized));
                    $lut[$i] = (int) round($clamped * 255.0);
                }

                for ($y = 0; $y < $height; $y++) {
                    for ($x = 0; $x < $width; $x++) {
                        $rgb = imagecolorat($image, $x, $y);
                        if (! is_int($rgb)) {
                            continue;
                        }
                        $r = $lut[($rgb >> 16) & 0xFF];
                        $g = $lut[($rgb >> 8) & 0xFF];
                        $b = $lut[$rgb & 0xFF];
                        imagesetpixel($image, $x, $y, ($r << 16) | ($g << 8) | $b);
                    }
                }
                $stretched = true;
            }

            if ($level > 0.05) {
                // GD IMG_FILTER_CONTRAST uses negative values to increase contrast.
                $gdContrast = -min(45, (int) round($level * 12.0));
                imagefilter($image, IMG_FILTER_CONTRAST, $gdContrast);
            }

            if ($this->sharpen || (($context->overrides['sharpen'] ?? false) === true)) {
                $matrix = [
                    [0.0, -0.5, 0.0],
                    [-0.5, 3.0, -0.5],
                    [0.0, -0.5, 0.0],
                ];
                imageconvolution($image, $matrix, 1.0, 0.0);
            }

            $this->saveImage($image, $context->imagePath, $context->mimeType);
        } finally {
            unset($image);
        }

        return $next($context->withStage('contrast', [
            'applied' => true,
            'percentile_stretched' => $stretched,
            'low_bound' => $low,
            'high_bound' => $high,
            'contrast_level' => $level,
            'sharpen' => $this->sharpen,
        ]));
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function computePercentileBounds(\GdImage $image, int $width, int $height): array
    {
        $stepX = max(1, (int) floor($width / 200));
        $stepY = max(1, (int) floor($height / 200));
        $histogram = array_fill(0, 256, 0);
        $total = 0;

        for ($y = 0; $y < $height; $y += $stepY) {
            for ($x = 0; $x < $width; $x += $stepX) {
                $rgb = imagecolorat($image, $x, $y);
                if (! is_int($rgb)) {
                    continue;
                }
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $luma = max(0, min(255, (int) round((0.299 * $r) + (0.587 * $g) + (0.114 * $b))));
                $histogram[$luma]++;
                $total++;
            }
        }

        if ($total === 0) {
            return [0, 255];
        }

        $lowTarget = (int) floor($total * 0.01);
        $highTarget = (int) ceil($total * 0.99);
        $cumulative = 0;
        $low = 0;
        $high = 255;

        for ($i = 0; $i < 256; $i++) {
            $cumulative += $histogram[$i];
            if ($cumulative >= $lowTarget) {
                $low = $i;
                break;
            }
        }

        $cumulative = 0;
        for ($i = 0; $i < 256; $i++) {
            $cumulative += $histogram[$i];
            if ($cumulative >= $highTarget) {
                $high = $i;
                break;
            }
        }

        return [$low, $high];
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
