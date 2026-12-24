<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class BarcodeResult
{
    public function __construct(
        public string $format,
        public string $value,
        public int $page = 1,
        public ?BoundingBox $bbox = null,
    ) {}

    /**
     * @return array{format: string, value: string, page: int, bbox: ?array{x: float, y: float, w: float, h: float}}
     */
    public function toArray(): array
    {
        return [
            'format' => $this->format,
            'value' => $this->value,
            'page' => $this->page,
            'bbox' => $this->bbox?->toArray(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawBbox = $data['bbox'] ?? null;
        $bbox = is_array($rawBbox) ? BoundingBox::fromArray(self::stringKeyedArray($rawBbox)) : null;

        return new self(
            format: is_string($data['format'] ?? null) ? $data['format'] : 'unknown',
            value: is_string($data['value'] ?? null) ? $data['value'] : '',
            page: is_int($data['page'] ?? null) ? $data['page'] : 1,
            bbox: $bbox,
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
