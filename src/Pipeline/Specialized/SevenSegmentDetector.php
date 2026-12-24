<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

use Phoenixpev\Anagnosis\Data\BoundingBox;

/**
 * Heuristic pure-PHP GD 7-segment LCD/LED display readout classifier mapping
 * active segment bitmasks (a=1, b=2, c=4, d=8, e=16, f=32, g=64) to characters.
 *
 * @api
 */
final class SevenSegmentDetector
{
    private const int MAX_PIXELS = 50_000_000;

    private const int MAX_ROI_WIDTH = 600;

    private const int MAX_ROI_HEIGHT = 200;

    /**
     * Bit order: a=top(1), b=top-right(2), c=bottom-right(4), d=bottom(8),
     * e=bottom-left(16), f=top-left(32), g=middle(64).
     *
     * @var array<int, string>
     */
    private const array MASK_MAP = [
        0b0111111 => '0',
        0b0000110 => '1',
        0b1011011 => '2',
        0b1001111 => '3',
        0b1100110 => '4',
        0b1101101 => '5',
        0b1111101 => '6',
        0b0000111 => '7',
        0b1111111 => '8',
        0b1101111 => '9',
        0b1000000 => '-',
        0b1111001 => 'E',
        0b1110110 => 'H',
        0b0111000 => 'L',
        0b1110011 => 'P',
        0b0111110 => 'U',
    ];

    /**
     * @return array{
     *     text: string,
     *     confidence: float,
     *     polarity: 'dark_on_light'|'light_on_dark',
     *     segments: list<array{char: string, mask: int, bbox: array{x: float, y: float, w: float, h: float}, confidence: float}>
     * }
     */
    public function detect(string $imagePath, BoundingBox $bbox): array
    {
        $empty = [
            'text' => '',
            'confidence' => 0.0,
            'polarity' => 'dark_on_light',
            'segments' => [],
        ];

        if (! extension_loaded('gd') || ! is_file($imagePath)) {
            return $empty;
        }

        $info = @getimagesize($imagePath);
        if (is_array($info) && $info[0] > 0 && $info[1] > 0 && ($info[0] * $info[1]) > self::MAX_PIXELS) {
            return $empty;
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $empty;
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $empty;
        }

        try {
            $imgW = imagesx($image);
            $imgH = imagesy($image);
            if (($imgW * $imgH) > self::MAX_PIXELS) {
                return $empty;
            }

            imagepalettetotruecolor($image);
            $px = $bbox->clamp()->toPixels($imgW, $imgH);

            $x1 = max(0, min($imgW - 1, $px['x']));
            $y1 = max(0, min($imgH - 1, $px['y']));
            $x2 = max($x1, min($imgW - 1, $px['x'] + max(1, $px['w']) - 1));
            $y2 = max($y1, min($imgH - 1, $px['y'] + max(1, $px['h']) - 1));

            $roiW = $x2 - $x1 + 1;
            $roiH = $y2 - $y1 + 1;
            if ($roiW < 5 || $roiH < 7) {
                return $empty;
            }

            $scale = min(1.0, self::MAX_ROI_WIDTH / $roiW, self::MAX_ROI_HEIGHT / $roiH);
            $gridW = max(1, (int) round($roiW * $scale));
            $gridH = max(1, (int) round($roiH * $scale));
            if ($gridW < 5 || $gridH < 7) {
                return $empty;
            }

            $borderSum = 0.0;
            $borderCount = 0;
            $grid = [];

            if ($scale < 1.0) {
                $canvas = imagecreatetruecolor($gridW, $gridH);
                if (! $canvas instanceof \GdImage) {
                    return $empty;
                }

                try {
                    imagecopyresampled($canvas, $image, 0, 0, $x1, $y1, $gridW, $gridH, $roiW, $roiH);

                    for ($y = 0; $y < $gridH; $y++) {
                        $row = [];
                        for ($x = 0; $x < $gridW; $x++) {
                            $rgb = imagecolorat($canvas, $x, $y);
                            $luma = is_int($rgb)
                                ? (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF))
                                : 255.0;
                            $row[] = $luma;
                            if ($y === 0 || $y === $gridH - 1 || $x === 0 || $x === $gridW - 1) {
                                $borderSum += $luma;
                                $borderCount++;
                            }
                        }
                        $grid[] = $row;
                    }
                } finally {
                    unset($canvas);
                }
            } else {
                for ($y = 0; $y < $gridH; $y++) {
                    $row = [];
                    for ($x = 0; $x < $gridW; $x++) {
                        $rgb = imagecolorat($image, $x1 + $x, $y1 + $y);
                        $luma = is_int($rgb)
                            ? (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF))
                            : 255.0;
                        $row[] = $luma;
                        if ($y === 0 || $y === $gridH - 1 || $x === 0 || $x === $gridW - 1) {
                            $borderSum += $luma;
                            $borderCount++;
                        }
                    }
                    $grid[] = $row;
                }
            }
        } finally {
            unset($image);
        }

        $bgMean = $borderSum / $borderCount;
        $polarity = $bgMean < 128.0 ? 'light_on_dark' : 'dark_on_light';

        $binary = [];
        $colCounts = array_fill(0, $gridW, 0);

        for ($y = 0; $y < $gridH; $y++) {
            $binaryRow = [];
            for ($x = 0; $x < $gridW; $x++) {
                $active = $polarity === 'light_on_dark'
                    ? $grid[$y][$x] > ($bgMean + 40.0)
                    : $grid[$y][$x] < ($bgMean - 40.0);
                $binaryRow[] = $active;
                if ($active) {
                    $colCounts[$x]++;
                }
            }
            $binary[] = $binaryRow;
        }
        unset($grid);

        $spans = $this->findHorizontalSpans(array_values($colCounts), $gridW);
        if ($spans === []) {
            return [
                'text' => '',
                'confidence' => 0.0,
                'polarity' => $polarity,
                'segments' => [],
            ];
        }

        $scaleX = $roiW / $gridW;
        $scaleY = $roiH / $gridH;
        $chars = [];
        $segments = [];
        $confSum = 0.0;

        foreach ($spans as [$sx1, $sx2]) {
            $cellW = $sx2 - $sx1 + 1;

            // Detect tight vertical bounds inside this column span.
            $sy1 = $gridH;
            $sy2 = -1;
            for ($y = 0; $y < $gridH; $y++) {
                for ($x = $sx1; $x <= $sx2; $x++) {
                    if ($binary[$y][$x]) {
                        if ($y < $sy1) {
                            $sy1 = $y;
                        }
                        if ($y > $sy2) {
                            $sy2 = $y;
                        }
                        break;
                    }
                }
            }

            if ($sy2 < $sy1) {
                continue;
            }

            $cellH = $sy2 - $sy1 + 1;
            $normBbox = BoundingBox::fromPixels(
                (float) $x1 + ($sx1 * $scaleX),
                (float) $y1 + ($sy1 * $scaleY),
                (float) ($cellW * $scaleX),
                (float) ($cellH * $scaleY),
                $imgW,
                $imgH,
            );

            // Detect small decimal point near the bottom baseline.
            if ($cellH <= max(3, (int) ceil($gridH * 0.28)) && $cellW <= max(3, (int) ceil($gridH * 0.28)) && $sy1 >= (int) floor($gridH * 0.65)) {
                $chars[] = '.';
                $segments[] = [
                    'char' => '.',
                    'mask' => 0,
                    'bbox' => $normBbox->toArray(),
                    'confidence' => 0.78,
                ];
                $confSum += 0.78;

                continue;
            }

            // Detect narrow '1' glyph rendered purely on the right edge (b+c).
            if (($cellW / max(1, $gridH)) < 0.26 && $cellH >= (int) floor($gridH * 0.50)) {
                $mask = 0b0000110;
                $chars[] = '1';
                $segments[] = [
                    'char' => '1',
                    'mask' => $mask,
                    'bbox' => $normBbox->toArray(),
                    'confidence' => 0.72,
                ];
                $confSum += 0.72;

                continue;
            }

            // Detect horizontal minus bar spanning mid-height.
            if ($cellH <= max(3, (int) ceil($gridH * 0.25)) && $sy1 >= (int) floor($gridH * 0.30) && $sy2 <= (int) ceil($gridH * 0.70)) {
                $chars[] = '-';
                $segments[] = [
                    'char' => '-',
                    'mask' => 0b1000000,
                    'bbox' => $normBbox->toArray(),
                    'confidence' => 0.75,
                ];
                $confSum += 0.75;

                continue;
            }

            [$mask, $cellConf] = $this->readMask($binary, $sx1, $sy1, $sx2, $sy2);
            $char = self::MASK_MAP[$mask] ?? $this->nearestChar($mask);
            $adjustedConf = isset(self::MASK_MAP[$mask]) ? $cellConf : round($cellConf * 0.55, 4);

            $chars[] = $char;
            $segments[] = [
                'char' => $char,
                'mask' => $mask,
                'bbox' => $normBbox->toArray(),
                'confidence' => $adjustedConf,
            ];
            $confSum += $adjustedConf;
        }

        unset($binary);

        return [
            'text' => implode('', $chars),
            'confidence' => $segments !== [] ? round($confSum / count($segments), 4) : 0.0,
            'polarity' => $polarity,
            'segments' => $segments,
        ];
    }

    /**
     * @param  list<int>  $colCounts
     * @return list<array{0: int, 1: int}>
     */
    private function findHorizontalSpans(array $colCounts, int $width): array
    {
        $spans = [];
        $x = 0;

        while ($x < $width) {
            if ($colCounts[$x] === 0) {
                $x++;

                continue;
            }

            $start = $x;
            while ($x < $width && $colCounts[$x] > 0) {
                $x++;
            }
            $spans[] = [$start, $x - 1];
        }

        return $spans;
    }

    /**
     * @param  list<list<bool>>  $binary
     * @return array{0: int, 1: float}
     */
    private function readMask(array $binary, int $x1, int $y1, int $x2, int $y2): array
    {
        $w = max(1, $x2 - $x1 + 1);
        $h = max(1, $y2 - $y1 + 1);

        // Relative sampling boxes [fx1, fy1, fx2, fy2, bit].
        $zones = [
            [0.22, 0.00, 0.78, 0.20, 1],   // a (top)
            [0.72, 0.12, 1.00, 0.48, 2],   // b (top-right)
            [0.72, 0.52, 1.00, 0.88, 4],   // c (bottom-right)
            [0.22, 0.80, 0.78, 1.00, 8],   // d (bottom)
            [0.00, 0.52, 0.28, 0.88, 16],  // e (bottom-left)
            [0.00, 0.12, 0.28, 0.48, 32],  // f (top-left)
            [0.22, 0.40, 0.78, 0.60, 64],  // g (middle)
        ];

        $mask = 0;
        $marginSum = 0.0;

        foreach ($zones as [$fx1, $fy1, $fx2, $fy2, $bit]) {
            $zx1 = max($x1, min($x2, $x1 + (int) floor($w * $fx1)));
            $zy1 = max($y1, min($y2, $y1 + (int) floor($h * $fy1)));
            $zx2 = max($zx1, min($x2, $x1 + (int) ceil($w * $fx2) - 1));
            $zy2 = max($zy1, min($y2, $y1 + (int) ceil($h * $fy2) - 1));

            $active = 0;
            $total = 0;
            for ($y = $zy1; $y <= $zy2; $y++) {
                for ($x = $zx1; $x <= $zx2; $x++) {
                    if ($binary[$y][$x]) {
                        $active++;
                    }
                    $total++;
                }
            }

            $ratio = $total > 0 ? ($active / $total) : 0.0;
            if ($ratio >= 0.35) {
                $mask |= $bit;
            }
            $marginSum += min(1.0, abs($ratio - 0.35) / 0.35);
        }

        return [$mask, round(max(0.1, min(1.0, $marginSum / 7.0)), 4)];
    }

    private function nearestChar(int $mask): string
    {
        $bestChar = '?';
        $bestDist = 8;

        foreach (self::MASK_MAP as $candidateMask => $char) {
            $xor = $mask ^ $candidateMask;
            $dist = substr_count(decbin($xor), '1');
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $bestChar = $char;
            }
        }

        return $bestDist <= 2 ? $bestChar : '?';
    }
}
