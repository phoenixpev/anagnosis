<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\PiiFinding;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

/**
 * Retrieves scan status, OCR result, masked PII findings, and signed private preview URLs (§3.7B).
 */
final class GetScanAction
{
    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
    ) {}

    /**
     * @param  array<string, mixed>|null  $preloadedMeta
     * @return array<string, mixed>
     */
    public function execute(string $scanId, ?array $preloadedMeta = null): array
    {
        $meta = $preloadedMeta ?? $this->workspaceStore->getMeta($scanId);

        if ($meta === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $result = $this->workspaceStore->getResult($scanId);
        $pageCount = is_int($meta['pageCount'] ?? null)
            ? $meta['pageCount']
            : ($result !== null ? count($result->pages) : 0);

        $previewUrls = [];
        $redactedPreviewUrls = [];
        $ttlMinutes = $this->signedPreviewTtlMinutes();
        $pageRouteName = $this->resolveRouteName('ocr.scans.page.preview', 'api.ocr.scans.page.preview');
        $redactedRouteName = $this->resolveRouteName('ocr.scans.redacted_preview', 'api.ocr.scans.redacted_preview');
        $hasRedactedDocument = is_string($meta['redactedPath'] ?? null) && $meta['redactedPath'] !== '';

        $redactedPreviewsMeta = is_array($meta['redactedPreviews'] ?? null) ? $meta['redactedPreviews'] : [];

        for ($page = 1; $page <= $pageCount; $page++) {
            $preview = $this->workspaceStore->getPagePreview($scanId, $page);
            if ($preview !== null && $pageRouteName !== null) {
                $previewUrls[(string) $page] = URL::temporarySignedRoute(
                    $pageRouteName,
                    now()->addMinutes($ttlMinutes),
                    ['scan' => $scanId, 'page' => $page],
                );
            }

            $hasRedactedPage = isset($redactedPreviewsMeta[(string) $page]) || ($preview !== null && $preview['redacted']);
            if ($hasRedactedPage && $pageRouteName !== null) {
                $redactedPreviewUrls[(string) $page] = URL::temporarySignedRoute(
                    $pageRouteName,
                    now()->addMinutes($ttlMinutes),
                    ['scan' => $scanId, 'page' => $page, 'variant' => 'redacted'],
                );
            }
        }

        if ($hasRedactedDocument && $redactedRouteName !== null) {
            $redactedPreviewUrls['document'] = URL::temporarySignedRoute(
                $redactedRouteName,
                now()->addMinutes($ttlMinutes),
                ['scan' => $scanId],
            );
        }

        $rawProgress = is_array($meta['progress'] ?? null) ? $meta['progress'] : null;
        $status = is_string($meta['status'] ?? null) ? $meta['status'] : 'completed';

        if ($rawProgress !== null) {
            $progress = [
                'processed_pages' => is_int($rawProgress['processed_pages'] ?? null) ? $rawProgress['processed_pages'] : 0,
                'total_pages' => is_int($rawProgress['total_pages'] ?? null) ? $rawProgress['total_pages'] : $pageCount,
                'percent' => is_int($rawProgress['percent'] ?? null) ? $rawProgress['percent'] : 0,
            ];
        } else {
            $progress = [
                'processed_pages' => $status === 'completed' ? $pageCount : 0,
                'total_pages' => $pageCount,
                'percent' => $status === 'completed' ? 100 : 0,
            ];
        }

        $piiFindings = [];
        $rawPii = $meta['piiFindings'] ?? null;
        if (is_array($rawPii)) {
            foreach ($rawPii as $entry) {
                if ($entry instanceof PiiFinding) {
                    $piiFindings[] = $entry->toArray();
                } elseif (is_array($entry)) {
                    $piiFindings[] = $entry;
                }
            }
        }

        return [
            'scan_id' => $scanId,
            'status' => $status,
            'progress' => $progress,
            'requires_password' => (bool) ($meta['passwordRequired'] ?? false),
            'original_filename' => is_string($meta['originalFilename'] ?? null) ? $meta['originalFilename'] : 'document',
            'preview_urls' => $previewUrls,
            'redacted_preview_urls' => $redactedPreviewUrls,
            'pii_findings' => $piiFindings,
            'result' => $result?->toArray(),
        ];
    }

    private function signedPreviewTtlMinutes(): int
    {
        $raw = config('ocr.routes.signed_preview_ttl_minutes', 15);

        return is_int($raw) || is_numeric($raw) ? max(1, (int) $raw) : 15;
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
}
