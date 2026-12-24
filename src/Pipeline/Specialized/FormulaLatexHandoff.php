<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrPageResult;

/**
 * Pure local detector flagging mathematical / formula-dense regions eligible
 * for optional external or AI LaTeX transcription handoff. Performs zero outbound calls.
 *
 * @api
 */
final class FormulaLatexHandoff
{
    private const string UNICODE_MATH_PATTERN = '/[∑∫∬∭∮√∛∜πθαβγδεζηλμρστωφψΩΔΣΠ≤≥≠≈≡±∓×÷∂∇∈∉∋⊂⊃⊆⊇∪∩∀∃∄∞→←↔⇒⇔⊥∥°′″]/u';

    private const string LATEX_TOKEN_PATTERN = '/\\\\(?:frac|sum|int|sqrt|lim|sin|cos|tan|log|ln|alpha|beta|gamma|theta|lambda|mu|sigma|omega|partial|nabla|infty|cdot|times|div|leq|geq|neq|approx|pm)\b/';

    /**
     * @return list<array{
     *     type: 'block'|'line',
     *     text: string,
     *     bbox: BoundingBox,
     *     score: float,
     *     matched_signals: list<string>,
     *     requires_handoff: true
     * }>
     */
    public function detect(OcrPageResult $page, float $minScore = 0.35): array
    {
        $candidates = [];
        $threshold = max(0.05, min(1.0, $minScore));
        /** @var list<BoundingBox> $flaggedLineBoxes */
        $flaggedLineBoxes = [];

        foreach ($page->lines as $line) {
            $assessment = $this->scoreText($line->text);
            if ($assessment['score'] >= $threshold) {
                $candidates[] = [
                    'type' => 'line',
                    'text' => $line->text,
                    'bbox' => $line->bbox->clamp(),
                    'score' => $assessment['score'],
                    'matched_signals' => $assessment['signals'],
                    'requires_handoff' => true,
                ];
                $flaggedLineBoxes[] = $line->bbox;
            }
        }

        foreach ($page->blocks as $block) {
            $alreadyCovered = false;
            foreach ($flaggedLineBoxes as $lineBox) {
                if ($block->bbox->intersects($lineBox) && $block->bbox->intersectionArea($lineBox) >= ($lineBox->area() * 0.5)) {
                    $alreadyCovered = true;
                    break;
                }
            }
            if ($alreadyCovered) {
                continue;
            }

            $assessment = $this->scoreText($block->text);
            if ($assessment['score'] >= $threshold) {
                $candidates[] = [
                    'type' => 'block',
                    'text' => $block->text,
                    'bbox' => $block->bbox->clamp(),
                    'score' => $assessment['score'],
                    'matched_signals' => $assessment['signals'],
                    'requires_handoff' => true,
                ];
            }
        }

        return $candidates;
    }

    /**
     * @return array{score: float, signals: list<string>}
     */
    public function scoreText(string $text): array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return ['score' => 0.0, 'signals' => []];
        }

        $nonSpace = (string) preg_replace('/\s+/u', '', $trimmed);
        $len = max(1, mb_strlen($nonSpace, 'UTF-8'));

        $score = 0.0;
        $signals = [];

        $unicodeHits = preg_match_all(self::UNICODE_MATH_PATTERN, $trimmed);
        if (is_int($unicodeHits) && $unicodeHits > 0) {
            $score += min(0.65, 0.28 + ($unicodeHits * 0.12));
            $signals[] = 'unicode_math_operators';
        }

        $latexHits = preg_match_all(self::LATEX_TOKEN_PATTERN, $trimmed);
        if (is_int($latexHits) && $latexHits > 0) {
            $score += min(0.70, 0.35 + ($latexHits * 0.15));
            $signals[] = 'latex_commands';
        }

        $operatorHits = preg_match_all('/[=+\-*\/\^_{}()\[\]<>]/', $nonSpace);
        $operatorRatio = is_int($operatorHits) ? ($operatorHits / $len) : 0.0;
        if ($operatorHits >= 3 && $operatorRatio >= 0.18) {
            $score += min(0.50, $operatorRatio * 1.4);
            $signals[] = 'dense_symbolic_operators';
        }

        // Catch compact algebraic equations such as "f(x) = ax^2 + bx + c" or "y = mx + b".
        if (preg_match('/[A-Za-z0-9\)]\s*=\s*[^=]{1,40}[+\-*\/\^]/', $trimmed) === 1) {
            $score += 0.30;
            $signals[] = 'equation_pattern';
        }

        if (preg_match('/[A-Za-z0-9]\^[A-Za-z0-9({]/', $trimmed) === 1) {
            $score += 0.22;
            $signals[] = 'exponent_notation';
        }

        return [
            'score' => round(min(1.0, $score), 4),
            'signals' => $signals,
        ];
    }
}
