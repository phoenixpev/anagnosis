<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Suppresses long horizontal and vertical table/form ruled lines before OCR
 * while preserving intersecting glyph strokes.
 *
 * @api
 */
final class RuledLineRemovalStage implements PreProcessStage
{
    public function __construct(
        private readonly float $minHorizontalRatio = 0.18,
        private readonly float $minVerticalRatio = 0.12,
        private readonly int $maxThicknessPx = 6,
        private readonly float $darkThreshold = 150.0,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['ruled_line_removal'] ?? null) === false) {
            return $next($context->withStage('ruled_line_removal', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('ruled_line_removal', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('ruled_line_removal', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('ruled_line_removal', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $hRemoved = 0;
        $vRemoved = 0;

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            if ($width < 40 || $height < 40) {
                return $next($context->withStage('ruled_line_removal', ['applied' => false, 'reason' => 'too_small']));
            }

            $dark = [];
            for ($y = 0; $y < $height; $y++) {
                $row = '';
                for ($x = 0; $x < $width; $x++) {
                    $rgb = imagecolorat($image, $x, $y);
                    if (! is_int($rgb)) {
                        $row .= '0';

                        continue;
                    }
                    $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                    $row .= $luma < $this->darkThreshold ? '1' : '0';
                }
                $dark[] = $row;
            }

            $white = imagecolorallocate($image, 255, 255, 255);
            $whiteColor = is_int($white) ? $white : 0xFFFFFF;
            $pad = max(2, $this->maxThicknessPx + 1);

            $minH = max(40, (int) round($width * $this->minHorizontalRatio));
            for ($y = 0; $y < $height; $y++) {
                $x = 0;
                $row = $dark[$y];
                while ($x < $width) {
                    if ($row[$x] !== '1') {
                        $x++;

                        continue;
                    }
                    $start = $x;
                    while ($x < $width && $row[$x] === '1') {
                        $x++;
                    }
                    $runLen = $x - $start;
                    if ($runLen < $minH) {
                        continue;
                    }

                    for ($px = $start; $px < $x; $px++) {
                        // Preserve pixels where a tall vertical glyph stroke crosses the ruled line.
                        $aboveDark = $y - $pad >= 0 && $dark[$y - $pad][$px] === '1';
                        $belowDark = $y + $pad < $height && $dark[$y + $pad][$px] === '1';
                        if (! ($aboveDark && $belowDark)) {
                            imagesetpixel($image, $px, $y, $whiteColor);
                            $hRemoved++;
                        }
                    }
                }
            }

            $minV = max(40, (int) round($height * $this->minVerticalRatio));
            for ($x = 0; $x < $width; $x++) {
                $y = 0;
                while ($y < $height) {
                    if ($dark[$y][$x] !== '1') {
                        $y++;

                        continue;
                    }
                    $start = $y;
                    while ($y < $height && $dark[$y][$x] === '1') {
                        $y++;
                    }
                    $runLen = $y - $start;
                    if ($runLen < $minV) {
                        continue;
                    }

                    for ($py = $start; $py < $y; $py++) {
                        $leftDark = $x - $pad >= 0 && $dark[$py][$x - $pad] === '1';
                        $rightDark = $x + $pad < $width && $dark[$py][$x + $pad] === '1';
                        if (! ($leftDark && $rightDark)) {
                            imagesetpixel($image, $x, $py, $whiteColor);
                            $vRemoved++;
                        }
                    }
                }
            }

            unset($dark);
            if ($hRemoved > 0 || $vRemoved > 0) {
                $this->saveImage($image, $context->imagePath, $context->mimeType);
            }
        } finally {
            unset($image);
        }

        return $next($context->withStage('ruled_line_removal', [
            'applied' => true,
            'horizontal_pixels_removed' => $hRemoved,
            'vertical_pixels_removed' => $vRemoved,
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
