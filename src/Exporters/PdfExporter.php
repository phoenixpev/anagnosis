<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;

/**
 * Standalone pure-PHP searchable PDF 1.4 exporter (accepts optional pre-built pdf_bytes).
 *
 * Deliberately self-contained with zero dependency on src/Pdf/* builders.
 *
 * @api
 */
final class PdfExporter implements OcrExporter
{
    private const float DEFAULT_PAGE_WIDTH_PT = 595.28;

    private const float DEFAULT_PAGE_HEIGHT_PT = 841.89;

    public function format(): ExportFormat
    {
        return ExportFormat::Pdf;
    }

    public function mimeType(): string
    {
        return 'application/pdf';
    }

    public function extension(): string
    {
        return 'pdf';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $prebuilt = $options['pdf_bytes'] ?? null;
        $contents = is_string($prebuilt) && str_starts_with($prebuilt, '%PDF-')
            ? $prebuilt
            : $this->buildSearchablePdf($result);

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

    private function buildSearchablePdf(OcrResult $result): string
    {
        $pageSpecs = $this->collectPageSpecs($result);

        /** @var array<int, string> $objects */
        $objects = [];

        // Object 1: Catalog, Object 2: Pages tree, Object 3: Standard Helvetica font.
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

        $kids = [];
        $nextId = 4;

        foreach ($pageSpecs as $spec) {
            $contentId = $nextId++;
            $pageId = $nextId++;
            $stream = $spec['stream'];

            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R >> >> /Contents %d 0 R >>',
                $spec['width'],
                $spec['height'],
                $contentId,
            );
            $kids[] = "{$pageId} 0 R";
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        /** @var array<int, int> $offsets */
        $offsets = [0 => 0];
        $maxId = max(array_keys($objects));

        for ($id = 1; $id <= $maxId; $id++) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$objects[$id]}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = $maxId + 1;

        $pdf .= "xref\n0 {$count}\n";
        $pdf .= "0000000000 65535 f \n";

        for ($id = 1; $id <= $maxId; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    /**
     * @return list<array{width: float, height: float, stream: string}>
     */
    private function collectPageSpecs(OcrResult $result): array
    {
        if ($result->pages === []) {
            return [
                [
                    'width' => self::DEFAULT_PAGE_WIDTH_PT,
                    'height' => self::DEFAULT_PAGE_HEIGHT_PT,
                    'stream' => $this->renderPlainTextStream($result->text, self::DEFAULT_PAGE_WIDTH_PT, self::DEFAULT_PAGE_HEIGHT_PT),
                ],
            ];
        }

        $specs = [];

        foreach ($result->pages as $page) {
            [$width, $height] = $this->pageDimensions($page);
            $stream = $this->renderPageStream($page, $width, $height);

            $specs[] = [
                'width' => $width,
                'height' => $height,
                'stream' => $stream,
            ];
        }

        return $specs;
    }

    /**
     * @return array{0: float, 1: float}
     */
    private function pageDimensions(OcrPageResult $page): array
    {
        if ($page->widthPx > 0 && $page->heightPx > 0) {
            $aspect = $page->heightPx / $page->widthPx;
            $width = self::DEFAULT_PAGE_WIDTH_PT;
            $height = max(200.0, min(1400.0, $width * $aspect));

            return [$width, $height];
        }

        return [self::DEFAULT_PAGE_WIDTH_PT, self::DEFAULT_PAGE_HEIGHT_PT];
    }

    private function renderPageStream(OcrPageResult $page, float $width, float $height): string
    {
        $commands = [];

        if ($page->lines !== []) {
            foreach ($page->lines as $line) {
                if (trim($line->text) === '') {
                    continue;
                }

                $x = max(12.0, min($width - 12.0, $line->bbox->x * $width));
                $fontSize = max(6.0, min(28.0, $line->bbox->h * $height * 0.8));
                $y = max(12.0, min($height - 12.0, $height - (($line->bbox->y + $line->bbox->h) * $height)));

                $commands[] = sprintf(
                    'BT /F1 %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET',
                    $fontSize,
                    $x,
                    $y,
                    $this->escapePdfText($line->text),
                );
            }

            return implode("\n", $commands);
        }

        if ($page->words !== []) {
            foreach ($page->words as $word) {
                if (trim($word->text) === '') {
                    continue;
                }

                $x = max(12.0, min($width - 12.0, $word->bbox->x * $width));
                $fontSize = max(6.0, min(28.0, $word->bbox->h * $height * 0.8));
                $y = max(12.0, min($height - 12.0, $height - (($word->bbox->y + $word->bbox->h) * $height)));

                $commands[] = sprintf(
                    'BT /F1 %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET',
                    $fontSize,
                    $x,
                    $y,
                    $this->escapePdfText($word->text),
                );
            }

            return implode("\n", $commands);
        }

        return $this->renderPlainTextStream($page->text(), $width, $height);
    }

    private function renderPlainTextStream(string $text, float $width, float $height): string
    {
        $margin = 48.0;
        $fontSize = 10.0;
        $leading = 14.0;
        $maxChars = max(20, (int) floor(($width - ($margin * 2)) / ($fontSize * 0.55)));
        $y = $height - $margin;
        $commands = [];

        $rawLines = preg_split('/\r\n|\r|\n/', $text) ?: [];

        foreach ($rawLines as $rawLine) {
            $wrapped = $rawLine === ''
                ? ['']
                : explode("\n", wordwrap($rawLine, $maxChars, "\n", true));

            foreach ($wrapped as $line) {
                if ($y < $margin) {
                    break 2;
                }

                if ($line !== '') {
                    $commands[] = sprintf(
                        'BT /F1 %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET',
                        $fontSize,
                        $margin,
                        $y,
                        $this->escapePdfText($line),
                    );
                }

                $y -= $leading;
            }
        }

        return implode("\n", $commands);
    }

    private function escapePdfText(string $text): string
    {
        // Transliterate UTF-8 to Windows-1252 for standard Helvetica /WinAnsiEncoding.
        $encoded = function_exists('iconv')
            ? iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text)
            : $text;

        if (! is_string($encoded)) {
            $encoded = $text;
        }

        // Strip non-printable control characters.
        $encoded = (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $encoded);

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $encoded);
    }
}
