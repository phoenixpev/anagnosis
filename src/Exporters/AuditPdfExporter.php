<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Targets\ChainOfCustodyHasher;

/**
 * Pure-PHP printable chain-of-custody and extraction audit summary PDF exporter.
 * Masks extracted field values by default unless include_field_values is explicitly enabled.
 *
 * @api
 */
final class AuditPdfExporter implements OcrExporter
{
    private const float PAGE_WIDTH = 595.28;

    private const float PAGE_HEIGHT = 841.89;

    private const float MARGIN_X = 48.0;

    private const float TOP_Y = 790.0;

    private const float BOTTOM_Y = 56.0;

    public function format(): ExportFormat
    {
        return ExportFormat::AuditPdf;
    }

    public function mimeType(): string
    {
        return 'application/pdf';
    }

    public function extension(): string
    {
        return 'audit.pdf';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $rows = $this->buildReportRows($result, $options);
        $contents = $this->renderMultiPagePdf($rows, $result);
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
     * @param  array<string, mixed>  $options
     * @return list<array{text: string, style: 'title'|'heading'|'body'|'mono'|'rule'}>
     */
    private function buildReportRows(OcrResult $result, array $options): array
    {
        $includeValues = ($options['include_field_values'] ?? false) === true;
        $redactor = $includeValues ? null : new LogRedactor;
        $payloadHash = (new ChainOfCustodyHasher)->hashPayload($result->extractedFields);

        $rows = [
            ['text' => 'OCR Chain-of-Custody & Extraction Audit Report', 'style' => 'title'],
            ['text' => 'Generated UTC: '.gmdate('Y-m-d\TH:i:s\Z'), 'style' => 'body'],
            ['text' => '', 'style' => 'rule'],
            ['text' => 'Document Summary', 'style' => 'heading'],
            ['text' => 'Document ID: '.($result->id !== '' ? $result->id : 'N/A'), 'style' => 'body'],
            ['text' => 'SHA-256 Hash: '.($result->fileHash !== '' ? $result->fileHash : 'N/A'), 'style' => 'mono'],
            ['text' => 'Extracted Payload SHA-256: '.$payloadHash, 'style' => 'mono'],
        ];

        $previousHash = $options['previous_hash'] ?? null;
        if (is_string($previousHash) && trim($previousHash) !== '') {
            $rows[] = ['text' => 'Previous Chain Hash: '.trim($previousHash), 'style' => 'mono'];
        }

        $chainHash = $options['chain_hash'] ?? null;
        if (is_string($chainHash) && trim($chainHash) !== '') {
            $rows[] = ['text' => 'Chain Hash: '.trim($chainHash), 'style' => 'mono'];
        }

        $rows[] = ['text' => 'Pages: '.count($result->pages).' | Average Confidence: '.sprintf('%.2f%%', $result->averageConfidence * 100), 'style' => 'body'];
        $rows[] = ['text' => 'Barcodes: '.count($result->barcodes).' | Figures: '.count($result->figures).' | Warnings: '.count($result->warnings), 'style' => 'body'];
        $rows[] = ['text' => 'Quality Score: '.$result->qualityReport->overallScore.' / 100 (Ink Coverage: '.sprintf('%.2f%%', $result->qualityReport->inkCoverageRatio * 100).')', 'style' => 'body'];
        $rows[] = ['text' => '', 'style' => 'rule'];
        $rows[] = ['text' => 'Execution Trace', 'style' => 'heading'];
        $rows[] = ['text' => 'Driver: '.$result->trace->driver.' | Engine: '.$result->trace->engine, 'style' => 'body'];
        $rows[] = ['text' => 'Data Locality: '.$result->trace->dataLocality->value.' | Cache Hit: '.($result->trace->cacheHit ? 'yes' : 'no').' | Retries: '.$result->trace->retryCount, 'style' => 'body'];

        if ($result->trace->stageTimingsMs !== []) {
            $timingParts = [];
            foreach ($result->trace->stageTimingsMs as $stage => $ms) {
                $timingParts[] = "{$stage}={$ms}ms";
            }
            $rows[] = ['text' => 'Timings: '.implode(', ', $timingParts), 'style' => 'mono'];
        }

        if ($result->templateMatch !== null) {
            $rows[] = ['text' => '', 'style' => 'rule'];
            $rows[] = ['text' => 'Template Match', 'style' => 'heading'];
            $rows[] = ['text' => 'Decision: '.$result->templateMatch->decision.' | Template: '.($result->templateMatch->appliedTemplateName ?? $result->templateMatch->appliedTemplateId ?? 'none'), 'style' => 'body'];
            $rows[] = ['text' => 'Score: '.sprintf('%.4F', $result->templateMatch->score), 'style' => 'body'];
        }

        if ($result->extractedFields !== []) {
            $rows[] = ['text' => '', 'style' => 'rule'];
            $rows[] = ['text' => 'Extracted Fields ('.count($result->extractedFields).')', 'style' => 'heading'];
            foreach ($result->extractedFields as $key => $value) {
                if ($includeValues) {
                    $display = is_scalar($value) ? (string) $value : (string) json_encode($value);
                } else {
                    $display = is_scalar($value)
                        ? '[MASKED:'.strlen((string) $value).'_bytes]'
                        : '[MASKED:'.gettype($value).']';
                }
                $rows[] = ['text' => "- {$key}: {$display}", 'style' => 'mono'];
            }
        }

        if ($result->warnings !== []) {
            $rows[] = ['text' => '', 'style' => 'rule'];
            $rows[] = ['text' => 'Warnings ('.count($result->warnings).')', 'style' => 'heading'];
            foreach ($result->warnings as $warning) {
                $pageLabel = $warning->page !== null ? "p{$warning->page}" : 'doc';
                $message = $redactor !== null ? $redactor->redactString($warning->message) : $warning->message;
                $rows[] = ['text' => "[{$warning->severity}] ({$pageLabel}) {$warning->code}: {$message}", 'style' => 'body'];
            }
        }

        $auditEvents = $options['audit_events'] ?? null;
        if (is_array($auditEvents) && $auditEvents !== []) {
            $rows[] = ['text' => '', 'style' => 'rule'];
            $rows[] = ['text' => 'Chain-of-Custody Events', 'style' => 'heading'];
            foreach ($auditEvents as $event) {
                if (is_string($event)) {
                    $eventText = $redactor !== null ? $redactor->redactString($event) : $event;
                    $rows[] = ['text' => '* '.$eventText, 'style' => 'mono'];
                } elseif (is_array($event)) {
                    $time = is_string($event['created_at'] ?? null) ? $event['created_at'] : '';
                    $action = is_string($event['action'] ?? null) ? $event['action'] : 'event';
                    $rawActor = is_string($event['actor'] ?? null) ? $event['actor'] : 'system';
                    $actor = $redactor !== null ? $redactor->redactString($rawActor) : $rawActor;
                    $rows[] = ['text' => trim("{$time} | {$action} | {$actor}"), 'style' => 'mono'];
                }
            }
        }

        return $rows;
    }

    /**
     * @param  list<array{text: string, style: 'title'|'heading'|'body'|'mono'|'rule'}>  $rows
     */
    private function renderMultiPagePdf(array $rows, OcrResult $result): string
    {
        /** @var list<list<string>> $pages */
        $pages = [];
        $current = [];
        $y = self::TOP_Y;

        foreach ($rows as $row) {
            $style = $row['style'];
            if ($style === 'rule') {
                if ($y - 16.0 < self::BOTTOM_Y) {
                    $pages[] = $current;
                    $current = [];
                    $y = self::TOP_Y;
                }
                $y -= 6.0;
                $current[] = sprintf(
                    '0.75 0.78 0.82 RG 0.75 w %.2F %.2F m %.2F %.2F l S 0 0 0 RG',
                    self::MARGIN_X,
                    $y,
                    self::PAGE_WIDTH - self::MARGIN_X,
                    $y,
                );
                $y -= 10.0;

                continue;
            }

            [$fontRef, $fontSize, $leading, $maxChars] = match ($style) {
                'title' => ['/F2', 15.0, 22.0, 62],
                'heading' => ['/F2', 11.5, 17.0, 78],
                'mono' => ['/F3', 8.5, 12.0, 92],
                default => ['/F1', 9.5, 13.5, 92],
            };

            // Transcode UTF-8 to single-byte Windows-1252 before wordwrap so multibyte chars are never split.
            $normalized = $this->normalizePdfText($row['text']);
            $wrapped = $normalized === ''
                ? ['']
                : explode("\n", wordwrap($normalized, $maxChars, "\n", true));

            foreach ($wrapped as $line) {
                if ($y - $leading < self::BOTTOM_Y) {
                    $pages[] = $current;
                    $current = [];
                    $y = self::TOP_Y;
                }
                if ($line !== '') {
                    $current[] = sprintf(
                        'BT %s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET',
                        $fontRef,
                        $fontSize,
                        self::MARGIN_X,
                        $y,
                        $this->escapePdfLiteral($line),
                    );
                }
                $y -= $leading;
            }
        }

        if ($current !== [] || $pages === []) {
            $pages[] = $current;
        }

        $totalPages = count($pages);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
        ];

        $kids = [];
        $nextId = 6;
        $shortId = $result->id !== '' ? $result->id : 'N/A';

        foreach ($pages as $index => $commands) {
            $pageNum = $index + 1;
            $commands[] = sprintf(
                'BT /F1 8.00 Tf 0.40 0.40 0.40 rg 1 0 0 1 %.2F 30.00 Tm (%s) Tj 0 0 0 rg ET',
                self::MARGIN_X,
                $this->escapePdfLiteral($this->normalizePdfText("anagnosis audit summary | {$shortId} | Page {$pageNum} / {$totalPages}")),
            );

            $stream = implode("\n", $commands)."\n";
            $contentId = $nextId++;
            $pageId = $nextId++;

            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents %d 0 R >>',
                self::PAGE_WIDTH,
                self::PAGE_HEIGHT,
                $contentId,
            );
            $kids[] = "{$pageId} 0 R";
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        $maxId = max(array_keys($objects));

        for ($id = 1; $id <= $maxId; $id++) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$objects[$id]}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $size = $maxId + 1;
        $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";

        for ($id = 1; $id <= $maxId; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        $pdf .= "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    private function normalizePdfText(string $text): string
    {
        $encoded = function_exists('iconv')
            ? @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text)
            : $text;

        if (! is_string($encoded)) {
            $encoded = $text;
        }

        return (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $encoded);
    }

    private function escapePdfLiteral(string $encoded): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $encoded);
    }
}
