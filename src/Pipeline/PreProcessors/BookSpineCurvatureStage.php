<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Estimates vertical baseline curvature across column bands and applies gentle
 * row-shift flattening for bound book scans.
 *
 * @api
 */
final class BookSpineCurvatureStage implements PreProcessStage
{
    private const int MAX_PIXELS = 50_000_000;

    public function __construct(
        private readonly int $columnBands = 16,
        private readonly float $maxShiftRatio = 0.08,
        private readonly float $darkThreshold = 155.0,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['book_spine_curvature'] ?? null) === false) {
            return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('book_spine_curvature', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $info = @getimagesize($context->imagePath);
        if (is_array($info) && $info[0] > 0 && $info[1] > 0 && ($info[0] * $info[1]) > self::MAX_PIXELS) {
            return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $applied = false;
        $maxShiftPx = 0.0;
        $bandCount = 0;

        try {
            $width = imagesx($src);
            $height = imagesy($src);

            if (($width * $height) > self::MAX_PIXELS) {
                return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
            }

            if ($width < 80 || $height < 80) {
                return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'too_small']));
            }

            imagepalettetotruecolor($src);

            $bandCount = max(4, min(32, $this->columnBands));
            $shifts = $this->estimateBandShifts($src, $width, $height, $bandCount);

            if ($shifts === null) {
                return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'insufficient_ink']));
            }

            foreach ($shifts as $shift) {
                $abs = abs($shift);
                if ($abs > $maxShiftPx) {
                    $maxShiftPx = $abs;
                }
            }

            if ($maxShiftPx < 2.0) {
                return $next($context->withStage('book_spine_curvature', [
                    'applied' => false,
                    'max_shift_px' => round($maxShiftPx, 2),
                ]));
            }

            $dst = imagecreatetruecolor($width, $height);
            if (! $dst instanceof \GdImage) {
                return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'canvas_failed']));
            }

            try {
                $white = imagecolorallocate($dst, 255, 255, 255);
                if (is_int($white)) {
                    imagefilledrectangle($dst, 0, 0, $width - 1, $height - 1, $white);
                }

                $bandWidth = $width / $bandCount;
                for ($x = 0; $x < $width; $x++) {
                    $shift = $this->interpolateShift($shifts, ($x + 0.5) / $bandWidth - 0.5);
                    $dy = (int) round(-$shift);
                    imagecopy($dst, $src, $x, $dy, $x, 0, 1, $height);
                }

                $this->saveImage($dst, $context->imagePath, $context->mimeType);
                $applied = true;
            } finally {
                unset($dst);
            }
        } finally {
            unset($src);
        }

        return $next($context->withStage('book_spine_curvature', [
            'applied' => $applied,
            'column_bands' => $bandCount,
            'max_shift_px' => round($maxShiftPx, 2),
        ]));
    }

    /**
     * Estimate smoothed vertical ink-baseline offsets per horizontal column band.
     *
     * @return list<float>|null
     */
    private function estimateBandShifts(\GdImage $image, int $width, int $height, int $bandCount): ?array
    {
        $stepY = max(1, (int) floor($height / 240));
        $stepX = max(1, (int) floor(($width / $bandCount) / 12));
        $bandWidth = $width / $bandCount;

        /** @var list<float|null> $baselines */
        $baselines = [];
        $validValues = [];

        for ($band = 0; $band < $bandCount; $band++) {
            $xStart = max(0, (int) floor($band * $bandWidth));
            $xEnd = min($width - 1, (int) floor(($band + 1) * $bandWidth) - 1);
            $weightedY = 0.0;
            $inkCount = 0;

            for ($y = 0; $y < $height; $y += $stepY) {
                for ($x = $xStart; $x <= $xEnd; $x += $stepX) {
                    $rgb = imagecolorat($image, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }
                    $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                    if ($luma < $this->darkThreshold) {
                        $weightedY += $y;
                        $inkCount++;
                    }
                }
            }

            if ($inkCount < 5) {
                $baselines[] = null;

                continue;
            }

            $meanY = $weightedY / $inkCount;
            $baselines[] = $meanY;
            $validValues[] = $meanY;
        }

        if (count($validValues) < max(3, intdiv($bandCount, 3))) {
            return null;
        }

        sort($validValues);
        $mid = intdiv(count($validValues), 2);
        $referenceY = count($validValues) % 2 === 1
            ? $validValues[$mid]
            : ($validValues[$mid - 1] + $validValues[$mid]) / 2.0;

        $maxShiftPx = max(2.0, $height * max(0.01, min(0.20, $this->maxShiftRatio)));
        /** @var list<float> $rawShifts */
        $rawShifts = [];
        foreach ($baselines as $baseline) {
            if ($baseline === null) {
                $rawShifts[] = 0.0;
            } else {
                $rawShifts[] = max(-$maxShiftPx, min($maxShiftPx, $baseline - $referenceY));
            }
        }

        // Smooth with a 3-tap kernel [0.25, 0.5, 0.25] to avoid jagged column steps.
        /** @var list<float> $smoothed */
        $smoothed = [];
        for ($i = 0; $i < $bandCount; $i++) {
            $left = $rawShifts[max(0, $i - 1)];
            $center = $rawShifts[$i];
            $right = $rawShifts[min($bandCount - 1, $i + 1)];
            $smoothed[] = ($left * 0.25) + ($center * 0.5) + ($right * 0.25);
        }

        return $smoothed;
    }

    /**
     * @param  list<float>  $shifts
     */
    private function interpolateShift(array $shifts, float $position): float
    {
        $maxIndex = count($shifts) - 1;
        if ($maxIndex <= 0) {
            return $shifts[0] ?? 0.0;
        }

        $clamped = max(0.0, min((float) $maxIndex, $position));
        $lo = (int) floor($clamped);
        $hi = min($maxIndex, $lo + 1);
        $fraction = $clamped - $lo;

        return ($shifts[$lo] * (1.0 - $fraction)) + ($shifts[$hi] * $fraction);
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
