<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Layout;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\CroppedFigure;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;

/**
 * Detects dense non-text graphical regions excluding recognized word bounding boxes
 * and optionally crops them into PNG files returning CroppedFigure DTOs.
 *
 * @api
 */
final class FigureCropper
{
    /**
     * Detect graphical figure candidates without writing files.
     *
     * @return list<CroppedFigure>
     */
    public function detect(
        string $imagePath,
        OcrPageResult $page,
        float $minAreaRatio = 0.015,
        float $minDensity = 0.08,
    ): array {
        $boxes = $this->findFigureBoxes($imagePath, $page, $minAreaRatio, $minDensity);
        $figures = [];

        foreach ($boxes as $index => $bbox) {
            $figures[] = new CroppedFigure(
                id: sprintf('p%d_fig_%d', $page->pageNumber, $index + 1),
                page: $page->pageNumber,
                bbox: $bbox,
                mimeType: 'image/png',
            );
        }

        return $figures;
    }

    /**
     * Detect figures and crop each region into PNG files inside the target directory.
     *
     * @return list<array{figure: CroppedFigure, path: string}>
     */
    public function cropToDirectory(
        string $imagePath,
        OcrPageResult $page,
        string $outputDirectory,
        float $minAreaRatio = 0.015,
        float $minDensity = 0.08,
    ): array {
        if ($outputDirectory === '' || str_contains($outputDirectory, "\0")) {
            throw new SecurityViolationException('Invalid figure output directory.', 'figure_invalid_directory');
        }

        if (! extension_loaded('gd') || ! is_file($imagePath)) {
            return [];
        }

        $boxes = $this->findFigureBoxes($imagePath, $page, $minAreaRatio, $minDensity);
        if ($boxes === []) {
            return [];
        }

        if (! is_dir($outputDirectory) && ! @mkdir($outputDirectory, 0700, true) && ! is_dir($outputDirectory)) {
            throw new SecurityViolationException('Unable to create figure output directory.', 'figure_dir_unavailable');
        }

        $resolvedDir = realpath($outputDirectory);
        if ($resolvedDir === false) {
            throw new SecurityViolationException('Unable to resolve figure output directory.', 'figure_dir_unavailable');
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return [];
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return [];
        }

        $results = [];

        try {
            $imgW = imagesx($src);
            $imgH = imagesy($src);

            foreach ($boxes as $index => $bbox) {
                $px = $bbox->clamp()->toPixels($imgW, $imgH);
                $cropW = max(1, min($imgW - $px['x'], $px['w']));
                $cropH = max(1, min($imgH - $px['y'], $px['h']));

                $canvas = imagecreatetruecolor($cropW, $cropH);
                if (! $canvas instanceof \GdImage) {
                    continue;
                }

                $id = sprintf('p%d_fig_%d', $page->pageNumber, $index + 1);
                $targetPath = rtrim($resolvedDir, '\\/').DIRECTORY_SEPARATOR.$id.'.png';

                try {
                    imagecopy($canvas, $src, 0, 0, $px['x'], $px['y'], $cropW, $cropH);
                    if (@imagepng($canvas, $targetPath, 6)) {
                        if (PHP_OS_FAMILY !== 'Windows') {
                            @chmod($targetPath, 0600);
                        }

                        $results[] = [
                            'figure' => new CroppedFigure(
                                id: $id,
                                page: $page->pageNumber,
                                bbox: $bbox,
                                mimeType: 'image/png',
                            ),
                            'path' => $targetPath,
                        ];
                    }
                } finally {
                    unset($canvas);
                }
            }
        } finally {
            unset($src);
        }

        return $results;
    }

    /**
     * @return list<BoundingBox>
     */
    private function findFigureBoxes(
        string $imagePath,
        OcrPageResult $page,
        float $minAreaRatio,
        float $minDensity,
    ): array {
        if (! extension_loaded('gd') || ! is_file($imagePath)) {
            return [];
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return [];
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            return [];
        }

        try {
            $srcW = imagesx($src);
            $srcH = imagesy($src);
            if ($srcW < 40 || $srcH < 40) {
                return [];
            }

            $gridW = min(240, $srcW);
            $scale = $gridW / $srcW;
            $gridH = max(32, (int) round($srcH * $scale));

            $thumb = imagecreatetruecolor($gridW, $gridH);
            if (! $thumb instanceof \GdImage) {
                return [];
            }

            $mask = array_fill(0, $gridH, array_fill(0, $gridW, false));
            try {
                imagecopyresampled($thumb, $src, 0, 0, 0, 0, $gridW, $gridH, $srcW, $srcH);

                for ($y = 0; $y < $gridH; $y++) {
                    for ($x = 0; $x < $gridW; $x++) {
                        $rgb = imagecolorat($thumb, $x, $y);
                        if (! is_int($rgb)) {
                            continue;
                        }
                        $r = ($rgb >> 16) & 0xFF;
                        $g = ($rgb >> 8) & 0xFF;
                        $b = $rgb & 0xFF;
                        $luma = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                        $spread = max($r, $g, $b) - min($r, $g, $b);
                        // Capture both dark graphic strokes and saturated non-white imagery.
                        $mask[$y][$x] = $luma < 195.0 || $spread > 32;
                    }
                }
            } finally {
                unset($thumb);
            }
        } finally {
            unset($src);
        }

        // Mask out recognized word bboxes (with slight padding) so prose blocks are excluded.
        foreach ($page->words as $word) {
            $px = $word->bbox->clamp()->toPixels($gridW, $gridH);
            $x1 = max(0, $px['x'] - 2);
            $y1 = max(0, $px['y'] - 2);
            $x2 = min($gridW - 1, $px['x'] + $px['w'] + 2);
            $y2 = min($gridH - 1, $px['y'] + $px['h'] + 2);
            for ($y = $y1; $y <= $y2; $y++) {
                for ($x = $x1; $x <= $x2; $x++) {
                    $mask[$y][$x] = false;
                }
            }
        }

        $normalizedMask = [];
        foreach ($mask as $row) {
            $normalizedMask[] = array_values($row);
        }
        unset($mask);

        $closed = $this->dilateOnce($normalizedMask, $gridW, $gridH);
        unset($normalizedMask);

        $visited = array_fill(0, $gridH, array_fill(0, $gridW, false));
        $totalCells = max(1, $gridW * $gridH);
        $boxes = [];

        for ($sy = 0; $sy < $gridH; $sy++) {
            for ($sx = 0; $sx < $gridW; $sx++) {
                if (! $closed[$sy][$sx] || $visited[$sy][$sx]) {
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
                        if ($nx >= 0 && $nx < $gridW && $ny >= 0 && $ny < $gridH && $closed[$ny][$nx] && ! $visited[$ny][$nx]) {
                            $visited[$ny][$nx] = true;
                            $stack->push([$nx, $ny]);
                        }
                    }
                }

                $bw = $maxX - $minX + 1;
                $bh = $maxY - $minY + 1;
                $boxAreaRatio = ($bw * $bh) / $totalCells;
                $density = $area / max(1, $bw * $bh);

                if ($boxAreaRatio < $minAreaRatio || $density < $minDensity) {
                    continue;
                }

                // Skip ultra-thin decorative divider lines.
                if ($bw < 8 || $bh < 8) {
                    continue;
                }

                $aspect = $bw / max(1, $bh);
                if ($aspect > 12.0 || $aspect < 0.08) {
                    continue;
                }

                $boxes[] = BoundingBox::fromPixels((float) $minX, (float) $minY, (float) $bw, (float) $bh, $gridW, $gridH);
            }
        }

        unset($closed, $visited);

        usort($boxes, static function (BoundingBox $a, BoundingBox $b): int {
            $yDiff = $a->y <=> $b->y;

            return abs($a->y - $b->y) < 0.04 ? ($a->x <=> $b->x) : $yDiff;
        });

        return $boxes;
    }

    /**
     * @param  list<list<bool>>  $mask
     * @return list<list<bool>>
     */
    private function dilateOnce(array $mask, int $width, int $height): array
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
