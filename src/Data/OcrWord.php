<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class OcrWord
{
    public function __construct(
        public string $text,
        public float $confidence,
        public BoundingBox $bbox,
        public bool $isHandwrittenSuspect = false,
        public bool $isStrikethrough = false,
        public bool $isInverted = false,
        public ?float $fontSizeEstimate = null,
        public bool $isBoldEstimate = false,
        public string $readingDirection = 'ltr',
    ) {}

    /**
     * @return array{
     *     text: string,
     *     confidence: float,
     *     bbox: array{x: float, y: float, w: float, h: float},
     *     is_handwritten_suspect: bool,
     *     is_strikethrough: bool,
     *     is_inverted: bool,
     *     font_size_estimate: ?float,
     *     is_bold_estimate: bool,
     *     reading_direction: string
     * }
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'confidence' => $this->confidence,
            'bbox' => $this->bbox->toArray(),
            'is_handwritten_suspect' => $this->isHandwrittenSuspect,
            'is_strikethrough' => $this->isStrikethrough,
            'is_inverted' => $this->isInverted,
            'font_size_estimate' => $this->fontSizeEstimate,
            'is_bold_estimate' => $this->isBoldEstimate,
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

        $fontSizeRaw = $data['font_size_estimate'] ?? null;
        $fontSize = is_int($fontSizeRaw) || is_float($fontSizeRaw) || is_numeric($fontSizeRaw)
            ? (float) $fontSizeRaw
            : null;

        $direction = ($data['reading_direction'] ?? 'ltr') === 'rtl' ? 'rtl' : 'ltr';
        $confidenceRaw = $data['confidence'] ?? 0.0;

        return new self(
            text: is_string($data['text'] ?? null) ? $data['text'] : '',
            confidence: is_int($confidenceRaw) || is_float($confidenceRaw) || is_numeric($confidenceRaw) ? (float) $confidenceRaw : 0.0,
            bbox: $bbox,
            isHandwrittenSuspect: (bool) ($data['is_handwritten_suspect'] ?? false),
            isStrikethrough: (bool) ($data['is_strikethrough'] ?? false),
            isInverted: (bool) ($data['is_inverted'] ?? false),
            fontSizeEstimate: $fontSize,
            isBoldEstimate: (bool) ($data['is_bold_estimate'] ?? false),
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
