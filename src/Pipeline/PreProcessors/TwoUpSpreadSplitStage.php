<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Detects a dark central spine gutter on two-up book/spread scans, exposes normalized
 * left/right page metadata, and optionally crops to one side when requested.
 *
 * @api
 */
final class TwoUpSpreadSplitStage implements PreProcessStage
{
    private const int MAX_PIXELS = 50_000_000;

    public function __construct(
        private readonly float $centerSearchMin = 0.40,
        private readonly float $centerSearchMax = 0.60,
        private readonly float $gutterContrastThreshold = 25.0,
        private readonly float $minSpreadAspectRatio = 1.05,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['two_up_spread_split'] ?? null) === false) {
            return $next($context->withStage('two_up_spread_split', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('two_up_spread_split', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $info = @getimagesize($context->imagePath);
        if (is_array($info) && $info[0] > 0 && $info[1] > 0 && ($info[0] * $info[1]) > self::MAX_PIXELS) {
            return $next($context->withStage('two_up_spread_split', ['split_detected' => false, 'reason' => 'exceeds_pixel_budget']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('two_up_spread_split', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('two_up_spread_split', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $newWidth = $context->widthPx;
        $newHeight = $context->heightPx;
        $cropped = false;

        try {
            $width = imagesx($src);
            $height = imagesy($src);
            $force = ($context->overrides['two_up_force'] ?? false) === true;

            if (($width * $height) > self::MAX_PIXELS) {
                return $next($context->withStage('two_up_spread_split', ['split_detected' => false, 'reason' => 'exceeds_pixel_budget']));
            }

            if ($width < 60 || $height < 40) {
                return $next($context->withStage('two_up_spread_split', ['split_detected' => false, 'reason' => 'too_small']));
            }

            if (! $force && ($width / $height) < $this->minSpreadAspectRatio) {
                return $next($context->withStage('two_up_spread_split', ['split_detected' => false, 'reason' => 'not_landscape_spread']));
            }

            imagepalettetotruecolor($src);

            $gutter = $this->detectGutterColumn($src, $width, $height);
            if ($gutter === null) {
                return $next($context->withStage('two_up_spread_split', ['split_detected' => false]));
            }

            $gutterRatio = round($gutter['x'] / $width, 6);
            $leftBox = (new BoundingBox(0.0, 0.0, $gutterRatio, 1.0))->clamp();
            $rightBox = (new BoundingBox($gutterRatio, 0.0, 1.0 - $gutterRatio, 1.0))->clamp();

            $cropSide = $context->overrides['two_up_crop_side'] ?? null;
            if ($cropSide === 'left' || $cropSide === 'right') {
                $targetBox = $cropSide === 'left' ? $leftBox : $rightBox;
                $px = $targetBox->toPixels($width, $height);
                $cropW = max(1, min($width - $px['x'], $px['w']));
                $cropH = max(1, $height);

                $dst = imagecreatetruecolor($cropW, $cropH);
                if ($dst instanceof \GdImage) {
                    try {
                        imagecopy($dst, $src, 0, 0, $px['x'], 0, $cropW, $cropH);
                        $this->saveImage($dst, $context->imagePath, $context->mimeType);
                        $newWidth = $cropW;
                        $newHeight = $cropH;
                        $cropped = true;
                    } finally {
                        unset($dst);
                    }
                }
            }
        } finally {
            unset($src);
        }

        $metadata = [
            'split_detected' => true,
            'gutter_x_px' => $gutter['x'],
            'gutter_x_ratio' => $gutterRatio,
            'gutter_luminance' => round($gutter['luminance'], 2),
            'surround_luminance' => round($gutter['surround_luminance'], 2),
            'left_page_bbox' => $leftBox->toArray(),
            'right_page_bbox' => $rightBox->toArray(),
            'cropped_side' => $cropped ? $cropSide : null,
        ];

        $nextContext = $cropped
            ? $context->withImagePath($context->imagePath, $newWidth, $newHeight)
            : $context;

        return $next($nextContext->withStage('two_up_spread_split', $metadata));
    }

    /**
     * @return array{x: int, luminance: float, surround_luminance: float}|null
     */
    private function detectGutterColumn(\GdImage $image, int $width, int $height): ?array
    {
        $minX = max(1, (int) floor($width * max(0.20, min(0.49, $this->centerSearchMin))));
        $maxX = min($width - 2, (int) ceil($width * max(0.51, min(0.80, $this->centerSearchMax))));
        $stepY = max(1, (int) floor($height / 200));

        /** @var array<int, float> $colLuma */
        $colLuma = [];
        $sampleStartX = max(0, $minX - max(10, (int) floor($width * 0.08)));
        $sampleEndX = min($width - 1, $maxX + max(10, (int) floor($width * 0.08)));

        for ($x = $sampleStartX; $x <= $sampleEndX; $x++) {
            $sum = 0.0;
            $count = 0;
            for ($y = 0; $y < $height; $y += $stepY) {
                $rgb = imagecolorat($image, $x, $y);
                if (! is_int($rgb)) {
                    continue;
                }
                $sum += (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                $count++;
            }
            $colLuma[$x] = $count > 0 ? ($sum / $count) : 255.0;
        }

        $bestX = null;
        $bestLuma = 256.0;
        for ($x = $minX; $x <= $maxX; $x++) {
            $luma = $colLuma[$x] ?? 255.0;
            if ($luma < $bestLuma) {
                $bestLuma = $luma;
                $bestX = $x;
            }
        }

        if ($bestX === null) {
            return null;
        }

        $wingOffset = max(8, (int) floor($width * 0.05));
        $surroundValues = [];
        foreach ($colLuma as $x => $luma) {
            if (abs($x - $bestX) >= $wingOffset) {
                $surroundValues[] = $luma;
            }
        }

        if ($surroundValues === []) {
            return null;
        }

        sort($surroundValues);
        $mid = intdiv(count($surroundValues), 2);
        $surroundMedian = count($surroundValues) % 2 === 1
            ? $surroundValues[$mid]
            : ($surroundValues[$mid - 1] + $surroundValues[$mid]) / 2.0;

        if (($surroundMedian - $bestLuma) < $this->gutterContrastThreshold) {
            return null;
        }

        return [
            'x' => $bestX,
            'luminance' => $bestLuma,
            'surround_luminance' => $surroundMedian,
        ];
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
