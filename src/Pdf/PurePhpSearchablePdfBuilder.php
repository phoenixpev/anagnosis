<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pdf;

use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;

/**
 * Pure-PHP PDF 1.4 searchable PDF builder.
 * Embeds PNG/JPEG raster pages plus an invisible Helvetica text-layer overlay (3 Tr)
 * at normalized bounding-box coordinates without any external binaries.
 *
 * @api
 */
final class PurePhpSearchablePdfBuilder
{
    /**
     * Approximate Helvetica glyph widths (1/1000 em) for printable ASCII 32..126.
     *
     * @var array<int, int>
     */
    private const array HELVETICA_WIDTHS = [
        32 => 278, 33 => 278, 34 => 355, 35 => 556, 36 => 556, 37 => 889, 38 => 667, 39 => 191,
        40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
        48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
        56 => 556, 57 => 556, 58 => 278, 59 => 278, 60 => 584, 61 => 584, 62 => 584, 63 => 556,
        64 => 1015, 65 => 667, 66 => 667, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 722, 73 => 278, 74 => 500, 75 => 667, 76 => 556, 77 => 833, 78 => 722, 79 => 778,
        80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
        88 => 667, 89 => 667, 90 => 611, 91 => 278, 92 => 278, 93 => 278, 94 => 469, 95 => 556,
        96 => 333, 97 => 556, 98 => 556, 99 => 500, 100 => 556, 101 => 556, 102 => 278, 103 => 556,
        104 => 556, 105 => 222, 106 => 222, 107 => 500, 108 => 222, 109 => 833, 110 => 556, 111 => 556,
        112 => 556, 113 => 556, 114 => 333, 115 => 500, 116 => 278, 117 => 556, 118 => 500, 119 => 722,
        120 => 500, 121 => 500, 122 => 500, 123 => 334, 124 => 260, 125 => 334, 126 => 584,
    ];

    /**
     * Build raw PDF 1.4 bytes from raster page images (PNG/JPEG) and an OcrResult overlay.
     *
     * @param  array<int, string>  $pageImages  1-based page number => file path, or 0-based list of file paths
     */
    public function build(array $pageImages, OcrResult $result, int $dpi = 300): string
    {
        if ($pageImages === []) {
            throw new \InvalidArgumentException('At least one raster page image is required to build a searchable PDF.');
        }

        $safeDpi = max(72, min(1200, $dpi));
        $normalizedImages = $this->normalizePageImageMap($pageImages);

        /** @var array<int, string> $objects */
        $objects = [];
        $nextId = 4; // 1 = Catalog, 2 = Pages, 3 = Helvetica Font
        $pageObjectIds = [];

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

        foreach ($normalizedImages as $pageNumber => $imagePath) {
            $image = $this->loadImageStream($imagePath);
            $pageResult = $result->page($pageNumber);

            $pageWidthPt = $this->pixelsToPoints($image['width'], $safeDpi);
            $pageHeightPt = $this->pixelsToPoints($image['height'], $safeDpi);

            $imgObjId = $nextId++;
            $contentObjId = $nextId++;
            $pageObjId = $nextId++;

            $decodeEntry = $image['colorSpace'] === 'DeviceCMYK' ? ' /Decode [1 0 1 0 1 0 1 0]' : '';
            $objects[$imgObjId] = sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /%s /BitsPerComponent %d%s /Filter /%s /Length %d >>\nstream\n%s\nendstream",
                $image['width'],
                $image['height'],
                $image['colorSpace'],
                $image['bitsPerComponent'],
                $decodeEntry,
                $image['filter'],
                strlen($image['data']),
                $image['data'],
            );

            $contentStream = $this->buildPageContentStream(
                $pageWidthPt,
                $pageHeightPt,
                $pageResult,
            );
            $compressedContent = gzcompress($contentStream, 6);
            if (! is_string($compressedContent)) {
                $objects[$contentObjId] = sprintf(
                    "<< /Length %d >>\nstream\n%s\nendstream",
                    strlen($contentStream),
                    $contentStream,
                );
            } else {
                $objects[$contentObjId] = sprintf(
                    "<< /Filter /FlateDecode /Length %d >>\nstream\n%s\nendstream",
                    strlen($compressedContent),
                    $compressedContent,
                );
            }

            $objects[$pageObjId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R >> /XObject << /Im1 %d 0 R >> >> /Contents %d 0 R >>',
                $pageWidthPt,
                $pageHeightPt,
                $imgObjId,
                $contentObjId,
            );

            $pageObjectIds[] = $pageObjId;
        }

        $kids = implode(' ', array_map(static fn (int $id): string => "{$id} 0 R", $pageObjectIds));
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', $kids, count($pageObjectIds));

        ksort($objects);

        return $this->assemblePdf($objects);
    }

    /**
     * Build a searchable PDF and write it directly to disk.
     *
     * @param  array<int, string>  $pageImages
     */
    public function buildToFile(array $pageImages, OcrResult $result, string $outputPath, int $dpi = 300): string
    {
        $bytes = $this->build($pageImages, $result, $dpi);
        $directory = dirname($outputPath);

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new SecurityViolationException('Unable to create output directory for searchable PDF.', 'pdf_output_dir_unavailable');
        }

        if (@file_put_contents($outputPath, $bytes, LOCK_EX) === false) {
            throw new SecurityViolationException('Failed to write searchable PDF output.', 'pdf_write_failed');
        }

        return $outputPath;
    }

    /**
     * Rebuild the hidden text layer overlay using edited OCR words without re-running OCR.
     *
     * @param  array<int, string>  $pageImages
     */
    public function patchTextLayer(array $pageImages, OcrResult $updatedResult, int $dpi = 300): string
    {
        return $this->build($pageImages, $updatedResult, $dpi);
    }

    /**
     * @param  array<int, string>  $pageImages
     * @return array<int, string>
     */
    private function normalizePageImageMap(array $pageImages): array
    {
        $normalized = [];
        $isZeroBasedList = array_is_list($pageImages);

        foreach ($pageImages as $key => $path) {
            $pageNumber = $isZeroBasedList ? ($key + 1) : max(1, $key);
            $normalized[$pageNumber] = $path;
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @return array{width: int, height: int, colorSpace: string, bitsPerComponent: int, filter: string, data: string}
     */
    private function loadImageStream(string $imagePath): array
    {
        if (! $this->isReadableFile($imagePath)) {
            throw new SecurityViolationException("Page image '{$imagePath}' does not exist or is not readable.", 'page_image_unreadable');
        }

        $bytes = @file_get_contents($imagePath);
        if (! is_string($bytes) || $bytes === '') {
            throw new UnsupportedFormatException('Page image is empty or unreadable.');
        }

        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return $this->parseJpegStream($bytes);
        }

        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return $this->parsePngStream($bytes);
        }

        throw new UnsupportedFormatException('Only PNG and JPEG raster page images are supported by PurePhpSearchablePdfBuilder.');
    }

    /**
     * @return array{width: int, height: int, colorSpace: string, bitsPerComponent: int, filter: string, data: string}
     */
    private function parseJpegStream(string $bytes): array
    {
        $info = @getimagesizefromstring($bytes);
        if (! is_array($info)) {
            throw new UnsupportedFormatException('Unable to parse JPEG dimensions.', 'image/jpeg');
        }

        $width = $info[0] ?? 0;
        $height = $info[1] ?? 0;
        $channels = $info['channels'] ?? 3;

        if (! is_int($width) || ! is_int($height) || $width <= 0 || $height <= 0) {
            throw new UnsupportedFormatException('Invalid JPEG image dimensions.', 'image/jpeg');
        }

        $colorSpace = match ($channels) {
            1 => 'DeviceGray',
            4 => 'DeviceCMYK',
            default => 'DeviceRGB',
        };

        return [
            'width' => $width,
            'height' => $height,
            'colorSpace' => $colorSpace,
            'bitsPerComponent' => 8,
            'filter' => 'DCTDecode',
            'data' => $bytes,
        ];
    }

    /**
     * Decode PNG via GD into raw DeviceRGB pixel stream flattened over white, then FlateDecode compress.
     *
     * @return array{width: int, height: int, colorSpace: string, bitsPerComponent: int, filter: string, data: string}
     */
    private function parsePngStream(string $bytes): array
    {
        if (! extension_loaded('gd')) {
            throw new UnsupportedFormatException('GD extension is required to embed PNG pages in pure-PHP searchable PDFs.', 'image/png');
        }

        $src = @imagecreatefromstring($bytes);
        if (! $src instanceof \GdImage) {
            throw new UnsupportedFormatException('Failed to decode PNG image stream.', 'image/png');
        }

        $width = imagesx($src);
        $height = imagesy($src);

        $canvas = imagecreatetruecolor($width, $height);
        if (! $canvas instanceof \GdImage) {
            unset($src);
            throw new UnsupportedFormatException('Failed to allocate RGB canvas for PNG embedding.', 'image/png');
        }

        try {
            $white = imagecolorallocate($canvas, 255, 255, 255);
            if (is_int($white)) {
                imagefilledrectangle($canvas, 0, 0, $width, $height, $white);
            }

            imagealphablending($canvas, true);
            imagecopy($canvas, $src, 0, 0, 0, 0, $width, $height);

            $rgbBuffer = '';
            for ($y = 0; $y < $height; $y++) {
                $row = '';
                for ($x = 0; $x < $width; $x++) {
                    $color = imagecolorat($canvas, $x, $y);
                    if (! is_int($color)) {
                        $row .= "\xFF\xFF\xFF";

                        continue;
                    }

                    $r = ($color >> 16) & 0xFF;
                    $g = ($color >> 8) & 0xFF;
                    $b = $color & 0xFF;
                    $row .= chr($r).chr($g).chr($b);
                }
                $rgbBuffer .= $row;
            }
        } finally {
            unset($canvas, $src);
        }

        $compressed = gzcompress($rgbBuffer, 6);
        if (! is_string($compressed)) {
            throw new UnsupportedFormatException('Failed to compress PNG RGB stream for PDF embedding.', 'image/png');
        }

        return [
            'width' => $width,
            'height' => $height,
            'colorSpace' => 'DeviceRGB',
            'bitsPerComponent' => 8,
            'filter' => 'FlateDecode',
            'data' => $compressed,
        ];
    }

    private function buildPageContentStream(float $pageWidthPt, float $pageHeightPt, ?OcrPageResult $pageResult): string
    {
        $commands = [
            'q',
            sprintf('%.2F 0 0 %.2F 0 0 cm', $pageWidthPt, $pageHeightPt),
            '/Im1 Do',
            'Q',
        ];

        if ($pageResult !== null && $pageResult->words !== []) {
            foreach ($pageResult->words as $word) {
                $wordCommand = $this->buildWordCommand($word, $pageWidthPt, $pageHeightPt);
                if ($wordCommand !== null) {
                    $commands[] = $wordCommand;
                }
            }
        }

        return implode("\n", $commands)."\n";
    }

    private function buildWordCommand(OcrWord $word, float $pageWidthPt, float $pageHeightPt): ?string
    {
        $text = $this->encodeWinAnsi($word->text);
        if ($text === '') {
            return null;
        }

        $bbox = $word->bbox->clamp();
        $xPt = $bbox->x * $pageWidthPt;
        $wPt = max(1.0, $bbox->w * $pageWidthPt);
        $hPt = max(4.0, $bbox->h * $pageHeightPt);

        // Convert top-left normalized box into bottom-left PDF user-space baseline.
        $yPt = $pageHeightPt - (($bbox->y + $bbox->h) * $pageHeightPt) + ($hPt * 0.15);
        $fontSize = max(1.0, min(200.0, $hPt * 0.85));

        $naturalWidth = $this->measureHelveticaWidth($text, $fontSize);
        $horizontalScale = $naturalWidth > 0.001
            ? max(10.0, min(400.0, ($wPt / $naturalWidth) * 100.0))
            : 100.0;

        $escaped = $this->escapePdfLiteral($text);

        return sprintf(
            "BT\n3 Tr\n/F1 %.2F Tf\n%.2F Tz\n1 0 0 1 %.2F %.2F Tm\n(%s) Tj\nET",
            $fontSize,
            $horizontalScale,
            $xPt,
            $yPt,
            $escaped,
        );
    }

    private function encodeWinAnsi(string $text): string
    {
        $clean = (string) preg_replace('/[\r\n\t]+/', ' ', $text);
        $clean = trim($clean);

        if ($clean === '') {
            return '';
        }

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $clean);
            if (is_string($converted)) {
                return $converted;
            }
        }

        return (string) preg_replace('/[^\x20-\x7E]/', '?', $clean);
    }

    private function measureHelveticaWidth(string $winAnsiText, float $fontSize): float
    {
        $length = strlen($winAnsiText);
        $totalUnits = 0;

        for ($i = 0; $i < $length; $i++) {
            $ord = ord($winAnsiText[$i]);
            $totalUnits += self::HELVETICA_WIDTHS[$ord] ?? 556;
        }

        return ($totalUnits / 1000.0) * $fontSize;
    }

    private function escapePdfLiteral(string $value): string
    {
        return str_replace(
            ['\\', '(', ')'],
            ['\\\\', '\\(', '\\)'],
            $value,
        );
    }

    private function pixelsToPoints(int $pixels, int $dpi): float
    {
        $points = ($pixels / $dpi) * 72.0;

        return max(36.0, round($points, 2));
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

    /**
     * @param  array<int, string>  $objects
     */
    private function assemblePdf(array $objects): string
    {
        $buffer = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        $maxObjId = 0;

        foreach ($objects as $objId => $body) {
            $offsets[$objId] = strlen($buffer);
            $buffer .= "{$objId} 0 obj\n{$body}\nendobj\n";
            if ($objId > $maxObjId) {
                $maxObjId = $objId;
            }
        }

        $xrefOffset = strlen($buffer);
        $size = $maxObjId + 1;

        $buffer .= "xref\n0 {$size}\n";
        $buffer .= "0000000000 65535 f \n";

        for ($id = 1; $id <= $maxObjId; $id++) {
            $offset = $offsets[$id] ?? 0;
            $buffer .= sprintf("%010d 00000 n \n", $offset);
        }

        $buffer .= "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $buffer;
    }
}
