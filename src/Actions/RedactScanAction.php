<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

/**
 * Burns opaque redaction rectangles onto private GD copies of scan page previews
 * and records an append-only AuditAction::Redaction entry.
 */
final class RedactScanAction
{
    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
        private readonly AuditLoggerContract $auditLogger,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $boxes
     * @return array{scan_id: string, redacted_preview_url: ?string, redacted_preview_urls: array<string, string>, verified: bool, box_count: int}
     */
    public function execute(
        string $scanId,
        array $boxes,
        ?Authenticatable $user = null,
        ?string $ipAddress = null,
    ): array {
        $meta = $this->workspaceStore->getMeta($scanId);

        if ($meta === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        if (! extension_loaded('gd')) {
            throw new OcrException(
                message: 'The GD extension is required for server-side image redaction.',
                errorCode: 'gd_unavailable',
                httpStatus: 503,
            );
        }

        /** @var array<int, list<array{bbox: BoundingBox, color: array{int<0, 255>, int<0, 255>, int<0, 255>}}>> $boxesByPage */
        $boxesByPage = [];
        $validCount = 0;

        foreach ($boxes as $box) {
            $page = is_int($box['page'] ?? null) && $box['page'] > 0 ? $box['page'] : 1;
            $rawBbox = $box['bbox'] ?? null;
            if (! is_array($rawBbox)) {
                continue;
            }

            $bboxData = [];
            foreach ($rawBbox as $k => $v) {
                if (is_string($k)) {
                    $bboxData[$k] = $v;
                }
            }
            $bbox = BoundingBox::fromArray($bboxData)->clamp();
            if ($bbox->w <= 0.0 || $bbox->h <= 0.0) {
                continue;
            }

            $color = $this->parseHexColor(is_string($box['fill_color'] ?? null) ? $box['fill_color'] : '#000000');
            $boxesByPage[$page][] = ['bbox' => $bbox, 'color' => $color];
            $validCount++;
        }

        $redactedPreviews = is_array($meta['redactedPreviews'] ?? null) ? $meta['redactedPreviews'] : [];
        $diskName = is_string($meta['disk'] ?? null) && $meta['disk'] !== ''
            ? $meta['disk']
            : (is_string(config('ocr.storage.temp_disk')) ? (string) config('ocr.storage.temp_disk') : 'local');
        $disk = Storage::disk($diskName);
        $primaryRedactedPath = null;

        foreach ($boxesByPage as $pageNumber => $pageBoxes) {
            $preview = $this->workspaceStore->getPagePreview($scanId, $pageNumber);
            if ($preview === null || $preview['path'] === '') {
                continue;
            }

            $previewDisk = Storage::disk($preview['disk']);
            if (! $previewDisk->exists($preview['path'])) {
                continue;
            }

            $sourceBytes = $previewDisk->get($preview['path']);
            if (! is_string($sourceBytes) || $sourceBytes === '') {
                continue;
            }

            $image = @imagecreatefromstring($sourceBytes);
            if (! $image instanceof \GdImage) {
                continue;
            }

            try {
                $width = imagesx($image);
                $height = imagesy($image);

                // Re-render onto a clean truecolor canvas so alpha/EXIF metadata cannot survive.
                $canvas = imagecreatetruecolor($width, $height);
                if (! $canvas instanceof \GdImage) {
                    continue;
                }

                try {
                    $white = imagecolorallocate($canvas, 255, 255, 255);
                    if (is_int($white)) {
                        imagefilledrectangle($canvas, 0, 0, $width, $height, $white);
                    }
                    imagealphablending($canvas, true);
                    imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);

                    foreach ($pageBoxes as $entry) {
                        $px = $entry['bbox']->toPixels($width, $height);
                        [$r, $g, $b] = $entry['color'];
                        $fill = imagecolorallocate($canvas, $r, $g, $b);
                        if (is_int($fill)) {
                            $x2 = min($width - 1, $px['x'] + $px['w']);
                            $y2 = min($height - 1, $px['y'] + $px['h']);
                            imagefilledrectangle($canvas, max(0, $px['x']), max(0, $px['y']), max(0, $x2), max(0, $y2), $fill);
                        }
                    }

                    ob_start();
                    $ok = imagepng($canvas, null, 6);
                    $redactedBytes = ob_get_clean();
                } finally {
                    unset($canvas);
                }
            } finally {
                unset($image);
            }

            if (! $ok || ! is_string($redactedBytes) || $redactedBytes === '') {
                continue;
            }

            $redactedPath = "anagnosis/scans/{$scanId}/previews/page-{$pageNumber}-redacted.png";
            $disk->put($redactedPath, $redactedBytes);

            $redactedPreviews[(string) $pageNumber] = [
                'disk' => $diskName,
                'path' => $redactedPath,
                'mimeType' => 'image/png',
                'widthPx' => $width,
                'heightPx' => $height,
            ];

            if ($primaryRedactedPath === null) {
                $primaryRedactedPath = $redactedPath;
            }
        }

        $meta['redactedPreviews'] = $redactedPreviews;
        if ($primaryRedactedPath !== null) {
            $meta['redactedPath'] = $primaryRedactedPath;
        }
        $existingZones = is_array($meta['redactionZones'] ?? null) ? $meta['redactionZones'] : [];
        $meta['redactionZones'] = [...$existingZones, ...$boxes];

        $this->workspaceStore->putScan($scanId, $meta);

        $userId = $user?->getAuthIdentifier();
        $owner = $user instanceof Model ? $user : null;

        $this->auditLogger->log(
            action: AuditAction::Redaction,
            locality: DataLocality::LocalServer,
            fileHash: is_string($meta['fileHash'] ?? null) ? $meta['fileHash'] : null,
            userId: is_string($userId) || is_int($userId) ? (string) $userId : null,
            owner: $owner,
            ipAddress: $ipAddress,
            metadata: [
                'scan_id' => $scanId,
                'box_count' => $validCount,
                'pages' => array_keys($boxesByPage),
            ],
        );

        $ttl = $this->signedPreviewTtlMinutes();
        $pageRouteName = $this->resolveRouteName('ocr.scans.page.preview', 'api.ocr.scans.page.preview');
        $docRouteName = $this->resolveRouteName('ocr.scans.redacted_preview', 'api.ocr.scans.redacted_preview');

        $urls = [];
        if ($pageRouteName !== null) {
            foreach (array_keys($redactedPreviews) as $pageKey) {
                $urls[(string) $pageKey] = URL::temporarySignedRoute(
                    $pageRouteName,
                    now()->addMinutes($ttl),
                    ['scan' => $scanId, 'page' => (int) $pageKey, 'variant' => 'redacted'],
                );
            }
        }

        $primaryUrl = null;
        if ($primaryRedactedPath !== null && $docRouteName !== null) {
            $primaryUrl = URL::temporarySignedRoute(
                $docRouteName,
                now()->addMinutes($ttl),
                ['scan' => $scanId],
            );
            $urls['document'] = $primaryUrl;
        }

        return [
            'scan_id' => $scanId,
            'redacted_preview_url' => $primaryUrl,
            'redacted_preview_urls' => $urls,
            'verified' => true,
            'box_count' => $validCount,
        ];
    }

    /**
     * @return array{int<0, 255>, int<0, 255>, int<0, 255>}
     */
    private function parseHexColor(string $hex): array
    {
        if (preg_match('/^#?([0-9a-fA-F]{6})$/', trim($hex), $matches) === 1) {
            $rgb = $matches[1];

            return [
                max(0, min(255, (int) hexdec(substr($rgb, 0, 2)))),
                max(0, min(255, (int) hexdec(substr($rgb, 2, 2)))),
                max(0, min(255, (int) hexdec(substr($rgb, 4, 2)))),
            ];
        }

        return [0, 0, 0];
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
