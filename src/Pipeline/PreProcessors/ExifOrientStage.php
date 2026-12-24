<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Corrects image orientation from EXIF tags and optional explicit rotation overrides.
 *
 * @api
 */
final class ExifOrientStage implements PreProcessStage
{
    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (! extension_loaded('gd')) {
            return $next($context->withStage('exif_orient', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $orientation = $this->readExifOrientation($context->imagePath, $context->mimeType);
        $manualRotation = $this->resolveManualRotation($context);

        if ($orientation <= 1 && $manualRotation === 0) {
            return $next($context->withStage('exif_orient', ['applied' => false, 'exif_orientation' => $orientation]));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('exif_orient', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('exif_orient', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $rotationDelta = 0;

        try {
            // Apply EXIF orientation normalization (2..8).
            switch ($orientation) {
                case 2:
                    imageflip($image, IMG_FLIP_HORIZONTAL);
                    break;
                case 3:
                    $rotated = $this->rotateClockwise($image, 180);
                    if ($rotated instanceof \GdImage) {
                        $image = $rotated;
                        $rotationDelta += 180;
                    }
                    break;
                case 4:
                    imageflip($image, IMG_FLIP_VERTICAL);
                    break;
                case 5:
                    imageflip($image, IMG_FLIP_HORIZONTAL);
                    $rotated = $this->rotateClockwise($image, 90);
                    if ($rotated instanceof \GdImage) {
                        $image = $rotated;
                        $rotationDelta += 90;
                    }
                    break;
                case 6:
                    $rotated = $this->rotateClockwise($image, 90);
                    if ($rotated instanceof \GdImage) {
                        $image = $rotated;
                        $rotationDelta += 90;
                    }
                    break;
                case 7:
                    imageflip($image, IMG_FLIP_HORIZONTAL);
                    $rotated = $this->rotateClockwise($image, 270);
                    if ($rotated instanceof \GdImage) {
                        $image = $rotated;
                        $rotationDelta += 270;
                    }
                    break;
                case 8:
                    $rotated = $this->rotateClockwise($image, 270);
                    if ($rotated instanceof \GdImage) {
                        $image = $rotated;
                        $rotationDelta += 270;
                    }
                    break;
                default:
                    break;
            }

            if ($manualRotation !== 0) {
                $rotated = $this->rotateClockwise($image, $manualRotation);
                if ($rotated instanceof \GdImage) {
                    $image = $rotated;
                    $rotationDelta += $manualRotation;
                }
            }

            $newWidth = imagesx($image);
            $newHeight = imagesy($image);
            $this->saveImage($image, $context->imagePath, $context->mimeType);
        } finally {
            unset($image);
        }

        $totalRotation = (($context->rotationDegrees + $rotationDelta) % 360 + 360) % 360;

        $updated = $context
            ->withImagePath($context->imagePath, $newWidth, $newHeight)
            ->withStage(
                'exif_orient',
                [
                    'applied' => true,
                    'exif_orientation' => $orientation,
                    'rotation_delta' => $rotationDelta,
                ],
                rotationDegrees: $totalRotation,
            );

        return $next($updated);
    }

    private function readExifOrientation(string $path, string $mimeType): int
    {
        if (! extension_loaded('exif')) {
            return 1;
        }

        if (! in_array(strtolower($mimeType), ['image/jpeg', 'image/tiff'], true)) {
            return 1;
        }

        $exif = @exif_read_data($path);
        if (! is_array($exif)) {
            return 1;
        }

        $orientation = $exif['Orientation'] ?? 1;

        return is_int($orientation) ? $orientation : 1;
    }

    private function resolveManualRotation(PageImageContext $context): int
    {
        $raw = $context->overrides['rotate'] ?? $context->overrides['rotation_degrees'] ?? 0;
        if (! is_int($raw) && ! is_numeric($raw)) {
            return 0;
        }

        $normalized = ((int) round((float) $raw)) % 360;

        return $normalized < 0 ? $normalized + 360 : $normalized;
    }

    private function rotateClockwise(\GdImage $image, int $degreesClockwise): ?\GdImage
    {
        $gdAngle = (360 - ($degreesClockwise % 360)) % 360;
        if ($gdAngle === 0) {
            return $image;
        }

        $white = imagecolorallocate($image, 255, 255, 255);
        $rotated = imagerotate($image, (float) $gdAngle, is_int($white) ? $white : 0);

        return $rotated instanceof \GdImage ? $rotated : null;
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
