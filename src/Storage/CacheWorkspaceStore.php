<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Storage;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\OcrResult;

/**
 * Tier 1 zero-database scan workspace backed by Laravel's cache store.
 *
 * @api
 */
final class CacheWorkspaceStore implements WorkspaceStore
{
    public function __construct(
        private readonly CacheFactory $cacheFactory,
        private readonly ?string $storeName = null,
        private readonly ?string $prefix = null,
        private readonly ?int $ttlMinutes = null,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public function putScan(string $scanId, array $meta, ?OcrResult $result = null): void
    {
        $ttl = $this->expiresAt();
        $this->cache()->put($this->metaKey($scanId), $meta, $ttl);

        if ($result !== null) {
            $this->cache()->put($this->resultKey($scanId), $result->toArray(), $ttl);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getMeta(string $scanId): ?array
    {
        $meta = $this->cache()->get($this->metaKey($scanId));

        if (! is_array($meta)) {
            return null;
        }

        return $this->stringKeyedArray($meta);
    }

    public function getResult(string $scanId): ?OcrResult
    {
        $payload = $this->cache()->get($this->resultKey($scanId));

        if (! is_array($payload)) {
            return null;
        }

        return OcrResult::fromArray($this->stringKeyedArray($payload));
    }

    public function updateResult(string $scanId, OcrResult $result): void
    {
        $this->cache()->put($this->resultKey($scanId), $result->toArray(), $this->expiresAt());
    }

    public function putPagePreview(
        string $scanId,
        int $page,
        string $disk,
        string $path,
        string $mimeType,
        int $widthPx,
        int $heightPx,
        bool $redacted = false,
    ): void {
        $ttl = $this->expiresAt();

        $this->cache()->put(
            $this->pagePreviewKey($scanId, $page),
            [
                'disk' => $disk,
                'path' => $path,
                'mimeType' => $mimeType,
                'widthPx' => $widthPx,
                'heightPx' => $heightPx,
                'redacted' => $redacted,
            ],
            $ttl,
        );

        $pages = $this->getTrackedList($this->pageIndexKey($scanId));
        $pageKey = (string) $page;
        if (! in_array($pageKey, $pages, true)) {
            $pages[] = $pageKey;
            $this->cache()->put($this->pageIndexKey($scanId), $pages, $ttl);
        }
    }

    /**
     * @return array{disk: string, path: string, mimeType: string, widthPx: int, heightPx: int, redacted: bool}|null
     */
    public function getPagePreview(string $scanId, int $page): ?array
    {
        $data = $this->cache()->get($this->pagePreviewKey($scanId, $page));

        if (! is_array($data)) {
            return null;
        }

        return [
            'disk' => is_string($data['disk'] ?? null) ? $data['disk'] : 'local',
            'path' => is_string($data['path'] ?? null) ? $data['path'] : '',
            'mimeType' => is_string($data['mimeType'] ?? null) ? $data['mimeType'] : 'image/png',
            'widthPx' => is_int($data['widthPx'] ?? null) ? $data['widthPx'] : 0,
            'heightPx' => is_int($data['heightPx'] ?? null) ? $data['heightPx'] : 0,
            'redacted' => (bool) ($data['redacted'] ?? false),
        ];
    }

    /**
     * @param  array{disk: string, path: string, mimeType: string, page: int, bbox: array{x: float, y: float, w: float, h: float}|null}  $figure
     */
    public function putFigure(string $scanId, string $figureId, array $figure): void
    {
        $ttl = $this->expiresAt();
        $this->cache()->put($this->figureKey($scanId, $figureId), $figure, $ttl);

        $figures = $this->getTrackedList($this->figureIndexKey($scanId));
        if (! in_array($figureId, $figures, true)) {
            $figures[] = $figureId;
            $this->cache()->put($this->figureIndexKey($scanId), $figures, $ttl);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getFigure(string $scanId, string $figureId): ?array
    {
        $data = $this->cache()->get($this->figureKey($scanId, $figureId));

        return is_array($data) ? $this->stringKeyedArray($data) : null;
    }

    public function deleteScan(string $scanId): void
    {
        $cache = $this->cache();
        $meta = $this->getMeta($scanId);

        $trackedPages = $this->getTrackedList($this->pageIndexKey($scanId));
        $pageCount = is_int($meta['pageCount'] ?? null) ? $meta['pageCount'] : 0;

        for ($page = 1; $page <= $pageCount; $page++) {
            $cache->forget($this->pagePreviewKey($scanId, $page));
        }

        foreach ($trackedPages as $pageStr) {
            if (is_numeric($pageStr)) {
                $cache->forget($this->pagePreviewKey($scanId, (int) $pageStr));
            }
        }

        foreach ($this->getTrackedList($this->figureIndexKey($scanId)) as $figureId) {
            $cache->forget($this->figureKey($scanId, $figureId));
        }

        $cache->forget($this->pageIndexKey($scanId));
        $cache->forget($this->figureIndexKey($scanId));
        $cache->forget($this->metaKey($scanId));
        $cache->forget($this->resultKey($scanId));
    }

    public function metaKey(string $scanId): string
    {
        return "{$this->prefix()}:scan:{$scanId}:meta";
    }

    public function resultKey(string $scanId): string
    {
        return "{$this->prefix()}:scan:{$scanId}:result";
    }

    public function pagePreviewKey(string $scanId, int $page): string
    {
        return "{$this->prefix()}:scan:{$scanId}:page:{$page}:preview";
    }

    public function figureKey(string $scanId, string $figureId): string
    {
        return "{$this->prefix()}:scan:{$scanId}:figure:{$figureId}";
    }

    private function pageIndexKey(string $scanId): string
    {
        return "{$this->prefix()}:scan:{$scanId}:preview_pages";
    }

    private function figureIndexKey(string $scanId): string
    {
        return "{$this->prefix()}:scan:{$scanId}:figure_ids";
    }

    private function cache(): CacheRepository
    {
        $store = $this->storeName;
        if ($store === null && function_exists('config')) {
            $configured = config('ocr.workspace.cache_store');
            $store = is_string($configured) && $configured !== '' ? $configured : null;
        }

        return $this->cacheFactory->store($store);
    }

    private function prefix(): string
    {
        if ($this->prefix !== null && $this->prefix !== '') {
            return $this->prefix;
        }

        if (function_exists('config')) {
            $configured = config('ocr.workspace.cache_prefix', 'anagnosis');
            if (is_string($configured) && $configured !== '') {
                return $configured;
            }
        }

        return 'anagnosis';
    }

    private function expiresAt(): \DateTimeImmutable
    {
        $minutes = $this->ttlMinutes;
        if ($minutes === null && function_exists('config')) {
            $configured = config('ocr.workspace.ttl_minutes', 60);
            $minutes = is_int($configured) || is_numeric($configured) ? (int) $configured : 60;
        }

        $safeMinutes = max(1, $minutes ?? 60);

        return (new \DateTimeImmutable)->modify("+{$safeMinutes} minutes");
    }

    /**
     * @return list<string>
     */
    private function getTrackedList(string $key): array
    {
        $raw = $this->cache()->get($key);

        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
