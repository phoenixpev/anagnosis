<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;

/**
 * Splits fixed-count boxed character ("comb") fields into equal normalized cells
 * for character-aligned parsing or per-cell GD cropping.
 *
 * @api
 */
final class CombFieldParser
{
    /**
     * @return list<BoundingBox>
     */
    public function splitCellBoxes(
        BoundingBox $fieldBbox,
        int $cellCount,
        float $innerInsetRatio = 0.12,
    ): array {
        if ($cellCount < 1 || $cellCount > 128) {
            throw new \InvalidArgumentException('Comb field cell count must be between 1 and 128.');
        }

        $box = $fieldBbox->clamp();
        $cellW = $box->w / $cellCount;
        $insetRatio = max(0.0, min(0.35, $innerInsetRatio));
        $padX = $cellW * $insetRatio;
        $padY = $box->h * $insetRatio;

        $cells = [];
        for ($i = 0; $i < $cellCount; $i++) {
            $cells[] = (new BoundingBox(
                x: $box->x + ($i * $cellW) + $padX,
                y: $box->y + $padY,
                w: max(0.0, $cellW - (2.0 * $padX)),
                h: max(0.0, $box->h - (2.0 * $padY)),
            ))->clamp();
        }

        return $cells;
    }

    /**
     * Map OCR words overlapping a comb field into fixed-width character cells.
     *
     * @param  list<OcrWord>  $words
     * @return array{
     *     value: string,
     *     cells: list<array{index: int, char: string, confidence: float, bbox: BoundingBox}>,
     *     average_confidence: float
     * }
     */
    public function parseFromWords(
        array $words,
        BoundingBox $fieldBbox,
        int $cellCount,
        float $innerInsetRatio = 0.12,
    ): array {
        $cellBoxes = $this->splitCellBoxes($fieldBbox, $cellCount, $innerInsetRatio);
        $rawBoxes = $this->splitCellBoxes($fieldBbox, $cellCount, 0.0);

        /** @var array<int, array{char: string, confidence: float}> $assigned */
        $assigned = [];
        $fieldClamped = $fieldBbox->clamp();

        foreach ($words as $word) {
            if (! $fieldClamped->intersects($word->bbox)) {
                continue;
            }

            $chars = mb_str_split(trim($word->text), 1, 'UTF-8');
            $charCount = count($chars);
            if ($charCount === 0) {
                continue;
            }

            $charW = $word->bbox->w / $charCount;
            foreach ($chars as $charIdx => $char) {
                $charCenterX = $word->bbox->x + (($charIdx + 0.5) * $charW);
                $charCenterY = $word->bbox->centerY();

                if (! $fieldClamped->containsPoint($charCenterX, $charCenterY)) {
                    continue;
                }

                $targetCell = $this->findCellIndex($rawBoxes, $charCenterX);
                if ($targetCell === null) {
                    continue;
                }

                if (! isset($assigned[$targetCell]) || $word->confidence >= $assigned[$targetCell]['confidence']) {
                    $assigned[$targetCell] = [
                        'char' => $char,
                        'confidence' => $word->confidence,
                    ];
                }
            }
        }

        $cells = [];
        $valueChars = [];
        $confSum = 0.0;
        $confCount = 0;

        foreach ($cellBoxes as $index => $cellBox) {
            $char = $assigned[$index]['char'] ?? '';
            $conf = $assigned[$index]['confidence'] ?? 0.0;
            $cells[] = [
                'index' => $index,
                'char' => $char,
                'confidence' => $conf,
                'bbox' => $cellBox,
            ];
            $valueChars[] = $char !== '' ? $char : ' ';
            if ($char !== '') {
                $confSum += $conf;
                $confCount++;
            }
        }

        return [
            'value' => rtrim(implode('', $valueChars)),
            'cells' => $cells,
            'average_confidence' => $confCount > 0 ? round($confSum / $confCount, 4) : 0.0,
        ];
    }

    /**
     * Crop each boxed character cell to a PNG file inside $outputDir for isolated per-cell OCR.
     *
     * @return list<string>
     */
    public function cropCells(
        string $imagePath,
        BoundingBox $fieldBbox,
        int $cellCount,
        string $outputDir,
        float $innerInsetRatio = 0.12,
    ): array {
        if (! extension_loaded('gd') || ! is_file($imagePath)) {
            return [];
        }

        if ($outputDir === '' || str_contains($outputDir, "\0")) {
            throw new SecurityViolationException('Invalid output directory for comb cell crops.', 'invalid_output_dir');
        }

        if (! is_dir($outputDir) && ! @mkdir($outputDir, 0700, true) && ! is_dir($outputDir)) {
            throw new SecurityViolationException('Unable to create comb cell crop directory.', 'output_dir_unavailable');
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

        $paths = [];
        try {
            $width = imagesx($src);
            $height = imagesy($src);
            $cellBoxes = $this->splitCellBoxes($fieldBbox, $cellCount, $innerInsetRatio);

            foreach ($cellBoxes as $index => $cellBox) {
                $px = $cellBox->toPixels($width, $height);
                $crop = imagecrop($src, [
                    'x' => max(0, min($width - 1, $px['x'])),
                    'y' => max(0, min($height - 1, $px['y'])),
                    'width' => max(1, $px['w']),
                    'height' => max(1, $px['h']),
                ]);

                if (! $crop instanceof \GdImage) {
                    continue;
                }

                $target = rtrim($outputDir, '\\/').DIRECTORY_SEPARATOR.sprintf('cell-%03d.png', $index);
                try {
                    if (imagepng($crop, $target, 6)) {
                        $paths[] = $target;
                    }
                } finally {
                    unset($crop);
                }
            }
        } finally {
            unset($src);
        }

        return $paths;
    }

    /**
     * @param  list<BoundingBox>  $rawBoxes
     */
    private function findCellIndex(array $rawBoxes, float $centerX): ?int
    {
        foreach ($rawBoxes as $index => $box) {
            if ($centerX >= $box->x && $centerX <= $box->right()) {
                return $index;
            }
        }

        return null;
    }
}
