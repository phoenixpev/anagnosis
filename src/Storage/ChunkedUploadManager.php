<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Storage;

use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;

/**
 * Resumable chunked upload manager with UUID-isolated workspaces, strict path-traversal
 * guards, cumulative max_chunk_total_kb enforcement, magic-byte MIME validation on assembly,
 * and guaranteed finally cleanup.
 *
 * @api
 */
final class ChunkedUploadManager
{
    private const int MAX_CHUNK_INDEX = 10_000;

    private readonly string $basePath;

    public function __construct(
        ?string $basePath = null,
        private readonly FileSecurityValidator $securityValidator = new FileSecurityValidator,
        private readonly ?int $maxTotalKb = null,
    ) {
        if ($basePath !== null && trim($basePath) !== '') {
            $this->basePath = rtrim($basePath, '\\/');
        } elseif (function_exists('config') && is_string(config('ocr.storage.scratch_path')) && trim((string) config('ocr.storage.scratch_path')) !== '') {
            $this->basePath = rtrim((string) config('ocr.storage.scratch_path'), '\\/').DIRECTORY_SEPARATOR.'chunks';
        } else {
            $this->basePath = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'anagnosis-chunks';
        }
    }

    /**
     * @return array{upload_id: string, expires_at: string}
     */
    public function initiate(
        ?int $expectedTotalBytes = null,
        ?string $originalFilename = null,
        ?string $ownerId = null,
        int $ttlMinutes = 60,
    ): array {
        $maxBytes = $this->maxTotalBytes();
        if ($expectedTotalBytes !== null && $expectedTotalBytes > $maxBytes) {
            throw new SecurityViolationException(
                'Declared upload size exceeds the maximum allowed chunked upload limit.',
                'chunk_total_size_exceeded',
                ['max_chunk_total_kb' => intdiv($maxBytes, 1024)],
            );
        }

        $this->ensureBaseDirectory();
        $uploadId = (string) Str::uuid();
        $dir = $this->basePath.DIRECTORY_SEPARATOR.$uploadId;
        $chunksDir = $dir.DIRECTORY_SEPARATOR.'parts';

        if (! @mkdir($chunksDir, 0700, true) && ! is_dir($chunksDir)) {
            throw new SecurityViolationException('Unable to create isolated chunked upload directory.', 'chunk_dir_unavailable');
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($dir, 0700);
            @chmod($chunksDir, 0700);
        }

        $expiresAt = (new \DateTimeImmutable)->modify('+'.max(1, $ttlMinutes).' minutes')->format(\DateTimeInterface::ATOM);
        $meta = [
            'upload_id' => $uploadId,
            'owner_id' => $ownerId,
            'expected_total_bytes' => $expectedTotalBytes,
            'original_filename' => $originalFilename !== null ? basename($originalFilename) : null,
            'expires_at' => $expiresAt,
            'created_at' => (new \DateTimeImmutable)->format(\DateTimeInterface::ATOM),
        ];

        $this->writeMeta($dir, $meta);

        return [
            'upload_id' => $uploadId,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @return array{upload_id: string, chunk_index: int, received_bytes: int, total_chunks: int}
     */
    public function appendChunk(
        string $uploadId,
        int $chunkIndex,
        string $chunkBytes,
        ?string $ownerId = null,
    ): array {
        if ($chunkIndex < 0 || $chunkIndex > self::MAX_CHUNK_INDEX) {
            throw new SecurityViolationException('Chunk index is out of valid bounds.', 'invalid_chunk_index');
        }

        $dir = $this->resolveUploadDirectory($uploadId);
        $meta = $this->readMeta($dir);
        $this->assertOwner($meta, $ownerId);

        $chunksDir = $dir.DIRECTORY_SEPARATOR.'parts';
        if (! is_dir($chunksDir)) {
            throw new SecurityViolationException('Upload chunk workspace is missing.', 'chunk_dir_unavailable');
        }

        $partPath = $chunksDir.DIRECTORY_SEPARATOR.sprintf('%06d.part', $chunkIndex);
        $existingPartSize = is_file($partPath) ? (int) (@filesize($partPath) ?: 0) : 0;
        $currentTotal = $this->sumPartsBytes($chunksDir);
        $projectedTotal = $currentTotal - $existingPartSize + strlen($chunkBytes);
        $maxBytes = $this->maxTotalBytes();

        if ($projectedTotal > $maxBytes) {
            $this->deleteDirectory($dir);

            throw new SecurityViolationException(
                'Chunked upload exceeded max_chunk_total_kb limit and was aborted.',
                'chunk_total_size_exceeded',
                ['max_chunk_total_kb' => intdiv($maxBytes, 1024)],
            );
        }

        if (@file_put_contents($partPath, $chunkBytes, LOCK_EX) === false) {
            throw new OcrException('Failed to persist uploaded chunk.', 'chunk_write_failed', 500);
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($partPath, 0600);
        }

        $parts = $this->listPartFiles($chunksDir);

        return [
            'upload_id' => $uploadId,
            'chunk_index' => $chunkIndex,
            'received_bytes' => $projectedTotal,
            'total_chunks' => count($parts),
        ];
    }

    /**
     * Assemble chunks in order, validate magic-byte MIME type, move to destination,
     * and always remove the temporary UUID upload directory in finally.
     *
     * @param  list<string>|null  $allowedMimeTypes
     * @return array{path: string, mime_type: string, size_bytes: int, file_hash: string}
     */
    public function assemble(
        string $uploadId,
        string $destinationPath,
        ?string $ownerId = null,
        ?array $allowedMimeTypes = null,
    ): array {
        if ($destinationPath === '' || str_contains($destinationPath, "\0")) {
            throw new SecurityViolationException('Invalid destination path for chunk assembly.', 'invalid_destination_path');
        }

        $dir = $this->resolveUploadDirectory($uploadId);

        try {
            $meta = $this->readMeta($dir);
            $this->assertOwner($meta, $ownerId);

            $chunksDir = $dir.DIRECTORY_SEPARATOR.'parts';
            $parts = $this->listPartFiles($chunksDir);
            if ($parts === []) {
                throw new SecurityViolationException('No chunks found to assemble.', 'chunk_assembly_empty');
            }

            $assembledTemp = $dir.DIRECTORY_SEPARATOR.'assembled.bin';
            $maxBytes = $this->maxTotalBytes();
            $totalBytes = 0;

            $out = @fopen($assembledTemp, 'wb');
            if ($out === false) {
                throw new OcrException('Failed to open temporary file for chunk assembly.', 'chunk_assembly_failed', 500);
            }

            try {
                foreach ($parts as $partPath) {
                    $in = @fopen($partPath, 'rb');
                    if ($in === false) {
                        throw new OcrException('Failed to read uploaded chunk during assembly.', 'chunk_assembly_failed', 500);
                    }

                    try {
                        while (! feof($in)) {
                            $buf = fread($in, 65_536);
                            if ($buf === false) {
                                break;
                            }
                            $totalBytes += strlen($buf);
                            if ($totalBytes > $maxBytes) {
                                throw new SecurityViolationException(
                                    'Assembled upload exceeds max_chunk_total_kb limit.',
                                    'chunk_total_size_exceeded',
                                    ['max_chunk_total_kb' => intdiv($maxBytes, 1024)],
                                );
                            }
                            fwrite($out, $buf);
                        }
                    } finally {
                        fclose($in);
                    }
                }
            } finally {
                fclose($out);
            }

            if ($totalBytes <= 0) {
                throw new SecurityViolationException('Assembled upload is empty.', 'file_empty');
            }

            $mime = $this->securityValidator->detectMagicMimeType($assembledTemp);
            $allowed = $allowedMimeTypes ?? $this->configuredAllowedMimeTypes();
            if (! in_array($mime, $allowed, true)) {
                throw new UnsupportedFormatException(
                    "Detected MIME type '{$mime}' is not allowed for chunked uploads.",
                    $mime,
                );
            }

            $hash = hash_file('sha256', $assembledTemp);
            $destDir = dirname($destinationPath);
            if (! is_dir($destDir) && ! @mkdir($destDir, 0700, true) && ! is_dir($destDir)) {
                throw new SecurityViolationException('Unable to create destination directory for assembled upload.', 'output_dir_unavailable');
            }

            if (! @rename($assembledTemp, $destinationPath)) {
                if (! @copy($assembledTemp, $destinationPath)) {
                    throw new OcrException('Failed to move assembled upload to destination.', 'chunk_assembly_failed', 500);
                }
            }

            if (PHP_OS_FAMILY !== 'Windows') {
                @chmod($destinationPath, 0600);
            }

            return [
                'path' => $destinationPath,
                'mime_type' => $mime,
                'size_bytes' => $totalBytes,
                'file_hash' => is_string($hash) ? $hash : '',
            ];
        } finally {
            $this->deleteDirectory($dir);
        }
    }

    public function abort(string $uploadId, ?string $ownerId = null): bool
    {
        $dir = $this->resolveUploadDirectory($uploadId);
        $meta = $this->readMeta($dir);
        $this->assertOwner($meta, $ownerId);

        return $this->deleteDirectory($dir);
    }

    private function resolveUploadDirectory(string $uploadId): string
    {
        if (! Str::isUuid($uploadId)) {
            throw new SecurityViolationException('Upload identifier must be a valid UUID.', 'invalid_upload_id');
        }

        $baseReal = realpath($this->basePath);
        if ($baseReal === false) {
            throw new SecurityViolationException('Chunked upload workspace does not exist.', 'upload_not_found');
        }

        $candidate = $this->basePath.DIRECTORY_SEPARATOR.$uploadId;
        $dirReal = realpath($candidate);
        if ($dirReal === false || ! is_dir($dirReal)) {
            throw new SecurityViolationException('Chunked upload session was not found.', 'upload_not_found');
        }

        $normBase = rtrim($this->normalizePath($baseReal), '/').'/';
        $normDir = $this->normalizePath($dirReal);
        if (! str_starts_with($normDir, $normBase)) {
            throw new SecurityViolationException('Upload path escaped chunk workspace root.', 'chunk_path_traversal');
        }

        return $dirReal;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function writeMeta(string $dir, array $meta): void
    {
        $path = $dir.DIRECTORY_SEPARATOR.'meta.json';
        $json = json_encode($meta, JSON_THROW_ON_ERROR);
        if (@file_put_contents($path, $json, LOCK_EX) === false) {
            throw new OcrException('Failed to write upload session metadata.', 'chunk_meta_failed', 500);
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($path, 0600);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readMeta(string $dir): array
    {
        $path = $dir.DIRECTORY_SEPARATOR.'meta.json';
        if (! is_file($path)) {
            return [];
        }

        $raw = @file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function assertOwner(array $meta, ?string $ownerId): void
    {
        $expected = is_string($meta['owner_id'] ?? null) ? $meta['owner_id'] : null;
        if ($expected === null || $expected === '') {
            return;
        }

        if ($ownerId === null || ! hash_equals($expected, $ownerId)) {
            throw new SecurityViolationException('Caller is not authorized to access this chunked upload session.', 'chunk_owner_mismatch');
        }
    }

    /**
     * @return list<string>
     */
    private function listPartFiles(string $chunksDir): array
    {
        $matches = glob(rtrim($chunksDir, '\\/').DIRECTORY_SEPARATOR.'*.part');
        if (! is_array($matches)) {
            return [];
        }

        sort($matches, SORT_STRING);

        return array_values($matches);
    }

    private function sumPartsBytes(string $chunksDir): int
    {
        $total = 0;
        foreach ($this->listPartFiles($chunksDir) as $part) {
            $size = @filesize($part);
            if (is_int($size) && $size > 0) {
                $total += $size;
            }
        }

        return $total;
    }

    private function maxTotalBytes(): int
    {
        if ($this->maxTotalKb !== null) {
            return max(1, $this->maxTotalKb) * 1024;
        }

        if (function_exists('config')) {
            $val = config('ocr.limits.max_chunk_total_kb', 102400);
            if (is_int($val) || is_numeric($val)) {
                return max(1, (int) $val) * 1024;
            }
        }

        return 102400 * 1024;
    }

    /**
     * @return list<string>
     */
    private function configuredAllowedMimeTypes(): array
    {
        $defaults = [
            'image/png',
            'image/jpeg',
            'image/bmp',
            'image/gif',
            'image/webp',
            'image/tiff',
            'image/heic',
            'image/heif',
            'application/pdf',
        ];

        if (! function_exists('config')) {
            return $defaults;
        }

        $configured = config('ocr.security.allowed_mime_types', $defaults);
        if (! is_array($configured)) {
            return $defaults;
        }

        $result = [];
        foreach ($configured as $mime) {
            if (is_string($mime) && trim($mime) !== '') {
                $result[] = strtolower(trim($mime));
            }
        }

        return $result !== [] ? array_values(array_unique($result)) : $defaults;
    }

    private function ensureBaseDirectory(): void
    {
        if (! is_dir($this->basePath) && ! @mkdir($this->basePath, 0700, true) && ! is_dir($this->basePath)) {
            throw new SecurityViolationException('Unable to create chunked upload root directory.', 'chunk_root_unavailable');
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($this->basePath, 0700);
        }
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);

        return PHP_OS_FAMILY === 'Windows' ? strtolower($normalized) : $normalized;
    }

    private function deleteDirectory(string $directory): bool
    {
        if (! is_dir($directory)) {
            return false;
        }

        $ok = true;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $item) {
                if (! $item instanceof \SplFileInfo) {
                    continue;
                }
                $itemPath = $item->getPathname();
                if ($item->isDir() && ! $item->isLink()) {
                    if (! @rmdir($itemPath)) {
                        $ok = false;
                    }
                } elseif (! @unlink($itemPath)) {
                    $ok = false;
                }
            }
        } catch (\Throwable) {
            $ok = false;
        }

        if (! @rmdir($directory)) {
            $ok = false;
        }

        return $ok && ! file_exists($directory);
    }
}
