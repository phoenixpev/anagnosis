<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pdf;

use Phoenixpev\Anagnosis\Exceptions\BinaryNotFoundException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\PdfPasswordRequiredException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Strips EXIF, IPTC, XMP, and PDF /Info metadata from raster images (via GD re-encode)
 * and PDF documents (via /Info and XMP /Metadata object scrubbing with rebuilt xref).
 *
 * @api
 */
final class MetadataStripper
{
    private const int MAX_PDF_BYTES = 52_428_800;

    public function __construct(
        private readonly PurePhpPdfInspector $inspector = new PurePhpPdfInspector,
        private readonly BinaryLocator $binaryLocator = new BinaryLocator,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    /**
     * Auto-dispatch metadata stripping for PDFs and supported raster image formats.
     */
    public function strip(
        string $inputPath,
        string $outputPath,
        ?string $mimeType = null,
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): string {
        $this->assertReadableInput($inputPath);
        $detectedMime = $mimeType !== null && trim($mimeType) !== ''
            ? strtolower(trim($mimeType))
            : $this->detectMime($inputPath);

        if ($detectedMime === 'application/pdf') {
            return $this->stripPdf($inputPath, $outputPath, $pdfPassword);
        }

        if (str_starts_with($detectedMime, 'image/')) {
            return $this->stripImage($inputPath, $outputPath, $detectedMime);
        }

        throw new UnsupportedFormatException("Metadata stripping is not supported for MIME type '{$detectedMime}'.", $detectedMime);
    }

    /**
     * Re-encode a raster image via GD onto a fresh canvas to strip EXIF, IPTC, XMP, and text chunks.
     */
    public function stripImage(string $inputPath, string $outputPath, ?string $mimeType = null): string
    {
        $this->assertReadableInput($inputPath);
        $this->assertValidOutputPath($outputPath);

        if (! extension_loaded('gd')) {
            throw new OcrException('The GD extension is required to strip image metadata.', 'gd_unavailable', 503);
        }

        $bytes = @file_get_contents($inputPath);
        if (! is_string($bytes) || $bytes === '') {
            throw new SecurityViolationException('Image file is empty or unreadable.', 'image_unreadable');
        }

        $src = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $src instanceof \GdImage) {
            throw new UnsupportedFormatException('Failed to decode raster image for metadata stripping.');
        }

        $detectedMime = $mimeType !== null && trim($mimeType) !== ''
            ? strtolower(trim($mimeType))
            : $this->detectMime($inputPath);

        try {
            $width = imagesx($src);
            $height = imagesy($src);
            $canvas = imagecreatetruecolor($width, $height);
            if (! $canvas instanceof \GdImage) {
                throw new OcrException('Failed to allocate GD canvas while stripping image metadata.', 'gd_canvas_failed', 500);
            }

            try {
                $preserveAlpha = in_array($detectedMime, ['image/png', 'image/webp', 'image/gif'], true);
                if ($preserveAlpha) {
                    imagealphablending($canvas, false);
                    imagesavealpha($canvas, true);
                    $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
                    if (is_int($transparent)) {
                        imagefilledrectangle($canvas, 0, 0, $width, $height, $transparent);
                    }
                } else {
                    $white = imagecolorallocate($canvas, 255, 255, 255);
                    if (is_int($white)) {
                        imagefilledrectangle($canvas, 0, 0, $width, $height, $white);
                    }
                }

                imagecopy($canvas, $src, 0, 0, 0, 0, $width, $height);
                $this->ensureParentDirectory($outputPath);

                $ok = match ($detectedMime) {
                    'image/jpeg', 'image/jpg', 'image/pjpeg' => imagejpeg($canvas, $outputPath, 92),
                    'image/webp' => function_exists('imagewebp') ? imagewebp($canvas, $outputPath, 92) : imagepng($canvas, $outputPath, 6),
                    'image/gif' => imagegif($canvas, $outputPath),
                    'image/bmp', 'image/x-ms-bmp', 'image/x-bmp' => function_exists('imagebmp') ? imagebmp($canvas, $outputPath, true) : imagepng($canvas, $outputPath, 6),
                    default => imagepng($canvas, $outputPath, 6),
                };

                if (! $ok) {
                    throw new OcrException('Failed to write metadata-stripped image output.', 'metadata_strip_write_failed', 500);
                }
            } finally {
                unset($canvas);
            }
        } finally {
            unset($src);
        }

        return $outputPath;
    }

    /**
     * Strip PDF /Info dictionary and XMP /Metadata streams while keeping page contents intact.
     */
    public function stripPdf(
        string $inputPath,
        string $outputPath,
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): string {
        $this->assertReadableInput($inputPath);
        $this->assertValidOutputPath($outputPath);

        if ($this->inspector->isEncrypted($inputPath)) {
            if ($pdfPassword === null || $pdfPassword === '') {
                throw new PdfPasswordRequiredException;
            }

            return $this->scratchFiles->withWorkspace(
                function (string $dir) use ($inputPath, $outputPath, $pdfPassword): string {
                    $decrypted = $this->decryptToScratch($inputPath, $dir.DIRECTORY_SEPARATOR.'decrypted.pdf', $pdfPassword);
                    $bytes = $this->readBoundedPdf($decrypted);
                    $stripped = $this->scrubPdfBytes($bytes);
                    $this->writeAtomic($outputPath, $stripped);

                    return $outputPath;
                },
            );
        }

        $bytes = $this->readBoundedPdf($inputPath);
        $stripped = $this->scrubPdfBytes($bytes);
        $this->writeAtomic($outputPath, $stripped);

        return $outputPath;
    }

    /**
     * Pure-PHP PDF metadata scrubber removing /Info references, /Metadata XMP streams,
     * and embedded <x:xmpmeta> packets, then rebuilding a clean PDF 1.4 xref table.
     */
    public function scrubPdfBytes(string $bytes): string
    {
        if (preg_match('/%PDF-(\d+\.\d+)/', substr($bytes, 0, 1024), $verMatch) !== 1) {
            throw new UnsupportedFormatException('Input file is not a valid PDF document.', 'application/pdf');
        }

        $parsed = $this->parseClassicPdf($bytes);
        if ($parsed === null) {
            throw new OcrException(
                'PDF uses compressed cross-reference streams unsupported by pure-PHP metadata scrubbing.',
                'pdf_xref_stream_unsupported',
                422,
            );
        }

        $objects = $parsed['objects'];
        $rootId = $parsed['root_id'];
        /** @var array<int, true> $dropIds */
        $dropIds = [];

        if ($parsed['info_id'] !== null) {
            $dropIds[$parsed['info_id']] = true;
        }

        foreach ($objects as $objId => &$object) {
            $dict = $object['dictionary'];

            if (
                preg_match('/\/Type\s*\/Metadata(?![A-Za-z])/', $dict) === 1
                || (
                    preg_match('/\/Subtype\s*\/XML(?![A-Za-z])/', $dict) === 1
                    && $object['stream'] !== null
                    && $this->containsXmpPacket($object['stream'], $dict)
                )
            ) {
                $dropIds[$objId] = true;

                continue;
            }

            // Collect and strip /Metadata indirect references from Catalog, Pages, or XObjects.
            if (preg_match_all('/\/Metadata\s+(\d+)\s+\d+\s+R/', $dict, $metaRefs) > 0) {
                foreach ($metaRefs[1] as $refId) {
                    $dropIds[(int) $refId] = true;
                }
                $dict = (string) preg_replace('/\/Metadata\s+\d+\s+\d+\s+R/', '', $dict);
            }

            // Also drop inline /Metadata << ... >> entries and any residual /Info keys inside Catalog.
            $dict = (string) preg_replace('/\/Metadata\s*<<.*?>>/s', '', $dict);
            $object['dictionary'] = $dict;

            // Scrub embedded XMP packet bytes inside uncompressed or FlateDecode streams if present.
            if ($object['stream'] !== null && $this->streamMightContainXmp($object['stream'], $dict)) {
                $object = $this->scrubXmpFromStreamObject($object);
            }
        }
        unset($object);

        // Scrub /Info object contents even if referenced indirectly elsewhere.
        foreach (array_keys($dropIds) as $dropId) {
            unset($objects[$dropId]);
        }

        // Rebuild clean PDF 1.4 without /Info in trailer.
        ksort($objects);

        return $this->assemblePdf($objects, $rootId, $verMatch[1]);
    }

    /**
     * @return array{objects: array<int, array{dictionary: string, stream: ?string}>, root_id: int, info_id: ?int}|null
     */
    private function parseClassicPdf(string $bytes): ?array
    {
        if (preg_match('/\/Type\s*\/XRef(?![A-Za-z])/', $bytes) === 1) {
            return null;
        }

        $rootId = 1;
        $infoId = null;

        if (preg_match_all('/trailer\s*<<(.+?)>>/s', $bytes, $trailers) > 0) {
            $lastTrailer = end($trailers[1]);
            if (is_string($lastTrailer)) {
                if (preg_match('/\/Root\s+(\d+)\s+\d+\s+R/', $lastTrailer, $rootMatch) === 1) {
                    $rootId = (int) $rootMatch[1];
                }
                if (preg_match('/\/Info\s+(\d+)\s+\d+\s+R/', $lastTrailer, $infoMatch) === 1) {
                    $infoId = (int) $infoMatch[1];
                }
            }
        }

        $objects = [];
        $length = strlen($bytes);
        $cursor = 0;

        while ($cursor < $length) {
            if (preg_match('/(\d+)\s+\d+\s+obj\b/', $bytes, $match, PREG_OFFSET_CAPTURE, $cursor) !== 1) {
                break;
            }

            $objId = (int) $match[1][0];
            $headerEnd = $match[0][1] + strlen($match[0][0]);
            $endObjPos = strpos($bytes, 'endobj', $headerEnd);
            if ($endObjPos === false) {
                break;
            }

            $streamPos = false;
            $dataStart = 0;
            $search = $headerEnd;

            while ($search < $endObjPos) {
                $candidate = strpos($bytes, 'stream', $search);
                if ($candidate === false || $candidate >= $endObjPos) {
                    break;
                }

                $prev = $candidate > 0 ? $bytes[$candidate - 1] : "\n";
                $after = $candidate + 6;
                if ($prev !== '/' && str_contains("\x00\t\n\x0C\r ()<>[]{}/%", $prev) && $after < $length) {
                    if ($bytes[$after] === "\r" && $after + 1 < $length && $bytes[$after + 1] === "\n") {
                        $streamPos = $candidate;
                        $dataStart = $after + 2;
                        break;
                    }
                    if ($bytes[$after] === "\n" || $bytes[$after] === "\r") {
                        $streamPos = $candidate;
                        $dataStart = $after + 1;
                        break;
                    }
                }
                $search = $after;
            }

            if ($streamPos !== false) {
                $dict = substr($bytes, $headerEnd, $streamPos - $headerEnd);
                $streamData = null;

                if (preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $dict, $lenMatch) === 1) {
                    $declaredLen = (int) $lenMatch[1];
                    if ($declaredLen >= 0 && $declaredLen <= self::MAX_PDF_BYTES && ($dataStart + $declaredLen) <= $length) {
                        $streamData = substr($bytes, $dataStart, $declaredLen);
                        $afterEnd = strpos($bytes, 'endobj', $dataStart + $declaredLen);
                        $cursor = $afterEnd !== false ? $afterEnd + 6 : $endObjPos + 6;
                        $objects[$objId] = ['dictionary' => trim($dict), 'stream' => $streamData];

                        continue;
                    }
                }

                $endStreamPos = strpos($bytes, 'endstream', $dataStart);
                if ($endStreamPos !== false) {
                    $streamData = rtrim(substr($bytes, $dataStart, $endStreamPos - $dataStart), "\r\n");
                    $afterEnd = strpos($bytes, 'endobj', $endStreamPos + 9);
                    $cursor = $afterEnd !== false ? $afterEnd + 6 : $endStreamPos + 9;
                } else {
                    $cursor = $endObjPos + 6;
                }

                $objects[$objId] = ['dictionary' => trim($dict), 'stream' => $streamData];
            } else {
                $objects[$objId] = [
                    'dictionary' => trim(substr($bytes, $headerEnd, $endObjPos - $headerEnd)),
                    'stream' => null,
                ];
                $cursor = $endObjPos + 6;
            }
        }

        if ($objects === []) {
            return null;
        }

        if (! isset($objects[$rootId])) {
            foreach ($objects as $id => $obj) {
                if (preg_match('/\/Type\s*\/Catalog(?![A-Za-z])/', $obj['dictionary']) === 1) {
                    $rootId = $id;
                    break;
                }
            }
        }

        return [
            'objects' => $objects,
            'root_id' => $rootId,
            'info_id' => $infoId,
        ];
    }

    private function containsXmpPacket(string $rawStream, string $dict): bool
    {
        if (str_contains($rawStream, 'x:xmpmeta') || str_contains($rawStream, 'xpacket')) {
            return true;
        }

        if (preg_match('/\/Filter\s*(?:\/FlateDecode|\[\s*\/FlateDecode\s*\])/', $dict) === 1) {
            $inflated = @gzuncompress($rawStream, 2_097_152);
            if (is_string($inflated)) {
                return str_contains($inflated, 'x:xmpmeta') || str_contains($inflated, 'xpacket');
            }
        }

        return false;
    }

    private function streamMightContainXmp(string $rawStream, string $dict): bool
    {
        if (preg_match('/\/Subtype\s*\/Image(?![A-Za-z])/', $dict) === 1) {
            return false;
        }

        return str_contains($rawStream, 'x:xmpmeta') || str_contains($rawStream, 'xpacket');
    }

    /**
     * @param  array{dictionary: string, stream: ?string}  $object
     * @return array{dictionary: string, stream: ?string}
     */
    private function scrubXmpFromStreamObject(array $object): array
    {
        $raw = $object['stream'];
        if ($raw === null) {
            return $object;
        }

        $scrubbed = (string) preg_replace('/<\?xpacket\b.*?<\?xpacket\s+end[^>]*\?>/is', '', $raw);
        $scrubbed = (string) preg_replace('/<x:xmpmeta\b.*?<\/x:xmpmeta>/is', '', $scrubbed);

        if ($scrubbed === $raw) {
            return $object;
        }

        $dict = (string) preg_replace('/\/Length\s+\d+(?!\s+\d+\s+R)/', '/Length '.strlen($scrubbed), $object['dictionary']);

        return ['dictionary' => $dict, 'stream' => $scrubbed];
    }

    /**
     * @param  array<int, array{dictionary: string, stream: ?string}>  $objects
     */
    private function assemblePdf(array $objects, int $rootId, string $version): string
    {
        $safeVersion = preg_match('/^\d+\.\d+$/', $version) === 1 ? $version : '1.4';
        $buffer = "%PDF-{$safeVersion}\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        $maxObjId = 0;

        foreach ($objects as $objId => $object) {
            $offsets[$objId] = strlen($buffer);
            $dict = trim($object['dictionary']);
            if ($object['stream'] !== null) {
                $streamLen = strlen($object['stream']);
                if (preg_match('/\/Length\s+\d+(?!\s+\d+\s+R)/', $dict) === 1) {
                    $dict = (string) preg_replace('/\/Length\s+\d+(?!\s+\d+\s+R)/', "/Length {$streamLen}", $dict);
                } else {
                    $dict = (string) preg_replace('/>>\s*$/', " /Length {$streamLen} >>", $dict);
                }
                $buffer .= "{$objId} 0 obj\n{$dict}\nstream\n{$object['stream']}\nendstream\nendobj\n";
            } else {
                $buffer .= "{$objId} 0 obj\n{$dict}\nendobj\n";
            }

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
            $buffer .= $offset > 0
                ? sprintf("%010d 00000 n \n", $offset)
                : "0000000000 65535 f \n";
        }

        $buffer .= "trailer\n<< /Size {$size} /Root {$rootId} 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $buffer;
    }

    private function decryptToScratch(string $inputPath, string $outputPath, #[\SensitiveParameter] string $pdfPassword): string
    {
        $qpdf = $this->binaryLocator->locate('qpdf');
        if ($qpdf === null) {
            throw new BinaryNotFoundException('qpdf', "Binary 'qpdf' is required to decrypt password-protected PDFs before stripping metadata.");
        }

        $process = new Process([$qpdf, '--decrypt', "--password={$pdfPassword}", '--', $inputPath, $outputPath]);
        $process->setTimeout((float) $this->timeoutSeconds());

        try {
            $process->mustRun();
        } catch (ProcessTimedOutException) {
            throw new OcrException('Timed out while decrypting PDF.', 'pdf_decrypt_timeout', 504);
        } catch (ProcessFailedException $e) {
            $stderr = str_replace($pdfPassword, LogRedactor::REDACTED, trim($e->getProcess()->getErrorOutput()));
            if (str_contains(strtolower($stderr), 'password')) {
                throw new PdfPasswordRequiredException(message: 'The provided PDF password was incorrect.');
            }

            throw new OcrException('Failed to decrypt PDF before metadata scrubbing.', 'pdf_decrypt_failed', 500);
        }

        return $outputPath;
    }

    private function readBoundedPdf(string $path): string
    {
        $size = @filesize($path);
        if ($size === false || $size <= 0 || $size > self::MAX_PDF_BYTES) {
            throw new SecurityViolationException('PDF file exceeds metadata scrubber size guard.', 'pdf_size_limit');
        }

        $bytes = @file_get_contents($path, false, null, 0, self::MAX_PDF_BYTES);
        if (! is_string($bytes) || $bytes === '') {
            throw new SecurityViolationException('Failed to read PDF file.', 'pdf_unreadable');
        }

        return $bytes;
    }

    private function writeAtomic(string $outputPath, string $bytes): void
    {
        $this->ensureParentDirectory($outputPath);
        $temp = $outputPath.'.'.bin2hex(random_bytes(6)).'.tmp';
        try {
            if (@file_put_contents($temp, $bytes, LOCK_EX) === false) {
                throw new OcrException('Failed to write metadata-stripped PDF.', 'metadata_strip_write_failed', 500);
            }

            if (! @rename($temp, $outputPath)) {
                throw new OcrException('Failed to finalize metadata-stripped PDF.', 'metadata_strip_write_failed', 500);
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    private function ensureParentDirectory(string $path): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new SecurityViolationException('Unable to create output directory.', 'output_dir_unavailable');
        }
    }

    private function assertReadableInput(string $path): void
    {
        if (str_contains($path, "\0") || ! is_file($path)) {
            throw new SecurityViolationException('Input file does not exist or is not readable.', 'file_unreadable');
        }

        if (PHP_OS_FAMILY !== 'Windows' && ! is_readable($path)) {
            throw new SecurityViolationException('Input file is not readable.', 'file_unreadable');
        }
    }

    private function assertValidOutputPath(string $path): void
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new SecurityViolationException('Invalid output path.', 'invalid_output_path');
        }
    }

    private function detectMime(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);

        return is_string($mime) && $mime !== '' ? strtolower(trim($mime)) : 'application/octet-stream';
    }

    private function timeoutSeconds(): int
    {
        if (! function_exists('config')) {
            return 60;
        }

        $val = config('ocr.limits.process_timeout_seconds', 60);

        return is_int($val) || is_numeric($val) ? max(1, (int) $val) : 60;
    }
}
