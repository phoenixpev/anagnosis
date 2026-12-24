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
 * Valid ALTO XML v4 exporter (http://www.loc.gov/standards/alto/ns-v4#)
 * emitting Layout/Page/PrintSpace/TextBlock/TextLine/String elements.
 *
 * @api
 */
final class AltoExporter implements OcrExporter
{
    public function format(): ExportFormat
    {
        return ExportFormat::Alto;
    }

    public function mimeType(): string
    {
        return 'application/xml; charset=UTF-8';
    }

    public function extension(): string
    {
        return 'alto.xml';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $xml = new \XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('alto');
        $xml->writeAttribute('xmlns', 'http://www.loc.gov/standards/alto/ns-v4#');
        $xml->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $xml->writeAttribute('xsi:schemaLocation', 'http://www.loc.gov/standards/alto/ns-v4# https://www.loc.gov/standards/alto/v4/alto-4-2.xsd');

        $xml->startElement('Description');
        $xml->writeElement('MeasurementUnit', 'pixel');
        $xml->startElement('sourceImageInformation');
        $xml->writeElement('fileName', $this->stripInvalidXmlChars($result->id !== '' ? $result->id : 'document'));
        $xml->endElement();
        $xml->startElement('Processing');
        $xml->writeAttribute('ID', 'proc_1');
        $xml->startElement('processingSoftware');
        $xml->writeElement('softwareCreator', 'phoenixpev');
        $xml->writeElement('softwareName', 'anagnosis');
        $xml->endElement();
        $xml->endElement();
        $xml->endElement(); // Description

        $xml->startElement('Layout');

        $blockSeq = 1;
        $lineSeq = 1;
        $wordSeq = 1;

        foreach ($result->pages as $page) {
            $pageW = max(1, $page->widthPx > 0 ? $page->widthPx : 1240);
            $pageH = max(1, $page->heightPx > 0 ? $page->heightPx : 1754);

            $xml->startElement('Page');
            $xml->writeAttribute('ID', 'page_'.$page->pageNumber);
            $xml->writeAttribute('PHYSICAL_IMG_NR', (string) $page->pageNumber);
            $xml->writeAttribute('WIDTH', (string) $pageW);
            $xml->writeAttribute('HEIGHT', (string) $pageH);

            $xml->startElement('PrintSpace');
            $xml->writeAttribute('HPOS', '0');
            $xml->writeAttribute('VPOS', '0');
            $xml->writeAttribute('WIDTH', (string) $pageW);
            $xml->writeAttribute('HEIGHT', (string) $pageH);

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
                $this->writeTextBlock($xml, $block, $pageW, $pageH, $blockSeq, $lineSeq, $wordSeq);
            }

            $xml->endElement(); // PrintSpace
            $xml->endElement(); // Page
        }

        $xml->endElement(); // Layout
        $xml->endElement(); // alto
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

    private function writeTextBlock(
        \XMLWriter $xml,
        OcrBlock $block,
        int $pageW,
        int $pageH,
        int &$blockSeq,
        int &$lineSeq,
        int &$wordSeq,
    ): void {
        $px = $block->bbox->clamp()->toPixels($pageW, $pageH);

        $xml->startElement('TextBlock');
        $xml->writeAttribute('ID', 'block_'.$blockSeq++);
        $xml->writeAttribute('HPOS', (string) $px['x']);
        $xml->writeAttribute('VPOS', (string) $px['y']);
        $xml->writeAttribute('WIDTH', (string) $px['w']);
        $xml->writeAttribute('HEIGHT', (string) $px['h']);

        foreach ($block->lines as $line) {
            $lpx = $line->bbox->clamp()->toPixels($pageW, $pageH);

            $xml->startElement('TextLine');
            $xml->writeAttribute('ID', 'line_'.$lineSeq++);
            $xml->writeAttribute('HPOS', (string) $lpx['x']);
            $xml->writeAttribute('VPOS', (string) $lpx['y']);
            $xml->writeAttribute('WIDTH', (string) $lpx['w']);
            $xml->writeAttribute('HEIGHT', (string) $lpx['h']);

            if ($line->words !== []) {
                $wordCount = count($line->words);
                foreach ($line->words as $idx => $word) {
                    $wpx = $word->bbox->clamp()->toPixels($pageW, $pageH);
                    $xml->startElement('String');
                    $xml->writeAttribute('ID', 'str_'.$wordSeq++);
                    $xml->writeAttribute('CONTENT', $this->stripInvalidXmlChars($word->text));
                    $xml->writeAttribute('HPOS', (string) $wpx['x']);
                    $xml->writeAttribute('VPOS', (string) $wpx['y']);
                    $xml->writeAttribute('WIDTH', (string) $wpx['w']);
                    $xml->writeAttribute('HEIGHT', (string) $wpx['h']);
                    $xml->writeAttribute('WC', sprintf('%.4F', max(0.0, min(1.0, $word->confidence))));
                    $xml->endElement();

                    if ($idx < $wordCount - 1) {
                        $nextPx = $line->words[$idx + 1]->bbox->clamp()->toPixels($pageW, $pageH);
                        $spX = $wpx['x'] + $wpx['w'];
                        $spW = max(1, $nextPx['x'] - $spX);
                        $xml->startElement('SP');
                        $xml->writeAttribute('HPOS', (string) $spX);
                        $xml->writeAttribute('VPOS', (string) $wpx['y']);
                        $xml->writeAttribute('WIDTH', (string) $spW);
                        $xml->endElement();
                    }
                }
            } else {
                $xml->startElement('String');
                $xml->writeAttribute('ID', 'str_'.$wordSeq++);
                $xml->writeAttribute('CONTENT', $this->stripInvalidXmlChars($line->text));
                $xml->writeAttribute('HPOS', (string) $lpx['x']);
                $xml->writeAttribute('VPOS', (string) $lpx['y']);
                $xml->writeAttribute('WIDTH', (string) $lpx['w']);
                $xml->writeAttribute('HEIGHT', (string) $lpx['h']);
                $xml->writeAttribute('WC', sprintf('%.4F', max(0.0, min(1.0, $line->confidence))));
                $xml->endElement();
            }

            $xml->endElement(); // TextLine
        }

        $xml->endElement(); // TextBlock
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
