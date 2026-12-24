<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;

/**
 * Tab-separated values exporter with explicit escape: '' (PHP 8.4) and formula injection neutralization.
 *
 * @api
 */
final class TsvExporter implements OcrExporter
{
    public function format(): ExportFormat
    {
        return ExportFormat::Tsv;
    }

    public function mimeType(): string
    {
        return 'text/tab-separated-values; charset=UTF-8';
    }

    public function extension(): string
    {
        return 'tsv';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $rows = CsvExporter::buildRows($result, $options);
        $contents = CsvExporter::encodeDelimited($rows, "\t");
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
