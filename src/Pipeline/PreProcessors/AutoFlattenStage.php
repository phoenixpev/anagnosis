<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Automatically detects a bright skewed or wave-warped sheet against a contrasting
 * darker background and flattens it in a single bilinear Coons Patch warp pass.
 *
 * @api
 */
final class AutoFlattenStage implements PreProcessStage
{
    private const int MAX_PIXELS = 50_000_000;

    private const int ANALYSIS_MAX_WIDTH = 260;

    private const int MIN_DIMENSION = 80;

    private const int MIN_ANALYSIS_HEIGHT = 16;

    private const float MIN_CONTRAST = 45.0;

    private const float THRESH_FACTOR = 0.32;

    private const int CLOSE_RADIUS = 3;

    private const float MIN_AREA_RATIO = 0.10;

    private const float MAX_AREA_RATIO = 0.90;

    private const float MAX_BORDER_TOUCH_RATIO = 0.25;

    private const int MIN_CONTOUR_POINTS = 80;

    private const float MIN_CORNER_ANGLE = 0.35;

    private const float MIN_QUAD_AREA = 0.05;

    private const float MIN_EDGE_LENGTH = 0.12;

    private const int CHAIN_SAMPLES = 65;

    private const int DST_MIN_SIDE = 16;

    private const int DST_MAX_SIDE = 2048;

    private const float DST_MAX_PIXELS = 4_000_000.0;

    private const int FALLBACK_BG_RGB = 0xF6F3EC;

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['auto_flatten'] ?? null) === false) {
            return $next($context->withStage('auto_flatten', ['applied' => false, 'reason' => 'disabled']));
        }

        if (($context->overrides['corners'] ?? $context->overrides['quad'] ?? null) !== null) {
            return $next($context->withStage('auto_flatten', ['applied' => false, 'reason' => 'manual_quad_provided']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('auto_flatten', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $info = @getimagesize($context->imagePath);
        if (is_array($info) && $info[0] > 0 && $info[1] > 0 && ($info[0] * $info[1]) > self::MAX_PIXELS) {
            return $next($context->withStage('auto_flatten', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('auto_flatten', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('auto_flatten', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $dstW = 0;
        $dstH = 0;
        $corners = [];

        try {
            $srcW = imagesx($src);
            $srcH = imagesy($src);

            if (($srcW * $srcH) > self::MAX_PIXELS) {
                return $next($context->withStage('auto_flatten', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
            }

            if ($srcW < self::MIN_DIMENSION || $srcH < self::MIN_DIMENSION) {
                return $next($context->withStage('auto_flatten', ['applied' => false, 'reason' => 'too_small']));
            }

            imagepalettetotruecolor($src);

            $detection = $this->detectSheet($src, $srcW, $srcH);
            if ($detection === null) {
                return $next($context->withStage('auto_flatten', ['applied' => false, 'reason' => 'no_sheet_boundary']));
            }

            $top = $detection['top'];
            $right = $detection['right'];
            $bottom = $detection['bottom'];
            $left = $detection['left'];
            $bgRgb = $detection['bg_rgb'];
            $corners = $detection['corners'];

            $scaleX = (float) ($srcW - 1);
            $scaleY = (float) ($srcH - 1);

            $topLen = $this->chainPixelLength($top, $scaleX, $scaleY);
            $botLen = $this->chainPixelLength($bottom, $scaleX, $scaleY);
            $leftLen = $this->chainPixelLength($left, $scaleX, $scaleY);
            $rightLen = $this->chainPixelLength($right, $scaleX, $scaleY);

            [$dstW, $dstH] = $this->capDimensions(
                max(self::DST_MIN_SIDE, min(self::DST_MAX_SIDE, (int) round(max($topLen, $botLen)))),
                max(self::DST_MIN_SIDE, min(self::DST_MAX_SIDE, (int) round(max($leftLen, $rightLen)))),
            );

            $dst = imagecreatetruecolor($dstW, $dstH);
            if (! $dst instanceof \GdImage) {
                return $next($context->withStage('auto_flatten', ['applied' => false, 'reason' => 'canvas_failed']));
            }

            try {
                imagefilledrectangle($dst, 0, 0, $dstW - 1, $dstH - 1, $bgRgb);
                $this->applyCoonsPatchWarp($src, $dst, $srcW, $srcH, $dstW, $dstH, $top, $right, $bottom, $left);

                if (! $this->saveImage($dst, $context->imagePath, $context->mimeType)) {
                    return $next($context->withStage('auto_flatten', ['applied' => false, 'reason' => 'save_failed']));
                }
            } finally {
                unset($dst);
            }
        } finally {
            unset($src);
        }

        return $next(
            $context
                ->withImagePath($context->imagePath, $dstW, $dstH)
                ->withStage('auto_flatten', [
                    'applied' => true,
                    'method' => 'coons_patch',
                    'width' => $dstW,
                    'height' => $dstH,
                    'corners' => $corners,
                ]),
        );
    }

    /**
     * Detect the sheet silhouette, 4 outer corners, and smoothed boundary chains
     * in normalized `[0..1]` coordinates on a downsampled analysis grid.
     *
     * @return array{
     *     top: list<array{0: float, 1: float}>,
     *     right: list<array{0: float, 1: float}>,
     *     bottom: list<array{0: float, 1: float}>,
     *     left: list<array{0: float, 1: float}>,
     *     corners: list<array{x: float, y: float}>,
     *     bg_rgb: int
     * }|null
     */
    private function detectSheet(\GdImage $src, int $srcW, int $srcH): ?array
    {
        $aw = min(self::ANALYSIS_MAX_WIDTH, $srcW);
        $ah = max(1, (int) round($srcH * ($aw / $srcW)));
        if ($aw < self::MIN_ANALYSIS_HEIGHT || $ah < self::MIN_ANALYSIS_HEIGHT) {
            return null;
        }

        $small = imagecreatetruecolor($aw, $ah);
        if (! $small instanceof \GdImage) {
            return null;
        }

        $total = $aw * $ah;
        /** @var array<int, float> $luma */
        $luma = array_fill(0, $total, 0.0);
        /** @var array<int, int> $rgbGrid */
        $rgbGrid = array_fill(0, $total, self::FALLBACK_BG_RGB);

        try {
            imagecopyresampled($small, $src, 0, 0, 0, 0, $aw, $ah, $srcW, $srcH);

            for ($y = 0; $y < $ah; $y++) {
                $rowOff = $y * $aw;
                for ($x = 0; $x < $aw; $x++) {
                    $rgb = imagecolorat($small, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }
                    $rgbGrid[$rowOff + $x] = $rgb & 0xFFFFFF;
                    $luma[$rowOff + $x] = (0.299 * (($rgb >> 16) & 0xFF))
                        + (0.587 * (($rgb >> 8) & 0xFF))
                        + (0.114 * ($rgb & 0xFF));
                }
            }
        } finally {
            unset($small);
        }

        // Median luminance of outer 2px border ring.
        $borderVals = [];
        for ($y = 0; $y < $ah; $y++) {
            $rowOff = $y * $aw;
            $isBorderRow = $y < 2 || $y >= $ah - 2;
            for ($x = 0; $x < $aw; $x++) {
                if ($isBorderRow || $x < 2 || $x >= $aw - 2) {
                    $borderVals[] = $luma[$rowOff + $x];
                }
            }
        }
        sort($borderVals);
        $borderMed = $borderVals[intdiv(count($borderVals), 2)];

        // 80th percentile luminance of inner [0.30..0.70] box sampled step 2 (ignores dark ink).
        $innerY0 = (int) floor($ah * 0.30);
        $innerY1 = min($ah - 1, (int) ceil($ah * 0.70));
        $innerX0 = (int) floor($aw * 0.30);
        $innerX1 = min($aw - 1, (int) ceil($aw * 0.70));
        $innerVals = [];
        for ($y = $innerY0; $y <= $innerY1; $y += 2) {
            $rowOff = $y * $aw;
            for ($x = $innerX0; $x <= $innerX1; $x += 2) {
                $innerVals[] = $luma[$rowOff + $x];
            }
        }
        if ($innerVals === []) {
            return null;
        }
        sort($innerVals);
        $paperRef = $innerVals[(int) floor((count($innerVals) - 1) * 0.80)];

        if (($paperRef - $borderMed) < self::MIN_CONTRAST) {
            return null;
        }

        $thresh = $borderMed + (($paperRef - $borderMed) * self::THRESH_FACTOR);
        /** @var array<int, int> $mask */
        $mask = array_fill(0, $total, 0);
        for ($i = 0; $i < $total; $i++) {
            if ($luma[$i] >= $thresh) {
                $mask[$i] = 1;
            }
        }

        // Separable morphological close (dilate r=3, then erode r=3) bridges text lines & dashed rules.
        $closed = $this->morphSeparable($mask, $aw, $ah, self::CLOSE_RADIUS, true);
        $closed = $this->morphSeparable($closed, $aw, $ah, self::CLOSE_RADIUS, false);
        unset($mask);

        $component = $this->findLargestComponent($closed, $aw, $ah);
        unset($closed);
        if ($component === null) {
            return null;
        }

        $labels = $component['labels'];
        $bestId = $component['id'];
        $bestCount = $component['count'];

        $areaRatio = $bestCount / $total;
        if ($areaRatio < self::MIN_AREA_RATIO || $areaRatio > self::MAX_AREA_RATIO) {
            return null;
        }

        $borderTouch = 0;
        for ($x = 0; $x < $aw; $x++) {
            if ($labels[$x] === $bestId) {
                $borderTouch++;
            }
            if ($labels[(($ah - 1) * $aw) + $x] === $bestId) {
                $borderTouch++;
            }
        }
        for ($y = 1; $y < $ah - 1; $y++) {
            $rowOff = $y * $aw;
            if ($labels[$rowOff] === $bestId) {
                $borderTouch++;
            }
            if ($labels[$rowOff + $aw - 1] === $bestId) {
                $borderTouch++;
            }
        }
        if ($borderTouch > (2 * ($aw + $ah) * self::MAX_BORDER_TOUCH_RATIO)) {
            return null;
        }

        $contour = $this->traceOuterContour($labels, $aw, $ah, $bestId);
        if ($contour === null || count($contour) < self::MIN_CONTOUR_POINTS) {
            return null;
        }

        $cornerIndices = $this->detectCornerIndices($contour);
        if ($cornerIndices === null) {
            return null;
        }

        $normX = (float) max(1, $aw - 1);
        $normY = (float) max(1, $ah - 1);

        // Sort corners in CW contour order and rotate so TL (argmin x+y) is index 0.
        sort($cornerIndices);
        $tlPos = 0;
        $tlScore = PHP_FLOAT_MAX;
        foreach ($cornerIndices as $pos => $cIdx) {
            $score = ($contour[$cIdx][0] / $normX) + ($contour[$cIdx][1] / $normY);
            if ($score < $tlScore) {
                $tlScore = $score;
                $tlPos = $pos;
            }
        }

        $ordered = [
            $cornerIndices[$tlPos],
            $cornerIndices[($tlPos + 1) % 4],
            $cornerIndices[($tlPos + 2) % 4],
            $cornerIndices[($tlPos + 3) % 4],
        ];

        $quad = [];
        foreach ($ordered as $cIdx) {
            $quad[] = [$contour[$cIdx][0] / $normX, $contour[$cIdx][1] / $normY];
        }

        // Positive signed area in y-down coordinates confirms CW TL->TR->BR->BL winding.
        $signedArea = 0.5 * (
            (($quad[0][0] * $quad[1][1]) - ($quad[1][0] * $quad[0][1]))
            + (($quad[1][0] * $quad[2][1]) - ($quad[2][0] * $quad[1][1]))
            + (($quad[2][0] * $quad[3][1]) - ($quad[3][0] * $quad[2][1]))
            + (($quad[3][0] * $quad[0][1]) - ($quad[0][0] * $quad[3][1]))
        );
        if ($signedArea <= self::MIN_QUAD_AREA) {
            return null;
        }

        for ($i = 0; $i < 4; $i++) {
            $nextIdx = ($i + 1) % 4;
            $edgeLen = hypot($quad[$nextIdx][0] - $quad[$i][0], $quad[$nextIdx][1] - $quad[$i][1]);
            if ($edgeLen < self::MIN_EDGE_LENGTH) {
                return null;
            }
        }

        $topRaw = $this->sliceContour($contour, $ordered[0], $ordered[1], $normX, $normY);
        $rightRaw = $this->sliceContour($contour, $ordered[1], $ordered[2], $normX, $normY);
        $bottomRaw = array_reverse($this->sliceContour($contour, $ordered[2], $ordered[3], $normX, $normY));
        $leftRaw = array_reverse($this->sliceContour($contour, $ordered[3], $ordered[0], $normX, $normY));

        $top = $this->resampleAndSmoothChain($topRaw);
        $right = $this->resampleAndSmoothChain($rightRaw);
        $bottom = $this->resampleAndSmoothChain($bottomRaw);
        $left = $this->resampleAndSmoothChain($leftRaw);

        if ($top === null || $right === null || $bottom === null || $left === null) {
            return null;
        }

        $bgRgb = $this->sampleInnerPaperRgb($rgbGrid, $luma, $labels, $bestId, $aw, $ah, $paperRef);

        return [
            'top' => $top,
            'right' => $right,
            'bottom' => $bottom,
            'left' => $left,
            'corners' => array_map(
                static fn (array $pt): array => [
                    'x' => round($pt[0], 6),
                    'y' => round($pt[1], 6),
                ],
                $quad,
            ),
            'bg_rgb' => $bgRgb,
        ];
    }

    /**
     * Separable box dilation or erosion using row/column prefix sums with clamped bounds
     * so full-bleed pages remain flush against image borders.
     *
     * @param  array<int, int>  $mask
     * @return array<int, int>
     */
    private function morphSeparable(array $mask, int $aw, int $ah, int $radius, bool $dilate): array
    {
        $total = $aw * $ah;
        /** @var array<int, int> $tmp */
        $tmp = array_fill(0, $total, 0);
        /** @var array<int, int> $out */
        $out = array_fill(0, $total, 0);

        $rowPrefix = array_fill(0, $aw + 1, 0);
        for ($y = 0; $y < $ah; $y++) {
            $rowOff = $y * $aw;
            $sum = 0;
            $rowPrefix[0] = 0;
            for ($x = 0; $x < $aw; $x++) {
                $sum += $mask[$rowOff + $x];
                $rowPrefix[$x + 1] = $sum;
            }
            for ($x = 0; $x < $aw; $x++) {
                $lo = $x > $radius ? $x - $radius : 0;
                $hi = ($x + $radius) < $aw ? $x + $radius : $aw - 1;
                $count = $rowPrefix[$hi + 1] - $rowPrefix[$lo];
                $tmp[$rowOff + $x] = $dilate
                    ? ($count > 0 ? 1 : 0)
                    : ($count === ($hi - $lo + 1) ? 1 : 0);
            }
        }

        $colPrefix = array_fill(0, $ah + 1, 0);
        for ($x = 0; $x < $aw; $x++) {
            $sum = 0;
            $colPrefix[0] = 0;
            for ($y = 0; $y < $ah; $y++) {
                $sum += $tmp[($y * $aw) + $x];
                $colPrefix[$y + 1] = $sum;
            }
            for ($y = 0; $y < $ah; $y++) {
                $lo = $y > $radius ? $y - $radius : 0;
                $hi = ($y + $radius) < $ah ? $y + $radius : $ah - 1;
                $count = $colPrefix[$hi + 1] - $colPrefix[$lo];
                $out[($y * $aw) + $x] = $dilate
                    ? ($count > 0 ? 1 : 0)
                    : ($count === ($hi - $lo + 1) ? 1 : 0);
            }
        }

        return $out;
    }

    /**
     * Find the largest 4-connected foreground component using a head-pointer BFS queue.
     *
     * @param  array<int, int>  $mask
     * @return array{labels: array<int, int>, id: int, count: int}|null
     */
    private function findLargestComponent(array $mask, int $aw, int $ah): ?array
    {
        $total = $aw * $ah;
        /** @var array<int, int> $labels */
        $labels = array_fill(0, $total, 0);
        $nextId = 1;
        $bestId = 0;
        $bestCount = 0;

        for ($i = 0; $i < $total; $i++) {
            if ($mask[$i] !== 1 || $labels[$i] !== 0) {
                continue;
            }

            $id = $nextId++;
            $labels[$i] = $id;
            $queue = [$i];
            $head = 0;

            while ($head < count($queue)) {
                $curr = $queue[$head++];
                $x = $curr % $aw;
                $y = intdiv($curr, $aw);

                if ($x > 0) {
                    $ni = $curr - 1;
                    if ($mask[$ni] === 1 && $labels[$ni] === 0) {
                        $labels[$ni] = $id;
                        $queue[] = $ni;
                    }
                }
                if ($x + 1 < $aw) {
                    $ni = $curr + 1;
                    if ($mask[$ni] === 1 && $labels[$ni] === 0) {
                        $labels[$ni] = $id;
                        $queue[] = $ni;
                    }
                }
                if ($y > 0) {
                    $ni = $curr - $aw;
                    if ($mask[$ni] === 1 && $labels[$ni] === 0) {
                        $labels[$ni] = $id;
                        $queue[] = $ni;
                    }
                }
                if ($y + 1 < $ah) {
                    $ni = $curr + $aw;
                    if ($mask[$ni] === 1 && $labels[$ni] === 0) {
                        $labels[$ni] = $id;
                        $queue[] = $ni;
                    }
                }
            }

            $count = count($queue);
            if ($count > $bestCount) {
                $bestCount = $count;
                $bestId = $id;
            }
        }

        if ($bestId === 0) {
            return null;
        }

        return [
            'labels' => $labels,
            'id' => $bestId,
            'count' => $bestCount,
        ];
    }

    /**
     * Moore-Neighbor clockwise outer contour trace starting at argmin(x + y).
     *
     * @param  array<int, int>  $labels
     * @return list<array{0: int, 1: int}>|null
     */
    private function traceOuterContour(array $labels, int $aw, int $ah, int $targetId): ?array
    {
        $startX = -1;
        $startY = -1;
        $minSum = PHP_INT_MAX;
        $boundaryCount = 0;

        for ($y = 0; $y < $ah; $y++) {
            $rowOff = $y * $aw;
            for ($x = 0; $x < $aw; $x++) {
                if ($labels[$rowOff + $x] !== $targetId) {
                    continue;
                }

                $isBoundary = $x === 0
                    || $x === $aw - 1
                    || $y === 0
                    || $y === $ah - 1
                    || $labels[$rowOff + $x - 1] !== $targetId
                    || $labels[$rowOff + $x + 1] !== $targetId
                    || $labels[$rowOff - $aw + $x] !== $targetId
                    || $labels[$rowOff + $aw + $x] !== $targetId;

                if (! $isBoundary) {
                    continue;
                }

                $boundaryCount++;
                $sum = $x + $y;
                if ($sum < $minSum) {
                    $minSum = $sum;
                    $startX = $x;
                    $startY = $y;
                }
            }
        }

        if ($startX < 0 || $boundaryCount < 4) {
            return null;
        }

        // Clockwise 8-neighbor offsets in y-down coords: N, NE, E, SE, S, SW, W, NW.
        $dx = [0, 1, 1, 1, 0, -1, -1, -1];
        $dy = [-1, -1, 0, 1, 1, 1, 0, -1];

        $maxSteps = ($boundaryCount * 3) + 100;
        /** @var list<array{0: int, 1: int}> $contour */
        $contour = [];
        $cx = $startX;
        $cy = $startY;
        $backDir = 6; // W is guaranteed outside for argmin(x + y).
        $firstNextX = -1;
        $firstNextY = -1;

        for ($step = 0; $step < $maxSteps; $step++) {
            $contour[] = [$cx, $cy];

            $foundDir = -1;
            $nx = $cx;
            $ny = $cy;
            for ($offset = 1; $offset <= 8; $offset++) {
                $dir = ($backDir + $offset) & 7;
                $tx = $cx + $dx[$dir];
                $ty = $cy + $dy[$dir];
                if ($tx >= 0 && $tx < $aw && $ty >= 0 && $ty < $ah && $labels[($ty * $aw) + $tx] === $targetId) {
                    $foundDir = $dir;
                    $nx = $tx;
                    $ny = $ty;
                    break;
                }
            }

            if ($foundDir === -1) {
                return null;
            }

            if ($step === 0) {
                $firstNextX = $nx;
                $firstNextY = $ny;
            } elseif ($cx === $startX && $cy === $startY && $nx === $firstNextX && $ny === $firstNextY) {
                array_pop($contour);
                break;
            }

            // Direction of previous background neighbor relative to ($nx, $ny).
            $backDir = ($foundDir & 1) === 0 ? (($foundDir + 6) & 7) : (($foundDir + 5) & 7);
            $cx = $nx;
            $cy = $ny;
        }

        return $contour;
    }

    /**
     * Detect the top 4 corner indices via turning-angle non-maximum suppression.
     *
     * @param  list<array{0: int, 1: int}>  $contour
     * @return list<int>|null
     */
    private function detectCornerIndices(array $contour): ?array
    {
        $nc = count($contour);
        $win = max(6, min(20, intdiv($nc, 45)));

        /** @var array<int, float> $angles */
        $angles = array_fill(0, $nc, 0.0);
        $indices = [];

        for ($i = 0; $i < $nc; $i++) {
            $prev = $contour[($i - $win + $nc) % $nc];
            $curr = $contour[$i];
            $next = $contour[($i + $win) % $nc];

            $v1x = (float) ($curr[0] - $prev[0]);
            $v1y = (float) ($curr[1] - $prev[1]);
            $v2x = (float) ($next[0] - $curr[0]);
            $v2y = (float) ($next[1] - $curr[1]);

            $n1 = hypot($v1x, $v1y);
            $n2 = hypot($v2x, $v2y);
            if ($n1 < 1e-6 || $n2 < 1e-6) {
                continue;
            }

            $cos = (($v1x * $v2x) + ($v1y * $v2y)) / ($n1 * $n2);
            if ($cos > 1.0) {
                $cos = 1.0;
            } elseif ($cos < -1.0) {
                $cos = -1.0;
            }

            $angle = acos($cos);
            if ($angle >= self::MIN_CORNER_ANGLE) {
                $angles[$i] = $angle;
                $indices[] = $i;
            }
        }

        if (count($indices) < 4) {
            return null;
        }

        usort($indices, static fn (int $a, int $b): int => $angles[$b] <=> $angles[$a]);

        $minSep = max(10, intdiv($nc, 10));
        /** @var list<int> $picked */
        $picked = [];

        foreach ($indices as $idx) {
            $tooClose = false;
            foreach ($picked as $existing) {
                $diff = abs($idx - $existing);
                $circ = $diff < ($nc - $diff) ? $diff : ($nc - $diff);
                if ($circ < $minSep) {
                    $tooClose = true;
                    break;
                }
            }

            if ($tooClose) {
                continue;
            }

            $picked[] = $idx;
            if (count($picked) === 4) {
                break;
            }
        }

        return count($picked) === 4 ? $picked : null;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $contour
     * @return list<array{0: float, 1: float}>
     */
    private function sliceContour(array $contour, int $fromIdx, int $toIdx, float $normX, float $normY): array
    {
        $nc = count($contour);
        $chain = [];
        $idx = $fromIdx;

        for ($step = 0; $step < $nc; $step++) {
            $pt = $contour[$idx];
            $chain[] = [$pt[0] / $normX, $pt[1] / $normY];
            if ($idx === $toIdx) {
                break;
            }
            $idx = ($idx + 1) % $nc;
        }

        return $chain;
    }

    /**
     * Uniformly resample a boundary chain by arc length to CHAIN_SAMPLES points
     * and run 3-pass [0.25, 0.5, 0.25] smoothing while pinning exact endpoints.
     *
     * @param  list<array{0: float, 1: float}>  $chain
     * @return list<array{0: float, 1: float}>|null
     */
    private function resampleAndSmoothChain(array $chain): ?array
    {
        $m = count($chain);
        if ($m < 2) {
            return null;
        }

        $cum = [0.0];
        for ($i = 1; $i < $m; $i++) {
            $cum[] = $cum[$i - 1] + hypot(
                $chain[$i][0] - $chain[$i - 1][0],
                $chain[$i][1] - $chain[$i - 1][1],
            );
        }

        $totalLen = $cum[$m - 1];
        if ($totalLen < 1e-6) {
            return null;
        }

        $k = self::CHAIN_SAMPLES;
        $lastK = $k - 1;
        /** @var list<array{0: float, 1: float}> $pts */
        $pts = [];
        $seg = 0;

        for ($i = 0; $i < $k; $i++) {
            if ($i === 0) {
                $pts[] = $chain[0];

                continue;
            }
            if ($i === $lastK) {
                $pts[] = $chain[$m - 1];

                continue;
            }

            $target = $totalLen * ($i / $lastK);
            while ($seg < $m - 2 && $cum[$seg + 1] < $target) {
                $seg++;
            }

            $segLen = $cum[$seg + 1] - $cum[$seg];
            $t = $segLen > 1e-9 ? ($target - $cum[$seg]) / $segLen : 0.0;
            $pts[] = [
                $chain[$seg][0] + (($chain[$seg + 1][0] - $chain[$seg][0]) * $t),
                $chain[$seg][1] + (($chain[$seg + 1][1] - $chain[$seg][1]) * $t),
            ];
        }

        for ($pass = 0; $pass < 3; $pass++) {
            $smoothed = $pts;
            for ($i = 1; $i < $lastK; $i++) {
                $smoothed[$i] = [
                    (0.25 * $pts[$i - 1][0]) + (0.5 * $pts[$i][0]) + (0.25 * $pts[$i + 1][0]),
                    (0.25 * $pts[$i - 1][1]) + (0.5 * $pts[$i][1]) + (0.25 * $pts[$i + 1][1]),
                ];
            }
            $pts = $smoothed;
        }

        return $pts;
    }

    /**
     * Sample the median paper RGB from bright pixels inside the inner box of the sheet.
     *
     * @param  array<int, int>  $rgbGrid
     * @param  array<int, float>  $luma
     * @param  array<int, int>  $labels
     */
    private function sampleInnerPaperRgb(
        array $rgbGrid,
        array $luma,
        array $labels,
        int $targetId,
        int $aw,
        int $ah,
        float $paperRef,
    ): int {
        $y0 = (int) floor($ah * 0.25);
        $y1 = min($ah - 1, (int) ceil($ah * 0.75));
        $x0 = (int) floor($aw * 0.25);
        $x1 = min($aw - 1, (int) ceil($aw * 0.75));
        $floor = $paperRef - 18.0;

        /** @var list<array{0: float, 1: int}> $candidates */
        $candidates = [];
        for ($y = $y0; $y <= $y1; $y += 2) {
            $rowOff = $y * $aw;
            for ($x = $x0; $x <= $x1; $x += 2) {
                $idx = $rowOff + $x;
                if ($labels[$idx] === $targetId && $luma[$idx] >= $floor) {
                    $candidates[] = [$luma[$idx], $rgbGrid[$idx]];
                }
            }
        }

        if ($candidates === []) {
            return self::FALLBACK_BG_RGB;
        }

        usort($candidates, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $candidates[intdiv(count($candidates), 2)][1];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $chain
     */
    private function chainPixelLength(array $chain, float $scaleX, float $scaleY): float
    {
        $len = 0.0;
        $count = count($chain);
        for ($i = 1; $i < $count; $i++) {
            $len += hypot(
                ($chain[$i][0] - $chain[$i - 1][0]) * $scaleX,
                ($chain[$i][1] - $chain[$i - 1][1]) * $scaleY,
            );
        }

        return $len;
    }

    /**
     * @return array{0: int<1, max>, 1: int<1, max>}
     */
    private function capDimensions(int $width, int $height): array
    {
        $pixels = (float) $width * (float) $height;
        if ($pixels > self::DST_MAX_PIXELS) {
            $scale = sqrt(self::DST_MAX_PIXELS / $pixels);
            $width = max(self::DST_MIN_SIDE, (int) floor($width * $scale));
            $height = max(self::DST_MIN_SIDE, (int) floor($height * $scale));
        }

        return [max(self::DST_MIN_SIDE, $width), max(self::DST_MIN_SIDE, $height)];
    }

    /**
     * Interpolate a uniformly sampled boundary chain at normalized parameter `$t` in `[0..1]`.
     *
     * @param  list<array{0: float, 1: float}>  $chain
     * @return array{0: float, 1: float}
     */
    private function sampleChain(array $chain, float $t, float $scaleX, float $scaleY): array
    {
        $last = count($chain) - 1;
        $pos = $t * $last;
        $i0 = (int) $pos;
        if ($i0 >= $last) {
            return [$chain[$last][0] * $scaleX, $chain[$last][1] * $scaleY];
        }
        $i1 = $i0 + 1;
        $frac = $pos - $i0;

        return [
            ($chain[$i0][0] + (($chain[$i1][0] - $chain[$i0][0]) * $frac)) * $scaleX,
            ($chain[$i0][1] + (($chain[$i1][1] - $chain[$i0][1]) * $frac)) * $scaleY,
        ];
    }

    /**
     * Single-pass bilinear Coons Patch warp with bilinear RGB source sampling.
     *
     * @param  list<array{0: float, 1: float}>  $top
     * @param  list<array{0: float, 1: float}>  $right
     * @param  list<array{0: float, 1: float}>  $bottom
     * @param  list<array{0: float, 1: float}>  $left
     */
    private function applyCoonsPatchWarp(
        \GdImage $src,
        \GdImage $dst,
        int $srcW,
        int $srcH,
        int $dstW,
        int $dstH,
        array $top,
        array $right,
        array $bottom,
        array $left,
    ): void {
        $maxX = $srcW - 1;
        $maxY = $srcH - 1;
        $scaleX = (float) $maxX;
        $scaleY = (float) $maxY;
        $invW = $dstW > 1 ? 1.0 / ($dstW - 1) : 0.0;
        $invH = $dstH > 1 ? 1.0 / ($dstH - 1) : 0.0;

        $tuX = [];
        $tuY = [];
        $buX = [];
        $buY = [];
        for ($x = 0; $x < $dstW; $x++) {
            $u = $x * $invW;
            [$tx, $ty] = $this->sampleChain($top, $u, $scaleX, $scaleY);
            [$bx, $by] = $this->sampleChain($bottom, $u, $scaleX, $scaleY);
            $tuX[] = $tx;
            $tuY[] = $ty;
            $buX[] = $bx;
            $buY[] = $by;
        }

        $lvX = [];
        $lvY = [];
        $rvX = [];
        $rvY = [];
        for ($y = 0; $y < $dstH; $y++) {
            $v = $y * $invH;
            [$lx, $ly] = $this->sampleChain($left, $v, $scaleX, $scaleY);
            [$rx, $ry] = $this->sampleChain($right, $v, $scaleX, $scaleY);
            $lvX[] = $lx;
            $lvY[] = $ly;
            $rvX[] = $rx;
            $rvY[] = $ry;
        }

        $c00x = $tuX[0];
        $c00y = $tuY[0];
        $c10x = $tuX[$dstW - 1];
        $c10y = $tuY[$dstW - 1];
        $c11x = $buX[$dstW - 1];
        $c11y = $buY[$dstW - 1];
        $c01x = $buX[0];
        $c01y = $buY[0];

        for ($y = 0; $y < $dstH; $y++) {
            $v = $y * $invH;
            $oneMinusV = 1.0 - $v;
            $lvx = $lvX[$y];
            $lvy = $lvY[$y];
            $rvx = $rvX[$y];
            $rvy = $rvY[$y];
            $cLeftX = ($oneMinusV * $c00x) + ($v * $c01x);
            $cLeftY = ($oneMinusV * $c00y) + ($v * $c01y);
            $cRightX = ($oneMinusV * $c10x) + ($v * $c11x);
            $cRightY = ($oneMinusV * $c10y) + ($v * $c11y);

            for ($x = 0; $x < $dstW; $x++) {
                $u = $x * $invW;
                $oneMinusU = 1.0 - $u;

                $sx = ($oneMinusV * $tuX[$x]) + ($v * $buX[$x])
                    + ($oneMinusU * $lvx) + ($u * $rvx)
                    - (($oneMinusU * $cLeftX) + ($u * $cRightX));
                $sy = ($oneMinusV * $tuY[$x]) + ($v * $buY[$x])
                    + ($oneMinusU * $lvy) + ($u * $rvy)
                    - (($oneMinusU * $cLeftY) + ($u * $cRightY));

                if ($sx < 0.0 || $sy < 0.0 || $sx > $maxX || $sy > $maxY) {
                    continue;
                }

                $x0 = (int) $sx;
                $y0 = (int) $sy;
                $x1 = $x0 < $maxX ? $x0 + 1 : $maxX;
                $y1 = $y0 < $maxY ? $y0 + 1 : $maxY;
                $fx = $sx - $x0;
                $fy = $sy - $y0;
                $oneMinusFx = 1.0 - $fx;
                $oneMinusFy = 1.0 - $fy;
                $w00 = $oneMinusFx * $oneMinusFy;
                $w10 = $fx * $oneMinusFy;
                $w01 = $oneMinusFx * $fy;
                $w11 = $fx * $fy;

                $p00 = imagecolorat($src, $x0, $y0);
                $p10 = imagecolorat($src, $x1, $y0);
                $p01 = imagecolorat($src, $x0, $y1);
                $p11 = imagecolorat($src, $x1, $y1);
                if (! is_int($p00) || ! is_int($p10) || ! is_int($p01) || ! is_int($p11)) {
                    continue;
                }

                $r = (int) (($w00 * (($p00 >> 16) & 0xFF)) + ($w10 * (($p10 >> 16) & 0xFF)) + ($w01 * (($p01 >> 16) & 0xFF)) + ($w11 * (($p11 >> 16) & 0xFF)) + 0.5);
                $g = (int) (($w00 * (($p00 >> 8) & 0xFF)) + ($w10 * (($p10 >> 8) & 0xFF)) + ($w01 * (($p01 >> 8) & 0xFF)) + ($w11 * (($p11 >> 8) & 0xFF)) + 0.5);
                $b = (int) (($w00 * ($p00 & 0xFF)) + ($w10 * ($p10 & 0xFF)) + ($w01 * ($p01 & 0xFF)) + ($w11 * ($p11 & 0xFF)) + 0.5);

                imagesetpixel($dst, $x, $y, ($r << 16) | ($g << 8) | $b);
            }
        }
    }

    private function saveImage(\GdImage $image, string $path, string $mimeType): bool
    {
        return match (strtolower($mimeType)) {
            'image/jpeg' => imagejpeg($image, $path, 92),
            'image/webp' => function_exists('imagewebp') ? imagewebp($image, $path, 92) : imagepng($image, $path, 6),
            default => imagepng($image, $path, 6),
        };
    }
}
