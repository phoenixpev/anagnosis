<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Separates black, blue, and red ink channels into quantitative coverage ratios,
 * optional per-channel PNG masks (written beside the scratch image), and optional
 * in-place single-channel filtering.
 *
 * @api
 */
final class InkColorSeparationStage implements PreProcessStage
{
    public function __construct(
        private readonly float $inkLuminanceThreshold = 210.0,
        private readonly float $colorSaturationThreshold = 0.25,
        private readonly int $maxPixels = 6_000_000,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['ink_color_separation'] ?? null) === false) {
            return $next($context->withStage('ink_color_separation', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('ink_color_separation', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $info = @getimagesize($context->imagePath);
        if (is_array($info) && $info[0] > 0 && $info[1] > 0 && ($info[0] * $info[1]) > $this->maxPixels) {
            return $next($context->withStage('ink_color_separation', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('ink_color_separation', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('ink_color_separation', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $writeMasks = ($context->overrides['write_ink_masks'] ?? false) === true;
        $keepChannel = $context->overrides['keep_ink_channel'] ?? null;
        $keepValid = in_array($keepChannel, ['black', 'blue', 'red'], true) ? $keepChannel : null;

        $blackCount = 0;
        $blueCount = 0;
        $redCount = 0;
        $otherCount = 0;
        $maskPaths = [];

        try {
            $width = imagesx($src);
            $height = imagesy($src);

            if (($width * $height) > $this->maxPixels) {
                return $next($context->withStage('ink_color_separation', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
            }

            imagepalettetotruecolor($src);

            $blackMask = null;
            $blueMask = null;
            $redMask = null;

            if ($writeMasks) {
                $blackMask = $this->createWhiteCanvas($width, $height);
                $blueMask = $this->createWhiteCanvas($width, $height);
                $redMask = $this->createWhiteCanvas($width, $height);
            }

            $white = imagecolorallocate($src, 255, 255, 255);
            $whiteColor = is_int($white) ? $white : 0xFFFFFF;
            $inkMaskColor = 0x000000;

            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $rgb = imagecolorat($src, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }

                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;
                    $luma = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);

                    if ($luma >= $this->inkLuminanceThreshold) {
                        continue;
                    }

                    $channel = $this->classifyInk($r, $g, $b);
                    match ($channel) {
                        'black' => $blackCount++,
                        'blue' => $blueCount++,
                        'red' => $redCount++,
                        default => $otherCount++,
                    };

                    if ($blackMask instanceof \GdImage && $channel === 'black') {
                        imagesetpixel($blackMask, $x, $y, $inkMaskColor);
                    } elseif ($blueMask instanceof \GdImage && $channel === 'blue') {
                        imagesetpixel($blueMask, $x, $y, $inkMaskColor);
                    } elseif ($redMask instanceof \GdImage && $channel === 'red') {
                        imagesetpixel($redMask, $x, $y, $inkMaskColor);
                    }

                    if ($keepValid !== null && $channel !== $keepValid) {
                        imagesetpixel($src, $x, $y, $whiteColor);
                    }
                }
            }

            if ($keepValid !== null) {
                $this->saveImage($src, $context->imagePath, $context->mimeType);
            }

            if ($writeMasks) {
                $dir = dirname($context->imagePath);
                $stem = pathinfo($context->imagePath, PATHINFO_FILENAME);

                $channels = [
                    'black' => $blackMask,
                    'blue' => $blueMask,
                    'red' => $redMask,
                ];

                foreach ($channels as $name => $canvas) {
                    if ($canvas instanceof \GdImage) {
                        $maskPath = $dir.DIRECTORY_SEPARATOR.$stem."_ink_{$name}.png";
                        if (@imagepng($canvas, $maskPath, 6)) {
                            $maskPaths[$name] = $maskPath;
                        }
                    }
                }
            }

            unset($blackMask, $blueMask, $redMask);
        } finally {
            unset($src);
        }

        $totalInk = $blackCount + $blueCount + $redCount + $otherCount;
        $denom = max(1, $totalInk);

        $dominant = 'none';
        if ($totalInk > 0) {
            $counts = [
                'black' => $blackCount,
                'blue' => $blueCount,
                'red' => $redCount,
                'other' => $otherCount,
            ];
            arsort($counts);
            $dominant = array_key_first($counts);
        }

        return $next($context->withStage('ink_color_separation', [
            'applied' => true,
            'total_ink_pixels' => $totalInk,
            'black_ratio' => round($blackCount / $denom, 4),
            'blue_ratio' => round($blueCount / $denom, 4),
            'red_ratio' => round($redCount / $denom, 4),
            'other_color_ratio' => round($otherCount / $denom, 4),
            'dominant_ink' => $dominant,
            'kept_channel' => $keepValid,
            'mask_paths' => $maskPaths,
        ]));
    }

    /**
     * @return 'black'|'blue'|'red'|'other'
     */
    private function classifyInk(int $r, int $g, int $b): string
    {
        $rf = $r / 255.0;
        $gf = $g / 255.0;
        $bf = $b / 255.0;

        $max = max($rf, $gf, $bf);
        $min = min($rf, $gf, $bf);
        $delta = $max - $min;
        $sat = $max > 0.00001 ? ($delta / $max) : 0.0;

        if ($sat < $this->colorSaturationThreshold || $max < 0.16) {
            return 'black';
        }

        $hue = 0.0;
        if ($delta > 0.00001) {
            if ($max === $rf) {
                $hue = 60.0 * fmod((($gf - $bf) / $delta) + 6.0, 6.0);
            } elseif ($max === $gf) {
                $hue = 60.0 * ((($bf - $rf) / $delta) + 2.0);
            } else {
                $hue = 60.0 * ((($rf - $gf) / $delta) + 4.0);
            }
        }

        if ($hue <= 28.0 || $hue >= 332.0) {
            return 'red';
        }

        if ($hue >= 190.0 && $hue <= 265.0) {
            return 'blue';
        }

        return 'other';
    }

    private function createWhiteCanvas(int $width, int $height): ?\GdImage
    {
        if ($width < 1 || $height < 1) {
            return null;
        }

        $canvas = imagecreatetruecolor($width, $height);
        if (! $canvas instanceof \GdImage) {
            return null;
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        if (is_int($white)) {
            imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, $white);
        }

        return $canvas;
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
