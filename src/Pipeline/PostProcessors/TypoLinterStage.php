<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PostProcessors;

use Phoenixpev\Anagnosis\Contracts\PostProcessStage;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrWord;

/**
 * Deterministic OCR confusion linter correcting high-confidence O/0, l/I/1, and rn/m
 * misreads while avoiding false positives on legitimate alphabetic words.
 *
 * @api
 */
final class TypoLinterStage implements PostProcessStage
{
    /**
     * Exact word-level rn->m confusion map (lowercase source => lowercase fix).
     *
     * @var array<string, string>
     */
    private const array RN_CONFUSIONS = [
        'arnount' => 'amount',
        'cornpany' => 'company',
        'confirrn' => 'confirm',
        'custorn' => 'custom',
        'docurnent' => 'document',
        'forrn' => 'form',
        'inforrnation' => 'information',
        'irnportant' => 'important',
        'itern' => 'item',
        'iterns' => 'items',
        'narne' => 'name',
        'nurnber' => 'number',
        'rnanager' => 'manager',
        'rnethod' => 'method',
        'rnorning' => 'morning',
        'surnmary' => 'summary',
        'systern' => 'system',
        'tirne' => 'time',
    ];

    /**
     * @param  \Closure(OcrPageResult): OcrPageResult  $next
     */
    public function handle(OcrPageResult $page, \Closure $next): OcrPageResult
    {
        $words = [];
        foreach ($page->words as $word) {
            $words[] = $this->lintWord($word);
        }

        $lines = [];
        foreach ($page->lines as $line) {
            $lineWords = array_map(fn (OcrWord $w): OcrWord => $this->lintWord($w), $line->words);
            $lineText = $lineWords !== []
                ? implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $lineWords))
                : $this->lintToken($line->text);

            $lines[] = new OcrLine(
                text: $lineText,
                confidence: $line->confidence,
                bbox: $line->bbox,
                words: $lineWords,
                readingDirection: $line->readingDirection,
            );
        }

        $blocks = [];
        foreach ($page->blocks as $block) {
            $blockLines = [];
            foreach ($block->lines as $line) {
                $lineWords = array_map(fn (OcrWord $w): OcrWord => $this->lintWord($w), $line->words);
                $lineText = $lineWords !== []
                    ? implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $lineWords))
                    : $this->lintToken($line->text);

                $blockLines[] = new OcrLine(
                    text: $lineText,
                    confidence: $line->confidence,
                    bbox: $line->bbox,
                    words: $lineWords,
                    readingDirection: $line->readingDirection,
                );
            }

            $blocks[] = new OcrBlock(
                text: $blockLines !== []
                    ? implode("\n", array_map(static fn (OcrLine $l): string => $l->text, $blockLines))
                    : $this->lintToken($block->text),
                confidence: $block->confidence,
                bbox: $block->bbox,
                lines: $blockLines,
                blockType: $block->blockType,
                readingDirection: $block->readingDirection,
                columnIndex: $block->columnIndex,
            );
        }

        return $next(new OcrPageResult(
            pageNumber: $page->pageNumber,
            widthPx: $page->widthPx,
            heightPx: $page->heightPx,
            sourceType: $page->sourceType,
            isBlankCandidate: $page->isBlankCandidate,
            inkCoverageRatio: $page->inkCoverageRatio,
            orientationDegrees: $page->orientationDegrees,
            averageConfidence: $page->averageConfidence,
            blocks: $blocks,
            lines: $lines,
            words: $words,
        ));
    }

    public function lintToken(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        if (preg_match('/^([^\p{L}\p{N}]*)([\p{L}\p{N}.,:\-\/]+)([^\p{L}\p{N}]*)$/u', $raw, $parts) !== 1) {
            return $raw;
        }

        $prefix = $parts[1];
        $core = $parts[2];
        $suffix = $parts[3];

        // 1. Check explicit rn -> m confusion dictionary (preserves case).
        $lowerCore = mb_strtolower($core, 'UTF-8');
        if (isset(self::RN_CONFUSIONS[$lowerCore])) {
            return $prefix.$this->matchCase($core, self::RN_CONFUSIONS[$lowerCore]).$suffix;
        }

        // 2. Numeric-dominant token: replace O/o -> 0 and l/I -> 1.
        $digits = preg_match_all('/\d/', $core);
        $letters = preg_match_all('/[A-Za-z]/', $core);
        if (is_int($digits) && is_int($letters) && $digits > 0 && $letters > 0 && $digits >= $letters) {
            $ambiguousOnly = preg_replace('/[^0-9.,:\-\/OoIl]/', '', $core);
            if ($ambiguousOnly === $core) {
                $fixed = strtr($core, ['O' => '0', 'o' => '0', 'l' => '1', 'I' => '1']);

                return $prefix.$fixed.$suffix;
            }
        }

        // 3. Alphabetic-dominant token: fix interior 0 -> O/o and 1 -> l when flanked by letters.
        if (is_int($digits) && is_int($letters) && $letters >= 3 && $digits > 0 && $digits <= 2) {
            $fixed = (string) preg_replace_callback(
                '/(?<=[A-Za-z])([01])(?=[A-Za-z])/',
                static function (array $m) use ($core): string {
                    if ($m[1] === '0') {
                        return $core === strtoupper($core) ? 'O' : 'o';
                    }

                    return $core === strtoupper($core) ? 'I' : 'l';
                },
                $core,
            );

            return $prefix.$fixed.$suffix;
        }

        return $raw;
    }

    private function lintWord(OcrWord $word): OcrWord
    {
        $fixed = $this->lintToken($word->text);
        if ($fixed === $word->text) {
            return $word;
        }

        return new OcrWord(
            text: $fixed,
            confidence: $word->confidence,
            bbox: $word->bbox,
            isHandwrittenSuspect: $word->isHandwrittenSuspect,
            isStrikethrough: $word->isStrikethrough,
            isInverted: $word->isInverted,
            fontSizeEstimate: $word->fontSizeEstimate,
            isBoldEstimate: $word->isBoldEstimate,
            readingDirection: $word->readingDirection,
        );
    }

    private function matchCase(string $source, string $replacement): string
    {
        if ($source === mb_strtoupper($source, 'UTF-8')) {
            return mb_strtoupper($replacement, 'UTF-8');
        }

        $first = mb_substr($source, 0, 1, 'UTF-8');
        if ($first === mb_strtoupper($first, 'UTF-8')) {
            return mb_strtoupper(mb_substr($replacement, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($replacement, 1, null, 'UTF-8');
        }

        return $replacement;
    }
}
