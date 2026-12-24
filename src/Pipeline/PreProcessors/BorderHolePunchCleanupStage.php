<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Removes dark scanner frame borders and circular binder hole-punches near page edges
 * using iterative flood-fill component geometry checks (recursion-free).
 *
 * @api
 */
final class BorderHolePunchCleanupStage implements PreProcessStage
{
    public function __construct(
        private readonly float $maxBorderRatio = 0.08,
        private readonly float $edgeMarginRatio = 0.12,
        private readonly float $darkThreshold = 85.0,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['border_hole_punch_cleanup'] ?? null) === false) {
            return $next($context->withStage('border_hole_punch_cleanup', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('border_hole_punch_cleanup', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('border_hole_punch_cleanup', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('border_hole_punch_cleanup', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $bordersCleaned = 0;
        $holesRemoved = 0;

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            $white = imagecolorallocate($image, 255, 255, 255);
            $whiteColor = is_int($white) ? $white : 0xFFFFFF;

            $bordersCleaned = $this->cleanDarkBorders($image, $width, $height, $whiteColor);
            $holesRemoved = $this->cleanHolePunches($image, $width, $height, $whiteColor);

            if ($bordersCleaned > 0 || $holesRemoved > 0) {
                $this->saveImage($image, $context->imagePath, $context->mimeType);
            }
        } finally {
            unset($image);
        }

        return $next($context->withStage('border_hole_punch_cleanup', [
            'applied' => true,
            'borders_cleaned' => $bordersCleaned,
            'holes_removed' => $holesRemoved,
        ]));
    }

    private function cleanDarkBorders(\GdImage $image, int $width, int $height, int $whiteColor): int
    {
        $maxX = max(1, (int) floor($width * $this->maxBorderRatio));
        $maxY = max(1, (int) floor($height * $this->maxBorderRatio));
        $stepX = max(1, (int) floor($width / 200));
        $stepY = max(1, (int) floor($height / 200));
        $cleaned = 0;

        // Top edge.
        for ($y = 0; $y < $maxY; $y++) {
            if ($this->rowDarkRatio($image, $y, $width, $stepX) >= 0.70) {
                imageline($image, 0, $y, $width - 1, $y, $whiteColor);
                $cleaned++;
            } else {
                break;
            }
        }

        // Bottom edge.
        for ($y = $height - 1; $y >= $height - $maxY; $y--) {
            if ($this->rowDarkRatio($image, $y, $width, $stepX) >= 0.70) {
                imageline($image, 0, $y, $width - 1, $y, $whiteColor);
                $cleaned++;
            } else {
                break;
            }
        }

        // Left edge.
        for ($x = 0; $x < $maxX; $x++) {
            if ($this->colDarkRatio($image, $x, $height, $stepY) >= 0.70) {
                imageline($image, $x, 0, $x, $height - 1, $whiteColor);
                $cleaned++;
            } else {
                break;
            }
        }

        // Right edge.
        for ($x = $width - 1; $x >= $width - $maxX; $x--) {
            if ($this->colDarkRatio($image, $x, $height, $stepY) >= 0.70) {
                imageline($image, $x, 0, $x, $height - 1, $whiteColor);
                $cleaned++;
            } else {
                break;
            }
        }

        return $cleaned;
    }

    private function cleanHolePunches(\GdImage $image, int $width, int $height, int $whiteColor): int
    {
        if ($width < 60 || $height < 60) {
            return 0;
        }

        $gridW = min(200, $width);
        $scale = $gridW / $width;
        $gridH = max(30, (int) round($height * $scale));

        $thumb = imagecreatetruecolor($gridW, $gridH);
        if (! $thumb instanceof \GdImage) {
            return 0;
        }

        $removed = 0;

        try {
            imagecopyresampled($thumb, $image, 0, 0, 0, 0, $gridW, $gridH, $width, $height);

            $dark = array_fill(0, $gridH, array_fill(0, $gridW, false));
            for ($y = 0; $y < $gridH; $y++) {
                for ($x = 0; $x < $gridW; $x++) {
                    $rgb = imagecolorat($thumb, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }
                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;
                    $dark[$y][$x] = ((0.299 * $r) + (0.587 * $g) + (0.114 * $b)) < $this->darkThreshold;
                }
            }
        } finally {
            unset($thumb);
        }

        $visited = array_fill(0, $gridH, array_fill(0, $gridW, false));
        $minSize = max(3, (int) floor($gridW * 0.015));
        $maxSize = max($minSize + 2, (int) ceil($gridW * 0.095));
        $marginX = max(2, (int) ceil($gridW * $this->edgeMarginRatio));
        $marginY = max(2, (int) ceil($gridH * $this->edgeMarginRatio));
        $invScaleX = $width / $gridW;
        $invScaleY = $height / $gridH;

        for ($sy = 0; $sy < $gridH; $sy++) {
            for ($sx = 0; $sx < $gridW; $sx++) {
                if (! $dark[$sy][$sx] || $visited[$sy][$sx]) {
                    continue;
                }

                // Skip interior cells far from left/right/top margins.
                if ($sx > $marginX && $sx < ($gridW - $marginX) && $sy > $marginY) {
                    continue;
                }

                /** @var \SplStack<array{0: int, 1: int}> $stack */
                $stack = new \SplStack;
                $stack->push([$sx, $sy]);
                $visited[$sy][$sx] = true;

                $minX = $sx;
                $maxX = $sx;
                $minY = $sy;
                $maxY = $sy;
                $area = 0;

                while (! $stack->isEmpty()) {
                    [$cx, $cy] = $stack->pop();
                    $area++;
                    if ($cx < $minX) {
                        $minX = $cx;
                    }
                    if ($cx > $maxX) {
                        $maxX = $cx;
                    }
                    if ($cy < $minY) {
                        $minY = $cy;
                    }
                    if ($cy > $maxY) {
                        $maxY = $cy;
                    }

                    foreach ([[$cx - 1, $cy], [$cx + 1, $cy], [$cx, $cy - 1], [$cx, $cy + 1]] as [$nx, $ny]) {
                        if ($nx >= 0 && $nx < $gridW && $ny >= 0 && $ny < $gridH && $dark[$ny][$nx] && ! $visited[$ny][$nx]) {
                            $visited[$ny][$nx] = true;
                            $stack->push([$nx, $ny]);
                        }
                    }
                }

                $bw = $maxX - $minX + 1;
                $bh = $maxY - $minY + 1;
                $nearEdge = $minX <= $marginX || $maxX >= ($gridW - $marginX) || $minY <= $marginY;
                if (! $nearEdge || $bw < $minSize || $bh < $minSize || $bw > $maxSize || $bh > $maxSize) {
                    continue;
                }

                $aspect = $bw / max(1, $bh);
                $fill = $area / max(1, $bw * $bh);
                if ($aspect >= 0.55 && $aspect <= 1.8 && $fill >= 0.45) {
                    $px1 = max(0, (int) floor($minX * $invScaleX) - 2);
                    $py1 = max(0, (int) floor($minY * $invScaleY) - 2);
                    $px2 = min($width - 1, (int) ceil(($maxX + 1) * $invScaleX) + 2);
                    $py2 = min($height - 1, (int) ceil(($maxY + 1) * $invScaleY) + 2);
                    imagefilledrectangle($image, $px1, $py1, $px2, $py2, $whiteColor);
                    $removed++;
                }
            }
        }

        unset($dark, $visited);

        return $removed;
    }

    private function rowDarkRatio(\GdImage $image, int $y, int $width, int $stepX): float
    {
        $dark = 0;
        $total = 0;
        for ($x = 0; $x < $width; $x += $stepX) {
            $rgb = imagecolorat($image, $x, $y);
            if (! is_int($rgb)) {
                continue;
            }
            $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
            if ($luma < $this->darkThreshold) {
                $dark++;
            }
            $total++;
        }

        return $total > 0 ? $dark / $total : 0.0;
    }

    private function colDarkRatio(\GdImage $image, int $x, int $height, int $stepY): float
    {
        $dark = 0;
        $total = 0;
        for ($y = 0; $y < $height; $y += $stepY) {
            $rgb = imagecolorat($image, $x, $y);
            if (! is_int($rgb)) {
                continue;
            }
            $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
            if ($luma < $this->darkThreshold) {
                $dark++;
            }
            $total++;
        }

        return $total > 0 ? $dark / $total : 0.0;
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
