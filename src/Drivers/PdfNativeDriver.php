<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Drivers;

use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\OcrDriver;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\DocumentQualityReport;
use Phoenixpev\Anagnosis\Data\DriverCapabilities;
use Phoenixpev\Anagnosis\Data\ExecutionTrace;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrWarning;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Enums\PageSourceType;
use Phoenixpev\Anagnosis\Enums\PdfTextLayerMode;
use Phoenixpev\Anagnosis\Exceptions\BinaryNotFoundException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\PdfPasswordRequiredException;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Native PDF text extractor supporting `skip` and `force` modes using Poppler
 * (`pdftotext` / `pdftoppm`) via argument-array Process execution when installed,
 * with pure-PHP inspection and text-extraction fallback when binaries are absent.
 *
 * @api
 */
final class PdfNativeDriver implements OcrDriver
{
    public function __construct(
        private readonly BinaryLocator $binaryLocator = new BinaryLocator,
        private readonly PurePhpPdfInspector $inspector = new PurePhpPdfInspector,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
        private readonly ?OcrDriver $fallbackDriver = null,
    ) {}

    public function name(): string
    {
        return 'pdf_native';
    }

    public function privacyProfile(): PrivacyProfile
    {
        return PrivacyProfile::localServer('PDF Native');
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities(
            available: true,
            locality: DataLocality::LocalServer,
            requiresConsent: false,
            unavailableReason: null,
            supportedMimeTypes: ['application/pdf'],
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
        $warnings = [];
        $index = 0;

        foreach ($this->streamPagesInternal($input, $options, $warnings) as $page) {
            yield $index++ => $page;
        }
    }

    public function scan(OcrDocumentInput $input, OcrOptions $options): OcrResult
    {
        $startedAt = hrtime(true);
        $warnings = [];
        $pages = [];

        foreach ($this->streamPagesInternal($input, $options, $warnings) as $page) {
            $pages[] = $page;
        }

        $text = implode("\n\n", array_map(static fn (OcrPageResult $p): string => $p->text(), $pages));
        $avgConf = 0.0;
        if ($pages !== []) {
            $sum = array_reduce($pages, static fn (float $carry, OcrPageResult $p): float => $carry + $p->averageConfidence, 0.0);
            $avgConf = round($sum / count($pages), 4);
        }

        $durationMs = round((hrtime(true) - $startedAt) / 1_000_000.0, 2);

        return new OcrResult(
            id: (string) Str::uuid(),
            text: $text,
            averageConfidence: $avgConf,
            fileHash: $input->fileHash,
            pages: $pages,
            qualityReport: DocumentQualityReport::default(),
            trace: new ExecutionTrace(
                engine: $this->pdftotextBinary() !== null ? 'poppler_pdf_native' : 'pure_php_pdf_native',
                driver: 'pdf_native',
                dataLocality: DataLocality::LocalServer,
                stageTimingsMs: ['ocr' => $durationMs],
                cacheHit: false,
                retryCount: 0,
            ),
            warnings: $warnings,
        );
    }

    /**
     * @param  list<OcrWarning>  $warnings
     * @return \Generator<int, OcrPageResult>
     */
    private function streamPagesInternal(OcrDocumentInput $input, OcrOptions $options, array &$warnings): \Generator
    {
        if ($this->inspector->isEncrypted($input->path) && ($input->pdfPassword === null || $input->pdfPassword === '')) {
            throw new PdfPasswordRequiredException;
        }

        $mode = $options->pdfTextLayerMode;

        if ($mode === PdfTextLayerMode::Force) {
            yield from $this->streamRasterizedPages($input, $options, $warnings);

            return;
        }

        if ($mode === PdfTextLayerMode::Redo) {
            if ($this->pdftoppmBinary() !== null && $this->fallbackDriver !== null && $this->fallbackDriver->capabilities()->available) {
                $warnings[] = new OcrWarning(
                    code: 'pdf_redo_delegated_to_force',
                    message: 'PDF text layer redo mode delegated to raster OCR fallback.',
                    severity: 'info',
                );

                yield from $this->streamRasterizedPages($input, $options, $warnings);

                return;
            }

            $warnings[] = new OcrWarning(
                code: 'pdf_redo_fallback_unavailable',
                message: 'PDF redo mode requires pdftoppm and an available fallback OCR driver; falling back to native text extraction.',
                severity: 'warning',
            );
        }

        // Skip mode: extract existing native text layer first, rasterizing only empty pages lazily when tools exist.
        $pdftotext = $this->pdftotextBinary();
        if ($pdftotext !== null) {
            $pages = $this->extractWithPdftotext($pdftotext, $input, $options, $warnings);
        } elseif ($input->pdfPassword !== null && $input->pdfPassword !== '') {
            throw new BinaryNotFoundException(
                'pdftotext',
                "Poppler 'pdftotext' is required to decrypt password-protected PDFs.",
            );
        } else {
            $pages = $this->extractWithPurePhp($input, $options, $warnings);
        }

        yield from $this->streamWithEmptyPageFallback($pages, $input, $options, $warnings);
    }

    /**
     * @param  list<OcrWarning>  $warnings
     * @return list<OcrPageResult>
     */
    private function extractWithPdftotext(string $binary, OcrDocumentInput $input, OcrOptions $options, array &$warnings): array
    {
        $effectiveMaxPages = $this->effectiveMaxPages($options);
        $args = [
            $binary,
            '-bbox-layout',
            '-enc', 'UTF-8',
            '-f', '1',
            '-l', (string) $effectiveMaxPages,
        ];

        if ($input->pdfPassword !== null && $input->pdfPassword !== '') {
            $args[] = '-upw';
            $args[] = $input->pdfPassword;
        }

        $args[] = $input->path;
        $args[] = '-';

        $process = new Process($args);
        $process->setTimeout((float) $this->timeoutSeconds());

        try {
            $process->mustRun();
            $xml = $process->getOutput();
            $pages = $this->parseBboxLayoutXml($xml, $options);

            if ($pages !== []) {
                return $pages;
            }
        } catch (ProcessTimedOutException) {
            throw new OcrException('PDF text extraction timed out.', 'pdf_extract_timeout', 504);
        } catch (ProcessFailedException $exception) {
            $stderr = strtolower($exception->getProcess()->getErrorOutput());
            if (str_contains($stderr, 'incorrect password') || str_contains($stderr, 'password')) {
                throw new PdfPasswordRequiredException(message: 'Incorrect password for encrypted PDF.');
            }

            $warnings[] = new OcrWarning(
                code: 'pdftotext_bbox_failed',
                message: 'Poppler bbox extraction failed; falling back to pure-PHP inspector.',
                severity: 'warning',
            );

            return $this->extractWithPurePhp($input, $options, $warnings);
        }

        return [];
    }

    /**
     * @return list<OcrPageResult>
     */
    private function parseBboxLayoutXml(string $xml, OcrOptions $options): array
    {
        if (trim($xml) === '') {
            return [];
        }

        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $loaded) {
            return [];
        }

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('x', 'http://www.w3.org/1999/xhtml');
        $pageNodes = $xpath->query('//x:page | //page');

        if ($pageNodes === false) {
            return [];
        }

        $pages = [];
        $pageNumber = 1;
        $effectiveMaxPages = $this->effectiveMaxPages($options);

        foreach ($pageNodes as $pageNode) {
            if (! $pageNode instanceof \DOMElement) {
                continue;
            }

            if ($options->pageNumbers !== [] && ! in_array($pageNumber, $options->pageNumbers, true)) {
                $pageNumber++;

                continue;
            }

            $pageW = max(1.0, (float) ($pageNode->getAttribute('width') ?: 612));
            $pageH = max(1.0, (float) ($pageNode->getAttribute('height') ?: 792));

            $words = [];
            $lines = [];
            $blocks = [];

            $blockNodes = $xpath->query('.//x:block | .//block', $pageNode);
            if ($blockNodes !== false) {
                foreach ($blockNodes as $blockNode) {
                    if (! $blockNode instanceof \DOMElement) {
                        continue;
                    }

                    $blockLines = [];
                    $lineNodes = $xpath->query('.//x:line | .//line', $blockNode);
                    if ($lineNodes !== false) {
                        foreach ($lineNodes as $lineNode) {
                            if (! $lineNode instanceof \DOMElement) {
                                continue;
                            }

                            $lineWords = [];
                            $wordNodes = $xpath->query('.//x:word | .//word', $lineNode);
                            if ($wordNodes !== false) {
                                foreach ($wordNodes as $wordNode) {
                                    if (! $wordNode instanceof \DOMElement) {
                                        continue;
                                    }

                                    $wordText = trim($wordNode->textContent);
                                    if ($wordText === '') {
                                        continue;
                                    }

                                    $xMin = (float) $wordNode->getAttribute('xMin');
                                    $yMin = (float) $wordNode->getAttribute('yMin');
                                    $xMax = (float) $wordNode->getAttribute('xMax');
                                    $yMax = (float) $wordNode->getAttribute('yMax');

                                    $word = new OcrWord(
                                        text: $wordText,
                                        confidence: 1.0,
                                        bbox: BoundingBox::fromPixels(
                                            $xMin,
                                            $yMin,
                                            max(0.0, $xMax - $xMin),
                                            max(0.0, $yMax - $yMin),
                                            (int) ceil($pageW),
                                            (int) ceil($pageH),
                                        ),
                                    );

                                    $lineWords[] = $word;
                                    $words[] = $word;
                                }
                            }

                            if ($lineWords !== []) {
                                $lineBbox = $this->unionBboxes(array_map(static fn (OcrWord $w): BoundingBox => $w->bbox, $lineWords));
                                $line = new OcrLine(
                                    text: implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $lineWords)),
                                    confidence: 1.0,
                                    bbox: $lineBbox,
                                    words: $lineWords,
                                );
                                $blockLines[] = $line;
                                $lines[] = $line;
                            }
                        }
                    }

                    if ($blockLines !== []) {
                        $blockBbox = $this->unionBboxes(array_map(static fn (OcrLine $l): BoundingBox => $l->bbox, $blockLines));
                        $blocks[] = new OcrBlock(
                            text: implode("\n", array_map(static fn (OcrLine $l): string => $l->text, $blockLines)),
                            confidence: 1.0,
                            bbox: $blockBbox,
                            lines: $blockLines,
                        );
                    }
                }
            }

            $pages[] = new OcrPageResult(
                pageNumber: $pageNumber,
                widthPx: (int) round($pageW),
                heightPx: (int) round($pageH),
                sourceType: PageSourceType::NativePdfText,
                isBlankCandidate: false,
                inkCoverageRatio: $words !== [] ? 0.08 : 0.0,
                orientationDegrees: 0,
                averageConfidence: $words !== [] ? 1.0 : 0.0,
                blocks: $blocks,
                lines: $lines,
                words: $words,
            );

            $pageNumber++;

            if (count($pages) >= $effectiveMaxPages) {
                break;
            }
        }

        return $pages;
    }

    /**
     * @param  list<OcrWarning>  $warnings
     * @return list<OcrPageResult>
     */
    private function extractWithPurePhp(OcrDocumentInput $input, OcrOptions $options, array &$warnings): array
    {
        $rawPages = $this->inspector->extractPages($input->path);
        $pages = [];
        $effectiveMaxPages = $this->effectiveMaxPages($options);

        foreach ($rawPages as $rawPage) {
            $pageNumber = $rawPage['page_number'];
            if ($options->pageNumbers !== [] && ! in_array($pageNumber, $options->pageNumbers, true)) {
                continue;
            }

            $text = trim($rawPage['text']);
            if ($text === '') {
                $pages[] = new OcrPageResult(
                    pageNumber: $pageNumber,
                    widthPx: 612,
                    heightPx: 792,
                    sourceType: PageSourceType::NativePdfText,
                    averageConfidence: 0.0,
                );
            } else {
                $pages[] = $this->buildSyntheticTextPage($pageNumber, $text);
            }

            if (count($pages) >= $effectiveMaxPages) {
                break;
            }
        }

        if ($this->pdftotextBinary() === null) {
            $warnings[] = new OcrWarning(
                code: 'pure_php_pdf_fallback',
                message: 'Poppler pdftotext is not installed; used pure-PHP PDF text extraction.',
                severity: 'info',
            );
        }

        return $pages;
    }

    /**
     * @param  list<OcrPageResult>  $pages
     * @param  list<OcrWarning>  $warnings
     * @return \Generator<int, OcrPageResult>
     */
    private function streamWithEmptyPageFallback(
        array $pages,
        OcrDocumentInput $input,
        OcrOptions $options,
        array &$warnings,
    ): \Generator {
        $pdftoppm = $this->pdftoppmBinary();
        $fallbackDriver = $this->fallbackDriver;
        $canFallback = $pdftoppm !== null
            && $fallbackDriver !== null
            && $fallbackDriver->capabilities()->available;

        foreach ($pages as $index => $page) {
            if ($page->words !== []) {
                yield $index => $page;

                continue;
            }

            if (! $canFallback || $pdftoppm === null || $fallbackDriver === null) {
                $warnings[] = new OcrWarning(
                    code: 'native_text_empty_fallback_unavailable',
                    message: "Page {$page->pageNumber} contains no native text layer and no raster OCR fallback is available.",
                    severity: 'warning',
                    page: $page->pageNumber,
                );
                yield $index => $page;

                continue;
            }

            $ocrPage = $this->rasterizeSinglePageAndOcr($pdftoppm, $fallbackDriver, $input, $options, $page->pageNumber, $warnings);
            yield $index => $ocrPage ?? $page;
        }
    }

    /**
     * @param  list<OcrWarning>  $warnings
     * @return \Generator<int, OcrPageResult>
     */
    private function streamRasterizedPages(OcrDocumentInput $input, OcrOptions $options, array &$warnings): \Generator
    {
        $pdftoppm = $this->pdftoppmBinary();
        if ($pdftoppm === null) {
            throw new BinaryNotFoundException('pdftoppm', "Poppler 'pdftoppm' is required for PDF raster OCR (force mode).");
        }

        if ($this->fallbackDriver === null || ! $this->fallbackDriver->capabilities()->available) {
            throw new BinaryNotFoundException(
                $this->fallbackDriver?->name() ?? 'tesseract',
                'No available fallback OCR driver is configured for PDF force OCR mode.',
            );
        }

        $totalPages = max(1, $this->inspector->pageCount($input->path));
        $maxPages = $this->effectiveMaxPages($options);
        $yielded = 0;

        for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++) {
            if ($options->pageNumbers !== [] && ! in_array($pageNumber, $options->pageNumbers, true)) {
                continue;
            }

            if ($yielded >= $maxPages) {
                $warnings[] = new OcrWarning(
                    code: 'pdf_page_limit_reached',
                    message: "Stopped rasterizing PDF after {$maxPages} pages.",
                    severity: 'warning',
                );
                break;
            }

            $ocrPage = $this->rasterizeSinglePageAndOcr($pdftoppm, $this->fallbackDriver, $input, $options, $pageNumber, $warnings);
            if ($ocrPage !== null) {
                yield $yielded++ => $ocrPage;
            }
        }
    }

    /**
     * @param  list<OcrWarning>  $warnings
     */
    private function rasterizeSinglePageAndOcr(
        string $pdftoppm,
        OcrDriver $fallbackDriver,
        OcrDocumentInput $input,
        OcrOptions $options,
        int $pageNumber,
        array &$warnings,
    ): ?OcrPageResult {
        $dpi = $options->dpi ?? 300;
        $safeDpi = max(72, min(600, $dpi));
        $configuredMaxMp = $this->maxImageMegapixels();
        $maxMp = max(1, min($configuredMaxMp, $options->maxMegapixels ?? $configuredMaxMp));
        $maxSide = max(1, (int) floor(sqrt($maxMp * 1_000_000.0)));
        $scaleTo = min($maxSide, max(1000, (int) round(($safeDpi / 72.0) * 792.0)));

        return $this->scratchFiles->withWorkspace(
            function (string $workspaceDir) use ($pdftoppm, $fallbackDriver, $input, $options, $pageNumber, $safeDpi, $scaleTo, &$warnings): ?OcrPageResult {
                $prefix = $workspaceDir.DIRECTORY_SEPARATOR.'page';
                $args = [
                    $pdftoppm,
                    '-png',
                    '-r',
                    (string) $safeDpi,
                    '-scale-to',
                    (string) $scaleTo,
                    '-f',
                    (string) $pageNumber,
                    '-l',
                    (string) $pageNumber,
                ];

                if ($input->pdfPassword !== null && $input->pdfPassword !== '') {
                    $args[] = '-upw';
                    $args[] = $input->pdfPassword;
                }

                $args[] = $input->path;
                $args[] = $prefix;

                $process = new Process($args);
                $process->setTimeout((float) $this->timeoutSeconds());

                try {
                    $process->mustRun();
                } catch (ProcessTimedOutException) {
                    $warnings[] = new OcrWarning(
                        code: 'pdftoppm_timeout',
                        message: "Timed out while rasterizing PDF page {$pageNumber} with pdftoppm.",
                        severity: 'warning',
                        page: $pageNumber,
                    );

                    return null;
                } catch (ProcessFailedException $exception) {
                    $stderr = mb_substr(trim($exception->getProcess()->getErrorOutput()), 0, 500, 'UTF-8');
                    $context = ['exit_code' => $exception->getProcess()->getExitCode()];
                    if ($stderr !== '') {
                        $context['stderr'] = (new LogRedactor)->redactString($stderr);
                    }

                    $warnings[] = new OcrWarning(
                        code: 'pdftoppm_failed',
                        message: "Failed to rasterize PDF page {$pageNumber} with pdftoppm.",
                        severity: 'warning',
                        page: $pageNumber,
                        context: $context,
                    );

                    return null;
                }

                $matches = glob($prefix.'*.png');
                if (! is_array($matches) || $matches === []) {
                    $warnings[] = new OcrWarning(
                        code: 'pdftoppm_empty_output',
                        message: "Poppler pdftoppm produced no image output for PDF page {$pageNumber}.",
                        severity: 'warning',
                        page: $pageNumber,
                    );

                    return null;
                }

                $pageImagePath = $matches[0];
                $pageInput = OcrDocumentInput::fromPath(
                    path: $pageImagePath,
                    originalFilename: "page-{$pageNumber}.png",
                    mimeType: 'image/png',
                );
                $pageOptions = new OcrOptions(
                    profile: $options->profile,
                    languages: $options->languages,
                    pdfTextLayerMode: PdfTextLayerMode::Skip,
                    dpi: $safeDpi,
                    oem: $options->oem,
                    psm: $options->psm,
                    useCache: $options->useCache,
                    region: $options->region,
                    preprocessOverrides: $options->preprocessOverrides,
                    userWordsPath: $options->userWordsPath,
                    userPatternsPath: $options->userPatternsPath,
                );

                $result = $fallbackDriver->scan($pageInput, $pageOptions);
                $first = $result->pages[0] ?? null;

                if ($first === null) {
                    $warnings[] = new OcrWarning(
                        code: 'fallback_ocr_empty',
                        message: "Fallback OCR driver returned no page output for PDF page {$pageNumber}.",
                        severity: 'warning',
                        page: $pageNumber,
                    );

                    return null;
                }

                return new OcrPageResult(
                    pageNumber: $pageNumber,
                    widthPx: $first->widthPx,
                    heightPx: $first->heightPx,
                    sourceType: PageSourceType::OcrImage,
                    isBlankCandidate: $first->isBlankCandidate,
                    inkCoverageRatio: $first->inkCoverageRatio,
                    orientationDegrees: $first->orientationDegrees,
                    averageConfidence: $first->averageConfidence,
                    blocks: $first->blocks,
                    lines: $first->lines,
                    words: $first->words,
                );
            },
        );
    }

    private function buildSyntheticTextPage(int $pageNumber, string $text): OcrPageResult
    {
        $rawLines = preg_split('/\R/', $text) ?: [];
        $nonEmptyLines = array_values(array_filter(array_map('trim', $rawLines), static fn (string $line): bool => $line !== ''));

        $lineCount = max(1, count($nonEmptyLines));
        $lineHeight = min(0.035, 0.88 / $lineCount);

        $words = [];
        $lines = [];

        foreach ($nonEmptyLines as $lineIndex => $lineText) {
            $tokens = preg_split('/\s+/', $lineText) ?: [];
            $tokenCount = max(1, count($tokens));
            $y = round(0.05 + ($lineIndex * $lineHeight), 4);
            $step = min(0.18, 0.86 / $tokenCount);
            $lineWords = [];

            foreach ($tokens as $tokenIndex => $token) {
                $word = new OcrWord(
                    text: $token,
                    confidence: 1.0,
                    bbox: (new BoundingBox(
                        x: round(0.07 + ($tokenIndex * $step), 4),
                        y: $y,
                        w: round(max(0.02, $step * 0.88), 4),
                        h: round(max(0.015, $lineHeight * 0.78), 4),
                    ))->clamp(),
                );
                $lineWords[] = $word;
                $words[] = $word;
            }

            if ($lineWords !== []) {
                $lines[] = new OcrLine(
                    text: $lineText,
                    confidence: 1.0,
                    bbox: $this->unionBboxes(array_map(static fn (OcrWord $w): BoundingBox => $w->bbox, $lineWords)),
                    words: $lineWords,
                );
            }
        }

        $blocks = $lines !== []
            ? [
                new OcrBlock(
                    text: implode("\n", $nonEmptyLines),
                    confidence: 1.0,
                    bbox: $this->unionBboxes(array_map(static fn (OcrLine $l): BoundingBox => $l->bbox, $lines)),
                    lines: $lines,
                ),
            ]
            : [];

        return new OcrPageResult(
            pageNumber: $pageNumber,
            widthPx: 612,
            heightPx: 792,
            sourceType: PageSourceType::NativePdfText,
            isBlankCandidate: false,
            inkCoverageRatio: $words !== [] ? 0.08 : 0.0,
            orientationDegrees: 0,
            averageConfidence: $words !== [] ? 1.0 : 0.0,
            blocks: $blocks,
            lines: $lines,
            words: $words,
        );
    }

    /**
     * @param  list<BoundingBox>  $boxes
     */
    private function unionBboxes(array $boxes): BoundingBox
    {
        $union = $boxes[0];
        for ($i = 1, $count = count($boxes); $i < $count; $i++) {
            $union = $union->union($boxes[$i]);
        }

        return $union;
    }

    private function pdftotextBinary(): ?string
    {
        $configured = function_exists('config') ? config('ocr.drivers.pdf_native.pdftotext_binary') : null;

        return $this->binaryLocator->locate('pdftotext', is_string($configured) ? $configured : null);
    }

    private function pdftoppmBinary(): ?string
    {
        $configured = function_exists('config') ? config('ocr.drivers.pdf_native.pdftoppm_binary') : null;

        return $this->binaryLocator->locate('pdftoppm', is_string($configured) ? $configured : null);
    }

    private function timeoutSeconds(): int
    {
        if (! function_exists('config')) {
            return 60;
        }

        $configured = config('ocr.limits.process_timeout_seconds', 60);

        return is_int($configured) || is_numeric($configured) ? max(1, (int) $configured) : 60;
    }

    private function effectiveMaxPages(OcrOptions $options): int
    {
        $configured = $this->maxPdfPages();
        if ($options->maxPages !== null && $options->maxPages > 0) {
            return min($configured, $options->maxPages);
        }

        return $configured;
    }

    private function maxPdfPages(): int
    {
        if (! function_exists('config')) {
            return 50;
        }

        $configured = config('ocr.limits.max_pdf_pages', 50);

        return is_int($configured) || is_numeric($configured) ? max(1, (int) $configured) : 50;
    }

    private function maxImageMegapixels(): int
    {
        if (! function_exists('config')) {
            return 50;
        }

        $configured = config('ocr.limits.max_image_megapixels', 50);

        return is_int($configured) || is_numeric($configured) ? max(1, (int) $configured) : 50;
    }
}
