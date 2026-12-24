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
 * Native PDF text extractor supporting `skip`, `redo`, and `force` modes using Poppler
 * (`pdftotext` / `pdftoppm` / `pdfdetach`) via argument-array Process execution when installed,
 * with pure-PHP embedded XML (Factur-X / ZUGFeRD), AcroForm field extraction, and text fallback.
 *
 * @api
 */
final class PdfNativeDriver implements OcrDriver
{
    private const int MAX_PDF_BYTES = 52_428_800;

    private const int MAX_XML_STREAM_BYTES = 8_388_608;

    private const int MAX_XML_DEPTH = 16;

    private const int MAX_XML_NODES = 5000;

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
        $structuredPayload = null;
        $engine = null;
        $index = 0;

        foreach ($this->streamPagesInternal($input, $options, $warnings, $structuredPayload, $engine) as $page) {
            yield $index++ => $page;
        }
    }

    public function scan(OcrDocumentInput $input, OcrOptions $options): OcrResult
    {
        $startedAt = hrtime(true);
        $warnings = [];
        $structuredPayload = null;
        $engine = null;
        $pages = [];

        foreach ($this->streamPagesInternal($input, $options, $warnings, $structuredPayload, $engine) as $page) {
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
            structuredPayload: $structuredPayload,
            trace: new ExecutionTrace(
                engine: $engine ?? ($this->pdftotextBinary() !== null ? 'poppler_pdf_native' : 'pure_php_pdf_native'),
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
     * Extract embedded Factur-X / ZUGFeRD / XRechnung XML payload using pure-PHP stream parsing
     * with an optional pdfdetach argument-array fallback when available.
     *
     * @return array{filename: string, xml: string, payload: array<string, mixed>}|null
     */
    public function extractEmbeddedXml(string $path, #[\SensitiveParameter] ?string $pdfPassword = null): ?array
    {
        $encrypted = $this->inspector->isEncrypted($path);

        if (! $encrypted) {
            $pure = $this->extractEmbeddedXmlPurePhp($path);
            if ($pure !== null) {
                return $pure;
            }
        }

        $pdfdetach = $this->pdfdetachBinary();
        if ($pdfdetach !== null) {
            return $this->extractEmbeddedXmlViaPdfdetach($pdfdetach, $path, $pdfPassword);
        }

        return null;
    }

    /**
     * Extract PDF /AcroForm field names and values using a binary-free pure-PHP parser.
     *
     * @return array<string, string>
     */
    public function extractAcroFormFields(string $path): array
    {
        if ($this->inspector->isEncrypted($path)) {
            return [];
        }

        $bytes = $this->readBoundedPdf($path);
        if ($bytes === '') {
            return [];
        }

        $objects = $this->parsePdfObjects($bytes);
        /** @var array<string, string> $fields */
        $fields = [];
        /** @var array<int, true> $visited */
        $visited = [];

        foreach ($objects as $object) {
            $dict = $object['dictionary'];
            if (preg_match('/\/AcroForm\s+(\d+)\s+\d+\s+R/', $dict, $ref) === 1) {
                $acroId = (int) $ref[1];
                if (isset($objects[$acroId])) {
                    $this->collectFieldArrayRefs($objects[$acroId]['dictionary'], $objects, $fields, $visited, '', 0);
                }
            } elseif (preg_match('/\/AcroForm\s*<<(.+?)>>/s', $dict, $inline) === 1) {
                $this->collectFieldArrayRefs($inline[1], $objects, $fields, $visited, '', 0);
            }
        }

        if ($fields === []) {
            foreach ($objects as $objId => $object) {
                if (isset($visited[$objId])) {
                    continue;
                }

                $dict = $object['dictionary'];
                if (preg_match('/\/FT\s*\/(?:Tx|Btn|Ch|Sig)\b/', $dict) === 1 && str_contains($dict, '/T')) {
                    $this->collectAcroFormFieldObject($objId, $objects, $fields, $visited, '', 0);
                }
            }
        }

        return $fields;
    }

    /**
     * @param  list<OcrWarning>  $warnings
     * @param  array<string, mixed>|null  $structuredPayload
     * @return \Generator<int, OcrPageResult>
     */
    private function streamPagesInternal(
        OcrDocumentInput $input,
        OcrOptions $options,
        array &$warnings,
        ?array &$structuredPayload = null,
        ?string &$engine = null,
    ): \Generator {
        if ($this->inspector->isEncrypted($input->path) && ($input->pdfPassword === null || $input->pdfPassword === '')) {
            throw new PdfPasswordRequiredException;
        }

        $mode = $options->pdfTextLayerMode;

        if ($mode === PdfTextLayerMode::Force) {
            $engine = 'poppler_raster_force';
            yield from $this->streamRasterizedPages($input, $options, $warnings);

            return;
        }

        // Fast-path 1: Embedded XML (Factur-X / ZUGFeRD / attached XML).
        if ($this->boolConfig('ocr.drivers.pdf_native.extract_embedded_xml', true)) {
            $embedded = $this->extractEmbeddedXml($input->path, $input->pdfPassword);
            if ($embedded !== null) {
                $engine = 'embedded_xml';
                $structuredPayload = [
                    'source_filename' => $embedded['filename'],
                    'embedded_xml' => $embedded['payload'],
                ];

                yield 0 => $this->buildStructuredSourcePage(
                    pageNumber: 1,
                    sourceType: PageSourceType::EmbeddedXml,
                    lines: $this->flattenStructuredPayloadLines($embedded['payload']),
                );

                return;
            }
        }

        // Fast-path 2: Pure-PHP AcroForm / widget annotation fields.
        if ($this->boolConfig('ocr.drivers.pdf_native.extract_acroforms', true) && ! $this->inspector->isEncrypted($input->path)) {
            $acroFields = $this->extractAcroFormFields($input->path);
            if ($acroFields !== []) {
                $engine = 'acroform';
                $structuredPayload = [
                    'acroform_fields' => $acroFields,
                ];

                $fieldLines = [];
                foreach ($acroFields as $fieldName => $fieldValue) {
                    $fieldLines[] = "{$fieldName}: {$fieldValue}";
                }

                yield 0 => $this->buildStructuredSourcePage(
                    pageNumber: 1,
                    sourceType: PageSourceType::Acroform,
                    lines: $fieldLines,
                );

                return;
            }
        }

        // Extract existing native text layer first (shared by Skip and selective Redo modes).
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

        if ($mode === PdfTextLayerMode::Redo) {
            yield from $this->streamSelectiveRedoPages($pages, $input, $options, $warnings, $engine);

            return;
        }

        yield from $this->streamWithEmptyPageFallback($pages, $input, $options, $warnings);
    }

    /**
     * Selectively re-OCR pages with empty or broken-encoding native text layers while preserving clean pages.
     *
     * @param  list<OcrPageResult>  $pages
     * @param  list<OcrWarning>  $warnings
     * @return \Generator<int, OcrPageResult>
     */
    private function streamSelectiveRedoPages(
        array $pages,
        OcrDocumentInput $input,
        OcrOptions $options,
        array &$warnings,
        ?string &$engine,
    ): \Generator {
        $pdftoppm = $this->pdftoppmBinary();
        $fallbackDriver = $this->fallbackDriver;
        $canFallback = $pdftoppm !== null
            && $fallbackDriver !== null
            && $fallbackDriver->capabilities()->available;

        $reprocessedCount = 0;

        foreach ($pages as $index => $page) {
            if (! $this->isPageTextBroken($page)) {
                yield $index => $page;

                continue;
            }

            if (! $canFallback) {
                $warnings[] = new OcrWarning(
                    code: 'pdf_redo_fallback_unavailable',
                    message: "Page {$page->pageNumber} was flagged for re-OCR, but pdftoppm or fallback OCR driver is unavailable.",
                    severity: 'warning',
                    page: $page->pageNumber,
                );
                yield $index => $page;

                continue;
            }

            $ocrPage = $this->rasterizeSinglePageAndOcr($pdftoppm, $fallbackDriver, $input, $options, $page->pageNumber, $warnings);
            if ($ocrPage !== null) {
                $reprocessedCount++;
                $warnings[] = new OcrWarning(
                    code: 'pdf_redo_page_reprocessed',
                    message: "Re-OCR completed for page {$page->pageNumber} due to missing or broken native text encoding.",
                    severity: 'info',
                    page: $page->pageNumber,
                );
                yield $index => $ocrPage;
            } else {
                yield $index => $page;
            }
        }

        if ($reprocessedCount > 0) {
            $engine = 'pdf_native_redo_mixed';
        }
    }

    private function isPageTextBroken(OcrPageResult $page): bool
    {
        if ($page->words === []) {
            return true;
        }

        $text = $page->text();
        if (trim($text) === '') {
            return true;
        }

        if (str_contains($text, "\u{FFFD}") || preg_match('/\(cid:\d+\)/i', $text) === 1) {
            return true;
        }

        $totalChars = mb_strlen($text, 'UTF-8');
        if ($totalChars === 0) {
            return true;
        }

        $controlCount = preg_match_all('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text);
        if (is_int($controlCount) && ($controlCount / $totalChars) > 0.02) {
            return true;
        }

        $garbledCount = preg_match_all('/[^\p{L}\p{N}\p{P}\p{Z}\p{Sc}\r\n\t+\-=%\/]/u', $text);
        if (is_int($garbledCount) && ($garbledCount / $totalChars) > 0.25) {
            return true;
        }

        return $page->averageConfidence > 0.0 && $page->averageConfidence < 0.5;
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

            if (! $canFallback) {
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

    private function pdfdetachBinary(): ?string
    {
        $configured = function_exists('config') ? config('ocr.drivers.pdf_native.pdfdetach_binary') : null;

        return $this->binaryLocator->locate('pdfdetach', is_string($configured) ? $configured : null);
    }

    private function boolConfig(string $key, bool $default): bool
    {
        if (! function_exists('config')) {
            return $default;
        }

        return (bool) config($key, $default);
    }

    /**
     * @return array{filename: string, xml: string, payload: array<string, mixed>}|null
     */
    private function extractEmbeddedXmlPurePhp(string $path): ?array
    {
        $bytes = $this->readBoundedPdf($path);
        if ($bytes === '') {
            return null;
        }

        $objects = $this->parsePdfObjects($bytes);

        // Pass 1: Look for /Filespec dictionaries pointing to .xml /EF streams (Factur-X / ZUGFeRD / XRechnung).
        foreach ($objects as $object) {
            $dict = $object['dictionary'];
            if (! str_contains($dict, '/EF') && ! str_contains($dict, '/Filespec')) {
                continue;
            }

            $filename = $this->extractPdfDictString($dict, 'UF') ?? $this->extractPdfDictString($dict, 'F') ?? '';
            if (preg_match('/\/EF\s*<<[^>]*\/(?:UF|F)\s+(\d+)\s+\d+\s+R/s', $dict, $efMatch) !== 1) {
                continue;
            }

            $efObjId = (int) $efMatch[1];
            if (! isset($objects[$efObjId])) {
                continue;
            }

            $efDict = $objects[$efObjId]['dictionary'];
            $isXmlMime = preg_match('/\/Subtype\s*\/(?:text#2Fxml|application#2Fxml|XML)\b/i', $efDict) === 1;
            $isXmlName = $filename !== '' && str_ends_with(strtolower($filename), '.xml');
            if (! $isXmlMime && ! $isXmlName) {
                continue;
            }

            $stream = $this->decodePdfStream($objects[$efObjId]);
            if ($stream === null || ! $this->looksLikeEmbeddedDocumentXml($stream)) {
                continue;
            }

            $payload = $this->parseXmlSafely($stream);
            if ($payload !== null) {
                return [
                    'filename' => $filename !== '' ? basename($filename) : 'embedded.xml',
                    'xml' => $stream,
                    'payload' => $payload,
                ];
            }
        }

        // Pass 2: Inspect standalone /EmbeddedFile XML streams (skipping XMP /Type /Metadata packets).
        foreach ($objects as $object) {
            $dict = $object['dictionary'];
            if (preg_match('/\/Type\s*\/Metadata\b/', $dict) === 1) {
                continue;
            }

            if (preg_match('/\/Subtype\s*\/(?:text#2Fxml|application#2Fxml|XML)\b/i', $dict) !== 1) {
                continue;
            }

            $stream = $this->decodePdfStream($object);
            if ($stream === null || ! $this->looksLikeEmbeddedDocumentXml($stream)) {
                continue;
            }

            $payload = $this->parseXmlSafely($stream);
            if ($payload !== null) {
                return [
                    'filename' => 'embedded.xml',
                    'xml' => $stream,
                    'payload' => $payload,
                ];
            }
        }

        return null;
    }

    /**
     * @return array{filename: string, xml: string, payload: array<string, mixed>}|null
     */
    private function extractEmbeddedXmlViaPdfdetach(
        string $pdfdetach,
        string $path,
        #[\SensitiveParameter] ?string $pdfPassword,
    ): ?array {
        $listArgs = [$pdfdetach, '-list'];
        if ($pdfPassword !== null && $pdfPassword !== '') {
            $listArgs[] = '-upw';
            $listArgs[] = $pdfPassword;
        }
        $listArgs[] = $path;

        $listProcess = new Process($listArgs);
        $listProcess->setTimeout((float) $this->timeoutSeconds());

        try {
            $listProcess->mustRun();
        } catch (ProcessTimedOutException|ProcessFailedException) {
            return null;
        }

        $lines = preg_split('/\R/', $listProcess->getOutput()) ?: [];
        $xmlIndex = null;
        $xmlName = 'embedded.xml';

        foreach ($lines as $line) {
            if (preg_match('/^\s*(\d+):\s*(.+\.xml)\s*$/i', $line, $match) === 1) {
                $xmlIndex = (int) $match[1];
                $xmlName = basename(trim($match[2]));
                break;
            }
        }

        if ($xmlIndex === null) {
            return null;
        }

        return $this->scratchFiles->withWorkspace(
            function (string $dir) use ($pdfdetach, $path, $pdfPassword, $xmlIndex, $xmlName): ?array {
                $targetPath = $dir.DIRECTORY_SEPARATOR.'attached.xml';
                $saveArgs = [$pdfdetach, '-save', (string) $xmlIndex, '-o', $targetPath];
                if ($pdfPassword !== null && $pdfPassword !== '') {
                    $saveArgs[] = '-upw';
                    $saveArgs[] = $pdfPassword;
                }
                $saveArgs[] = $path;

                $saveProcess = new Process($saveArgs);
                $saveProcess->setTimeout((float) $this->timeoutSeconds());

                try {
                    $saveProcess->mustRun();
                } catch (ProcessTimedOutException|ProcessFailedException) {
                    return null;
                }

                if (! is_file($targetPath)) {
                    return null;
                }

                $size = filesize($targetPath);
                if ($size === false || $size <= 0 || $size > self::MAX_XML_STREAM_BYTES) {
                    return null;
                }

                $xml = @file_get_contents($targetPath, false, null, 0, self::MAX_XML_STREAM_BYTES);
                if (! is_string($xml) || ! $this->looksLikeEmbeddedDocumentXml($xml)) {
                    return null;
                }

                $payload = $this->parseXmlSafely($xml);

                return $payload !== null
                    ? ['filename' => $xmlName, 'xml' => $xml, 'payload' => $payload]
                    : null;
            },
        );
    }

    private function looksLikeEmbeddedDocumentXml(string $stream): bool
    {
        $trimmed = ltrim($stream, "\xEF\xBB\xBF \t\r\n");
        if (! str_starts_with($trimmed, '<?xml') && ! str_starts_with($trimmed, '<')) {
            return false;
        }

        // Ignore Adobe XMP metadata packets when scanning for embedded document XML.
        if (str_contains($trimmed, 'x:xmpmeta') || str_contains($trimmed, 'http://www.w3.org/1999/02/22-rdf-syntax-ns#')) {
            return false;
        }

        return true;
    }

    /**
     * XXE-safe XML parser rejecting DOCTYPE/ENTITY declarations and loading with LIBXML_NONET.
     *
     * @return array<string, mixed>|null
     */
    private function parseXmlSafely(string $xml): ?array
    {
        $trimmed = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
        if ($trimmed === '' || strlen($trimmed) > self::MAX_XML_STREAM_BYTES) {
            return null;
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $trimmed) === 1) {
            return null;
        }

        $doc = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadXML($trimmed, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $loaded || ! $doc->documentElement instanceof \DOMElement) {
            return null;
        }

        $nodeCount = 0;

        return [
            'root' => $doc->documentElement->localName,
            'namespace' => $doc->documentElement->namespaceURI,
            'data' => $this->domElementToArray($doc->documentElement, 0, $nodeCount),
        ];
    }

    /**
     * @return array<string, mixed>|string
     */
    private function domElementToArray(\DOMElement $element, int $depth, int &$nodeCount): array|string
    {
        if ($depth >= self::MAX_XML_DEPTH || ++$nodeCount > self::MAX_XML_NODES) {
            return trim($element->textContent);
        }

        /** @var array<string, mixed> $attributes */
        $attributes = [];
        foreach ($element->attributes as $attr) {
            if ($attr instanceof \DOMAttr) {
                $attributes[$attr->localName] = $attr->value;
            }
        }

        /** @var array<string, mixed> $children */
        $children = [];
        $hasElementChild = false;

        foreach ($element->childNodes as $child) {
            if (! $child instanceof \DOMElement) {
                continue;
            }
            $hasElementChild = true;
            $key = $child->localName;
            $value = $this->domElementToArray($child, $depth + 1, $nodeCount);

            if (! array_key_exists($key, $children)) {
                $children[$key] = $value;
            } elseif (is_array($children[$key]) && array_is_list($children[$key])) {
                $children[$key][] = $value;
            } else {
                $children[$key] = [$children[$key], $value];
            }
        }

        if (! $hasElementChild) {
            $text = trim($element->textContent);
            if ($attributes === []) {
                return $text;
            }

            return ['@attributes' => $attributes, '@text' => $text];
        }

        if ($attributes !== []) {
            $children['@attributes'] = $attributes;
        }

        return $children;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function flattenStructuredPayloadLines(array $payload, string $prefix = '', int $depth = 0): array
    {
        if ($depth > 8) {
            return [];
        }

        $lines = [];
        foreach ($payload as $key => $value) {
            if ($key === '@attributes' || $key === 'namespace') {
                continue;
            }

            $label = $prefix !== '' ? "{$prefix}.{$key}" : $key;
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed !== '') {
                    $lines[] = "{$label}: {$trimmed}";
                }
            } elseif (is_int($value) || is_float($value)) {
                $lines[] = "{$label}: {$value}";
            } elseif (is_array($value)) {
                foreach ($this->flattenStructuredPayloadLines($this->stringifyKeys($value), $label, $depth + 1) as $line) {
                    $lines[] = $line;
                }
            }

            if (count($lines) >= 200) {
                break;
            }
        }

        return $lines;
    }

    /**
     * @param  list<string>  $textLines
     */
    private function buildStructuredSourcePage(int $pageNumber, PageSourceType $sourceType, array $textLines): OcrPageResult
    {
        $cleanLines = array_values(array_filter(array_map('trim', $textLines), static fn (string $line): bool => $line !== ''));
        if ($cleanLines === []) {
            return new OcrPageResult(
                pageNumber: $pageNumber,
                widthPx: 612,
                heightPx: 792,
                sourceType: $sourceType,
                isBlankCandidate: false,
                averageConfidence: 1.0,
            );
        }

        $lineHeight = min(0.035, 0.88 / max(1, count($cleanLines)));
        $words = [];
        $lines = [];

        foreach ($cleanLines as $lineIndex => $lineText) {
            $tokens = preg_split('/\s+/', $lineText) ?: [];
            $step = min(0.18, 0.86 / max(1, count($tokens)));
            $y = round(0.05 + ($lineIndex * $lineHeight), 4);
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

            $lines[] = new OcrLine(
                text: $lineText,
                confidence: 1.0,
                bbox: $this->unionBboxes(array_map(static fn (OcrWord $w): BoundingBox => $w->bbox, $lineWords)),
                words: $lineWords,
            );
        }

        return new OcrPageResult(
            pageNumber: $pageNumber,
            widthPx: 612,
            heightPx: 792,
            sourceType: $sourceType,
            isBlankCandidate: false,
            inkCoverageRatio: 0.08,
            orientationDegrees: 0,
            averageConfidence: 1.0,
            blocks: [
                new OcrBlock(
                    text: implode("\n", $cleanLines),
                    confidence: 1.0,
                    bbox: $this->unionBboxes(array_map(static fn (OcrLine $l): BoundingBox => $l->bbox, $lines)),
                    lines: $lines,
                ),
            ],
            lines: $lines,
            words: $words,
        );
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     * @param  array<string, string>  $fields
     * @param  array<int, true>  $visited
     */
    private function collectFieldArrayRefs(
        string $dict,
        array $objects,
        array &$fields,
        array &$visited,
        string $prefix,
        int $depth,
    ): void {
        if ($depth > 8) {
            return;
        }

        if (preg_match('/\/Fields\s*\[([^\]]*)\]/s', $dict, $match) !== 1) {
            return;
        }

        if (preg_match_all('/(\d+)\s+\d+\s+R/', $match[1], $refs) > 0) {
            foreach ($refs[1] as $refId) {
                $this->collectAcroFormFieldObject((int) $refId, $objects, $fields, $visited, $prefix, $depth + 1);
            }
        }
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     * @param  array<string, string>  $fields
     * @param  array<int, true>  $visited
     */
    private function collectAcroFormFieldObject(
        int $objId,
        array $objects,
        array &$fields,
        array &$visited,
        string $prefix,
        int $depth,
    ): void {
        if ($depth > 8 || isset($visited[$objId]) || ! isset($objects[$objId])) {
            return;
        }

        $visited[$objId] = true;
        $dict = $objects[$objId]['dictionary'];

        $partialName = $this->extractPdfDictString($dict, 'T');
        $fullName = $partialName !== null && $partialName !== ''
            ? ($prefix !== '' ? "{$prefix}.{$partialName}" : $partialName)
            : $prefix;

        $value = $this->extractPdfDictValue($dict, 'V');
        if ($fullName !== '' && $value !== null) {
            $fields[$fullName] = $value;
        }

        if (preg_match('/\/Kids\s*\[([^\]]*)\]/s', $dict, $kidsMatch) === 1) {
            if (preg_match_all('/(\d+)\s+\d+\s+R/', $kidsMatch[1], $refs) > 0) {
                foreach ($refs[1] as $kidId) {
                    $this->collectAcroFormFieldObject((int) $kidId, $objects, $fields, $visited, $fullName, $depth + 1);
                }
            }
        }
    }

    private function extractPdfDictValue(string $dict, string $key): ?string
    {
        $str = $this->extractPdfDictString($dict, $key);
        if ($str !== null) {
            return $str;
        }

        if (preg_match('/\/'.preg_quote($key, '/').'\s*\/([A-Za-z0-9_.+#-]+)/', $dict, $nameMatch) === 1) {
            return $this->decodePdfName($nameMatch[1]);
        }

        if (preg_match('/\/'.preg_quote($key, '/').'\s*\[([^\]]*)\]/s', $dict, $arrMatch) === 1) {
            $items = [];
            if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]*>/', $arrMatch[1], $tokens) > 0) {
                foreach ($tokens[0] as $token) {
                    $decoded = str_starts_with($token, '(')
                        ? $this->decodePdfLiteral(substr($token, 1, -1))
                        : $this->decodePdfHex(substr($token, 1, -1));
                    if ($decoded !== '') {
                        $items[] = $decoded;
                    }
                }
            }

            return $items !== [] ? implode(', ', $items) : null;
        }

        return null;
    }

    private function extractPdfDictString(string $dict, string $key): ?string
    {
        $pattern = '/\/'.preg_quote($key, '/').'(?![A-Za-z0-9])\s*/';
        if (preg_match($pattern, $dict, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $pos = $match[0][1] + strlen($match[0][0]);
        $length = strlen($dict);
        if ($pos >= $length) {
            return null;
        }

        if ($dict[$pos] === '(') {
            $i = $pos + 1;
            $depth = 1;
            $raw = '';
            while ($i < $length && $depth > 0) {
                $ch = $dict[$i];
                if ($ch === '\\' && $i + 1 < $length) {
                    $raw .= $ch.$dict[$i + 1];
                    $i += 2;

                    continue;
                }
                if ($ch === '(') {
                    $depth++;
                } elseif ($ch === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                $raw .= $ch;
                $i++;
            }

            return $this->decodePdfLiteral($raw);
        }

        if ($dict[$pos] === '<' && ($pos + 1 >= $length || $dict[$pos + 1] !== '<')) {
            $end = strpos($dict, '>', $pos + 1);
            if ($end !== false) {
                return $this->decodePdfHex(substr($dict, $pos + 1, $end - $pos - 1));
            }
        }

        return null;
    }

    private function decodePdfLiteral(string $raw): string
    {
        $out = '';
        $len = strlen($raw);
        for ($i = 0; $i < $len; $i++) {
            $ch = $raw[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $next = $raw[++$i];
                if ($next >= '0' && $next <= '7') {
                    $octal = $next;
                    for ($k = 0; $k < 2 && $i + 1 < $len && $raw[$i + 1] >= '0' && $raw[$i + 1] <= '7'; $k++) {
                        $octal .= $raw[++$i];
                    }
                    $out .= chr((int) octdec($octal) & 0xFF);

                    continue;
                }
                $out .= match ($next) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    'b' => "\x08",
                    'f' => "\f",
                    default => $next,
                };

                continue;
            }
            $out .= $ch;
        }

        return $this->decodePdfBytes($out);
    }

    private function decodePdfHex(string $hex): string
    {
        $clean = (string) preg_replace('/\s+/', '', $hex);
        if ($clean === '' || preg_match('/^[0-9A-Fa-f]+$/', $clean) !== 1) {
            return '';
        }

        if (strlen($clean) % 2 === 1) {
            $clean .= '0';
        }

        $bin = hex2bin($clean);

        return is_string($bin) ? $this->decodePdfBytes($bin) : '';
    }

    private function decodePdfName(string $name): string
    {
        return (string) preg_replace_callback(
            '/#([0-9A-Fa-f]{2})/',
            static fn (array $m): string => chr((int) hexdec($m[1])),
            $name,
        );
    }

    private function decodePdfBytes(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return @mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }

        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }

        return @mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    private function readBoundedPdf(string $path): string
    {
        if (! is_file($path)) {
            return '';
        }

        $size = @filesize($path);
        if ($size === false || $size <= 0 || $size > self::MAX_PDF_BYTES) {
            return '';
        }

        $contents = @file_get_contents($path, false, null, 0, self::MAX_PDF_BYTES);

        return is_string($contents) ? $contents : '';
    }

    /**
     * @return array<int, array{dictionary: string, stream: ?string}>
     */
    private function parsePdfObjects(string $bytes): array
    {
        $objects = [];
        $length = strlen($bytes);
        $cursor = 0;

        while ($cursor < $length) {
            if (preg_match('/(\d+)\s+\d+\s+obj\b/', $bytes, $match, PREG_OFFSET_CAPTURE, $cursor) !== 1) {
                break;
            }

            $objId = (int) $match[1][0];
            $headerEnd = $match[0][1] + strlen($match[0][0]);
            $endObjPos = strpos($bytes, 'endobj', $headerEnd);
            if ($endObjPos === false) {
                break;
            }

            $streamPos = false;
            $dataStart = 0;
            $search = $headerEnd;

            while ($search < $endObjPos) {
                $candidate = strpos($bytes, 'stream', $search);
                if ($candidate === false || $candidate >= $endObjPos) {
                    break;
                }

                $prev = $candidate > 0 ? $bytes[$candidate - 1] : "\n";
                $after = $candidate + 6;
                if ($prev !== '/' && str_contains("\x00\t\n\x0C\r ()<>[]{}/%", $prev) && $after < $length) {
                    if ($bytes[$after] === "\r" && $after + 1 < $length && $bytes[$after + 1] === "\n") {
                        $streamPos = $candidate;
                        $dataStart = $after + 2;
                        break;
                    }
                    if ($bytes[$after] === "\n" || $bytes[$after] === "\r") {
                        $streamPos = $candidate;
                        $dataStart = $after + 1;
                        break;
                    }
                }

                $search = $after;
            }

            if ($streamPos !== false) {
                $dictionary = substr($bytes, $headerEnd, $streamPos - $headerEnd);
                $streamData = null;

                if (preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $dictionary, $lenMatch) === 1) {
                    $declaredLen = (int) $lenMatch[1];
                    if ($declaredLen >= 0 && $declaredLen <= self::MAX_PDF_BYTES && ($dataStart + $declaredLen) <= $length) {
                        $streamData = substr($bytes, $dataStart, $declaredLen);
                        $afterEnd = strpos($bytes, 'endobj', $dataStart + $declaredLen);
                        $cursor = $afterEnd !== false ? $afterEnd + 6 : $endObjPos + 6;
                        $objects[$objId] = ['dictionary' => $dictionary, 'stream' => $streamData];

                        continue;
                    }
                }

                $endStreamPos = strpos($bytes, 'endstream', $dataStart);
                if ($endStreamPos !== false) {
                    $streamData = rtrim(substr($bytes, $dataStart, $endStreamPos - $dataStart), "\r\n");
                    $afterEnd = strpos($bytes, 'endobj', $endStreamPos + 9);
                    $cursor = $afterEnd !== false ? $afterEnd + 6 : $endStreamPos + 9;
                } else {
                    $cursor = $endObjPos + 6;
                }

                $objects[$objId] = ['dictionary' => $dictionary, 'stream' => $streamData];
            } else {
                $objects[$objId] = [
                    'dictionary' => substr($bytes, $headerEnd, $endObjPos - $headerEnd),
                    'stream' => null,
                ];
                $cursor = $endObjPos + 6;
            }
        }

        return $objects;
    }

    /**
     * @param  array{dictionary: string, stream: ?string}  $object
     */
    private function decodePdfStream(array $object): ?string
    {
        $raw = $object['stream'];
        if ($raw === null || $raw === '') {
            return null;
        }

        $dict = $object['dictionary'];
        if (preg_match('/\/Filter\b/', $dict) !== 1) {
            return strlen($raw) <= self::MAX_XML_STREAM_BYTES ? $raw : null;
        }

        if (preg_match('/\/Filter\s*(?:\/FlateDecode|\[\s*\/FlateDecode\s*\])/', $dict) !== 1) {
            return null;
        }

        $inflated = @gzuncompress($raw, self::MAX_XML_STREAM_BYTES);
        if (! is_string($inflated) && strlen($raw) > 2) {
            $inflated = @gzinflate(substr($raw, 2), self::MAX_XML_STREAM_BYTES);
        }

        return is_string($inflated) ? $inflated : null;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringifyKeys(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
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
