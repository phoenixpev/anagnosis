<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Estimates median glyph cap-height from horizontal ink projection bands and rescales
 * the raster page toward the ~30-33px sweet spot for LSTM OCR engines, bounded by megapixel limits.
 *
 * @api
 */
final class GlyphRescaleStage implements PreProcessStage
{
    public function __construct(
        private readonly float $targetCapHeightPx = 32.0,
        private readonly float $minOptimalCapPx = 26.0,
        private readonly float $maxOptimalCapPx = 38.0,
        private readonly float $minScaleFactor = 0.35,
        private readonly float $maxScaleFactor = 3.0,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['glyph_rescale'] ?? null) === false) {
            return $next($context->withStage('glyph_rescale', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('glyph_rescale', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('glyph_rescale', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('glyph_rescale', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $newWidth = 0;
        $newHeight = 0;
        $applied = false;
        $estimatedCapHeight = 0.0;
        $scaleFactor = 1.0;

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            $estimatedCapHeight = $this->estimateCapHeight($image, $width, $height);

            if ($estimatedCapHeight <= 0.0) {
                return $next($context->withStage('glyph_rescale', ['applied' => false, 'reason' => 'no_text_bands']));
            }

            if ($estimatedCapHeight >= $this->minOptimalCapPx && $estimatedCapHeight <= $this->maxOptimalCapPx) {
                return $next($context->withStage('glyph_rescale', [
                    'applied' => false,
                    'reason' => 'already_optimal',
                    'estimated_cap_height_px' => round($estimatedCapHeight, 2),
                ]));
            }

            $rawScale = $this->targetCapHeightPx / $estimatedCapHeight;
            $scaleFactor = max($this->minScaleFactor, min($this->maxScaleFactor, $rawScale));

            // Guard against exceeding configured megapixel ceiling.
            $maxMp = $this->maxMegapixels($context);
            $maxPixels = $maxMp * 1_000_000.0;
            $projectedPixels = ($width * $scaleFactor) * ($height * $scaleFactor);
            if ($projectedPixels > $maxPixels && $projectedPixels > 0.0) {
                $scaleFactor = min($scaleFactor, sqrt($maxPixels / ($width * $height)));
            }

            if (abs($scaleFactor - 1.0) < 0.08) {
                return $next($context->withStage('glyph_rescale', [
                    'applied' => false,
                    'reason' => 'scale_negligible',
                    'estimated_cap_height_px' => round($estimatedCapHeight, 2),
                ]));
            }

            $newWidth = max(16, (int) round($width * $scaleFactor));
            $newHeight = max(16, (int) round($height * $scaleFactor));
            $resized = imagecreatetruecolor($newWidth, $newHeight);
            if (! $resized instanceof \GdImage) {
                return $next($context->withStage('glyph_rescale', ['applied' => false, 'reason' => 'alloc_failed']));
            }

            try {
                $white = imagecolorallocate($resized, 255, 255, 255);
                if (is_int($white)) {
                    imagefilledrectangle($resized, 0, 0, $newWidth, $newHeight, $white);
                }
                imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                $applied = $this->saveImage($resized, $context->imagePath, $context->mimeType);
            } finally {
                unset($resized);
            }
        } finally {
            unset($image);
        }

        $updatedContext = $applied
            ? $context->withImagePath($context->imagePath, $newWidth, $newHeight)
            : $context;

        return $next($updatedContext->withStage('glyph_rescale', [
            'applied' => $applied,
            'estimated_cap_height_px' => round($estimatedCapHeight, 2),
            'scale_factor' => round($scaleFactor, 4),
            'width_px' => $applied ? $newWidth : $context->widthPx,
            'height_px' => $applied ? $newHeight : $context->heightPx,
        ]));
    }

    private function estimateCapHeight(\GdImage $image, int $width, int $height): float
    {
        if ($width < 24 || $height < 24) {
            return 0.0;
        }

        $sampleStepX = max(1, (int) floor($width / 500));
        $sampleCols = max(1, (int) ceil($width / $sampleStepX));

        $lumaSum = 0.0;
        $sampleCount = 0;
        $sampleStepY = max(1, (int) floor($height / 300));

        for ($y = 0; $y < $height; $y += $sampleStepY) {
            for ($x = 0; $x < $width; $x += $sampleStepX) {
                $rgb = imagecolorat($image, $x, $y);
                if (! is_int($rgb)) {
                    continue;
                }
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $lumaSum += (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                $sampleCount++;
            }
        }

        if ($sampleCount === 0) {
            return 0.0;
        }

        $mean = $lumaSum / $sampleCount;
        $threshold = max(40.0, min(210.0, $mean - 30.0));
        $minRowInk = max(2, (int) round($sampleCols * 0.008));
        $maxBandHeight = max(10, (int) round($height * 0.20));

        $bandHeights = [];
        $inBand = false;
        $bandStart = 0;

        for ($y = 0; $y < $height; $y++) {
            $inkCols = 0;
            for ($x = 0; $x < $width; $x += $sampleStepX) {
                $rgb = imagecolorat($image, $x, $y);
                if (! is_int($rgb)) {
                    continue;
                }
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $luma = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                if ($luma < $threshold) {
                    $inkCols++;
                }
            }

            $isTextRow = $inkCols >= $minRowInk;
            if ($isTextRow && ! $inBand) {
                $inBand = true;
                $bandStart = $y;
            } elseif (! $isTextRow && $inBand) {
                $bandH = $y - $bandStart;
                if ($bandH >= 4 && $bandH <= $maxBandHeight) {
                    $bandHeights[] = (float) $bandH;
                }
                $inBand = false;
            }
        }

        if ($inBand) {
            $bandH = $height - $bandStart;
            if ($bandH >= 4 && $bandH <= $maxBandHeight) {
                $bandHeights[] = (float) $bandH;
            }
        }

        if ($bandHeights === []) {
            return 0.0;
        }

        sort($bandHeights);
        $count = count($bandHeights);
        $mid = intdiv($count, 2);
        $medianBand = $count % 2 === 1
            ? $bandHeights[$mid]
            : ($bandHeights[$mid - 1] + $bandHeights[$mid]) / 2.0;

        // Ascender + descender line band averages ~1.28x cap-height.
        return $medianBand * 0.78;
    }

    private function maxMegapixels(PageImageContext $context): int
    {
        $override = $context->overrides['max_megapixels'] ?? null;
        if (is_int($override) || is_numeric($override)) {
            return max(1, (int) $override);
        }

        if (function_exists('config')) {
            $cfg = config('ocr.limits.max_image_megapixels', 50);

            return is_int($cfg) || is_numeric($cfg) ? max(1, (int) $cfg) : 50;
        }

        return 50;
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
