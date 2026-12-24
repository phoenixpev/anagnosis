<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * Normalized bounding box where all coordinates are ratios in [0.0, 1.0].
 *
 * @api
 */
final readonly class BoundingBox
{
    public function __construct(
        public float $x,
        public float $y,
        public float $w,
        public float $h,
    ) {}

    public function right(): float
    {
        return $this->x + $this->w;
    }

    public function bottom(): float
    {
        return $this->y + $this->h;
    }

    public function centerX(): float
    {
        return $this->x + ($this->w / 2.0);
    }

    public function centerY(): float
    {
        return $this->y + ($this->h / 2.0);
    }

    public function area(): float
    {
        return max(0.0, $this->w) * max(0.0, $this->h);
    }

    public function isNormalized(): bool
    {
        $epsilon = 0.0001;

        return is_finite($this->x)
            && is_finite($this->y)
            && is_finite($this->w)
            && is_finite($this->h)
            && $this->x >= -$epsilon
            && $this->y >= -$epsilon
            && $this->w >= 0.0
            && $this->h >= 0.0
            && $this->right() <= 1.0 + $epsilon
            && $this->bottom() <= 1.0 + $epsilon;
    }

    public function clamp(): self
    {
        $x = max(0.0, min(1.0, $this->x));
        $y = max(0.0, min(1.0, $this->y));
        $w = max(0.0, min(1.0 - $x, $this->w));
        $h = max(0.0, min(1.0 - $y, $this->h));

        return new self($x, $y, $w, $h);
    }

    public function containsPoint(float $px, float $py): bool
    {
        return $px >= $this->x
            && $px <= $this->right()
            && $py >= $this->y
            && $py <= $this->bottom();
    }

    public function intersectionArea(self $other): float
    {
        $left = max($this->x, $other->x);
        $top = max($this->y, $other->y);
        $right = min($this->right(), $other->right());
        $bottom = min($this->bottom(), $other->bottom());

        if ($right <= $left || $bottom <= $top) {
            return 0.0;
        }

        return ($right - $left) * ($bottom - $top);
    }

    public function intersects(self $other): bool
    {
        return $this->intersectionArea($other) > 0.0;
    }

    public function iou(self $other): float
    {
        $intersection = $this->intersectionArea($other);

        if ($intersection <= 0.0) {
            return 0.0;
        }

        $union = $this->area() + $other->area() - $intersection;

        return $union > 0.0 ? $intersection / $union : 0.0;
    }

    public function shift(float $dx, float $dy, float $sx = 1.0, float $sy = 1.0): self
    {
        return (new self(
            x: ($this->x * $sx) + $dx,
            y: ($this->y * $sy) + $dy,
            w: $this->w * $sx,
            h: $this->h * $sy,
        ))->clamp();
    }

    public function union(self $other): self
    {
        $left = min($this->x, $other->x);
        $top = min($this->y, $other->y);
        $right = max($this->right(), $other->right());
        $bottom = max($this->bottom(), $other->bottom());

        return new self($left, $top, $right - $left, $bottom - $top);
    }

    /**
     * @return array{x: int, y: int, w: int, h: int}
     */
    public function toPixels(int $widthPx, int $heightPx): array
    {
        $safeWidth = max(1, $widthPx);
        $safeHeight = max(1, $heightPx);

        return [
            'x' => (int) round($this->x * $safeWidth),
            'y' => (int) round($this->y * $safeHeight),
            'w' => (int) round($this->w * $safeWidth),
            'h' => (int) round($this->h * $safeHeight),
        ];
    }

    public static function fromPixels(
        float $x,
        float $y,
        float $w,
        float $h,
        int $widthPx,
        int $heightPx,
    ): self {
        if ($widthPx <= 0 || $heightPx <= 0) {
            throw new \InvalidArgumentException('Image dimensions must be positive when normalizing a bounding box.');
        }

        return (new self(
            x: $x / $widthPx,
            y: $y / $heightPx,
            w: $w / $widthPx,
            h: $h / $heightPx,
        ))->clamp();
    }

    /**
     * @return array{x: float, y: float, w: float, h: float}
     */
    public function toArray(): array
    {
        return [
            'x' => $this->x,
            'y' => $this->y,
            'w' => $this->w,
            'h' => $this->h,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            x: self::toFloat($data['x'] ?? 0.0),
            y: self::toFloat($data['y'] ?? 0.0),
            w: self::toFloat($data['w'] ?? 0.0),
            h: self::toFloat($data['h'] ?? 0.0),
        );
    }

    private static function toFloat(mixed $value): float
    {
        return is_int($value) || is_float($value) || is_numeric($value) ? (float) $value : 0.0;
    }
}
