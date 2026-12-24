<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Enums\ExportFormat;

/**
 * Valid PAGE XML exporter (http://schema.primaresearch.org/PAGE/gts/pagecontent/2019-07-15)
 * emitting PcGts/Page/TextRegion/TextLine/Word elements with polygon Coords and TextEquiv.
 *
 * @api
 */
final class PageXmlExporter implements OcrExporter
{
    public function format(): ExportFormat
    {
        return ExportFormat::PageXml;
    }

    public function mimeType(): string
    {
        return 'application/xml; charset=UTF-8';
    }

    public function extension(): string
    {
        return 'page.xml';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $xml = new \XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('PcGts');
        $xml->writeAttribute('xmlns', 'http://schema.primaresearch.org/PAGE/gts/pagecontent/2019-07-15');
        $xml->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $xml->writeAttribute('xsi:schemaLocation', 'http://schema.primaresearch.org/PAGE/gts/pagecontent/2019-07-15 http://schema.primaresearch.org/PAGE/gts/pagecontent/2019-07-15/pagecontent.xsd');

        $xml->startElement('Metadata');
        $xml->writeElement('Creator', 'phoenixpev/anagnosis');
        $xml->writeElement('Created', $now);
        $xml->writeElement('LastChange', $now);
        $xml->endElement();

        $regionSeq = 1;
        $lineSeq = 1;
        $wordSeq = 1;

        foreach ($result->pages as $page) {
            $pageW = max(1, $page->widthPx > 0 ? $page->widthPx : 1240);
            $pageH = max(1, $page->heightPx > 0 ? $page->heightPx : 1754);

            $xml->startElement('Page');
            $xml->writeAttribute('imageFilename', $this->stripInvalidXmlChars(sprintf('%s_p%d', $result->id !== '' ? $result->id : 'page', $page->pageNumber)));
            $xml->writeAttribute('imageWidth', (string) $pageW);
            $xml->writeAttribute('imageHeight', (string) $pageH);

            $blocks = $page->blocks;
            if ($blocks === [] && $page->lines !== []) {
                $blocks = [new OcrBlock(
                    text: $page->text(),
                    confidence: $page->averageConfidence,
                    bbox: $this->unionBboxes(array_map(static fn (OcrLine $l): BoundingBox => $l->bbox, $page->lines)),
                    lines: $page->lines,
                )];
            } elseif ($blocks === [] && $page->words !== []) {
                $line = new OcrLine(
                    text: implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $page->words)),
                    confidence: $page->averageConfidence,
                    bbox: $this->unionBboxes(array_map(static fn (OcrWord $w): BoundingBox => $w->bbox, $page->words)),
                    words: $page->words,
                );
                $blocks = [new OcrBlock(
                    text: $line->text,
                    confidence: $page->averageConfidence,
                    bbox: $line->bbox,
                    lines: [$line],
                )];
            }

            foreach ($blocks as $block) {
                $this->writeTextRegion($xml, $block, $pageW, $pageH, $regionSeq, $lineSeq, $wordSeq);
            }

            $xml->endElement(); // Page
        }

        $xml->endElement(); // PcGts
        $xml->endDocument();

        $contents = $xml->outputMemory();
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

    private function writeTextRegion(
        \XMLWriter $xml,
        OcrBlock $block,
        int $pageW,
        int $pageH,
        int &$regionSeq,
        int &$lineSeq,
        int &$wordSeq,
    ): void {
        $xml->startElement('TextRegion');
        $xml->writeAttribute('id', 'r'.$regionSeq++);
        $this->writeCoords($xml, $block->bbox, $pageW, $pageH);

        foreach ($block->lines as $line) {
            $xml->startElement('TextLine');
            $xml->writeAttribute('id', 'l'.$lineSeq++);
            $this->writeCoords($xml, $line->bbox, $pageW, $pageH);

            foreach ($line->words as $word) {
                $xml->startElement('Word');
                $xml->writeAttribute('id', 'w'.$wordSeq++);
                $this->writeCoords($xml, $word->bbox, $pageW, $pageH);
                $this->writeTextEquiv($xml, $word->text, $word->confidence);
                $xml->endElement(); // Word
            }

            $this->writeTextEquiv($xml, $line->text, $line->confidence);
            $xml->endElement(); // TextLine
        }

        $this->writeTextEquiv($xml, $block->text, $block->confidence);
        $xml->endElement(); // TextRegion
    }

    private function writeCoords(\XMLWriter $xml, BoundingBox $bbox, int $pageW, int $pageH): void
    {
        $px = $bbox->clamp()->toPixels($pageW, $pageH);
        $x0 = $px['x'];
        $y0 = $px['y'];
        $x1 = min($pageW, $x0 + max(0, $px['w']));
        $y1 = min($pageH, $y0 + max(0, $px['h']));

        $xml->startElement('Coords');
        $xml->writeAttribute('points', sprintf('%d,%d %d,%d %d,%d %d,%d', $x0, $y0, $x1, $y0, $x1, $y1, $x0, $y1));
        $xml->endElement();
    }

    private function writeTextEquiv(\XMLWriter $xml, string $text, float $confidence): void
    {
        $xml->startElement('TextEquiv');
        $xml->writeAttribute('conf', sprintf('%.4F', max(0.0, min(1.0, $confidence))));
        $xml->writeElement('Unicode', $this->stripInvalidXmlChars($text));
        $xml->endElement();
    }

    /**
     * @param  list<BoundingBox>  $bboxes
     */
    private function unionBboxes(array $bboxes): BoundingBox
    {
        if ($bboxes === []) {
            return new BoundingBox(0.0, 0.0, 0.0, 0.0);
        }

        $result = $bboxes[0];
        $count = count($bboxes);
        for ($i = 1; $i < $count; $i++) {
            $result = $result->union($bboxes[$i]);
        }

        return $result->clamp();
    }

    private function stripInvalidXmlChars(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
    }
}
