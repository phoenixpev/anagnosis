<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai;

/**
 * Builds deterministic line-level diff hunks between original OCR text and AI-proposed text,
 * and applies selectively accepted hunks losslessly.
 *
 * @api
 */
final class DiffHunkBuilder
{
    /**
     * Maximum DP cell budget for LCS diffing before falling back to a single replace hunk.
     */
    private const int MAX_DP_CELLS = 250_000;

    /**
     * Build ordered line-level diff hunks between `$original` and `$proposed`.
     *
     * @return list<array{
     *     id: string,
     *     type: 'equal'|'insert'|'delete'|'replace',
     *     original_lines: list<string>,
     *     proposed_lines: list<string>,
     *     start_line: int
     * }>
     */
    public function build(string $original, string $proposed): array
    {
        $originalLines = self::splitLines($original);
        $proposedLines = self::splitLines($proposed);

        $origCount = count($originalLines);
        $propCount = count($proposedLines);

        if ($origCount === 0 && $propCount === 0) {
            return [];
        }

        // Trim common leading and trailing lines first to keep DP work minimal.
        $prefixLen = 0;
        $maxPrefix = min($origCount, $propCount);
        while ($prefixLen < $maxPrefix && $originalLines[$prefixLen] === $proposedLines[$prefixLen]) {
            $prefixLen++;
        }

        $suffixLen = 0;
        $maxSuffix = min($origCount - $prefixLen, $propCount - $prefixLen);
        while (
            $suffixLen < $maxSuffix
            && $originalLines[$origCount - 1 - $suffixLen] === $proposedLines[$propCount - 1 - $suffixLen]
        ) {
            $suffixLen++;
        }

        /** @var list<array{type: 'equal'|'insert'|'delete'|'replace', original_lines: list<string>, proposed_lines: list<string>, start_line: int}> $rawHunks */
        $rawHunks = [];

        if ($prefixLen > 0) {
            $prefixLines = array_slice($originalLines, 0, $prefixLen);
            $rawHunks[] = [
                'type' => 'equal',
                'original_lines' => $prefixLines,
                'proposed_lines' => $prefixLines,
                'start_line' => 1,
            ];
        }

        $origMid = array_slice($originalLines, $prefixLen, $origCount - $prefixLen - $suffixLen);
        $propMid = array_slice($proposedLines, $prefixLen, $propCount - $prefixLen - $suffixLen);
        $midStartLine = $prefixLen + 1;

        foreach ($this->diffMiddle($origMid, $propMid, $midStartLine) as $middleHunk) {
            $rawHunks[] = $middleHunk;
        }

        if ($suffixLen > 0) {
            $suffixStart = $origCount - $suffixLen;
            $suffixLines = array_slice($originalLines, $suffixStart, $suffixLen);
            $rawHunks[] = [
                'type' => 'equal',
                'original_lines' => $suffixLines,
                'proposed_lines' => $suffixLines,
                'start_line' => $suffixStart + 1,
            ];
        }

        $hunks = [];
        foreach ($rawHunks as $index => $hunk) {
            $hunks[] = [
                'id' => 'hunk-'.($index + 1),
                'type' => $hunk['type'],
                'original_lines' => $hunk['original_lines'],
                'proposed_lines' => $hunk['proposed_lines'],
                'start_line' => $hunk['start_line'],
            ];
        }

        return $hunks;
    }

    /**
     * Reconstruct text by applying only hunks whose IDs appear in `$acceptedIds`.
     *
     * Supports both full hunk lists (including `'equal'` hunks) and filtered lists
     * containing only changed hunks.
     *
     * @param  list<array{
     *     id: string,
     *     type: 'equal'|'insert'|'delete'|'replace',
     *     original_lines: list<string>,
     *     proposed_lines: list<string>,
     *     start_line: int
     * }>  $hunks
     * @param  list<string>  $acceptedIds
     */
    public function applyAcceptedHunks(string $original, array $hunks, array $acceptedIds): string
    {
        if ($hunks === []) {
            return $original;
        }

        $originalLines = self::splitLines($original);
        $accepted = array_fill_keys($acceptedIds, true);

        // Preserve original relative order for hunks anchored on the same start_line.
        $indexed = [];
        foreach ($hunks as $position => $hunk) {
            $indexed[] = ['position' => $position, 'hunk' => $hunk];
        }

        usort(
            $indexed,
            static fn (array $a, array $b): int => ($a['hunk']['start_line'] <=> $b['hunk']['start_line'])
                ?: ($a['position'] <=> $b['position']),
        );

        /** @var list<string> $result */
        $result = [];
        $cursor = 0;

        foreach ($indexed as $entry) {
            $hunk = $entry['hunk'];
            $hunkStart = max(0, $hunk['start_line'] - 1);

            if ($hunkStart > $cursor) {
                foreach (array_slice($originalLines, $cursor, $hunkStart - $cursor) as $line) {
                    $result[] = $line;
                }
                $cursor = $hunkStart;
            }

            if ($hunk['type'] === 'equal') {
                foreach ($hunk['original_lines'] as $line) {
                    $result[] = $line;
                }
                $cursor = max($cursor, $hunkStart + count($hunk['original_lines']));

                continue;
            }

            $selectedLines = isset($accepted[$hunk['id']])
                ? $hunk['proposed_lines']
                : $hunk['original_lines'];

            foreach ($selectedLines as $line) {
                $result[] = $line;
            }

            $cursor = max($cursor, $hunkStart + count($hunk['original_lines']));
        }

        if ($cursor < count($originalLines)) {
            foreach (array_slice($originalLines, $cursor) as $line) {
                $result[] = $line;
            }
        }

        return implode("\n", $result);
    }

    /**
     * @param  list<string>  $origMid
     * @param  list<string>  $propMid
     * @return list<array{type: 'equal'|'insert'|'delete'|'replace', original_lines: list<string>, proposed_lines: list<string>, start_line: int}>
     */
    private function diffMiddle(array $origMid, array $propMid, int $startLine): array
    {
        $m = count($origMid);
        $n = count($propMid);

        if ($m === 0 && $n === 0) {
            return [];
        }

        if ($m === 0) {
            return [[
                'type' => 'insert',
                'original_lines' => [],
                'proposed_lines' => $propMid,
                'start_line' => $startLine,
            ]];
        }

        if ($n === 0) {
            return [[
                'type' => 'delete',
                'original_lines' => $origMid,
                'proposed_lines' => [],
                'start_line' => $startLine,
            ]];
        }

        if (($m * $n) > self::MAX_DP_CELLS) {
            return [[
                'type' => 'replace',
                'original_lines' => $origMid,
                'proposed_lines' => $propMid,
                'start_line' => $startLine,
            ]];
        }

        // Build bottom-up LCS length table so backtracking walks forward naturally.
        /** @var list<list<int>> $lcs */
        $lcs = array_fill(0, $m + 1, array_fill(0, $n + 1, 0));

        for ($i = $m - 1; $i >= 0; $i--) {
            for ($j = $n - 1; $j >= 0; $j--) {
                if ($origMid[$i] === $propMid[$j]) {
                    $lcs[$i][$j] = $lcs[$i + 1][$j + 1] + 1;
                } else {
                    $down = $lcs[$i + 1][$j];
                    $right = $lcs[$i][$j + 1];
                    $lcs[$i][$j] = $down >= $right ? $down : $right;
                }
            }
        }

        /** @var list<array{type: 'equal'|'insert'|'delete'|'replace', original_lines: list<string>, proposed_lines: list<string>, start_line: int}> $hunks */
        $hunks = [];
        $i = 0;
        $j = 0;
        $currentLine = $startLine;

        /** @var list<string> $equalBuffer */
        $equalBuffer = [];
        $equalStart = $currentLine;

        /** @var list<string> $deleteBuffer */
        $deleteBuffer = [];

        /** @var list<string> $insertBuffer */
        $insertBuffer = [];
        $changeStart = $currentLine;

        while ($i < $m && $j < $n) {
            if ($origMid[$i] === $propMid[$j]) {
                $this->flushChange($hunks, $deleteBuffer, $insertBuffer, $changeStart);
                if ($equalBuffer === []) {
                    $equalStart = $currentLine;
                }
                $equalBuffer[] = $origMid[$i];
                $i++;
                $j++;
                $currentLine++;

                continue;
            }

            $this->flushEqual($hunks, $equalBuffer, $equalStart);
            if ($deleteBuffer === [] && $insertBuffer === []) {
                $changeStart = $currentLine;
            }

            if ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
                $deleteBuffer[] = $origMid[$i];
                $i++;
                $currentLine++;
            } else {
                $insertBuffer[] = $propMid[$j];
                $j++;
            }
        }

        while ($i < $m) {
            $this->flushEqual($hunks, $equalBuffer, $equalStart);
            if ($deleteBuffer === [] && $insertBuffer === []) {
                $changeStart = $currentLine;
            }
            $deleteBuffer[] = $origMid[$i];
            $i++;
            $currentLine++;
        }

        while ($j < $n) {
            $this->flushEqual($hunks, $equalBuffer, $equalStart);
            if ($deleteBuffer === [] && $insertBuffer === []) {
                $changeStart = $currentLine;
            }
            $insertBuffer[] = $propMid[$j];
            $j++;
        }

        $this->flushEqual($hunks, $equalBuffer, $equalStart);
        $this->flushChange($hunks, $deleteBuffer, $insertBuffer, $changeStart);

        return $hunks;
    }

    /**
     * @param  list<array{type: 'equal'|'insert'|'delete'|'replace', original_lines: list<string>, proposed_lines: list<string>, start_line: int}>  $hunks
     * @param  list<string>  $equalBuffer
     */
    private function flushEqual(array &$hunks, array &$equalBuffer, int $equalStart): void
    {
        if ($equalBuffer === []) {
            return;
        }

        $hunks[] = [
            'type' => 'equal',
            'original_lines' => $equalBuffer,
            'proposed_lines' => $equalBuffer,
            'start_line' => $equalStart,
        ];
        $equalBuffer = [];
    }

    /**
     * @param  list<array{type: 'equal'|'insert'|'delete'|'replace', original_lines: list<string>, proposed_lines: list<string>, start_line: int}>  $hunks
     * @param  list<string>  $deleteBuffer
     * @param  list<string>  $insertBuffer
     */
    private function flushChange(array &$hunks, array &$deleteBuffer, array &$insertBuffer, int $changeStart): void
    {
        if ($deleteBuffer === [] && $insertBuffer === []) {
            return;
        }

        $type = match (true) {
            $deleteBuffer !== [] && $insertBuffer !== [] => 'replace',
            $deleteBuffer !== [] => 'delete',
            default => 'insert',
        };

        $hunks[] = [
            'type' => $type,
            'original_lines' => $deleteBuffer,
            'proposed_lines' => $insertBuffer,
            'start_line' => $changeStart,
        ];
        $deleteBuffer = [];
        $insertBuffer = [];
    }

    /**
     * @return list<string>
     */
    private static function splitLines(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $text);

        return explode("\n", $normalized);
    }
}
