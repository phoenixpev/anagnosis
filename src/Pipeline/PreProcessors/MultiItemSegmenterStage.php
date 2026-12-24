<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Separates multiple distinct items placed on a flatbed scanner bed using iterative
 * connected-component bounding boxes (recursion-free) and emits normalized bbox metadata.
 *
 * @api
 */
final class MultiItemSegmenterStage implements PreProcessStage
{
    public function __construct(
        private readonly float $contrastThreshold = 32.0,
        private readonly float $minAreaRatio = 0.02,
        private readonly float $minSideRatio = 0.06,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['multi_item_segmenter'] ?? null) === false) {
            return $next($context->withStage('multi_item_segmenter', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('multi_item_segmenter', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('multi_item_segmenter', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('multi_item_segmenter', ['applied' => false, 'reason' => 'decode_failed']));
        }

        try {
            $items = $this->segmentItems($src);
        } finally {
            unset($src);
        }

        return $next($context->withStage('multi_item_segmenter', [
            'applied' => true,
            'item_count' => count($items),
            'items' => $items,
        ]));
    }

    /**
     * @return list<array{index: int, bbox: array{x: float, y: float, w: float, h: float}, area_ratio: float}>
     */
    public function segmentItems(\GdImage $source): array
    {
        $srcW = imagesx($source);
        $srcH = imagesy($source);

        if ($srcW < 32 || $srcH < 32) {
            return [];
        }

        $scale = min(1.0, 240 / max($srcW, $srcH));
        $gridW = max(1, (int) round($srcW * $scale));
        $gridH = max(1, (int) round($srcH * $scale));

        $thumb = imagecreatetruecolor($gridW, $gridH);
        if (! $thumb instanceof \GdImage) {
            return [];
        }

        try {
            imagecopyresampled($thumb, $source, 0, 0, 0, 0, $gridW, $gridH, $srcW, $srcH);

            $bg = $this->estimateBorderRgb($thumb, $gridW, $gridH);
            $mask = [];

            for ($y = 0; $y < $gridH; $y++) {
                $maskRow = [];
                for ($x = 0; $x < $gridW; $x++) {
                    $rgb = imagecolorat($thumb, $x, $y);
                    if (! is_int($rgb)) {
                        $maskRow[] = false;

                        continue;
                    }
                    $dr = (($rgb >> 16) & 0xFF) - $bg['r'];
                    $dg = (($rgb >> 8) & 0xFF) - $bg['g'];
                    $db = ($rgb & 0xFF) - $bg['b'];
                    $dist = sqrt(($dr * $dr) + ($dg * $dg) + ($db * $db));
                    $maskRow[] = $dist >= $this->contrastThreshold;
                }
                $mask[] = $maskRow;
            }
        } finally {
            unset($thumb);
        }

        $dilated = $this->dilateMask($mask, $gridW, $gridH);
        unset($mask);

        $visited = array_fill(0, $gridH, array_fill(0, $gridW, false));
        $totalCells = max(1, $gridW * $gridH);
        $rawBoxes = [];

        for ($sy = 0; $sy < $gridH; $sy++) {
            for ($sx = 0; $sx < $gridW; $sx++) {
                if (! $dilated[$sy][$sx] || $visited[$sy][$sx]) {
                    continue;
                }

                /** @var \SplStack<array{0: int, 1: int}> $stack */
                $stack = new \SplStack;
                $stack->push([$sx, $sy]);
                $visited[$sy][$sx] = true;

                $minX = $sx;
                $maxX = $sx;
                $minY = $sy;
                $maxY = $sy;
                $area = 0;

                while (! $stack->isEmpty()) {
                    [$cx, $cy] = $stack->pop();
                    $area++;
                    if ($cx < $minX) {
                        $minX = $cx;
                    }
                    if ($cx > $maxX) {
                        $maxX = $cx;
                    }
                    if ($cy < $minY) {
                        $minY = $cy;
                    }
                    if ($cy > $maxY) {
                        $maxY = $cy;
                    }

                    foreach ([[$cx - 1, $cy], [$cx + 1, $cy], [$cx, $cy - 1], [$cx, $cy + 1]] as [$nx, $ny]) {
                        if ($nx >= 0 && $nx < $gridW && $ny >= 0 && $ny < $gridH && $dilated[$ny][$nx] && ! $visited[$ny][$nx]) {
                            $visited[$ny][$nx] = true;
                            $stack->push([$nx, $ny]);
                        }
                    }
                }

                $bw = $maxX - $minX + 1;
                $bh = $maxY - $minY + 1;
                $boxAreaRatio = ($bw * $bh) / $totalCells;
                if ($boxAreaRatio < $this->minAreaRatio) {
                    continue;
                }

                if (($bw / $gridW) < $this->minSideRatio || ($bh / $gridH) < $this->minSideRatio) {
                    continue;
                }

                $bbox = BoundingBox::fromPixels((float) $minX, (float) $minY, (float) $bw, (float) $bh, $gridW, $gridH);
                $rawBoxes[] = [
                    'bbox' => $bbox,
                    'area_ratio' => round($area / $totalCells, 4),
                ];
            }
        }

        unset($dilated, $visited);

        usort($rawBoxes, static function (array $a, array $b): int {
            $yDiff = $a['bbox']->y <=> $b['bbox']->y;
            if (abs($a['bbox']->y - $b['bbox']->y) < 0.08) {
                return $a['bbox']->x <=> $b['bbox']->x;
            }

            return $yDiff;
        });

        $items = [];
        foreach ($rawBoxes as $idx => $entry) {
            $items[] = [
                'index' => $idx,
                'bbox' => $entry['bbox']->toArray(),
                'area_ratio' => $entry['area_ratio'],
            ];
        }

        return $items;
    }

    /**
     * @return array{r: float, g: float, b: float}
     */
    private function estimateBorderRgb(\GdImage $thumb, int $width, int $height): array
    {
        $rs = [];
        $gs = [];
        $bs = [];

        for ($x = 0; $x < $width; $x++) {
            foreach ([0, $height - 1] as $y) {
                $rgb = imagecolorat($thumb, $x, $y);
                if (is_int($rgb)) {
                    $rs[] = ($rgb >> 16) & 0xFF;
                    $gs[] = ($rgb >> 8) & 0xFF;
                    $bs[] = $rgb & 0xFF;
                }
            }
        }

        for ($y = 1; $y < $height - 1; $y++) {
            foreach ([0, $width - 1] as $x) {
                $rgb = imagecolorat($thumb, $x, $y);
                if (is_int($rgb)) {
                    $rs[] = ($rgb >> 16) & 0xFF;
                    $gs[] = ($rgb >> 8) & 0xFF;
                    $bs[] = $rgb & 0xFF;
                }
            }
        }

        if ($rs === []) {
            return ['r' => 255.0, 'g' => 255.0, 'b' => 255.0];
        }

        sort($rs);
        sort($gs);
        sort($bs);
        $mid = intdiv(count($rs), 2);

        return [
            'r' => (float) $rs[$mid],
            'g' => (float) $gs[$mid],
            'b' => (float) $bs[$mid],
        ];
    }

    /**
     * @param  list<list<bool>>  $mask
     * @return list<list<bool>>
     */
    private function dilateMask(array $mask, int $width, int $height): array
    {
        $out = array_fill(0, $height, array_fill(0, $width, false));

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if (! $mask[$y][$x]) {
                    continue;
                }
                for ($dy = -1; $dy <= 1; $dy++) {
                    $ny = $y + $dy;
                    if ($ny < 0 || $ny >= $height) {
                        continue;
                    }
                    for ($dx = -1; $dx <= 1; $dx++) {
                        $nx = $x + $dx;
                        if ($nx >= 0 && $nx < $width) {
                            $out[$ny][$nx] = true;
                        }
                    }
                }
            }
        }

        $normalized = [];
        foreach ($out as $row) {
            $normalized[] = array_values($row);
        }

        return $normalized;
    }
}
