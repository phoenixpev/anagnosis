<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Crops a bright document captured over a dark background to its convex-hull envelope
 * and exposes normalized hull vertices in stage metadata.
 *
 * @api
 */
final class IrregularContourCropStage implements PreProcessStage
{
    private const int MAX_PIXELS = 50_000_000;

    public function __construct(
        private readonly float $darkBorderThreshold = 140.0,
        private readonly float $paddingRatio = 0.01,
        private readonly float $minTrimRatio = 0.05,
        private readonly float $minRemainingAreaRatio = 0.15,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['irregular_contour_crop'] ?? null) === false) {
            return $next($context->withStage('irregular_contour_crop', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('irregular_contour_crop', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $info = @getimagesize($context->imagePath);
        if (is_array($info) && $info[0] > 0 && $info[1] > 0 && ($info[0] * $info[1]) > self::MAX_PIXELS) {
            return $next($context->withStage('irregular_contour_crop', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('irregular_contour_crop', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('irregular_contour_crop', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $newWidth = $context->widthPx;
        $newHeight = $context->heightPx;
        $contourPoints = [];
        $cropBbox = null;

        try {
            $width = imagesx($src);
            $height = imagesy($src);
            if (($width * $height) > self::MAX_PIXELS) {
                return $next($context->withStage('irregular_contour_crop', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
            }

            if ($width < 32 || $height < 32) {
                return $next($context->withStage('irregular_contour_crop', ['applied' => false, 'reason' => 'too_small']));
            }

            $detection = $this->detectBrightContour($src, $width, $height);
            if ($detection === null) {
                return $next($context->withStage('irregular_contour_crop', ['applied' => false, 'reason' => 'no_dark_background']));
            }

            $cropBbox = $detection['bbox'];
            $contourPoints = $detection['hull'];
            $area = $cropBbox->area();

            if ($area < $this->minRemainingAreaRatio || (1.0 - $area) < $this->minTrimRatio) {
                return $next($context->withStage('irregular_contour_crop', [
                    'applied' => false,
                    'crop_bbox' => $cropBbox->toArray(),
                    'contour_points' => $contourPoints,
                ]));
            }

            $px = $cropBbox->toPixels($width, $height);
            $cropW = max(1, min($width - $px['x'], $px['w']));
            $cropH = max(1, min($height - $px['y'], $px['h']));

            $dst = imagecreatetruecolor($cropW, $cropH);
            if (! $dst instanceof \GdImage) {
                return $next($context->withStage('irregular_contour_crop', ['applied' => false, 'reason' => 'canvas_failed']));
            }

            try {
                imagecopy($dst, $src, 0, 0, $px['x'], $px['y'], $cropW, $cropH);
                $this->saveImage($dst, $context->imagePath, $context->mimeType);
                $newWidth = $cropW;
                $newHeight = $cropH;
            } finally {
                unset($dst);
            }
        } finally {
            unset($src);
        }

        $nextContext = $context->withImagePath($context->imagePath, $newWidth, $newHeight);

        return $next($nextContext->withStage('irregular_contour_crop', [
            'applied' => true,
            'crop_bbox' => $cropBbox->toArray(),
            'contour_points' => $contourPoints,
        ]));
    }

    /**
     * @return array{bbox: BoundingBox, hull: list<array{x: float, y: float}>}|null
     */
    private function detectBrightContour(\GdImage $src, int $width, int $height): ?array
    {
        if ($width < 1 || $height < 1) {
            return null;
        }

        $scale = min(1.0, 240 / max($width, $height));
        $gridW = max(1, (int) round($width * $scale));
        $gridH = max(1, (int) round($height * $scale));

        $thumb = imagecreatetruecolor($gridW, $gridH);
        if (! $thumb instanceof \GdImage) {
            return null;
        }

        try {
            imagecopyresampled($thumb, $src, 0, 0, 0, 0, $gridW, $gridH, $width, $height);

            $borderLumas = [];
            for ($x = 0; $x < $gridW; $x++) {
                $borderLumas[] = $this->pixelLuma($thumb, $x, 0);
                $borderLumas[] = $this->pixelLuma($thumb, $x, $gridH - 1);
            }
            for ($y = 1; $y < $gridH - 1; $y++) {
                $borderLumas[] = $this->pixelLuma($thumb, 0, $y);
                $borderLumas[] = $this->pixelLuma($thumb, $gridW - 1, $y);
            }

            $borderMean = array_sum($borderLumas) / count($borderLumas);
            if ($borderMean >= $this->darkBorderThreshold) {
                return null;
            }

            $brightThreshold = max($borderMean + 35.0, min(220.0, $borderMean + 55.0));
            /** @var list<array{0: int, 1: int}> $points */
            $points = [];
            $minX = $gridW;
            $maxX = -1;
            $minY = $gridH;
            $maxY = -1;

            for ($y = 0; $y < $gridH; $y++) {
                $rowMinX = -1;
                $rowMaxX = -1;
                for ($x = 0; $x < $gridW; $x++) {
                    if ($this->pixelLuma($thumb, $x, $y) >= $brightThreshold) {
                        if ($rowMinX === -1) {
                            $rowMinX = $x;
                        }
                        $rowMaxX = $x;
                    }
                }
                if ($rowMinX !== -1) {
                    $points[] = [$rowMinX, $y];
                    if ($rowMaxX !== $rowMinX) {
                        $points[] = [$rowMaxX, $y];
                    }
                    if ($rowMinX < $minX) {
                        $minX = $rowMinX;
                    }
                    if ($rowMaxX > $maxX) {
                        $maxX = $rowMaxX;
                    }
                    if ($y < $minY) {
                        $minY = $y;
                    }
                    if ($y > $maxY) {
                        $maxY = $y;
                    }
                }
            }
        } finally {
            unset($thumb);
        }

        if ($points === [] || $maxX < $minX || $maxY < $minY) {
            return null;
        }

        $hullPoints = $this->convexHull($points);
        $normalizedHull = array_map(
            static fn (array $pt): array => [
                'x' => round($pt[0] / max(1, $gridW - 1), 6),
                'y' => round($pt[1] / max(1, $gridH - 1), 6),
            ],
            $hullPoints,
        );

        $padX = $this->paddingRatio;
        $padY = $this->paddingRatio;
        $rawBox = BoundingBox::fromPixels(
            (float) $minX,
            (float) $minY,
            (float) ($maxX - $minX + 1),
            (float) ($maxY - $minY + 1),
            $gridW,
            $gridH,
        );
        $padded = (new BoundingBox(
            $rawBox->x - $padX,
            $rawBox->y - $padY,
            $rawBox->w + ($padX * 2.0),
            $rawBox->h + ($padY * 2.0),
        ))->clamp();

        return [
            'bbox' => $padded,
            'hull' => $normalizedHull,
        ];
    }

    /**
     * Andrew's monotone chain convex hull.
     *
     * @param  list<array{0: int, 1: int}>  $points
     * @return list<array{0: int, 1: int}>
     */
    private function convexHull(array $points): array
    {
        $count = count($points);
        if ($count <= 2) {
            return $points;
        }

        usort($points, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

        /** @var list<array{0: int, 1: int}> $lower */
        $lower = [];
        foreach ($points as $p) {
            while (count($lower) >= 2 && $this->cross($lower[count($lower) - 2], $lower[count($lower) - 1], $p) <= 0) {
                array_pop($lower);
            }
            $lower[] = $p;
        }

        /** @var list<array{0: int, 1: int}> $upper */
        $upper = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $p = $points[$i];
            while (count($upper) >= 2 && $this->cross($upper[count($upper) - 2], $upper[count($upper) - 1], $p) <= 0) {
                array_pop($upper);
            }
            $upper[] = $p;
        }

        array_pop($lower);
        array_pop($upper);

        return [...$lower, ...$upper];
    }

    /**
     * @param  array{0: int, 1: int}  $o
     * @param  array{0: int, 1: int}  $a
     * @param  array{0: int, 1: int}  $b
     */
    private function cross(array $o, array $a, array $b): int
    {
        return (($a[0] - $o[0]) * ($b[1] - $o[1])) - (($a[1] - $o[1]) * ($b[0] - $o[0]));
    }

    private function pixelLuma(\GdImage $image, int $x, int $y): float
    {
        $rgb = imagecolorat($image, $x, $y);
        if (! is_int($rgb)) {
            return 255.0;
        }

        return (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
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
