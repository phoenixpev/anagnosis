<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PreProcessors;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\OcrWarning;
use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Flags blank-page candidates using ink coverage and luminance variance
 * without deleting or dropping pages from the pipeline.
 *
 * @api
 */
final class BlankPageDetectorStage implements PreProcessStage
{
    public function __construct(
        private readonly float $maxInkCoverage = 0.005,
        private readonly float $maxStdDev = 14.0,
    ) {}

    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext
    {
        if (($context->overrides['blank_page_detector'] ?? null) === false) {
            return $next($context->withStage('blank_page_detector', ['applied' => false, 'reason' => 'disabled']));
        }

        if (! extension_loaded('gd')) {
            return $next($context->withStage('blank_page_detector', ['skipped' => true, 'reason' => 'gd_unavailable']));
        }

        $bytes = @file_get_contents($context->imagePath);
        if (! is_string($bytes) || $bytes === '') {
            return $next($context->withStage('blank_page_detector', ['applied' => false, 'reason' => 'unreadable']));
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return $next($context->withStage('blank_page_detector', ['applied' => false, 'reason' => 'decode_failed']));
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            $stepX = max(1, (int) floor($width / 250));
            $stepY = max(1, (int) floor($height / 250));

            $sum = 0.0;
            $sumSq = 0.0;
            $total = 0;
            $hist = array_fill(0, 256, 0);

            for ($y = 0; $y < $height; $y += $stepY) {
                for ($x = 0; $x < $width; $x += $stepX) {
                    $rgb = imagecolorat($image, $x, $y);
                    if (! is_int($rgb)) {
                        continue;
                    }
                    $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                    $sum += $luma;
                    $sumSq += $luma * $luma;
                    $hist[max(0, min(255, (int) round($luma)))]++;
                    $total++;
                }
            }
        } finally {
            unset($image);
        }

        if ($total === 0) {
            return $next($context->withStage('blank_page_detector', [
                'applied' => true,
                'is_blank_candidate' => true,
                'ink_coverage_ratio' => 0.0,
                'luminance_std_dev' => 0.0,
            ]));
        }

        $mean = $sum / $total;
        $variance = max(0.0, ($sumSq / $total) - ($mean * $mean));
        $stdDev = sqrt($variance);

        // Estimate background near 90th percentile to tolerate tinted paper.
        $target = (int) ceil($total * 0.90);
        $cum = 0;
        $bg = 255;
        for ($i = 0; $i < 256; $i++) {
            $cum += $hist[$i];
            if ($cum >= $target) {
                $bg = $i;
                break;
            }
        }

        $inkCutoff = max(0, min(220, $bg - 38));
        $inkPixels = 0;
        for ($i = 0; $i <= $inkCutoff; $i++) {
            $inkPixels += $hist[$i];
        }

        $inkCoverage = $inkPixels / $total;
        $isBlankCandidate = $inkCoverage <= $this->maxInkCoverage && $stdDev <= $this->maxStdDev;

        $nextContext = $context->withStage('blank_page_detector', [
            'applied' => true,
            'is_blank_candidate' => $isBlankCandidate,
            'ink_coverage_ratio' => round($inkCoverage, 6),
            'luminance_std_dev' => round($stdDev, 4),
        ]);

        if ($isBlankCandidate) {
            $nextContext = $nextContext->withWarning(new OcrWarning(
                code: 'blank_page_candidate',
                message: "Page {$context->pageNumber} appears nearly blank (low ink coverage and variance).",
                severity: 'info',
                page: $context->pageNumber,
                context: [
                    'ink_coverage_ratio' => round($inkCoverage, 6),
                    'luminance_std_dev' => round($stdDev, 4),
                ],
            ));
        }

        return $next($nextContext);
    }
}
