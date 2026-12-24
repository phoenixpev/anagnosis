<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\PageImageContext;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Pipeline\PreProcessPipeline;
use Phoenixpev\Anagnosis\Pipeline\QualityAdvisor;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;

/**
 * Applies GD pre-processing overrides (profile, dewarp, rotate, crop, deskew, contrast)
 * to a private copy of a scan page and returns signed before/after preview URLs + quality delta.
 */
final class PreprocessPreviewAction
{
    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
        private readonly PreProcessPipeline $pipeline,
        private readonly QualityAdvisor $qualityAdvisor = new QualityAdvisor,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function execute(string $scanId, int $page = 1, OcrProfile|string|null $profile = null, array $overrides = []): array
    {
        $meta = $this->workspaceStore->getMeta($scanId);

        if ($meta === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $safePage = max(1, $page);
        $preview = $this->workspaceStore->getPagePreview($scanId, $safePage);

        if ($preview === null || $preview['path'] === '') {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.preview_not_found'),
                errorCode: 'preview_not_found',
                httpStatus: 404,
            );
        }

        $previewDisk = Storage::disk($preview['disk']);
        if (! $previewDisk->exists($preview['path'])) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.preview_not_found'),
                errorCode: 'preview_not_found',
                httpStatus: 404,
            );
        }

        $originalBytes = $previewDisk->get($preview['path']);
        if (! is_string($originalBytes) || $originalBytes === '') {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.preview_not_found'),
                errorCode: 'preview_not_found',
                httpStatus: 404,
            );
        }

        $resolvedProfile = $profile instanceof OcrProfile
            ? $profile
            : (is_string($profile) ? (OcrProfile::tryFrom($profile) ?? OcrProfile::Balanced) : OcrProfile::Balanced);

        $diskName = is_string($meta['disk'] ?? null) && $meta['disk'] !== ''
            ? $meta['disk']
            : $preview['disk'];

        $existingMaxMp = is_numeric($overrides['max_megapixels'] ?? null)
            ? (int) $overrides['max_megapixels']
            : 4;
        $effectiveOverrides = $overrides;
        $effectiveOverrides['max_megapixels'] = max(1, min(4, $existingMaxMp));

        /** @var array{bytes: string, width: int, height: int, before_score: int, after_score: int, applied_stages: list<string>} $outcome */
        $outcome = $this->scratchFiles->withWorkspace(function (string $workspace) use (
            &$originalBytes,
            $preview,
            $safePage,
            $resolvedProfile,
            $effectiveOverrides,
        ): array {
            $beforePath = $workspace.DIRECTORY_SEPARATOR.'before.png';
            $afterPath = $workspace.DIRECTORY_SEPARATOR.'after.png';

            file_put_contents($beforePath, $originalBytes, LOCK_EX);
            file_put_contents($afterPath, $originalBytes, LOCK_EX);
            // Clear the shared buffer before GD allocates full-resolution images.
            $originalBytes = '';

            $beforeReport = $this->qualityAdvisor->analyze($beforePath);
            $manualStages = $this->applyManualTransforms($afterPath, $effectiveOverrides);

            $dimensions = @getimagesize($afterPath);
            $width = is_array($dimensions) ? $dimensions[0] : $preview['widthPx'];
            $height = is_array($dimensions) ? $dimensions[1] : $preview['heightPx'];

            $context = new PageImageContext(
                pageNumber: $safePage,
                imagePath: $afterPath,
                mimeType: 'image/png',
                widthPx: max(1, $width),
                heightPx: max(1, $height),
                profile: $resolvedProfile,
                overrides: $effectiveOverrides,
            );

            $processed = $this->pipeline->process($context);
            $afterReport = $this->qualityAdvisor->analyze($processed->imagePath);
            $afterBytes = @file_get_contents($processed->imagePath);

            if (! is_string($afterBytes) || $afterBytes === '') {
                throw new OcrException('Failed to read preprocessed preview output.', 'preprocess_failed', 500);
            }

            return [
                'bytes' => $afterBytes,
                'width' => $processed->widthPx,
                'height' => $processed->heightPx,
                'before_score' => $beforeReport->overallScore,
                'after_score' => $afterReport->overallScore,
                'applied_stages' => [...$manualStages, ...$processed->appliedStages],
            ];
        });

        $afterStoragePath = "anagnosis/scans/{$scanId}/previews/page-{$safePage}-preprocessed.png";
        Storage::disk($diskName)->put($afterStoragePath, $outcome['bytes']);

        $preprocessedMeta = is_array($meta['preprocessedPreviews'] ?? null) ? $meta['preprocessedPreviews'] : [];
        $preprocessedMeta[(string) $safePage] = [
            'disk' => $diskName,
            'path' => $afterStoragePath,
            'mimeType' => 'image/png',
            'widthPx' => $outcome['width'],
            'heightPx' => $outcome['height'],
        ];
        $meta['preprocessedPreviews'] = $preprocessedMeta;
        $this->workspaceStore->putScan($scanId, $meta);

        $routeName = $this->resolveRouteName('ocr.scans.page.preview', 'api.ocr.scans.page.preview');
        $ttl = $this->signedPreviewTtlMinutes();

        $beforeUrl = $routeName !== null
            ? URL::temporarySignedRoute($routeName, now()->addMinutes($ttl), ['scan' => $scanId, 'page' => $safePage, 'variant' => 'original'])
            : null;
        $afterUrl = $routeName !== null
            ? URL::temporarySignedRoute($routeName, now()->addMinutes($ttl), ['scan' => $scanId, 'page' => $safePage, 'variant' => 'preprocessed'])
            : null;

        return [
            'scan_id' => $scanId,
            'page' => $safePage,
            'profile' => $resolvedProfile->value,
            'before_preview_url' => $beforeUrl,
            'after_preview_url' => $afterUrl,
            'before_score' => $outcome['before_score'],
            'after_score' => $outcome['after_score'],
            'confidence_delta' => round(($outcome['after_score'] - $outcome['before_score']) / 100.0, 4),
            'width_px' => $outcome['width'],
            'height_px' => $outcome['height'],
            'applied_stages' => $outcome['applied_stages'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return list<string>
     */
    private function applyManualTransforms(string $imagePath, array $overrides): array
    {
        if (! extension_loaded('gd')) {
            return [];
        }

        $rotateRaw = $overrides['rotate'] ?? $overrides['rotation'] ?? null;
        $rotateDeg = is_int($rotateRaw) || is_float($rotateRaw) || is_numeric($rotateRaw)
            ? (float) $rotateRaw
            : 0.0;
        $cropRaw = is_array($overrides['crop'] ?? null) ? $overrides['crop'] : null;

        if (abs($rotateDeg) < 0.01 && $cropRaw === null) {
            return [];
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return [];
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof \GdImage) {
            return [];
        }

        $stages = [];

        try {
            if (abs($rotateDeg) >= 0.01) {
                $clampedDeg = fmod($rotateDeg, 360.0);
                $white = imagecolorallocate($image, 255, 255, 255);
                $rotated = imagerotate($image, -$clampedDeg, is_int($white) ? $white : 0);
                if ($rotated instanceof \GdImage) {
                    unset($image);
                    $image = $rotated;
                    $stages[] = 'rotate';
                }
            }

            if ($cropRaw !== null && isset($cropRaw['x'], $cropRaw['y'], $cropRaw['w'], $cropRaw['h'])) {
                $imgW = imagesx($image);
                $imgH = imagesy($image);
                $cx = max(0, min($imgW - 1, (int) round((float) $cropRaw['x'] * $imgW)));
                $cy = max(0, min($imgH - 1, (int) round((float) $cropRaw['y'] * $imgH)));
                $cw = max(1, min($imgW - $cx, (int) round((float) $cropRaw['w'] * $imgW)));
                $ch = max(1, min($imgH - $cy, (int) round((float) $cropRaw['h'] * $imgH)));

                $cropped = imagecrop($image, ['x' => $cx, 'y' => $cy, 'width' => $cw, 'height' => $ch]);
                if ($cropped instanceof \GdImage) {
                    unset($image);
                    $image = $cropped;
                    $stages[] = 'crop';
                }
            }

            imagepng($image, $imagePath, 6);
        } finally {
            unset($image);
        }

        return $stages;
    }

    private function resolveRouteName(string $webRoute, string $apiRoute): ?string
    {
        $container = Container::getInstance();
        $request = $container->bound('request') ? $container->make('request') : null;
        $preferApi = $request instanceof Request && $request->routeIs('api.ocr.*');

        $primary = $preferApi ? $apiRoute : $webRoute;
        $fallback = $preferApi ? $webRoute : $apiRoute;

        if (Route::has($primary)) {
            return $primary;
        }

        if (Route::has($fallback)) {
            return $fallback;
        }

        return null;
    }

    private function signedPreviewTtlMinutes(): int
    {
        $raw = config('ocr.routes.signed_preview_ttl_minutes', 15);

        return is_int($raw) || is_numeric($raw) ? max(1, (int) $raw) : 15;
    }
}
