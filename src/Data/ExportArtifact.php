<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\ExportFormat;

/**
 * Binary-safe output artifact produced by an OcrExporter.
 *
 * @api
 */
final readonly class ExportArtifact
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public ExportFormat $format,
        public string $filename,
        public string $mimeType,
        public string $contents,
        public array $headers = [],
    ) {}

    public function sizeBytes(): int
    {
        return strlen($this->contents);
    }
}
