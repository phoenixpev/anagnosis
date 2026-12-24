<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Enums\BatchStatus;
use Phoenixpev\Anagnosis\Models\OcrBatch;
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
