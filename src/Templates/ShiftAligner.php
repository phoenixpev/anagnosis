<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\ShiftVector;

/**
 * Computes outlier-robust translation/scale shift vectors from matched anchor
 * pairs using median deltas, and shifts normalized rectangles safely within [0.0, 1.0].
 *
 * @api
 */
final class ShiftAligner
{
    private const float MIN_SPREAD_FOR_SCALE = 0.05;

    private const float MIN_SCALE = 0.75;

    private const float MAX_SCALE = 1.35;

    /**
     * Compute a ShiftVector matching `BoundingBox::shift($dx, $dy, $sx, $sy)`.
     *
     * @param  list<array{template: BoundingBox, matched: BoundingBox}>  $anchorPairs
     */
    public function compute(array $anchorPairs): ShiftVector
    {
        $validPairs = [];
        foreach ($anchorPairs as $pair) {
            if ($pair['template']->isNormalized() && $pair['matched']->isNormalized()) {
                $validPairs[] = $pair;
            }
        }

        $count = count($validPairs);
        if ($count === 0) {
            return ShiftVector::identity();
        }

        if ($count === 1) {
            $template = $validPairs[0]['template'];
            $matched = $validPairs[0]['matched'];

            return new ShiftVector(
                dx: $this->cleanDelta($matched->centerX() - $template->centerX()),
                dy: $this->cleanDelta($matched->centerY() - $template->centerY()),
                sx: 1.0,
                sy: 1.0,
            );
        }

        $sx = $this->computeMedianScale($validPairs, axis: 'x');
        $sy = $this->computeMedianScale($validPairs, axis: 'y');

        $dxs = [];
        $dys = [];

        foreach ($validPairs as $pair) {
            $template = $pair['template'];
            $matched = $pair['matched'];
            $dxs[] = $matched->centerX() - ($template->centerX() * $sx);
            $dys[] = $matched->centerY() - ($template->centerY() * $sy);
        }

        return new ShiftVector(
            dx: $this->cleanDelta($this->median($dxs)),
            dy: $this->cleanDelta($this->median($dys)),
            sx: $this->cleanScale($sx),
            sy: $this->cleanScale($sy),
        );
    }

    /**
     * Shift a normalized BoundingBox safely clamped to [0.0, 1.0].
     */
    public function alignBox(BoundingBox $box, ShiftVector $shift): BoundingBox
    {
        $dx = is_finite($shift->dx) ? max(-1.0, min(1.0, $shift->dx)) : 0.0;
        $dy = is_finite($shift->dy) ? max(-1.0, min(1.0, $shift->dy)) : 0.0;
        $sx = is_finite($shift->sx) && $shift->sx > 0.0 ? max(0.5, min(2.0, $shift->sx)) : 1.0;
        $sy = is_finite($shift->sy) && $shift->sy > 0.0 ? max(0.5, min(2.0, $shift->sy)) : 1.0;

        return $box->shift($dx, $dy, $sx, $sy);
    }

    /**
     * Shift a normalized rect array safely clamped to [0.0, 1.0].
     *
     * @param  array<string, mixed>  $rect
     * @return array{x: float, y: float, w: float, h: float}
     */
    public function alignRectArray(array $rect, ShiftVector $shift): array
    {
        return $this->alignBox(BoundingBox::fromArray($rect), $shift)->toArray();
    }

    /**
     * @param  list<array{template: BoundingBox, matched: BoundingBox}>  $pairs
     * @param  'x'|'y'  $axis
     */
    private function computeMedianScale(array $pairs, string $axis): float
    {
        $ratios = [];
        $count = count($pairs);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $t1 = $axis === 'x' ? $pairs[$i]['template']->centerX() : $pairs[$i]['template']->centerY();
                $t2 = $axis === 'x' ? $pairs[$j]['template']->centerX() : $pairs[$j]['template']->centerY();
                $templateSpan = $t2 - $t1;

                if (abs($templateSpan) < self::MIN_SPREAD_FOR_SCALE) {
                    continue;
                }

                $m1 = $axis === 'x' ? $pairs[$i]['matched']->centerX() : $pairs[$i]['matched']->centerY();
                $m2 = $axis === 'x' ? $pairs[$j]['matched']->centerX() : $pairs[$j]['matched']->centerY();
                $matchedSpan = $m2 - $m1;
                $ratio = $matchedSpan / $templateSpan;

                if (! is_finite($ratio) || $ratio <= 0.0) {
                    continue;
                }

                $ratios[] = max(self::MIN_SCALE, min(self::MAX_SCALE, $ratio));
            }
        }

        if ($ratios === []) {
            return 1.0;
        }

        return $this->median($ratios);
    }

    /**
     * @param  list<float>  $values
     */
    private function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        sort($values, SORT_NUMERIC);
        $count = count($values);
        $middle = intdiv($count, 2);

        if (($count % 2) === 1) {
            return $values[$middle];
        }

        return ($values[$middle - 1] + $values[$middle]) / 2.0;
    }

    private function cleanDelta(float $value): float
    {
        if (! is_finite($value)) {
            return 0.0;
        }

        $clamped = max(-1.0, min(1.0, $value));

        return abs($clamped) < 1e-9 ? 0.0 : round($clamped, 6);
    }

    private function cleanScale(float $value): float
    {
        if (! is_finite($value) || $value <= 0.0) {
            return 1.0;
        }

        $clamped = max(self::MIN_SCALE, min(self::MAX_SCALE, $value));

        return abs($clamped - 1.0) < 1e-9 ? 1.0 : round($clamped, 6);
    }
}
