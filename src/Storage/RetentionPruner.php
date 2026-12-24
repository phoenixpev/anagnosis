<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Storage;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Enums\RetentionPolicy;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Enforces document retention policies (ephemeral, redacted_only, retain_days, permanent)
 * by safely deleting expired original and temporary storage artifacts.
 *
 * @api
 */
final class RetentionPruner
{
    public function __construct(
        private readonly LogRedactor $logRedactor = new LogRedactor,
    ) {}

    public function resolveRetainUntil(
        RetentionPolicy $policy,
        ?int $retainDays = null,
        ?\DateTimeInterface $from = null,
    ): ?CarbonImmutable {
        $base = $from !== null ? CarbonImmutable::instance($from) : CarbonImmutable::now();

        return match ($policy) {
            RetentionPolicy::Permanent => null,
            RetentionPolicy::Ephemeral, RetentionPolicy::RedactedOnly => $base,
            RetentionPolicy::RetainDays => $base->addDays(max(1, $retainDays ?? $this->defaultRetainDays())),
        };
    }

    /**
     * Enforce retention policy on a single OcrDocument record.
     *
     * @return array{policy: string, deleted_paths: list<string>, deleted_record: bool, failed_paths: list<string>}
     */
    public function applyToDocument(
        OcrDocument $document,
        ?\DateTimeInterface $now = null,
        bool $dryRun = false,
        bool $deleteRecordWhenExpired = true,
    ): array {
        $currentTime = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();
        $policy = $document->retention_policy;

        if ($policy === RetentionPolicy::Permanent) {
            return [
                'policy' => $policy->value,
                'deleted_paths' => [],
                'deleted_record' => false,
                'failed_paths' => [],
            ];
        }

        if ($policy === RetentionPolicy::RedactedOnly) {
            return $this->applyRedactedOnly($document, $dryRun);
        }

        $isDue = $this->isDocumentExpired($document, $policy, $currentTime);
        if (! $isDue) {
            return [
                'policy' => $policy->value,
                'deleted_paths' => [],
                'deleted_record' => false,
                'failed_paths' => [],
            ];
        }

        $disk = Storage::disk($document->disk);
        $targets = array_values(array_filter(
            [$document->original_path, $document->redacted_path, $document->searchable_pdf_path],
            static fn (?string $path): bool => $path !== null && $path !== '',
        ));

        $deleted = [];
        $failed = [];
        foreach ($targets as $path) {
            if (! $this->isSafeRelativePath($path)) {
                $failed[] = $path;

                continue;
            }

            if ($dryRun) {
                $deleted[] = $path;

                continue;
            }

            try {
                if (! $disk->exists($path) || $disk->delete($path)) {
                    $deleted[] = $path;
                } else {
                    $failed[] = $path;
                }
            } catch (\Throwable $e) {
                $failed[] = $path;
                Log::warning('RetentionPruner failed to delete artifact.', [
                    'document_id' => $document->id,
                    'error' => $this->logRedactor->redactString($e->getMessage()),
                ]);
            }
        }

        $deletedRecord = false;
        if (! $dryRun && $failed === []) {
            if ($deleteRecordWhenExpired) {
                $document->delete();
                $deletedRecord = true;
            } else {
                $document->forceFill([
                    'original_path' => null,
                    'redacted_path' => null,
                    'searchable_pdf_path' => null,
                ])->save();
            }
        } elseif ($dryRun && $deleteRecordWhenExpired) {
            $deletedRecord = true;
        }

        return [
            'policy' => $policy->value,
            'deleted_paths' => $deleted,
            'deleted_record' => $deletedRecord,
            'failed_paths' => $failed,
        ];
    }

    /**
     * Sweep all non-permanent OcrDocument rows in chunks and enforce their configured retention policies.
     *
     * @return array{pruned_documents: int, deleted_files: int, failed: int}
     */
    public function pruneExpired(
        bool $dryRun = false,
        ?\DateTimeInterface $now = null,
        int $chunkSize = 100,
    ): array {
        $prunedDocuments = 0;
        $deletedFiles = 0;
        $failed = 0;

        try {
            if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_documents')) {
                return ['pruned_documents' => 0, 'deleted_files' => 0, 'failed' => 0];
            }
        } catch (\Throwable $e) {
            Log::warning('RetentionPruner skipped sweep because ocr_documents table could not be checked.', [
                'error' => $this->logRedactor->redactString($e->getMessage()),
            ]);

            return ['pruned_documents' => 0, 'deleted_files' => 0, 'failed' => 1];
        }

        $currentTime = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();

        OcrDocument::query()
            ->where('retention_policy', '!=', RetentionPolicy::Permanent->value)
            ->chunkById(max(1, $chunkSize), function ($documents) use ($currentTime, $dryRun, &$prunedDocuments, &$deletedFiles, &$failed): void {
                foreach ($documents as $document) {
                    try {
                        $outcome = $this->applyToDocument($document, $currentTime, $dryRun);
                        if ($outcome['deleted_paths'] !== [] || $outcome['deleted_record']) {
                            $prunedDocuments++;
                        }
                        $deletedFiles += count($outcome['deleted_paths']);
                        $failed += count($outcome['failed_paths']);
                    } catch (\Throwable $e) {
                        $failed++;
                        Log::warning('RetentionPruner failed processing document.', [
                            'document_id' => $document->id,
                            'error' => $this->logRedactor->redactString($e->getMessage()),
                        ]);
                    }
                }
            });

        return [
            'pruned_documents' => $prunedDocuments,
            'deleted_files' => $deletedFiles,
            'failed' => $failed,
        ];
    }

    /**
     * Delete temporary files on a Flysystem disk older than $olderThanSeconds.
     *
     * @return array{deleted: int, failed: int}
     */
    public function pruneTempFiles(
        Filesystem $disk,
        string $directory,
        int $olderThanSeconds,
        bool $dryRun = false,
        ?\DateTimeInterface $now = null,
    ): array {
        if (! $this->isSafeRelativePath($directory)) {
            return ['deleted' => 0, 'failed' => 1];
        }

        $cutoff = ($now !== null ? $now->getTimestamp() : time()) - max(0, $olderThanSeconds);
        $deleted = 0;
        $failed = 0;

        try {
            $files = $disk->allFiles($directory);
        } catch (\Throwable $e) {
            Log::warning('RetentionPruner failed listing temp directory.', [
                'error' => $this->logRedactor->redactString($e->getMessage()),
            ]);

            return ['deleted' => 0, 'failed' => 1];
        }

        foreach ($files as $file) {
            if (! $this->isSafeRelativePath($file)) {
                $failed++;

                continue;
            }

            try {
                if ($disk->lastModified($file) > $cutoff) {
                    continue;
                }

                if ($dryRun || $disk->delete($file)) {
                    $deleted++;
                } else {
                    $failed++;
                }
            } catch (\Throwable) {
                $failed++;
            }
        }

        return ['deleted' => $deleted, 'failed' => $failed];
    }

    /**
     * @return array{policy: string, deleted_paths: list<string>, deleted_record: bool, failed_paths: list<string>}
     */
    private function applyRedactedOnly(OcrDocument $document, bool $dryRun): array
    {
        $originalPath = $document->original_path;
        if ($originalPath === null || $originalPath === '') {
            return [
                'policy' => RetentionPolicy::RedactedOnly->value,
                'deleted_paths' => [],
                'deleted_record' => false,
                'failed_paths' => [],
            ];
        }

        if (! $this->isSafeRelativePath($originalPath)) {
            return [
                'policy' => RetentionPolicy::RedactedOnly->value,
                'deleted_paths' => [],
                'deleted_record' => false,
                'failed_paths' => [$originalPath],
            ];
        }

        if ($dryRun) {
            return [
                'policy' => RetentionPolicy::RedactedOnly->value,
                'deleted_paths' => [$originalPath],
                'deleted_record' => false,
                'failed_paths' => [],
            ];
        }

        $disk = Storage::disk($document->disk);
        $deleted = [];
        $failed = [];

        try {
            if (! $disk->exists($originalPath) || $disk->delete($originalPath)) {
                $deleted[] = $originalPath;
                $document->forceFill(['original_path' => null])->save();
            } else {
                $failed[] = $originalPath;
            }
        } catch (\Throwable $e) {
            $failed[] = $originalPath;
            Log::warning('RetentionPruner failed deleting original file under redacted_only policy.', [
                'document_id' => $document->id,
                'error' => $this->logRedactor->redactString($e->getMessage()),
            ]);
        }

        return [
            'policy' => RetentionPolicy::RedactedOnly->value,
            'deleted_paths' => $deleted,
            'deleted_record' => false,
            'failed_paths' => $failed,
        ];
    }

    private function isDocumentExpired(OcrDocument $document, RetentionPolicy $policy, CarbonImmutable $now): bool
    {
        if ($document->retain_until !== null) {
            return $document->retain_until->lte($now);
        }

        if ($policy === RetentionPolicy::Ephemeral) {
            return true;
        }

        if ($policy === RetentionPolicy::RetainDays && $document->created_at !== null) {
            return CarbonImmutable::instance($document->created_at)
                ->addDays($this->defaultRetainDays())
                ->lte($now);
        }

        return false;
    }

    private function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0")) {
            return false;
        }

        $normalized = str_replace('\\', '/', $path);
        if (str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:/', $normalized) === 1) {
            return false;
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function defaultRetainDays(): int
    {
        if (! function_exists('config')) {
            return 30;
        }

        $val = config('ocr.storage.retention.retain_days', 30);

        return is_int($val) || is_numeric($val) ? max(1, (int) $val) : 30;
    }
}
