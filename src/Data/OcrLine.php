<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class OcrLine
{
    /**
     * @param  list<OcrWord>  $words
     */
    public function __construct(
        public string $text,
        public float $confidence,
        public BoundingBox $bbox,
        public array $words = [],
        public string $readingDirection = 'ltr',
    ) {}

    /**
     * @return array{
     *     text: string,
     *     confidence: float,
     *     bbox: array{x: float, y: float, w: float, h: float},
     *     words: list<array<string, mixed>>,
     *     reading_direction: string
     * }
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'confidence' => $this->confidence,
            'bbox' => $this->bbox->toArray(),
            'words' => array_map(static fn (OcrWord $word): array => $word->toArray(), $this->words),
            'reading_direction' => $this->readingDirection,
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

        $words = [];
        $rawWords = $data['words'] ?? null;

        if (is_array($rawWords)) {
            foreach ($rawWords as $rawWord) {
                if (is_array($rawWord)) {
                    $words[] = OcrWord::fromArray(self::stringKeyedArray($rawWord));
                }
            }
        }

        $confidenceRaw = $data['confidence'] ?? 0.0;
        $direction = ($data['reading_direction'] ?? 'ltr') === 'rtl' ? 'rtl' : 'ltr';

        return new self(
            text: is_string($data['text'] ?? null) ? $data['text'] : '',
            confidence: is_int($confidenceRaw) || is_float($confidenceRaw) || is_numeric($confidenceRaw) ? (float) $confidenceRaw : 0.0,
            bbox: $bbox,
            words: $words,
            readingDirection: $direction,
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
