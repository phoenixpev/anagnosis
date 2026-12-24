<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * Masked finding emitted by PiiDetector. `matchPreview` must never contain raw PII.
 *
 * @api
 */
final readonly class PiiFinding
{
    public function __construct(
        public string $type,
        public string $matchPreview,
        public int $startOffset,
        public int $endOffset,
        public int $page = 1,
        public ?BoundingBox $bbox = null,
        public float $confidence = 0.9,
    ) {}

    /**
     * @return array{
     *     type: string,
     *     match_preview: string,
     *     start_offset: int,
     *     end_offset: int,
     *     page: int,
     *     bbox: ?array{x: float, y: float, w: float, h: float},
     *     confidence: float
     * }
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'match_preview' => $this->matchPreview,
            'start_offset' => $this->startOffset,
            'end_offset' => $this->endOffset,
            'page' => $this->page,
            'bbox' => $this->bbox?->toArray(),
            'confidence' => $this->confidence,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawBbox = $data['bbox'] ?? null;
        $bbox = is_array($rawBbox) ? BoundingBox::fromArray(self::stringKeyedArray($rawBbox)) : null;
        $confidenceRaw = $data['confidence'] ?? 0.9;

        return new self(
            type: is_string($data['type'] ?? null) ? $data['type'] : 'unknown',
            matchPreview: is_string($data['match_preview'] ?? null) ? $data['match_preview'] : '***',
            startOffset: is_int($data['start_offset'] ?? null) ? $data['start_offset'] : 0,
            endOffset: is_int($data['end_offset'] ?? null) ? $data['end_offset'] : 0,
            page: is_int($data['page'] ?? null) ? $data['page'] : 1,
            bbox: $bbox,
            confidence: is_int($confidenceRaw) || is_float($confidenceRaw) || is_numeric($confidenceRaw) ? (float) $confidenceRaw : 0.9,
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
