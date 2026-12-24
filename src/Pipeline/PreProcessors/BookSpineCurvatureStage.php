<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Estimates curved text baselines using 2-pass integral-image adaptive-ink
 * multi-band projection-profile cross-correlation and applies a single
 * vertical bilinear warp pass to flatten bound book scans.
 *
 * @api
 */
final class BookSpineCurvatureStage implements PreProcessStage
{
    private const int MAX_PIXELS = 50_000_000;

    private const int ADAPTIVE_RADIUS = 6;

    private const float DARK_MARGIN_FLOOR = 115.0;

    private const float INK_BIAS = 9.0;

    private const float INK_CAP = 50.0;

    private const float X_MARGIN_START = 0.14;

    private const float X_MARGIN_END = 0.86;

    private const float MIN_CORRELATION = 0.35;

    private const float MIN_OVERLAP_RATIO = 0.55;

    private const float MIN_APPLY_SHIFT_PX = 2.0;

    /** @var list<array{0: float, 1: float}> */
    private const array VERTICAL_BANDS = [
        [0.03, 0.25],
        [0.25, 0.48],
        [0.48, 0.72],
        [0.72, 0.94],
    ];

    public function __construct(
        private readonly int $columnBands = 16,
        private readonly float $maxShiftRatio = 0.08,
        private readonly float $darkThreshold = 155.0,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['book_spine_curvature'] ?? null) === false) {
            return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('book_spine_curvature', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $info = @getimagesize($context->imagePath);
        if (is_array($info) && $info[0] > 0 && $info[1] > 0 && ($info[0] * $info[1]) > self::MAX_PIXELS) {
            return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'unreadable']));
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'decode_failed']));
        }

        $applied = false;
        $maxShiftPx = 0.0;
        $stripCount = max(8, min(20, $this->columnBands));
        $maxRatio = max(0.01, min(0.20, $this->maxShiftRatio));

        try {
            $width = imagesx($src);
            $height = imagesy($src);

            if (($width * $height) > self::MAX_PIXELS) {
                return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'exceeds_pixel_budget']));
            }

            if ($width < 80 || $height < 80) {
                return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'too_small']));
            }

            imagepalettetotruecolor($src);

            $aw = min(380, $width);
            $ah = max(1, (int) round($height * ($aw / $width)));
            if ($ah < 40) {
                return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'too_small']));
            }

            $ink = $this->buildAdaptiveInkMap($src, $width, $height, $aw, $ah);
            if ($ink === null) {
                return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'insufficient_ink']));
            }

            // Pass 1: estimate band curvature polynomials on the small adaptive ink grid.
            $pass1 = $this->estimateField($ink, $aw, $ah, $stripCount, 12, $maxRatio);
            if ($pass1 === null) {
                return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'insufficient_ink']));
            }

            [$polys1, $centersY1] = $pass1;

            // Pass 2: warp only the small ink grid and solve for residual curvature.
            $warpedInk = $this->warpInkGrid($ink, $aw, $ah, $polys1, $centersY1, $maxRatio);
            $pass2 = $this->estimateField($warpedInk, $aw, $ah, $stripCount, 6, $maxRatio);
            unset($ink, $warpedInk);

            $polys2 = $pass2 !== null ? $pass2[0] : [];
            $centersY2 = $pass2 !== null ? $pass2[1] : [];

            $maxShiftNorm = $this->measureMaxShift($polys1, $centersY1, $polys2, $centersY2, $maxRatio);
            $maxShiftPx = $maxShiftNorm * $height;

            if ($maxShiftPx < self::MIN_APPLY_SHIFT_PX) {
                return $next($context->withStage('book_spine_curvature', [
                    'applied' => false,
                    'column_bands' => $stripCount,
                    'max_shift_px' => round($maxShiftPx, 2),
                ]));
            }

            $dst = imagecreatetruecolor($width, $height);
            if (! $dst instanceof \GdImage) {
                return $next($context->withStage('book_spine_curvature', ['applied' => false, 'reason' => 'canvas_failed']));
            }

            try {
                $bgRgb = $this->samplePaperColor($src, $width, $height);
                $this->applyVerticalBilinearWarp(
                    $src,
                    $dst,
                    $width,
                    $height,
                    $polys1,
                    $centersY1,
                    $polys2,
                    $centersY2,
                    $maxRatio,
                    $bgRgb,
                );

                $this->saveImage($dst, $context->imagePath, $context->mimeType);
                $applied = true;
            } finally {
                unset($dst);
            }
        } finally {
            unset($src);
        }

        return $next($context->withStage('book_spine_curvature', [
            'applied' => $applied,
            'column_bands' => $stripCount,
            'max_shift_px' => round($maxShiftPx, 2),
        ]));
    }

    /**
     * Downsample to an analysis grid and extract local adaptive text-stroke ink
     * via an integral image while suppressing dark borders and spine shadows.
     *
     * @return array<int, float>|null
     */
    private function buildAdaptiveInkMap(\GdImage $src, int $width, int $height, int $aw, int $ah): ?array
    {
        if ($aw < 1 || $ah < 1) {
            return null;
        }

        $small = imagecreatetruecolor($aw, $ah);
        if (! $small instanceof \GdImage) {
            return null;
        }

        $total = $aw * $ah;
        $luma = array_fill(0, $total, 0.0);
        $stride = $aw + 1;
        $integral = array_fill(0, ($ah + 1) * $stride, 0.0);

        try {
            imagecopyresampled($small, $src, 0, 0, 0, 0, $aw, $ah, $width, $height);

            for ($y = 0; $y < $ah; $y++) {
                $rowSum = 0.0;
                $rowOff = $y * $aw;
                $iiRowOff = ($y + 1) * $stride;
                $iiPrevOff = $y * $stride;

                for ($x = 0; $x < $aw; $x++) {
                    $rgb = imagecolorat($small, $x, $y);
                    $g = is_int($rgb)
                        ? (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF))
                        : 255.0;
                    $luma[$rowOff + $x] = $g;
                    $rowSum += $g;
                    $integral[$iiRowOff + $x + 1] = $integral[$iiPrevOff + $x + 1] + $rowSum;
                }
            }
        } finally {
            unset($small);
        }

        $r = self::ADAPTIVE_RADIUS;
        $marginFloor = min(self::DARK_MARGIN_FLOOR, max(40.0, $this->darkThreshold - 40.0));
        $ink = array_fill(0, $total, 0.0);
        $activePixels = 0;

        for ($y = 0; $y < $ah; $y++) {
            $y0 = max(0, $y - $r);
            $y1 = min($ah - 1, $y + $r);
            $boxH = $y1 - $y0 + 1;
            $rowOff = $y * $aw;
            $iiTop = $y0 * $stride;
            $iiBot = ($y1 + 1) * $stride;

            for ($x = 0; $x < $aw; $x++) {
                $x0 = max(0, $x - $r);
                $x1 = min($aw - 1, $x + $r);
                $sum = $integral[$iiBot + $x1 + 1]
                    - $integral[$iiTop + $x1 + 1]
                    - $integral[$iiBot + $x0]
                    + $integral[$iiTop + $x0];
                $localMean = $sum / ($boxH * ($x1 - $x0 + 1));

                if ($localMean < $marginFloor) {
                    continue;
                }

                $stroke = $localMean - $luma[$rowOff + $x] - self::INK_BIAS;
                if ($stroke > 0.0) {
                    $ink[$rowOff + $x] = $stroke > self::INK_CAP ? self::INK_CAP : $stroke;
                    $activePixels++;
                }
            }
        }

        if ($activePixels < max(20, (int) ($total * 0.002))) {
            return null;
        }

        return $ink;
    }

    /**
     * Estimate weighted quadratic displacement polynomials per horizontal band.
     *
     * @param  array<int, float>  $ink
     * @return array{0: list<array{0: float, 1: float, 2: float}>, 1: list<float>}|null
     */
    private function estimateField(
        array $ink,
        int $aw,
        int $ah,
        int $stripCount,
        int $maxLag,
        float $maxRatio,
    ): ?array {
        $xMin = self::X_MARGIN_START * $aw;
        $xMax = self::X_MARGIN_END * $aw;
        $step = ($xMax - $xMin) / ($stripCount - 1);
        $halfWin = max(4.0, $step * 0.9);
        $mid = intdiv($stripCount, 2);

        /** @var list<array{0: float, 1: float, 2: float}> $polys */
        $polys = [];
        /** @var list<float> $centersY */
        $centersY = [];

        foreach (self::VERTICAL_BANDS as [$yf0, $yf1]) {
            $yStart = max(0, (int) floor($yf0 * $ah));
            $yEnd = min($ah, (int) ceil($yf1 * $ah));
            $bandH = $yEnd - $yStart;
            if ($bandH < 12) {
                continue;
            }

            /** @var list<list<float>> $profiles */
            $profiles = [];
            /** @var list<float> $normXs */
            $normXs = [];
            /** @var list<float> $energies */
            $energies = [];
            $maxEnergy = 0.0;

            for ($s = 0; $s < $stripCount; $s++) {
                $cx = $xMin + ($s * $step);
                $sx0 = max(0, (int) floor($cx - $halfWin));
                $sx1 = min($aw - 1, (int) ceil($cx + $halfWin));
                $profile = [];
                $energy = 0.0;

                for ($by = 0; $by < $bandH; $by++) {
                    $rowOff = ($yStart + $by) * $aw;
                    $sum = 0.0;
                    for ($x = $sx0; $x <= $sx1; $x++) {
                        $sum += $ink[$rowOff + $x];
                    }
                    $profile[] = $sum;
                    $energy += $sum;
                }

                $profiles[] = $profile;
                $normXs[] = $cx / $aw;
                $energies[] = $energy;
                if ($energy > $maxEnergy) {
                    $maxEnergy = $energy;
                }
            }

            if ($maxEnergy < 1e-3) {
                continue;
            }

            $shifts = array_fill(0, $stripCount, 0.0);
            $scores = array_fill(0, $stripCount, 0.0);
            $scores[$mid] = $energies[$mid] > ($maxEnergy * 0.05) ? 1.0 : 0.0;

            // Accumulate pairwise lags outward from the center anchor strip.
            for ($s = $mid + 1; $s < $stripCount; $s++) {
                [$lag, $score] = $this->bestCorrelationLag($profiles[$s - 1], $profiles[$s], $maxLag);
                if ($score >= self::MIN_CORRELATION) {
                    $shifts[$s] = $shifts[$s - 1] + $lag;
                    $scores[$s] = $score;
                } else {
                    $shifts[$s] = $shifts[$s - 1];
                }
            }

            for ($s = $mid - 1; $s >= 0; $s--) {
                [$lag, $score] = $this->bestCorrelationLag($profiles[$s + 1], $profiles[$s], $maxLag);
                if ($score >= self::MIN_CORRELATION) {
                    $shifts[$s] = $shifts[$s + 1] + $lag;
                    $scores[$s] = $score;
                } else {
                    $shifts[$s] = $shifts[$s + 1];
                }
            }

            $weightedSum = 0.0;
            $weightTotal = 0.0;
            $weights = array_fill(0, $stripCount, 0.0);
            $activeStrips = 0;

            for ($s = 0; $s < $stripCount; $s++) {
                if ($scores[$s] <= 0.0 || $energies[$s] <= 1e-3) {
                    continue;
                }
                $weight = $scores[$s] * sqrt($energies[$s] / $maxEnergy);
                $weights[$s] = $weight;
                $weightedSum += $weight * $shifts[$s];
                $weightTotal += $weight;
                $activeStrips++;
            }

            if ($activeStrips < 3 || $weightTotal < 1e-6) {
                continue;
            }

            $meanShift = $weightedSum / $weightTotal;
            $samplesU = [];
            $samplesY = [];
            $samplesW = [];

            for ($s = 0; $s < $stripCount; $s++) {
                if ($weights[$s] <= 0.0) {
                    continue;
                }
                $normShift = ($shifts[$s] - $meanShift) / $ah;
                $samplesU[] = $normXs[$s] - 0.5;
                $samplesY[] = max(-$maxRatio, min($maxRatio, $normShift));
                $samplesW[] = $weights[$s];
            }

            $polys[] = $this->fitWeightedQuadratic($samplesU, $samplesY, $samplesW);
            $centersY[] = ($yf0 + $yf1) * 0.5;
        }

        if ($polys === []) {
            return null;
        }

        return [$polys, $centersY];
    }

    /**
     * Find sub-pixel lag maximizing normalized Pearson correlation between two
     * strip profiles where `curr[y + lag]` aligns with `prev[y]`.
     *
     * @param  list<float>  $prev
     * @param  list<float>  $curr
     * @return array{0: float, 1: float}
     */
    private function bestCorrelationLag(array $prev, array $curr, int $maxLag): array
    {
        $n = count($prev);
        $minOverlap = max(4, (int) ceil($n * self::MIN_OVERLAP_RATIO));
        $scores = [];
        $bestLag = 0;
        $bestScore = -1.0;

        for ($lag = -$maxLag; $lag <= $maxLag; $lag++) {
            $yStart = max(0, -$lag);
            $yEnd = min($n, $n - $lag);
            $overlap = $yEnd - $yStart;
            if ($overlap < $minOverlap) {
                continue;
            }

            $sumA = 0.0;
            $sumB = 0.0;
            for ($y = $yStart; $y < $yEnd; $y++) {
                $sumA += $prev[$y];
                $sumB += $curr[$y + $lag];
            }

            $meanA = $sumA / $overlap;
            $meanB = $sumB / $overlap;
            $cov = 0.0;
            $varA = 0.0;
            $varB = 0.0;

            for ($y = $yStart; $y < $yEnd; $y++) {
                $da = $prev[$y] - $meanA;
                $db = $curr[$y + $lag] - $meanB;
                $cov += $da * $db;
                $varA += $da * $da;
                $varB += $db * $db;
            }

            if ($varA < 1e-6 || $varB < 1e-6) {
                continue;
            }

            $score = $cov / sqrt($varA * $varB);
            $scores[$lag] = $score;
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestLag = $lag;
            }
        }

        if ($bestScore < 0.0) {
            return [0.0, 0.0];
        }

        $refinedLag = (float) $bestLag;
        if (isset($scores[$bestLag - 1], $scores[$bestLag + 1])) {
            $left = $scores[$bestLag - 1];
            $right = $scores[$bestLag + 1];
            $denom = $left - (2.0 * $bestScore) + $right;
            if (abs($denom) > 1e-12) {
                $delta = 0.5 * ($left - $right) / $denom;
                $refinedLag += max(-0.5, min(0.5, $delta));
            }
        }

        return [$refinedLag, $bestScore];
    }

    /**
     * Fit `a + b*u + c*u^2` via weighted normal equations with Gaussian elimination
     * and partial pivoting, falling back to linear or zero on singular systems.
     *
     * @param  list<float>  $us
     * @param  list<float>  $ys
     * @param  list<float>  $ws
     * @return array{0: float, 1: float, 2: float}
     */
    private function fitWeightedQuadratic(array $us, array $ys, array $ws): array
    {
        $n = count($us);
        $s0 = 0.0;
        $s1 = 0.0;
        $s2 = 0.0;
        $s3 = 0.0;
        $s4 = 0.0;
        $t0 = 0.0;
        $t1 = 0.0;
        $t2 = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $u = $us[$i];
            $y = $ys[$i];
            $w = $ws[$i];
            $u2 = $u * $u;
            $s0 += $w;
            $s1 += $w * $u;
            $s2 += $w * $u2;
            $s3 += $w * $u2 * $u;
            $s4 += $w * $u2 * $u2;
            $t0 += $w * $y;
            $t1 += $w * $u * $y;
            $t2 += $w * $u2 * $y;
        }

        $quad = $this->solveLinearSystem([
            [$s0, $s1, $s2, $t0],
            [$s1, $s2, $s3, $t1],
            [$s2, $s3, $s4, $t2],
        ]);

        if ($quad !== null) {
            return [$quad[0], $quad[1], $quad[2]];
        }

        $linear = $this->solveLinearSystem([
            [$s0, $s1, $t0],
            [$s1, $s2, $t1],
        ]);

        if ($linear !== null) {
            return [$linear[0], $linear[1], 0.0];
        }

        return [0.0, 0.0, 0.0];
    }

    /**
     * Solve an N x N augmented linear system with partial pivoting.
     *
     * @param  list<list<float>>  $aug
     * @return list<float>|null
     */
    private function solveLinearSystem(array $aug): ?array
    {
        $n = count($aug);

        for ($col = 0; $col < $n; $col++) {
            $pivotRow = $col;
            $maxAbs = abs($aug[$col][$col]);
            for ($row = $col + 1; $row < $n; $row++) {
                $candidate = abs($aug[$row][$col]);
                if ($candidate > $maxAbs) {
                    $maxAbs = $candidate;
                    $pivotRow = $row;
                }
            }

            if ($maxAbs < 1e-10) {
                return null;
            }

            if ($pivotRow !== $col) {
                $tmp = $aug[$col];
                $aug[$col] = $aug[$pivotRow];
                $aug[$pivotRow] = $tmp;
            }

            $pivot = $aug[$col][$col];
            for ($row = $col + 1; $row < $n; $row++) {
                $factor = $aug[$row][$col] / $pivot;
                for ($k = $col; $k <= $n; $k++) {
                    $aug[$row][$k] -= $factor * $aug[$col][$k];
                }
            }
        }

        $sol = array_fill(0, $n, 0.0);
        for ($row = $n - 1; $row >= 0; $row--) {
            $sum = $aug[$row][$n];
            for ($k = $row + 1; $k < $n; $k++) {
                $sum -= $aug[$row][$k] * $sol[$k];
            }
            $sol[$row] = $sum / $aug[$row][$row];
        }

        return array_values($sol);
    }

    /**
     * Warp the small adaptive ink grid using Pass 1 polynomials before Pass 2.
     *
     * @param  array<int, float>  $ink
     * @param  list<array{0: float, 1: float, 2: float}>  $polys
     * @param  list<float>  $centersY
     * @return array<int, float>
     */
    private function warpInkGrid(
        array $ink,
        int $aw,
        int $ah,
        array $polys,
        array $centersY,
        float $maxRatio,
    ): array {
        $warped = array_fill(0, $aw * $ah, 0.0);
        $maxY = $ah - 1;

        for ($x = 0; $x < $aw; $x++) {
            $nx = ($x + 0.5) / $aw;
            $bandVals = $this->evalBandPolys($polys, $nx);

            for ($y = 0; $y < $ah; $y++) {
                $ny = ($y + 0.5) / $ah;
                $disp = max(-$maxRatio, min($maxRatio, $this->interpolateBands($bandVals, $centersY, $ny)));
                $sy = $y + ($disp * $ah);
                if ($sy < 0.0 || $sy > $maxY) {
                    continue;
                }

                $y0 = (int) floor($sy);
                $y1 = min($maxY, $y0 + 1);
                $frac = $sy - $y0;
                $warped[($y * $aw) + $x] = ($ink[($y0 * $aw) + $x] * (1.0 - $frac)) + ($ink[($y1 * $aw) + $x] * $frac);
            }
        }

        return $warped;
    }

    /**
     * @param  list<array{0: float, 1: float, 2: float}>  $polys1
     * @param  list<float>  $centersY1
     * @param  list<array{0: float, 1: float, 2: float}>  $polys2
     * @param  list<float>  $centersY2
     */
    private function measureMaxShift(
        array $polys1,
        array $centersY1,
        array $polys2,
        array $centersY2,
        float $maxRatio,
    ): float {
        $maxShift = 0.0;
        $stepsX = 32;
        $stepsY = 20;

        for ($ix = 0; $ix <= $stepsX; $ix++) {
            $nx = self::X_MARGIN_START + ((self::X_MARGIN_END - self::X_MARGIN_START) * ($ix / $stepsX));
            $vals1 = $this->evalBandPolys($polys1, $nx);
            $vals2 = $polys2 !== [] ? $this->evalBandPolys($polys2, $nx) : [];

            for ($iy = 0; $iy <= $stepsY; $iy++) {
                $ny = $iy / $stepsY;
                $d1 = $this->interpolateBands($vals1, $centersY1, $ny);
                $d2 = $vals2 !== [] ? $this->interpolateBands($vals2, $centersY2, $ny) : 0.0;
                $total = max(-$maxRatio, min($maxRatio, $d1 + $d2));
                $abs = abs($total);
                if ($abs > $maxShift) {
                    $maxShift = $abs;
                }
            }
        }

        return $maxShift;
    }

    /**
     * Apply a single full-resolution vertical bilinear warp pass directly from `$src` to `$dst`.
     *
     * @param  list<array{0: float, 1: float, 2: float}>  $polys1
     * @param  list<float>  $centersY1
     * @param  list<array{0: float, 1: float, 2: float}>  $polys2
     * @param  list<float>  $centersY2
     */
    private function applyVerticalBilinearWarp(
        \GdImage $src,
        \GdImage $dst,
        int $width,
        int $height,
        array $polys1,
        array $centersY1,
        array $polys2,
        array $centersY2,
        float $maxRatio,
        int $bgRgb,
    ): void {
        $maxY = $height - 1;
        $hasPass2 = $polys2 !== [];

        // Precompute band interpolation indices/weights per row to keep the inner pixel loop tight.
        $idx1 = [];
        $t1 = [];
        $idx2 = [];
        $t2 = [];
        for ($y = 0; $y < $height; $y++) {
            $ny = ($y + 0.5) / $height;
            [$i1, $w1] = $this->bandBlend($centersY1, $ny);
            $idx1[] = $i1;
            $t1[] = $w1;
            if ($hasPass2) {
                [$i2, $w2] = $this->bandBlend($centersY2, $ny);
                $idx2[] = $i2;
                $t2[] = $w2;
            }
        }

        $maxShiftPx = $maxRatio * $height;

        for ($x = 0; $x < $width; $x++) {
            $nx = ($x + 0.5) / $width;
            $vals1 = $this->evalBandPolys($polys1, $nx);
            $vals2 = $hasPass2 ? $this->evalBandPolys($polys2, $nx) : [];

            for ($y = 0; $y < $height; $y++) {
                $i1 = $idx1[$y];
                $w1 = $t1[$y];
                $d1 = ($vals1[$i1] * (1.0 - $w1)) + ($vals1[$i1 + 1] * $w1);
                $d2 = 0.0;
                if ($hasPass2) {
                    $i2 = $idx2[$y];
                    $w2 = $t2[$y];
                    $d2 = ($vals2[$i2] * (1.0 - $w2)) + ($vals2[$i2 + 1] * $w2);
                }

                $shiftPx = ($d1 + $d2) * $height;
                if ($shiftPx > $maxShiftPx) {
                    $shiftPx = $maxShiftPx;
                } elseif ($shiftPx < -$maxShiftPx) {
                    $shiftPx = -$maxShiftPx;
                }

                $sy = $y + $shiftPx;
                if ($sy < 0.0 || $sy > $maxY) {
                    imagesetpixel($dst, $x, $y, $bgRgb);

                    continue;
                }

                $y0 = (int) floor($sy);
                $y1 = $y0 < $maxY ? $y0 + 1 : $maxY;
                $frac = $sy - $y0;
                $inv = 1.0 - $frac;

                $c0 = imagecolorat($src, $x, $y0);
                $c1 = imagecolorat($src, $x, $y1);
                if (! is_int($c0) || ! is_int($c1)) {
                    imagesetpixel($dst, $x, $y, $bgRgb);

                    continue;
                }

                $r = (int) round((((($c0 >> 16) & 0xFF) * $inv) + ((($c1 >> 16) & 0xFF) * $frac)));
                $g = (int) round((((($c0 >> 8) & 0xFF) * $inv) + ((($c1 >> 8) & 0xFF) * $frac)));
                $b = (int) round(((($c0 & 0xFF) * $inv) + (($c1 & 0xFF) * $frac)));

                imagesetpixel($dst, $x, $y, ($r << 16) | ($g << 8) | $b);
            }
        }
    }

    /**
     * Evaluate all band quadratic polynomials at normalized horizontal position `$nx`.
     *
     * @param  list<array{0: float, 1: float, 2: float}>  $polys
     * @return list<float>
     */
    private function evalBandPolys(array $polys, float $nx): array
    {
        $u = $nx - 0.5;
        $u2 = $u * $u;
        $values = [];
        foreach ($polys as [$a, $b, $c]) {
            $values[] = $a + ($b * $u) + ($c * $u2);
        }

        // Duplicate final value so `$vals[$i + 1]` is always valid without branching in inner loops.
        $values[] = $values[count($values) - 1];

        return $values;
    }

    /**
     * @param  list<float>  $centersY
     * @return array{0: int, 1: float}
     */
    private function bandBlend(array $centersY, float $ny): array
    {
        $last = count($centersY) - 1;
        if ($last <= 0 || $ny <= $centersY[0]) {
            return [0, 0.0];
        }

        if ($ny >= $centersY[$last]) {
            return [$last, 0.0];
        }

        for ($k = 0; $k < $last; $k++) {
            $c0 = $centersY[$k];
            $c1 = $centersY[$k + 1];
            if ($ny <= $c1) {
                $span = $c1 - $c0;

                return [$k, $span > 1e-6 ? ($ny - $c0) / $span : 0.0];
            }
        }

        return [$last, 0.0];
    }

    /**
     * @param  list<float>  $bandVals
     * @param  list<float>  $centersY
     */
    private function interpolateBands(array $bandVals, array $centersY, float $ny): float
    {
        [$idx, $t] = $this->bandBlend($centersY, $ny);

        return ($bandVals[$idx] * (1.0 - $t)) + ($bandVals[$idx + 1] * $t);
    }

    /**
     * Sample the paper background color using the median-luminance pixel from
     * inner top-center margin candidates.
     */
    private function samplePaperColor(\GdImage $src, int $width, int $height): int
    {
        $y = max(0, min($height - 1, (int) ($height * 0.02)));
        $candidates = [];

        foreach ([0.35, 0.45, 0.50, 0.55, 0.65] as $xf) {
            $x = max(0, min($width - 1, (int) ($width * $xf)));
            $rgb = imagecolorat($src, $x, $y);
            if (! is_int($rgb)) {
                continue;
            }
            $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
            $candidates[] = [$luma, $rgb & 0xFFFFFF];
        }

        if ($candidates === []) {
            return 0xFFFFFF;
        }

        usort($candidates, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $candidates[intdiv(count($candidates), 2)][1];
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
