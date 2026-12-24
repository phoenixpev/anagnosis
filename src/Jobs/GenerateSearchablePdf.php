<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Pdf\PurePhpSearchablePdfBuilder;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Generates and stores a searchable PDF 1.4 artifact from raster scan page previews
 * using PurePhpSearchablePdfBuilder (zero external binaries required).
 */
final class GenerateSearchablePdf implements ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 3;

    public int $timeout = 180;

    public int $backoff = 30;

    public function __construct(
        public readonly string $scanId,
        public readonly int $dpi = 300,
        public readonly ?string $userId = null,
    ) {
        $queueName = config('ocr.queues.queue', 'ocr');
        $this->onQueue(is_string($queueName) && $queueName !== '' ? $queueName : 'ocr');

        $connection = config('ocr.queues.connection');
        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection);
        }
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("anagnosis:searchable-pdf:{$this->scanId}"))->releaseAfter(60)->expireAfter(300),
            new RateLimited('ocr'),
        ];
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return [
            'ocr',
            'searchable-pdf',
            "scan:{$this->scanId}",
        ];
    }

    public function handle(
        WorkspaceStore $workspaceStore,
        PurePhpSearchablePdfBuilder $pdfBuilder,
        ScratchFileManager $scratchFiles,
    ): void {
        $meta = $workspaceStore->getMeta($this->scanId);
        $result = $workspaceStore->getResult($this->scanId);

        if ($meta === null || $result === null) {
            Log::warning('Searchable PDF job skipped because scan metadata or result is missing.', [
                'scan_id' => $this->scanId,
            ]);

            return;
        }

        $pageCount = max(count($result->pages), is_int($meta['pageCount'] ?? null) ? $meta['pageCount'] : 0);
        if ($pageCount === 0) {
            Log::warning('Searchable PDF job skipped because scan has no pages.', [
                'scan_id' => $this->scanId,
            ]);

            return;
        }

        $diskName = is_string($meta['disk'] ?? null) && $meta['disk'] !== ''
            ? $meta['disk']
            : (is_string(config('ocr.storage.temp_disk')) ? (string) config('ocr.storage.temp_disk') : 'local');
        $disk = Storage::disk($diskName);
        $targetPath = "anagnosis/scans/{$this->scanId}/searchable.pdf";

        $stored = $scratchFiles->withWorkspace(function (string $workspace) use (
            $workspaceStore,
            $pdfBuilder,
            $pageCount,
            $result,
            $disk,
            $targetPath,
        ): bool {
            /** @var array<int, string> $localImages */
            $localImages = [];

            for ($page = 1; $page <= $pageCount; $page++) {
                $preview = $workspaceStore->getPagePreview($this->scanId, $page);
                if ($preview === null || $preview['path'] === '') {
                    continue;
                }

                $previewDisk = Storage::disk($preview['disk']);
                if (! $previewDisk->exists($preview['path'])) {
                    continue;
                }

                $bytes = $previewDisk->get($preview['path']);
                if (! is_string($bytes) || $bytes === '') {
                    continue;
                }

                $ext = str_contains($preview['mimeType'], 'jpeg') ? 'jpg' : 'png';
                $localPath = $workspace.DIRECTORY_SEPARATOR."page-{$page}.{$ext}";
                if (@file_put_contents($localPath, $bytes, LOCK_EX) !== false) {
                    $localImages[$page] = $localPath;
                }
            }

            if ($localImages === []) {
                Log::warning('Searchable PDF job skipped because no raster page previews were available.', [
                    'scan_id' => $this->scanId,
                ]);

                return false;
            }

            $pdfBytes = $pdfBuilder->build($localImages, $result, $this->dpi);
            $disk->put($targetPath, $pdfBytes);

            return true;
        });

        if (! $stored) {
            return;
        }

        $meta['searchablePdfPath'] = $targetPath;
        $workspaceStore->putScan($this->scanId, $meta);

        $this->syncDocumentSearchablePath($targetPath);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('GenerateSearchablePdf job failed.', [
            'scan_id' => $this->scanId,
            'error' => (new LogRedactor)->redactString($e->getMessage()),
        ]);
    }

    private function syncDocumentSearchablePath(string $path): void
    {
        if (! Str::isUuid($this->scanId)) {
            return;
        }

        try {
            if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_documents')) {
                return;
            }

            OcrDocument::query()->whereKey($this->scanId)->update(['searchable_pdf_path' => $path]);
        } catch (\Throwable) {
            // Tier 1/2 apps run without ocr_documents migrated.
        }
    }
}
