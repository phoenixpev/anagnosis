<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use RuntimeException;

/**
 * RFC 4180 CSV exporter with PHP 8.4-safe explicit escape: '' and spreadsheet formula neutralization.
 *
 * @api
 */
final class CsvExporter implements OcrExporter
{
    public function format(): ExportFormat
    {
        return ExportFormat::Csv;
    }

    public function mimeType(): string
    {
        return 'text/csv; charset=UTF-8';
    }

    public function extension(): string
    {
        return 'csv';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $rows = self::buildRows($result, $options);
        $contents = self::encodeDelimited($rows, ',');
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

    /**
     * Neutralize spreadsheet formula injection payloads starting with =, +, -, @, \t, or \r.
     */
    public static function neutralizeFormula(mixed $value): int|float|string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_array($value)) {
            $string = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } elseif (is_string($value) || (is_object($value) && method_exists($value, '__toString'))) {
            $string = (string) $value;
        } else {
            return '';
        }

        if ($string !== '' && (
            preg_match('/^[=+\-@\t\r]/', $string) === 1
            || preg_match('/^[ \t\r\n]+[=+\-@]/', $string) === 1
        )) {
            return "'".$string;
        }

        return $string;
    }

    /**
     * Build tabular rows from explicit options['rows'], extracted fields, or page lines/words.
     *
     * @param  array<string, mixed>  $options
     * @return list<list<int|float|string>>
     */
    public static function buildRows(OcrResult $result, array $options = []): array
    {
        $customRows = $options['rows'] ?? null;
        if (is_array($customRows)) {
            return self::normalizeCustomRows($customRows);
        }

        $mode = is_string($options['mode'] ?? null) ? $options['mode'] : 'auto';

        if ($mode === 'fields' || ($mode === 'auto' && $result->extractedFields !== [])) {
            $rows = [['field', 'value']];
            foreach ($result->extractedFields as $field => $value) {
                $rows[] = [
                    self::neutralizeFormula((string) $field),
                    self::neutralizeFormula($value),
                ];
            }

            return $rows;
        }

        $rows = [['page', 'line', 'text', 'confidence', 'x', 'y', 'w', 'h']];
        $hasEntries = false;

        foreach ($result->pages as $page) {
            if ($page->lines !== []) {
                foreach ($page->lines as $lineIndex => $line) {
                    $hasEntries = true;
                    $rows[] = [
                        $page->pageNumber,
                        $lineIndex + 1,
                        self::neutralizeFormula($line->text),
                        round($line->confidence, 4),
                        round($line->bbox->x, 6),
                        round($line->bbox->y, 6),
                        round($line->bbox->w, 6),
                        round($line->bbox->h, 6),
                    ];
                }
            } elseif ($page->words !== []) {
                foreach ($page->words as $wordIndex => $word) {
                    $hasEntries = true;
                    $rows[] = [
                        $page->pageNumber,
                        $wordIndex + 1,
                        self::neutralizeFormula($word->text),
                        round($word->confidence, 4),
                        round($word->bbox->x, 6),
                        round($word->bbox->y, 6),
                        round($word->bbox->w, 6),
                        round($word->bbox->h, 6),
                    ];
                }
            }
        }

        if (! $hasEntries && $result->text !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $result->text) ?: [] as $index => $lineText) {
                $rows[] = [
                    1,
                    $index + 1,
                    self::neutralizeFormula($lineText),
                    round($result->averageConfidence, 4),
                    0.0,
                    0.0,
                    0.0,
                    0.0,
                ];
            }
        }

        return $rows;
    }

    /**
     * Encode rows using explicit escape: '' for full PHP 8.4 compatibility (zero deprecations).
     *
     * @param  list<list<int|float|string>>  $rows
     */
    public static function encodeDelimited(array $rows, string $separator): string
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to open temporary stream for delimited export.');
        }

        try {
            foreach ($rows as $row) {
                fputcsv($stream, $row, separator: $separator, enclosure: '"', escape: '');
            }

            rewind($stream);
            $contents = stream_get_contents($stream);

            return $contents === false ? '' : $contents;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  array<array-key, mixed>  $customRows
     * @return list<list<int|float|string>>
     */
    private static function normalizeCustomRows(array $customRows): array
    {
        $rows = [];
        $headerWritten = false;

        foreach ($customRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            if (! array_is_list($row)) {
                if (! $headerWritten) {
                    $headers = [];
                    foreach (array_keys($row) as $headerKey) {
                        $headers[] = self::neutralizeFormula((string) $headerKey);
                    }
                    $rows[] = $headers;
                    $headerWritten = true;
                }
            }

            $cells = [];
            foreach ($row as $cell) {
                $cells[] = self::neutralizeFormula($cell);
            }
            $rows[] = $cells;
        }

        return $rows;
    }
}
