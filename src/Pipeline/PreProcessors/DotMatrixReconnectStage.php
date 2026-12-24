<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Applies a memory-bounded morphological dilation pass (3-row sliding window)
 * to reconnect sparse pin-impact dot-matrix characters before OCR.
 *
 * @api
 */
final class DotMatrixReconnectStage implements PreProcessStage
{
    public function __construct(
        private readonly float $inkThreshold = 155.0,
        private readonly int $minDarkNeighbors = 2,
        private readonly int $maxPixels = 6_000_000,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['dot_matrix_reconnect'] ?? null) === false) {
            return $next($context->withStage('dot_matrix_reconnect', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('dot_matrix_reconnect', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $info = @getimagesize($context->imagePath);
        if (is_array($info) && $info[0] > 0 && $info[1] > 0 && ($info[0] * $info[1]) > $this->maxPixels) {
            return $next($context->withStage('dot_matrix_reconnect', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('dot_matrix_reconnect', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('dot_matrix_reconnect', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $reconnected = 0;

        try {
            $width = imagesx($src);
            $height = imagesy($src);

            if ($width < 3 || $height < 3) {
                return $next($context->withStage('dot_matrix_reconnect', ['applied' => false, 'reason' => 'too_small']));
            }

            if (($width * $height) > $this->maxPixels) {
                return $next($context->withStage('dot_matrix_reconnect', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
            }

            imagepalettetotruecolor($src);

            $aggressive = ($context->overrides['dot_matrix_aggressive'] ?? false) === true;
            $neighborThreshold = $aggressive ? 1 : max(1, min(8, $this->minDarkNeighbors));

            $dst = imagecreatetruecolor($width, $height);
            if (! $dst instanceof \GdImage) {
                return $next($context->withStage('dot_matrix_reconnect', ['applied' => false, 'reason' => 'canvas_failed']));
            }

            try {
                imagecopy($dst, $src, 0, 0, 0, 0, $width, $height);
                $fillColor = imagecolorallocate($dst, 20, 20, 20);
                $inkColor = is_int($fillColor) ? $fillColor : 0x141414;

                $prevRow = $this->binarizeRow($src, 0, $width);
                $currRow = $this->binarizeRow($src, 1, $width);

                for ($y = 1; $y < $height - 1; $y++) {
                    $nextRow = $this->binarizeRow($src, $y + 1, $width);

                    for ($x = 1; $x < $width - 1; $x++) {
                        if ($currRow[$x] === '1') {
                            continue;
                        }

                        $neighbors = 0;
                        if ($prevRow[$x - 1] === '1') {
                            $neighbors++;
                        }
                        if ($prevRow[$x] === '1') {
                            $neighbors++;
                        }
                        if ($prevRow[$x + 1] === '1') {
                            $neighbors++;
                        }
                        if ($currRow[$x - 1] === '1') {
                            $neighbors++;
                        }
                        if ($currRow[$x + 1] === '1') {
                            $neighbors++;
                        }
                        if ($nextRow[$x - 1] === '1') {
                            $neighbors++;
                        }
                        if ($nextRow[$x] === '1') {
                            $neighbors++;
                        }
                        if ($nextRow[$x + 1] === '1') {
                            $neighbors++;
                        }

                        if ($neighbors >= $neighborThreshold) {
                            imagesetpixel($dst, $x, $y, $inkColor);
                            $reconnected++;
                        }
                    }

                    $prevRow = $currRow;
                    $currRow = $nextRow;
                }

                if ($reconnected > 0) {
                    $this->saveImage($dst, $context->imagePath, $context->mimeType);
                }
            } finally {
                unset($dst);
            }
        } finally {
            unset($src);
        }

        return $next($context->withStage('dot_matrix_reconnect', [
            'applied' => $reconnected > 0,
            'pixels_reconnected' => $reconnected,
        ]));
    }

    private function binarizeRow(\GdImage $image, int $y, int $width): string
    {
        $row = '';
        for ($x = 0; $x < $width; $x++) {
            $rgb = imagecolorat($image, $x, $y);
            if (! is_int($rgb)) {
                $row .= '0';

                continue;
            }
            $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
            $row .= $luma < $this->inkThreshold ? '1' : '0';
        }

        return $row;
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
