<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Drivers;

use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\OcrDriver;
use Phoenixpev\Anagnosis\Data\BarcodeResult;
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
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;

/**
 * Deterministic local fixture driver matching JSON fixtures by:
 * (1) OcrOptions::$fixtureKey, (2) Str::slug(filename without ext), (3) file SHA-256,
 * (4) _default (unless strict_match === true).
 *
 * @api
 */
final class FixtureDriver implements OcrDriver
{
    /** @var list<string> */
    private const array DEFAULT_MIME_TYPES = [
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

    public function __construct(
        private readonly ?string $fixturesPath = null,
        private readonly ?bool $strictMatch = null,
    ) {}

    public function name(): string
    {
        return 'fixture';
    }

    public function privacyProfile(): PrivacyProfile
    {
        return PrivacyProfile::localServer('Fixture Driver (Deterministic)');
    }

    public function capabilities(): DriverCapabilities
    {
        $configuredDir = $this->resolveFixturesPath();
        $packageDefault = $this->packageDefaultFixturePath();
        $available = is_dir($configuredDir) || is_file($packageDefault);

        return new DriverCapabilities(
            available: $available,
            locality: DataLocality::LocalServer,
            requiresConsent: false,
            unavailableReason: $available ? null : 'Fixture directory does not exist.',
            supportedMimeTypes: $this->supportedMimeTypes(),
            installedLanguages: ['eng'],
            supportsStreaming: true,
            supportsRegions: true,
        );
    }

    /**
     * @return \Generator<int, OcrPageResult>
     */
    public function scanPages(OcrDocumentInput $input, OcrOptions $options): \Generator
    {
        $payload = $this->loadFixturePayload($input, $options);
        $pages = $this->buildPages($payload, $options);

        foreach ($pages as $index => $page) {
            yield $index => $page;
        }
    }

    public function scan(OcrDocumentInput $input, OcrOptions $options): OcrResult
    {
        $startedAt = hrtime(true);
        $fixtureFile = $this->resolveFixtureFile($input, $options);
        $payload = $this->decodeFixtureFile($fixtureFile);
        $pages = $this->buildPages($payload, $options);

        $barcodes = [];
        $rawBarcodes = $payload['barcodes'] ?? null;
        if (is_array($rawBarcodes)) {
            foreach ($rawBarcodes as $rawBarcode) {
                if (is_array($rawBarcode)) {
                    $barcodes[] = BarcodeResult::fromArray($this->stringKeyedArray($rawBarcode));
                }
            }
        }

        $warnings = [];
        $rawWarnings = $payload['warnings'] ?? null;
        if (is_array($rawWarnings)) {
            foreach ($rawWarnings as $rawWarning) {
                if (is_array($rawWarning)) {
                    $warnings[] = OcrWarning::fromArray($this->stringKeyedArray($rawWarning));
                }
            }
        }

        $rawQuality = $payload['quality_report'] ?? null;
        $qualityReport = is_array($rawQuality)
            ? DocumentQualityReport::fromArray($this->stringKeyedArray($rawQuality))
            : DocumentQualityReport::default();

        $structuredPayload = is_array($payload['structured_payload'] ?? null)
            ? $this->stringKeyedArray($payload['structured_payload'])
            : null;

        $text = implode("\n\n", array_map(static fn (OcrPageResult $p): string => $p->text(), $pages));
        if ($text === '' && is_string($payload['text'] ?? null)) {
            $text = $payload['text'];
        }

        $avgConfidence = $this->calculateAverageConfidence($pages, $payload);
        $durationMs = round((hrtime(true) - $startedAt) / 1_000_000.0, 2);

        return new OcrResult(
            id: (string) Str::uuid(),
            text: $text,
            markdown: is_string($payload['markdown'] ?? null) ? $payload['markdown'] : null,
            averageConfidence: $avgConfidence,
            fileHash: $input->fileHash,
            pages: $pages,
            qualityReport: $qualityReport,
            structuredPayload: $structuredPayload,
            barcodes: $barcodes,
            trace: new ExecutionTrace(
                engine: 'fixture',
                driver: 'fixture',
                dataLocality: DataLocality::LocalServer,
                stageTimingsMs: ['ocr' => $durationMs],
                cacheHit: false,
                retryCount: 0,
            ),
            warnings: $warnings,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function loadFixturePayload(OcrDocumentInput $input, OcrOptions $options): array
    {
        return $this->decodeFixtureFile($this->resolveFixtureFile($input, $options));
    }

    private function resolveFixtureFile(OcrDocumentInput $input, OcrOptions $options): string
    {
        $directory = $this->resolveFixturesPath();
        $strict = $this->resolveStrictMatch();

        $candidates = [];

        // 1. Explicit OcrOptions::$fixtureKey
        if ($options->fixtureKey !== null && trim($options->fixtureKey) !== '') {
            $safeKey = $this->sanitizeKey($options->fixtureKey);
            if ($safeKey !== null) {
                $candidates[] = $safeKey;
            }
        }

        // 2. Str::slug(filename without extension)
        $baseName = pathinfo($input->originalFilename, PATHINFO_FILENAME);
        $slug = Str::slug($baseName);
        if ($slug !== '') {
            $candidates[] = $slug;
        }

        // 3. File SHA-256 hash
        if ($input->fileHash !== '' && preg_match('/^[a-fA-F0-9]{16,128}$/', $input->fileHash) === 1) {
            $candidates[] = strtolower($input->fileHash);
        }

        foreach (array_values(array_unique($candidates)) as $key) {
            $candidatePath = $this->safeFixturePath($directory, $key);
            if ($candidatePath !== null) {
                return $candidatePath;
            }
        }

        if ($strict) {
            throw new UnsupportedFormatException(
                'No matching OCR fixture found in strict_match mode.',
                $input->mimeType,
                ['candidates' => $candidates],
            );
        }

        // 4. _default fallback in configured directory, then package built-in fixture.
        $configuredDefault = $this->safeFixturePath($directory, '_default');
        if ($configuredDefault !== null) {
            return $configuredDefault;
        }

        $packageDefault = $this->packageDefaultFixturePath();
        if ($this->isReadableFile($packageDefault)) {
            return $packageDefault;
        }

        throw new UnsupportedFormatException('No matching OCR fixture or _default.json fallback was found.');
    }

    private function safeFixturePath(string $directory, string $key): ?string
    {
        if (! is_dir($directory)) {
            return null;
        }

        $resolvedDir = realpath($directory);
        if ($resolvedDir === false) {
            return null;
        }

        $target = $resolvedDir.DIRECTORY_SEPARATOR.$key.'.json';
        $resolvedTarget = realpath($target);

        if ($resolvedTarget === false || ! $this->isReadableFile($resolvedTarget)) {
            return null;
        }

        $normDir = rtrim(str_replace('\\', '/', $resolvedDir), '/').'/';
        $normTarget = str_replace('\\', '/', $resolvedTarget);

        if (PHP_OS_FAMILY === 'Windows') {
            $normDir = strtolower($normDir);
            $normTarget = strtolower($normTarget);
        }

        return str_starts_with($normTarget, $normDir) ? $resolvedTarget : null;
    }

    private function sanitizeKey(string $key): ?string
    {
        $trimmed = trim($key);
        if ($trimmed === '' || preg_match('/^[A-Za-z0-9._-]+$/', $trimmed) !== 1 || str_contains($trimmed, '..')) {
            return null;
        }

        if (str_ends_with(strtolower($trimmed), '.json')) {
            $trimmed = substr($trimmed, 0, -5);
        }

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeFixtureFile(string $path): array
    {
        $contents = @file_get_contents($path);
        if (! is_string($contents) || $contents === '') {
            throw new UnsupportedFormatException("OCR fixture file '{$path}' is empty or unreadable.");
        }

        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new UnsupportedFormatException("OCR fixture file '{$path}' must decode to a JSON object.");
        }

        return $this->stringKeyedArray($decoded);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<OcrPageResult>
     */
    private function buildPages(array $payload, OcrOptions $options): array
    {
        $rawPages = $payload['pages'] ?? null;
        $pages = [];

        if (is_array($rawPages) && $rawPages !== []) {
            foreach ($rawPages as $index => $rawPage) {
                if (! is_array($rawPage)) {
                    continue;
                }

                $pageData = $this->stringKeyedArray($rawPage);
                if (! isset($pageData['page_number']) || ! is_int($pageData['page_number'])) {
                    $pageData['page_number'] = (int) $index + 1;
                }

                $page = $this->hydratePage($pageData);

                if ($options->pageNumbers !== [] && ! in_array($page->pageNumber, $options->pageNumbers, true)) {
                    continue;
                }

                if ($options->region !== null) {
                    $page = $this->filterPageToRegion($page, $options->region);
                }

                $pages[] = $page;

                if ($options->maxPages !== null && count($pages) >= $options->maxPages) {
                    break;
                }
            }

            return $pages;
        }

        // Legacy flat fixture without `pages` array.
        $words = [];
        $rawWords = $payload['words'] ?? null;
        if (is_array($rawWords)) {
            foreach ($rawWords as $rawWord) {
                if (is_array($rawWord)) {
                    $words[] = OcrWord::fromArray($this->stringKeyedArray($rawWord));
                }
            }
        }

        $page = $this->buildPageFromWords(1, 1240, 1754, PageSourceType::OcrImage, $words);
        if ($options->region !== null) {
            $page = $this->filterPageToRegion($page, $options->region);
        }

        return [$page];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function hydratePage(array $data): OcrPageResult
    {
        $page = OcrPageResult::fromArray($data);

        if ($page->lines !== [] && $page->blocks !== []) {
            return $page;
        }

        if ($page->words === []) {
            return $page;
        }

        $rebuilt = $this->buildPageFromWords(
            pageNumber: $page->pageNumber,
            widthPx: $page->widthPx,
            heightPx: $page->heightPx,
            sourceType: $page->sourceType,
            words: $page->words,
            isBlankCandidate: $page->isBlankCandidate,
            inkCoverageRatio: $page->inkCoverageRatio,
            orientationDegrees: $page->orientationDegrees,
        );

        return new OcrPageResult(
            pageNumber: $rebuilt->pageNumber,
            widthPx: $rebuilt->widthPx,
            heightPx: $rebuilt->heightPx,
            sourceType: $rebuilt->sourceType,
            isBlankCandidate: $rebuilt->isBlankCandidate,
            inkCoverageRatio: $rebuilt->inkCoverageRatio,
            orientationDegrees: $rebuilt->orientationDegrees,
            averageConfidence: $rebuilt->averageConfidence,
            blocks: $page->blocks !== [] ? $page->blocks : $rebuilt->blocks,
            lines: $page->lines !== [] ? $page->lines : $rebuilt->lines,
            words: $page->words,
        );
    }

    /**
     * @param  list<OcrWord>  $words
     */
    private function buildPageFromWords(
        int $pageNumber,
        int $widthPx,
        int $heightPx,
        PageSourceType $sourceType,
        array $words,
        bool $isBlankCandidate = false,
        float $inkCoverageRatio = 0.0,
        int $orientationDegrees = 0,
    ): OcrPageResult {
        if ($words === []) {
            return new OcrPageResult(
                pageNumber: $pageNumber,
                widthPx: $widthPx,
                heightPx: $heightPx,
                sourceType: $sourceType,
                isBlankCandidate: $isBlankCandidate,
                inkCoverageRatio: $inkCoverageRatio,
                orientationDegrees: $orientationDegrees,
                averageConfidence: 0.0,
            );
        }

        // Group words onto lines when vertical centers overlap within tolerance.
        $lineGroups = [];
        foreach ($words as $word) {
            $placed = false;
            foreach ($lineGroups as $groupIndex => $group) {
                $first = $group[0];
                $tolerance = max(0.012, max($first->bbox->h, $word->bbox->h) * 0.6);
                if (abs($first->bbox->centerY() - $word->bbox->centerY()) <= $tolerance) {
                    $lineGroups[$groupIndex][] = $word;
                    $placed = true;
                    break;
                }
            }

            if (! $placed) {
                $lineGroups[] = [$word];
            }
        }

        $lines = [];
        foreach ($lineGroups as $group) {
            usort($group, static fn (OcrWord $a, OcrWord $b): int => $a->bbox->x <=> $b->bbox->x);
            $bbox = $group[0]->bbox;
            $confSum = 0.0;
            foreach ($group as $w) {
                $bbox = $bbox->union($w->bbox);
                $confSum += $w->confidence;
            }

            $lines[] = new OcrLine(
                text: implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $group)),
                confidence: round($confSum / count($group), 4),
                bbox: $bbox,
                words: $group,
            );
        }

        $pageBbox = $lines[0]->bbox;
        $totalConf = 0.0;
        foreach ($words as $w) {
            $totalConf += $w->confidence;
        }
        foreach ($lines as $l) {
            $pageBbox = $pageBbox->union($l->bbox);
        }

        $avgConf = round($totalConf / count($words), 4);
        $block = new OcrBlock(
            text: implode("\n", array_map(static fn (OcrLine $l): string => $l->text, $lines)),
            confidence: $avgConf,
            bbox: $pageBbox,
            lines: $lines,
        );

        return new OcrPageResult(
            pageNumber: $pageNumber,
            widthPx: $widthPx,
            heightPx: $heightPx,
            sourceType: $sourceType,
            isBlankCandidate: $isBlankCandidate,
            inkCoverageRatio: $inkCoverageRatio,
            orientationDegrees: $orientationDegrees,
            averageConfidence: $avgConf,
            blocks: [$block],
            lines: $lines,
            words: $words,
        );
    }

    private function filterPageToRegion(OcrPageResult $page, BoundingBox $region): OcrPageResult
    {
        $words = array_values(array_filter(
            $page->words,
            static fn (OcrWord $word): bool => $word->bbox->intersects($region),
        ));

        return $this->buildPageFromWords(
            pageNumber: $page->pageNumber,
            widthPx: $page->widthPx,
            heightPx: $page->heightPx,
            sourceType: $page->sourceType,
            words: $words,
            isBlankCandidate: $words === [],
            inkCoverageRatio: $page->inkCoverageRatio,
            orientationDegrees: $page->orientationDegrees,
        );
    }

    /**
     * @param  list<OcrPageResult>  $pages
     * @param  array<string, mixed>  $payload
     */
    private function calculateAverageConfidence(array $pages, array $payload): float
    {
        if ($pages !== []) {
            $sum = 0.0;
            foreach ($pages as $page) {
                $sum += $page->averageConfidence;
            }

            return round($sum / count($pages), 4);
        }

        $fallback = $payload['confidence'] ?? 0.0;

        return is_int($fallback) || is_float($fallback) || is_numeric($fallback) ? (float) $fallback : 0.0;
    }

    private function resolveFixturesPath(): string
    {
        if ($this->fixturesPath !== null && trim($this->fixturesPath) !== '') {
            return rtrim($this->fixturesPath, "\\/");
        }

        if (function_exists('config')) {
            $configured = config('ocr.drivers.fixture.fixtures_path');
            if (is_string($configured) && trim($configured) !== '') {
                return rtrim($configured, "\\/");
            }
        }

        return dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'ocr-fixtures';
    }

    private function resolveStrictMatch(): bool
    {
        if ($this->strictMatch !== null) {
            return $this->strictMatch;
        }

        if (function_exists('config')) {
            return (bool) config('ocr.drivers.fixture.strict_match', false);
        }

        return false;
    }

    private function packageDefaultFixturePath(): string
    {
        return dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'ocr-fixtures'.DIRECTORY_SEPARATOR.'_default.json';
    }

    /**
     * @return list<string>
     */
    private function supportedMimeTypes(): array
    {
        if (! function_exists('config')) {
            return self::DEFAULT_MIME_TYPES;
        }

        $configured = config('ocr.security.allowed_mime_types', self::DEFAULT_MIME_TYPES);
        if (! is_array($configured)) {
            return self::DEFAULT_MIME_TYPES;
        }

        $mimes = [];
        foreach ($configured as $mime) {
            if (is_string($mime) && $mime !== '') {
                $mimes[] = $mime;
            }
        }

        return $mimes !== [] ? $mimes : self::DEFAULT_MIME_TYPES;
    }

    private function isReadableFile(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return is_readable($path);
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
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
