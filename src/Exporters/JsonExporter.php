<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;

/**
 * Full structured JSON exporter serializing the canonical OcrResult payload.
 *
 * @api
 */
final class JsonExporter implements OcrExporter
{
    public function format(): ExportFormat
    {
        return ExportFormat::Json;
    }

    public function mimeType(): string
    {
        return 'application/json; charset=UTF-8';
    }

    public function extension(): string
    {
        return 'json';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        if (($options['pretty'] ?? true) !== false) {
            $flags |= JSON_PRETTY_PRINT;
        }

        $contents = json_encode($result->toArray(), $flags);
        $filename = TxtExporter::buildFilename($result, $this->extension(), $options['filename'] ?? null);

        return new ExportArtifact(
            format: $this->format(),
            filename: $filename,
            mimeType: $this->mimeType(),
            contents: $contents,
            headers: [
                'Content-Type' => $this->mimeType(),
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ],
        );
    }
}
