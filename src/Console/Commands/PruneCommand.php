<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Enums\RetentionPolicy;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Purges expired scratch workspaces, orphaned Tier 1 scan directories, and retention-expired Tier 3 documents.
 */
final class PruneCommand extends Command
{
    protected $signature = 'ocr:prune
        {--hours=24 : Delete orphaned scratch and Tier 1 scan directories older than this many hours}
        {--dry-run : Report what would be deleted without removing files or records}';

    protected $description = 'Prune expired OCR scratch directories, Tier 1 scan files, and retention-expired documents.';

    public function handle(ScratchFileManager $scratchFiles, WorkspaceStore $workspaceStore): int
    {
        $hoursRaw = $this->option('hours');
        $hours = is_numeric($hoursRaw) ? max(0, (int) $hoursRaw) : 24;
        $dryRun = (bool) $this->option('dry-run');
        $failed = 0;

        $prunedScratch = $this->pruneScratch($scratchFiles, $hours, $dryRun, $failed);
        $prunedScans = $this->pruneTier1Scans($workspaceStore, $hours, $dryRun, $failed);
        $prunedDocs = $this->pruneDocuments($dryRun, $failed);

        Log::info('OCR prune completed.', [
            'dry_run' => $dryRun,
            'hours' => $hours,
            'pruned_scratch' => $prunedScratch,
            'pruned_scans' => $prunedScans,
            'pruned_documents' => $prunedDocs,
            'failed' => $failed,
        ]);

        $prefix = $dryRun ? '[DRY RUN] ' : '';
        $this->components->info(
            "{$prefix}Pruned {$prunedScratch} scratch director(ies), {$prunedScans} scan director(ies), and {$prunedDocs} document(s).",
        );

        if ($failed > 0) {
            $this->components->warn("Encountered {$failed} error(s) while pruning; check logs for details.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function pruneScratch(ScratchFileManager $scratchFiles, int $hours, bool $dryRun, int &$failed): int
    {
        $base = $scratchFiles->resolveBasePath();
        if (! is_dir($base)) {
            return 0;
        }

        $cutoff = time() - ($hours * 3600);
        $entries = @scandir($base);
        if (! is_array($entries)) {
            $failed++;
            Log::warning('Unable to scan OCR scratch base directory during prune.');

            return 0;
        }

        $pruned = 0;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $fullPath = rtrim($base, '\\/').DIRECTORY_SEPARATOR.$entry;
            if (! is_dir($fullPath)) {
                continue;
            }

            $mtime = @filemtime($fullPath);
            if ($mtime === false || $mtime > $cutoff) {
                continue;
            }

            if ($dryRun) {
                $pruned++;
            } elseif ($scratchFiles->cleanupDirectory($fullPath)) {
                $pruned++;
            } else {
                $failed++;
                Log::warning('Failed to delete expired OCR scratch directory.', [
                    'directory' => $entry,
                ]);
            }
        }

        return $pruned;
    }

    private function pruneTier1Scans(WorkspaceStore $workspaceStore, int $hours, bool $dryRun, int &$failed): int
    {
        $diskName = config('ocr.storage.temp_disk', 'local');
        $disk = Storage::disk(is_string($diskName) && $diskName !== '' ? $diskName : 'local');
        $hasDocumentsTable = false;

        try {
            $hasDocumentsTable = Schema::connection(OcrSchema::connection())->hasTable('ocr_documents');
        } catch (\Throwable $e) {
            // Fail safe: skip deleting scan dirs when DB state cannot be verified so Tier 3 files survive outages.
            $failed++;
            Log::warning('Skipping Tier 1 scan directory prune because ocr_documents table could not be checked.', [
                'error' => (new LogRedactor)->redactString($e->getMessage()),
            ]);

            return 0;
        }

        try {
            $scanDirs = $disk->directories('anagnosis/scans');
        } catch (\Throwable $e) {
            $failed++;
            Log::warning('Failed to list anagnosis/scans directories during prune.', [
                'error' => (new LogRedactor)->redactString($e->getMessage()),
            ]);

            return 0;
        }

        $cutoff = time() - ($hours * 3600);
        $pruned = 0;

        foreach ($scanDirs as $scanDir) {
            $scanId = basename($scanDir);
            if ($scanId === '' || $scanId === '.' || $scanId === '..') {
                continue;
            }

            try {
                if ($hasDocumentsTable && Str::isUuid($scanId) && OcrDocument::query()->whereKey($scanId)->exists()) {
                    continue;
                }

                if ($workspaceStore->getMeta($scanId) !== null) {
                    continue;
                }

                $files = $disk->allFiles($scanDir);
                $newestMtime = null;

                foreach ($files as $file) {
                    $fileMtime = $disk->lastModified($file);
                    if ($newestMtime === null || $fileMtime > $newestMtime) {
                        $newestMtime = $fileMtime;
                    }
                }

                if ($newestMtime === null) {
                    $localDir = $disk->path($scanDir);
                    if (is_dir($localDir)) {
                        $dirMtime = @filemtime($localDir);
                        $newestMtime = $dirMtime !== false ? $dirMtime : null;
                    }
                }

                if ($newestMtime === null || $newestMtime > $cutoff) {
                    continue;
                }

                if ($dryRun) {
                    $pruned++;
                } elseif ($disk->deleteDirectory($scanDir)) {
                    $pruned++;
                } else {
                    $failed++;
                    Log::warning('Failed to delete expired Tier 1 scan directory.', [
                        'scan_id' => $scanId,
                    ]);
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('Error pruning Tier 1 scan directory.', [
                    'scan_id' => $scanId,
                    'error' => (new LogRedactor)->redactString($e->getMessage()),
                ]);
            }
        }

        return $pruned;
    }

    private function pruneDocuments(bool $dryRun, int &$failed): int
    {
        try {
            if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_documents')) {
                return 0;
            }
        } catch (\Throwable $e) {
            $failed++;
            Log::warning('Skipping Tier 3 document prune because ocr_documents table could not be checked.', [
                'error' => (new LogRedactor)->redactString($e->getMessage()),
            ]);

            return 0;
        }

        $pruned = 0;
        $now = now();

        OcrDocument::query()
            ->where('retention_policy', '!=', RetentionPolicy::Permanent->value)
            ->whereNotNull('retain_until')
            ->where('retain_until', '<=', $now)
            ->chunkById(100, function ($documents) use ($dryRun, &$pruned, &$failed): void {
                foreach ($documents as $document) {
                    try {
                        if (! $dryRun) {
                            $disk = Storage::disk($document->disk);
                            foreach ([$document->original_path, $document->redacted_path, $document->searchable_pdf_path] as $path) {
                                if (is_string($path) && $path !== '' && $disk->exists($path) && ! $disk->delete($path)) {
                                    $failed++;
                                    Log::warning('Failed to delete expired OCR document artifact.', [
                                        'document_id' => $document->id,
                                    ]);
                                }
                            }
                            $document->delete();
                        }
                        $pruned++;
                    } catch (\Throwable $e) {
                        $failed++;
                        Log::error('Failed to prune expired OCR document record.', [
                            'document_id' => $document->id,
                            'error' => (new LogRedactor)->redactString($e->getMessage()),
                        ]);
                    }
                }
            });

        return $pruned;
    }
}
