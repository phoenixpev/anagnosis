<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Inspects PHP runtime, extensions, optional OCR binaries, drivers, stores, and AI status.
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
        $driverRows = [];
        foreach ($ocrManager->capabilities() as $name => $cap) {
            $driverRows[] = [
                $name,
                $cap['available'] ? 'available' : 'unavailable',
                $cap['locality'],
                $cap['unavailable_reason'] ?? '-',
            ];
        }
        $this->table(['Driver', 'Status', 'Locality', 'Notes'], $driverRows);

        $languages = $ocrManager->installedLanguages();
        $this->line('Default Driver: '.$ocrManager->defaultDriver());
        $this->line('Default Profile: '.$ocrManager->defaultProfile()->value);
        $this->line('Installed Languages: '.implode(', ', $languages));
        $this->line('Scratch Path: '.$scratchFiles->resolveBasePath());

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
        $this->components->info('Optional Database Tiers');
        $tierRows = [];
        foreach ([
            'ocr_templates' => 'Tier 2 (Templates)',
            'ocr_documents' => 'Tier 3 (Documents & Mapping)',
            'ocr_batches' => 'Tier 3 (Batches)',
            'ocr_extractions' => 'Tier 3 (Extractions)',
            'ocr_audit_logs' => 'Tier 4 (Compliance Audit Logs)',
        ] as $table => $tier) {
            $tierRows[] = [$table, $tier, $this->hasTable($table) ? 'migrated' : 'not migrated'];
        }
        $this->table(['Table', 'Tier', 'Status'], $tierRows);

        return $phpOk && extension_loaded('fileinfo') ? self::SUCCESS : self::FAILURE;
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
