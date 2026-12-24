<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\PageSourceType;

/**
 * @api
 */
final readonly class OcrPageResult
{
    /**
     * @param  list<OcrBlock>  $blocks
     * @param  list<OcrLine>   $lines
     * @param  list<OcrWord>   $words
     */
    public function __construct(
        public int $pageNumber,
        public int $widthPx,
        public int $heightPx,
        public PageSourceType $sourceType = PageSourceType::OcrImage,
        public bool $isBlankCandidate = false,
        public float $inkCoverageRatio = 0.0,
        public int $orientationDegrees = 0,
        public float $averageConfidence = 0.0,
        public array $blocks = [],
        public array $lines = [],
        public array $words = [],
    ) {}

    public function text(): string
    {
        if ($this->lines !== []) {
            return implode("\n", array_map(static fn (OcrLine $line): string => $line->text, $this->lines));
        }

        return implode(' ', array_map(static fn (OcrWord $word): string => $word->text, $this->words));
    }

    /**
     * @return array{
     *     page_number: int,
     *     width_px: int,
     *     height_px: int,
     *     source_type: string,
     *     is_blank_candidate: bool,
     *     ink_coverage_ratio: float,
     *     orientation_degrees: int,
     *     average_confidence: float,
     *     blocks: list<array<string, mixed>>,
     *     lines: list<array<string, mixed>>,
     *     words: list<array<string, mixed>>
     * }
     */
    public function toArray(): array
    {
        return [
            'page_number' => $this->pageNumber,
            'width_px' => $this->widthPx,
            'height_px' => $this->heightPx,
            'source_type' => $this->sourceType->value,
            'is_blank_candidate' => $this->isBlankCandidate,
            'ink_coverage_ratio' => $this->inkCoverageRatio,
            'orientation_degrees' => $this->orientationDegrees,
            'average_confidence' => $this->averageConfidence,
            'blocks' => array_map(static fn (OcrBlock $block): array => $block->toArray(), $this->blocks),
            'lines' => array_map(static fn (OcrLine $line): array => $line->toArray(), $this->lines),
            'words' => array_map(static fn (OcrWord $word): array => $word->toArray(), $this->words),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $sourceTypeValue = is_string($data['source_type'] ?? null)
            ? $data['source_type']
            : PageSourceType::OcrImage->value;

        $blocks = [];
        $rawBlocks = $data['blocks'] ?? null;
        if (is_array($rawBlocks)) {
            foreach ($rawBlocks as $rawBlock) {
                if (is_array($rawBlock)) {
                    $blocks[] = OcrBlock::fromArray(self::stringKeyedArray($rawBlock));
                }
            }
        }

        $lines = [];
        $rawLines = $data['lines'] ?? null;
        if (is_array($rawLines)) {
            foreach ($rawLines as $rawLine) {
                if (is_array($rawLine)) {
                    $lines[] = OcrLine::fromArray(self::stringKeyedArray($rawLine));
                }
            }
        }

        $words = [];
        $rawWords = $data['words'] ?? null;
        if (is_array($rawWords)) {
            foreach ($rawWords as $rawWord) {
                if (is_array($rawWord)) {
                    $words[] = OcrWord::fromArray(self::stringKeyedArray($rawWord));
                }
            }
        }

        $avgConfidence = $data['average_confidence'] ?? null;
        if ($avgConfidence === null && $words !== []) {
            $sum = array_reduce($words, static fn (float $carry, OcrWord $w): float => $carry + $w->confidence, 0.0);
            $avgConfidence = $sum / count($words);
        }

        return new self(
            pageNumber: is_int($data['page_number'] ?? null) ? $data['page_number'] : 1,
            widthPx: is_int($data['width_px'] ?? null) ? $data['width_px'] : 0,
            heightPx: is_int($data['height_px'] ?? null) ? $data['height_px'] : 0,
            sourceType: PageSourceType::from($sourceTypeValue),
            isBlankCandidate: (bool) ($data['is_blank_candidate'] ?? false),
            inkCoverageRatio: self::toFloat($data['ink_coverage_ratio'] ?? 0.0),
            orientationDegrees: is_int($data['orientation_degrees'] ?? null) ? $data['orientation_degrees'] : 0,
            averageConfidence: self::toFloat($avgConfidence ?? 0.0),
            blocks: $blocks,
            lines: $lines,
            words: $words,
        );
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }

    private static function toFloat(mixed $value): float
    {
        return is_int($value) || is_float($value) || is_numeric($value) ? (float) $value : 0.0;
    }
}
