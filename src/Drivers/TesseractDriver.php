<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Drivers;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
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
use Phoenixpev\Anagnosis\Data\PageImageContext;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Enums\PageSourceType;
use Phoenixpev\Anagnosis\Exceptions\BinaryNotFoundException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\PdfPasswordRequiredException;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;
use Phoenixpev\Anagnosis\Pipeline\PostProcessPipeline;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\MegapixelLimitStage;
use Phoenixpev\Anagnosis\Pipeline\PreProcessPipeline;
use Phoenixpev\Anagnosis\Pipeline\Profiles\ProfileRegistry;
use Phoenixpev\Anagnosis\Pipeline\QualityAdvisor;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Local Tesseract CLI driver executing strictly via Symfony Process argument arrays,
 * with OMP_THREAD_LIMIT, Unix-only nice priority, TSV bounding-box parsing, and page-level caching.
 *
 * @api
 */
final class TesseractDriver implements OcrDriver
{
    /** @var list<string>|null */
    private ?array $installedLanguagesCache = null;

    public function __construct(
        private readonly BinaryLocator $binaryLocator = new BinaryLocator,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
        private readonly ProfileRegistry $profiles = new ProfileRegistry,
        private readonly PreProcessPipeline $preProcessPipeline = new PreProcessPipeline,
        private readonly PostProcessPipeline $postProcessPipeline = new PostProcessPipeline,
        private readonly QualityAdvisor $qualityAdvisor = new QualityAdvisor,
        private readonly PurePhpPdfInspector $pdfInspector = new PurePhpPdfInspector,
        private readonly ?CacheFactory $cacheFactory = null,
    ) {}

    public function name(): string
    {
        return 'tesseract';
    }

    public function privacyProfile(): PrivacyProfile
    {
        return PrivacyProfile::localServer('Tesseract OCR');
    }

    public function capabilities(): DriverCapabilities
    {
        $binary = $this->locateBinary();

        if ($binary === null) {
            return new DriverCapabilities(
                available: false,
                locality: DataLocality::LocalServer,
                requiresConsent: false,
                unavailableReason: "Binary 'tesseract' not found in PATH",
                supportedMimeTypes: $this->supportedMimeTypes(),
                installedLanguages: [],
                supportsStreaming: true,
                supportsRegions: true,
            );
        }

        return new DriverCapabilities(
            available: true,
            locality: DataLocality::LocalServer,
            requiresConsent: false,
            unavailableReason: null,
            supportedMimeTypes: $this->supportedMimeTypes(),
            installedLanguages: $this->installedLanguages($binary),
            supportsStreaming: true,
            supportsRegions: true,
        );
    }

    /**
     * Clear cached language discovery output (Octane-safe).
     */
    public function flush(): void
    {
        $this->installedLanguagesCache = null;
    }

    /**
     * @return \Generator<int, OcrPageResult>
     */
    public function scanPages(OcrDocumentInput $input, OcrOptions $options): \Generator
    {
        $binary = $this->requireBinary();

        if ($input->mimeType === 'application/pdf') {
            foreach ($this->scanPdfPages($binary, $input, $options) as $index => $page) {
                yield $index => $page;
            }

            return;
        }

        $warnings = [];
        $cacheHit = false;
        $qualityReport = null;
        $retryCount = 0;
        $page = $this->processImageFile($binary, $input->path, $input->mimeType, 1, $options, $warnings, $cacheHit, $qualityReport, $retryCount);

        yield 0 => $page;
    }

    public function scan(OcrDocumentInput $input, OcrOptions $options): OcrResult
    {
        $binary = $this->requireBinary();
        $startedAt = hrtime(true);

        /** @var list<OcrWarning> $warnings */
        $warnings = [];
        $cacheHit = false;
        $qualityReport = null;
        $retryCount = 0;
        $pages = [];

        if ($input->mimeType === 'application/pdf') {
            foreach ($this->scanPdfPages($binary, $input, $options, $warnings, $qualityReport, $retryCount) as $page) {
                $pages[] = $page;
            }
        } else {
            $pages[] = $this->processImageFile($binary, $input->path, $input->mimeType, 1, $options, $warnings, $cacheHit, $qualityReport, $retryCount);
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
            qualityReport: $qualityReport ?? DocumentQualityReport::default(),
            trace: new ExecutionTrace(
                engine: 'tesseract',
                driver: 'tesseract',
                dataLocality: DataLocality::LocalServer,
                stageTimingsMs: ['ocr' => $durationMs],
                cacheHit: $cacheHit,
                retryCount: $retryCount,
            ),
            warnings: $warnings,
        );
    }

    /**
     * Check whether two OCR page results materially disagree using normalized token/character similarity.
     */
    public function disagreesWith(
        OcrPageResult $primary,
        OcrPageResult $secondary,
        float $similarityThreshold = 0.80,
    ): bool {
        $textA = $this->normalizeComparableText($primary->text());
        $textB = $this->normalizeComparableText($secondary->text());

        if ($textA === '' && $textB === '') {
            return false;
        }

        if ($textA === '' || $textB === '') {
            return true;
        }

        if ($textA === $textB) {
            return false;
        }

        $similarity = $this->computeTextSimilarity($textA, $textB);

        return $similarity < max(0.0, min(1.0, $similarityThreshold));
    }

    /**
     * Fast zonal re-OCR helper cropping strictly to the requested bounding box
     * without running the full-page pre-processing pipeline.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function reocrRegion(string $imagePath, BoundingBox $bbox, array $overrides = []): OcrPageResult
    {
        if (! $this->isReadableFile($imagePath)) {
            throw new OcrException('Region source image could not be read.', 'tesseract_region_unreadable', 422);
        }

        $binary = $this->requireBinary();
        $region = $bbox->clamp();

        if ($region->w <= 0.0 || $region->h <= 0.0) {
            return new OcrPageResult(
                pageNumber: 1,
                widthPx: 0,
                heightPx: 0,
                sourceType: PageSourceType::OcrImage,
                isBlankCandidate: true,
            );
        }

        $rawLanguages = $overrides['languages'] ?? ['eng'];
        /** @var list<string> $languages */
        $languages = [];
        if (is_array($rawLanguages)) {
            foreach ($rawLanguages as $lang) {
                if (is_string($lang) && trim($lang) !== '') {
                    $languages[] = trim($lang);
                }
            }
        }

        $dpiRaw = $overrides['dpi'] ?? 300;
        $dpi = is_int($dpiRaw) || is_numeric($dpiRaw) ? max(72, min(1200, (int) $dpiRaw)) : 300;
        $oemRaw = $overrides['oem'] ?? 3;
        $oem = is_int($oemRaw) || is_numeric($oemRaw) ? max(0, min(3, (int) $oemRaw)) : 3;
        $psmRaw = $overrides['psm'] ?? 6;
        $psm = is_int($psmRaw) || is_numeric($psmRaw) ? max(0, min(13, (int) $psmRaw)) : 6;
        $pageNumRaw = $overrides['page_number'] ?? 1;
        $pageNumber = is_int($pageNumRaw) ? max(1, $pageNumRaw) : 1;

        $options = new OcrOptions(
            languages: $languages !== [] ? $languages : ['eng'],
            dpi: $dpi,
            oem: $oem,
            psm: $psm,
            useCache: false,
            region: $region,
            userWordsPath: is_string($overrides['user_words_path'] ?? null) ? $overrides['user_words_path'] : null,
            userPatternsPath: is_string($overrides['user_patterns_path'] ?? null) ? $overrides['user_patterns_path'] : null,
        );

        return $this->scratchFiles->withWorkspace(
            function (string $workspaceDir) use ($binary, $imagePath, $region, $options, $oem, $psm, $dpi, $pageNumber): OcrPageResult {
                $cropped = $this->cropToRegionInto($imagePath, $region, $workspaceDir.DIRECTORY_SEPARATOR.'zone.png');
                if ($cropped === null) {
                    throw new OcrException('Unable to crop image region for zonal re-OCR.', 'tesseract_region_crop_failed', 500);
                }

                $tsv = $this->runTesseractTsv($binary, $cropped['path'], $options, $oem, $psm, $dpi);

                return $this->parseTsv($tsv, $cropped['width'], $cropped['height'], $pageNumber, $region);
            },
        );
    }

    /**
     * Parse Tesseract TSV output into normalized [0..1] OcrWord/OcrLine/OcrBlock hierarchy.
     */
    public function parseTsv(
        string $tsv,
        int $widthPx,
        int $heightPx,
        int $pageNumber = 1,
        ?BoundingBox $regionOffset = null,
    ): OcrPageResult {
        $safeW = max(1, $widthPx);
        $safeH = max(1, $heightPx);
        $rows = preg_split('/\R/', $tsv) ?: [];

        /** @var array<string, list<OcrWord>> $lineWordsMap */
        $lineWordsMap = [];
        /** @var array<int, array<string, true>> $blockLinesMap */
        $blockLinesMap = [];
        /** @var list<OcrWord> $allWords */
        $allWords = [];

        foreach ($rows as $index => $row) {
            if ($index === 0 && str_starts_with(trim($row), 'level')) {
                continue;
            }

            if (trim($row) === '') {
                continue;
            }

            $columns = explode("\t", $row, 12);
            if (count($columns) < 12) {
                continue;
            }

            $level = (int) $columns[0];
            if ($level !== 5) {
                continue;
            }

            $blockNum = (int) $columns[2];
            $parNum = (int) $columns[3];
            $lineNum = (int) $columns[4];
            $left = (float) $columns[6];
            $top = (float) $columns[7];
            $wordW = (float) $columns[8];
            $wordH = (float) $columns[9];
            $rawConf = (float) $columns[10];
            $text = trim($columns[11]);

            if ($text === '' || $rawConf < 0.0) {
                continue;
            }

            $confidence = max(0.0, min(1.0, round($rawConf / 100.0, 4)));
            $bbox = BoundingBox::fromPixels($left, $top, max(0.0, $wordW), max(0.0, $wordH), $safeW, $safeH);

            if ($regionOffset !== null) {
                $bbox = (new BoundingBox(
                    x: $regionOffset->x + ($bbox->x * $regionOffset->w),
                    y: $regionOffset->y + ($bbox->y * $regionOffset->h),
                    w: $bbox->w * $regionOffset->w,
                    h: $bbox->h * $regionOffset->h,
                ))->clamp();
            }

            $word = new OcrWord(
                text: $text,
                confidence: $confidence,
                bbox: $bbox,
            );

            $lineKey = "{$blockNum}:{$parNum}:{$lineNum}";
            $lineWordsMap[$lineKey][] = $word;
            $allWords[] = $word;

            $blockLinesMap[$blockNum][$lineKey] = true;
        }

        $linesByKey = [];
        $allLines = [];

        foreach ($lineWordsMap as $lineKey => $words) {
            $bbox = $this->unionBboxes(array_map(static fn (OcrWord $w): BoundingBox => $w->bbox, $words));
            $confSum = array_reduce($words, static fn (float $carry, OcrWord $w): float => $carry + $w->confidence, 0.0);

            $line = new OcrLine(
                text: implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $words)),
                confidence: round($confSum / count($words), 4),
                bbox: $bbox,
                words: $words,
            );

            $linesByKey[$lineKey] = $line;
            $allLines[] = $line;
        }

        $blocks = [];
        foreach ($blockLinesMap as $lineKeySet) {
            $blockLines = [];
            foreach (array_keys($lineKeySet) as $key) {
                if (isset($linesByKey[$key])) {
                    $blockLines[] = $linesByKey[$key];
                }
            }

            if ($blockLines === []) {
                continue;
            }

            $bbox = $this->unionBboxes(array_map(static fn (OcrLine $l): BoundingBox => $l->bbox, $blockLines));
            $confSum = array_reduce($blockLines, static fn (float $carry, OcrLine $l): float => $carry + $l->confidence, 0.0);

            $blocks[] = new OcrBlock(
                text: implode("\n", array_map(static fn (OcrLine $l): string => $l->text, $blockLines)),
                confidence: round($confSum / count($blockLines), 4),
                bbox: $bbox,
                lines: $blockLines,
            );
        }

        $avgConfidence = 0.0;
        if ($allWords !== []) {
            $sum = array_reduce($allWords, static fn (float $carry, OcrWord $w): float => $carry + $w->confidence, 0.0);
            $avgConfidence = round($sum / count($allWords), 4);
        }

        return new OcrPageResult(
            pageNumber: $pageNumber,
            widthPx: $regionOffset !== null ? (int) round($safeW / max(0.01, $regionOffset->w)) : $safeW,
            heightPx: $regionOffset !== null ? (int) round($safeH / max(0.01, $regionOffset->h)) : $safeH,
            sourceType: PageSourceType::OcrImage,
            isBlankCandidate: $allWords === [],
            inkCoverageRatio: 0.0,
            orientationDegrees: 0,
            averageConfidence: $avgConfidence,
            blocks: $blocks,
            lines: $allLines,
            words: $allWords,
        );
    }

    /**
     * @param  list<OcrWarning>  $warnings
     * @return \Generator<int, OcrPageResult>
     */
    private function scanPdfPages(
        string $binary,
        OcrDocumentInput $input,
        OcrOptions $options,
        array &$warnings = [],
        ?DocumentQualityReport &$qualityReport = null,
        int &$retryCount = 0,
    ): \Generator {
        if ($this->pdfInspector->isEncrypted($input->path) && ($input->pdfPassword === null || $input->pdfPassword === '')) {
            throw new PdfPasswordRequiredException;
        }

        $pdftoppmConfigured = function_exists('config') ? config('ocr.drivers.pdf_native.pdftoppm_binary') : null;
        $pdftoppm = $this->binaryLocator->locate('pdftoppm', is_string($pdftoppmConfigured) ? $pdftoppmConfigured : null);

        if ($pdftoppm === null) {
            throw new BinaryNotFoundException('pdftoppm', "Poppler 'pdftoppm' is required to rasterize PDF pages for Tesseract OCR.");
        }

        $totalPages = max(1, $this->pdfInspector->pageCount($input->path));
        $maxPages = $options->maxPages ?? $this->intConfig('ocr.limits.max_pdf_pages', 50);
        $profileConfig = $this->profiles->get($options->profile);
        $dpi = $options->dpi ?? $profileConfig['dpi'];
        $yielded = 0;

        for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++) {
            if ($options->pageNumbers !== [] && ! in_array($pageNumber, $options->pageNumbers, true)) {
                continue;
            }

            if ($yielded >= $maxPages) {
                $warnings[] = new OcrWarning(
                    code: 'pdf_page_limit_reached',
                    message: "Stopped processing PDF after {$maxPages} pages.",
                    severity: 'warning',
                );
                break;
            }

            $page = $this->scratchFiles->withWorkspace(
                function (string $workspaceDir) use ($pdftoppm, $binary, $input, $options, $pageNumber, $dpi, &$warnings, &$qualityReport, &$retryCount): OcrPageResult {
                    $prefix = $workspaceDir.DIRECTORY_SEPARATOR.'page';
                    $safeDpi = max(72, min(600, $dpi));
                    $configuredMaxMp = max(1, $this->intConfig('ocr.limits.max_image_megapixels', 50));
                    $maxMp = max(1, min($configuredMaxMp, $options->maxMegapixels ?? $configuredMaxMp));
                    $maxSide = max(1, (int) floor(sqrt($maxMp * 1_000_000.0)));
                    $scaleTo = min($maxSide, max(1000, (int) round(($safeDpi / 72.0) * 792.0)));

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
                    $process->setTimeout((float) $this->intConfig('ocr.limits.process_timeout_seconds', 60));

                    try {
                        $process->mustRun();
                    } catch (ProcessTimedOutException) {
                        throw new OcrException(
                            "Rasterizing PDF page {$pageNumber} timed out.",
                            'pdf_rasterize_timeout',
                            504,
                            ['page' => $pageNumber],
                        );
                    } catch (ProcessFailedException $exception) {
                        $rawStderr = trim($exception->getProcess()->getErrorOutput());
                        $exitCode = $exception->getProcess()->getExitCode();
                        $scrubbedStderr = $input->pdfPassword !== null && $input->pdfPassword !== ''
                            ? str_replace($input->pdfPassword, LogRedactor::REDACTED, $rawStderr)
                            : $rawStderr;
                        $stderrForCheck = str_replace($input->path, '[INPUT_PATH]', $scrubbedStderr);

                        if (str_contains(strtolower($stderrForCheck), 'password')) {
                            $passwordContext = ['page' => $pageNumber];
                            if ($exitCode !== null) {
                                $passwordContext['exit_code'] = $exitCode;
                            }

                            throw new PdfPasswordRequiredException(
                                message: $input->pdfPassword !== null && $input->pdfPassword !== ''
                                    ? 'The provided PDF password was incorrect.'
                                    : 'This PDF is password protected.',
                                context: $passwordContext,
                            );
                        }

                        $stderr = mb_substr($scrubbedStderr, 0, 1000, 'UTF-8');
                        $context = [
                            'page' => $pageNumber,
                            'exit_code' => $exitCode,
                        ];
                        if ($stderr !== '') {
                            $context['stderr'] = (new LogRedactor)->redactString($stderr);
                        }

                        throw new OcrException(
                            "Failed to rasterize PDF page {$pageNumber}.",
                            'pdf_rasterize_failed',
                            500,
                            $context,
                        );
                    }

                    $matches = glob($prefix.'*.png');
                    if (! is_array($matches) || $matches === []) {
                        throw new OcrException("Rasterizer produced no image for PDF page {$pageNumber}.", 'pdf_rasterize_empty', 500);
                    }

                    $cacheHit = false;

                    return $this->processImageFile($binary, $matches[0], 'image/png', $pageNumber, $options, $warnings, $cacheHit, $qualityReport, $retryCount);
                },
            );

            yield $yielded => $page;
            $yielded++;
        }
    }

    /**
     * @param  list<OcrWarning>  $warnings
     */
    private function processImageFile(
        string $binary,
        string $imagePath,
        string $mimeType,
        int $pageNumber,
        OcrOptions $options,
        array &$warnings,
        bool &$cacheHit,
        ?DocumentQualityReport &$qualityReport,
        int &$retryCount = 0,
    ): OcrPageResult {
        $imageHash = hash_file('sha256', $imagePath);
        $safeHash = is_string($imageHash) ? $imageHash : '';
        $cacheKey = $safeHash !== '' ? $this->pageCacheKey($safeHash, $options) : null;

        if ($cacheKey !== null && $this->shouldUsePageCache($options)) {
            $cached = $this->readCachedPage($cacheKey);
            if ($cached !== null) {
                $cacheHit = true;

                return $cached;
            }
        }

        $extension = match (strtolower($mimeType)) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/tiff' => 'tiff',
            'image/bmp' => 'bmp',
            'image/gif' => 'gif',
            default => 'png',
        };

        $page = $this->scratchFiles->withLocalCopy(
            $imagePath,
            $extension,
            function (string $workingPath) use ($binary, $mimeType, $pageNumber, $options, &$warnings, &$qualityReport, &$retryCount): OcrPageResult {
                $info = @getimagesize($workingPath);
                $widthPx = is_array($info) ? $info[0] : 1;
                $heightPx = is_array($info) ? $info[1] : 1;

                $profileConfig = $this->profiles->get($options->profile);
                $dpi = $options->dpi ?? $profileConfig['dpi'];

                $preCapContext = (new MegapixelLimitStage)->handle(
                    new PageImageContext(
                        pageNumber: $pageNumber,
                        imagePath: $workingPath,
                        mimeType: $mimeType,
                        widthPx: $widthPx,
                        heightPx: $heightPx,
                        profile: $options->profile,
                        dpi: $dpi,
                        overrides: $options->preprocessOverrides,
                    ),
                    static fn (PageImageContext $ctx): PageImageContext => $ctx,
                );
                foreach ($preCapContext->warnings as $warning) {
                    $warnings[] = $warning;
                }

                $pageQualityReport = $this->qualityAdvisor->analyze($preCapContext->imagePath);
                if ($qualityReport === null) {
                    $qualityReport = $pageQualityReport;
                }

                $context = new PageImageContext(
                    pageNumber: $pageNumber,
                    imagePath: $preCapContext->imagePath,
                    mimeType: $mimeType,
                    widthPx: $preCapContext->widthPx,
                    heightPx: $preCapContext->heightPx,
                    profile: $options->profile,
                    dpi: $dpi,
                    overrides: $options->preprocessOverrides,
                );

                $processed = $this->preProcessPipeline->process($context);
                foreach ($processed->warnings as $warning) {
                    $warnings[] = $warning;
                }

                $ocrPath = $processed->imagePath;
                $ocrW = $processed->widthPx;
                $ocrH = $processed->heightPx;

                if ($options->region !== null) {
                    $cropped = $this->cropToRegion($ocrPath, $options->region);
                    if ($cropped !== null) {
                        $ocrPath = $cropped['path'];
                        $ocrW = $cropped['width'];
                        $ocrH = $cropped['height'];
                    }
                }

                $tsv = $this->runTesseractTsv($binary, $ocrPath, $options, $profileConfig['oem'], $profileConfig['psm'], $dpi);
                $parsed = $this->parseTsv($tsv, $ocrW, $ocrH, $pageNumber, $options->region);

                $isBlank = $parsed->words === [] && ($pageQualityReport->inkCoverageRatio < 0.005);

                $retryThreshold = $this->autoRetryThreshold();
                if (
                    ! $isBlank
                    && $parsed->words !== []
                    && $retryThreshold > 0.0
                    && $parsed->averageConfidence < $retryThreshold
                    && ($options->customOptions['disable_auto_retry'] ?? false) !== true
                ) {
                    $effectivePsm = max(0, min(13, $options->psm ?? $profileConfig['psm']));
                    $retryPsm = match ($effectivePsm) {
                        6 => 4,
                        4 => 11,
                        default => 6,
                    };

                    $retryCount++;
                    $retryTsv = $this->runTesseractTsv($binary, $ocrPath, $options, $profileConfig['oem'], $retryPsm, $dpi);
                    $retryParsed = $this->parseTsv($retryTsv, $ocrW, $ocrH, $pageNumber, $options->region);

                    if ($retryParsed->averageConfidence > $parsed->averageConfidence) {
                        $warnings[] = new OcrWarning(
                            code: 'tesseract_auto_retried',
                            message: "Retried page {$pageNumber} with PSM {$retryPsm} and improved confidence from ".round($parsed->averageConfidence, 3).' to '.round($retryParsed->averageConfidence, 3).'.',
                            severity: 'info',
                            page: $pageNumber,
                        );
                        $parsed = $retryParsed;
                    }
                }

                $page = new OcrPageResult(
                    pageNumber: $parsed->pageNumber,
                    widthPx: $parsed->widthPx,
                    heightPx: $parsed->heightPx,
                    sourceType: PageSourceType::OcrImage,
                    isBlankCandidate: $isBlank,
                    inkCoverageRatio: $pageQualityReport->inkCoverageRatio,
                    orientationDegrees: $processed->rotationDegrees,
                    averageConfidence: $parsed->averageConfidence,
                    blocks: $parsed->blocks,
                    lines: $parsed->lines,
                    words: $parsed->words,
                );

                return $this->postProcessPipeline->process($page);
            },
        );

        if ($cacheKey !== null && $this->shouldUsePageCache($options)) {
            $this->writeCachedPage($cacheKey, $page);
        }

        return $page;
    }

    private function runTesseractTsv(
        string $binary,
        string $imagePath,
        OcrOptions $options,
        int $defaultOem,
        int $defaultPsm,
        int $dpi,
    ): string {
        $command = [];

        // Unix-only process priority lowering; strictly skipped on Windows.
        if (PHP_OS_FAMILY !== 'Windows') {
            $niceLevel = $this->intConfig('ocr.limits.process_nice', 10);
            if ($niceLevel > 0) {
                $niceBinary = $this->binaryLocator->locate('nice');
                if ($niceBinary !== null) {
                    $command[] = $niceBinary;
                    $command[] = '-n';
                    $command[] = (string) min(19, $niceLevel);
                }
            }
        }

        $command[] = $binary;
        $command[] = $imagePath;
        $command[] = 'stdout';

        $tessdataDir = function_exists('config') ? config('ocr.drivers.tesseract.tessdata_dir') : null;
        if (is_string($tessdataDir) && trim($tessdataDir) !== '') {
            $command[] = '--tessdata-dir';
            $command[] = trim($tessdataDir);
        }

        $languages = $this->sanitizeLanguages($options->languages);
        if ($languages !== []) {
            $command[] = '-l';
            $command[] = implode('+', $languages);
        }

        $oem = max(0, min(3, $options->oem ?? $defaultOem));
        $psm = max(0, min(13, $options->psm ?? $defaultPsm));

        $command[] = '--oem';
        $command[] = (string) $oem;
        $command[] = '--psm';
        $command[] = (string) $psm;
        $command[] = '--dpi';
        $command[] = (string) max(72, min(1200, $dpi));

        $userWordsPath = $options->userWordsPath ?? $this->stringConfig('ocr.drivers.tesseract.user_words_path');
        if ($this->isSafeReadableOptionFile($userWordsPath)) {
            $command[] = '--user-words';
            $command[] = (string) realpath((string) $userWordsPath);
        }

        $userPatternsPath = $options->userPatternsPath ?? $this->stringConfig('ocr.drivers.tesseract.user_patterns_path');
        if ($this->isSafeReadableOptionFile($userPatternsPath)) {
            $command[] = '--user-patterns';
            $command[] = (string) realpath((string) $userPatternsPath);
        }

        $command[] = 'tsv';

        $ompThreads = (string) max(1, $this->intConfig('ocr.limits.omp_thread_limit', 1));
        $process = new Process($command, env: ['OMP_THREAD_LIMIT' => $ompThreads]);
        $process->setTimeout((float) $this->intConfig('ocr.limits.process_timeout_seconds', 60));

        try {
            $process->mustRun();
        } catch (ProcessTimedOutException) {
            throw new OcrException('Tesseract OCR execution timed out.', 'tesseract_timeout', 504);
        } catch (ProcessFailedException $exception) {
            $stderr = mb_substr(trim($exception->getProcess()->getErrorOutput()), 0, 1000, 'UTF-8');
            $context = ['exit_code' => $exception->getProcess()->getExitCode()];
            if ($stderr !== '') {
                $context['stderr'] = (new LogRedactor)->redactString($stderr);
            }

            throw new OcrException(
                'Tesseract OCR process failed.',
                'tesseract_failed',
                500,
                $context,
            );
        }

        return $process->getOutput();
    }

    /**
     * @return array{path: string, width: int, height: int}|null
     */
    private function cropToRegion(string $imagePath, BoundingBox $region): ?array
    {
        return $this->cropToRegionInto($imagePath, $region, dirname($imagePath).DIRECTORY_SEPARATOR.'region-crop.png');
    }

    /**
     * @return array{path: string, width: int, height: int}|null
     */
    private function cropToRegionInto(string $imagePath, BoundingBox $region, string $outputPath): ?array
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return null;
        }

        $pixels = $region->clamp()->toPixels(imagesx($src), imagesy($src));
        $cropW = max(1, $pixels['w']);
        $cropH = max(1, $pixels['h']);

        $cropped = imagecrop($src, [
            'x' => max(0, $pixels['x']),
            'y' => max(0, $pixels['y']),
            'width' => $cropW,
            'height' => $cropH,
        ]);

        unset($src);

        if (! $cropped instanceof \GdImage) {
            return null;
        }

        try {
            if (! imagepng($cropped, $outputPath, 6)) {
                return null;
            }

            return [
                'path' => $outputPath,
                'width' => imagesx($cropped),
                'height' => imagesy($cropped),
            ];
        } finally {
            unset($cropped);
        }
    }

    /**
     * @return list<string>
     */
    private function installedLanguages(string $binary): array
    {
        if ($this->installedLanguagesCache !== null) {
            return $this->installedLanguagesCache;
        }

        $args = [$binary];
        $tessdataDir = function_exists('config') ? config('ocr.drivers.tesseract.tessdata_dir') : null;
        if (is_string($tessdataDir) && trim($tessdataDir) !== '') {
            $args[] = '--tessdata-dir';
            $args[] = trim($tessdataDir);
        }
        $args[] = '--list-langs';

        $process = new Process($args);
        $process->setTimeout(10.0);

        try {
            $process->mustRun();
            $lines = preg_split('/\R/', $process->getOutput()) ?: [];
            $languages = [];
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_contains($trimmed, 'List of available languages')) {
                    continue;
                }
                if (preg_match('/^[a-zA-Z0-9_]+$/', $trimmed) === 1) {
                    $languages[] = $trimmed;
                }
            }

            $this->installedLanguagesCache = $languages !== [] ? array_values(array_unique($languages)) : ['eng'];
        } catch (\Throwable) {
            $this->installedLanguagesCache = ['eng'];
        }

        return $this->installedLanguagesCache;
    }

    private function locateBinary(): ?string
    {
        $configured = function_exists('config') ? config('ocr.drivers.tesseract.binary') : null;

        return $this->binaryLocator->locate('tesseract', is_string($configured) ? $configured : null);
    }

    private function requireBinary(): string
    {
        $binary = $this->locateBinary();
        if ($binary === null) {
            throw new BinaryNotFoundException('tesseract', "Binary 'tesseract' not found in PATH.");
        }

        return $binary;
    }

    /**
     * @param  list<string>  $languages
     * @return list<string>
     */
    private function sanitizeLanguages(array $languages): array
    {
        $safe = [];
        foreach ($languages as $lang) {
            $trimmed = trim($lang);
            if ($trimmed !== '' && preg_match('/^[a-zA-Z0-9_]+$/', $trimmed) === 1) {
                $safe[] = $trimmed;
            }
        }

        return $safe !== [] ? array_values(array_unique($safe)) : ['eng'];
    }

    private function isSafeReadableOptionFile(?string $path): bool
    {
        if ($path === null || $path === '' || str_contains($path, "\0") || str_starts_with($path, '-')) {
            return false;
        }

        $resolved = realpath($path);
        if ($resolved === false || str_starts_with($resolved, '-') || ! $this->isReadableFile($resolved)) {
            return false;
        }

        $size = @filesize($resolved);

        return is_int($size) && $size > 0 && $size <= 10 * 1024 * 1024;
    }

    private function autoRetryThreshold(): float
    {
        if (! function_exists('config')) {
            return 0.55;
        }

        $raw = config('ocr.drivers.tesseract.auto_retry_threshold', 0.55);

        return is_int($raw) || is_float($raw) || is_numeric($raw)
            ? max(0.0, min(1.0, (float) $raw))
            : 0.55;
    }

    private function stringConfig(string $key): ?string
    {
        if (! function_exists('config')) {
            return null;
        }

        $value = config($key);
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function normalizeComparableText(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)), 'UTF-8');
    }

    private function computeTextSimilarity(string $a, string $b): float
    {
        $tokensA = array_values(array_unique(preg_split('/\s+/u', $a) ?: []));
        $tokensB = array_values(array_unique(preg_split('/\s+/u', $b) ?: []));

        if ($tokensA === [] || $tokensB === []) {
            return 0.0;
        }

        $intersection = count(array_intersect($tokensA, $tokensB));
        $union = count(array_unique([...$tokensA, ...$tokensB]));
        $jaccard = $union > 0 ? $intersection / $union : 0.0;

        if (mb_strlen($a, 'UTF-8') <= 2000 && mb_strlen($b, 'UTF-8') <= 2000) {
            $percent = 0.0;
            similar_text($a, $b, $percent);

            return round(max($jaccard, $percent / 100.0), 4);
        }

        return round($jaccard, 4);
    }

    private function isReadableFile(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return is_readable($path);
        }

        // PHP's is_readable() can return false on Windows ACLs even when fopen() succeeds.
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
    }

    private function shouldUsePageCache(OcrOptions $options): bool
    {
        if (! $options->useCache || $this->cacheFactory === null) {
            return false;
        }

        return function_exists('config')
            ? (bool) config('ocr.pipeline.cache_page_ocr', true)
            : true;
    }

    private function pageCacheKey(string $imageSha256, OcrOptions $options): string
    {
        $prefix = function_exists('config') ? config('ocr.workspace.cache_prefix', 'anagnosis') : 'anagnosis';
        $safePrefix = is_string($prefix) && $prefix !== '' ? $prefix : 'anagnosis';

        return "{$safePrefix}:page_ocr:{$imageSha256}:{$options->cacheKey()}";
    }

    private function readCachedPage(string $key): ?OcrPageResult
    {
        $cache = $this->resolveCache();
        if ($cache === null) {
            return null;
        }

        $raw = $cache->get($key);
        if (! is_array($raw)) {
            return null;
        }

        $stringKeyed = [];
        foreach ($raw as $k => $v) {
            if (is_string($k)) {
                $stringKeyed[$k] = $v;
            }
        }

        return OcrPageResult::fromArray($stringKeyed);
    }

    private function writeCachedPage(string $key, OcrPageResult $page): void
    {
        $cache = $this->resolveCache();
        if ($cache === null) {
            return;
        }

        $ttlMinutes = max(1, $this->intConfig('ocr.pipeline.cache_ttl_minutes', 1440));
        $cache->put($key, $page->toArray(), (new \DateTimeImmutable)->modify("+{$ttlMinutes} minutes"));
    }

    private function resolveCache(): ?CacheRepository
    {
        if ($this->cacheFactory === null) {
            return null;
        }

        $store = function_exists('config') ? config('ocr.workspace.cache_store') : null;

        return $this->cacheFactory->store(is_string($store) && $store !== '' ? $store : null);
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

    /**
     * @return list<string>
     */
    private function supportedMimeTypes(): array
    {
        $defaults = [
            'image/png',
            'image/jpeg',
            'image/bmp',
            'image/gif',
            'image/webp',
            'image/tiff',
            'image/heic',
            'image/heif',
            'application/pdf',
        ];

        if (! function_exists('config')) {
            return $defaults;
        }

        $configured = config('ocr.security.allowed_mime_types', $defaults);
        if (! is_array($configured)) {
            return $defaults;
        }

        $mimes = [];
        foreach ($configured as $mime) {
            if (is_string($mime) && $mime !== '') {
                $mimes[] = $mime;
            }
        }

        return $mimes !== [] ? $mimes : $defaults;
    }

    private function intConfig(string $key, int $default): int
    {
        if (! function_exists('config')) {
            return $default;
        }

        $value = config($key, $default);

        return is_int($value) || is_numeric($value) ? (int) $value : $default;
    }
}
