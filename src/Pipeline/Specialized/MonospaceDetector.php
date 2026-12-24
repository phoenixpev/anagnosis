<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;

/**
 * Detects fixed-width / monospace typography by evaluating character-advance
 * coefficient of variation (stddev / mean) across OCR words and optional GD ink runs.
 *
 * @api
 */
final class MonospaceDetector
{
    /**
     * @return array{
     *     is_monospace: bool,
     *     line_count: int,
     *     monospace_line_count: int,
     *     ratio: float,
     *     coefficient_of_variation: float,
     *     lines: list<array{index: int, text: string, is_monospace: bool, cv: float, avg_char_width: float}>
     * }
     */
    public function analyzePage(
        OcrPageResult $page,
        ?string $imagePath = null,
        float $maxCv = 0.18,
    ): array {
        $lineReports = [];
        $monoCount = 0;
        $cvSum = 0.0;

        foreach ($page->lines as $index => $line) {
            $report = $this->analyzeLine($line, $imagePath, $maxCv);
            $lineReports[] = [
                'index' => $index,
                'text' => $line->text,
                'is_monospace' => $report['is_monospace'],
                'cv' => $report['cv'],
                'avg_char_width' => $report['avg_char_width'],
            ];
            if ($report['is_monospace']) {
                $monoCount++;
            }
            $cvSum += $report['cv'];
        }

        $lineCount = count($lineReports);
        $ratio = $lineCount > 0 ? ($monoCount / $lineCount) : 0.0;
        $avgCv = $lineCount > 0 ? ($cvSum / $lineCount) : 0.0;

        return [
            'is_monospace' => $lineCount > 0 && $ratio >= 0.60,
            'line_count' => $lineCount,
            'monospace_line_count' => $monoCount,
            'ratio' => round($ratio, 4),
            'coefficient_of_variation' => round($avgCv, 4),
            'lines' => $lineReports,
        ];
    }

    /**
     * @return array{is_monospace: bool, cv: float, avg_char_width: float, sample_count: int}
     */
    public function analyzeLine(
        OcrLine $line,
        ?string $imagePath = null,
        float $maxCv = 0.18,
    ): array {
        $widths = [];

        foreach ($line->words as $word) {
            $len = mb_strlen(trim($word->text), 'UTF-8');
            if ($len < 1 || $word->bbox->w <= 0.0) {
                continue;
            }
            $widths[] = $word->bbox->w / $len;
        }

        // Fall back to or enrich with GD ink-run widths when image pixels are available and word samples are scarce.
        if (count($widths) < 3 && $imagePath !== null && is_file($imagePath)) {
            $glyphWidths = $this->measureGlyphRunWidths($imagePath, $line);
            if (count($glyphWidths) >= 4) {
                $widths = $glyphWidths;
            }
        }

        $count = count($widths);
        if ($count < 2) {
            return [
                'is_monospace' => false,
                'cv' => 1.0,
                'avg_char_width' => $count === 1 ? round($widths[0], 6) : 0.0,
                'sample_count' => $count,
            ];
        }

        $mean = array_sum($widths) / $count;
        if ($mean <= 0.000001) {
            return [
                'is_monospace' => false,
                'cv' => 1.0,
                'avg_char_width' => 0.0,
                'sample_count' => $count,
            ];
        }

        $varianceSum = 0.0;
        foreach ($widths as $width) {
            $diff = $width - $mean;
            $varianceSum += $diff * $diff;
        }
        $stddev = sqrt($varianceSum / $count);
        $cv = $stddev / $mean;

        return [
            'is_monospace' => $cv <= max(0.01, min(1.0, $maxCv)),
            'cv' => round($cv, 4),
            'avg_char_width' => round($mean, 6),
            'sample_count' => $count,
        ];
    }

    /**
     * @return list<float>
     */
    private function measureGlyphRunWidths(string $imagePath, OcrLine $line): array
    {
        if (! extension_loaded('gd')) {
            return [];
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return [];
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return [];
        }

        try {
            $imgW = imagesx($image);
            $imgH = imagesy($image);
            $px = $line->bbox->clamp()->toPixels($imgW, $imgH);

            $x1 = max(0, min($imgW - 1, $px['x']));
            $y1 = max(0, min($imgH - 1, $px['y']));
            $x2 = max($x1, min($imgW - 1, $px['x'] + max(1, $px['w']) - 1));
            $y2 = max($y1, min($imgH - 1, $px['y'] + max(1, $px['h']) - 1));

            $colHasInk = [];
            for ($x = $x1; $x <= $x2; $x++) {
                $ink = false;
                for ($y = $y1; $y <= $y2; $y++) {
                    $rgb = imagecolorat($image, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }
                    $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                    if ($luma < 155.0) {
                        $ink = true;
                        break;
                    }
                }
                $colHasInk[] = $ink;
            }
        } finally {
            unset($image);
        }

        $starts = [];
        $count = count($colHasInk);
        $inGlyph = false;
        for ($i = 0; $i < $count; $i++) {
            if ($colHasInk[$i] && ! $inGlyph) {
                $starts[] = $i;
                $inGlyph = true;
            } elseif (! $colHasInk[$i] && $inGlyph) {
                $inGlyph = false;
            }
        }

        $advances = [];
        $startCount = count($starts);
        for ($i = 1; $i < $startCount; $i++) {
            $advances[] = ($starts[$i] - $starts[$i - 1]) / max(1, $imgW);
        }

        return $advances;
    }
}
