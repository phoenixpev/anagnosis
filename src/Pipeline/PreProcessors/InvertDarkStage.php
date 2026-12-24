<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Automatically detects light-text-on-dark-background images and inverts them
 * to dark-on-light for optimal OCR accuracy.
 *
 * @api
 */
final class InvertDarkStage implements PreProcessStage
{
    public function __construct(
        private readonly float $meanLuminanceThreshold = 110.0,
        private readonly float $darkPixelRatioThreshold = 0.60,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['invert_dark'] ?? null) === false) {
            return $next($context->withStage('invert_dark', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('invert_dark', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('invert_dark', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('invert_dark', ['applied' => false, 'reason' => 'decode_failed']));
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            $stepX = max(1, (int) floor($width / 200));
            $stepY = max(1, (int) floor($height / 200));

            $sum = 0.0;
            $darkCount = 0;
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
                    $luma = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                    $sum += $luma;
                    if ($luma < 100.0) {
                        $darkCount++;
                    }
                    $total++;
                }
            }

            if ($total === 0) {
                return $next($context->withStage('invert_dark', ['applied' => false, 'reason' => 'empty']));
            }

            $mean = $sum / $total;
            $darkRatio = $darkCount / $total;
            $shouldInvert = $mean < $this->meanLuminanceThreshold && $darkRatio >= $this->darkPixelRatioThreshold;

            if ($shouldInvert) {
                imagefilter($image, IMG_FILTER_NEGATE);
                $this->saveImage($image, $context->imagePath, $context->mimeType);
            }
        } finally {
            unset($image);
        }

        return $next($context->withStage('invert_dark', [
            'applied' => $shouldInvert,
            'mean_luminance' => round($mean, 2),
            'dark_ratio' => round($darkRatio, 4),
        ]));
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
