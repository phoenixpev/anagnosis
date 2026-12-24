<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\PostProcessors;

use Phoenixpev\Anagnosis\Contracts\PostProcessStage;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrWord;

/**
 * Applies configured domain-neutral OCR replacement dictionaries
 * (`config('ocr.pipeline.dictionaries')`) with whole-token punctuation-safe matching.
 *
 * @api
 */
final class CustomDictionaryStage implements PostProcessStage
{
    /** @var array<string, string>|null */
    private readonly ?array $injectedDictionary;

    /**
     * @param  array<string, string>|null  $dictionary
     */
    public function __construct(?array $dictionary = null)
    {
        $this->injectedDictionary = $dictionary;
    }

    /**
     * @param  \Closure(OcrPageResult): OcrPageResult  $next
     */
    public function handle(OcrPageResult $page, \Closure $next): OcrPageResult
    {
        $dictionary = $this->resolveDictionary();
        if ($dictionary === []) {
            return $next($page);
        }

        $exactMap = $dictionary;
        $lowerMap = [];
        foreach ($dictionary as $from => $to) {
            $lowerMap[mb_strtolower($from, 'UTF-8')] = $to;
        }

        $words = array_map(fn (OcrWord $w): OcrWord => $this->replaceWord($w, $exactMap, $lowerMap), $page->words);

        $lines = [];
        foreach ($page->lines as $line) {
            $lineWords = array_map(fn (OcrWord $w): OcrWord => $this->replaceWord($w, $exactMap, $lowerMap), $line->words);
            $lineText = $lineWords !== []
                ? implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $lineWords))
                : $this->replaceInText($line->text, $exactMap, $lowerMap);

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
                $lineWords = array_map(fn (OcrWord $w): OcrWord => $this->replaceWord($w, $exactMap, $lowerMap), $line->words);
                $lineText = $lineWords !== []
                    ? implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $lineWords))
                    : $this->replaceInText($line->text, $exactMap, $lowerMap);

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
                    : $this->replaceInText($block->text, $exactMap, $lowerMap),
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

    /**
     * @param  array<string, string>  $exactMap
     * @param  array<string, string>  $lowerMap
     */
    private function replaceWord(OcrWord $word, array $exactMap, array $lowerMap): OcrWord
    {
        $updated = $this->replaceSingleToken($word->text, $exactMap, $lowerMap);
        if ($updated === $word->text) {
            return $word;
        }

        return new OcrWord(
            text: $updated,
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

    /**
     * @param  array<string, string>  $exactMap
     * @param  array<string, string>  $lowerMap
     */
    private function replaceInText(string $text, array $exactMap, array $lowerMap): string
    {
        if ($text === '') {
            return '';
        }

        return (string) preg_replace_callback(
            '/\S+/u',
            fn (array $m): string => $this->replaceSingleToken($m[0], $exactMap, $lowerMap),
            $text,
        );
    }

    /**
     * @param  array<string, string>  $exactMap
     * @param  array<string, string>  $lowerMap
     */
    private function replaceSingleToken(string $token, array $exactMap, array $lowerMap): string
    {
        if (isset($exactMap[$token])) {
            return $exactMap[$token];
        }

        if (preg_match('/^([^\p{L}\p{N}]*)(.+?)([^\p{L}\p{N}]*)$/u', $token, $m) !== 1) {
            return $token;
        }

        $prefix = $m[1];
        $core = $m[2];
        $suffix = $m[3];

        if (isset($exactMap[$core])) {
            return $prefix.$exactMap[$core].$suffix;
        }

        $lowerCore = mb_strtolower($core, 'UTF-8');
        if (isset($lowerMap[$lowerCore])) {
            $replacement = $lowerMap[$lowerCore];
            if ($core === mb_strtoupper($core, 'UTF-8') && $replacement === mb_strtolower($replacement, 'UTF-8')) {
                $replacement = mb_strtoupper($replacement, 'UTF-8');
            } elseif (
                mb_substr($core, 0, 1, 'UTF-8') === mb_strtoupper(mb_substr($core, 0, 1, 'UTF-8'), 'UTF-8')
                && $replacement === mb_strtolower($replacement, 'UTF-8')
            ) {
                $replacement = mb_strtoupper(mb_substr($replacement, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($replacement, 1, null, 'UTF-8');
            }

            return $prefix.$replacement.$suffix;
        }

        return $token;
    }

    /**
     * @return array<string, string>
     */
    private function resolveDictionary(): array
    {
        $source = $this->injectedDictionary;
        if ($source === null) {
            $raw = function_exists('config') ? config('ocr.pipeline.dictionaries', []) : [];
            $source = is_array($raw) ? $raw : [];
        }

        $normalized = [];
        foreach ($source as $from => $to) {
            if (is_string($from) && is_string($to) && $from !== '') {
                $normalized[$from] = $to;
            }
        }

        return $normalized;
    }
}
