<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;

/**
 * Immediately purges ephemeral scan metadata, results, stored files, and preview images.
 */
final class DeleteScanAction
{
    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
    ) {}

    public function execute(string $scanId): void
    {
        $meta = $this->workspaceStore->getMeta($scanId);

        if ($meta !== null) {
            $diskName = is_string($meta['disk'] ?? null) && $meta['disk'] !== ''
                ? $meta['disk']
                : $this->defaultTempDisk();
            $disk = Storage::disk($diskName);

            foreach (['originalPath', 'redactedPath', 'searchablePdfPath'] as $key) {
                $path = $meta[$key] ?? null;
                if (is_string($path) && $path !== '' && $disk->exists($path)) {
                    $disk->delete($path);
                }
            }

            $pageCount = is_int($meta['pageCount'] ?? null) ? $meta['pageCount'] : 0;
            for ($page = 1; $page <= $pageCount; $page++) {
                $preview = $this->workspaceStore->getPagePreview($scanId, $page);
                if ($preview !== null && $preview['path'] !== '') {
                    $previewDisk = Storage::disk($preview['disk']);
                    if ($previewDisk->exists($preview['path'])) {
                        $previewDisk->delete($preview['path']);
                    }
                }
            }

            $scanDirectory = 'anagnosis/scans/'.$scanId;
            if ($disk->directoryExists($scanDirectory)) {
                $disk->deleteDirectory($scanDirectory);
            }
        }

        $this->workspaceStore->deleteScan($scanId);
    }

    private function defaultTempDisk(): string
    {
        $disk = config('ocr.storage.temp_disk', 'local');

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }
}
