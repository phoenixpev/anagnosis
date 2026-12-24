<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams private cropped figure assets strictly within the owning scan scope.
 * Validates identifiers and storage paths to prevent traversal and never exposes
 * internal filesystem paths in headers or error responses.
 */
final class StreamFigureAction
{
    /** @var array<string, string> */
    private const array ALLOWED_MIME_EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
    ) {}

    /**
     * @param  array<string, mixed>|null  $preloadedMeta
     *
     * @throws OcrException
     */
    public function execute(string $scanId, string $figureId, ?array $preloadedMeta = null): StreamedResponse
    {
        if (! $this->isSafeIdentifier($scanId)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        if (! $this->isSafeIdentifier($figureId)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.figure_not_found'),
                errorCode: 'figure_not_found',
                httpStatus: 404,
            );
        }

        $meta = $preloadedMeta ?? $this->workspaceStore->getMeta($scanId);
        if ($meta === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $asset = $this->resolveFigureAsset($scanId, $figureId, $meta);
        if ($asset === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.figure_not_found'),
                errorCode: 'figure_not_found',
                httpStatus: 404,
            );
        }

        $disk = Storage::disk($asset['disk']);
        if (! $disk->exists($asset['path'])) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.figure_not_found'),
                errorCode: 'figure_not_found',
                httpStatus: 404,
            );
        }

        $safeExt = self::ALLOWED_MIME_EXTENSIONS[$asset['mimeType']] ?? 'png';

        return $disk->response($asset['path'], "{$figureId}.{$safeExt}", [
            'Content-Type' => $asset['mimeType'],
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{disk: string, path: string, mimeType: string}|null
     */
    private function resolveFigureAsset(string $scanId, string $figureId, array $meta): ?array
    {
        $allowedDisks = $this->allowedDisks();
        $configuredTempDisk = config('ocr.storage.temp_disk');
        $fallbackTempDisk = is_string($configuredTempDisk) && trim($configuredTempDisk) !== ''
            ? trim($configuredTempDisk)
            : 'local';
        $defaultDisk = is_string($meta['disk'] ?? null) && trim($meta['disk']) !== ''
            ? trim($meta['disk'])
            : $fallbackTempDisk;
        $scanPrefix = "anagnosis/scans/{$scanId}/figures/";

        $figures = $meta['figures'] ?? null;
        if (is_array($figures)) {
            $entry = null;
            if (array_key_exists($figureId, $figures) && is_array($figures[$figureId])) {
                $entry = $figures[$figureId];
            } else {
                foreach ($figures as $candidate) {
                    if (is_array($candidate) && is_string($candidate['id'] ?? null) && hash_equals($figureId, $candidate['id'])) {
                        $entry = $candidate;
                        break;
                    }
                }
            }

            if ($entry !== null) {
                $rawPath = $entry['path'] ?? null;
                if (! is_string($rawPath)) {
                    return null;
                }

                $safePath = $this->sanitizeScopedPath($rawPath, $scanPrefix);
                if ($safePath === null) {
                    return null;
                }

                $disk = is_string($entry['disk'] ?? null) && trim($entry['disk']) !== ''
                    ? trim($entry['disk'])
                    : $defaultDisk;
                if (! in_array($disk, $allowedDisks, true)) {
                    return null;
                }

                $rawMime = $entry['mimeType'] ?? $entry['mime_type'] ?? 'image/png';
                if (! is_string($rawMime)) {
                    return null;
                }

                $mimeType = strtolower(trim($rawMime));
                if (! array_key_exists($mimeType, self::ALLOWED_MIME_EXTENSIONS)) {
                    return null;
                }

                return [
                    'disk' => $disk,
                    'path' => $safePath,
                    'mimeType' => $mimeType,
                ];
            }
        }

        if (! in_array($defaultDisk, $allowedDisks, true)) {
            return null;
        }

        return [
            'disk' => $defaultDisk,
            'path' => "{$scanPrefix}{$figureId}.png",
            'mimeType' => 'image/png',
        ];
    }

    /**
     * @return list<string>
     */
    private function allowedDisks(): array
    {
        $candidates = [
            config('ocr.storage.temp_disk', 'local'),
            config('ocr.storage.archive_disk', 'local'),
        ];

        $allowed = [];
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $allowed[] = trim($candidate);
            }
        }

        return $allowed !== [] ? array_values(array_unique($allowed)) : ['local'];
    }

    private function sanitizeScopedPath(string $rawPath, string $requiredPrefix): ?string
    {
        if ($rawPath === '' || str_contains($rawPath, "\0")) {
            return null;
        }

        $normalized = str_replace('\\', '/', $rawPath);
        if (str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:/', $normalized) === 1) {
            return null;
        }

        $segments = explode('/', $normalized);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        if (! str_starts_with($normalized, $requiredPrefix)) {
            return null;
        }

        return $normalized;
    }

    private function isSafeIdentifier(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,120}$/', $value) === 1;
    }
}
