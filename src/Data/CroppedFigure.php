<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class CroppedFigure
{
    public function __construct(
        public string $id,
        public int $page,
        public BoundingBox $bbox,
        public ?string $mimeType = null,
        public ?string $previewUrl = null,
        public ?string $caption = null,
    ) {}

    /**
     * @return array{
     *     id: string,
     *     page: int,
     *     bbox: array{x: float, y: float, w: float, h: float},
     *     mime_type: ?string,
     *     preview_url: ?string,
     *     caption: ?string
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'page' => $this->page,
            'bbox' => $this->bbox->toArray(),
            'mime_type' => $this->mimeType,
            'preview_url' => $this->previewUrl,
            'caption' => $this->caption,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawBbox = $data['bbox'] ?? null;
        $bboxData = is_array($rawBbox) ? self::stringKeyedArray($rawBbox) : [];

        return new self(
            id: is_string($data['id'] ?? null) ? $data['id'] : '',
            page: is_int($data['page'] ?? null) ? $data['page'] : 1,
            bbox: BoundingBox::fromArray($bboxData),
            mimeType: is_string($data['mime_type'] ?? null) ? $data['mime_type'] : null,
            previewUrl: is_string($data['preview_url'] ?? null) ? $data['preview_url'] : null,
            caption: is_string($data['caption'] ?? null) ? $data['caption'] : null,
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
