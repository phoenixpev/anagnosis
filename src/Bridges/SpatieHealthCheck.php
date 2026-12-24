<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Bridges;

use Closure;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;

/**
 * Optional health check bridge for `spatie/laravel-health` with zero hard dependencies.
 *
 * Inspects OCR binaries via `BinaryLocator`, scratch disk writability, and queue
 * configuration, returning a structured diagnostic array and an optional Spatie
 * `Result` object when `spatie/laravel-health` is installed.
 *
 * @api
 */
final class SpatieHealthCheck
{
    public const string HEALTH_CHECK_CLASS = 'Spatie\\Health\\Checks\\Check';

    public const string HEALTH_RESULT_CLASS = 'Spatie\\Health\\Checks\\Result';

    public function __construct(
        private readonly BinaryLocator $binaryLocator = new BinaryLocator,
        private readonly ScratchFileManager $scratch = new ScratchFileManager,
    ) {}

    public static function isAvailable(): bool
    {
        return class_exists(self::HEALTH_CHECK_CLASS) && class_exists(self::HEALTH_RESULT_CLASS);
    }

    /**
     * Execute OCR environment diagnostics without leaking secrets or document contents.
     *
     * @return array{
     *     status: 'ok'|'warning'|'failed',
     *     summary: string,
     *     checks: array{
     *         binaries: array{
     *             status: 'ok'|'warning'|'failed',
     *             available: array<string, bool>,
     *             paths: array<string, ?string>
     *         },
     *         scratch_disk: array{
     *             status: 'ok'|'failed',
     *             path: string,
     *             writable: bool,
     *             error: ?string
     *         },
     *         queue: array{
     *             status: 'ok'|'warning',
     *             connection: string,
     *             queue: string,
     *             driver: ?string
     *         }
     *     }
     * }
     */
    public function run(): array
    {
        $binaries = $this->checkBinaries();
        $scratchDisk = $this->checkScratchDisk();
        $queue = $this->checkQueue();

        $issues = [];
        $status = 'ok';

        if ($scratchDisk['status'] === 'failed') {
            $status = 'failed';
            $issues[] = 'scratch disk is not writable';
        }

        if ($binaries['status'] === 'failed') {
            $status = 'failed';
            $issues[] = 'required OCR binary is missing';
        } elseif ($binaries['status'] === 'warning' && $status === 'ok') {
            $status = 'warning';
            $issues[] = 'optional OCR binaries are missing';
        }

        if ($queue['status'] === 'warning' && $status === 'ok') {
            $status = 'warning';
            $issues[] = 'queue uses synchronous or unconfigured driver';
        }

        $summary = $issues === []
            ? 'OCR binaries, scratch disk, and queue are ready.'
            : 'OCR health '.$status.': '.implode('; ', $issues).'.';

        return [
            'status' => $status,
            'summary' => $summary,
            'checks' => [
                'binaries' => $binaries,
                'scratch_disk' => $scratchDisk,
                'queue' => $queue,
            ],
        ];
    }

    /**
     * Build a `Spatie\Health\Checks\Result` instance when `spatie/laravel-health`
     * is installed, or return `null` when unavailable.
     */
    public function toSpatieResult(): ?object
    {
        if (! class_exists(self::HEALTH_RESULT_CLASS)) {
            return null;
        }

        $makeCallable = [self::HEALTH_RESULT_CLASS, 'make'];
        if (! is_callable($makeCallable)) {
            return null;
        }

        $result = $makeCallable();
        if (! is_object($result)) {
            return null;
        }

        $report = $this->run();
        $statusMethod = $report['status'] === 'ok'
            ? 'ok'
            : ($report['status'] === 'warning' ? 'warning' : 'failed');

        $statusCallable = [$result, $statusMethod];
        if (is_callable($statusCallable)) {
            $updated = $statusCallable($report['summary']);
            if (is_object($updated)) {
                $result = $updated;
            }
        }

        $summaryCallable = [$result, 'shortSummary'];
        if (is_callable($summaryCallable)) {
            $updated = $summaryCallable(strtoupper($report['status']));
            if (is_object($updated)) {
                $result = $updated;
            }
        }

        $metaCallable = [$result, 'meta'];
        if (is_callable($metaCallable)) {
            $updated = $metaCallable($report['checks']);
            if (is_object($updated)) {
                $result = $updated;
            }
        }

        return $result;
    }

    /**
     * Return a closure suitable for wrapping inside a host-app `Spatie\Health\Checks\Check` subclass.
     *
     * @return Closure(): ?object
     */
    public function checkCallback(): Closure
    {
        return fn (): ?object => $this->toSpatieResult();
    }

    /**
     * @return array{
     *     status: 'ok'|'warning'|'failed',
     *     available: array<string, bool>,
     *     paths: array<string, ?string>
     * }
     */
    private function checkBinaries(): array
    {
        $configured = [
            'tesseract' => self::readConfigString('ocr.drivers.tesseract.binary'),
            'pdftotext' => self::readConfigString('ocr.drivers.pdf_native.pdftotext_binary'),
            'pdftoppm' => self::readConfigString('ocr.drivers.pdf_native.pdftoppm_binary'),
        ];

        $available = [];
        $paths = [];

        foreach ($configured as $binary => $customPath) {
            $resolved = $this->binaryLocator->locate($binary, $customPath);
            $paths[$binary] = $resolved;
            $available[$binary] = $resolved !== null;
        }

        $defaultDriver = self::readConfigString('ocr.default') ?? 'tesseract';

        if ($defaultDriver === 'tesseract' && ! $available['tesseract']) {
            $status = 'failed';
        } elseif (in_array(false, $available, true)) {
            $status = 'warning';
        } else {
            $status = 'ok';
        }

        return [
            'status' => $status,
            'available' => $available,
            'paths' => $paths,
        ];
    }

    /**
     * @return array{
     *     status: 'ok'|'failed',
     *     path: string,
     *     writable: bool,
     *     error: ?string
     * }
     */
    private function checkScratchDisk(): array
    {
        $basePath = $this->scratch->resolveBasePath();

        if (! is_dir($basePath) && ! @mkdir($basePath, 0700, true) && ! is_dir($basePath)) {
            return [
                'status' => 'failed',
                'path' => $basePath,
                'writable' => false,
                'error' => 'scratch_dir_unavailable',
            ];
        }

        $probePath = rtrim($basePath, '\\/').DIRECTORY_SEPARATOR.'.health-probe-'.Str::uuid();
        $handle = @fopen($probePath, 'xb');

        if ($handle === false) {
            return [
                'status' => 'failed',
                'path' => $basePath,
                'writable' => false,
                'error' => 'scratch_dir_not_writable',
            ];
        }

        try {
            $written = @fwrite($handle, 'ok');
        } finally {
            fclose($handle);
            @unlink($probePath);
        }

        if ($written === false) {
            return [
                'status' => 'failed',
                'path' => $basePath,
                'writable' => false,
                'error' => 'scratch_dir_write_failed',
            ];
        }

        return [
            'status' => 'ok',
            'path' => $basePath,
            'writable' => true,
            'error' => null,
        ];
    }

    /**
     * @return array{
     *     status: 'ok'|'warning',
     *     connection: string,
     *     queue: string,
     *     driver: ?string
     * }
     */
    private function checkQueue(): array
    {
        $connection = self::readConfigString('ocr.queues.connection')
            ?? self::readConfigString('queue.default')
            ?? 'sync';
        $queueName = self::readConfigString('ocr.queues.queue') ?? 'ocr';
        $driver = self::readConfigString('queue.connections.'.$connection.'.driver');

        $status = ($driver === null || $driver === 'sync') ? 'warning' : 'ok';

        return [
            'status' => $status,
            'connection' => $connection,
            'queue' => $queueName,
            'driver' => $driver,
        ];
    }

    private static function readConfigString(string $key): ?string
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return null;
        }

        $value = config($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
