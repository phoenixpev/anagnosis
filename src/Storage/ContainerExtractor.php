<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Storage;

use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;

/**
 * Safe container extractor for .zip, .eml (message/rfc822), and .docx archives.
 * Enforces file-count, nesting-depth, streaming uncompressed byte-count, compression ratio,
 * path-traversal/symlink rejection, magic-byte MIME verification, and guaranteed cleanup.
 *
 * @api
 */
final class ContainerExtractor
{
    /** @var list<string> */
    private const array CONTAINER_MIME_TYPES = [
        'application/zip',
        'application/x-zip-compressed',
        'message/rfc822',
        'application/eml',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    /** @var list<string> */
    private const array DEFAULT_ALLOWED_MEMBER_MIMES = [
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

    /** @var list<string> */
    private const array BLOCKED_EXTENSIONS = [
        'php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'exe', 'dll', 'bat', 'cmd',
        'com', 'ps1', 'sh', 'bash', 'js', 'mjs', 'cjs', 'vbs', 'jar', 'msi', 'scr',
        'svg', 'html', 'htm', 'hta', 'lnk', 'py', 'rb', 'pl',
    ];

    private const int STREAM_CHUNK_BYTES = 8192;

    private const int EML_DECODE_CHUNK_BYTES = 65536;

    private const int MAX_EMPTY_STREAM_READS = 3;

    private const int RATIO_MIN_BYTES = 65536;

    private readonly ScratchFileManager $scratchFiles;

    private readonly FileSecurityValidator $securityValidator;

    public function __construct(
        ?ScratchFileManager $scratchFiles = null,
        ?FileSecurityValidator $securityValidator = null,
        private readonly ?int $maxFiles = null,
        private readonly ?int $maxNestingDepth = null,
        private readonly ?int $maxUncompressedKb = null,
        private readonly float $maxCompressionRatio = 100.0,
    ) {
        $this->scratchFiles = $scratchFiles ?? new ScratchFileManager;
        $this->securityValidator = $securityValidator ?? new FileSecurityValidator;
    }

    /**
     * Extract a container into a temporary workspace and guarantee full cleanup on exit.
     *
     * @template TReturn
     *
     * @param  \Closure(list<array{path: string, filename: string, mime_type: string, size_bytes: int, depth: int, source_entry: string}>, string): TReturn  $callback
     * @param  list<string>|null  $allowedMemberMimeTypes
     * @return TReturn
     */
    public function withExtracted(
        string $containerPath,
        \Closure $callback,
        ?array $allowedMemberMimeTypes = null,
    ): mixed {
        return $this->scratchFiles->withWorkspace(
            function (string $workspaceDir) use ($containerPath, $callback, $allowedMemberMimeTypes): mixed {
                $members = $this->extract($containerPath, $workspaceDir, $allowedMemberMimeTypes);

                return $callback($members, $workspaceDir);
            },
        );
    }

    /**
     * Safely extract a .zip, .eml, or .docx container. Cleans up any written files on failure.
     *
     * @param  list<string>|null  $allowedMemberMimeTypes
     * @return list<array{path: string, filename: string, mime_type: string, size_bytes: int, depth: int, source_entry: string}>
     *
     * @throws SecurityViolationException
     * @throws UnsupportedFormatException
     */
    public function extract(
        string $containerPath,
        ?string $destinationDir = null,
        ?array $allowedMemberMimeTypes = null,
        int $currentDepth = 0,
    ): array {
        if (! $this->isReadableFile($containerPath)) {
            throw new SecurityViolationException('Container file does not exist or is not readable.', 'container_unreadable');
        }

        $limits = $this->resolveLimits();
        if ($currentDepth > $limits['max_nesting_depth']) {
            throw new SecurityViolationException(
                "Container nesting depth exceeds the maximum allowed limit of {$limits['max_nesting_depth']}.",
                'container_nesting_exceeded',
                ['max_depth' => $limits['max_nesting_depth']],
            );
        }

        $ownsDirectory = false;
        if ($destinationDir === null || trim($destinationDir) === '') {
            $slot = $this->scratchFiles->allocate('dir');
            $targetDir = $slot['dir'];
            $ownsDirectory = true;
        } else {
            if (str_contains($destinationDir, "\0")) {
                throw new SecurityViolationException('Invalid destination directory path.', 'container_invalid_destination');
            }
            if (! is_dir($destinationDir) && ! @mkdir($destinationDir, 0700, true) && ! is_dir($destinationDir)) {
                throw new SecurityViolationException('Unable to create container extraction directory.', 'container_dir_unavailable');
            }
            $resolvedTarget = realpath($destinationDir);
            if ($resolvedTarget === false) {
                throw new SecurityViolationException('Unable to resolve container extraction directory.', 'container_dir_unavailable');
            }
            $targetDir = $resolvedTarget;
        }

        $allowedMembers = $this->resolveAllowedMemberMimes($allowedMemberMimeTypes);
        /** @var list<array{path: string, filename: string, mime_type: string, size_bytes: int, depth: int, source_entry: string}> $extracted */
        $extracted = [];
        /** @var list<string> $createdFiles */
        $createdFiles = [];
        $fileCount = 0;
        $totalBytes = 0;
        $completed = false;

        try {
            $kind = $this->detectContainerKind($containerPath);
            match ($kind) {
                'zip' => $this->extractZipArchive($containerPath, $targetDir, $allowedMembers, $limits, $currentDepth, false, $fileCount, $totalBytes, $extracted, $createdFiles),
                'docx' => $this->extractZipArchive($containerPath, $targetDir, $allowedMembers, $limits, $currentDepth, true, $fileCount, $totalBytes, $extracted, $createdFiles),
                'eml' => $this->extractEmlContainer($containerPath, $targetDir, $allowedMembers, $limits, $currentDepth, $fileCount, $totalBytes, $extracted, $createdFiles),
            };

            $completed = true;

            return $extracted;
        } finally {
            if (! $completed) {
                $this->cleanupCreatedFiles($createdFiles);
                if ($ownsDirectory) {
                    $this->scratchFiles->cleanupDirectory($targetDir);
                }
            }
        }
    }

    /**
     * Validate a raw archive/attachment entry name against traversal, drive letters,
     * absolute paths, null bytes, control chars, and blocked executable extensions.
     */
    public function assertSafeEntryName(string $entryName, bool $allowDirectories = false): string
    {
        if ($entryName === '' || str_contains($entryName, "\0")) {
            throw new SecurityViolationException('Container member path is empty or contains a null byte.', 'container_path_traversal');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $entryName) === 1) {
            throw new SecurityViolationException('Container member path contains control characters.', 'container_path_traversal');
        }

        if (str_starts_with($entryName, '/') || str_starts_with($entryName, '\\')) {
            throw new SecurityViolationException('Container member uses an absolute path.', 'container_path_traversal');
        }

        $normalized = str_replace('\\', '/', $entryName);

        if (preg_match('/^[A-Za-z]:/', $normalized) === 1 || str_starts_with($normalized, '//')) {
            throw new SecurityViolationException('Container member uses a drive-letter or network path.', 'container_path_traversal');
        }

        if (! $allowDirectories && str_ends_with($normalized, '/')) {
            throw new SecurityViolationException('Unexpected directory entry encountered.', 'container_path_traversal');
        }

        $trimmed = rtrim($normalized, '/');
        if ($trimmed === '') {
            throw new SecurityViolationException('Container member path resolves to empty.', 'container_path_traversal');
        }

        $segments = explode('/', $trimmed);
        foreach ($segments as $segment) {
            if ($segment === '..' || $segment === '.') {
                throw new SecurityViolationException('Container member path contains traversal segments.', 'container_path_traversal');
            }
            if ($segment === '') {
                throw new SecurityViolationException('Container member path contains empty path segments.', 'container_path_traversal');
            }
        }

        return $normalized;
    }

    /**
     * @return 'zip'|'docx'|'eml'
     */
    private function detectContainerKind(string $path): string
    {
        $mime = $this->securityValidator->detectMagicMimeType($path);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
            return 'docx';
        }

        if ($mime === 'application/zip' || $mime === 'application/x-zip-compressed') {
            if ($ext === 'docx' || $this->looksLikeDocxZip($path)) {
                return 'docx';
            }

            return 'zip';
        }

        if ($mime === 'message/rfc822' || $mime === 'application/eml') {
            return 'eml';
        }

        if ($ext === 'eml' && in_array($mime, ['text/plain', 'message/news', 'application/octet-stream'], true) && $this->looksLikeRfc822($path)) {
            return 'eml';
        }

        throw new UnsupportedFormatException(
            "Unsupported container format '{$mime}'. Only .zip, .eml, and .docx containers are accepted.",
            $mime,
        );
    }

    /**
     * @param  list<string>  $allowedMembers
     * @param  array{max_files: int, max_nesting_depth: int, max_uncompressed_bytes: int}  $limits
     * @param  list<array{path: string, filename: string, mime_type: string, size_bytes: int, depth: int, source_entry: string}>  $extracted
     * @param  list<string>  $createdFiles
     */
    private function extractZipArchive(
        string $archivePath,
        string $targetDir,
        array $allowedMembers,
        array $limits,
        int $currentDepth,
        bool $isDocx,
        int &$fileCount,
        int &$totalBytes,
        array &$extracted,
        array &$createdFiles,
    ): void {
        if (! class_exists(\ZipArchive::class)) {
            throw new SecurityViolationException('PHP zip extension is required to extract archive containers.', 'zip_extension_missing');
        }

        $zip = new \ZipArchive;
        $opened = $zip->open($archivePath, \ZipArchive::RDONLY);
        if ($opened !== true) {
            throw new SecurityViolationException('Container archive could not be opened or is corrupted.', 'container_corrupt');
        }

        try {
            $entryCount = $zip->numFiles;
            if ($entryCount <= 0) {
                return;
            }

            $maxArchiveEntries = max(1000, $limits['max_files'] * 20);
            if ($entryCount > $maxArchiveEntries) {
                throw new SecurityViolationException(
                    "Container archive entry count exceeds the maximum allowed limit of {$maxArchiveEntries}.",
                    'container_file_limit_exceeded',
                    ['max_entries' => $maxArchiveEntries],
                );
            }

            for ($i = 0; $i < $entryCount; $i++) {
                $stat = $zip->statIndex($i);
                if (! is_array($stat)) {
                    throw new SecurityViolationException('Unable to read container archive member metadata.', 'container_corrupt');
                }

                $rawName = $stat['name'];
                $normalized = $this->assertSafeEntryName($rawName, true);

                // Reject POSIX symlink entries stored in Unix external attributes.
                $opsys = 0;
                $externalAttr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $externalAttr) && $opsys === \ZipArchive::OPSYS_UNIX) {
                    $mode = ($externalAttr >> 16) & 0xF000;
                    if ($mode === 0xA000) {
                        throw new SecurityViolationException('Container archive contains a forbidden symbolic link.', 'container_symlink_rejected');
                    }
                }

                if (str_ends_with($normalized, '/')) {
                    continue;
                }

                if ($stat['encryption_method'] !== \ZipArchive::EM_NONE) {
                    throw new SecurityViolationException('Encrypted container archive members are not supported.', 'container_encrypted_member');
                }

                $declaredSize = max(0, $stat['size']);
                $compressedSize = max(0, $stat['comp_size']);

                // Fast header-level guards before opening the decompression stream.
                if (($totalBytes + $declaredSize) > $limits['max_uncompressed_bytes']) {
                    throw new SecurityViolationException(
                        'Container uncompressed size exceeds the maximum allowed limit.',
                        'container_size_exceeded',
                        ['max_uncompressed_bytes' => $limits['max_uncompressed_bytes']],
                    );
                }

                if ($declaredSize > self::RATIO_MIN_BYTES && $this->exceedsCompressionRatio($declaredSize, $compressedSize)) {
                    throw new SecurityViolationException('Container member compression ratio exceeds safe limits.', 'container_zip_bomb_detected');
                }

                $stream = $zip->getStreamIndex($i);
                if (! is_resource($stream)) {
                    throw new SecurityViolationException('Unable to open container archive member stream.', 'container_stream_failed');
                }

                $skipDocxPlumbing = $isDocx && ! $this->isDocxExtractableEntry($normalized);
                if ($skipDocxPlumbing) {
                    // Still stream-count OOXML metadata XML so forged headers cannot hide a zip bomb.
                    try {
                        $this->consumeStreamWithGuard($stream, $compressedSize, $limits['max_uncompressed_bytes'], $totalBytes);
                    } finally {
                        fclose($stream);
                    }

                    continue;
                }

                if ($fileCount >= $limits['max_files']) {
                    fclose($stream);

                    throw new SecurityViolationException(
                        "Container exceeds the maximum allowed file count of {$limits['max_files']}.",
                        'container_file_limit_exceeded',
                        ['max_files' => $limits['max_files']],
                    );
                }

                $basename = $this->sanitizeBasename(basename($normalized));
                $this->assertAllowedExtension($basename);

                $fileCount++;
                $destPath = $this->allocateMemberPath($targetDir, $fileCount, $basename);
                $createdFiles[] = $destPath;
                $writtenBytes = 0;

                try {
                    $writtenBytes = $this->writeStreamWithGuard($stream, $destPath, $compressedSize, $limits['max_uncompressed_bytes'], $totalBytes);
                } finally {
                    fclose($stream);
                }

                $this->verifyExtractedPathInside($destPath, $targetDir);

                $memberMime = $this->securityValidator->detectMagicMimeType($destPath);
                $this->processExtractedMember(
                    $destPath,
                    $basename,
                    $memberMime,
                    $writtenBytes,
                    $normalized,
                    $targetDir,
                    $allowedMembers,
                    $limits,
                    $currentDepth,
                    $fileCount,
                    $totalBytes,
                    $extracted,
                    $createdFiles,
                );
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  list<string>  $allowedMembers
     * @param  array{max_files: int, max_nesting_depth: int, max_uncompressed_bytes: int}  $limits
     * @param  list<array{path: string, filename: string, mime_type: string, size_bytes: int, depth: int, source_entry: string}>  $extracted
     * @param  list<string>  $createdFiles
     */
    private function extractEmlContainer(
        string $emlPath,
        string $targetDir,
        array $allowedMembers,
        array $limits,
        int $currentDepth,
        int &$fileCount,
        int &$totalBytes,
        array &$extracted,
        array &$createdFiles,
    ): void {
        $rawSize = filesize($emlPath);
        if ($rawSize === false || $rawSize <= 0) {
            throw new SecurityViolationException('Email container is empty or unreadable.', 'container_empty');
        }

        if ($rawSize > $limits['max_uncompressed_bytes']) {
            throw new SecurityViolationException('Email container exceeds the maximum allowed size.', 'container_size_exceeded');
        }

        $raw = @file_get_contents($emlPath, false, null, 0, $limits['max_uncompressed_bytes'] + 1);
        if (! is_string($raw) || strlen($raw) > $limits['max_uncompressed_bytes']) {
            throw new SecurityViolationException('Email container exceeds the maximum allowed size.', 'container_size_exceeded');
        }

        $this->parseMimeEntity(
            $raw,
            $targetDir,
            $allowedMembers,
            $limits,
            $currentDepth,
            0,
            $fileCount,
            $totalBytes,
            $extracted,
            $createdFiles,
        );
    }

    /**
     * @param  list<string>  $allowedMembers
     * @param  array{max_files: int, max_nesting_depth: int, max_uncompressed_bytes: int}  $limits
     * @param  list<array{path: string, filename: string, mime_type: string, size_bytes: int, depth: int, source_entry: string}>  $extracted
     * @param  list<string>  $createdFiles
     */
    private function parseMimeEntity(
        string $rawEntity,
        string $targetDir,
        array $allowedMembers,
        array $limits,
        int $currentDepth,
        int $mimeDepth,
        int &$fileCount,
        int &$totalBytes,
        array &$extracted,
        array &$createdFiles,
    ): void {
        if ($mimeDepth > $limits['max_nesting_depth'] + 2) {
            throw new SecurityViolationException('Email MIME nesting depth exceeds safe limits.', 'container_nesting_exceeded');
        }

        $split = preg_split("/\r?\n\r?\n/", $rawEntity, 2);
        if (! is_array($split) || count($split) < 2) {
            return;
        }

        [$headerBlock, $body] = $split;
        $headers = $this->parseMimeHeaders($headerBlock);
        $contentType = $headers['content-type'] ?? 'text/plain';
        $disposition = $headers['content-disposition'] ?? '';
        $encoding = strtolower(trim($headers['content-transfer-encoding'] ?? '7bit'));

        if (
            stripos($contentType, 'multipart/') === 0
            && preg_match('/boundary\s*=\s*(?:"([^"]*)"|([^;\s"]+))/i', $contentType, $boundaryMatch) === 1
        ) {
            $boundary = $boundaryMatch[1] !== '' ? $boundaryMatch[1] : ($boundaryMatch[2] ?? '');
            if (
                $boundary === ''
                || trim($boundary) === ''
                || preg_match('/\s$/', $boundary) === 1
                || strlen($boundary) > 70
            ) {
                throw new SecurityViolationException('Invalid MIME multipart boundary.', 'container_corrupt');
            }

            $delimiter = '--'.$boundary;
            $maxParts = max(100, $limits['max_files'] * 10);
            $parts = explode($delimiter, $body, $maxParts + 2);
            // Skip preamble (index 0) and stop at closing delimiter (--).
            $partCount = count($parts);
            for ($i = 1; $i < $partCount; $i++) {
                $part = $parts[$i];
                if (str_starts_with($part, '--')) {
                    break;
                }

                if ($i > $maxParts) {
                    throw new SecurityViolationException(
                        "Email container exceeds the maximum allowed MIME part count of {$maxParts}.",
                        'container_file_limit_exceeded',
                        ['max_parts' => $maxParts],
                    );
                }

                $part = (string) preg_replace('/^\r?\n/', '', $part);
                $part = (string) preg_replace('/\r?\n$/', '', $part);
                if (trim($part) === '') {
                    continue;
                }

                $this->parseMimeEntity(
                    $part,
                    $targetDir,
                    $allowedMembers,
                    $limits,
                    $currentDepth,
                    $mimeDepth + 1,
                    $fileCount,
                    $totalBytes,
                    $extracted,
                    $createdFiles,
                );
            }

            return;
        }

        $filename = $this->extractMimeFilename($disposition, $contentType);
        $isAttachment = stripos($disposition, 'attachment') !== false || $filename !== null || stripos($contentType, 'message/rfc822') !== false;
        if (! $isAttachment) {
            return;
        }

        if ($fileCount >= $limits['max_files']) {
            throw new SecurityViolationException(
                "Container exceeds the maximum allowed file count of {$limits['max_files']}.",
                'container_file_limit_exceeded',
                ['max_files' => $limits['max_files']],
            );
        }

        $remaining = $limits['max_uncompressed_bytes'] - $totalBytes;
        if ($remaining <= 0) {
            throw new SecurityViolationException('Container uncompressed size exceeds the maximum allowed limit.', 'container_size_exceeded');
        }

        $estimatedMinSize = $this->estimateMinDecodedSize($body, $encoding);
        if ($estimatedMinSize > $remaining) {
            throw new SecurityViolationException('Container uncompressed size exceeds the maximum allowed limit.', 'container_size_exceeded');
        }

        $sourceName = $filename ?? (stripos($contentType, 'message/rfc822') !== false ? "message_{$fileCount}.eml" : "attachment_{$fileCount}.bin");
        $this->assertSafeEntryName($sourceName);
        $safeBase = $this->sanitizeBasename(basename(str_replace('\\', '/', $sourceName)));
        $this->assertAllowedExtension($safeBase);

        $fileCount++;
        $destPath = $this->allocateMemberPath($targetDir, $fileCount, $safeBase);
        $createdFiles[] = $destPath;
        $decodedSize = $this->writeEmlAttachmentWithGuard($body, $encoding, $destPath, $limits['max_uncompressed_bytes'], $totalBytes);

        $this->verifyExtractedPathInside($destPath, $targetDir);

        $memberMime = $this->securityValidator->detectMagicMimeType($destPath);
        if (str_ends_with(strtolower($safeBase), '.eml') && $memberMime === 'text/plain' && $this->looksLikeRfc822($destPath)) {
            $memberMime = 'message/rfc822';
        }

        $this->processExtractedMember(
            $destPath,
            $safeBase,
            $memberMime,
            $decodedSize,
            $sourceName,
            $targetDir,
            $allowedMembers,
            $limits,
            $currentDepth,
            $fileCount,
            $totalBytes,
            $extracted,
            $createdFiles,
        );
    }

    /**
     * @param  list<string>  $allowedMembers
     * @param  array{max_files: int, max_nesting_depth: int, max_uncompressed_bytes: int}  $limits
     * @param  list<array{path: string, filename: string, mime_type: string, size_bytes: int, depth: int, source_entry: string}>  $extracted
     * @param  list<string>  $createdFiles
     */
    private function processExtractedMember(
        string $memberPath,
        string $filename,
        string $memberMime,
        int $sizeBytes,
        string $sourceEntry,
        string $targetDir,
        array $allowedMembers,
        array $limits,
        int $currentDepth,
        int &$fileCount,
        int &$totalBytes,
        array &$extracted,
        array &$createdFiles,
    ): void {
        if ($this->isContainerMime($memberMime, $filename, $memberPath)) {
            $nextDepth = $currentDepth + 1;
            if ($nextDepth > $limits['max_nesting_depth']) {
                throw new SecurityViolationException(
                    "Nested container '{$filename}' exceeds the maximum nesting depth of {$limits['max_nesting_depth']}.",
                    'container_nesting_exceeded',
                    ['max_depth' => $limits['max_nesting_depth']],
                );
            }

            $nestedKind = $this->detectContainerKind($memberPath);
            match ($nestedKind) {
                'zip' => $this->extractZipArchive($memberPath, $targetDir, $allowedMembers, $limits, $nextDepth, false, $fileCount, $totalBytes, $extracted, $createdFiles),
                'docx' => $this->extractZipArchive($memberPath, $targetDir, $allowedMembers, $limits, $nextDepth, true, $fileCount, $totalBytes, $extracted, $createdFiles),
                'eml' => $this->extractEmlContainer($memberPath, $targetDir, $allowedMembers, $limits, $nextDepth, $fileCount, $totalBytes, $extracted, $createdFiles),
            };

            @unlink($memberPath);

            return;
        }

        if (! in_array($memberMime, $allowedMembers, true)) {
            throw new SecurityViolationException(
                "Container member '{$filename}' has disallowed MIME type '{$memberMime}'.",
                'container_disallowed_mime',
                ['mime_type' => $memberMime],
            );
        }

        $extracted[] = [
            'path' => $memberPath,
            'filename' => $filename,
            'mime_type' => $memberMime,
            'size_bytes' => $sizeBytes,
            'depth' => $currentDepth,
            'source_entry' => $sourceEntry,
        ];
    }

    /**
     * @param  resource  $stream
     */
    private function writeStreamWithGuard(
        $stream,
        string $destPath,
        int $compressedSize,
        int $maxTotalBytes,
        int &$totalBytes,
    ): int {
        $out = @fopen($destPath, 'wb');
        if ($out === false) {
            throw new SecurityViolationException('Unable to write extracted container member.', 'container_write_failed');
        }

        $written = 0;
        $emptyReads = 0;
        $failed = true;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, self::STREAM_CHUNK_BYTES);
                if ($chunk === false) {
                    throw new SecurityViolationException('Failed reading compressed container member stream.', 'container_stream_failed');
                }
                if ($chunk === '') {
                    $emptyReads++;
                    if ($emptyReads >= self::MAX_EMPTY_STREAM_READS) {
                        throw new SecurityViolationException('Container member stream stalled.', 'container_stream_failed');
                    }

                    continue;
                }
                $emptyReads = 0;

                $chunkLen = strlen($chunk);
                $written += $chunkLen;
                $totalBytes += $chunkLen;

                if ($totalBytes > $maxTotalBytes) {
                    throw new SecurityViolationException(
                        'Container uncompressed stream exceeded the maximum allowed size.',
                        'container_size_exceeded',
                        ['max_uncompressed_bytes' => $maxTotalBytes],
                    );
                }

                if ($written > self::RATIO_MIN_BYTES && $this->exceedsCompressionRatio($written, $compressedSize)) {
                    throw new SecurityViolationException(
                        'Container member expansion ratio exceeded safe limits.',
                        'container_zip_bomb_detected',
                    );
                }

                if ($compressedSize === 0 && $written > 1024) {
                    throw new SecurityViolationException(
                        'Container member declared zero compressed size with non-trivial payload.',
                        'container_zip_bomb_detected',
                    );
                }

                $bytesWritten = fwrite($out, $chunk);
                if ($bytesWritten === false || $bytesWritten !== $chunkLen) {
                    throw new SecurityViolationException('Short write while extracting container member.', 'container_write_failed');
                }
            }

            $failed = false;
        } finally {
            fclose($out);
            if ($failed && (is_file($destPath) || is_link($destPath))) {
                @unlink($destPath);
            }
        }

        if (PHP_OS_FAMILY !== 'Windows' && is_file($destPath)) {
            @chmod($destPath, 0600);
        }

        return $written;
    }

    /**
     * @param  resource  $stream
     */
    private function consumeStreamWithGuard(
        $stream,
        int $compressedSize,
        int $maxTotalBytes,
        int &$totalBytes,
    ): void {
        $seen = 0;
        $emptyReads = 0;
        while (! feof($stream)) {
            $chunk = fread($stream, self::STREAM_CHUNK_BYTES);
            if ($chunk === false) {
                throw new SecurityViolationException('Failed reading container metadata stream.', 'container_stream_failed');
            }
            if ($chunk === '') {
                $emptyReads++;
                if ($emptyReads >= self::MAX_EMPTY_STREAM_READS) {
                    throw new SecurityViolationException('Container metadata stream stalled.', 'container_stream_failed');
                }

                continue;
            }
            $emptyReads = 0;

            $chunkLen = strlen($chunk);
            $seen += $chunkLen;
            $totalBytes += $chunkLen;

            if ($totalBytes > $maxTotalBytes) {
                throw new SecurityViolationException('Container uncompressed size exceeded the maximum allowed limit.', 'container_size_exceeded');
            }

            if ($seen > self::RATIO_MIN_BYTES && $this->exceedsCompressionRatio($seen, $compressedSize)) {
                throw new SecurityViolationException('Container metadata compression ratio exceeded safe limits.', 'container_zip_bomb_detected');
            }

            if ($compressedSize === 0 && $seen > 1024) {
                throw new SecurityViolationException(
                    'Container metadata entry declared zero compressed size with non-trivial payload.',
                    'container_zip_bomb_detected',
                );
            }
        }
    }

    private function exceedsCompressionRatio(int $uncompressedBytes, int $compressedBytes): bool
    {
        if ($compressedBytes <= 0) {
            return $uncompressedBytes > 1024;
        }

        return ($uncompressedBytes / $compressedBytes) > max(1.0, $this->maxCompressionRatio);
    }

    private function isDocxExtractableEntry(string $normalizedPath): bool
    {
        $lower = strtolower($normalizedPath);

        return str_starts_with($lower, 'word/media/')
            || str_starts_with($lower, 'word/embeddings/');
    }

    private function looksLikeDocxZip(string $path): bool
    {
        if (! class_exists(\ZipArchive::class)) {
            return false;
        }

        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return false;
        }

        try {
            return $zip->locateName('[Content_Types].xml') !== false
                && $zip->locateName('word/document.xml') !== false;
        } finally {
            $zip->close();
        }
    }

    private function looksLikeRfc822(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            $head = fread($handle, 4096);
        } finally {
            fclose($handle);
        }

        if (! is_string($head) || $head === '') {
            return false;
        }

        return preg_match('/^(?:From|To|Subject|Date|MIME-Version|Content-Type|Received):/im', $head) === 1;
    }

    private function isContainerMime(string $mime, string $filename, string $path): bool
    {
        if (in_array($mime, self::CONTAINER_MIME_TYPES, true)) {
            return true;
        }

        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return $ext === 'eml' && $mime === 'text/plain' && $this->looksLikeRfc822($path);
    }

    /**
     * @return array<string, string>
     */
    private function parseMimeHeaders(string $headerBlock): array
    {
        // Unfold RFC 5322 continuation lines.
        $unfolded = (string) preg_replace("/\r?\n[ \t]+/", ' ', $headerBlock);
        $lines = preg_split('/\r?\n/', $unfolded) ?: [];
        $headers = [];

        foreach ($lines as $line) {
            $colonPos = strpos($line, ':');
            if ($colonPos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colonPos)));
            $value = trim(substr($line, $colonPos + 1));
            if ($name !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    private function extractMimeFilename(string $disposition, string $contentType): ?string
    {
        if (preg_match('/filename\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $disposition, $matches) === 1) {
            return $matches[1] !== '' ? $matches[1] : $matches[2];
        }

        if (preg_match('/name\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $contentType, $matches) === 1) {
            return $matches[1] !== '' ? $matches[1] : $matches[2];
        }

        return null;
    }

    /**
     * Compute a zero-allocation lower bound on decoded attachment bytes.
     */
    private function estimateMinDecodedSize(string $body, string $encoding): int
    {
        if ($encoding === 'base64') {
            $nonWsLen = strlen($body)
                - substr_count($body, "\r")
                - substr_count($body, "\n")
                - substr_count($body, ' ')
                - substr_count($body, "\t")
                - substr_count($body, "\v")
                - substr_count($body, "\f");

            return max(0, (intdiv(max(0, $nonWsLen), 4) * 3) - 2);
        }

        if ($encoding === 'quoted-printable') {
            return max(0, strlen($body) - (3 * substr_count($body, '=')));
        }

        return strlen($body);
    }

    private function writeEmlAttachmentWithGuard(
        string $body,
        string $encoding,
        string $destPath,
        int $maxTotalBytes,
        int &$totalBytes,
    ): int {
        $out = @fopen($destPath, 'wb');
        if ($out === false) {
            throw new SecurityViolationException('Failed to write extracted email attachment.', 'container_write_failed');
        }

        $written = 0;
        $failed = true;

        try {
            if ($encoding === 'base64') {
                $written = $this->streamBase64ToHandle($body, $out, $maxTotalBytes, $totalBytes);
            } elseif ($encoding === 'quoted-printable') {
                $written = $this->streamQuotedPrintableToHandle($body, $out, $maxTotalBytes, $totalBytes);
            } else {
                $written = strlen($body);
                if (($totalBytes + $written) > $maxTotalBytes) {
                    throw new SecurityViolationException('Container uncompressed size exceeds the maximum allowed limit.', 'container_size_exceeded');
                }
                $totalBytes += $written;
                $this->writeBytesToHandle($out, $body);
            }

            $failed = false;
        } finally {
            fclose($out);
            if ($failed && (is_file($destPath) || is_link($destPath))) {
                @unlink($destPath);
            }
        }

        if (PHP_OS_FAMILY !== 'Windows' && is_file($destPath)) {
            @chmod($destPath, 0600);
        }

        return $written;
    }

    /**
     * @param  resource  $out
     */
    private function streamBase64ToHandle(
        string $body,
        $out,
        int $maxTotalBytes,
        int &$totalBytes,
    ): int {
        $bodyLen = strlen($body);
        $offset = 0;
        $carry = '';
        $seenPadding = false;
        $written = 0;

        while ($offset < $bodyLen) {
            $slice = substr($body, $offset, self::EML_DECODE_CHUNK_BYTES);
            $offset += strlen($slice);
            $compact = (string) preg_replace('/\s+/', '', $slice);
            if ($compact === '') {
                continue;
            }

            if ($seenPadding) {
                throw new SecurityViolationException('Email attachment contains invalid base64 content.', 'container_corrupt');
            }

            $combined = $carry.$compact;
            $usableLen = strlen($combined) - (strlen($combined) % 4);
            if ($usableLen === 0) {
                $carry = $combined;

                continue;
            }

            $toDecode = substr($combined, 0, $usableLen);
            $carry = substr($combined, $usableLen);

            if (str_contains($toDecode, '=')) {
                $seenPadding = true;
                if ($carry !== '') {
                    throw new SecurityViolationException('Email attachment contains invalid base64 content.', 'container_corrupt');
                }
            }

            $decoded = base64_decode($toDecode, true);
            if (! is_string($decoded)) {
                throw new SecurityViolationException('Email attachment contains invalid base64 content.', 'container_corrupt');
            }

            $chunkLen = strlen($decoded);
            if (($totalBytes + $chunkLen) > $maxTotalBytes) {
                throw new SecurityViolationException('Container uncompressed size exceeds the maximum allowed limit.', 'container_size_exceeded');
            }
            $totalBytes += $chunkLen;
            $written += $chunkLen;
            $this->writeBytesToHandle($out, $decoded);
        }

        if ($carry !== '') {
            if ($seenPadding) {
                throw new SecurityViolationException('Email attachment contains invalid base64 content.', 'container_corrupt');
            }
            $decoded = base64_decode($carry, true);
            if (! is_string($decoded)) {
                throw new SecurityViolationException('Email attachment contains invalid base64 content.', 'container_corrupt');
            }
            $chunkLen = strlen($decoded);
            if (($totalBytes + $chunkLen) > $maxTotalBytes) {
                throw new SecurityViolationException('Container uncompressed size exceeds the maximum allowed limit.', 'container_size_exceeded');
            }
            $totalBytes += $chunkLen;
            $written += $chunkLen;
            $this->writeBytesToHandle($out, $decoded);
        }

        return $written;
    }

    /**
     * @param  resource  $out
     */
    private function streamQuotedPrintableToHandle(
        string $body,
        $out,
        int $maxTotalBytes,
        int &$totalBytes,
    ): int {
        $bodyLen = strlen($body);
        $offset = 0;
        $written = 0;

        while ($offset < $bodyLen) {
            $slice = substr($body, $offset, self::EML_DECODE_CHUNK_BYTES);
            $nextOffset = $offset + strlen($slice);

            // Avoid splitting a quoted-printable escape (=XX, =\r\n, or =\n) across chunk boundaries.
            if ($nextOffset < $bodyLen) {
                $len = strlen($slice);
                if ($len >= 1 && $slice[$len - 1] === '=') {
                    $slice = substr($slice, 0, -1);
                    $nextOffset--;
                } elseif ($len >= 2 && $slice[$len - 2] === '=') {
                    $slice = substr($slice, 0, -2);
                    $nextOffset -= 2;
                }
            }

            $offset = $nextOffset;
            $decoded = quoted_printable_decode($slice);
            $chunkLen = strlen($decoded);
            if (($totalBytes + $chunkLen) > $maxTotalBytes) {
                throw new SecurityViolationException('Container uncompressed size exceeds the maximum allowed limit.', 'container_size_exceeded');
            }
            $totalBytes += $chunkLen;
            $written += $chunkLen;
            $this->writeBytesToHandle($out, $decoded);
        }

        return $written;
    }

    /**
     * @param  resource  $out
     */
    private function writeBytesToHandle($out, string $bytes): void
    {
        $len = strlen($bytes);
        $offset = 0;

        while ($offset < $len) {
            $chunk = $offset === 0 ? $bytes : substr($bytes, $offset);
            $bytesWritten = fwrite($out, $chunk);
            if ($bytesWritten === false || $bytesWritten === 0) {
                throw new SecurityViolationException('Failed to write extracted email attachment.', 'container_write_failed');
            }
            $offset += $bytesWritten;
        }
    }

    private function sanitizeBasename(string $name): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        $safeBase = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $base);
        $safeBase = trim($safeBase, '._-');
        if ($safeBase === '') {
            $safeBase = 'member';
        }
        $safeBase = substr($safeBase, 0, 80);

        $safeExt = (string) preg_replace('/[^a-z0-9]+/', '', $ext);
        $safeExt = substr($safeExt, 0, 12);

        return $safeExt !== '' ? $safeBase.'.'.$safeExt : $safeBase;
    }

    private function assertAllowedExtension(string $filename): void
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($ext !== '' && in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
            throw new SecurityViolationException(
                "Container member extension '.{$ext}' is forbidden.",
                'container_forbidden_extension',
                ['extension' => $ext],
            );
        }
    }

    private function allocateMemberPath(string $targetDir, int $index, string $safeBasename): string
    {
        return rtrim($targetDir, '\\/').DIRECTORY_SEPARATOR.sprintf('%03d_%s', $index, $safeBasename);
    }

    private function verifyExtractedPathInside(string $memberPath, string $targetDir): void
    {
        if (is_link($memberPath)) {
            @unlink($memberPath);

            throw new SecurityViolationException('Extracted container member resolved to a symbolic link.', 'container_symlink_rejected');
        }

        $resolvedTarget = realpath($targetDir);
        $resolvedMember = realpath($memberPath);
        if ($resolvedTarget === false || $resolvedMember === false) {
            throw new SecurityViolationException('Unable to verify extracted member location.', 'container_path_traversal');
        }

        $normTarget = rtrim(str_replace('\\', '/', $resolvedTarget), '/').'/';
        $normMember = str_replace('\\', '/', $resolvedMember);

        if (PHP_OS_FAMILY === 'Windows') {
            $normTarget = strtolower($normTarget);
            $normMember = strtolower($normMember);
        }

        if (! str_starts_with($normMember, $normTarget)) {
            @unlink($memberPath);

            throw new SecurityViolationException('Extracted container member escaped target directory.', 'container_path_traversal');
        }
    }

    /**
     * @param  list<string>  $createdFiles
     */
    private function cleanupCreatedFiles(array $createdFiles): void
    {
        foreach ($createdFiles as $file) {
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * @return array{max_files: int, max_nesting_depth: int, max_uncompressed_bytes: int}
     */
    private function resolveLimits(): array
    {
        $maxFiles = $this->maxFiles ?? $this->intConfig('ocr.limits.max_container_files', 25);
        $maxDepth = $this->maxNestingDepth ?? $this->intConfig('ocr.limits.max_container_nesting_depth', 2);
        $maxKb = $this->maxUncompressedKb ?? $this->intConfig('ocr.limits.max_container_uncompressed_kb', 51200);

        return [
            'max_files' => max(1, $maxFiles),
            'max_nesting_depth' => max(0, $maxDepth),
            'max_uncompressed_bytes' => max(1, $maxKb) * 1024,
        ];
    }

    /**
     * @param  list<string>|null  $override
     * @return list<string>
     */
    private function resolveAllowedMemberMimes(?array $override): array
    {
        if ($override !== null && $override !== []) {
            return array_values(array_unique(array_map(static fn (string $m): string => strtolower(trim($m)), $override)));
        }

        if (! function_exists('config')) {
            return self::DEFAULT_ALLOWED_MEMBER_MIMES;
        }

        $configured = config('ocr.security.allowed_mime_types', self::DEFAULT_ALLOWED_MEMBER_MIMES);
        if (! is_array($configured)) {
            return self::DEFAULT_ALLOWED_MEMBER_MIMES;
        }

        $result = [];
        foreach ($configured as $mime) {
            if (is_string($mime) && trim($mime) !== '') {
                $result[] = strtolower(trim($mime));
            }
        }

        return $result !== [] ? array_values(array_unique($result)) : self::DEFAULT_ALLOWED_MEMBER_MIMES;
    }

    private function intConfig(string $key, int $default): int
    {
        if (! function_exists('config')) {
            return $default;
        }

        $value = config($key, $default);

        return is_int($value) || is_numeric($value) ? (int) $value : $default;
    }

    private function isReadableFile(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return is_readable($path);
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
    }
}
