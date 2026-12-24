<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Phoenixpev\Anagnosis\Jobs\ProcessWatchedFolderFile;

/**
 * Watches a local directory and dispatches ProcessWatchedFolderFile jobs for new documents.
 */
final class WatchCommand extends Command
{
    /** @var list<string> */
    private const array SUPPORTED_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'bmp', 'gif', 'webp', 'tif', 'tiff', 'heic', 'heif', 'pdf',
    ];

    protected $signature = 'ocr:watch
        {directory : Directory path to watch for incoming documents}
        {--once : Scan the directory once and exit}
        {--interval=5 : Polling interval in seconds when running continuously}
        {--driver= : OCR driver name (defaults to configured ocr.default)}
        {--processed-dir= : Optional directory to move successfully ingested files into}
        {--failed-dir= : Optional directory to move permanently failed files into}
        {--delete-source : Delete source files after successful ingestion}';

    protected $description = 'Watch a folder for incoming documents and queue OCR ingestion jobs.';

    public function handle(): int
    {
        $dirArg = $this->argument('directory');
        $rawDir = is_string($dirArg) ? trim($dirArg) : '';
        $realDir = $rawDir !== '' && ! str_contains($rawDir, "\0") ? realpath($rawDir) : false;

        if ($realDir === false || ! is_dir($realDir)) {
            $this->components->error("Watch directory not found: {$rawDir}");

            return self::FAILURE;
        }

        $driverOption = $this->option('driver');
        $driver = is_string($driverOption) && trim($driverOption) !== ''
            ? trim($driverOption)
            : (is_string(config('ocr.default')) ? (string) config('ocr.default') : 'tesseract');
        $intervalOption = $this->option('interval');
        $interval = is_numeric($intervalOption) ? max(1, (int) $intervalOption) : 5;
        $once = (bool) $this->option('once');
        $processedDirOption = $this->option('processed-dir');
        $processedDir = is_string($processedDirOption) && trim($processedDirOption) !== ''
            ? trim($processedDirOption)
            : null;
        $failedDirOption = $this->option('failed-dir');
        $failedDir = is_string($failedDirOption) && trim($failedDirOption) !== ''
            ? trim($failedDirOption)
            : null;
        $deleteSource = (bool) $this->option('delete-source');

        $shouldStop = false;
        if (! $once && function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $handler = static function () use (&$shouldStop): void {
                $shouldStop = true;
            };
            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGTERM, $handler);
        }

        /** @var array<string, true> $seen */
        $seen = [];

        do {
            $dispatched = $this->pollDirectory($realDir, $driver, $seen, $processedDir, $failedDir, $deleteSource);
            if ($dispatched > 0) {
                $this->components->info("Dispatched {$dispatched} watched folder job(s).");
            }

            if ($once) {
                break;
            }

            sleep($interval);
        } while (! $shouldStop);

        return self::SUCCESS;
    }

    /**
     * @param  array<string, true>  $seen
     */
    private function pollDirectory(
        string $realDir,
        string $driver,
        array &$seen,
        ?string $processedDir = null,
        ?string $failedDir = null,
        bool $deleteSource = false,
    ): int {
        $entries = @scandir($realDir);
        if (! is_array($entries)) {
            return 0;
        }

        $normBase = rtrim(str_replace('\\', '/', $realDir), '/').'/';
        if (PHP_OS_FAMILY === 'Windows') {
            $normBase = strtolower($normBase);
        }

        /** @var array<string, true> $activeFingerprints */
        $activeFingerprints = [];
        $dispatched = 0;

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

            if (! str_starts_with($normFile, $normBase)) {
                continue;
            }

            $mtime = @filemtime($realFile);
            $size = @filesize($realFile);
            $fingerprint = $realFile.'|'.($mtime !== false ? $mtime : 0).'|'.($size !== false ? $size : 0);
            $activeFingerprints[$fingerprint] = true;

            if (isset($seen[$fingerprint])) {
                continue;
            }

            dispatch(new ProcessWatchedFolderFile(
                filePath: $realFile,
                driver: $driver,
                processedDirectory: $processedDir,
                failedDirectory: $failedDir,
                deleteSource: $deleteSource,
                baseDirectory: $realDir,
            ));
            $dispatched++;
        }

        $seen = $activeFingerprints;

        return $dispatched;
    }
}
