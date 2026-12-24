<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Storage;

/**
 * Cross-platform executable locator using PATH and PATHEXT without invoking a shell.
 *
 * @api
 */
final class BinaryLocator
{
    /** @var array<string, string|null> */
    private array $cache = [];

    public function locate(string $name, ?string $configuredPath = null): ?string
    {
        $trimmedConfigured = $configuredPath !== null ? trim($configuredPath) : '';
        $cacheKey = $name."\0".$trimmedConfigured;

        if (array_key_exists($cacheKey, $this->cache)) {
            return $this->cache[$cacheKey];
        }

        if ($trimmedConfigured !== '') {
            $resolved = $this->isExecutableFile($trimmedConfigured) ? $trimmedConfigured : null;
            $this->cache[$cacheKey] = $resolved;

            return $resolved;
        }

        if (preg_match('/^[A-Za-z0-9._-]+$/', $name) !== 1) {
            $this->cache[$cacheKey] = null;

            return null;
        }

        $directories = $this->pathDirectories();
        $extensions = $this->executableExtensions($name);

        foreach ($directories as $directory) {
            foreach ($extensions as $extension) {
                $candidate = rtrim($directory, "\\/").DIRECTORY_SEPARATOR.$name.$extension;

                if ($this->isExecutableFile($candidate)) {
                    $this->cache[$cacheKey] = $candidate;

                    return $candidate;
                }
            }
        }

        $this->cache[$cacheKey] = null;

        return null;
    }

    public function isAvailable(string $name, ?string $configuredPath = null): bool
    {
        return $this->locate($name, $configuredPath) !== null;
    }

    /**
     * Clear cached binary lookups (safe for Octane worker resets and tests).
     */
    public function flush(): void
    {
        $this->cache = [];
    }

    /**
     * @return list<string>
     */
    private function pathDirectories(): array
    {
        $rawPath = getenv('PATH');

        if (! is_string($rawPath) || $rawPath === '') {
            $serverPath = $_SERVER['PATH'] ?? $_SERVER['Path'] ?? '';
            $rawPath = is_string($serverPath) ? $serverPath : '';
        }

        if ($rawPath === '') {
            return [];
        }

        $parts = explode(PATH_SEPARATOR, $rawPath);
        $directories = [];

        foreach ($parts as $part) {
            $trimmed = trim($part, " \t\n\r\0\x0B\"");

            if ($trimmed !== '' && is_dir($trimmed)) {
                $directories[] = $trimmed;
            }
        }

        return $directories;
    }

    /**
     * @return list<string>
     */
    private function executableExtensions(string $name): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return [''];
        }

        $extensions = [''];

        $rawPathExt = getenv('PATHEXT');
        if (! is_string($rawPathExt) || $rawPathExt === '') {
            $serverPathExt = $_SERVER['PATHEXT'] ?? '.COM;.EXE;.BAT;.CMD';
            $rawPathExt = is_string($serverPathExt) ? $serverPathExt : '.COM;.EXE;.BAT;.CMD';
        }

        $lowerName = strtolower($name);
        foreach (explode(';', $rawPathExt) as $ext) {
            $trimmed = trim($ext);

            if ($trimmed === '') {
                continue;
            }

            if (! str_starts_with($trimmed, '.')) {
                $trimmed = '.'.$trimmed;
            }

            if (! str_ends_with($lowerName, strtolower($trimmed))) {
                $extensions[] = $trimmed;
            }
        }

        return array_values(array_unique($extensions));
    }

    private function isExecutableFile(string $path): bool
    {
        if ($path === '' || ! is_file($path)) {
            return false;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return true;
        }

        return is_executable($path);
    }
}
