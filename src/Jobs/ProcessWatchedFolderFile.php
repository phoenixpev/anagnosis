<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Phoenixpev\Anagnosis\Actions\CreateScanAction;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * Validates and ingests a single file discovered by `ocr:watch`, enforcing path containment,
 * magic-byte MIME verification, size/page/megapixel limits, and the optional AV hook before
 * atomically moving or deleting the source file. Zero shell execution.
 */
final class ProcessWatchedFolderFile implements ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 3;

    public int $timeout = 180;

    public int $backoff = 30;

    public function __construct(
        public readonly string $filePath,
        public readonly string $driver = 'tesseract',
        public readonly ?string $targetKey = null,
        public readonly ?string $templateId = 'auto',
        public readonly ?string $processedDirectory = null,
        public readonly ?string $failedDirectory = null,
        public readonly bool $deleteSource = false,
        public readonly ?string $userId = null,
        public readonly ?string $baseDirectory = null,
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
            (new WithoutOverlapping('anagnosis:watch:'.hash('sha256', $this->filePath)))->releaseAfter(60)->expireAfter(300),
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
            'watch-ingest',
            "driver:{$this->driver}",
        ];
    }

    public function handle(
        FileSecurityValidator $securityValidator,
        CreateScanAction $createScanAction,
    ): void {
        if ($this->filePath === '' || str_contains($this->filePath, "\0")) {
            Log::warning('Watched folder job rejected invalid file path.');

            return;
        }

        $realPath = realpath($this->filePath);
        if ($realPath === false || ! is_file($realPath) || is_link($this->filePath)) {
            return;
        }

        if ($this->baseDirectory !== null && $this->baseDirectory !== '' && ! $this->isContainedWithin($realPath, $this->baseDirectory)) {
            Log::warning('Watched folder job rejected file outside base directory.', [
                'file' => basename($this->filePath),
            ]);

            return;
        }

        try {
            $input = OcrDocumentInput::fromPath($realPath, basename($realPath));
            // Runs magic-byte MIME, size, page-count, megapixel, and optional AntivirusScanner hook checks.
            $verifiedMime = $securityValidator->validate($input);

            $uploadedFile = new UploadedFile(
                path: $realPath,
                originalName: basename($realPath),
                mimeType: $verifiedMime,
                error: null,
                test: true,
            );

            $createScanAction->execute([
                'file' => $uploadedFile,
                'driver' => $this->driver,
                'target_key' => $this->targetKey,
                'template_id' => $this->templateId ?? 'auto',
            ]);

            $this->finalizeSuccess($realPath);
        } catch (SecurityViolationException|UnsupportedFormatException $e) {
            Log::warning('Watched folder file failed security validation.', [
                'file' => basename($realPath),
                'error_code' => $e->errorCode,
                'error' => (new LogRedactor)->redactString($e->getMessage()),
            ]);
            $this->moveAtomically($realPath, $this->failedDirectory);
        } catch (\Throwable $e) {
            Log::error('Watched folder file ingestion failed.', [
                'file' => basename($realPath),
                'error' => (new LogRedactor)->redactString($e->getMessage()),
            ]);

            throw $e;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProcessWatchedFolderFile job failed.', [
            'file' => basename($this->filePath),
            'error' => (new LogRedactor)->redactString($e->getMessage()),
        ]);

        if ($this->filePath === '' || str_contains($this->filePath, "\0")) {
            return;
        }

        $realPath = realpath($this->filePath);
        if ($realPath === false || ! is_file($realPath) || is_link($this->filePath)) {
            return;
        }

        if ($this->baseDirectory !== null && $this->baseDirectory !== '' && ! $this->isContainedWithin($realPath, $this->baseDirectory)) {
            return;
        }

        $this->moveAtomically($realPath, $this->failedDirectory);
    }

    private function finalizeSuccess(string $realPath): void
    {
        if ($this->deleteSource) {
            @unlink($realPath);

            return;
        }

        if ($this->processedDirectory !== null && trim($this->processedDirectory) !== '') {
            $this->moveAtomically($realPath, $this->processedDirectory);
        }
    }

    private function moveAtomically(string $sourcePath, ?string $targetDirectory): void
    {
        if ($targetDirectory === null || trim($targetDirectory) === '' || ! is_file($sourcePath)) {
            return;
        }

        $cleanDir = rtrim(trim($targetDirectory), '\\/');
        if (str_contains($cleanDir, "\0")) {
            return;
        }

        if (! is_dir($cleanDir) && ! @mkdir($cleanDir, 0700, true) && ! is_dir($cleanDir)) {
            return;
        }

        $basename = basename($sourcePath);
        $destination = $cleanDir.DIRECTORY_SEPARATOR.$basename;

        if (file_exists($destination)) {
            $stem = pathinfo($basename, PATHINFO_FILENAME);
            $ext = pathinfo($basename, PATHINFO_EXTENSION);
            $suffix = '-'.bin2hex(random_bytes(4));
            $destination = $cleanDir.DIRECTORY_SEPARATOR.$stem.$suffix.($ext !== '' ? ".{$ext}" : '');
        }

        if (! @rename($sourcePath, $destination)) {
            if (@copy($sourcePath, $destination)) {
                @unlink($sourcePath);
            }
        }
    }

    private function isContainedWithin(string $realFilePath, string $baseDirectory): bool
    {
        $realBase = realpath($baseDirectory);
        if ($realBase === false || ! is_dir($realBase)) {
            return false;
        }

        $normBase = rtrim(str_replace('\\', '/', $realBase), '/').'/';
        $normFile = str_replace('\\', '/', $realFilePath);

        if (PHP_OS_FAMILY === 'Windows') {
            $normBase = strtolower($normBase);
            $normFile = strtolower($normFile);
        }

        return str_starts_with($normFile, $normBase);
    }
}
