<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * Immutable input document descriptor passed to OCR drivers.
 *
 * @api
 */
final readonly class OcrDocumentInput
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $path,
        public string $originalFilename,
        public string $mimeType,
        public string $fileHash,
        public int $sizeBytes = 0,
        public ?string $disk = null,
        public ?string $storagePath = null,
        public ?string $pdfPassword = null,
        public array $metadata = [],
    ) {}

    public static function fromPath(
        string $path,
        ?string $originalFilename = null,
        ?string $mimeType = null,
        ?string $pdfPassword = null,
    ): self {
        if (! is_file($path) || ! is_readable($path)) {
            throw new \InvalidArgumentException("Document path '{$path}' does not exist or is not readable.");
        }

        $detectedMime = $mimeType;
        if ($detectedMime === null) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $sniffed = $finfo->file($path);
            $detectedMime = is_string($sniffed) && $sniffed !== '' ? $sniffed : 'application/octet-stream';
        }

        $hash = hash_file('sha256', $path);
        $size = filesize($path);

        return new self(
            path: $path,
            originalFilename: $originalFilename ?? basename($path),
            mimeType: $detectedMime,
            fileHash: is_string($hash) ? $hash : '',
            sizeBytes: is_int($size) ? $size : 0,
            pdfPassword: $pdfPassword,
        );
    }

    /**
     * Ensure transient PDF passwords never appear in debug dumps or error traces.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'path' => $this->path,
            'originalFilename' => $this->originalFilename,
            'mimeType' => $this->mimeType,
            'fileHash' => $this->fileHash,
            'sizeBytes' => $this->sizeBytes,
            'disk' => $this->disk,
            'storagePath' => $this->storagePath,
            'pdfPassword' => $this->pdfPassword !== null ? LogRedactor::REDACTED : null,
            'metadata' => (new LogRedactor())->redact($this->metadata),
        ];
    }
}
