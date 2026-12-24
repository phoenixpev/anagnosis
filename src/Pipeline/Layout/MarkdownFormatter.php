<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Layout;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;

/**
 * Zero-AI structural Markdown formatter (headings, lists, tables, reading order)
 * with heading-aware semantic chunking for downstream indexing or review.
 *
 * @api
 */
final class MarkdownFormatter
{
    public function __construct(
        private readonly HeaderFooterMask $headerFooterMask = new HeaderFooterMask,
        private readonly XyCutColumnSegmenter $columnSegmenter = new XyCutColumnSegmenter,
        private readonly TableInferencer $tableInferencer = new TableInferencer,
    ) {}

    public function format(OcrResult $result, bool $stripRepeatedHeadersFooters = true): string
    {
        $pages = $stripRepeatedHeadersFooters
            ? $this->headerFooterMask->strip($result->pages)
            : $result->pages;

        $sections = [];
        foreach ($pages as $page) {
            $ordered = $this->columnSegmenter->segment($page);
            $tables = $this->tableInferencer->inferFromPage($ordered);
            $formatted = trim($this->formatPage($ordered, $tables));
            if ($formatted !== '') {
                $sections[] = $formatted;
            }
        }

        return implode("\n\n---\n\n", $sections);
    }

    /**
     * @param  list<array{page: int, bbox: BoundingBox, headers: list<string>, rows: list<list<string>>, summary_rows: list<list<string>>, column_bounds: list<array{x: float, right: float}>}>  $tables
     */
    public function formatPage(OcrPageResult $page, array $tables = []): string
    {
        if ($page->lines === [] && $page->blocks === []) {
            return trim($page->text());
        }

        $medianHeight = $this->computeMedianLineHeight($page);
        $tableRanges = array_map(
            static fn (array $table): BoundingBox => $table['bbox'],
            $tables,
        );
        $emittedTables = [];
        $parts = [];

        $lines = $page->lines;
        if ($lines === []) {
            foreach ($page->blocks as $block) {
                foreach ($block->lines as $line) {
                    $lines[] = $line;
                }
            }
        }

        $blockTypeByLine = [];
        foreach ($page->blocks as $block) {
            foreach ($block->lines as $line) {
                $blockTypeByLine[spl_object_id($line)] = $block->blockType;
            }
        }

        foreach ($lines as $line) {
            $matchingTableIdx = $this->findContainingTableIndex($line->bbox, $tableRanges);
            if ($matchingTableIdx !== null) {
                if (! isset($emittedTables[$matchingTableIdx])) {
                    $emittedTables[$matchingTableIdx] = true;
                    $mdTable = $this->tableInferencer->toMarkdown($tables[$matchingTableIdx], includeSummaryRows: true);
                    if ($mdTable !== '') {
                        $parts[] = $mdTable;
                    }
                }

                continue;
            }

            $text = trim($line->text);
            if ($text === '') {
                continue;
            }

            $blockType = $blockTypeByLine[spl_object_id($line)] ?? 'paragraph';
            $parts[] = $this->formatLine($line, $text, $medianHeight, $blockType);
        }

        return implode("\n\n", $parts);
    }

    /**
     * Split Markdown into heading-aware chunks, subdividing oversized sections cleanly on line boundaries.
     *
     * @return list<array{heading: ?string, level: int, content: string, start_offset: int, end_offset: int}>
     */
    public function chunkByHeadings(string $markdown, int $maxChunkChars = 2000, int $overlapChars = 0): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        if (trim($normalized) === '') {
            return [];
        }

        $safeMax = max(100, $maxChunkChars);
        $safeOverlap = max(0, min((int) floor($safeMax / 2), $overlapChars));
        $length = strlen($normalized);

        /** @var list<array{heading: ?string, level: int, content: string, start_offset: int, end_offset: int}> $sections */
        $sections = [];
        $currentHeading = null;
        $currentLevel = 0;
        $sectionStart = 0;
        $buffer = '';
        $offset = 0;

        foreach (explode("\n", $normalized) as $idx => $line) {
            $lineBytes = strlen($line) + ($offset + strlen($line) < $length ? 1 : 0);

            if (preg_match('/^(#{1,6})\s+(.+?)\s*$/', $line, $headingMatch) === 1) {
                if (trim($buffer) !== '') {
                    $sections[] = [
                        'heading' => $currentHeading,
                        'level' => $currentLevel,
                        'content' => trim($buffer),
                        'start_offset' => $sectionStart,
                        'end_offset' => $offset,
                    ];
                }

                $currentHeading = trim($headingMatch[2]);
                $currentLevel = strlen($headingMatch[1]);
                $sectionStart = $offset;
                $buffer = $line."\n";
            } else {
                $buffer .= $line."\n";
            }

            $offset += $lineBytes;
        }

        if (trim($buffer) !== '') {
            $sections[] = [
                'heading' => $currentHeading,
                'level' => $currentLevel,
                'content' => trim($buffer),
                'start_offset' => $sectionStart,
                'end_offset' => $length,
            ];
        }

        // Subdivide any section exceeding $safeMax while retaining heading context.
        $chunks = [];
        foreach ($sections as $section) {
            if (mb_strlen($section['content'], 'UTF-8') <= $safeMax) {
                $chunks[] = $section;

                continue;
            }

            $text = $section['content'];
            $cursor = 0;
            $totalChars = mb_strlen($text, 'UTF-8');

            while ($cursor < $totalChars) {
                $slice = mb_substr($text, $cursor, $safeMax, 'UTF-8');
                $sliceLen = mb_strlen($slice, 'UTF-8');

                if ($cursor + $sliceLen < $totalChars) {
                    $lastNewline = mb_strrpos($slice, "\n", 0, 'UTF-8');
                    if ($lastNewline !== false && $lastNewline > (int) ($safeMax * 0.4)) {
                        $slice = mb_substr($slice, 0, $lastNewline, 'UTF-8');
                        $sliceLen = mb_strlen($slice, 'UTF-8');
                    }
                }

                $trimmedSlice = trim($slice);
                if ($trimmedSlice !== '') {
                    $chunks[] = [
                        'heading' => $section['heading'],
                        'level' => $section['level'],
                        'content' => $trimmedSlice,
                        'start_offset' => $section['start_offset'] + strlen(mb_substr($text, 0, $cursor, 'UTF-8')),
                        'end_offset' => $section['start_offset'] + strlen(mb_substr($text, 0, $cursor + $sliceLen, 'UTF-8')),
                    ];
                }

                if ($cursor + $sliceLen >= $totalChars) {
                    break;
                }

                $step = max(1, $sliceLen - $safeOverlap);
                $cursor += $step;
            }
        }

        return $chunks;
    }

    private function formatLine(OcrLine $line, string $text, float $medianHeight, string $blockType): string
    {
        // Normalize bullet symbols.
        if (preg_match('/^[•◦▪\-*]\s+(.+)$/u', $text, $bulletMatch) === 1) {
            return '- '.trim($bulletMatch[1]);
        }

        // Preserve numbered lists verbatim.
        if (preg_match('/^\d+[.)]\s+/', $text) === 1) {
            return $text;
        }

        $isShort = mb_strlen($text, 'UTF-8') <= 100 && ! str_ends_with($text, '.');
        $heightRatio = $medianHeight > 0.0 ? ($line->bbox->h / $medianHeight) : 1.0;

        if ($blockType === 'heading' || ($isShort && $heightRatio >= 1.85)) {
            return '# '.$text;
        }

        if ($isShort && $heightRatio >= 1.50) {
            return '## '.$text;
        }

        $allBold = $line->words !== [] && array_reduce(
            $line->words,
            static fn (bool $carry, $w): bool => $carry && $w->isBoldEstimate,
            true,
        );

        if ($isShort && ($heightRatio >= 1.25 || $allBold)) {
            return '### '.$text;
        }

        if ($blockType === 'footnote') {
            return '> '.$text;
        }

        return $text;
    }

    private function computeMedianLineHeight(OcrPageResult $page): float
    {
        $heights = [];
        foreach ($page->lines as $line) {
            if ($line->bbox->h > 0.0) {
                $heights[] = $line->bbox->h;
            }
        }

        if ($heights === []) {
            foreach ($page->blocks as $block) {
                if ($block instanceof OcrBlock) {
                    foreach ($block->lines as $line) {
                        if ($line->bbox->h > 0.0) {
                            $heights[] = $line->bbox->h;
                        }
                    }
                }
            }
        }

        if ($heights === []) {
            return 0.0;
        }

        sort($heights);
        $count = count($heights);
        $mid = intdiv($count, 2);

        return $count % 2 === 1
            ? $heights[$mid]
            : ($heights[$mid - 1] + $heights[$mid]) / 2.0;
    }

    /**
     * @param  list<BoundingBox>  $tableBoxes
     */
    private function findContainingTableIndex(BoundingBox $lineBox, array $tableBoxes): ?int
    {
        $cy = $lineBox->centerY();
        $cx = $lineBox->centerX();

        foreach ($tableBoxes as $idx => $tableBox) {
            if ($tableBox->containsPoint($cx, $cy) || $tableBox->intersectionArea($lineBox) > ($lineBox->area() * 0.5)) {
                return $idx;
            }
        }

        return null;
    }
}
