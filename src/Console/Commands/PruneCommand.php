<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Enums\RetentionPolicy;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Purges expired scratch workspaces and retention-expired Tier 3 documents.
 */
final class PruneCommand extends Command
{
    protected $signature = 'ocr:prune
        {--hours=24 : Delete orphaned scratch directories older than this many hours}
        {--dry-run : Report what would be deleted without removing files or records}';

    protected $description = 'Prune expired OCR scratch directories and retention-expired documents.';

    public function handle(ScratchFileManager $scratchFiles): int
    {
        $hoursRaw = $this->option('hours');
        $hours = is_numeric($hoursRaw) ? max(0, (int) $hoursRaw) : 24;
        $dryRun = (bool) $this->option('dry-run');

        $prunedScratch = $this->pruneScratch($scratchFiles, $hours, $dryRun);
        $prunedDocs = $this->pruneDocuments($dryRun);

        $prefix = $dryRun ? '[DRY RUN] ' : '';
        $this->components->info("{$prefix}Pruned {$prunedScratch} scratch director(ies) and {$prunedDocs} document(s).");

        return self::SUCCESS;
    }

    private function pruneScratch(ScratchFileManager $scratchFiles, int $hours, bool $dryRun): int
    {
        $base = $scratchFiles->resolveBasePath();
        if (! is_dir($base)) {
            return 0;
        }

        $cutoff = time() - ($hours * 3600);
        $entries = @scandir($base);
        if (! is_array($entries)) {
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

            if (! $dryRun) {
                $scratchFiles->cleanupDirectory($fullPath);
            }
            $pruned++;
        }

        return $pruned;
    }

    private function pruneDocuments(bool $dryRun): int
    {
        try {
            if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_documents')) {
                return 0;
            }
        } catch (\Throwable) {
            return 0;
        }

        $pruned = 0;
        $now = now();

        OcrDocument::query()
            ->where('retention_policy', '!=', RetentionPolicy::Permanent->value)
            ->whereNotNull('retain_until')
            ->where('retain_until', '<=', $now)
            ->chunkById(100, function ($documents) use ($dryRun, &$pruned): void {
                foreach ($documents as $document) {
                    if (! $dryRun) {
                        $disk = Storage::disk($document->disk);
                        foreach ([$document->original_path, $document->redacted_path, $document->searchable_pdf_path] as $path) {
                            if (is_string($path) && $path !== '' && $disk->exists($path)) {
                                $disk->delete($path);
                            }
                        }
                        $document->delete();
                    }
                    $pruned++;
                }
            });

        return $pruned;
    }
}
