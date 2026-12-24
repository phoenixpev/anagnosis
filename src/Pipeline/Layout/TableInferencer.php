<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Layout;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrWord;

/**
 * Infers tabular column grids and rows from OCR word bounding boxes, separates summary/total rows
 * for exclusion from row items, and stitches continuation tables across consecutive pages.
 *
 * @api
 *
 * @phpstan-type InferredTable array{
 *     page: int,
 *     bbox: BoundingBox,
 *     headers: list<string>,
 *     rows: list<list<string>>,
 *     summary_rows: list<list<string>>,
 *     column_bounds: list<array{x: float, right: float}>
 * }
 * @phpstan-type StitchedTable array{
 *     pages: list<int>,
 *     headers: list<string>,
 *     rows: list<list<string>>,
 *     summary_rows: list<list<string>>,
 *     column_bounds: list<array{x: float, right: float}>
 * }
 */
final class TableInferencer
{
    /** @var list<string> */
    private const array SUMMARY_KEYWORDS = [
        'grand total',
        'sub-total',
        'subtotal',
        'total',
        'amount due',
        'balance due',
        'balance',
        'sum',
        'net',
        'gross',
        'tax',
        'vat',
        'discount',
        'gesamt',
        'summe',
        'sous-total',
        'totale',
        'suma',
        'totaal',
    ];

    /**
     * @return list<InferredTable>
     */
    public function inferFromPage(
        OcrPageResult $page,
        int $minColumns = 2,
        int $minRows = 2,
        float $minCellGap = 0.025,
    ): array {
        $words = $page->words;
        if ($words === [] && $page->lines !== []) {
            foreach ($page->lines as $line) {
                foreach ($line->words as $word) {
                    $words[] = $word;
                }
            }
        }

        if (count($words) < ($minColumns * $minRows)) {
            return [];
        }

        $visualRows = $this->clusterWordsIntoRows($words);
        $multiCellRows = [];

        foreach ($visualRows as $rowWords) {
            $cells = $this->segmentRowIntoCells($rowWords, $minCellGap);
            if (count($cells) >= $minColumns) {
                $multiCellRows[] = [
                    'words' => $rowWords,
                    'cells' => $cells,
                    'y' => $this->rowTop($rowWords),
                    'bottom' => $this->rowBottom($rowWords),
                ];
            }
        }

        if (count($multiCellRows) < $minRows) {
            return [];
        }

        // Group contiguous multi-cell rows separated by modest vertical gaps into table regions.
        $tableGroups = $this->groupContiguousRows($multiCellRows);
        $tables = [];

        foreach ($tableGroups as $group) {
            if (count($group) < $minRows) {
                continue;
            }

            $columnBounds = $this->inferColumnBounds($group, $minColumns);
            if (count($columnBounds) < $minColumns) {
                continue;
            }

            $allGridRows = [];
            $allWords = [];
            foreach ($group as $rowEntry) {
                $allGridRows[] = $this->assignWordsToColumns($rowEntry['words'], $columnBounds);
                foreach ($rowEntry['words'] as $w) {
                    $allWords[] = $w;
                }
            }

            $headers = array_shift($allGridRows);
            if ($headers === null) {
                continue;
            }

            $rows = [];
            $summaryRows = [];
            foreach ($allGridRows as $rowCells) {
                if ($this->isSummaryRow($rowCells)) {
                    $summaryRows[] = $rowCells;
                } else {
                    $rows[] = $rowCells;
                }
            }

            if (count($allGridRows) < max(1, $minRows - 1)) {
                continue;
            }

            $tables[] = [
                'page' => $page->pageNumber,
                'bbox' => $this->unionWordBboxes($allWords),
                'headers' => $headers,
                'rows' => $rows,
                'summary_rows' => $summaryRows,
                'column_bounds' => $columnBounds,
            ];
        }

        return $tables;
    }

    /**
     * Infer tables across multiple pages and optionally stitch consecutive continuation tables.
     *
     * @param  list<OcrPageResult>  $pages
     * @return list<StitchedTable>
     */
    public function inferFromPages(
        array $pages,
        int $minColumns = 2,
        int $minRows = 2,
        bool $stitchContinuations = true,
    ): array {
        /** @var list<array{table: InferredTable}> $collected */
        $collected = [];
        foreach ($pages as $page) {
            foreach ($this->inferFromPage($page, $minColumns, $minRows) as $table) {
                $collected[] = ['table' => $table];
            }
        }

        /** @var list<StitchedTable> $stitched */
        $stitched = [];

        foreach ($collected as $item) {
            $table = $item['table'];
            if ($stitchContinuations && $stitched !== []) {
                $lastIdx = count($stitched) - 1;
                $prev = $stitched[$lastIdx];
                $prevPage = $prev['pages'][count($prev['pages']) - 1];

                if (
                    $table['page'] === $prevPage + 1
                    && $this->columnsAlign($prev['column_bounds'], $table['column_bounds'])
                ) {
                    $stitched[$lastIdx]['pages'][] = $table['page'];
                    // Drop repeated header row when stitching a continuation table.
                    if (! $this->headersMatch($prev['headers'], $table['headers'])) {
                        if ($this->isSummaryRow($table['headers'])) {
                            $stitched[$lastIdx]['summary_rows'][] = $table['headers'];
                        } else {
                            $stitched[$lastIdx]['rows'][] = $table['headers'];
                        }
                    }

                    foreach ($table['rows'] as $row) {
                        $stitched[$lastIdx]['rows'][] = $row;
                    }
                    foreach ($table['summary_rows'] as $summaryRow) {
                        $stitched[$lastIdx]['summary_rows'][] = $summaryRow;
                    }

                    continue;
                }
            }

            $stitched[] = [
                'pages' => [$table['page']],
                'headers' => $table['headers'],
                'rows' => $table['rows'],
                'summary_rows' => $table['summary_rows'],
                'column_bounds' => $table['column_bounds'],
            ];
        }

        return $stitched;
    }

    /**
     * Detect whether a row represents a summary/total line that should be excluded from item rows.
     *
     * @param  list<string>  $cells
     */
    public function isSummaryRow(array $cells): bool
    {
        foreach ($cells as $cell) {
            $trimmed = trim($cell);
            if ($trimmed === '') {
                continue;
            }

            $normalized = mb_strtolower((string) preg_replace('/[:\s]+$/u', '', $trimmed), 'UTF-8');
            foreach (self::SUMMARY_KEYWORDS as $keyword) {
                if (
                    $normalized === $keyword
                    || str_starts_with($normalized, $keyword.' ')
                    || str_starts_with($normalized, $keyword.':')
                ) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    /**
     * Render an inferred or stitched table as GitHub-Flavored Markdown.
     *
     * @param  array{headers: list<string>, rows: list<list<string>>, summary_rows?: list<list<string>>}  $table
     */
    public function toMarkdown(array $table, bool $includeSummaryRows = false): string
    {
        $headers = $table['headers'];
        $colCount = count($headers);
        if ($colCount === 0) {
            return '';
        }

        $escape = static fn (string $value): string => str_replace(
            ['|', "\r", "\n"],
            ['\\|', ' ', ' '],
            trim($value),
        );

        $lines = [
            '| '.implode(' | ', array_map($escape, $headers)).' |',
            '| '.implode(' | ', array_fill(0, $colCount, '---')).' |',
        ];

        $dataRows = $table['rows'];
        if ($includeSummaryRows && isset($table['summary_rows'])) {
            $dataRows = [...$dataRows, ...$table['summary_rows']];
        }

        foreach ($dataRows as $row) {
            $padded = array_pad(array_slice($row, 0, $colCount), $colCount, '');
            $lines[] = '| '.implode(' | ', array_map($escape, $padded)).' |';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<OcrWord>  $words
     * @return list<list<OcrWord>>
     */
    private function clusterWordsIntoRows(array $words): array
    {
        usort($words, static function (OcrWord $a, OcrWord $b): int {
            $cy = $a->bbox->centerY() <=> $b->bbox->centerY();

            return $cy !== 0 ? $cy : ($a->bbox->x <=> $b->bbox->x);
        });

        /** @var list<array{center_y: float, height: float, words: list<OcrWord>}> $rows */
        $rows = [];
        foreach ($words as $word) {
            $placed = false;
            $wCy = $word->bbox->centerY();
            $wH = max(0.005, $word->bbox->h);

            for ($i = count($rows) - 1; $i >= 0; $i--) {
                $row = $rows[$i];
                $tolerance = max(0.006, 0.6 * min($wH, $row['height']));
                if (abs($wCy - $row['center_y']) <= $tolerance) {
                    $row['words'][] = $word;
                    $cnt = count($row['words']);
                    $row['center_y'] = (($row['center_y'] * ($cnt - 1)) + $wCy) / $cnt;
                    $row['height'] = max($row['height'], $wH);
                    $rows[$i] = $row;
                    $placed = true;
                    break;
                }
            }

            if (! $placed) {
                $rows[] = ['center_y' => $wCy, 'height' => $wH, 'words' => [$word]];
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $rowWords = $row['words'];
            usort($rowWords, static fn (OcrWord $a, OcrWord $b): int => $a->bbox->x <=> $b->bbox->x);
            $result[] = $rowWords;
        }

        return $result;
    }

    /**
     * @param  list<OcrWord>  $rowWords
     * @return list<array{x: float, right: float, words: list<OcrWord>}>
     */
    private function segmentRowIntoCells(array $rowWords, float $minCellGap): array
    {
        if ($rowWords === []) {
            return [];
        }

        $cells = [];
        $current = [
            'x' => $rowWords[0]->bbox->x,
            'right' => $rowWords[0]->bbox->right(),
            'words' => [$rowWords[0]],
        ];

        for ($i = 1, $count = count($rowWords); $i < $count; $i++) {
            $word = $rowWords[$i];
            $gap = $word->bbox->x - $current['right'];
            if ($gap >= $minCellGap) {
                $cells[] = $current;
                $current = [
                    'x' => $word->bbox->x,
                    'right' => $word->bbox->right(),
                    'words' => [$word],
                ];
            } else {
                $current['right'] = max($current['right'], $word->bbox->right());
                $current['words'][] = $word;
            }
        }

        $cells[] = $current;

        return $cells;
    }

    /**
     * @param  list<array{words: list<OcrWord>, cells: list<array{x: float, right: float, words: list<OcrWord>}>, y: float, bottom: float}>  $rows
     * @return list<list<array{words: list<OcrWord>, cells: list<array{x: float, right: float, words: list<OcrWord>}>, y: float, bottom: float}>>
     */
    private function groupContiguousRows(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => $a['y'] <=> $b['y']);
        $groups = [[$rows[0]]];

        for ($i = 1, $count = count($rows); $i < $count; $i++) {
            $prevBottom = $rows[$i - 1]['bottom'];
            $currTop = $rows[$i]['y'];
            $rowHeight = max(0.015, $rows[$i]['bottom'] - $currTop);

            if (($currTop - $prevBottom) <= max(0.08, $rowHeight * 4.0)) {
                $groups[count($groups) - 1][] = $rows[$i];
            } else {
                $groups[] = [$rows[$i]];
            }
        }

        return $groups;
    }

    /**
     * Project cell horizontal intervals into 100 bins to infer stable column boundaries.
     *
     * @param  list<array{words: list<OcrWord>, cells: list<array{x: float, right: float, words: list<OcrWord>}>, y: float, bottom: float}>  $group
     * @return list<array{x: float, right: float}>
     */
    private function inferColumnBounds(array $group, int $minColumns): array
    {
        $bins = 200;
        $coverage = array_fill(0, $bins, 0);

        foreach ($group as $rowEntry) {
            foreach ($rowEntry['cells'] as $cell) {
                $startBin = max(0, min($bins - 1, (int) floor($cell['x'] * $bins)));
                $endBin = max($startBin, min($bins - 1, (int) ceil($cell['right'] * $bins)));
                for ($b = $startBin; $b <= $endBin; $b++) {
                    $coverage[$b]++;
                }
            }
        }

        $bounds = [];
        $inCol = false;
        $colStart = 0;

        for ($b = 0; $b < $bins; $b++) {
            if ($coverage[$b] > 0 && ! $inCol) {
                $inCol = true;
                $colStart = $b;
            } elseif ($coverage[$b] === 0 && $inCol) {
                $bounds[] = [
                    'x' => round($colStart / $bins, 4),
                    'right' => round($b / $bins, 4),
                ];
                $inCol = false;
            }
        }
        if ($inCol) {
            $bounds[] = [
                'x' => round($colStart / $bins, 4),
                'right' => 1.0,
            ];
        }

        return count($bounds) >= $minColumns ? $bounds : [];
    }

    /**
     * @param  list<OcrWord>  $rowWords
     * @param  list<array{x: float, right: float}>  $columnBounds
     * @return list<string>
     */
    private function assignWordsToColumns(array $rowWords, array $columnBounds): array
    {
        $cells = array_fill(0, count($columnBounds), []);

        foreach ($rowWords as $word) {
            $cx = $word->bbox->centerX();
            $bestCol = 0;
            $bestDist = INF;

            foreach ($columnBounds as $colIdx => $col) {
                if ($cx >= $col['x'] && $cx <= $col['right']) {
                    $bestCol = $colIdx;
                    break;
                }
                $colCenter = ($col['x'] + $col['right']) / 2.0;
                $dist = abs($cx - $colCenter);
                if ($dist < $bestDist) {
                    $bestDist = $dist;
                    $bestCol = $colIdx;
                }
            }

            $cells[$bestCol][] = $word->text;
        }

        return array_map(static fn (array $tokens): string => implode(' ', $tokens), $cells);
    }

    /**
     * @param  list<array{x: float, right: float}>  $prevCols
     * @param  list<array{x: float, right: float}>  $currCols
     */
    private function columnsAlign(array $prevCols, array $currCols, float $tolerance = 0.06): bool
    {
        if (count($prevCols) !== count($currCols) || $prevCols === []) {
            return false;
        }

        foreach ($prevCols as $idx => $prev) {
            $curr = $currCols[$idx];
            if (abs($prev['x'] - $curr['x']) > $tolerance || abs($prev['right'] - $curr['right']) > $tolerance) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function headersMatch(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }

        foreach ($a as $i => $val) {
            if (mb_strtolower(trim($val), 'UTF-8') !== mb_strtolower(trim($b[$i]), 'UTF-8')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<OcrWord>  $words
     */
    private function rowTop(array $words): float
    {
        $min = 1.0;
        foreach ($words as $w) {
            $min = min($min, $w->bbox->y);
        }

        return $min;
    }

    /**
     * @param  list<OcrWord>  $words
     */
    private function rowBottom(array $words): float
    {
        $max = 0.0;
        foreach ($words as $w) {
            $max = max($max, $w->bbox->bottom());
        }

        return $max;
    }

    /**
     * @param  list<OcrWord>  $words
     */
    private function unionWordBboxes(array $words): BoundingBox
    {
        $union = $words[0]->bbox;
        for ($i = 1, $count = count($words); $i < $count; $i++) {
            $union = $union->union($words[$i]->bbox);
        }

        return $union;
    }

    /**
     * Keep OcrLine referenced only if needed by callers inspecting row structure.
     *
     * @param  list<OcrLine>  $lines
     * @return list<OcrWord>
     */
    public static function flattenWords(array $lines): array
    {
        $words = [];
        foreach ($lines as $line) {
            foreach ($line->words as $word) {
                $words[] = $word;
            }
        }

        return $words;
    }
}
