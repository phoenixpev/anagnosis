<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Storage;

use Illuminate\Container\Container as ActiveContainer;
use Illuminate\Contracts\Container\Container;
use Phoenixpev\Anagnosis\Contracts\AntivirusScanner;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;

/**
 * Validates file existence, size, magic-byte MIME type, image megapixels, PDF page limits,
 * and invokes the optional AntivirusScanner hook prior to binary/decoder execution.
 *
 * @api
 */
final class FileSecurityValidator
{
    /** @var list<string> */
    private const array DEFAULT_ALLOWED_MIME_TYPES = [
        'image/png',
        'image/jpeg',
        'image/bmp',
        'image/gif',
        'image/webp',
        'image/tiff',
        'image/heic',
        'image/heif',
        'application/pdf',
    ];

    /** @var array<string, string> */
    private const array MIME_NORMALIZATION = [
        'image/x-ms-bmp' => 'image/bmp',
        'image/x-bmp' => 'image/bmp',
        'image/jpg' => 'image/jpeg',
        'image/pjpeg' => 'image/jpeg',
        'image/x-png' => 'image/png',
        'image/x-tiff' => 'image/tiff',
        'application/x-pdf' => 'application/pdf',
    ];

    /** @var array<string, string> */
    private const array MIME_TO_EXTENSION = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/bmp' => 'bmp',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/tiff' => 'tiff',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
        'application/pdf' => 'pdf',
    ];

    private readonly ?Container $container;

    private readonly PurePhpPdfInspector $pdfInspector;

    public function __construct(
        ?Container $container = null,
        ?PurePhpPdfInspector $pdfInspector = null,
    ) {
        $this->container = ($container === null || $container === ActiveContainer::getInstance()) ? null : $container;
        $this->pdfInspector = $pdfInspector ?? new PurePhpPdfInspector;
    }

    /**
     * Validate a document input and return its verified magic-byte MIME type.
     *
     * @throws SecurityViolationException
     * @throws UnsupportedFormatException
     */
    public function validate(
        OcrDocumentInput $input,
        ?OcrOptions $options = null,
        bool $enforceMegapixelLimit = true,
    ): string {
        $path = $input->path;

        if (! $this->isReadableFile($path)) {
            throw new SecurityViolationException(
                'The uploaded document could not be read.',
                'file_unreadable',
            );
        }

        $maxSizeKb = $this->intConfig('ocr.limits.max_file_size_kb', 25600);
        $sizeBytes = filesize($path);

        if ($sizeBytes === false || $sizeBytes <= 0) {
            throw new SecurityViolationException(
                'The uploaded document is empty or unreadable.',
                'file_empty',
            );
        }

        if ($sizeBytes > $maxSizeKb * 1024) {
            throw new SecurityViolationException(
                "The uploaded document exceeds the maximum allowed size of {$maxSizeKb} KB.",
                'file_size_exceeded',
                ['max_file_size_kb' => $maxSizeKb, 'actual_size_bytes' => $sizeBytes],
            );
        }

        $mime = $this->detectMagicMimeType($path);
        $allowed = $this->allowedMimeTypes();

        if (! in_array($mime, $allowed, true)) {
            throw new UnsupportedFormatException(
                "Detected MIME type '{$mime}' is not allowed.",
                $mime,
            );
        }

        if (str_starts_with($mime, 'image/') && $enforceMegapixelLimit) {
            $maxMp = $options->maxMegapixels ?? $this->intConfig('ocr.limits.max_image_megapixels', 50);
            $dimensions = $this->inspectImageDimensions($path);

            if ($dimensions !== null && $dimensions['megapixels'] > $maxMp) {
                throw new SecurityViolationException(
                    "Image dimensions ({$dimensions['width']}x{$dimensions['height']}, ".round($dimensions['megapixels'], 2)." MP) exceed the {$maxMp} MP limit.",
                    'image_megapixels_exceeded',
                    [
                        'width' => $dimensions['width'],
                        'height' => $dimensions['height'],
                        'max_megapixels' => $maxMp,
                    ],
                );
            }
        }

        if ($mime === 'application/pdf') {
            $maxPages = $options->maxPages ?? $this->intConfig('ocr.limits.max_pdf_pages', 50);
            $pageCount = $this->pdfInspector->pageCount($path);

            if ($pageCount > $maxPages) {
                throw new SecurityViolationException(
                    "PDF page count ({$pageCount}) exceeds the maximum allowed limit of {$maxPages} pages.",
                    'pdf_pages_exceeded',
                    ['page_count' => $pageCount, 'max_pdf_pages' => $maxPages],
                );
            }
        }

        $this->runAntivirusHook($path, $mime);

        return $mime;
    }

    public function detectMagicMimeType(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->file($path);

        if (! is_string($detected) || $detected === '') {
            return 'application/octet-stream';
        }

        $normalized = strtolower(trim($detected));

        return self::MIME_NORMALIZATION[$normalized] ?? $normalized;
    }

    /**
     * Header-only image dimension inspection without decoding full pixel buffers into RAM.
     *
     * @return array{width: int, height: int, megapixels: float}|null
     */
    public function inspectImageDimensions(string $path): ?array
    {
        $info = @getimagesize($path);

        if (! is_array($info)) {
            return null;
        }

        $width = $info[0];
        $height = $info[1];

        if ($width <= 0 || $height <= 0) {
            return null;
        }

        return [
            'width' => $width,
            'height' => $height,
            'megapixels' => ($width * $height) / 1_000_000.0,
        ];
    }

    public function safeExtensionForMime(string $mime): string
    {
        return self::MIME_TO_EXTENSION[strtolower(trim($mime))] ?? 'bin';
    }

    /**
     * @return list<string>
     */
    private function allowedMimeTypes(): array
    {
        if (! function_exists('config')) {
            return self::DEFAULT_ALLOWED_MIME_TYPES;
        }

        $configured = config('ocr.security.allowed_mime_types', self::DEFAULT_ALLOWED_MIME_TYPES);

        if (! is_array($configured)) {
            return self::DEFAULT_ALLOWED_MIME_TYPES;
        }

        $result = [];
        foreach ($configured as $mime) {
            if (is_string($mime) && trim($mime) !== '') {
                $normalized = strtolower(trim($mime));
                $result[] = self::MIME_NORMALIZATION[$normalized] ?? $normalized;
            }
        }

        return $result !== [] ? array_values(array_unique($result)) : self::DEFAULT_ALLOWED_MIME_TYPES;
    }

    private function intConfig(string $key, int $default): int
    {
        if (! function_exists('config')) {
            return $default;
        }

        $value = config($key, $default);

        return is_int($value) || is_numeric($value) ? max(1, (int) $value) : $default;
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

    private function runAntivirusHook(string $path, string $mime): void
    {
        if (! function_exists('config')) {
            return;
        }

        $hook = config('ocr.security.antivirus_hook');

        if ($hook === null || $hook === '') {
            return;
        }

        if (! is_string($hook) || ! class_exists($hook)) {
            throw new SecurityViolationException(
                'Configured antivirus scanner hook is invalid.',
                'invalid_antivirus_hook',
            );
        }

        $scanner = ($this->container ?? ActiveContainer::getInstance())->make($hook);

        if (! $scanner instanceof AntivirusScanner) {
            throw new SecurityViolationException(
                'Configured antivirus scanner hook must implement AntivirusScanner.',
                'invalid_antivirus_hook',
            );
        }

        $scanner->scan($path, $mime);
    }
}
