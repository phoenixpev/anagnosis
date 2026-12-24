<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Detects high-saturation yellow, green, cyan, and pink highlighter bands and
 * returns normalized bounding-box metadata without mutating source text pixels.
 *
 * @api
 */
final class HighlighterExtractorStage implements PreProcessStage
{
    public function __construct(
        private readonly float $minAreaRatio = 0.001,
        private readonly int $minCellCount = 6,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['highlighter_extractor'] ?? null) === false) {
            return $next($context->withStage('highlighter_extractor', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('highlighter_extractor', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('highlighter_extractor', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('highlighter_extractor', ['applied' => false, 'reason' => 'decode_failed']));
        }

        try {
            $highlights = $this->extractHighlights($src);
        } finally {
            unset($src);
        }

        return $next($context->withStage('highlighter_extractor', [
            'applied' => true,
            'highlight_count' => count($highlights),
            'highlights' => $highlights,
        ]));
    }

    /**
     * @return list<array{color: string, bbox: array{x: float, y: float, w: float, h: float}, area_ratio: float}>
     */
    public function extractHighlights(\GdImage $source): array
    {
        $srcW = imagesx($source);
        $srcH = imagesy($source);

        if ($srcW < 16 || $srcH < 16) {
            return [];
        }

        $scale = min(1.0, 240 / max($srcW, $srcH));
        $gridW = max(1, (int) round($srcW * $scale));
        $gridH = max(1, (int) round($srcH * $scale));

        $thumb = imagecreatetruecolor($gridW, $gridH);
        if (! $thumb instanceof \GdImage) {
            return [];
        }

        /** @var list<list<string|null>> $labels */
        $labels = array_fill(0, $gridH, array_fill(0, $gridW, null));

        try {
            imagecopyresampled($thumb, $source, 0, 0, 0, 0, $gridW, $gridH, $srcW, $srcH);

            for ($y = 0; $y < $gridH; $y++) {
                for ($x = 0; $x < $gridW; $x++) {
                    $rgb = imagecolorat($thumb, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }
                    $labels[$y][$x] = $this->classifyHighlighter(
                        (($rgb >> 16) & 0xFF) / 255.0,
                        (($rgb >> 8) & 0xFF) / 255.0,
                        ($rgb & 0xFF) / 255.0,
                    );
                }
            }
        } finally {
            unset($thumb);
        }

        $visited = array_fill(0, $gridH, array_fill(0, $gridW, false));
        $totalCells = max(1, $gridW * $gridH);
        $results = [];

        for ($sy = 0; $sy < $gridH; $sy++) {
            for ($sx = 0; $sx < $gridW; $sx++) {
                $color = $labels[$sy][$sx];
                if ($color === null || $visited[$sy][$sx]) {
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
                $count = 0;

                while (! $stack->isEmpty()) {
                    [$cx, $cy] = $stack->pop();
                    $count++;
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

                    // Allow small 1-cell horizontal gap so text strokes across highlighter bands stay grouped.
                    for ($dy = -1; $dy <= 1; $dy++) {
                        $ny = $cy + $dy;
                        if ($ny < 0 || $ny >= $gridH) {
                            continue;
                        }
                        for ($dx = -2; $dx <= 2; $dx++) {
                            $nx = $cx + $dx;
                            if ($nx >= 0 && $nx < $gridW && ! $visited[$ny][$nx] && $labels[$ny][$nx] === $color) {
                                $visited[$ny][$nx] = true;
                                $stack->push([$nx, $ny]);
                            }
                        }
                    }
                }

                $areaRatio = $count / $totalCells;
                if ($count < $this->minCellCount || $areaRatio < $this->minAreaRatio) {
                    continue;
                }

                $bbox = BoundingBox::fromPixels(
                    (float) $minX,
                    (float) $minY,
                    (float) ($maxX - $minX + 1),
                    (float) ($maxY - $minY + 1),
                    $gridW,
                    $gridH,
                );

                $results[] = [
                    'color' => $color,
                    'bbox' => $bbox->toArray(),
                    'area_ratio' => round($areaRatio, 4),
                ];
            }
        }

        unset($labels, $visited);

        usort($results, static function (array $a, array $b): int {
            $yDiff = $a['bbox']['y'] <=> $b['bbox']['y'];

            return abs($a['bbox']['y'] - $b['bbox']['y']) < 0.02
                ? ($a['bbox']['x'] <=> $b['bbox']['x'])
                : $yDiff;
        });

        return $results;
    }

    /**
     * @return 'yellow'|'green'|'cyan'|'pink'|null
     */
    private function classifyHighlighter(float $r, float $g, float $b): ?string
    {
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $delta = $max - $min;
        $sat = $max > 0.00001 ? ($delta / $max) : 0.0;

        if ($sat < 0.25 || $max < 0.65) {
            return null;
        }

        $hue = 0.0;
        if ($delta > 0.00001) {
            if ($max === $r) {
                $hue = 60.0 * fmod((($g - $b) / $delta) + 6.0, 6.0);
            } elseif ($max === $g) {
                $hue = 60.0 * ((($b - $r) / $delta) + 2.0);
            } else {
                $hue = 60.0 * ((($r - $g) / $delta) + 4.0);
            }
        }

        if ($hue >= 42.0 && $hue <= 72.0 && $sat >= 0.30 && $max >= 0.70) {
            return 'yellow';
        }

        if ($hue >= 80.0 && $hue <= 155.0 && $sat >= 0.28) {
            return 'green';
        }

        if ($hue >= 165.0 && $hue <= 205.0 && $sat >= 0.28) {
            return 'cyan';
        }

        if ($hue >= 295.0 && $hue <= 345.0 && $max >= 0.70) {
            return 'pink';
        }

        return null;
    }
}
