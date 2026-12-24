<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Actions\CreateScanAction;
use Phoenixpev\Anagnosis\Enums\BatchStatus;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrBatch;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Bulk-ingests all supported documents in a directory synchronously or as a queued OcrBatch.
 */
final class IngestCommand extends Command
{
    /** @var list<string> */
    private const array SUPPORTED_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'bmp', 'gif', 'webp', 'tif', 'tiff', 'heic', 'heif', 'pdf',
    ];

    protected $signature = 'ocr:ingest
        {directory : Directory containing documents to ingest}
        {--target= : Optional target key to associate with ingested scans}
        {--batch : Create an OcrBatch record and dispatch queued batch processing}';

    protected $description = 'Bulk-ingest documents from a directory into Anagnosis OCR.';

    public function handle(
        CreateScanAction $createScanAction,
        FileSecurityValidator $securityValidator,
    ): int {
        $dirArg = $this->argument('directory');
        $rawDir = is_string($dirArg) ? trim($dirArg) : '';
        $realDir = $rawDir !== '' && ! str_contains($rawDir, "\0") ? realpath($rawDir) : false;

        if ($realDir === false || ! is_dir($realDir)) {
            $this->components->error("Ingest directory not found: {$rawDir}");

            return self::FAILURE;
        }

        $targetOption = $this->option('target');
        $targetKey = is_string($targetOption) && trim($targetOption) !== '' ? trim($targetOption) : null;
        $asBatch = (bool) $this->option('batch');
        $driver = is_string(config('ocr.default')) && trim((string) config('ocr.default')) !== ''
            ? trim((string) config('ocr.default'))
            : 'tesseract';
        $profile = is_string(config('ocr.default_profile')) && trim((string) config('ocr.default_profile')) !== ''
            ? trim((string) config('ocr.default_profile'))
            : 'balanced';

        $files = $this->collectFiles($realDir);
        if ($files === []) {
            $this->components->info('No supported documents found to ingest.');

            return self::SUCCESS;
        }

        $scanIds = [];
        $ingested = 0;
        $failed = 0;

        foreach ($files as $filePath) {
            try {
                $mime = $securityValidator->detectMagicMimeType($filePath);
                $uploadedFile = new UploadedFile(
                    path: $filePath,
                    originalName: basename($filePath),
                    mimeType: $mime,
                    error: null,
                    test: true,
                );

                $outcome = $createScanAction->execute([
                    'file' => $uploadedFile,
                    'driver' => $driver,
                    'profile' => $profile,
                    'target_key' => $targetKey,
                    'deferred' => $asBatch,
                ]);

                $scanId = $outcome['payload']['scan_id'] ?? null;
                if (is_string($scanId) && $scanId !== '') {
                    $scanIds[] = $scanId;
                }
                $ingested++;
            } catch (OcrException|\InvalidArgumentException $e) {
                $failed++;
                $this->components->warn('Skipped '.basename($filePath).': '.$e->getMessage());
            }
        }

        $batchId = null;
        if ($asBatch && $scanIds !== []) {
            if (Schema::connection(OcrSchema::connection())->hasTable('ocr_batches')) {
                $batch = new OcrBatch([
                    'status' => BatchStatus::Processing,
                    'total_files' => count($scanIds),
                    'processed_files' => 0,
                    'failed_files' => $failed,
                    'target_key' => $targetKey,
                    'metadata' => ['scan_ids' => $scanIds, 'source' => 'cli_ingest'],
                ]);
                $batch->save();
                $batchId = $batch->id;
            } else {
                $batchId = (string) Str::uuid();
            }

            dispatch(new ProcessOcrBatch(
                batchId: $batchId,
                scanIds: $scanIds,
                driver: $driver,
                profile: $profile,
                targetKey: $targetKey,
            ));
        }

        $suffix = $batchId !== null ? " (batch {$batchId})" : '';
        $this->components->info("Ingested {$ingested} file(s), {$failed} failed{$suffix}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function collectFiles(string $realDir): array
    {
        $entries = @scandir($realDir);
        if (! is_array($entries)) {
            return [];
        }

        sort($entries, SORT_NATURAL);
        $normBase = rtrim(str_replace('\\', '/', $realDir), '/').'/';
        if (PHP_OS_FAMILY === 'Windows') {
            $normBase = strtolower($normBase);
        }

        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (! in_array($ext, self::SUPPORTED_EXTENSIONS, true)) {
                continue;
            }

            $candidate = $realDir.DIRECTORY_SEPARATOR.$entry;
            if (is_link($candidate) || ! is_file($candidate)) {
                continue;
            }

            $realFile = realpath($candidate);
            if ($realFile === false) {
                continue;
            }

            $normFile = str_replace('\\', '/', $realFile);
            if (PHP_OS_FAMILY === 'Windows') {
                $normFile = strtolower($normFile);
            }

            if (str_starts_with($normFile, $normBase)) {
                $files[] = $realFile;
            }
        }

        return $files;
    }
}
