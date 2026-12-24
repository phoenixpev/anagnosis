<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use GdImage;

/**
 * Pure-PHP GD 64-bit difference hash (dHash) generator and Hamming similarity comparator.
 *
 * Gracefully returns `null` when GD is unavailable or an image cannot be decoded.
 *
 * @api
 */
final class VisualHasher
{
    private const int GRID_WIDTH = 9;

    private const int GRID_HEIGHT = 8;

    private const float HEADER_RATIO = 0.25;

    private const int MAX_PIXELS = 50_000_000;

    /** @var array<int, int> */
    private const array HEX_POPCOUNT = [
        0, 1, 1, 2, 1, 2, 2, 3,
        1, 2, 2, 3, 2, 3, 3, 4,
    ];

    public function isAvailable(): bool
    {
        return extension_loaded('gd')
            && function_exists('imagecreatefromstring')
            && function_exists('imagecreatetruecolor')
            && function_exists('imagecopyresampled')
            && function_exists('imagecolorat');
    }

    /**
     * Compute `header_dhash` and `full_dhash` from a local image file path.
     *
     * @return array{header_dhash: string, full_dhash: string}|null
     */
    public function hashFile(?string $path): ?array
    {
        if (! $this->isAvailable() || $path === null || $path === '' || ! is_file($path)) {
            return null;
        }

        $binary = @file_get_contents($path);
        if (! is_string($binary) || $binary === '') {
            return null;
        }

        return $this->hashImageString($binary);
    }

    /**
     * Compute `header_dhash` and `full_dhash` from raw encoded image bytes.
     *
     * @return array{header_dhash: string, full_dhash: string}|null
     */
    public function hashImageString(string $binary): ?array
    {
        if (! $this->isAvailable() || $binary === '') {
            return null;
        }

        if (function_exists('getimagesizefromstring')) {
            $info = @getimagesizefromstring($binary);
            if ($info === false || $info[0] < 2 || $info[1] < 2) {
                return null;
            }

            if (($info[0] * $info[1]) > self::MAX_PIXELS) {
                return null;
            }
        }

        $image = @imagecreatefromstring($binary);
        if (! $image instanceof GdImage) {
            return null;
        }

        $hashes = $this->hashGdImage($image);
        unset($image);

        return $hashes;
    }

    /**
     * Compute `header_dhash` and `full_dhash` directly from a GD image instance.
     *
     * @return array{header_dhash: string, full_dhash: string}|null
     */
    public function hashGdImage(GdImage $image): ?array
    {
        if (! $this->isAvailable()) {
            return null;
        }

        $header = $this->headerDhash($image);
        $full = $this->fullDhash($image);

        if ($header === null || $full === null) {
            return null;
        }

        return [
            'header_dhash' => $header,
            'full_dhash' => $full,
        ];
    }

    public function headerDhash(GdImage $image): ?string
    {
        return $this->computeRegionDhash($image, self::HEADER_RATIO);
    }

    public function fullDhash(GdImage $image): ?string
    {
        return $this->computeRegionDhash($image, 1.0);
    }

    /**
     * Return Hamming distance (0..64) between two 16-char hex dHashes, or null if invalid.
     */
    public function hammingDistance(string $hashA, string $hashB): ?int
    {
        if (
            preg_match('/^[0-9a-fA-F]{16}$/', $hashA) !== 1
            || preg_match('/^[0-9a-fA-F]{16}$/', $hashB) !== 1
        ) {
            return null;
        }

        $distance = 0;

        for ($i = 0; $i < 16; $i++) {
            $nibbleA = (int) hexdec($hashA[$i]);
            $nibbleB = (int) hexdec($hashB[$i]);
            $distance += self::HEX_POPCOUNT[$nibbleA ^ $nibbleB];
        }

        return $distance;
    }

    /**
     * Return normalized visual similarity in [0.0, 1.0] (1.0 = identical), or null if invalid.
     */
    public function similarity(string $hashA, string $hashB): ?float
    {
        $distance = $this->hammingDistance($hashA, $hashB);

        if ($distance === null) {
            return null;
        }

        return max(0.0, min(1.0, 1.0 - ($distance / 64.0)));
    }

    /**
     * Compare two hash maps (`header_dhash` weighted 0.55, `full_dhash` weighted 0.45).
     *
     * @param  array<string, mixed>  $templateHashes
     * @param  array<string, mixed>  $documentHashes
     */
    public function compareHashMaps(array $templateHashes, array $documentHashes): ?float
    {
        $weights = [
            'header_dhash' => 0.55,
            'full_dhash' => 0.45,
        ];

        $weightedSum = 0.0;
        $activeWeight = 0.0;

        foreach ($weights as $key => $weight) {
            $tplHash = $templateHashes[$key] ?? null;
            $docHash = $documentHashes[$key] ?? null;

            if (! is_string($tplHash) || ! is_string($docHash)) {
                continue;
            }

            $sim = $this->similarity($tplHash, $docHash);
            if ($sim === null) {
                continue;
            }

            $weightedSum += $sim * $weight;
            $activeWeight += $weight;
        }

        if ($activeWeight <= 0.0) {
            return null;
        }

        return round($weightedSum / $activeWeight, 6);
    }

    private function computeRegionDhash(GdImage $source, float $heightRatio): ?string
    {
        $srcWidth = imagesx($source);
        $srcHeight = imagesy($source);

        if ($srcWidth < 2 || $srcHeight < 2) {
            return null;
        }

        $cropHeight = max(1, (int) round($srcHeight * max(0.05, min(1.0, $heightRatio))));
        $sample = imagecreatetruecolor(self::GRID_WIDTH, self::GRID_HEIGHT);

        if (! $sample instanceof GdImage) {
            return null;
        }

        $white = imagecolorallocate($sample, 255, 255, 255);
        if (is_int($white)) {
            imagefilledrectangle($sample, 0, 0, self::GRID_WIDTH - 1, self::GRID_HEIGHT - 1, $white);
        }

        $resampled = imagecopyresampled(
            $sample,
            $source,
            0,
            0,
            0,
            0,
            self::GRID_WIDTH,
            self::GRID_HEIGHT,
            $srcWidth,
            $cropHeight,
        );

        if (! $resampled) {
            unset($sample);

            return null;
        }

        $hex = '';
        $nibble = 0;
        $bitCount = 0;

        for ($y = 0; $y < self::GRID_HEIGHT; $y++) {
            $leftLuminance = $this->pixelLuminance($sample, 0, $y);

            for ($x = 0; $x < self::GRID_WIDTH - 1; $x++) {
                $rightLuminance = $this->pixelLuminance($sample, $x + 1, $y);
                $nibble = ($nibble << 1) | ($leftLuminance > $rightLuminance ? 1 : 0);
                $bitCount++;

                if ($bitCount === 4) {
                    $hex .= dechex($nibble);
                    $nibble = 0;
                    $bitCount = 0;
                }

                $leftLuminance = $rightLuminance;
            }
        }

        unset($sample);

        return $hex;
    }

    private function pixelLuminance(GdImage $image, int $x, int $y): float
    {
        $colorIndex = imagecolorat($image, $x, $y);
        if ($colorIndex === false) {
            return 255.0;
        }

        $red = ($colorIndex >> 16) & 0xFF;
        $green = ($colorIndex >> 8) & 0xFF;
        $blue = $colorIndex & 0xFF;

        return (0.299 * $red) + (0.587 * $green) + (0.114 * $blue);
    }
}
