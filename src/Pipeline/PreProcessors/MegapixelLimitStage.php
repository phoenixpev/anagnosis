<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\OcrWarning;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Downscales images exceeding the configured megapixel ceiling before full OCR decoding,
 * emitting an `oversized_page_downscaled` warning.
 *
 * @api
 */
final class MegapixelLimitStage implements PreProcessStage
{
    public function __construct(
        private readonly int $defaultMaxMegapixels = 50,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        $maxMegapixels = $this->resolveMaxMegapixels($context);
        $info = @getimagesize($context->imagePath);

        if (! is_array($info)) {
            return $next($context->withStage('megapixel_limit', ['skipped' => true, 'reason' => 'unreadable_dimensions']));
        }

        $origW = $info[0];
        $origH = $info[1];

        if ($origW <= 0 || $origH <= 0) {
            return $next($context->withStage('megapixel_limit', ['skipped' => true, 'reason' => 'invalid_dimensions']));
        }

        $megapixels = ($origW * $origH) / 1_000_000.0;

        if ($megapixels <= $maxMegapixels) {
            return $next($context->withStage('megapixel_limit', [
                'applied' => false,
                'megapixels' => round($megapixels, 3),
                'max_megapixels' => $maxMegapixels,
            ]));
        }

        $scale = sqrt($maxMegapixels / $megapixels);
        $targetW = max(1, (int) floor($origW * $scale));
        $targetH = max(1, (int) floor($origH * $scale));

        $resized = $this->downscaleWithImagick($context->imagePath, $targetW, $targetH)
            || $this->downscaleWithGd($context->imagePath, $context->mimeType, $targetW, $targetH);

        if (! $resized) {
            return $next(
                $context
                    ->withWarning(new OcrWarning(
                        code: 'oversized_page_downscale_failed',
                        message: "Page exceeded {$maxMegapixels} MP ({$origW}x{$origH}) and could not be downscaled in the current environment.",
                        severity: 'warning',
                        page: $context->pageNumber,
                        context: [
                            'original_width' => $origW,
                            'original_height' => $origH,
                            'max_megapixels' => $maxMegapixels,
                        ],
                    ))
                    ->withStage('megapixel_limit', ['applied' => false, 'reason' => 'no_image_backend']),
            );
        }

        $updated = $context
            ->withImagePath($context->imagePath, $targetW, $targetH)
            ->withWarning(new OcrWarning(
                code: 'oversized_page_downscaled',
                message: "Page was downscaled from {$origW}x{$origH} to {$targetW}x{$targetH} to fit the {$maxMegapixels} MP limit.",
                severity: 'info',
                page: $context->pageNumber,
                context: [
                    'original_width' => $origW,
                    'original_height' => $origH,
                    'scaled_width' => $targetW,
                    'scaled_height' => $targetH,
                    'max_megapixels' => $maxMegapixels,
                ],
            ))
            ->withStage('megapixel_limit', [
                'applied' => true,
                'original_width' => $origW,
                'original_height' => $origH,
                'scaled_width' => $targetW,
                'scaled_height' => $targetH,
            ]);

        return $next($updated);
    }

    private function resolveMaxMegapixels(PageImageContext $context): int
    {
        $configuredMax = max(1, $this->defaultMaxMegapixels);

        if (function_exists('config')) {
            $configured = config('ocr.limits.max_image_megapixels', $this->defaultMaxMegapixels);
            if (is_int($configured) || is_numeric($configured)) {
                $configuredMax = max(1, (int) $configured);
            }
        }

        $override = $context->overrides['max_megapixels'] ?? null;
        if (is_int($override) || is_numeric($override)) {
            return max(1, min($configuredMax, (int) $override));
        }

        return $configuredMax;
    }

    private function downscaleWithImagick(string $path, int $targetW, int $targetH): bool
    {
        if (! extension_loaded('imagick') || ! class_exists('Imagick')) {
            return false;
        }

        $imagick = null;
        try {
            $reflection = new \ReflectionClass('Imagick');
            $imagick = $reflection->newInstance();
            $reflection->getMethod('setOption')->invoke($imagick, 'jpeg:size', "{$targetW}x{$targetH}");
            $reflection->getMethod('readImage')->invoke($imagick, $path);
            $reflection->getMethod('thumbnailImage')->invoke($imagick, $targetW, $targetH, true);
            $reflection->getMethod('writeImage')->invoke($imagick, $path);

            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            if (is_object($imagick)) {
                $imagick->clear();
                unset($imagick);
            }
        }
    }

    /**
     * @param  int<1, max>  $targetW
     * @param  int<1, max>  $targetH
     */
    private function downscaleWithGd(string $path, string $mimeType, int $targetW, int $targetH): bool
    {
        if (! extension_loaded('gd')) {
            return false;
        }

        $bytes = @file_get_contents($path);
        if (! is_string($bytes) || $bytes === '') {
            return false;
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return false;
        }

        $dst = imagecreatetruecolor($targetW, $targetH);
        if (! $dst instanceof \GdImage) {
            unset($src);

            return false;
        }

        try {
            $white = imagecolorallocate($dst, 255, 255, 255);
            if (is_int($white)) {
                imagefilledrectangle($dst, 0, 0, $targetW, $targetH, $white);
            }

            imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, imagesx($src), imagesy($src));

            return $this->saveGdImage($dst, $path, $mimeType);
        } finally {
            unset($dst, $src);
        }
    }

    private function saveGdImage(\GdImage $image, string $path, string $mimeType): bool
    {
        return match (strtolower($mimeType)) {
            'image/jpeg' => imagejpeg($image, $path, 92),
            'image/webp' => function_exists('imagewebp') ? imagewebp($image, $path, 92) : imagepng($image, $path, 6),
            default => imagepng($image, $path, 6),
        };
    }
}
