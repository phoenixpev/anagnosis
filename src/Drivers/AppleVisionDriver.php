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
use Phoenixpev\Anagnosis\Exceptions\BinaryNotFoundException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;

/**
 * macOS-only Apple Vision CLI bridge executing strictly via Symfony Process argument arrays.
 * Reports unavailable cleanly on Windows and Linux without spawning a subprocess.
 *
 * @api
 */
final class AppleVisionDriver implements OcrDriver
{
    /** @var list<string> */
    private const array SUPPORTED_MIME_TYPES = [
        'image/png',
        'image/jpeg',
        'image/tiff',
        'image/heic',
        'image/heif',
        'image/bmp',
        'image/webp',
        'application/pdf',
    ];

    public function __construct(
        private readonly BinaryLocator $binaryLocator = new BinaryLocator,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    public function name(): string
    {
        return 'apple_vision';
    }

    public function privacyProfile(): PrivacyProfile
    {
        return PrivacyProfile::localServer('Apple Vision');
    }

    public function capabilities(): DriverCapabilities
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            return new DriverCapabilities(
                available: false,
                locality: DataLocality::LocalServer,
                requiresConsent: false,
                unavailableReason: 'Apple Vision OCR is only available on macOS (Darwin).',
                supportedMimeTypes: self::SUPPORTED_MIME_TYPES,
                installedLanguages: [],
                supportsStreaming: true,
                supportsRegions: true,
            );
        }

        $binary = $this->locateBinary();
        if ($binary === null) {
            return new DriverCapabilities(
                available: false,
                locality: DataLocality::LocalServer,
                requiresConsent: false,
                unavailableReason: "Configured binary 'ocr.drivers.apple_vision.binary' was not found or is not executable.",
                supportedMimeTypes: self::SUPPORTED_MIME_TYPES,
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
            supportedMimeTypes: self::SUPPORTED_MIME_TYPES,
            installedLanguages: [],
            supportsStreaming: true,
            supportsRegions: true,
        );
    }

    /**
     * @return \Generator<int, OcrPageResult>
     */
    public function scanPages(OcrDocumentInput $input, OcrOptions $options): \Generator
    {
        // Validate platform and binary eagerly before returning the lazy Generator.
        $binary = $this->requireBinary();

        return $this->streamPages($binary, $input, $options);
    }

    public function scan(OcrDocumentInput $input, OcrOptions $options): OcrResult
    {
        $binary = $this->requireBinary();
        $startedAt = hrtime(true);

        /** @var list<OcrPageResult> $pages */
        $pages = [];
        /** @var list<OcrWarning> $warnings */
        $warnings = [];

        foreach ($this->runBinaryAndParse($binary, $input, $options, $warnings) as $page) {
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
                engine: 'apple_vision',
                driver: 'apple_vision',
                dataLocality: DataLocality::LocalServer,
                stageTimingsMs: ['ocr' => $durationMs],
                cacheHit: false,
                retryCount: 0,
            ),
            warnings: $warnings,
        );
    }

    /**
     * @return \Generator<int, OcrPageResult>
     */
    private function streamPages(string $binary, OcrDocumentInput $input, OcrOptions $options): \Generator
    {
        $warnings = [];
        $pages = $this->runBinaryAndParse($binary, $input, $options, $warnings);

        foreach ($pages as $index => $page) {
            yield $index => $page;
        }
    }

    /**
     * @param  list<OcrWarning>  $warnings
     * @return list<OcrPageResult>
     */
    private function runBinaryAndParse(
        string $binary,
        OcrDocumentInput $input,
        OcrOptions $options,
        array &$warnings,
    ): array {
        $extension = $this->extensionForMime($input->mimeType);

        return $this->scratchFiles->withLocalCopy(
            $input->path,
            $extension,
            function (string $workingPath) use ($binary, $input, $options, &$warnings): array {
                $command = [$binary, $workingPath];

                $languages = $this->sanitizeLanguages($options->languages);
                if ($languages !== []) {
                    $command[] = '--languages';
                    $command[] = implode(',', $languages);
                }

                if ($options->pageNumbers !== []) {
                    $safePages = array_values(array_unique(array_filter(
                        $options->pageNumbers,
                        static fn (int $page): bool => $page >= 1,
                    )));
                    if ($safePages !== []) {
                        $command[] = '--pages';
                        $command[] = implode(',', array_map('strval', $safePages));
                    }
                }

                if ($options->region !== null) {
                    $region = $options->region->clamp();
                    $command[] = '--region';
                    $command[] = sprintf('%.6F,%.6F,%.6F,%.6F', $region->x, $region->y, $region->w, $region->h);
                }

                $command[] = '--json';

                $process = new Process($command);
                $process->setTimeout((float) $this->intConfig('ocr.limits.process_timeout_seconds', 60));

                try {
                    $process->mustRun();
                } catch (ProcessTimedOutException) {
                    throw new OcrException('Apple Vision OCR execution timed out.', 'apple_vision_timeout', 504);
                } catch (ProcessFailedException $exception) {
                    $rawStderr = mb_substr(trim($exception->getProcess()->getErrorOutput()), 0, 4096, 'UTF-8');
                    $context = ['exit_code' => $exception->getProcess()->getExitCode()];
                    if ($rawStderr !== '') {
                        $scrubbedStderr = mb_substr(str_replace($workingPath, '[SCRATCH_PATH]', $rawStderr), 0, 1000, 'UTF-8');
                        $context['stderr'] = (new LogRedactor)->redactString($scrubbedStderr);
                    }

                    throw new OcrException('Apple Vision OCR execution failed.', 'apple_vision_failed', 500, $context);
                } catch (ProcessRuntimeException) {
                    throw new OcrException('Apple Vision OCR execution failed.', 'apple_vision_failed', 500);
                }

                $stdout = $process->getOutput();
                $info = @getimagesize($workingPath);
                $widthPx = is_array($info) ? max(1, $info[0]) : 1;
                $heightPx = is_array($info) ? max(1, $info[1]) : 1;

                return $this->parseOutput($stdout, $widthPx, $heightPx, $warnings);
            },
        );
    }

    /**
     * @param  list<OcrWarning>  $warnings
     * @return list<OcrPageResult>
     */
    private function parseOutput(
        string $stdout,
        int $fallbackWidthPx,
        int $fallbackHeightPx,
        array &$warnings,
    ): array {
        $trimmed = trim($stdout);
        if ($trimmed === '') {
            return [
                new OcrPageResult(
                    pageNumber: 1,
                    widthPx: $fallbackWidthPx,
                    heightPx: $fallbackHeightPx,
                    sourceType: PageSourceType::OcrImage,
                    isBlankCandidate: true,
                ),
            ];
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded) && isset($decoded['pages']) && is_array($decoded['pages'])) {
            $pages = [];
            foreach (array_values($decoded['pages']) as $index => $rawPage) {
                if (! is_array($rawPage)) {
                    continue;
                }

                $pages[] = $this->hydratePage(
                    $this->stringKeyedArray($rawPage),
                    $index + 1,
                    $fallbackWidthPx,
                    $fallbackHeightPx,
                );
            }

            if ($pages !== []) {
                return $pages;
            }
        }

        $warnings[] = new OcrWarning(
            code: 'apple_vision_plain_output',
            message: 'Apple Vision helper returned plain text output without bounding-box JSON.',
            severity: 'info',
            page: 1,
        );

        return [$this->plainTextToPage($trimmed, $fallbackWidthPx, $fallbackHeightPx)];
    }

    /**
     * @param  array<string, mixed>  $rawPage
     */
    private function hydratePage(
        array $rawPage,
        int $defaultPageNumber,
        int $fallbackWidthPx,
        int $fallbackHeightPx,
    ): OcrPageResult {
        $pageNumber = is_int($rawPage['page_number'] ?? null) && $rawPage['page_number'] >= 1
            ? $rawPage['page_number']
            : $defaultPageNumber;
        $widthPx = is_int($rawPage['width_px'] ?? null) && $rawPage['width_px'] > 0
            ? $rawPage['width_px']
            : $fallbackWidthPx;
        $heightPx = is_int($rawPage['height_px'] ?? null) && $rawPage['height_px'] > 0
            ? $rawPage['height_px']
            : $fallbackHeightPx;

        $words = [];
        $lines = [];
        $blocks = [];

        $rawWords = $rawPage['words'] ?? null;
        if (is_array($rawWords)) {
            foreach ($rawWords as $rawWord) {
                if (is_array($rawWord)) {
                    $words[] = OcrWord::fromArray($this->stringKeyedArray($rawWord));
                }
            }
        }

        $rawLines = $rawPage['lines'] ?? null;
        if (is_array($rawLines)) {
            foreach ($rawLines as $rawLine) {
                if (is_array($rawLine)) {
                    $line = OcrLine::fromArray($this->stringKeyedArray($rawLine));
                    $lines[] = $line;
                    if ($words === [] && $line->words !== []) {
                        foreach ($line->words as $w) {
                            $words[] = $w;
                        }
                    }
                }
            }
        }

        $rawBlocks = $rawPage['blocks'] ?? null;
        if (is_array($rawBlocks)) {
            foreach ($rawBlocks as $rawBlock) {
                if (is_array($rawBlock)) {
                    $blocks[] = OcrBlock::fromArray($this->stringKeyedArray($rawBlock));
                }
            }
        }

        if ($lines === [] && $words !== []) {
            $bbox = $this->unionBboxes(array_map(static fn (OcrWord $w): BoundingBox => $w->bbox, $words));
            $conf = array_reduce($words, static fn (float $sum, OcrWord $w): float => $sum + $w->confidence, 0.0) / count($words);
            $lines[] = new OcrLine(
                text: implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $words)),
                confidence: round($conf, 4),
                bbox: $bbox,
                words: $words,
            );
        }

        if ($blocks === [] && $lines !== []) {
            $bbox = $this->unionBboxes(array_map(static fn (OcrLine $l): BoundingBox => $l->bbox, $lines));
            $conf = array_reduce($lines, static fn (float $sum, OcrLine $l): float => $sum + $l->confidence, 0.0) / count($lines);
            $blocks[] = new OcrBlock(
                text: implode("\n", array_map(static fn (OcrLine $l): string => $l->text, $lines)),
                confidence: round($conf, 4),
                bbox: $bbox,
                lines: $lines,
            );
        }

        $avgConfRaw = $rawPage['average_confidence'] ?? null;
        if (is_int($avgConfRaw) || is_float($avgConfRaw) || is_numeric($avgConfRaw)) {
            $avgConf = max(0.0, min(1.0, (float) $avgConfRaw));
        } elseif ($words !== []) {
            $avgConf = round(
                array_reduce($words, static fn (float $sum, OcrWord $w): float => $sum + $w->confidence, 0.0) / count($words),
                4,
            );
        } elseif ($lines !== []) {
            $avgConf = round(
                array_reduce($lines, static fn (float $sum, OcrLine $l): float => $sum + $l->confidence, 0.0) / count($lines),
                4,
            );
        } else {
            $avgConf = 0.0;
        }

        return new OcrPageResult(
            pageNumber: $pageNumber,
            widthPx: $widthPx,
            heightPx: $heightPx,
            sourceType: PageSourceType::OcrImage,
            isBlankCandidate: $words === [] && $lines === [],
            inkCoverageRatio: 0.0,
            orientationDegrees: is_int($rawPage['orientation_degrees'] ?? null) ? $rawPage['orientation_degrees'] : 0,
            averageConfidence: $avgConf,
            blocks: $blocks,
            lines: $lines,
            words: $words,
        );
    }

    private function plainTextToPage(string $text, int $widthPx, int $heightPx): OcrPageResult
    {
        $rawLines = preg_split('/\R/', $text) ?: [];
        $nonEmpty = array_values(array_filter(array_map('trim', $rawLines), static fn (string $line): bool => $line !== ''));
        $lineCount = max(1, count($nonEmpty));
        $lineHeight = min(0.08, 0.88 / $lineCount);

        $lines = [];
        $words = [];

        foreach ($nonEmpty as $index => $lineText) {
            $y = round(0.05 + ($index * $lineHeight), 6);
            $h = round(max(0.015, $lineHeight * 0.8), 6);
            $tokens = preg_split('/\s+/', $lineText) ?: [];
            $tokenCount = max(1, count($tokens));
            $step = 0.90 / $tokenCount;
            $lineWords = [];

            foreach ($tokens as $wordIdx => $token) {
                $word = new OcrWord(
                    text: $token,
                    confidence: 0.9,
                    bbox: (new BoundingBox(round(0.05 + ($wordIdx * $step), 6), $y, round(max(0.02, $step * 0.85), 6), $h))->clamp(),
                );
                $lineWords[] = $word;
                $words[] = $word;
            }

            $lines[] = new OcrLine(
                text: $lineText,
                confidence: 0.9,
                bbox: (new BoundingBox(0.05, $y, 0.90, $h))->clamp(),
                words: $lineWords,
            );
        }

        $blocks = $lines !== []
            ? [new OcrBlock(
                text: implode("\n", $nonEmpty),
                confidence: 0.9,
                bbox: $this->unionBboxes(array_map(static fn (OcrLine $l): BoundingBox => $l->bbox, $lines)),
                lines: $lines,
            )]
            : [];

        return new OcrPageResult(
            pageNumber: 1,
            widthPx: $widthPx,
            heightPx: $heightPx,
            sourceType: PageSourceType::OcrImage,
            isBlankCandidate: $lines === [],
            averageConfidence: $lines !== [] ? 0.9 : 0.0,
            blocks: $blocks,
            lines: $lines,
            words: $words,
        );
    }

    private function requireBinary(): string
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            throw new BinaryNotFoundException(
                binary: 'apple_vision',
                message: 'Apple Vision OCR driver requires macOS (Darwin).',
                context: ['os_family' => PHP_OS_FAMILY],
            );
        }

        $binary = $this->locateBinary();
        if ($binary === null) {
            throw new BinaryNotFoundException(
                binary: 'apple_vision',
                message: "Required Apple Vision OCR binary ('ocr.drivers.apple_vision.binary') was not found or is not executable.",
            );
        }

        return $binary;
    }

    private function locateBinary(): ?string
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            return null;
        }

        $configured = function_exists('config') ? config('ocr.drivers.apple_vision.binary') : null;
        if (! is_string($configured) || trim($configured) === '') {
            return null;
        }

        return $this->binaryLocator->locate('apple_vision', $configured);
    }

    /**
     * @param  list<string>  $languages
     * @return list<string>
     */
    private function sanitizeLanguages(array $languages): array
    {
        $clean = [];
        foreach ($languages as $language) {
            $trimmed = trim($language);
            if ($trimmed !== '' && preg_match('/^[A-Za-z0-9_-]{2,16}$/', $trimmed) === 1) {
                $clean[] = $trimmed;
            }
        }

        return array_values(array_unique($clean));
    }

    private function extensionForMime(string $mimeType): string
    {
        return match (strtolower($mimeType)) {
            'image/jpeg' => 'jpg',
            'image/tiff' => 'tiff',
            'image/heic' => 'heic',
            'image/heif' => 'heif',
            'image/bmp' => 'bmp',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            default => 'png',
        };
    }

    /**
     * @param  list<BoundingBox>  $bboxes
     */
    private function unionBboxes(array $bboxes): BoundingBox
    {
        if ($bboxes === []) {
            return new BoundingBox(0.0, 0.0, 0.0, 0.0);
        }

        $result = $bboxes[0];
        $count = count($bboxes);
        for ($i = 1; $i < $count; $i++) {
            $result = $result->union($bboxes[$i]);
        }

        return $result->clamp();
    }

    private function intConfig(string $key, int $default): int
    {
        if (! function_exists('config')) {
            return $default;
        }

        $value = config($key, $default);

        return is_int($value) || is_numeric($value) ? max(1, (int) $value) : $default;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }
}
