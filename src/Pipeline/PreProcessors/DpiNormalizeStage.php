<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Normalizes raster image DPI metadata and upscales low-resolution scans up to a bounded factor.
 *
 * @api
 */
final class DpiNormalizeStage implements PreProcessStage
{
    public function __construct(
        private readonly int $defaultTargetDpi = 300,
        private readonly float $maxUpscaleFactor = 2.5,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (! extension_loaded('gd')) {
            return $next($context->withStage('dpi_normalize', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $overrideDpi = $context->overrides['dpi'] ?? null;
        $targetDpi = is_int($overrideDpi) || is_numeric($overrideDpi)
            ? max(72, min(600, (int) $overrideDpi))
            : max(72, min(600, $context->dpi > 0 ? $context->dpi : $this->defaultTargetDpi));

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('dpi_normalize', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('dpi_normalize', ['applied' => false, 'reason' => 'decode_failed']));
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            $res = imageresolution($image);
            $sourceDpi = is_array($res) && isset($res[0]) && is_int($res[0]) && $res[0] > 0 ? $res[0] : 96;

            // Only upscale when image is genuinely low-res relative to target DPI.
            $maxMp = $this->resolveMaxMegapixels($context);
            $upscaled = false;
            $newWidth = $width;
            $newHeight = $height;

            if ($sourceDpi < $targetDpi && $width < 1800) {
                $factor = min($this->maxUpscaleFactor, $targetDpi / max(72, $sourceDpi));
                $candidateW = max($width, (int) round($width * $factor));
                $candidateH = max($height, (int) round($height * $factor));
                $candidateMp = ($candidateW * $candidateH) / 1_000_000.0;

                if ($factor > 1.05 && $candidateMp <= $maxMp) {
                    $dst = imagecreatetruecolor($candidateW, $candidateH);
                    if ($dst instanceof \GdImage) {
                        $white = imagecolorallocate($dst, 255, 255, 255);
                        if (is_int($white)) {
                            imagefilledrectangle($dst, 0, 0, $candidateW, $candidateH, $white);
                        }
                        imagecopyresampled($dst, $image, 0, 0, 0, 0, $candidateW, $candidateH, $width, $height);
                        unset($image);
                        $image = $dst;
                        $newWidth = $candidateW;
                        $newHeight = $candidateH;
                        $upscaled = true;
                    }
                }
            }

            imageresolution($image, $targetDpi, $targetDpi);
            $this->saveImage($image, $context->imagePath, $context->mimeType);
        } finally {
            unset($image);
        }

        $updated = new PageImageContext(
            pageNumber: $context->pageNumber,
            imagePath: $context->imagePath,
            mimeType: $context->mimeType,
            widthPx: $newWidth,
            heightPx: $newHeight,
            profile: $context->profile,
            dpi: $targetDpi,
            rotationDegrees: $context->rotationDegrees,
            overrides: $context->overrides,
            appliedStages: [...$context->appliedStages, 'dpi_normalize'],
            warnings: $context->warnings,
            metadata: [
                ...$context->metadata,
                'dpi_normalize' => [
                    'source_dpi' => $sourceDpi,
                    'target_dpi' => $targetDpi,
                    'upscaled' => $upscaled,
                    'width' => $newWidth,
                    'height' => $newHeight,
                ],
            ],
        );

        return $next($updated);
    }

    private function resolveMaxMegapixels(PageImageContext $context): int
    {
        $configuredMax = 50;

        if (function_exists('config')) {
            $configured = config('ocr.limits.max_image_megapixels', 50);
            if (is_int($configured) || is_numeric($configured)) {
                $configuredMax = max(1, (int) $configured);
            }
        }

        $limitBytes = $this->parseMemoryLimitBytes(ini_get('memory_limit'));
        if ($limitBytes !== null) {
            // Reserve framework + zlib PNG encoder headroom; budget 16 B/px for dual GD truecolor buffers.
            $reserveBytes = 56 * 1024 * 1024;
            $safeMp = max(1, (int) floor(($limitBytes - $reserveBytes) / 16_000_000));
            $configuredMax = min($configuredMax, $safeMp);
        }

        $override = $context->overrides['max_megapixels'] ?? null;
        if (is_int($override) || is_numeric($override)) {
            return max(1, min($configuredMax, (int) $override));
        }

        return $configuredMax;
    }

    private function parseMemoryLimitBytes(string|false $raw): ?int
    {
        if ($raw === false) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '-1') {
            return null;
        }

        if (preg_match('/^(\d+)\s*([KMG])?$/i', $trimmed, $matches) !== 1) {
            return null;
        }

        $unit = strtolower($matches[2] ?? '');
        $multiplier = match ($unit) {
            'k' => 1024,
            'm' => 1024 * 1024,
            'g' => 1024 * 1024 * 1024,
            default => 1,
        };

        $value = (int) $matches[1];
        if ($value <= 0 || $value > intdiv(PHP_INT_MAX, $multiplier)) {
            return null;
        }

        return $value * $multiplier;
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
