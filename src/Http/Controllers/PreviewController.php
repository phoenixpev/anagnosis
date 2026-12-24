<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams private page previews and flattened redacted outputs behind `signed` + ownership middleware.
 */
final class PreviewController extends Controller
{
    public function page(
        Request $request,
        string $scan,
        int $page,
        WorkspaceStore $workspaceStore,
    ): StreamedResponse|JsonResponse {
        /** @var array<string, mixed>|null $meta */
        $meta = $request->attributes->get('ocr_scan_meta');
        $meta = is_array($meta) ? $meta : $workspaceStore->getMeta($scan);

        if ($meta === null) {
            return $this->notFound('scan_not_found', (string) __('anagnosis::ocr.errors.scan_not_found'));
        }

        $variant = $request->query('variant', 'original');
        $preview = null;
        $missingCode = 'preview_not_found';
        $missingMessage = (string) __('anagnosis::ocr.errors.preview_not_found');

        if ($variant === 'redacted') {
            $missingCode = 'redaction_not_found';
            $missingMessage = (string) __('anagnosis::ocr.errors.redaction_not_found');
            $redactedMeta = is_array($meta['redactedPreviews'] ?? null) ? $meta['redactedPreviews'] : [];
            if (is_array($redactedMeta[(string) $page] ?? null)) {
                $preview = $this->normalizePreview($redactedMeta[(string) $page], true);
            }
        } elseif ($variant === 'preprocessed') {
            $preMeta = is_array($meta['preprocessedPreviews'] ?? null) ? $meta['preprocessedPreviews'] : [];
            if (is_array($preMeta[(string) $page] ?? null)) {
                $preview = $this->normalizePreview($preMeta[(string) $page], false);
            }
        } elseif ($variant === 'original') {
            $preview = $workspaceStore->getPagePreview($scan, $page);
        }

        // Never fall back to the original unredacted image when a specific variant is missing.
        if ($preview === null || $preview['path'] === '') {
            return $this->notFound($missingCode, $missingMessage);
        }

        return $this->streamPrivateFile($preview['disk'], $preview['path'], $preview['mimeType'], $missingCode, $missingMessage);
    }

    public function redactedDocument(
        Request $request,
        string $scan,
        WorkspaceStore $workspaceStore,
    ): StreamedResponse|JsonResponse {
        /** @var array<string, mixed>|null $meta */
        $meta = $request->attributes->get('ocr_scan_meta');
        $meta = is_array($meta) ? $meta : $workspaceStore->getMeta($scan);

        if ($meta === null) {
            return $this->notFound('scan_not_found', (string) __('anagnosis::ocr.errors.scan_not_found'));
        }

        $path = $meta['redactedPath'] ?? null;
        if (! is_string($path) || $path === '') {
            return $this->notFound('redaction_not_found', (string) __('anagnosis::ocr.errors.redaction_not_found'));
        }

        $diskName = is_string($meta['disk'] ?? null) && $meta['disk'] !== ''
            ? $meta['disk']
            : (is_string(config('ocr.storage.temp_disk')) ? (string) config('ocr.storage.temp_disk') : 'local');
        $mimeType = str_ends_with(strtolower($path), '.pdf') ? 'application/pdf' : 'image/png';

        return $this->streamPrivateFile(
            $diskName,
            $path,
            $mimeType,
            'redaction_not_found',
            (string) __('anagnosis::ocr.errors.redaction_not_found'),
        );
    }

    private function streamPrivateFile(
        string $diskName,
        string $path,
        string $mimeType,
        string $missingCode = 'preview_not_found',
        ?string $missingMessage = null,
    ): StreamedResponse|JsonResponse {
        $disk = Storage::disk($diskName);
        if (! $disk->exists($path)) {
            return $this->notFound($missingCode, $missingMessage ?? (string) __('anagnosis::ocr.errors.preview_not_found'));
        }

        return $disk->response($path, basename($path), [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array{disk: string, path: string, mimeType: string, widthPx: int, heightPx: int, redacted: bool}
     */
    private function normalizePreview(array $raw, bool $redacted): array
    {
        return [
            'disk' => is_string($raw['disk'] ?? null) ? $raw['disk'] : 'local',
            'path' => is_string($raw['path'] ?? null) ? $raw['path'] : '',
            'mimeType' => is_string($raw['mimeType'] ?? null) ? $raw['mimeType'] : 'image/png',
            'widthPx' => is_int($raw['widthPx'] ?? null) ? $raw['widthPx'] : 0,
            'heightPx' => is_int($raw['heightPx'] ?? null) ? $raw['heightPx'] : 0,
            'redacted' => $redacted,
        ];
    }

    private function notFound(string $code, string $message): JsonResponse
    {
        return response()->json([
            'code' => $code,
            'message' => $message,
        ], 404);
    }
}
