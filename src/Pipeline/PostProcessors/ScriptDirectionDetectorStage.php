<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PostProcessors;

use Phoenixpev\Anagnosis\Contracts\PostProcessStage;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrWord;

/**
 * Detects RTL scripts (Arabic, Hebrew, Syriac, Thaana) and mixed-language text,
 * annotating `readingDirection` ('rtl' | 'ltr') on words, lines, and blocks.
 *
 * @api
 */
final class ScriptDirectionDetectorStage implements PostProcessStage
{
    private const string RTL_PATTERN = '/[\x{0590}-\x{05FF}\x{0600}-\x{06FF}\x{0700}-\x{074F}\x{0750}-\x{077F}\x{0780}-\x{07BF}\x{08A0}-\x{08FF}\x{FB1D}-\x{FB4F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u';

    private const string LTR_PATTERN = '/[\p{Latin}\p{Greek}\p{Cyrillic}]/u';

    /**
     * @param  \Closure(OcrPageResult): OcrPageResult  $next
     */
    public function handle(OcrPageResult $page, \Closure $next): OcrPageResult
    {
        $words = array_map(fn (OcrWord $w): OcrWord => $this->annotateWord($w), $page->words);

        $lines = array_map(fn (OcrLine $l): OcrLine => $this->annotateLine($l), $page->lines);

        $blocks = [];
        foreach ($page->blocks as $block) {
            $blockLines = array_map(fn (OcrLine $l): OcrLine => $this->annotateLine($l), $block->lines);
            $dir = $this->resolveDirection($block->text);
            $blocks[] = new OcrBlock(
                text: $block->text,
                confidence: $block->confidence,
                bbox: $block->bbox,
                lines: $blockLines,
                blockType: $block->blockType,
                readingDirection: $dir,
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

    /**
     * Detect overall script direction including mixed-direction documents.
     *
     * @return 'ltr'|'rtl'|'mixed'
     */
    public function detectTextDirection(string $text): string
    {
        $rtl = $this->countMatches(self::RTL_PATTERN, $text);
        $ltr = $this->countMatches(self::LTR_PATTERN, $text);

        if ($rtl === 0 && $ltr === 0) {
            return 'ltr';
        }

        if ($rtl > 0 && $ltr > 0) {
            $total = $rtl + $ltr;
            if (($rtl / $total) >= 0.20 && ($ltr / $total) >= 0.20) {
                return 'mixed';
            }
        }

        return $rtl > $ltr ? 'rtl' : 'ltr';
    }

    private function annotateWord(OcrWord $word): OcrWord
    {
        $dir = $this->resolveDirection($word->text);
        if ($dir === $word->readingDirection) {
            return $word;
        }

        return new OcrWord(
            text: $word->text,
            confidence: $word->confidence,
            bbox: $word->bbox,
            isHandwrittenSuspect: $word->isHandwrittenSuspect,
            isStrikethrough: $word->isStrikethrough,
            isInverted: $word->isInverted,
            fontSizeEstimate: $word->fontSizeEstimate,
            isBoldEstimate: $word->isBoldEstimate,
            readingDirection: $dir,
        );
    }

    private function annotateLine(OcrLine $line): OcrLine
    {
        $words = array_map(fn (OcrWord $w): OcrWord => $this->annotateWord($w), $line->words);
        $dir = $this->resolveDirection($line->text);

        return new OcrLine(
            text: $line->text,
            confidence: $line->confidence,
            bbox: $line->bbox,
            words: $words,
            readingDirection: $dir,
        );
    }

    /**
     * @return 'ltr'|'rtl'
     */
    private function resolveDirection(string $text): string
    {
        $rtl = $this->countMatches(self::RTL_PATTERN, $text);
        $ltr = $this->countMatches(self::LTR_PATTERN, $text);

        return $rtl > $ltr ? 'rtl' : 'ltr';
    }

    private function countMatches(string $pattern, string $text): int
    {
        if ($text === '') {
            return 0;
        }

        $count = preg_match_all($pattern, $text);

        return is_int($count) ? $count : 0;
    }
}
