<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Estimates and corrects small page skew (-15..+15 deg) via horizontal projection variance.
 *
 * @api
 */
final class DeskewStage implements PreProcessStage
{
    public function __construct(
        private readonly float $maxAngleDegrees = 15.0,
        private readonly float $minCorrectionDegrees = 0.4,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['deskew'] ?? true) === false) {
            return $next($context->withStage('deskew', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('deskew', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('deskew', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('deskew', ['applied' => false, 'reason' => 'decode_failed']));
        }

        try {
            $override = $context->overrides['deskew_angle'] ?? null;
            $angle = is_int($override) || is_float($override) || is_numeric($override)
                ? max(-$this->maxAngleDegrees, min($this->maxAngleDegrees, (float) $override))
                : $this->estimateSkewAngle($src);

            if (abs($angle) < $this->minCorrectionDegrees) {
                return $next($context->withStage('deskew', [
                    'applied' => false,
                    'estimated_skew_degrees' => round($angle, 2),
                ]));
            }

            $white = imagecolorallocate($src, 255, 255, 255);
            // Positive detected skew rotates opposite direction to level text baselines.
            $rotated = imagerotate($src, -$angle, is_int($white) ? $white : 0);

            if (! $rotated instanceof \GdImage) {
                return $next($context->withStage('deskew', ['applied' => false, 'reason' => 'rotate_failed']));
            }

            $newWidth = imagesx($rotated);
            $newHeight = imagesy($rotated);
            $this->saveImage($rotated, $context->imagePath, $context->mimeType);
            unset($rotated);
        } finally {
            unset($src);
        }

        return $next(
            $context
                ->withImagePath($context->imagePath, $newWidth, $newHeight)
                ->withStage('deskew', [
                    'applied' => true,
                    'estimated_skew_degrees' => round($angle, 2),
                ]),
        );
    }

    /**
     * Estimate document skew angle in degrees using coarse-to-fine horizontal projection variance.
     */
    public function estimateSkewAngle(\GdImage $source): float
    {
        $srcW = imagesx($source);
        $srcH = imagesy($source);

        if ($srcW < 32 || $srcH < 32) {
            return 0.0;
        }

        $targetW = min(320, $srcW);
        $scale = $targetW / $srcW;
        $targetH = max(32, (int) round($srcH * $scale));

        $thumb = imagecreatetruecolor($targetW, $targetH);
        if (! $thumb instanceof \GdImage) {
            return 0.0;
        }

        try {
            imagecopyresampled($thumb, $source, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);

            $inkPoints = $this->extractInkPoints($thumb, $targetW, $targetH);
            if (count($inkPoints) < 20) {
                return 0.0;
            }

            $bestAngle = 0.0;
            $bestScore = -1.0;

            // Coarse search (-15..+15 in 1-degree steps).
            for ($deg = -$this->maxAngleDegrees; $deg <= $this->maxAngleDegrees; $deg += 1.0) {
                $score = $this->projectionVariance($inkPoints, $deg, $targetH);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestAngle = $deg;
                }
            }

            // Fine search (+/-1 degree around coarse peak in 0.25-degree steps).
            $coarsePeak = $bestAngle;
            for ($deg = $coarsePeak - 1.0; $deg <= $coarsePeak + 1.0; $deg += 0.25) {
                $score = $this->projectionVariance($inkPoints, $deg, $targetH);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestAngle = $deg;
                }
            }

            return $bestAngle;
        } finally {
            unset($thumb);
        }
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function extractInkPoints(\GdImage $thumb, int $width, int $height): array
    {
        $luminanceSum = 0;
        $pixelCount = 0;

        for ($y = 0; $y < $height; $y += 2) {
            for ($x = 0; $x < $width; $x += 2) {
                $rgb = imagecolorat($thumb, $x, $y);
                if (! is_int($rgb)) {
                    continue;
                }
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $luminanceSum += (int) round((0.299 * $r) + (0.587 * $g) + (0.114 * $b));
                $pixelCount++;
            }
        }

        if ($pixelCount === 0) {
            return [];
        }

        $mean = $luminanceSum / $pixelCount;
        $threshold = max(40.0, min(200.0, $mean - 30.0));
        $points = [];
        $halfW = (int) ($width / 2);
        $halfH = (int) ($height / 2);

        for ($y = 0; $y < $height; $y += 2) {
            for ($x = 0; $x < $width; $x += 2) {
                $rgb = imagecolorat($thumb, $x, $y);
                if (! is_int($rgb)) {
                    continue;
                }
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $luma = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                if ($luma < $threshold) {
                    $points[] = [$x - $halfW, $y - $halfH];
                }
            }
        }

        return $points;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $points
     */
    private function projectionVariance(array $points, float $angleDeg, int $height): float
    {
        $rad = deg2rad($angleDeg);
        $sin = sin($rad);
        $cos = cos($rad);
        $offset = $height;

        /** @var array<int, int> $bins */
        $bins = [];
        foreach ($points as [$x, $y]) {
            $rotY = (int) round((-$x * $sin) + ($y * $cos)) + $offset;
            $bins[$rotY] = ($bins[$rotY] ?? 0) + 1;
        }

        $score = 0.0;
        foreach ($bins as $count) {
            $score += $count * $count;
        }

        return $score;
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
