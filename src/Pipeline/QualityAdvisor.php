<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline;

use Phoenixpev\Anagnosis\Data\DocumentQualityReport;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\DeskewStage;

/**
 * Pure-PHP GD image quality analyzer producing DocumentQualityReport scores and actionable tips.
 *
 * @api
 */
final class QualityAdvisor
{
    public function __construct(
        private readonly DeskewStage $deskewEstimator = new DeskewStage(maxAngleDegrees: 10.0),
    ) {}

    public function analyze(string $imagePath): DocumentQualityReport
    {
        if (! extension_loaded('gd')) {
            return new DocumentQualityReport(
                overallScore: 75,
                tips: ['GD extension is unavailable; image quality diagnostics were skipped.'],
            );
        }

        if (! $this->isReadableFile($imagePath)) {
            return new DocumentQualityReport(
                overallScore: 0,
                tips: ['Document image file could not be read for quality analysis.'],
            );
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return new DocumentQualityReport(
                overallScore: 0,
                tips: ['Document image file is empty.'],
            );
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof \GdImage) {
            return new DocumentQualityReport(
                overallScore: 50,
                tips: ['Could not decode raster image with GD; upload PNG, JPEG, or WebP for full quality diagnostics.'],
            );
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $estimatedDpi = $this->estimateDpi($image, $width);

        $thumbW = min(400, max(16, $width));
        $scale = $thumbW / max(1, $width);
        $thumbH = max(16, (int) round($height * $scale));

        $thumb = imagecreatetruecolor($thumbW, $thumbH);
        if (! $thumb instanceof \GdImage) {
            unset($image);

            return DocumentQualityReport::default();
        }

        try {
            imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbW, $thumbH, $width, $height);

            $gray = $this->extractLuminanceGrid($thumb, $thumbW, $thumbH);
            $contrastRatio = $this->computeContrastRatio($gray);
            $lightingVariance = $this->computeLightingVariance($gray, $thumbW, $thumbH);
            $blurScore = $this->computeBlurScore($gray, $thumbW, $thumbH);
            $inkCoverage = $this->computeInkCoverage($gray);
            $skewAngle = round($this->deskewEstimator->estimateSkewAngle($thumb), 2);
        } finally {
            unset($thumb, $image);
        }

        $tips = [];
        $score = 100.0;

        if ($estimatedDpi < 150) {
            $score -= 22.0;
            $tips[] = "Low estimated resolution ({$estimatedDpi} DPI). Rescan or photograph closer at 300 DPI for best accuracy.";
        } elseif ($estimatedDpi < 220) {
            $score -= 10.0;
            $tips[] = "Moderate resolution ({$estimatedDpi} DPI). Aim for 300 DPI when capturing small text.";
        }

        if (abs($skewAngle) >= 4.0) {
            $score -= 18.0;
            $tips[] = "Page is skewed by approximately {$skewAngle} degrees. Enable deskew or align the page flat.";
        } elseif (abs($skewAngle) >= 1.5) {
            $score -= 8.0;
            $tips[] = "Slight page tilt detected ({$skewAngle} degrees). Auto-deskew is recommended.";
        }

        if ($contrastRatio < 0.35) {
            $score -= 25.0;
            $tips[] = 'Very low contrast detected. Increase lighting or apply the contrast boost filter.';
        } elseif ($contrastRatio < 0.55) {
            $score -= 10.0;
            $tips[] = 'Low contrast detected. Consider enabling grayscale and contrast enhancement.';
        }

        if ($lightingVariance > 0.20) {
            $score -= 15.0;
            $tips[] = 'Uneven lighting or heavy shadows detected across the page. Capture under diffuse lighting.';
        } elseif ($lightingVariance > 0.12) {
            $score -= 6.0;
            $tips[] = 'Mild lighting variation detected across the page.';
        }

        if ($blurScore < 0.35) {
            $score -= 25.0;
            $tips[] = 'Image appears blurry or out of focus. Hold steady or re-capture the page.';
        } elseif ($blurScore < 0.55) {
            $score -= 10.0;
            $tips[] = 'Image sharpness is moderate. Sharper focus will improve character confidence.';
        }

        if ($inkCoverage < 0.003) {
            $score -= 10.0;
            $tips[] = 'Page appears nearly blank with very low ink coverage.';
        }

        $overallScore = max(0, min(100, (int) round($score)));

        return new DocumentQualityReport(
            overallScore: $overallScore,
            estimatedDpi: $estimatedDpi,
            skewAngleDegrees: $skewAngle,
            contrastRatio: round($contrastRatio, 4),
            lightingVariance: round($lightingVariance, 4),
            blurScore: round($blurScore, 4),
            inkCoverageRatio: round($inkCoverage, 4),
            tips: $tips,
        );
    }

    private function isReadableFile(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return is_readable($path);
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
    }

    private function estimateDpi(\GdImage $image, int $widthPx): int
    {
        $res = imageresolution($image);
        $resX = is_array($res) && isset($res[0]) && is_int($res[0]) ? $res[0] : 0;

        // Many JPEG/PNG encoders leave default metadata at 72 or 96 DPI regardless of capture quality.
        if ($resX > 96 && $resX <= 1200) {
            return $resX;
        }

        // Heuristic assuming standard ~8.27-inch document page width when no reliable DPI tag exists.
        if ($widthPx >= 600) {
            return max(72, min(600, (int) round($widthPx / 8.27)));
        }

        return $resX > 0 ? $resX : 96;
    }

    /**
     * @return list<list<float>>
     */
    private function extractLuminanceGrid(\GdImage $thumb, int $width, int $height): array
    {
        $grid = [];

        for ($y = 0; $y < $height; $y++) {
            $row = [];
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($thumb, $x, $y);
                if (! is_int($rgb)) {
                    $row[] = 255.0;

                    continue;
                }

                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $row[] = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
            }
            $grid[] = $row;
        }

        return $grid;
    }

    /**
     * @param  list<list<float>>  $grid
     */
    private function computeContrastRatio(array $grid): float
    {
        $histogram = array_fill(0, 256, 0);
        $total = 0;

        foreach ($grid as $row) {
            foreach ($row as $luma) {
                $bin = max(0, min(255, (int) round($luma)));
                $histogram[$bin]++;
                $total++;
            }
        }

        if ($total === 0) {
            return 0.0;
        }

        // Use 1st/99th percentiles because text ink often occupies only 2-10% of a crisp page.
        $lowTarget = (int) floor($total * 0.01);
        $highTarget = (int) ceil($total * 0.99);
        $sum = 0;
        $low = 0;
        $high = 255;

        for ($i = 0; $i < 256; $i++) {
            $sum += $histogram[$i];
            if ($sum >= $lowTarget) {
                $low = $i;
                break;
            }
        }

        $sum = 0;
        for ($i = 0; $i < 256; $i++) {
            $sum += $histogram[$i];
            if ($sum >= $highTarget) {
                $high = $i;
                break;
            }
        }

        return max(0.0, min(1.0, ($high - $low) / 255.0));
    }

    /**
     * Standard deviation of 4x4 block average luminances normalized to [0..1].
     *
     * @param  list<list<float>>  $grid
     */
    private function computeLightingVariance(array $grid, int $width, int $height): float
    {
        $blocksX = 4;
        $blocksY = 4;
        $blockW = max(1, (int) floor($width / $blocksX));
        $blockH = max(1, (int) floor($height / $blocksY));

        $means = [];
        for ($by = 0; $by < $blocksY; $by++) {
            $yStart = $by * $blockH;
            $yEnd = min($height, ($by === $blocksY - 1) ? $height : $yStart + $blockH);

            for ($bx = 0; $bx < $blocksX; $bx++) {
                $xStart = $bx * $blockW;
                $xEnd = min($width, ($bx === $blocksX - 1) ? $width : $xStart + $blockW);

                $sum = 0.0;
                $count = 0;
                for ($y = $yStart; $y < $yEnd; $y++) {
                    for ($x = $xStart; $x < $xEnd; $x++) {
                        $sum += $grid[$y][$x];
                        $count++;
                    }
                }

                if ($count > 0) {
                    $means[] = ($sum / $count) / 255.0;
                }
            }
        }

        if (count($means) < 2) {
            return 0.0;
        }

        $avg = array_sum($means) / count($means);
        $variance = 0.0;
        foreach ($means as $m) {
            $diff = $m - $avg;
            $variance += $diff * $diff;
        }

        return max(0.0, min(1.0, sqrt($variance / count($means))));
    }

    /**
     * Normalized variance of the discrete 3x3 Laplacian operator (higher = sharper).
     *
     * @param  list<list<float>>  $grid
     */
    private function computeBlurScore(array $grid, int $width, int $height): float
    {
        if ($width < 4 || $height < 4) {
            return 1.0;
        }

        $sum = 0.0;
        $sumSq = 0.0;
        $count = 0;

        for ($y = 1; $y < $height - 1; $y++) {
            for ($x = 1; $x < $width - 1; $x++) {
                $lap = $grid[$y - 1][$x]
                    + $grid[$y + 1][$x]
                    + $grid[$y][$x - 1]
                    + $grid[$y][$x + 1]
                    - (4.0 * $grid[$y][$x]);

                $sum += $lap;
                $sumSq += $lap * $lap;
                $count++;
            }
        }

        if ($count === 0) {
            return 0.0;
        }

        $mean = $sum / $count;
        $variance = max(0.0, ($sumSq / $count) - ($mean * $mean));

        // Logistic-style saturation: ~250 variance -> ~0.71, >= 800 variance -> ~0.95+.
        return max(0.0, min(1.0, $variance / ($variance + 180.0)));
    }

    /**
     * @param  list<list<float>>  $grid
     */
    private function computeInkCoverage(array $grid): float
    {
        $total = 0;
        $sum = 0.0;

        foreach ($grid as $row) {
            foreach ($row as $luma) {
                $sum += $luma;
                $total++;
            }
        }

        if ($total === 0) {
            return 0.0;
        }

        $mean = $sum / $total;
        $threshold = max(40.0, min(200.0, $mean - 38.0));
        $inkPixels = 0;

        foreach ($grid as $row) {
            foreach ($row as $luma) {
                if ($luma < $threshold) {
                    $inkPixels++;
                }
            }
        }

        return max(0.0, min(1.0, $inkPixels / $total));
    }
}
