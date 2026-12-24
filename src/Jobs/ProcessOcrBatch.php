<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Enums\BatchStatus;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Notifications\OcrBatchCompletedNotification;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Coordinates queued multi-document OCR batch processing on the dedicated OCR queue.
 */
final class ProcessOcrBatch implements ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 3;

    public int $timeout = 120;

    public int $backoff = 30;

    /**
     * @param  list<string>  $scanIds
     */
    public function __construct(
        public readonly string $batchId,
        public readonly array $scanIds,
        public readonly string $driver,
        public readonly string $profile = 'balanced',
        public readonly ?string $targetKey = null,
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
            (new WithoutOverlapping("anagnosis:batch:{$this->batchId}"))->releaseAfter(60)->expireAfter(600),
            new RateLimited('ocr'),
        ];
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        $tags = [
            'ocr',
            'ocr-batch',
            "driver:{$this->driver}",
            "batch:{$this->batchId}",
        ];

        if ($this->targetKey !== null && $this->targetKey !== '') {
            $tags[] = "target:{$this->targetKey}";
        }

        return $tags;
    }

    public function handle(): void
    {
        $batch = $this->findBatch();
        if ($batch !== null) {
            $batch->status = BatchStatus::Processing;
            $batch->total_files = count($this->scanIds);
            $batch->save();
        }

        foreach ($this->scanIds as $scanId) {
            dispatch(new ProcessOcrDocument(
                scanId: $scanId,
                driver: $this->driver,
                profile: $this->profile,
                targetKey: $this->targetKey,
                userId: $this->userId,
                batchId: $this->batchId,
            ));
        }

        if ($batch !== null && $this->scanIds === []) {
            $batch->status = BatchStatus::Completed;
            $batch->save();
            self::notifyBatchCompleted($batch);
        }
    }

    public static function recordScanOutcome(string $batchId, bool $succeeded): void
    {
        $completedBatch = null;

        try {
            $connection = OcrSchema::connection();
            if (! Schema::connection($connection)->hasTable('ocr_batches')) {
                return;
            }

            $completedBatch = DB::connection($connection)->transaction(static function () use ($batchId, $succeeded): ?OcrBatch {
                $batch = OcrBatch::query()->whereKey($batchId)->lockForUpdate()->first();
                if (! $batch instanceof OcrBatch) {
                    return null;
                }

                if ($succeeded) {
                    $batch->processed_files = $batch->processed_files + 1;
                } else {
                    $batch->failed_files = $batch->failed_files + 1;
                }

                $doneCount = $batch->processed_files + $batch->failed_files;
                $becameTerminal = false;

                if ($batch->total_files > 0 && $doneCount >= $batch->total_files && in_array($batch->status, [BatchStatus::Pending, BatchStatus::Processing], true)) {
                    $batch->status = $batch->failed_files >= $batch->total_files
                        ? BatchStatus::Failed
                        : ($batch->failed_files > 0 ? BatchStatus::ReadyForReview : BatchStatus::Completed);
                    $becameTerminal = true;
                }

                $batch->save();

                return $becameTerminal ? $batch : null;
            });
        } catch (\Throwable) {
            return;
        }

        if ($completedBatch instanceof OcrBatch) {
            self::notifyBatchCompleted($completedBatch);
        }
    }

    private static function notifyBatchCompleted(OcrBatch $batch): void
    {
        $resolver = config('ocr.notifications.batch_notifiable_resolver');
        if (! is_callable($resolver)) {
            return;
        }

        try {
            $resolved = $resolver($batch);
            if ($resolved === null) {
                return;
            }

            $notifiables = is_iterable($resolved) ? $resolved : [$resolved];
            $notification = new OcrBatchCompletedNotification(
                batchId: $batch->id,
                status: $batch->status,
                totalFiles: $batch->total_files,
                processedFiles: $batch->processed_files,
                failedFiles: $batch->failed_files,
                targetKey: $batch->target_key,
            );

            foreach ($notifiables as $notifiable) {
                if (! is_object($notifiable)) {
                    continue;
                }

                $notify = [$notifiable, 'notify'];
                if (is_callable($notify)) {
                    $notify($notification);
                }
            }
        } catch (\Throwable) {
            // Never let notification failures mask batch completion tracking.
        }
    }

    public function failed(\Throwable $e): void
    {
        $batch = $this->findBatch();
        if ($batch !== null) {
            $batch->status = BatchStatus::Failed;
            $metadata = is_array($batch->metadata) ? $batch->metadata : [];
            $metadata['last_error'] = (new LogRedactor)->redactString($e->getMessage());
            $batch->metadata = $metadata;
            $batch->save();
        }
    }

    private function findBatch(): ?OcrBatch
    {
        try {
            if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_batches')) {
                return null;
            }

            $batch = OcrBatch::query()->find($this->batchId);

            return $batch instanceof OcrBatch ? $batch : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
