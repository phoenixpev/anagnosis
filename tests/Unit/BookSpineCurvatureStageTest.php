<?php

declare(strict_types=1);

use Phoenixpev\Anagnosis\Data\PageImageContext;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\BookSpineCurvatureStage;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\DpiNormalizeStage;

function createBookStageTempDir(): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-book-dewarp-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700, true);

    return $dir;
}

function removeBookStageTempDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($dir);
}

/**
 * Draw evenly spaced horizontal bars (mimicking text lines) with optional quadratic vertical curvature.
 */
function writeSyntheticLinesPage(string $path, int $width, int $height, float $curveAmplitudePx = 0.0): void
{
    $img = imagecreatetruecolor($width, $height);
    expect($img)->toBeInstanceOf(GdImage::class);

    $paper = imagecolorallocate($img, 245, 242, 234);
    $ink = imagecolorallocate($img, 30, 30, 30);
    imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, (int) $paper);

    $xStart = (int) ($width * 0.16);
    $xEnd = (int) ($width * 0.84);
    $halfSpan = max(1.0, ($xEnd - $xStart) * 0.5);
    $midX = ($xStart + $xEnd) * 0.5;

    for ($baseY = 70; $baseY <= $height - 70; $baseY += 28) {
        for ($x = $xStart; $x <= $xEnd; $x++) {
            // Leave tiny character-like gaps so profiles reflect realistic text strokes.
            if (($x % 14) >= 11) {
                continue;
            }
            $u = ($x - $midX) / $halfSpan;
            $y = (int) round($baseY + ($curveAmplitudePx * $u * $u));
            if ($y < 2 || $y >= $height - 2) {
                continue;
            }
            imagefilledrectangle($img, $x, $y, $x, $y + 5, (int) $ink);
        }
    }

    imagepng($img, $path, 6);
    unset($img);
}

/**
 * Measure vertical spread (max - min) of dark-ink centroids across horizontal column windows.
 */
function measureLineCurvatureSpread(string $path, int $bandTop, int $bandBottom): float
{
    $bytes = file_get_contents($path);
    expect($bytes)->toBeString();
    $img = imagecreatefromstring((string) $bytes);
    expect($img)->toBeInstanceOf(GdImage::class);

    $width = imagesx($img);
    $centroids = [];

    for ($i = 0; $i < 9; $i++) {
        $cx = (int) round($width * (0.20 + ($i * 0.075)));
        $sumY = 0.0;
        $count = 0;
        for ($y = $bandTop; $y <= $bandBottom; $y++) {
            for ($x = max(0, $cx - 8); $x <= min($width - 1, $cx + 8); $x++) {
                $rgb = imagecolorat($img, $x, $y);
                if (! is_int($rgb)) {
                    continue;
                }
                $luma = (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
                if ($luma < 120.0) {
                    $sumY += $y;
                    $count++;
                }
            }
        }
        if ($count > 0) {
            $centroids[] = $sumY / $count;
        }
    }

    unset($img);

    if (count($centroids) < 3) {
        return 0.0;
    }

    return max($centroids) - min($centroids);
}

it('skips when book_spine_curvature override is false and leaves bytes unchanged', function (): void {
    $dir = createBookStageTempDir();
    $stage = new BookSpineCurvatureStage;

    try {
        $path = $dir.'/disabled.png';
        writeSyntheticLinesPage($path, 600, 800, 24.0);
        $before = file_get_contents($path);

        $context = new PageImageContext(
            pageNumber: 1,
            imagePath: $path,
            mimeType: 'image/png',
            widthPx: 600,
            heightPx: 800,
            overrides: ['book_spine_curvature' => false],
        );

        $out = $stage->handle($context, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($out->metadata['applied'] ?? null)->toBeFalse();
        expect($out->metadata['reason'] ?? null)->toBe('disabled');
        expect($out->appliedStages)->toContain('book_spine_curvature');
        expect(file_get_contents($path))->toBe($before);
    } finally {
        removeBookStageTempDir($dir);
    }
});

it('leaves a flat synthetic text page untouched', function (): void {
    $dir = createBookStageTempDir();
    $stage = new BookSpineCurvatureStage;

    try {
        $path = $dir.'/flat.png';
        writeSyntheticLinesPage($path, 600, 800, 0.0);
        $before = file_get_contents($path);

        $context = new PageImageContext(
            pageNumber: 1,
            imagePath: $path,
            mimeType: 'image/png',
            widthPx: 600,
            heightPx: 800,
        );

        $out = $stage->handle($context, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($out->metadata['applied'] ?? null)->toBeFalse();
        expect((float) ($out->metadata['max_shift_px'] ?? 0.0))->toBeLessThan(2.0);
        expect(file_get_contents($path))->toBe($before);
    } finally {
        removeBookStageTempDir($dir);
    }
});

it('detects and reduces baseline curvature on a synthetic curved text page', function (): void {
    $dir = createBookStageTempDir();
    $stage = new BookSpineCurvatureStage;

    try {
        $path = $dir.'/curved.png';
        writeSyntheticLinesPage($path, 600, 800, 26.0);

        $spreadBefore = measureLineCurvatureSpread($path, 355, 425);

        $context = new PageImageContext(
            pageNumber: 1,
            imagePath: $path,
            mimeType: 'image/png',
            widthPx: 600,
            heightPx: 800,
        );

        $out = $stage->handle($context, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($out->metadata['applied'] ?? null)->toBeTrue();
        expect((float) ($out->metadata['max_shift_px'] ?? 0.0))->toBeGreaterThan(2.0);
        expect($out->metadata['column_bands'] ?? null)->toBe(16);

        $info = getimagesize($path);
        expect($info)->toBeArray();
        expect($info[0])->toBe(600);
        expect($info[1])->toBe(800);

        $spreadAfter = measureLineCurvatureSpread($path, 355, 425);
        expect($spreadAfter)->toBeLessThan($spreadBefore * 0.5);
    } finally {
        removeBookStageTempDir($dir);
    }
});

it('safely skips images smaller than 80x80', function (): void {
    $dir = createBookStageTempDir();
    $stage = new BookSpineCurvatureStage;

    try {
        $path = $dir.'/tiny.png';
        $img = imagecreatetruecolor(64, 64);
        expect($img)->toBeInstanceOf(GdImage::class);
        imagepng($img, $path, 6);
        unset($img);
        $before = file_get_contents($path);

        $context = new PageImageContext(
            pageNumber: 1,
            imagePath: $path,
            mimeType: 'image/png',
            widthPx: 64,
            heightPx: 64,
        );

        $out = $stage->handle($context, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($out->metadata['applied'] ?? null)->toBeFalse();
        expect($out->metadata['reason'] ?? null)->toBe('too_small');
        expect(file_get_contents($path))->toBe($before);
    } finally {
        removeBookStageTempDir($dir);
    }
});

it('respects max_megapixels override in DpiNormalizeStage when upscaling a 1200x1600 scan', function (): void {
    $dir = createBookStageTempDir();
    $stage = new DpiNormalizeStage;

    try {
        $path = $dir.'/page-1200x1600.png';
        $img = imagecreatetruecolor(1200, 1600);
        expect($img)->toBeInstanceOf(GdImage::class);
        $bg = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, 1199, 1599, (int) $bg);
        imageresolution($img, 96, 96);
        imagepng($img, $path, 6);
        unset($img);

        $context = new PageImageContext(
            pageNumber: 1,
            imagePath: $path,
            mimeType: 'image/png',
            widthPx: 1200,
            heightPx: 1600,
            dpi: 300,
            overrides: ['max_megapixels' => 4],
        );

        $out = $stage->handle($context, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($out->widthPx)->toBe(1200);
        expect($out->heightPx)->toBe(1600);
        expect($out->metadata['dpi_normalize'] ?? null)->toMatchArray([
            'source_dpi' => 96,
            'target_dpi' => 300,
            'upscaled' => false,
            'width' => 1200,
            'height' => 1600,
        ]);

        $info = getimagesize($path);
        expect($info)->toBeArray();
        expect($info[0])->toBe(1200);
        expect($info[1])->toBe(1600);

        // Smaller low-res image whose upscaled candidate fits within 4 MP still upscales.
        $smallPath = $dir.'/page-800x600.png';
        $smallImg = imagecreatetruecolor(800, 600);
        expect($smallImg)->toBeInstanceOf(GdImage::class);
        $smallBg = imagecolorallocate($smallImg, 255, 255, 255);
        imagefilledrectangle($smallImg, 0, 0, 799, 599, (int) $smallBg);
        imageresolution($smallImg, 96, 96);
        imagepng($smallImg, $smallPath, 6);
        unset($smallImg);

        $smallContext = new PageImageContext(
            pageNumber: 1,
            imagePath: $smallPath,
            mimeType: 'image/png',
            widthPx: 800,
            heightPx: 600,
            dpi: 300,
            overrides: ['max_megapixels' => 4],
        );

        $smallOut = $stage->handle($smallContext, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($smallOut->widthPx)->toBe(2000);
        expect($smallOut->heightPx)->toBe(1500);
        expect($smallOut->metadata['dpi_normalize'] ?? null)->toMatchArray([
            'source_dpi' => 96,
            'target_dpi' => 300,
            'upscaled' => true,
            'width' => 2000,
            'height' => 1500,
        ]);
    } finally {
        removeBookStageTempDir($dir);
    }
});
