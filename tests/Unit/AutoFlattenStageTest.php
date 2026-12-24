<?php

declare(strict_types=1);

use Phoenixpev\Anagnosis\Data\PageImageContext;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\AutoFlattenStage;
use Phoenixpev\Anagnosis\Pipeline\Profiles\ProfileRegistry;

function createAutoFlattenTempDir(): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-auto-flatten-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700, true);

    return $dir;
}

function removeAutoFlattenTempDir(string $dir): void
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
 * Draw a synthetic skewed and wave-curved bright sheet containing dark text-like bars
 * resting on a dark slate background.
 */
function writeSyntheticWarpedSheet(string $path, int $width = 720, int $height = 900): void
{
    $img = imagecreatetruecolor($width, $height);
    expect($img)->toBeInstanceOf(GdImage::class);

    $slate = imagecolorallocate($img, 42, 48, 56);
    $paper = imagecolorallocate($img, 246, 243, 236);
    $ink = imagecolorallocate($img, 28, 30, 34);
    imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, (int) $slate);

    // Map normalized sheet coords (u, v) into a skewed + wave-warped quadrilateral.
    $toSrc = static function (float $u, float $v) use ($width, $height): array {
        $waveX = sin($v * M_PI * 1.5) * 18.0;
        $waveY = sin($u * M_PI) * 26.0;
        $x = (0.14 + (0.64 * $u) + (0.09 * $v) + (0.04 * $u * $v)) * $width + $waveX;
        $y = (0.10 + (0.06 * $u) + (0.76 * $v) - (0.05 * $u * $v)) * $height + $waveY;

        return [$x, $y];
    };

    $stepsU = 180;
    $stepsV = 220;
    for ($iv = 0; $iv <= $stepsV; $iv++) {
        $v = $iv / $stepsV;
        for ($iu = 0; $iu <= $stepsU; $iu++) {
            $u = $iu / $stepsU;
            [$sx, $sy] = $toSrc($u, $v);
            $ix = (int) round($sx);
            $iy = (int) round($sy);
            if ($ix >= 0 && $ix < $width && $iy >= 0 && $iy < $height) {
                imagefilledrectangle($img, $ix - 2, $iy - 2, $ix + 2, $iy + 2, (int) $paper);
            }
        }
    }

    for ($line = 1; $line <= 14; $line++) {
        $v = $line / 16.0;
        for ($iu = 14; $iu <= $stepsU - 14; $iu++) {
            if (($iu % 12) >= 9) {
                continue;
            }
            $u = $iu / $stepsU;
            [$sx, $sy] = $toSrc($u, $v);
            $ix = (int) round($sx);
            $iy = (int) round($sy);
            if ($ix >= 1 && $ix < $width - 1 && $iy >= 1 && $iy < $height - 1) {
                imagefilledrectangle($img, $ix - 1, $iy - 2, $ix + 1, $iy + 2, (int) $ink);
            }
        }
    }

    imagepng($img, $path, 6);
    unset($img);
}

function writeSyntheticFullBleedPage(string $path, int $width = 640, int $height = 800): void
{
    $img = imagecreatetruecolor($width, $height);
    expect($img)->toBeInstanceOf(GdImage::class);

    $paper = imagecolorallocate($img, 250, 249, 246);
    $ink = imagecolorallocate($img, 24, 24, 24);
    imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, (int) $paper);

    for ($y = 60; $y < $height - 60; $y += 32) {
        imagefilledrectangle($img, 64, $y, $width - 64, $y + 8, (int) $ink);
    }

    imagepng($img, $path, 6);
    unset($img);
}

function pixelLuminance(GdImage $img, int $x, int $y): float
{
    $rgb = imagecolorat($img, $x, $y);
    expect($rgb)->toBeInt();

    return (0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF));
}

it('detects and flattens a synthetic skewed wave-curved sheet on a dark background', function (): void {
    $dir = createAutoFlattenTempDir();
    $stage = new AutoFlattenStage;

    try {
        $path = $dir.'/warped.png';
        writeSyntheticWarpedSheet($path);

        $context = new PageImageContext(
            pageNumber: 1,
            imagePath: $path,
            mimeType: 'image/png',
            widthPx: 720,
            heightPx: 900,
        );

        $out = $stage->handle($context, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($out->metadata['applied'] ?? null)->toBeTrue();
        expect($out->metadata['method'] ?? null)->toBe('coons_patch');
        expect($out->appliedStages)->toContain('auto_flatten');
        expect($out->metadata['corners'] ?? null)->toBeArray()->toHaveCount(4);
        expect($out->widthPx)->toBeGreaterThan(200);
        expect($out->heightPx)->toBeGreaterThan(200);

        $bytes = file_get_contents($path);
        expect($bytes)->toBeString();
        $img = imagecreatefromstring((string) $bytes);
        expect($img)->toBeInstanceOf(GdImage::class);

        try {
            $w = imagesx($img);
            $h = imagesy($img);
            expect($w)->toBe($out->widthPx);
            expect($h)->toBe($out->heightPx);

            // Corner pixels of the flattened output must be bright paper rather than dark slate background.
            $inset = 4;
            expect(pixelLuminance($img, $inset, $inset))->toBeGreaterThan(180.0);
            expect(pixelLuminance($img, $w - 1 - $inset, $inset))->toBeGreaterThan(180.0);
            expect(pixelLuminance($img, $w - 1 - $inset, $h - 1 - $inset))->toBeGreaterThan(180.0);
            expect(pixelLuminance($img, $inset, $h - 1 - $inset))->toBeGreaterThan(180.0);
        } finally {
            unset($img);
        }
    } finally {
        removeAutoFlattenTempDir($dir);
    }
});

it('leaves a full-bleed white page untouched', function (): void {
    $dir = createAutoFlattenTempDir();
    $stage = new AutoFlattenStage;

    try {
        $path = $dir.'/full-bleed.png';
        writeSyntheticFullBleedPage($path);
        $before = file_get_contents($path);

        $context = new PageImageContext(
            pageNumber: 1,
            imagePath: $path,
            mimeType: 'image/png',
            widthPx: 640,
            heightPx: 800,
        );

        $out = $stage->handle($context, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($out->metadata['applied'] ?? null)->toBeFalse();
        expect($out->metadata['reason'] ?? null)->toBe('no_sheet_boundary');
        expect($out->appliedStages)->toContain('auto_flatten');
        expect(file_get_contents($path))->toBe($before);
    } finally {
        removeAutoFlattenTempDir($dir);
    }
});

it('skips when auto_flatten override is false and leaves bytes unchanged', function (): void {
    $dir = createAutoFlattenTempDir();
    $stage = new AutoFlattenStage;

    try {
        $path = $dir.'/disabled.png';
        writeSyntheticWarpedSheet($path);
        $before = file_get_contents($path);

        $context = new PageImageContext(
            pageNumber: 1,
            imagePath: $path,
            mimeType: 'image/png',
            widthPx: 720,
            heightPx: 900,
            overrides: ['auto_flatten' => false],
        );

        $out = $stage->handle($context, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($out->metadata['applied'] ?? null)->toBeFalse();
        expect($out->metadata['reason'] ?? null)->toBe('disabled');
        expect($out->appliedStages)->toContain('auto_flatten');
        expect(file_get_contents($path))->toBe($before);
    } finally {
        removeAutoFlattenTempDir($dir);
    }
});

it('skips when a manual quad override is provided', function (): void {
    $dir = createAutoFlattenTempDir();
    $stage = new AutoFlattenStage;

    try {
        $path = $dir.'/manual-quad.png';
        writeSyntheticWarpedSheet($path);
        $before = file_get_contents($path);

        $context = new PageImageContext(
            pageNumber: 1,
            imagePath: $path,
            mimeType: 'image/png',
            widthPx: 720,
            heightPx: 900,
            overrides: [
                'quad' => [
                    [0.1, 0.1],
                    [0.9, 0.1],
                    [0.9, 0.9],
                    [0.1, 0.9],
                ],
            ],
        );

        $out = $stage->handle($context, static fn (PageImageContext $ctx): PageImageContext => $ctx);

        expect($out->metadata['applied'] ?? null)->toBeFalse();
        expect($out->metadata['reason'] ?? null)->toBe('manual_quad_provided');
        expect(file_get_contents($path))->toBe($before);
    } finally {
        removeAutoFlattenTempDir($dir);
    }
});

it('safely skips images smaller than 80x80', function (): void {
    $dir = createAutoFlattenTempDir();
    $stage = new AutoFlattenStage;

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
        removeAutoFlattenTempDir($dir);
    }
});

it('wires auto_flatten only into BookPage, MobilePhoto, and ArchivalHighAccuracy profiles', function (): void {
    $registry = new ProfileRegistry;

    foreach ([OcrProfile::BookPage, OcrProfile::MobilePhoto, OcrProfile::ArchivalHighAccuracy] as $profile) {
        $stages = $registry->get($profile)['stages'];
        $dewarpIdx = array_search('perspective_dewarp', $stages, true);
        $flattenIdx = array_search('auto_flatten', $stages, true);
        expect($dewarpIdx)->toBeInt();
        expect($flattenIdx)->toBe($dewarpIdx + 1);
    }

    expect($registry->get(OcrProfile::BookPage)['stages'])->toContain('auto_flatten');
    $bookStages = $registry->get(OcrProfile::BookPage)['stages'];
    expect(array_search('auto_flatten', $bookStages, true))
        ->toBeLessThan((int) array_search('book_spine_curvature', $bookStages, true));

    foreach ([OcrProfile::FastDraft, OcrProfile::Balanced, OcrProfile::ThermalReceipt, OcrProfile::Screenshot] as $profile) {
        expect($registry->get($profile)['stages'])->not->toContain('auto_flatten');
    }

    $hasAutoFlatten = static function (OcrProfile $profile) use ($registry): bool {
        foreach ($registry->resolveStages($profile) as $stage) {
            if ($stage instanceof AutoFlattenStage) {
                return true;
            }
        }

        return false;
    };

    expect($hasAutoFlatten(OcrProfile::BookPage))->toBeTrue();
    expect($hasAutoFlatten(OcrProfile::MobilePhoto))->toBeTrue();
    expect($hasAutoFlatten(OcrProfile::ArchivalHighAccuracy))->toBeTrue();
    expect($hasAutoFlatten(OcrProfile::Balanced))->toBeFalse();
});
