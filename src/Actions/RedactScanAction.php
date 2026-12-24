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
     * Compute a deterministic SHA-256 hash covering all active redaction zones applicable to a page.
     *
     * Returns null when no zones apply to the page.
     *
     * @param  list<mixed>  $redactionZones
     */
    public static function hashZonesForPage(array $redactionZones, int $page): ?string
    {
        $entries = [];

        foreach ($redactionZones as $zone) {
            if (is_string($zone)) {
                $trimmed = trim($zone);
                if ($trimmed !== '') {
                    $entries[] = ['type' => 'term', 'value' => strtolower($trimmed)];
                }

                continue;
            }

            if ($zone instanceof BoundingBox) {
                if (self::isValidPositiveBbox($zone)) {
                    $clamped = $zone->clamp();
                    if (self::isValidPositiveBbox($clamped)) {
                        $entries[] = self::canonicalBboxEntry($clamped);
                    } else {
                        $entries[] = ['type' => 'opaque', 'value' => hash('sha256', self::formatCoord($zone->x).':'.self::formatCoord($zone->y).':'.self::formatCoord($zone->w).':'.self::formatCoord($zone->h))];
                    }
                } else {
                    $entries[] = ['type' => 'opaque', 'value' => 'invalid_bbox'];
                }

                continue;
            }

            if (! is_array($zone)) {
                continue;
            }

            $zonePage = self::extractZonePage($zone);
            if ($zonePage !== null && $zonePage !== $page) {
                continue;
            }

            $bbox = self::extractZoneBbox($zone);
            if ($bbox !== null && self::isValidPositiveBbox($bbox)) {
                $clamped = $bbox->clamp();
                if (self::isValidPositiveBbox($clamped)) {
                    $entries[] = self::canonicalBboxEntry($clamped);

                    continue;
                }
            }

            $encoded = json_encode($zone, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $entries[] = ['type' => 'opaque', 'value' => hash('sha256', is_string($encoded) ? $encoded : '')];
        }

        if ($entries === []) {
            return null;
        }

        $unique = [];
        foreach ($entries as $entry) {
            $key = json_encode($entry, JSON_THROW_ON_ERROR);
            $unique[$key] = $entry;
        }
        ksort($unique);

        return hash('sha256', json_encode(array_values($unique), JSON_THROW_ON_ERROR));
    }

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

        $existingZones = is_array($meta['redactionZones'] ?? null) ? array_values($meta['redactionZones']) : [];
        $validCount = 0;

        foreach ($boxes as $box) {
            $bbox = self::extractZoneBbox($box);
            if ($bbox !== null && self::isValidPositiveBbox($bbox) && self::isValidPositiveBbox($bbox->clamp())) {
                $validCount++;
            }
        }

        $allZones = [...$existingZones, ...$boxes];

        /** @var array<int, list<array{bbox: BoundingBox, color: array{int<0, 255>, int<0, 255>, int<0, 255>}}>> $boxesByPage */
        $boxesByPage = [];
        /** @var array<int, list<BoundingBox>> $burnedZonesByPage */
        $burnedZonesByPage = [];
        /** @var list<array{bbox: BoundingBox, color: array{int<0, 255>, int<0, 255>, int<0, 255>}}> $unscopedBoxes */
        $unscopedBoxes = [];

        foreach ($allZones as $zone) {
            if ($zone instanceof BoundingBox) {
                if (! self::isValidPositiveBbox($zone)) {
                    continue;
                }
                $clamped = $zone->clamp();
                if (! self::isValidPositiveBbox($clamped)) {
                    continue;
                }
                $unscopedBoxes[] = ['bbox' => $clamped, 'color' => [0, 0, 0]];

                continue;
            }

            if (! is_array($zone)) {
                continue;
            }

            $bbox = self::extractZoneBbox($zone);
            if ($bbox === null || ! self::isValidPositiveBbox($bbox)) {
                continue;
            }
            $clamped = $bbox->clamp();
            if (! self::isValidPositiveBbox($clamped)) {
                continue;
            }

            $color = $this->parseHexColor(is_string($zone['fill_color'] ?? null) ? $zone['fill_color'] : '#000000');
            $entry = ['bbox' => $clamped, 'color' => $color];
            $page = self::extractZonePage($zone);

            if ($page === null) {
                $unscopedBoxes[] = $entry;
            } else {
                $boxesByPage[$page][] = $entry;
                $burnedZonesByPage[$page][] = $clamped;
            }
        }

        $redactedPreviews = is_array($meta['redactedPreviews'] ?? null) ? $meta['redactedPreviews'] : [];
        $redactedPreviewHashes = is_array($meta['redactedPreviewHashes'] ?? null) ? $meta['redactedPreviewHashes'] : [];

        if ($unscopedBoxes !== []) {
            $maxPage = is_int($meta['pageCount'] ?? null) && $meta['pageCount'] > 0 ? $meta['pageCount'] : 1;
            foreach (array_keys($boxesByPage) as $pageKey) {
                if ($pageKey > $maxPage) {
                    $maxPage = $pageKey;
                }
            }
            foreach (array_keys($redactedPreviews) as $pageKey) {
                if (is_int($pageKey) && $pageKey > $maxPage) {
                    $maxPage = $pageKey;
                } elseif (is_string($pageKey) && ctype_digit($pageKey) && (int) $pageKey > $maxPage) {
                    $maxPage = (int) $pageKey;
                }
            }

            for ($pageNumber = 1; $pageNumber <= $maxPage; $pageNumber++) {
                foreach ($unscopedBoxes as $entry) {
                    $boxesByPage[$pageNumber][] = $entry;
                    $burnedZonesByPage[$pageNumber][] = $entry['bbox'];
                }
            }
        }

        ksort($boxesByPage);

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

            $pageZonesHash = self::hashZonesForPage($burnedZonesByPage[$pageNumber] ?? [], $pageNumber);
            if ($pageZonesHash !== null) {
                $redactedPreviewHashes[(string) $pageNumber] = $pageZonesHash;
            }

            if ($primaryRedactedPath === null) {
                $primaryRedactedPath = $redactedPath;
            }
        }

        $meta['redactedPreviews'] = $redactedPreviews;
        $meta['redactedPreviewHashes'] = $redactedPreviewHashes;
        if ($primaryRedactedPath !== null) {
            $meta['redactedPath'] = $primaryRedactedPath;
        }
        $meta['redactionZones'] = $allZones;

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

    /**
     * @param  array<array-key, mixed>  $zone
     */
    private static function extractZonePage(array $zone): ?int
    {
        if (is_int($zone['page'] ?? null) && $zone['page'] > 0) {
            return $zone['page'];
        }

        if (is_string($zone['page'] ?? null) && ctype_digit($zone['page']) && (int) $zone['page'] > 0) {
            return (int) $zone['page'];
        }

        if (is_int($zone['page_target'] ?? null) && $zone['page_target'] > 0) {
            return $zone['page_target'];
        }

        if (is_string($zone['page_target'] ?? null) && ctype_digit($zone['page_target']) && (int) $zone['page_target'] > 0) {
            return (int) $zone['page_target'];
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $zone
     */
    private static function extractZoneBbox(array $zone): ?BoundingBox
    {
        $rawBbox = $zone['bbox'] ?? null;
        if ($rawBbox instanceof BoundingBox) {
            return $rawBbox;
        }

        if (is_array($rawBbox)) {
            $bboxData = [];
            foreach ($rawBbox as $k => $v) {
                if (is_string($k)) {
                    $bboxData[$k] = $v;
                }
            }

            return BoundingBox::fromArray($bboxData);
        }

        if (isset($zone['x'], $zone['y'], $zone['w'], $zone['h'])) {
            $bboxData = [];
            foreach ($zone as $k => $v) {
                if (is_string($k)) {
                    $bboxData[$k] = $v;
                }
            }

            return BoundingBox::fromArray($bboxData);
        }

        return null;
    }

    private static function isValidPositiveBbox(BoundingBox $bbox): bool
    {
        return is_finite($bbox->x)
            && is_finite($bbox->y)
            && is_finite($bbox->w)
            && is_finite($bbox->h)
            && $bbox->w > 0.0
            && $bbox->h > 0.0;
    }

    /**
     * @return array{type: 'bbox', x: string, y: string, w: string, h: string}
     */
    private static function canonicalBboxEntry(BoundingBox $bbox): array
    {
        return [
            'type' => 'bbox',
            'x' => self::formatCoord($bbox->x),
            'y' => self::formatCoord($bbox->y),
            'w' => self::formatCoord($bbox->w),
            'h' => self::formatCoord($bbox->h),
        ];
    }

    private static function formatCoord(float $value): string
    {
        $formatted = sprintf('%.6F', $value);

        return $formatted === '-0.000000' ? '0.000000' : $formatted;
    }
}
