<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\CircuitBreaker;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Inspects PHP runtime, extensions, optional OCR binaries, drivers, stores, circuit breakers, and AI status.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'ocr:doctor';

    protected $description = 'Inspect Anagnosis OCR runtime environment, drivers, binaries, and privacy configuration.';

    public function handle(
        OcrManager $ocrManager,
        OcrAiManager $aiManager,
        BinaryLocator $binaryLocator,
        ScratchFileManager $scratchFiles,
        CacheFactory $cacheFactory,
    ): int {
        $this->components->info('Anagnosis OCR Environment Diagnostics');

        $phpOk = version_compare(PHP_VERSION, '8.3.0', '>=');
        $this->line(sprintf('PHP Version: %s [%s]', PHP_VERSION, $phpOk ? 'OK' : 'UPGRADE REQUIRED (>= 8.3)'));

        $this->newLine();
        $this->components->info('PHP Extensions');
        $extensions = [
            ['fileinfo', true, 'Required for magic-byte MIME sniffing'],
            ['gd', false, 'Recommended fallback for image pre-processing & redaction'],
            ['exif', false, 'Recommended for EXIF orientation correction'],
            ['imagick', false, 'Optional high-fidelity image backend'],
            ['intl', false, 'Recommended for locale-aware parsing'],
            ['zip', false, 'Optional for container ingestion & OpenXML exports'],
            ['openssl', false, 'Recommended for secure tokens & encryption'],
        ];
        $extRows = [];
        foreach ($extensions as [$ext, $required, $note]) {
            $loaded = extension_loaded($ext);
            $extRows[] = [$ext, $loaded ? 'loaded' : ($required ? 'MISSING (required)' : 'absent (optional)'), $note];
        }
        $this->table(['Extension', 'Status', 'Notes'], $extRows);

        $this->components->info('External Binaries (Optional)');
        $binaries = [
            ['tesseract', is_string(config('ocr.drivers.tesseract.binary')) ? (string) config('ocr.drivers.tesseract.binary') : null, 'Install tesseract-ocr (not required when using fixture or browser_wasm)'],
            ['pdftotext', is_string(config('ocr.drivers.pdf_native.pdftotext_binary')) ? (string) config('ocr.drivers.pdf_native.pdftotext_binary') : null, 'Install poppler-utils'],
            ['pdftoppm', is_string(config('ocr.drivers.pdf_native.pdftoppm_binary')) ? (string) config('ocr.drivers.pdf_native.pdftoppm_binary') : null, 'Install poppler-utils'],
            ['pdfdetach', is_string(config('ocr.drivers.pdf_native.pdfdetach_binary')) ? (string) config('ocr.drivers.pdf_native.pdfdetach_binary') : null, 'Install poppler-utils'],
            ['gs', is_string(config('ocr.drivers.pdf_native.gs_binary')) ? (string) config('ocr.drivers.pdf_native.gs_binary') : null, 'Install ghostscript (optional)'],
            ['zbarimg', null, 'Install zbar-tools (optional barcode scanning)'],
            ['clamscan', null, 'Install clamav (optional antivirus hook)'],
        ];
        $binRows = [];
        foreach ($binaries as [$binary, $configured, $hint]) {
            $path = $binaryLocator->locate($binary, $configured);
            $binRows[] = [$binary, $path !== null ? $path : 'not found', $path !== null ? 'OK' : $hint];
        }
        $this->table(['Binary', 'Resolved Path', 'Install Hint'], $binRows);

        $this->components->info('OCR Drivers');
        $capabilities = $ocrManager->capabilities();
        $driverRows = [];
        foreach ($capabilities as $name => $cap) {
            $driverRows[] = [
                $name,
                $cap['available'] ? 'available' : 'unavailable',
                $cap['locality'],
                $cap['unavailable_reason'] ?? '-',
            ];
        }
        $this->table(['Driver', 'Status', 'Locality', 'Notes'], $driverRows);

        $defaultDriver = $ocrManager->defaultDriver();
        $defaultDriverAvailable = (bool) ($capabilities[$defaultDriver]['available'] ?? false);
        $scratchPath = $scratchFiles->resolveBasePath();
        $scratchWritable = $this->isScratchWritable($scratchPath);

        $languages = $ocrManager->installedLanguages();
        $this->line(sprintf('Default Driver: %s [%s]', $defaultDriver, $defaultDriverAvailable ? 'OK' : 'UNAVAILABLE'));
        $this->line('Default Profile: '.$ocrManager->defaultProfile()->value);
        $this->line('Installed Languages: '.implode(', ', $languages));
        $this->line(sprintf('Scratch Path: %s [%s]', $scratchPath, $scratchWritable ? 'writable' : 'NOT WRITABLE'));

        if (! $defaultDriverAvailable) {
            $this->components->error("Default OCR driver [{$defaultDriver}] is unavailable.");
        }

        if (! $scratchWritable) {
            $this->components->error("Scratch path [{$scratchPath}] is not writable.");
        }

        $aiProvider = $aiManager->defaultProviderKey();
        if ($aiProvider === null) {
            $this->line('AI Assistance: DISABLED (zero outbound egress)');
        } else {
            $profile = $aiManager->privacyProfile($aiProvider);
            $this->line(sprintf(
                'AI Assistance: %s (locality=%s, requires_consent=%s)',
                $aiProvider,
                $profile !== null ? $profile->locality->value : 'unknown',
                $profile !== null && $profile->requiresConsent ? 'true' : 'false',
            ));
        }

        $this->newLine();
        $this->components->info('Circuit Breakers');
        $openBreakers = $this->reportCircuitBreakers($cacheFactory, $aiManager);
        if ($openBreakers > 0) {
            $this->components->warn("{$openBreakers} circuit breaker(s) are currently open.");
        }

        $this->newLine();
        $this->components->info('Optional Database Tiers');
        $dbReachable = $this->isDatabaseReachable();
        if (! $dbReachable) {
            $this->components->warn('Database connection is unreachable; table status could not be verified.');
        }
        $tierRows = [];
        foreach ([
            'ocr_templates' => 'Tier 2 (Templates)',
            'ocr_documents' => 'Tier 3 (Documents & Mapping)',
            'ocr_batches' => 'Tier 3 (Batches)',
            'ocr_extractions' => 'Tier 3 (Extractions)',
            'ocr_audit_logs' => 'Tier 4 (Compliance Audit Logs)',
        ] as $table => $tier) {
            $status = $dbReachable
                ? ($this->hasTable($table) ? 'migrated' : 'not migrated')
                : 'unreachable';
            $tierRows[] = [$table, $tier, $status];
        }
        $this->table(['Table', 'Tier', 'Status'], $tierRows);

        $healthy = $phpOk
            && extension_loaded('fileinfo')
            && $defaultDriverAvailable
            && $scratchWritable;

        return $healthy ? self::SUCCESS : self::FAILURE;
    }

    private function isScratchWritable(string $scratchPath): bool
    {
        $probeDir = $scratchPath;
        while (! is_dir($probeDir)) {
            $parent = dirname($probeDir);
            if ($parent === $probeDir) {
                return false;
            }
            $probeDir = $parent;
        }

        $probeFile = rtrim($probeDir, '\\/').DIRECTORY_SEPARATOR.'.anagnosis-doctor-'.bin2hex(random_bytes(6));
        $handle = @fopen($probeFile, 'xb');
        if ($handle === false) {
            return false;
        }

        fclose($handle);
        @unlink($probeFile);

        return true;
    }

    private function reportCircuitBreakers(CacheFactory $cacheFactory, OcrAiManager $aiManager): int
    {
        $storeName = config('ocr.workspace.cache_store');
        $prefixRaw = config('ocr.workspace.cache_prefix', 'anagnosis');
        $prefix = is_string($prefixRaw) && $prefixRaw !== '' ? $prefixRaw : 'anagnosis';

        try {
            $cache = $cacheFactory->store(is_string($storeName) && $storeName !== '' ? $storeName : null);
            $breaker = new CircuitBreaker($cache, prefix: $prefix);
        } catch (\Throwable) {
            $this->line('Cache store unavailable; circuit breaker states could not be inspected.');

            return 0;
        }

        $configuredProviders = config('ocr.ai.providers', []);
        $keys = ['remote_http'];
        if (is_array($configuredProviders)) {
            foreach (array_keys($configuredProviders) as $key) {
                if (is_string($key) && $key !== '') {
                    $keys[] = $key;
                }
            }
        }
        foreach ([$aiManager->defaultProviderKey(), $aiManager->fallbackProviderKey(), ...$aiManager->availableProviders()] as $key) {
            if (is_string($key) && $key !== '') {
                $keys[] = $key;
            }
        }

        $rows = [];
        $openCount = 0;
        foreach (array_values(array_unique($keys)) as $key) {
            $state = $breaker->state($key);
            if ($state['status'] === 'open') {
                $openCount++;
            }
            if ($state['status'] !== 'closed' || $state['failures'] > 0) {
                $rows[] = [
                    $key,
                    $state['status'],
                    (string) $state['failures'],
                    $state['opened_until'] !== null ? gmdate('Y-m-d\TH:i:s\Z', $state['opened_until']) : '-',
                ];
            }
        }

        if ($rows === []) {
            $this->line('All circuit breakers are closed.');

            return 0;
        }

        $this->table(['Key', 'State', 'Failures', 'Opened Until'], $rows);

        return $openCount;
    }

    private function isDatabaseReachable(): bool
    {
        try {
            DB::connection(OcrSchema::connection())->getPdo();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function hasTable(string $table): bool
    {
        try {
            return Schema::connection(OcrSchema::connection())->hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }
}
