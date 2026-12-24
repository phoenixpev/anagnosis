<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class OcrBlock
{
    /**
     * @param  list<OcrLine>  $lines
     */
    public function __construct(
        public string $text,
        public float $confidence,
        public BoundingBox $bbox,
        public array $lines = [],
        public string $blockType = 'paragraph',
        public string $readingDirection = 'ltr',
        public int $columnIndex = 0,
    ) {}

    /**
     * @return array{
     *     text: string,
     *     confidence: float,
     *     bbox: array{x: float, y: float, w: float, h: float},
     *     lines: list<array<string, mixed>>,
     *     block_type: string,
     *     reading_direction: string,
     *     column_index: int
     * }
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'confidence' => $this->confidence,
            'bbox' => $this->bbox->toArray(),
            'lines' => array_map(static fn (OcrLine $line): array => $line->toArray(), $this->lines),
            'block_type' => $this->blockType,
            'reading_direction' => $this->readingDirection,
            'column_index' => $this->columnIndex,
        ];
    }

    /**
     * Accepts both nested `bbox: {x, y, w, h}` and flat fixture `x, y, w, h` shapes.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $bboxData = $data['bbox'] ?? null;
        $bbox = is_array($bboxData)
            ? BoundingBox::fromArray(self::stringKeyedArray($bboxData))
            : BoundingBox::fromArray($data);

        $lines = [];
        $rawLines = $data['lines'] ?? null;

        if (is_array($rawLines)) {
            foreach ($rawLines as $rawLine) {
                if (is_array($rawLine)) {
                    $lines[] = OcrLine::fromArray(self::stringKeyedArray($rawLine));
                }
            }
        }

        $confidenceRaw = $data['confidence'] ?? 0.0;
        $columnIndexRaw = $data['column_index'] ?? 0;
        $direction = ($data['reading_direction'] ?? 'ltr') === 'rtl' ? 'rtl' : 'ltr';

        return new self(
            text: is_string($data['text'] ?? null) ? $data['text'] : '',
            confidence: is_int($confidenceRaw) || is_float($confidenceRaw) || is_numeric($confidenceRaw) ? (float) $confidenceRaw : 0.0,
            bbox: $bbox,
            lines: $lines,
            blockType: is_string($data['block_type'] ?? null) ? $data['block_type'] : 'paragraph',
            readingDirection: $direction,
            columnIndex: is_int($columnIndexRaw) ? $columnIndexRaw : 0,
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
}
