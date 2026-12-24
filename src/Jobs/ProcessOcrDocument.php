<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Jobs;

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Actions\CreateScanAction;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\PdfTextLayerMode;
use Phoenixpev\Anagnosis\Events\OcrFailed;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * Queued OCR processing job bound to `config('ocr.queues.queue')` with overlap,
 * rate-limit middleware, Horizon tags, and WorkspaceStore progress updates.
 */
final class ProcessOcrDocument implements ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 3;

    public int $timeout = 180;

    public int $backoff = 30;

    /**
     * @param  list<string>  $languages
     * @param  array<string, mixed>  $preprocessOverrides
     */
    public function __construct(
        public readonly string $scanId,
        public readonly string $driver,
        public readonly string $profile = 'balanced',
        public readonly array $languages = [],
        public readonly string $pdfTextLayerMode = 'skip',
        public readonly ?string $targetKey = null,
        public readonly ?string $templateId = 'auto',
        public readonly ?string $fixtureKey = null,
        public readonly array $preprocessOverrides = [],
        public readonly ?string $userId = null,
        private readonly ?string $encryptedPdfPassword = null,
        public readonly ?string $batchId = null,
    ) {
        $queueName = config('ocr.queues.queue', 'ocr');
        $this->onQueue(is_string($queueName) && $queueName !== '' ? $queueName : 'ocr');

        $connection = config('ocr.queues.connection');
        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection);
        }
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("anagnosis:scan:{$this->scanId}"))->releaseAfter(60)->expireAfter(300),
            new RateLimited('ocr'),
        ];
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        $tags = [
            'ocr',
            "driver:{$this->driver}",
        ];

        if ($this->targetKey !== null && $this->targetKey !== '') {
            $tags[] = "target:{$this->targetKey}";
        }

        return $tags;
    }

    public function handle(
        WorkspaceStore $workspaceStore,
        CreateScanAction $createScanAction,
        ScratchFileManager $scratchFiles,
    ): void {
        $meta = $workspaceStore->getMeta($this->scanId);
        if ($meta === null) {
            Log::warning('OCR queued scan metadata missing; skipping job.', [
                'scan_id' => $this->scanId,
                'driver' => $this->driver,
                'batch_id' => $this->batchId,
            ]);

            if ($this->batchId !== null && $this->batchId !== '') {
                ProcessOcrBatch::recordScanOutcome($this->batchId, false);
            }

            return;
        }

        if (($meta['status'] ?? null) === 'completed') {
            return;
        }

        $pageCount = is_int($meta['pageCount'] ?? null) ? max(1, $meta['pageCount']) : 1;
        $meta['status'] = 'processing';
        $meta['progress'] = ['processed_pages' => 0, 'total_pages' => $pageCount, 'percent' => 10];
        $workspaceStore->putScan($this->scanId, $meta);

        $diskName = is_string($meta['disk'] ?? null) && $meta['disk'] !== ''
            ? $meta['disk']
            : (is_string(config('ocr.storage.temp_disk')) ? (string) config('ocr.storage.temp_disk') : 'local');
        $disk = Storage::disk($diskName);

        $storagePaths = [];
        if (is_string($meta['originalPath'] ?? null) && $meta['originalPath'] !== '') {
            $storagePaths[] = $meta['originalPath'];
        }
        if (is_array($meta['extraPaths'] ?? null)) {
            foreach ($meta['extraPaths'] as $extraPath) {
                if (is_string($extraPath) && $extraPath !== '') {
                    $storagePaths[] = $extraPath;
                }
            }
        }

        if ($storagePaths === []) {
            $batchOutcomeRecorded = ($meta['batchOutcomeRecorded'] ?? false) === true;
            $meta['status'] = 'failed';
            $meta['lastError'] = 'No source file paths were recorded for this scan.';
            if ($this->batchId !== null && $this->batchId !== '' && ! $batchOutcomeRecorded) {
                $meta['batchOutcomeRecorded'] = true;
            }
            $workspaceStore->putScan($this->scanId, $meta);

            Log::warning('OCR queued scan has no stored source file paths.', [
                'scan_id' => $this->scanId,
                'driver' => $this->driver,
                'batch_id' => $this->batchId,
            ]);

            if ($this->batchId !== null && $this->batchId !== '' && ! $batchOutcomeRecorded) {
                ProcessOcrBatch::recordScanOutcome($this->batchId, false);
            }

            return;
        }

        $originalFilename = is_string($meta['originalFilename'] ?? null) ? $meta['originalFilename'] : 'document';
        $owner = $this->resolveOwnerModel($meta);

        $scratchFiles->withWorkspace(function (string $workspace) use (
            $disk,
            $storagePaths,
            $originalFilename,
            $meta,
            $owner,
            $createScanAction,
            $workspaceStore,
        ): void {
            $localFiles = [];
            $missingCount = 0;

            foreach ($storagePaths as $index => $storagePath) {
                if (! $disk->exists($storagePath)) {
                    $missingCount++;

                    continue;
                }

                $readStream = $disk->readStream($storagePath);
                if (! is_resource($readStream)) {
                    $missingCount++;

                    continue;
                }

                $ext = pathinfo($storagePath, PATHINFO_EXTENSION);
                $safeExt = $ext !== '' ? $ext : 'bin';
                $localPath = $workspace.DIRECTORY_SEPARATOR.'input-'.($index + 1).".{$safeExt}";
                $writeStream = @fopen($localPath, 'wb');
                if ($writeStream === false) {
                    fclose($readStream);

                    throw new \RuntimeException('Unable to open temporary scratch file for OCR processing.');
                }

                try {
                    $copied = @stream_copy_to_stream($readStream, $writeStream);
                } finally {
                    fclose($writeStream);
                    fclose($readStream);
                }

                if ($copied === false || $copied <= 0) {
                    $missingCount++;
                    @unlink($localPath);

                    continue;
                }

                $localFiles[] = [
                    'path' => $localPath,
                    'originalFilename' => $index === 0 ? $originalFilename : basename($storagePath),
                ];
            }

            if ($missingCount > 0) {
                Log::warning('One or more stored OCR source files were missing or unreadable.', [
                    'scan_id' => $this->scanId,
                    'driver' => $this->driver,
                    'missing_count' => $missingCount,
                    'batch_id' => $this->batchId,
                ]);
            }

            if ($localFiles === []) {
                throw new \RuntimeException('Stored OCR source files could not be materialized.');
            }

            $pdfPassword = null;
            if ($this->encryptedPdfPassword !== null && $this->encryptedPdfPassword !== '') {
                $pdfPassword = Crypt::decryptString($this->encryptedPdfPassword);
            }

            $createScanAction->runScan(
                scanId: $this->scanId,
                meta: $meta,
                localFiles: $localFiles,
                driverName: $this->driver,
                profile: OcrProfile::tryFrom($this->profile) ?? OcrProfile::Balanced,
                languages: $this->languages,
                pdfTextLayerMode: PdfTextLayerMode::tryFrom($this->pdfTextLayerMode) ?? PdfTextLayerMode::Skip,
                pdfPassword: $pdfPassword,
                targetKey: $this->targetKey,
                templateId: $this->templateId,
                fixtureKey: $this->fixtureKey,
                preprocessOverrides: $this->preprocessOverrides,
                owner: $owner,
                userId: $this->userId,
                ipAddress: null,
            );

            if ($this->batchId !== null && $this->batchId !== '') {
                $freshMeta = $workspaceStore->getMeta($this->scanId);
                if ($freshMeta === null || ($freshMeta['batchOutcomeRecorded'] ?? false) !== true) {
                    if ($freshMeta !== null) {
                        $freshMeta['batchOutcomeRecorded'] = true;
                        $workspaceStore->putScan($this->scanId, $freshMeta);
                    }
                    ProcessOcrBatch::recordScanOutcome($this->batchId, true);
                }
            }
        });
    }

    /**
     * Prevent encrypted PDF passwords from appearing in debug dumps or error traces.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'scanId' => $this->scanId,
            'batchId' => $this->batchId,
            'driver' => $this->driver,
            'profile' => $this->profile,
            'targetKey' => $this->targetKey,
            'templateId' => $this->templateId,
            'encryptedPdfPassword' => $this->encryptedPdfPassword !== null ? LogRedactor::REDACTED : null,
        ];
    }

    public function failed(\Throwable $e): void
    {
        $redactedMessage = (new LogRedactor)->redactString($e->getMessage());
        $alreadyFailed = false;
        $batchOutcomeRecorded = false;

        try {
            $workspaceStore = Container::getInstance()->make(WorkspaceStore::class);
            $meta = $workspaceStore->getMeta($this->scanId);
            if ($meta !== null) {
                $alreadyFailed = ($meta['status'] ?? null) === 'failed';
                $batchOutcomeRecorded = ($meta['batchOutcomeRecorded'] ?? false) === true;
                $meta['status'] = 'failed';
                $meta['lastError'] = $redactedMessage;
                if ($this->batchId !== null && $this->batchId !== '' && ! $batchOutcomeRecorded) {
                    $meta['batchOutcomeRecorded'] = true;
                }
                $workspaceStore->putScan($this->scanId, $meta);
            }
        } catch (\Throwable) {
            // Preserve the original failure flow if the workspace store is unavailable.
        }

        if (! $alreadyFailed) {
            OcrFailed::dispatch($this->scanId, $this->driver, 'job_failed', $redactedMessage, $this->userId);
        }

        if ($this->batchId !== null && $this->batchId !== '' && ! $batchOutcomeRecorded) {
            ProcessOcrBatch::recordScanOutcome($this->batchId, false);
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function resolveOwnerModel(array $meta): ?Model
    {
        $ownerType = $meta['ownerType'] ?? null;
        $ownerId = $meta['ownerId'] ?? null;

        if (! is_string($ownerType) || $ownerType === '' || (! is_string($ownerId) && ! is_int($ownerId))) {
            return null;
        }

        $resolvedClass = Relation::getMorphedModel($ownerType) ?? $ownerType;

        if (! class_exists($resolvedClass) || ! is_subclass_of($resolvedClass, Model::class)) {
            return null;
        }

        $model = $resolvedClass::query()->find($ownerId);

        return $model instanceof Model ? $model : null;
    }
}
