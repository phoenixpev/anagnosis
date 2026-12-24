<?php

declare(strict_types=1);

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Data\PageImageContext;
use Phoenixpev\Anagnosis\Drivers\TesseractDriver;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\PdfPasswordRequiredException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;
use Phoenixpev\Anagnosis\Pdf\PurePhpSearchablePdfBuilder;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\MegapixelLimitStage;
use Phoenixpev\Anagnosis\Pipeline\Profiles\ProfileRegistry;
use Phoenixpev\Anagnosis\Pipeline\QualityAdvisor;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;

function createTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.'-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700, true);

    return $dir;
}

function removeTempDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($dir);
}

function writeSyntheticRaster(string $path, string $format = 'png', int $width = 240, int $height = 160, bool $lowContrast = false, bool $blank = false): string
{
    $image = imagecreatetruecolor($width, $height);
    expect($image)->toBeInstanceOf(GdImage::class);

    $bgColor = $lowContrast ? [210, 210, 210] : [255, 255, 255];
    $fgColor = $lowContrast ? [185, 185, 185] : [15, 15, 15];

    $bg = imagecolorallocate($image, $bgColor[0], $bgColor[1], $bgColor[2]);
    $fg = imagecolorallocate($image, $fgColor[0], $fgColor[1], $fgColor[2]);

    imagefilledrectangle($image, 0, 0, $width, $height, (int) $bg);

    if (! $blank) {
        for ($y = 20; $y < $height - 20; $y += 22) {
            imagestring($image, 4, 16, $y, 'ANAGNOSIS TEST LINE '.$y, (int) $fg);
        }
    }

    if ($format === 'jpeg') {
        imagejpeg($image, $path, 90);
    } else {
        imagepng($image, $path, 6);
    }

    unset($image);

    return $path;
}

function buildMinimalPdf(string $bodyObjects, string $trailerExtras = ''): string
{
    return "%PDF-1.4\n".$bodyObjects."trailer\n<< /Size 10 /Root 1 0 R {$trailerExtras} >>\nstartxref\n0\n%%EOF\n";
}

it('detects encrypted PDFs while defending against /Encrypt false positives inside streams', function (): void {
    $dir = createTempDir('anagnosis-pdf-inspect');
    $inspector = new PurePhpPdfInspector;

    try {
        // Real /Encrypt trailer reference must be detected.
        $encryptedPath = $dir.'/encrypted.pdf';
        $encryptedPdf = buildMinimalPdf(
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            ."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
            ."3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>\nendobj\n",
            '/Encrypt 4 0 R',
        );
        file_put_contents($encryptedPath, $encryptedPdf);

        expect($inspector->isEncrypted($encryptedPath))->toBeTrue();
        expect($inspector->inspect($encryptedPath)['is_encrypted'])->toBeTrue();
        expect(static fn (): array => $inspector->extractPages($encryptedPath))
            ->toThrow(PdfPasswordRequiredException::class);

        // Literal /Encrypt tokens inside a stream body must NOT trigger a false positive.
        $streamBody = "BT /F1 12 Tf (Note: /Encrypt 9 0 R and /Encrypt << /V 2 >> in text) Tj ET\n";
        $falsePositivePath = $dir.'/stream-literal.pdf';
        $safePdf = buildMinimalPdf(
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            ."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
            ."3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Contents 4 0 R >>\nendobj\n"
            ."4 0 obj\n<< /Length ".strlen($streamBody)." >>\nstream\n{$streamBody}endstream\nendobj\n",
        );
        file_put_contents($falsePositivePath, $safePdf);

        $info = $inspector->inspect($falsePositivePath);
        expect($info['is_encrypted'])->toBeFalse();
        expect($info['pdf_version'])->toBe('1.4');
        expect($info['page_count'])->toBe(1);
        expect($info['has_text'])->toBeTrue();
        expect($inspector->extractText($falsePositivePath))->toContain('/Encrypt 9 0 R');

        // Non-existent file throws SecurityViolationException.
        expect(static fn (): array => $inspector->inspect($dir.'/missing.pdf'))
            ->toThrow(SecurityViolationException::class);
    } finally {
        removeTempDir($dir);
    }
});

it('builds PNG and JPEG searchable PDFs with invisible 3 Tr text layer and patches text without re-OCR', function (): void {
    $dir = createTempDir('anagnosis-searchable-pdf');
    $builder = new PurePhpSearchablePdfBuilder;
    $inspector = new PurePhpPdfInspector;

    try {
        $pngPath = writeSyntheticRaster($dir.'/page1.png', 'png');
        $jpgPath = writeSyntheticRaster($dir.'/page2.jpg', 'jpeg');

        $initialResult = OcrResult::mock(
            text: 'ALPHA BETA',
            words: [
                new OcrWord('ALPHA', 0.99, new BoundingBox(0.10, 0.10, 0.25, 0.06)),
                new OcrWord('BETA', 0.95, new BoundingBox(0.40, 0.10, 0.20, 0.06)),
            ],
        );

        // Two-page searchable PDF mixing PNG (FlateDecode) and JPEG (DCTDecode).
        $pdfBytes = $builder->build([1 => $pngPath, 2 => $jpgPath], $initialResult, 150);

        expect(str_starts_with($pdfBytes, '%PDF-1.4'))->toBeTrue();
        expect($pdfBytes)->toContain('/FlateDecode');
        expect($pdfBytes)->toContain('/DCTDecode');
        expect($pdfBytes)->toContain('%%EOF');

        $outPdf = $builder->buildToFile([1 => $pngPath, 2 => $jpgPath], $initialResult, $dir.'/searchable.pdf', 150);
        expect($outPdf)->toBeFile();

        $inspected = $inspector->inspect($outPdf);
        expect($inspected['page_count'])->toBe(2);
        expect($inspected['has_text'])->toBeTrue();
        expect($inspected['is_encrypted'])->toBeFalse();

        // Confirm raw content stream uses PDF invisible text render mode (3 Tr).
        $pages = $inspector->extractPages($outPdf);
        expect($pages)->toHaveCount(2);
        expect($pages[0]['text'])->toContain('ALPHA')->toContain('BETA');

        // Inflate page 1 FlateDecode stream to verify "3 Tr" operator directly.
        preg_match_all('/\/Filter \/FlateDecode \/Length (\d+) >>\nstream\n/s', $pdfBytes, $matches, PREG_OFFSET_CAPTURE);
        expect($matches[0])->not->toBeEmpty();
        $foundInvisibleMode = false;
        foreach ($matches[0] as $idx => $matchEntry) {
            $streamStart = $matchEntry[1] + strlen($matchEntry[0]);
            $streamLen = (int) $matches[1][$idx][0];
            $inflated = @gzuncompress(substr($pdfBytes, $streamStart, $streamLen));
            if (is_string($inflated) && str_contains($inflated, '3 Tr')) {
                $foundInvisibleMode = true;
                break;
            }
        }
        expect($foundInvisibleMode)->toBeTrue();

        // patchTextLayer() swaps in edited words cleanly.
        $patchedResult = OcrResult::mock(
            text: 'GAMMA DELTA',
            words: [
                new OcrWord('GAMMA', 0.99, new BoundingBox(0.10, 0.10, 0.25, 0.06)),
                new OcrWord('DELTA', 0.99, new BoundingBox(0.40, 0.10, 0.25, 0.06)),
            ],
        );
        $patchedBytes = $builder->patchTextLayer([1 => $pngPath], $patchedResult, 150);
        $patchedPath = $dir.'/patched.pdf';
        file_put_contents($patchedPath, $patchedBytes);

        $patchedText = $inspector->extractText($patchedPath);
        expect($patchedText)->toContain('GAMMA')->toContain('DELTA')->not->toContain('ALPHA');

        // Guard rails.
        expect(static fn (): string => $builder->build([], $initialResult))
            ->toThrow(InvalidArgumentException::class);

        $badFile = $dir.'/not-an-image.txt';
        file_put_contents($badFile, 'plain text');
        expect(static fn (): string => $builder->build([$badFile], $initialResult))
            ->toThrow(UnsupportedFormatException::class);
    } finally {
        removeTempDir($dir);
    }
});

it('analyzes document quality with GD QualityAdvisor and reports actionable tips', function (): void {
    $dir = createTempDir('anagnosis-quality');
    $advisor = new QualityAdvisor;

    try {
        $sharpPath = writeSyntheticRaster($dir.'/sharp.png', 'png', 600, 800, lowContrast: false, blank: false);
        $lowContrastPath = writeSyntheticRaster($dir.'/low-contrast.png', 'png', 600, 800, lowContrast: true, blank: false);
        $blankPath = writeSyntheticRaster($dir.'/blank.png', 'png', 600, 800, lowContrast: false, blank: true);

        $sharpReport = $advisor->analyze($sharpPath);
        $lowContrastReport = $advisor->analyze($lowContrastPath);
        $blankReport = $advisor->analyze($blankPath);
        $missingReport = $advisor->analyze($dir.'/does-not-exist.png');

        expect($sharpReport->overallScore)->toBeGreaterThan($lowContrastReport->overallScore);
        expect($lowContrastReport->tips)->not->toBeEmpty();
        expect($blankReport->inkCoverageRatio)->toBeLessThan(0.005);
        expect($missingReport->overallScore)->toBe(0);
        expect($missingReport->tips)->not->toBeEmpty();
    } finally {
        removeTempDir($dir);
    }
});

it('registers all 7 canonical OcrProfile presets and resolves stage chains', function (): void {
    $registry = new ProfileRegistry;
    $expected = [
        'fast_draft',
        'balanced',
        'mobile_photo',
        'thermal_receipt',
        'book_page',
        'screenshot',
        'archival_high_accuracy',
    ];

    expect($registry->names())->toBe($expected);

    foreach (OcrProfile::cases() as $profile) {
        $config = $registry->get($profile);
        expect($config['profile'])->toBe($profile);
        expect($config['dpi'])->toBeGreaterThanOrEqual(72)->toBeLessThanOrEqual(600);
        expect($registry->resolveStages($profile))->not->toBeEmpty();
    }

    // Unknown profile key falls back safely to balanced.
    expect($registry->get('unknown_preset')['profile'])->toBe(OcrProfile::Balanced);
});

it('downscales oversized images in MegapixelLimitStage and emits oversized_page_downscaled warning', function (): void {
    $dir = createTempDir('anagnosis-mp-limit');
    $stage = new MegapixelLimitStage;

    try {
        $smallPath = writeSyntheticRaster($dir.'/small.png', 'png', 400, 300);
        $smallContext = new PageImageContext(
            pageNumber: 1,
            imagePath: $smallPath,
            mimeType: 'image/png',
            widthPx: 400,
            heightPx: 300,
            overrides: ['max_megapixels' => 1],
        );
        $smallOut = $stage->handle($smallContext, static fn (PageImageContext $ctx): PageImageContext => $ctx);
        expect($smallOut->warnings)->toBe([]);
        expect($smallOut->metadata['applied'] ?? null)->toBeFalse();
        expect($smallOut->widthPx)->toBe(400);

        // 1200x1000 = 1.2 MP > 1 MP override.
        $largePath = writeSyntheticRaster($dir.'/large.png', 'png', 1200, 1000);
        $largeContext = new PageImageContext(
            pageNumber: 2,
            imagePath: $largePath,
            mimeType: 'image/png',
            widthPx: 1200,
            heightPx: 1000,
            overrides: ['max_megapixels' => 1],
        );
        $largeOut = $stage->handle($largeContext, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($largeOut->metadata['applied'] ?? null)->toBeTrue();
        expect($largeOut->widthPx)->toBeLessThan(1200);
        expect($largeOut->heightPx)->toBeLessThan(1000);
        expect($largeOut->widthPx * $largeOut->heightPx)->toBeLessThanOrEqual(1_000_000);
        expect($largeOut->warnings)->toHaveCount(1);
        expect($largeOut->warnings[0]->code)->toBe('oversized_page_downscaled');
        expect($largeOut->warnings[0]->page)->toBe(2);

        $resizedInfo = getimagesize($largePath);
        expect($resizedInfo)->toBeArray();
        expect($resizedInfo[0])->toBe($largeOut->widthPx);
        expect($resizedInfo[1])->toBe($largeOut->heightPx);
    } finally {
        removeTempDir($dir);
    }
});

it('scrubs pdfPassword from OcrException message, context, and previous chain when pdftoppm fails', function (): void {
    $dir = createTempDir('anagnosis-tess-scrub');
    $secret = 'S3cr3tPdfPass-98765!';
    $previousTesseract = config('ocr.drivers.tesseract.binary');
    $previousPdftoppm = config('ocr.drivers.pdf_native.pdftoppm_binary');

    try {
        $encryptedPath = $dir.'/encrypted.pdf';
        file_put_contents($encryptedPath, buildMinimalPdf(
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            ."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
            ."3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>\nendobj\n",
            '/Encrypt 4 0 R',
        ));

        config()->set('ocr.drivers.tesseract.binary', PHP_BINARY);
        config()->set('ocr.drivers.pdf_native.pdftoppm_binary', PHP_BINARY);

        $driver = new TesseractDriver(binaryLocator: new BinaryLocator);
        $input = OcrDocumentInput::fromPath($encryptedPath, 'locked.pdf', 'application/pdf', $secret);

        try {
            $driver->scan($input, new OcrOptions);
            test()->fail('Expected TesseractDriver::scan() to throw OcrException when pdftoppm fails.');
        } catch (OcrException $e) {
            expect($e->errorCode)->toBe('pdf_rasterize_failed');
            expect($e->getMessage())->not->toContain($secret);
            expect(json_encode($e->context, JSON_THROW_ON_ERROR))->not->toContain($secret);

            $cursor = $e->getPrevious();
            while ($cursor !== null) {
                expect($cursor->getMessage())->not->toContain($secret);
                $cursor = $cursor->getPrevious();
            }
        }
    } finally {
        config()->set('ocr.drivers.tesseract.binary', $previousTesseract);
        config()->set('ocr.drivers.pdf_native.pdftoppm_binary', $previousPdftoppm);
        removeTempDir($dir);
    }
});
