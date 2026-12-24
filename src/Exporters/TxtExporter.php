<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;

/**
 * Plain UTF-8 text exporter.
 *
 * @api
 */
final class TxtExporter implements OcrExporter
{
    public function format(): ExportFormat
    {
        return ExportFormat::Txt;
    }

    public function mimeType(): string
    {
        return 'text/plain; charset=UTF-8';
    }

    public function extension(): string
    {
        return 'txt';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $contents = $result->text;

        if ($contents === '' && $result->pages !== []) {
            $contents = implode(
                "\n\n",
                array_map(static fn (OcrPageResult $page): string => $page->text(), $result->pages),
            );
        }

        $filename = self::buildFilename($result, $this->extension(), $options['filename'] ?? null);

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

    /**
     * Sanitize an export filename to prevent header injection and path traversal.
     */
    public static function buildFilename(OcrResult $result, string $extension, mixed $requested): string
    {
        $base = is_string($requested) && trim($requested) !== ''
            ? pathinfo(basename(str_replace('\\', '/', $requested)), PATHINFO_FILENAME)
            : ($result->id !== '' ? $result->id : 'ocr-export');

        $safeBase = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $base);
        $safeBase = trim($safeBase, '.-_');

        if ($safeBase === '') {
            $safeBase = 'ocr-export';
        }

        return $safeBase.'.'.$extension;
    }
}
