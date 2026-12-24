<?php

declare(strict_types=1);

use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Drivers\PdfNativeDriver;
use Phoenixpev\Anagnosis\Drivers\TesseractDriver;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\PageSourceType;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Testing\OcrTestDocument;
use Phoenixpev\Anagnosis\Tests\TestCase;

uses(TestCase::class);

it('runs real Tesseract TSV OCR on a skewed OcrTestDocument when tesseract binary is available', function (): void {
    $locator = new BinaryLocator;
    $tesseract = $locator->locate('tesseract', is_string(config('ocr.drivers.tesseract.binary')) ? (string) config('ocr.drivers.tesseract.binary') : null);

    if ($tesseract === null) {
        $this->markTestSkipped('Binary "tesseract" is not installed in this environment (expected on Windows; executed unskipped on Ubuntu CI).');
    }

    $doc = OcrTestDocument::make(1000, 600)
        ->heading('ANAGNOSIS INTEGRATION TEST')
        ->line('REFERENCE 2026 0042')
        ->skew(2.5);

    try {
        $path = $doc->toPath('png');
        $driver = new TesseractDriver(binaryLocator: $locator);
        $result = $driver->scan(
            OcrDocumentInput::fromPath($path, 'skewed-integration.png'),
            new OcrOptions(profile: OcrProfile::MobilePhoto, languages: ['eng']),
        );

        expect($result->trace->driver)->toBe('tesseract');
        expect($result->trace->dataLocality)->toBe(DataLocality::LocalServer);
        expect($result->pages)->toHaveCount(1);
        expect($result->allWords())->not->toBeEmpty();

        foreach ($result->allWords() as $word) {
            expect($word->bbox->isNormalized())->toBeTrue();
        }
    } finally {
        $doc->cleanup();
    }
})->group('integration');

it('runs real pdf_native extraction via pdftotext when Poppler is available', function (): void {
    $locator = new BinaryLocator;
    $pdftotext = $locator->locate('pdftotext', is_string(config('ocr.drivers.pdf_native.pdftotext_binary')) ? (string) config('ocr.drivers.pdf_native.pdftotext_binary') : null);

    if ($pdftotext === null) {
        $this->markTestSkipped('Binary "pdftotext" is not installed in this environment (expected on Windows; executed unskipped on Ubuntu CI).');
    }

    $doc = OcrTestDocument::make(900, 600)
        ->heading('NATIVE PDF INTEGRATION')
        ->line('POPPLER CHECK 2026');

    try {
        $path = $doc->toPath('pdf');
        $driver = new PdfNativeDriver(binaryLocator: $locator);
        $result = $driver->scan(
            OcrDocumentInput::fromPath($path, 'native-integration.pdf'),
            new OcrOptions(profile: OcrProfile::Balanced),
        );

        expect($result->trace->driver)->toBe('pdf_native');
        expect($result->trace->engine)->toBe('poppler_pdf_native');
        expect($result->pages)->toHaveCount(1);
        expect($result->pages[0]->sourceType)->toBe(PageSourceType::NativePdfText);
        expect($result->text)->toContain('NATIVE')->toContain('POPPLER');
    } finally {
        $doc->cleanup();
    }
})->group('integration');
