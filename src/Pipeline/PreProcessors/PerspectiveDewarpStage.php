<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * 4-point projective perspective dewarp stage using Imagick when installed or a pure-GD
 * inverse homography warp with bilinear interpolation as fallback.
 *
 * Expects `overrides['corners']` or `overrides['quad']` as four `[x, y]` points ordered
 * clockwise from top-left with normalized coordinates in `[0..1]`.
 *
 * @api
 */
final class PerspectiveDewarpStage implements PreProcessStage
{
    private const int GD_MAX_SIDE = 2048;

    private const float GD_MAX_PIXELS = 4_000_000.0;

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        $rawQuad = $context->overrides['corners'] ?? $context->overrides['quad'] ?? null;
        if ($rawQuad === null) {
            return $next($context->withStage('perspective_dewarp', [
                'applied' => false,
                'reason' => 'no_quad_provided',
            ]));
        }

        $quad = $this->extractQuad($rawQuad);

        if ($quad === null) {
            return $next($context->withStage('perspective_dewarp', [
                'applied' => false,
                'reason' => 'invalid_quad',
            ]));
        }

        $info = @getimagesize($context->imagePath);
        if (! is_array($info) || $info[0] <= 0 || $info[1] <= 0) {
            return $next($context->withStage('perspective_dewarp', ['applied' => false, 'reason' => 'invalid_image']));
        }

        $srcW = $info[0];
        $srcH = $info[1];

        $pts = [];
        foreach ($quad as [$x, $y]) {
            $pts[] = [$x * $srcW, $y * $srcH];
        }

        // Destination rectangle dimensions from opposite edge lengths.
        $topW = hypot($pts[1][0] - $pts[0][0], $pts[1][1] - $pts[0][1]);
        $botW = hypot($pts[2][0] - $pts[3][0], $pts[2][1] - $pts[3][1]);
        $leftH = hypot($pts[3][0] - $pts[0][0], $pts[3][1] - $pts[0][1]);
        $rightH = hypot($pts[2][0] - $pts[1][0], $pts[2][1] - $pts[1][1]);

        $dstW = max(16, min(6000, (int) round(max($topW, $botW))));
        $dstH = max(16, min(6000, (int) round(max($leftH, $rightH))));

        $finalW = $dstW;
        $finalH = $dstH;
        $applied = $this->warpWithImagick($context->imagePath, $pts, $dstW, $dstH);

        if (! $applied) {
            [$gdW, $gdH] = $this->capGdDimensions($dstW, $dstH);
            $applied = $this->warpWithGd($context->imagePath, $context->mimeType, $pts, $gdW, $gdH);
            $finalW = $gdW;
            $finalH = $gdH;
        }

        if (! $applied) {
            return $next($context->withStage('perspective_dewarp', [
                'applied' => false,
                'reason' => 'warp_failed',
            ]));
        }

        return $next(
            $context
                ->withImagePath($context->imagePath, $finalW, $finalH)
                ->withStage('perspective_dewarp', [
                    'applied' => true,
                    'width' => $finalW,
                    'height' => $finalH,
                ]),
        );
    }

    /**
     * @return list<array{0: float, 1: float}>|null
     */
    private function extractQuad(mixed $raw): ?array
    {
        if (! is_array($raw) || count($raw) !== 4) {
            return null;
        }

        $quad = [];
        foreach ($raw as $point) {
            if (! is_array($point)) {
                return null;
            }

            $x = $point['x'] ?? $point[0] ?? null;
            $y = $point['y'] ?? $point[1] ?? null;

            if (! (is_int($x) || is_float($x) || is_numeric($x)) || ! (is_int($y) || is_float($y) || is_numeric($y))) {
                return null;
            }

            $fx = (float) $x;
            $fy = (float) $y;

            if (! is_finite($fx) || ! is_finite($fy) || $fx < 0.0 || $fx > 1.0 || $fy < 0.0 || $fy > 1.0) {
                return null;
            }

            $quad[] = [$fx, $fy];
        }

        return $quad;
    }

    /**
     * @return array{0: int<1, max>, 1: int<1, max>}
     */
    private function capGdDimensions(int $width, int $height): array
    {
        $scale = 1.0;
        $maxSide = max($width, $height);

        if ($maxSide > self::GD_MAX_SIDE) {
            $scale = min($scale, self::GD_MAX_SIDE / $maxSide);
        }

        $pixels = (float) $width * (float) $height;
        if ($pixels > self::GD_MAX_PIXELS) {
            $scale = min($scale, sqrt(self::GD_MAX_PIXELS / $pixels));
        }

        if ($scale < 1.0) {
            $width = max(16, (int) floor($width * $scale));
            $height = max(16, (int) floor($height * $scale));
        }

        return [max(16, $width), max(16, $height)];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $srcPts
     */
    private function warpWithImagick(string $path, array $srcPts, int $dstW, int $dstH): bool
    {
        if (! extension_loaded('imagick') || ! class_exists('Imagick')) {
            return false;
        }

        $imagick = null;
        try {
            $reflection = new \ReflectionClass('Imagick');
            $imagick = $reflection->newInstance($path);
            $distortion = $reflection->getConstant('DISTORTION_PERSPECTIVE');

            if (! is_int($distortion)) {
                return false;
            }

            $controlPoints = [
                $srcPts[0][0], $srcPts[0][1], 0.0, 0.0,
                $srcPts[1][0], $srcPts[1][1], (float) ($dstW - 1), 0.0,
                $srcPts[2][0], $srcPts[2][1], (float) ($dstW - 1), (float) ($dstH - 1),
                $srcPts[3][0], $srcPts[3][1], 0.0, (float) ($dstH - 1),
            ];

            $reflection->getMethod('distortImage')->invoke($imagick, $distortion, $controlPoints, true);
            $reflection->getMethod('cropImage')->invoke($imagick, $dstW, $dstH, 0, 0);
            $reflection->getMethod('setImagePage')->invoke($imagick, $dstW, $dstH, 0, 0);
            $reflection->getMethod('writeImage')->invoke($imagick, $path);

            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            if (is_object($imagick)) {
                $imagick->clear();
                unset($imagick);
            }
        }
    }

    /**
     * Pure-GD inverse homography projective warp with bilinear pixel sampling.
     *
     * @param  list<array{0: float, 1: float}>  $srcPts
     * @param  int<1, max>  $dstW
     * @param  int<1, max>  $dstH
     */
    private function warpWithGd(string $path, string $mimeType, array $srcPts, int $dstW, int $dstH): bool
    {
        if (! extension_loaded('gd')) {
            return false;
        }

        $dstPts = [
            [0.0, 0.0],
            [(float) ($dstW - 1), 0.0],
            [(float) ($dstW - 1), (float) ($dstH - 1)],
            [0.0, (float) ($dstH - 1)],
        ];

        $homography = $this->solveHomography($dstPts, $srcPts);
        if ($homography === null) {
            return false;
        }

        $bytes = @file_get_contents($path);
        if (! is_string($bytes) || $bytes === '') {
            return false;
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return false;
        }

        $dst = imagecreatetruecolor($dstW, $dstH);
        if (! $dst instanceof \GdImage) {
            unset($src);

            return false;
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);

        try {
            $white = imagecolorallocate($dst, 255, 255, 255);
            if (is_int($white)) {
                imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $white);
            }

            [$h0, $h1, $h2, $h3, $h4, $h5, $h6, $h7] = $homography;

            for ($y = 0; $y < $dstH; $y++) {
                $h1y = $h1 * $y + $h2;
                $h4y = $h4 * $y + $h5;
                $h7y = $h7 * $y + 1.0;

                for ($x = 0; $x < $dstW; $x++) {
                    $denom = ($h6 * $x) + $h7y;
                    if (abs($denom) < 1e-8) {
                        continue;
                    }

                    $sx = (($h0 * $x) + $h1y) / $denom;
                    $sy = (($h3 * $x) + $h4y) / $denom;

                    if ($sx < 0.0 || $sy < 0.0 || $sx >= $srcW - 1 || $sy >= $srcH - 1) {
                        continue;
                    }

                    $x0 = (int) floor($sx);
                    $y0 = (int) floor($sy);
                    $fx = $sx - $x0;
                    $fy = $sy - $y0;

                    $c00 = imagecolorat($src, $x0, $y0);
                    $c10 = imagecolorat($src, $x0 + 1, $y0);
                    $c01 = imagecolorat($src, $x0, $y0 + 1);
                    $c11 = imagecolorat($src, $x0 + 1, $y0 + 1);

                    if (! is_int($c00) || ! is_int($c10) || ! is_int($c01) || ! is_int($c11)) {
                        continue;
                    }

                    $r = (int) round(
                        ((1 - $fx) * (1 - $fy) * (($c00 >> 16) & 0xFF))
                        + ($fx * (1 - $fy) * (($c10 >> 16) & 0xFF))
                        + ((1 - $fx) * $fy * (($c01 >> 16) & 0xFF))
                        + ($fx * $fy * (($c11 >> 16) & 0xFF)),
                    );
                    $g = (int) round(
                        ((1 - $fx) * (1 - $fy) * (($c00 >> 8) & 0xFF))
                        + ($fx * (1 - $fy) * (($c10 >> 8) & 0xFF))
                        + ((1 - $fx) * $fy * (($c01 >> 8) & 0xFF))
                        + ($fx * $fy * (($c11 >> 8) & 0xFF)),
                    );
                    $b = (int) round(
                        ((1 - $fx) * (1 - $fy) * ($c00 & 0xFF))
                        + ($fx * (1 - $fy) * ($c10 & 0xFF))
                        + ((1 - $fx) * $fy * ($c01 & 0xFF))
                        + ($fx * $fy * ($c11 & 0xFF)),
                    );

                    imagesetpixel($dst, $x, $y, ($r << 16) | ($g << 8) | $b);
                }
            }

            return match (strtolower($mimeType)) {
                'image/jpeg' => imagejpeg($dst, $path, 92),
                'image/webp' => function_exists('imagewebp') ? imagewebp($dst, $path, 92) : imagepng($dst, $path, 6),
                default => imagepng($dst, $path, 6),
            };
        } finally {
            unset($dst, $src);
        }
    }

    /**
     * Solve 8x8 linear system mapping 4 destination corners to 4 source corners via Gaussian elimination.
     *
     * @param  list<array{0: float, 1: float}>  $from
     * @param  list<array{0: float, 1: float}>  $to
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float, 7: float}|null
     */
    private function solveHomography(array $from, array $to): ?array
    {
        $matrix = [];
        for ($i = 0; $i < 4; $i++) {
            [$x, $y] = $from[$i];
            [$u, $v] = $to[$i];

            $matrix[] = [$x, $y, 1.0, 0.0, 0.0, 0.0, -$u * $x, -$u * $y, $u];
            $matrix[] = [0.0, 0.0, 0.0, $x, $y, 1.0, -$v * $x, -$v * $y, $v];
        }

        // Gaussian elimination with partial pivoting.
        for ($col = 0; $col < 8; $col++) {
            $pivotRow = $col;
            $maxVal = abs($matrix[$col][$col]);

            for ($row = $col + 1; $row < 8; $row++) {
                $val = abs($matrix[$row][$col]);
                if ($val > $maxVal) {
                    $maxVal = $val;
                    $pivotRow = $row;
                }
            }

            if ($maxVal < 1e-10) {
                return null;
            }

            if ($pivotRow !== $col) {
                $tmp = $matrix[$col];
                $matrix[$col] = $matrix[$pivotRow];
                $matrix[$pivotRow] = $tmp;
            }

            $pivot = $matrix[$col][$col];
            for ($k = $col; $k <= 8; $k++) {
                $matrix[$col][$k] /= $pivot;
            }

            for ($row = 0; $row < 8; $row++) {
                if ($row === $col) {
                    continue;
                }

                $factor = $matrix[$row][$col];
                for ($k = $col; $k <= 8; $k++) {
                    $matrix[$row][$k] -= $factor * $matrix[$col][$k];
                }
            }
        }

        return [
            $matrix[0][8],
            $matrix[1][8],
            $matrix[2][8],
            $matrix[3][8],
            $matrix[4][8],
            $matrix[5][8],
            $matrix[6][8],
            $matrix[7][8],
        ];
    }
}
