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
 * Valid XHTML hOCR 1.2 exporter emitting ocr_page, ocr_carea, ocr_line, and ocrx_word
 * elements with pixel bounding boxes and x_wconf scores (0-100).
 *
 * @api
 */
final class HocrExporter implements OcrExporter
{
    public function format(): ExportFormat
    {
        return ExportFormat::Hocr;
    }

    public function mimeType(): string
    {
        return 'text/vnd.hocr+html; charset=UTF-8';
    }

    public function extension(): string
    {
        return 'hocr';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $xml = new \XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->writeDtd('html', '-//W3C//DTD XHTML 1.0 Transitional//EN', 'http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd');

        $xml->startElement('html');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/1999/xhtml');
        $xml->writeAttribute('xml:lang', 'en');
        $xml->writeAttribute('lang', 'en');

        $xml->startElement('head');
        $xml->writeElement('title', $this->stripInvalidXmlChars($result->id !== '' ? $result->id : 'OCR Export'));
        $this->writeMeta($xml, 'Content-Type', 'text/html; charset=utf-8', true);
        $this->writeMeta($xml, 'ocr-system', 'phoenixpev/anagnosis');
        $this->writeMeta($xml, 'ocr-capabilities', 'ocr_page ocr_carea ocr_line ocrx_word');
        $xml->endElement(); // head

        $xml->startElement('body');

        $lineSeq = 1;
        $wordSeq = 1;
        $blockSeq = 1;

        foreach ($result->pages as $page) {
            $pageW = max(1, $page->widthPx > 0 ? $page->widthPx : 1240);
            $pageH = max(1, $page->heightPx > 0 ? $page->heightPx : 1754);

            $xml->startElement('div');
            $xml->writeAttribute('class', 'ocr_page');
            $xml->writeAttribute('id', 'page_'.$page->pageNumber);
            $xml->writeAttribute('title', sprintf('bbox 0 0 %d %d; ppageno %d', $pageW, $pageH, $page->pageNumber - 1));

            if ($page->blocks !== []) {
                foreach ($page->blocks as $block) {
                    $this->writeBlock($xml, $block, $pageW, $pageH, $blockSeq, $lineSeq, $wordSeq);
                }
            } elseif ($page->lines !== []) {
                $this->writeSyntheticBlock($xml, $page->lines, $pageW, $pageH, $blockSeq, $lineSeq, $wordSeq);
            } elseif ($page->words !== []) {
                $line = new OcrLine(
                    text: implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $page->words)),
                    confidence: $page->averageConfidence,
                    bbox: $this->unionBboxes(array_map(static fn (OcrWord $w): BoundingBox => $w->bbox, $page->words)),
                    words: $page->words,
                );
                $this->writeSyntheticBlock($xml, [$line], $pageW, $pageH, $blockSeq, $lineSeq, $wordSeq);
            }

            $xml->endElement(); // ocr_page
        }

        $xml->endElement(); // body
        $xml->endElement(); // html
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

    private function writeBlock(
        \XMLWriter $xml,
        OcrBlock $block,
        int $pageW,
        int $pageH,
        int &$blockSeq,
        int &$lineSeq,
        int &$wordSeq,
    ): void {
        [$x0, $y0, $x1, $y1] = $this->toPixelCoords($block->bbox->toPixels($pageW, $pageH), $pageW, $pageH);

        $xml->startElement('div');
        $xml->writeAttribute('class', 'ocr_carea');
        $xml->writeAttribute('id', 'block_'.$blockSeq++);
        $xml->writeAttribute('title', "bbox {$x0} {$y0} {$x1} {$y1}");

        foreach ($block->lines as $line) {
            $this->writeLine($xml, $line, $pageW, $pageH, $lineSeq, $wordSeq);
        }

        $xml->endElement();
    }

    /**
     * @param  list<OcrLine>  $lines
     */
    private function writeSyntheticBlock(
        \XMLWriter $xml,
        array $lines,
        int $pageW,
        int $pageH,
        int &$blockSeq,
        int &$lineSeq,
        int &$wordSeq,
    ): void {
        if ($lines !== []) {
            $blockBbox = $this->unionBboxes(array_map(static fn (OcrLine $l): BoundingBox => $l->bbox, $lines));
            [$x0, $y0, $x1, $y1] = $this->toPixelCoords($blockBbox->toPixels($pageW, $pageH), $pageW, $pageH);
        } else {
            [$x0, $y0, $x1, $y1] = [0, 0, $pageW, $pageH];
        }

        $xml->startElement('div');
        $xml->writeAttribute('class', 'ocr_carea');
        $xml->writeAttribute('id', 'block_'.$blockSeq++);
        $xml->writeAttribute('title', "bbox {$x0} {$y0} {$x1} {$y1}");

        foreach ($lines as $line) {
            $this->writeLine($xml, $line, $pageW, $pageH, $lineSeq, $wordSeq);
        }

        $xml->endElement();
    }

    private function writeLine(
        \XMLWriter $xml,
        OcrLine $line,
        int $pageW,
        int $pageH,
        int &$lineSeq,
        int &$wordSeq,
    ): void {
        [$x0, $y0, $x1, $y1] = $this->toPixelCoords($line->bbox->toPixels($pageW, $pageH), $pageW, $pageH);

        $xml->startElement('span');
        $xml->writeAttribute('class', 'ocr_line');
        $xml->writeAttribute('id', 'line_'.$lineSeq++);
        $xml->writeAttribute('title', "bbox {$x0} {$y0} {$x1} {$y1}");

        if ($line->words !== []) {
            foreach ($line->words as $word) {
                $this->writeWord($xml, $word, $pageW, $pageH, $wordSeq);
            }
        } else {
            $conf = max(0, min(100, (int) round($line->confidence * 100)));
            $xml->startElement('span');
            $xml->writeAttribute('class', 'ocrx_word');
            $xml->writeAttribute('id', 'word_'.$wordSeq++);
            $xml->writeAttribute('title', "bbox {$x0} {$y0} {$x1} {$y1}; x_wconf {$conf}");
            $xml->text($this->stripInvalidXmlChars($line->text));
            $xml->endElement();
        }

        $xml->endElement();
    }

    private function writeWord(
        \XMLWriter $xml,
        OcrWord $word,
        int $pageW,
        int $pageH,
        int &$wordSeq,
    ): void {
        [$x0, $y0, $x1, $y1] = $this->toPixelCoords($word->bbox->toPixels($pageW, $pageH), $pageW, $pageH);
        $conf = max(0, min(100, (int) round($word->confidence * 100)));

        $xml->startElement('span');
        $xml->writeAttribute('class', 'ocrx_word');
        $xml->writeAttribute('id', 'word_'.$wordSeq++);
        $xml->writeAttribute('title', "bbox {$x0} {$y0} {$x1} {$y1}; x_wconf {$conf}");
        $xml->text($this->stripInvalidXmlChars($word->text));
        $xml->endElement();
    }

    private function writeMeta(\XMLWriter $xml, string $name, string $content, bool $httpEquiv = false): void
    {
        $xml->startElement('meta');
        $xml->writeAttribute($httpEquiv ? 'http-equiv' : 'name', $this->stripInvalidXmlChars($name));
        $xml->writeAttribute('content', $this->stripInvalidXmlChars($content));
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

    /**
     * @param  array{x: int, y: int, w: int, h: int}  $px
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private function toPixelCoords(array $px, int $pageW, int $pageH): array
    {
        $x0 = max(0, min($pageW, $px['x']));
        $y0 = max(0, min($pageH, $px['y']));
        $x1 = max($x0, min($pageW, $px['x'] + max(0, $px['w'])));
        $y1 = max($y0, min($pageH, $px['y'] + max(0, $px['h'])));

        return [$x0, $y0, $x1, $y1];
    }
}
