<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Drivers;

use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\OcrDriver;
use Phoenixpev\Anagnosis\Data\DriverCapabilities;
use Phoenixpev\Anagnosis\Data\ExecutionTrace;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;

/**
 * Accepts pre-extracted OCR results produced strictly in the user's browser
 * (e.g. tesseract.js Web Worker + pdfjs-dist). Never executes server-side OCR.
 *
 * @api
 */
final class BrowserWasmDriver implements OcrDriver
{
    public function name(): string
    {
        return 'browser_wasm';
    }

    public function privacyProfile(): PrivacyProfile
    {
        return PrivacyProfile::browser('Browser WASM (On-Device)');
    }

    public function capabilities(): DriverCapabilities
    {
        $enabled = function_exists('config')
            ? (bool) config('ocr.drivers.browser_wasm.enabled', true)
            : true;

        return new DriverCapabilities(
            available: $enabled,
            locality: DataLocality::Browser,
            requiresConsent: false,
            unavailableReason: $enabled ? null : 'Browser WASM driver is disabled in configuration.',
            supportedMimeTypes: [
                'image/png',
                'image/jpeg',
                'image/webp',
                'image/bmp',
                'image/gif',
                'application/pdf',
            ],
            installedLanguages: ['eng'],
            supportsStreaming: true,
            supportsRegions: false,
        );
    }

    /**
     * @return \Generator<int, OcrPageResult>
     */
    public function scanPages(OcrDocumentInput $input, OcrOptions $options): \Generator
    {
        $result = $this->scan($input, $options);

        foreach ($result->pages as $index => $page) {
            yield $index => $page;
        }
    }

    public function scan(OcrDocumentInput $input, OcrOptions $options): OcrResult
    {
        $raw = $options->customOptions['browser_result']
            ?? $input->metadata['browser_result']
            ?? null;

        if ($raw === null) {
            throw new UnsupportedFormatException(
                'The browser_wasm driver runs client-side and requires a pre-extracted browser_result payload.',
            );
        }

        if ($raw instanceof OcrResult) {
            $result = $raw;
        } elseif (is_string($raw)) {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new UnsupportedFormatException(
                    'The browser_result payload contains invalid JSON.',
                    'application/json',
                    previous: $exception,
                );
            }
            if (! is_array($decoded)) {
                throw new UnsupportedFormatException('The browser_result JSON payload must decode to an object.');
            }
            $result = OcrResult::fromArray($this->stringKeyedArray($decoded));
        } elseif (is_array($raw)) {
            $result = OcrResult::fromArray($this->stringKeyedArray($raw));
        } else {
            throw new UnsupportedFormatException('Invalid browser_result payload type provided to browser_wasm driver.');
        }

        // Enforce authoritative browser locality metadata and stable scan/hash identity.
        return new OcrResult(
            id: $result->id !== '' ? $result->id : (string) Str::uuid(),
            text: $result->text,
            markdown: $result->markdown,
            averageConfidence: $result->averageConfidence,
            fileHash: $result->fileHash !== '' ? $result->fileHash : $input->fileHash,
            pages: $result->pages,
            qualityReport: $result->qualityReport,
            structuredPayload: $result->structuredPayload,
            barcodes: $result->barcodes,
            figures: $result->figures,
            templateMatch: $result->templateMatch,
            extractedFields: $result->extractedFields,
            trace: new ExecutionTrace(
                engine: $result->trace->engine !== 'unknown' ? $result->trace->engine : 'tesseract_wasm',
                driver: 'browser_wasm',
                dataLocality: DataLocality::Browser,
                stageTimingsMs: $result->trace->stageTimingsMs,
                cacheHit: false,
                retryCount: 0,
            ),
            duplicateOf: $result->duplicateOf,
            warnings: $result->warnings,
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
