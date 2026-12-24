<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Converts page raster image to grayscale using Imagick (when installed) or GD fallback.
 *
 * @api
 */
final class GrayscaleStage implements PreProcessStage
{
    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['grayscale'] ?? true) === false) {
            return $next($context->withStage('grayscale', ['applied' => false, 'reason' => 'disabled']));
        }

        $applied = $this->applyWithImagick($context->imagePath)
            || $this->applyWithGd($context->imagePath, $context->mimeType);

        return $next($context->withStage('grayscale', ['applied' => $applied]));
    }

    private function applyWithImagick(string $path): bool
    {
        if (! extension_loaded('imagick') || ! class_exists('Imagick')) {
            return false;
        }

        $imagick = null;
        try {
            $reflection = new \ReflectionClass('Imagick');
            $imagick = $reflection->newInstance($path);
            $gray = $reflection->getConstant('COLORSPACE_GRAY');

            if (! is_int($gray)) {
                return false;
            }

            $reflection->getMethod('transformImageColorspace')->invoke($imagick, $gray);
            $reflection->getMethod('writeImage')->invoke($imagick, $path);

            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            if (is_object($imagick)) {
                if (method_exists($imagick, 'clear')) {
                    $imagick->clear();
                }
                unset($imagick);
            }
        }
    }

    private function applyWithGd(string $path, string $mimeType): bool
    {
        if (! extension_loaded('gd')) {
            return false;
        }

        $bytes = @file_get_contents($path);
        if (! is_string($bytes) || $bytes === '') {
            return false;
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof \GdImage) {
            return false;
        }

        try {
            imagefilter($image, IMG_FILTER_GRAYSCALE);

            return match (strtolower($mimeType)) {
                'image/jpeg' => imagejpeg($image, $path, 92),
                'image/webp' => function_exists('imagewebp') ? imagewebp($image, $path, 92) : imagepng($image, $path, 6),
                default => imagepng($image, $path, 6),
            };
        } finally {
            unset($image);
        }
    }
}
