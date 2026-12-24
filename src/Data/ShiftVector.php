<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class ShiftVector
{
    public function __construct(
        public float $dx = 0.0,
        public float $dy = 0.0,
        public float $sx = 1.0,
        public float $sy = 1.0,
    ) {}

    public static function identity(): self
    {
        return new self();
    }

    /**
     * @return array{dx: float, dy: float, sx: float, sy: float}
     */
    public function toArray(): array
    {
        return [
            'dx' => $this->dx,
            'dy' => $this->dy,
            'sx' => $this->sx,
            'sy' => $this->sy,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            dx: self::toFloat($data['dx'] ?? 0.0),
            dy: self::toFloat($data['dy'] ?? 0.0),
            sx: self::toFloat($data['sx'] ?? 1.0),
            sy: self::toFloat($data['sy'] ?? 1.0),
        );
    }

    private static function toFloat(mixed $value): float
    {
        return is_int($value) || is_float($value) || is_numeric($value) ? (float) $value : 0.0;
    }
}
