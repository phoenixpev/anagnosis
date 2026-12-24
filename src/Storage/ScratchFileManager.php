<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Storage;

use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;

/**
 * Manages UUID-isolated scratch directories and guaranteed finally cleanup.
 *
 * @api
 */
final class ScratchFileManager
{
    public function __construct(
        private readonly ?string $basePath = null,
    ) {}

    public function resolveBasePath(): string
    {
        if ($this->basePath !== null && trim($this->basePath) !== '') {
            return rtrim($this->basePath, '\\/');
        }

        if (function_exists('config')) {
            $configured = config('ocr.storage.scratch_path');
            if (is_string($configured) && trim($configured) !== '') {
                return rtrim($configured, '\\/');
            }
        }

        return rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'anagnosis-scratch';
    }

    public function sanitizeExtension(string $extension): string
    {
        $clean = strtolower(ltrim(trim($extension), '.'));
        $clean = (string) preg_replace('/[^a-z0-9]/', '', $clean);

        if ($clean === '') {
            return 'bin';
        }

        return substr($clean, 0, 10);
    }

    /**
     * Allocate a UUID-isolated scratch directory and file path with 0700 POSIX permissions.
     *
     * @return array{uuid: string, dir: string, path: string}
     */
    public function allocate(string $extension = 'bin'): array
    {
        $base = $this->ensureBaseDirectory();
        $uuid = (string) Str::uuid();
        $safeExt = $this->sanitizeExtension($extension);

        $dir = $base.DIRECTORY_SEPARATOR.$uuid;
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new SecurityViolationException('Unable to create isolated OCR scratch directory.', 'scratch_dir_unavailable');
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($dir, 0700);
        }

        $resolvedBase = realpath($base);
        $resolvedDir = realpath($dir);
        if ($resolvedBase === false || $resolvedDir === false || ! $this->isPathWithin($resolvedDir, $resolvedBase)) {
            $this->deleteDirectoryUnsafe($dir);

            throw new SecurityViolationException('Scratch directory escaped the configured scratch root.', 'scratch_path_traversal');
        }

        return [
            'uuid' => $uuid,
            'dir' => $resolvedDir,
            'path' => $resolvedDir.DIRECTORY_SEPARATOR.$uuid.'.'.$safeExt,
        ];
    }

    /**
     * Copy a source file into an isolated UUID scratch path and delete the directory on exit.
     *
     * @template TReturn
     *
     * @param  \Closure(string): TReturn  $callback
     * @return TReturn
     */
    public function withLocalCopy(string $sourcePath, string $extension, \Closure $callback): mixed
    {
        if (! $this->isReadableFile($sourcePath)) {
            throw new SecurityViolationException('Source document is not readable for scratch copy.', 'source_unreadable');
        }

        $slot = $this->allocate($extension);

        try {
            if (! @copy($sourcePath, $slot['path'])) {
                throw new SecurityViolationException('Failed to copy document into isolated scratch storage.', 'scratch_copy_failed');
            }

            if (PHP_OS_FAMILY !== 'Windows') {
                @chmod($slot['path'], 0600);
            }

            return $callback($slot['path']);
        } finally {
            $this->cleanupDirectory($slot['dir']);
        }
    }

    /**
     * Reserve a UUID-isolated scratch file path (not yet created) and remove its directory on exit.
     *
     * @template TReturn
     *
     * @param  \Closure(string): TReturn  $callback
     * @return TReturn
     */
    public function withTempFile(string $extension, \Closure $callback): mixed
    {
        $slot = $this->allocate($extension);

        try {
            return $callback($slot['path']);
        } finally {
            $this->cleanupDirectory($slot['dir']);
        }
    }

    /**
     * Provide a UUID-isolated scratch directory for multi-file tools (e.g. rasterizers) and clean up on exit.
     *
     * @template TReturn
     *
     * @param  \Closure(string, string): TReturn  $callback
     * @return TReturn
     */
    public function withWorkspace(\Closure $callback): mixed
    {
        $slot = $this->allocate('bin');

        try {
            return $callback($slot['dir'], $slot['uuid']);
        } finally {
            $this->cleanupDirectory($slot['dir']);
        }
    }

    public function cleanupDirectory(string $directory): bool
    {
        $base = $this->resolveBasePath();
        $resolvedBase = realpath($base);
        $resolvedTarget = realpath($directory);

        if ($resolvedBase === false || $resolvedTarget === false) {
            return false;
        }

        if ($this->normalizePath($resolvedTarget) === $this->normalizePath($resolvedBase)) {
            return false;
        }

        if (! $this->isPathWithin($resolvedTarget, $resolvedBase)) {
            return false;
        }

        return $this->deleteDirectoryUnsafe($resolvedTarget);
    }

    private function ensureBaseDirectory(): string
    {
        $base = $this->resolveBasePath();

        if (! is_dir($base) && ! @mkdir($base, 0700, true) && ! is_dir($base)) {
            throw new SecurityViolationException('Unable to create OCR scratch root directory.', 'scratch_root_unavailable');
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($base, 0700);
        }

        return $base;
    }

    private function isPathWithin(string $candidate, string $parent): bool
    {
        $normalizedCandidate = $this->normalizePath($candidate);
        $normalizedParent = rtrim($this->normalizePath($parent), '/').'/';

        return str_starts_with($normalizedCandidate, $normalizedParent);
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);

        return PHP_OS_FAMILY === 'Windows' ? strtolower($normalized) : $normalized;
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

    private function deleteDirectoryUnsafe(string $directory): bool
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
