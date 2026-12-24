<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Automatically trims empty outer whitespace margins while retaining a small safety pad.
 *
 * @api
 */
final class MarginTrimStage implements PreProcessStage
{
    public function __construct(
        private readonly int $paddingPx = 12,
        private readonly float $minTrimRatio = 0.02,
        private readonly float $deltaThreshold = 28.0,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['margin_trim'] ?? null) === false) {
            return $next($context->withStage('margin_trim', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('margin_trim', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('margin_trim', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('margin_trim', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $applied = false;
        $newWidth = 0;
        $newHeight = 0;

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            if ($width < 24 || $height < 24) {
                return $next($context->withStage('margin_trim', ['applied' => false, 'reason' => 'too_small']));
            }

            $bgLuma = $this->estimateBorderLuminance($image, $width, $height);
            $stepX = max(1, (int) floor($width / 600));
            $stepY = max(1, (int) floor($height / 600));

            $top = $height;
            $bottom = -1;
            $left = $width;
            $right = -1;

            for ($y = 0; $y < $height; $y += $stepY) {
                $rowHits = 0;
                $rowMinX = $width;
                $rowMaxX = -1;
                for ($x = 0; $x < $width; $x += $stepX) {
                    $rgb = imagecolorat($image, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }
                    $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                    if (abs($bgLuma - $luma) >= $this->deltaThreshold) {
                        $rowHits++;
                        if ($x < $rowMinX) {
                            $rowMinX = $x;
                        }
                        if ($x > $rowMaxX) {
                            $rowMaxX = $x;
                        }
                    }
                }

                if ($rowHits >= 2) {
                    if ($y < $top) {
                        $top = $y;
                    }
                    if ($y > $bottom) {
                        $bottom = $y;
                    }
                    if ($rowMinX < $left) {
                        $left = $rowMinX;
                    }
                    if ($rowMaxX > $right) {
                        $right = $rowMaxX;
                    }
                }
            }

            if ($bottom < $top || $right < $left) {
                return $next($context->withStage('margin_trim', ['applied' => false, 'reason' => 'blank_page']));
            }

            $pad = max(0, $this->paddingPx);
            $cropX = max(0, $left - $pad);
            $cropY = max(0, $top - $pad);
            $cropRight = min($width - 1, $right + $pad);
            $cropBottom = min($height - 1, $bottom + $pad);
            $cropW = max(1, $cropRight - $cropX + 1);
            $cropH = max(1, $cropBottom - $cropY + 1);

            $savedW = ($width - $cropW) / $width;
            $savedH = ($height - $cropH) / $height;
            if ($savedW < $this->minTrimRatio && $savedH < $this->minTrimRatio) {
                return $next($context->withStage('margin_trim', ['applied' => false, 'reason' => 'below_threshold']));
            }

            $cropped = imagecrop($image, [
                'x' => $cropX,
                'y' => $cropY,
                'width' => $cropW,
                'height' => $cropH,
            ]);

            if (! $cropped instanceof \GdImage) {
                return $next($context->withStage('margin_trim', ['applied' => false, 'reason' => 'crop_failed']));
            }

            try {
                $newWidth = imagesx($cropped);
                $newHeight = imagesy($cropped);
                $applied = $this->saveImage($cropped, $context->imagePath, $context->mimeType);
            } finally {
                unset($cropped);
            }
        } finally {
            unset($image);
        }

        $updatedContext = $applied
            ? $context->withImagePath($context->imagePath, $newWidth, $newHeight)
            : $context;

        return $next($updatedContext->withStage('margin_trim', [
            'applied' => $applied,
            'width_px' => $applied ? $newWidth : $context->widthPx,
            'height_px' => $applied ? $newHeight : $context->heightPx,
        ]));
    }

    private function estimateBorderLuminance(\GdImage $image, int $width, int $height): float
    {
        $samples = [];
        $stepX = max(1, (int) floor($width / 64));
        $stepY = max(1, (int) floor($height / 64));

        for ($x = 0; $x < $width; $x += $stepX) {
            foreach ([0, $height - 1] as $y) {
                $rgb = imagecolorat($image, $x, $y);
                if (is_int($rgb)) {
                    $samples[] = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                }
            }
        }
        for ($y = 0; $y < $height; $y += $stepY) {
            foreach ([0, $width - 1] as $x) {
                $rgb = imagecolorat($image, $x, $y);
                if (is_int($rgb)) {
                    $samples[] = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                }
            }
        }

        if ($samples === []) {
            return 255.0;
        }

        sort($samples);

        return $samples[intdiv(count($samples), 2)];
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
