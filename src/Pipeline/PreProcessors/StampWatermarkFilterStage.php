<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Suppresses colored rubber stamps and tinted watermarks using an HSV saturation/value
 * filter while keeping dark neutral text ink intact.
 *
 * @api
 */
final class StampWatermarkFilterStage implements PreProcessStage
{
    public function __construct(
        private readonly float $minSaturation = 0.32,
        private readonly float $minValue = 0.28,
        private readonly int $maxPixels = 8_000_000,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['stamp_watermark_filter'] ?? null) === false) {
            return $next($context->withStage('stamp_watermark_filter', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('stamp_watermark_filter', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $info = @getimagesize($context->imagePath);
        if (is_array($info) && $info[0] > 0 && $info[1] > 0 && ($info[0] * $info[1]) > $this->maxPixels) {
            return $next($context->withStage('stamp_watermark_filter', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('stamp_watermark_filter', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('stamp_watermark_filter', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $suppressed = 0;

        try {
            $width = imagesx($src);
            $height = imagesy($src);

            if (($width * $height) > $this->maxPixels) {
                return $next($context->withStage('stamp_watermark_filter', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
            }

            imagepalettetotruecolor($src);
            $white = imagecolorallocate($src, 255, 255, 255);
            $whiteColor = is_int($white) ? $white : 0xFFFFFF;

            $hueRanges = $this->resolveHueRanges($context->overrides['suppress_hues'] ?? null);
            $satThreshold = is_numeric($context->overrides['stamp_min_saturation'] ?? null)
                ? max(0.05, min(1.0, (float) $context->overrides['stamp_min_saturation']))
                : $this->minSaturation;
            $valThreshold = is_numeric($context->overrides['stamp_min_value'] ?? null)
                ? max(0.05, min(1.0, (float) $context->overrides['stamp_min_value']))
                : $this->minValue;

            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $rgb = imagecolorat($src, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }

                    $r = (($rgb >> 16) & 0xFF) / 255.0;
                    $g = (($rgb >> 8) & 0xFF) / 255.0;
                    $b = ($rgb & 0xFF) / 255.0;

                    [$h, $s, $v] = $this->rgbToHsv($r, $g, $b);
                    if ($s < $satThreshold || $v < $valThreshold) {
                        continue;
                    }

                    if ($hueRanges === null || $this->hueInRanges($h, $hueRanges)) {
                        imagesetpixel($src, $x, $y, $whiteColor);
                        $suppressed++;
                    }
                }
            }

            if ($suppressed > 0) {
                $this->saveImage($src, $context->imagePath, $context->mimeType);
            }
        } finally {
            unset($src);
        }

        return $next($context->withStage('stamp_watermark_filter', [
            'applied' => $suppressed > 0,
            'pixels_suppressed' => $suppressed,
        ]));
    }

    /**
     * @return list<array{0: float, 1: float}>|null
     */
    private function resolveHueRanges(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $ranges = [];
        foreach ($raw as $entry) {
            if (is_string($entry)) {
                $named = match (strtolower(trim($entry))) {
                    'red' => [[0.0, 28.0], [332.0, 360.0]],
                    'orange' => [[20.0, 50.0]],
                    'yellow' => [[45.0, 75.0]],
                    'green' => [[75.0, 165.0]],
                    'cyan' => [[165.0, 205.0]],
                    'blue' => [[195.0, 265.0]],
                    'purple', 'magenta' => [[265.0, 332.0]],
                    default => [],
                };
                foreach ($named as $range) {
                    $ranges[] = $range;
                }
            } elseif (is_array($entry) && count($entry) === 2 && is_numeric($entry[0] ?? null) && is_numeric($entry[1] ?? null)) {
                $ranges[] = [(float) $entry[0], (float) $entry[1]];
            }
        }

        return $ranges !== [] ? $ranges : null;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $ranges
     */
    private function hueInRanges(float $hue, array $ranges): bool
    {
        foreach ($ranges as [$min, $max]) {
            if ($hue >= $min && $hue <= $max) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    private function rgbToHsv(float $r, float $g, float $b): array
    {
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $delta = $max - $min;

        $h = 0.0;
        if ($delta > 0.00001) {
            if ($max === $r) {
                $h = 60.0 * fmod((($g - $b) / $delta) + 6.0, 6.0);
            } elseif ($max === $g) {
                $h = 60.0 * ((($b - $r) / $delta) + 2.0);
            } else {
                $h = 60.0 * ((($r - $g) / $delta) + 4.0);
            }
        }

        $s = $max > 0.00001 ? ($delta / $max) : 0.0;

        return [$h, $s, $max];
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
