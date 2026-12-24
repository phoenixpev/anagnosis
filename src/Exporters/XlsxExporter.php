<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;

/**
 * Zero-dependency OpenXML (.xlsx) exporter built with native ZipArchive and XMLWriter.
 * Uses inlineStr cells plus formula-injection neutralization so spreadsheet apps never
 * evaluate extracted text as formulas.
 *
 * @api
 */
final class XlsxExporter implements OcrExporter
{
    public function __construct(
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    public function format(): ExportFormat
    {
        return ExportFormat::Xlsx;
    }

    public function mimeType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    public function extension(): string
    {
        return 'xlsx';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        if (! class_exists(\ZipArchive::class) || ! class_exists(\XMLWriter::class)) {
            throw new OcrException('PHP zip and xmlwriter extensions are required for XLSX export.', 'xlsx_extension_missing', 500);
        }

        $rows = CsvExporter::buildRows($result, $options);
        $sheetName = $this->sanitizeSheetName($options['sheet_name'] ?? 'OCR Export');
        $filename = TxtExporter::buildFilename($result, $this->extension(), $options['filename'] ?? null);

        $contents = $this->scratchFiles->withTempFile('xlsx', function (string $tempPath) use ($rows, $sheetName): string {
            $zip = new \ZipArchive;
            if ($zip->open($tempPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new OcrException('Unable to create temporary XLSX archive.', 'xlsx_archive_failed', 500);
            }

            $closed = false;
            try {
                $zip->addFromString('[Content_Types].xml', $this->buildContentTypesXml());
                $zip->addFromString('_rels/.rels', $this->buildRootRelsXml());
                $zip->addFromString('xl/workbook.xml', $this->buildWorkbookXml($sheetName));
                $zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRelsXml());
                $zip->addFromString('xl/styles.xml', $this->buildStylesXml());
                $zip->addFromString('xl/worksheets/sheet1.xml', $this->buildWorksheetXml($rows));

                $closeOk = $zip->close();
                $closed = true;
                if ($closeOk !== true) {
                    throw new OcrException('Failed to finalize temporary XLSX archive.', 'xlsx_archive_failed', 500);
                }
            } finally {
                if (! $closed) {
                    $zip->close();
                }
            }

            $bytes = @file_get_contents($tempPath);
            if (! is_string($bytes) || $bytes === '') {
                throw new OcrException('Failed to read generated XLSX archive.', 'xlsx_read_failed', 500);
            }

            return $bytes;
        });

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
     * Convert a 1-based column index into an Excel column label (1 => A, 27 => AA).
     */
    public static function columnLetter(int $index): string
    {
        $n = max(1, $index);
        $letters = '';

        while ($n > 0) {
            $n--;
            $letters = chr(65 + ($n % 26)).$letters;
            $n = intdiv($n, 26);
        }

        return $letters;
    }

    private function buildContentTypesXml(): string
    {
        $xml = $this->newXmlWriter();
        $xml->startElement('Types');
        $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/package/2006/content-types');

        $this->writeDefaultType($xml, 'rels', 'application/vnd.openxmlformats-package.relationships+xml');
        $this->writeDefaultType($xml, 'xml', 'application/xml');
        $this->writeOverrideType($xml, '/xl/workbook.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml');
        $this->writeOverrideType($xml, '/xl/worksheets/sheet1.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml');
        $this->writeOverrideType($xml, '/xl/styles.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml');

        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private function buildRootRelsXml(): string
    {
        $xml = $this->newXmlWriter();
        $xml->startElement('Relationships');
        $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/package/2006/relationships');

        $xml->startElement('Relationship');
        $xml->writeAttribute('Id', 'rId1');
        $xml->writeAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument');
        $xml->writeAttribute('Target', 'xl/workbook.xml');
        $xml->endElement();

        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private function buildWorkbookXml(string $sheetName): string
    {
        $xml = $this->newXmlWriter();
        $xml->startElement('workbook');
        $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $xml->writeAttribute('xmlns:r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

        $xml->startElement('sheets');
        $xml->startElement('sheet');
        $xml->writeAttribute('name', $sheetName);
        $xml->writeAttribute('sheetId', '1');
        $xml->writeAttribute('r:id', 'rId1');
        $xml->endElement();
        $xml->endElement();

        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private function buildWorkbookRelsXml(): string
    {
        $xml = $this->newXmlWriter();
        $xml->startElement('Relationships');
        $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/package/2006/relationships');

        $xml->startElement('Relationship');
        $xml->writeAttribute('Id', 'rId1');
        $xml->writeAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet');
        $xml->writeAttribute('Target', 'worksheets/sheet1.xml');
        $xml->endElement();

        $xml->startElement('Relationship');
        $xml->writeAttribute('Id', 'rId2');
        $xml->writeAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles');
        $xml->writeAttribute('Target', 'styles.xml');
        $xml->endElement();

        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private function buildStylesXml(): string
    {
        $xml = $this->newXmlWriter();
        $xml->startElement('styleSheet');
        $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $xml->startElement('fonts');
        $xml->writeAttribute('count', '1');
        $xml->startElement('font');
        $xml->startElement('sz');
        $xml->writeAttribute('val', '11');
        $xml->endElement();
        $xml->startElement('name');
        $xml->writeAttribute('val', 'Calibri');
        $xml->endElement();
        $xml->endElement();
        $xml->endElement();

        $xml->startElement('fills');
        $xml->writeAttribute('count', '2');
        $xml->startElement('fill');
        $xml->startElement('patternFill');
        $xml->writeAttribute('patternType', 'none');
        $xml->endElement();
        $xml->endElement();
        $xml->startElement('fill');
        $xml->startElement('patternFill');
        $xml->writeAttribute('patternType', 'gray125');
        $xml->endElement();
        $xml->endElement();
        $xml->endElement();

        $xml->startElement('borders');
        $xml->writeAttribute('count', '1');
        $xml->startElement('border');
        $xml->writeElement('left');
        $xml->writeElement('right');
        $xml->writeElement('top');
        $xml->writeElement('bottom');
        $xml->writeElement('diagonal');
        $xml->endElement();
        $xml->endElement();

        $xml->startElement('cellStyleXfs');
        $xml->writeAttribute('count', '1');
        $xml->startElement('xf');
        $xml->writeAttribute('numFmtId', '0');
        $xml->writeAttribute('fontId', '0');
        $xml->writeAttribute('fillId', '0');
        $xml->writeAttribute('borderId', '0');
        $xml->endElement();
        $xml->endElement();

        $xml->startElement('cellXfs');
        $xml->writeAttribute('count', '1');
        $xml->startElement('xf');
        $xml->writeAttribute('numFmtId', '0');
        $xml->writeAttribute('fontId', '0');
        $xml->writeAttribute('fillId', '0');
        $xml->writeAttribute('borderId', '0');
        $xml->writeAttribute('xfId', '0');
        $xml->endElement();
        $xml->endElement();

        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    /**
     * @param  list<list<int|float|string>>  $rows
     */
    private function buildWorksheetXml(array $rows): string
    {
        $xml = $this->newXmlWriter();
        $xml->startElement('worksheet');
        $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $xml->startElement('sheetData');

        foreach ($rows as $rowIdx => $row) {
            $excelRow = $rowIdx + 1;
            $xml->startElement('row');
            $xml->writeAttribute('r', (string) $excelRow);

            foreach ($row as $colIdx => $cell) {
                $ref = self::columnLetter($colIdx + 1).$excelRow;

                if (is_int($cell) || (is_float($cell) && is_finite($cell))) {
                    $xml->startElement('c');
                    $xml->writeAttribute('r', $ref);
                    $xml->writeElement('v', (string) $cell);
                    $xml->endElement();

                    continue;
                }

                // Strip illegal XML 1.0 control chars before neutralizing formulas so leading bytes cannot mask a formula prefix.
                $cleaned = $this->stripInvalidXmlChars((string) $cell);
                $safeText = (string) CsvExporter::neutralizeFormula($cleaned);
                $xml->startElement('c');
                $xml->writeAttribute('r', $ref);
                $xml->writeAttribute('t', 'inlineStr');
                $xml->startElement('is');
                $xml->startElement('t');
                $xml->writeAttribute('xml:space', 'preserve');
                $xml->text($safeText);
                $xml->endElement();
                $xml->endElement();
                $xml->endElement();
            }

            $xml->endElement();
        }

        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private function newXmlWriter(): \XMLWriter
    {
        $xml = new \XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8', 'yes');

        return $xml;
    }

    private function writeDefaultType(\XMLWriter $xml, string $extension, string $contentType): void
    {
        $xml->startElement('Default');
        $xml->writeAttribute('Extension', $extension);
        $xml->writeAttribute('ContentType', $contentType);
        $xml->endElement();
    }

    private function writeOverrideType(\XMLWriter $xml, string $partName, string $contentType): void
    {
        $xml->startElement('Override');
        $xml->writeAttribute('PartName', $partName);
        $xml->writeAttribute('ContentType', $contentType);
        $xml->endElement();
    }

    private function sanitizeSheetName(mixed $requested): string
    {
        $raw = is_string($requested) ? $requested : 'OCR Export';
        $clean = (string) preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $raw);
        $clean = trim($this->stripInvalidXmlChars($clean));
        if ($clean === '') {
            return 'OCR Export';
        }

        return mb_substr($clean, 0, 31, 'UTF-8');
    }

    private function stripInvalidXmlChars(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
    }
}
