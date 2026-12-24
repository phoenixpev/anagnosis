<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Enums\PageSourceType;

/**
 * Immutable full OCR scan result aligned with the canonical JSON payload contract.
 *
 * @api
 */
final readonly class OcrResult
{
    /**
     * @param  list<OcrPageResult>  $pages
     * @param  array<string, mixed>|null  $structuredPayload
     * @param  list<BarcodeResult>  $barcodes
     * @param  list<CroppedFigure>  $figures
     * @param  array<string, mixed>  $extractedFields
     * @param  list<OcrWarning>  $warnings
     */
    public function __construct(
        public string $id,
        public string $text,
        public ?string $markdown = null,
        public float $averageConfidence = 0.0,
        public string $fileHash = '',
        public array $pages = [],
        public DocumentQualityReport $qualityReport = new DocumentQualityReport(overallScore: 100),
        public ?array $structuredPayload = null,
        public array $barcodes = [],
        public array $figures = [],
        public ?TemplateMatchResult $templateMatch = null,
        public array $extractedFields = [],
        public ExecutionTrace $trace = new ExecutionTrace(engine: 'unknown', driver: 'unknown', dataLocality: DataLocality::LocalServer),
        public ?DuplicateMatch $duplicateOf = null,
        public array $warnings = [],
    ) {}

    /**
     * Build a deterministic mock result for unit/feature tests and fakes.
     *
     * @param  list<OcrWord>  $words
     * @param  list<OcrPageResult>  $pages
     * @param  array<string, mixed>|null  $structuredPayload
     * @param  list<BarcodeResult>  $barcodes
     * @param  list<CroppedFigure>  $figures
     * @param  array<string, mixed>  $extractedFields
     * @param  list<OcrWarning>  $warnings
     */
    public static function mock(
        string $text = 'SAMPLE DOCUMENT',
        float $confidence = 0.98,
        array $words = [],
        array $pages = [],
        ?string $id = null,
        string $driver = 'fake',
        DataLocality $locality = DataLocality::LocalServer,
        ?DocumentQualityReport $qualityReport = null,
        ?array $structuredPayload = null,
        array $barcodes = [],
        array $figures = [],
        ?TemplateMatchResult $templateMatch = null,
        array $extractedFields = [],
        ?DuplicateMatch $duplicateOf = null,
        array $warnings = [],
        ?string $markdown = null,
        ?string $fileHash = null,
    ): self {
        if ($pages === []) {
            if ($words === [] && trim($text) !== '') {
                $tokens = preg_split('/\s+/', trim($text)) ?: [];
                $tokenCount = max(1, count($tokens));
                $step = min(0.18, 0.84 / $tokenCount);

                foreach ($tokens as $index => $token) {
                    $words[] = new OcrWord(
                        text: $token,
                        confidence: $confidence,
                        bbox: new BoundingBox(
                            x: round(0.08 + ($index * $step), 4),
                            y: 0.05,
                            w: round(max(0.04, $step * 0.85), 4),
                            h: 0.03,
                        ),
                    );
                }
            }

            $line = new OcrLine(
                text: $text,
                confidence: $confidence,
                bbox: new BoundingBox(0.08, 0.05, 0.84, 0.03),
                words: $words,
            );

            $block = new OcrBlock(
                text: $text,
                confidence: $confidence,
                bbox: new BoundingBox(0.08, 0.05, 0.84, 0.03),
                lines: [$line],
            );

            $pages = [
                new OcrPageResult(
                    pageNumber: 1,
                    widthPx: 1240,
                    heightPx: 1754,
                    sourceType: PageSourceType::OcrImage,
                    isBlankCandidate: false,
                    inkCoverageRatio: 0.08,
                    orientationDegrees: 0,
                    averageConfidence: $confidence,
                    blocks: [$block],
                    lines: [$line],
                    words: $words,
                ),
            ];
        }

        $resolvedId = $id ?? 'mock-'.substr(hash('sha256', $text.'|'.$driver), 0, 12);

        return new self(
            id: $resolvedId,
            text: $text,
            markdown: $markdown,
            averageConfidence: $confidence,
            fileHash: $fileHash ?? hash('sha256', $text),
            pages: $pages,
            qualityReport: $qualityReport ?? DocumentQualityReport::default(),
            structuredPayload: $structuredPayload,
            barcodes: $barcodes,
            figures: $figures,
            templateMatch: $templateMatch,
            extractedFields: $extractedFields,
            trace: new ExecutionTrace(
                engine: $driver,
                driver: $driver,
                dataLocality: $locality,
                stageTimingsMs: ['ocr' => 1],
                cacheHit: false,
                retryCount: 0,
            ),
            duplicateOf: $duplicateOf,
            warnings: $warnings,
        );
    }

    /**
     * @return list<OcrWord>
     */
    public function allWords(): array
    {
        $words = [];

        foreach ($this->pages as $page) {
            foreach ($page->words as $word) {
                $words[] = $word;
            }
        }

        return $words;
    }

    public function page(int $pageNumber): ?OcrPageResult
    {
        foreach ($this->pages as $page) {
            if ($page->pageNumber === $pageNumber) {
                return $page;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $extractedFields
     */
    public function withTemplateMatch(?TemplateMatchResult $match, array $extractedFields = []): self
    {
        return new self(
            id: $this->id,
            text: $this->text,
            markdown: $this->markdown,
            averageConfidence: $this->averageConfidence,
            fileHash: $this->fileHash,
            pages: $this->pages,
            qualityReport: $this->qualityReport,
            structuredPayload: $this->structuredPayload,
            barcodes: $this->barcodes,
            figures: $this->figures,
            templateMatch: $match,
            extractedFields: $extractedFields,
            trace: $this->trace,
            duplicateOf: $this->duplicateOf,
            warnings: $this->warnings,
        );
    }

    /**
     * @param  list<OcrWarning>  $warnings
     */
    public function withWarnings(array $warnings): self
    {
        return new self(
            id: $this->id,
            text: $this->text,
            markdown: $this->markdown,
            averageConfidence: $this->averageConfidence,
            fileHash: $this->fileHash,
            pages: $this->pages,
            qualityReport: $this->qualityReport,
            structuredPayload: $this->structuredPayload,
            barcodes: $this->barcodes,
            figures: $this->figures,
            templateMatch: $this->templateMatch,
            extractedFields: $this->extractedFields,
            trace: $this->trace,
            duplicateOf: $this->duplicateOf,
            warnings: $warnings,
        );
    }

    /**
     * @return array{
     *     id: string,
     *     text: string,
     *     markdown: ?string,
     *     average_confidence: float,
     *     file_hash: string,
     *     pages: list<array<string, mixed>>,
     *     quality_report: array<string, mixed>,
     *     structured_payload: array<string, mixed>|null,
     *     barcodes: list<array<string, mixed>>,
     *     figures: list<array<string, mixed>>,
     *     template_match: array<string, mixed>|null,
     *     extracted_fields: array<string, mixed>,
     *     trace: array<string, mixed>,
     *     duplicate_of: array<string, mixed>|null,
     *     warnings: list<array<string, mixed>>
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'text' => $this->text,
            'markdown' => $this->markdown,
            'average_confidence' => $this->averageConfidence,
            'file_hash' => $this->fileHash,
            'pages' => array_map(static fn (OcrPageResult $page): array => $page->toArray(), $this->pages),
            'quality_report' => $this->qualityReport->toArray(),
            'structured_payload' => $this->structuredPayload,
            'barcodes' => array_map(static fn (BarcodeResult $barcode): array => $barcode->toArray(), $this->barcodes),
            'figures' => array_map(static fn (CroppedFigure $figure): array => $figure->toArray(), $this->figures),
            'template_match' => $this->templateMatch?->toArray(),
            'extracted_fields' => $this->extractedFields,
            'trace' => $this->trace->toArray(),
            'duplicate_of' => $this->duplicateOf?->toArray(),
            'warnings' => array_map(static fn (OcrWarning $warning): array => $warning->toArray(), $this->warnings),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $pages = [];
        $rawPages = $data['pages'] ?? null;
        if (is_array($rawPages)) {
            foreach ($rawPages as $rawPage) {
                if (is_array($rawPage)) {
                    $pages[] = OcrPageResult::fromArray(self::stringKeyedArray($rawPage));
                }
            }
        }

        $barcodes = [];
        $rawBarcodes = $data['barcodes'] ?? null;
        if (is_array($rawBarcodes)) {
            foreach ($rawBarcodes as $rawBarcode) {
                if (is_array($rawBarcode)) {
                    $barcodes[] = BarcodeResult::fromArray(self::stringKeyedArray($rawBarcode));
                }
            }
        }

        $figures = [];
        $rawFigures = $data['figures'] ?? null;
        if (is_array($rawFigures)) {
            foreach ($rawFigures as $rawFigure) {
                if (is_array($rawFigure)) {
                    $figures[] = CroppedFigure::fromArray(self::stringKeyedArray($rawFigure));
                }
            }
        }

        $warnings = [];
        $rawWarnings = $data['warnings'] ?? null;
        if (is_array($rawWarnings)) {
            foreach ($rawWarnings as $rawWarning) {
                if (is_array($rawWarning)) {
                    $warnings[] = OcrWarning::fromArray(self::stringKeyedArray($rawWarning));
                }
            }
        }

        $rawQualityReport = $data['quality_report'] ?? null;
        $qualityReport = is_array($rawQualityReport)
            ? DocumentQualityReport::fromArray(self::stringKeyedArray($rawQualityReport))
            : DocumentQualityReport::default();

        $rawTrace = $data['trace'] ?? null;
        $trace = is_array($rawTrace)
            ? ExecutionTrace::fromArray(self::stringKeyedArray($rawTrace))
            : new ExecutionTrace(engine: 'unknown', driver: 'unknown', dataLocality: DataLocality::LocalServer);

        $rawTemplateMatch = $data['template_match'] ?? null;
        $templateMatch = is_array($rawTemplateMatch)
            ? TemplateMatchResult::fromArray(self::stringKeyedArray($rawTemplateMatch))
            : null;

        $rawDuplicateOf = $data['duplicate_of'] ?? null;
        $duplicateOf = is_array($rawDuplicateOf)
            ? DuplicateMatch::fromArray(self::stringKeyedArray($rawDuplicateOf))
            : null;

        $structuredPayload = self::stringKeyedArrayOrNull($data['structured_payload'] ?? null);
        $extractedFields = self::stringKeyedArray($data['extracted_fields'] ?? []);

        $avgConfidence = $data['average_confidence'] ?? null;
        if ($avgConfidence === null && $pages !== []) {
            $sum = array_reduce($pages, static fn (float $carry, OcrPageResult $p): float => $carry + $p->averageConfidence, 0.0);
            $avgConfidence = $sum / count($pages);
        }

        $text = is_string($data['text'] ?? null)
            ? $data['text']
            : implode("\n\n", array_map(static fn (OcrPageResult $p): string => $p->text(), $pages));

        return new self(
            id: is_string($data['id'] ?? null) ? $data['id'] : '',
            text: $text,
            markdown: is_string($data['markdown'] ?? null) ? $data['markdown'] : null,
            averageConfidence: is_int($avgConfidence) || is_float($avgConfidence) || is_numeric($avgConfidence) ? (float) $avgConfidence : 0.0,
            fileHash: is_string($data['file_hash'] ?? null) ? $data['file_hash'] : '',
            pages: $pages,
            qualityReport: $qualityReport,
            structuredPayload: $structuredPayload,
            barcodes: $barcodes,
            figures: $figures,
            templateMatch: $templateMatch,
            extractedFields: $extractedFields,
            trace: $trace,
            duplicateOf: $duplicateOf,
            warnings: $warnings,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }

    /**
     * Ensure raw OCR text, extracted fields, and payloads never appear in debug dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'text' => $this->text !== '' ? '[REDACTED:'.strlen($this->text).'_bytes]' : '',
            'markdown' => $this->markdown !== null ? '[REDACTED:'.strlen($this->markdown).'_bytes]' : null,
            'averageConfidence' => $this->averageConfidence,
            'fileHash' => $this->fileHash,
            'pageCount' => count($this->pages),
            'qualityScore' => $this->qualityReport->overallScore,
            'hasStructuredPayload' => $this->structuredPayload !== null,
            'barcodeCount' => count($this->barcodes),
            'figureCount' => count($this->figures),
            'templateMatch' => $this->templateMatch?->decision,
            'extractedFieldsCount' => count($this->extractedFields),
            'trace' => $this->trace,
            'duplicateOf' => $this->duplicateOf !== null,
            'warningCount' => count($this->warnings),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function stringKeyedArrayOrNull(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        return self::stringKeyedArray($value);
    }
}
