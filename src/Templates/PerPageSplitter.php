<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use InvalidArgumentException;
use Phoenixpev\Anagnosis\Data\BarcodeResult;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\CroppedFigure;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Enums\TemplateMode;

/**
 * Evaluates `TemplateMode::PerPage` document-boundary splits on multi-page `OcrResult`s
 * and `TemplateMode::ClassificationOnly` tagging without running field extraction.
 *
 * @api
 */
final class PerPageSplitter
{
    private const float DEFAULT_BLANK_INK_THRESHOLD = 0.002;

    private const float DEFAULT_ANCHOR_TOLERANCE = 0.80;

    public function __construct(
        private readonly TemplateMatcher $matcher = new TemplateMatcher,
        private readonly float $blankInkThreshold = self::DEFAULT_BLANK_INK_THRESHOLD,
    ) {}

    /**
     * Split a multi-page result according to `$template->mode` or classify without splitting.
     *
     * @return array{
     *     mode: string,
     *     segments: list<array{
     *         index: int,
     *         start_page: int,
     *         end_page: int,
     *         original_pages: list<int>,
     *         trigger: 'initial'|'start_anchor'|'blank_separator',
     *         result: OcrResult
     *     }>,
     *     dropped_blank_pages: list<int>,
     *     classification: array{
     *         template_id: ?string,
     *         template_slug: string,
     *         template_name: string,
     *         mode: string,
     *         tags: list<string>,
     *         matched_rules: list<string>,
     *         filename_pattern: ?string,
     *         score: float
     *     }|null
     * }
     */
    public function split(
        OcrResult $result,
        OcrTemplateData $template,
        bool $dropBlankSeparators = true,
    ): array {
        if ($template->mode === TemplateMode::ClassificationOnly) {
            return [
                'mode' => $template->mode->value,
                'segments' => [],
                'dropped_blank_pages' => [],
                'classification' => $this->classify($result, $template),
            ];
        }

        if ($result->pages === []) {
            return [
                'mode' => $template->mode->value,
                'segments' => [],
                'dropped_blank_pages' => [],
                'classification' => null,
            ];
        }

        if ($template->mode !== TemplateMode::PerPage) {
            $originalPages = array_map(static fn (OcrPageResult $p): int => $p->pageNumber, $result->pages);

            return [
                'mode' => $template->mode->value,
                'segments' => [
                    [
                        'index' => 0,
                        'start_page' => $originalPages[0],
                        'end_page' => $originalPages[count($originalPages) - 1],
                        'original_pages' => $originalPages,
                        'trigger' => 'initial',
                        'result' => $result,
                    ],
                ],
                'dropped_blank_pages' => [],
                'classification' => null,
            ];
        }

        $blankThreshold = $this->resolveBlankThreshold($template);
        $startAnchorSpecs = $this->collectStartAnchors($template);

        /** @var list<array{trigger: 'initial'|'start_anchor'|'blank_separator', pages: list<OcrPageResult>}> $groups */
        $groups = [];
        /** @var list<int> $droppedBlankPages */
        $droppedBlankPages = [];
        $currentPages = [];
        /** @var 'initial'|'start_anchor'|'blank_separator' $currentTrigger */
        $currentTrigger = 'initial';
        $afterBlank = false;

        foreach ($result->pages as $page) {
            if ($this->isBlankSeparator($page, $blankThreshold)) {
                if ($currentPages !== []) {
                    $groups[] = [
                        'trigger' => $currentTrigger,
                        'pages' => $currentPages,
                    ];
                    $currentPages = [];
                }

                if ($dropBlankSeparators) {
                    $droppedBlankPages[] = $page->pageNumber;
                    $afterBlank = true;

                    continue;
                }

                $groups[] = [
                    'trigger' => 'blank_separator',
                    'pages' => [$page],
                ];
                $afterBlank = true;

                continue;
            }

            $matchesStartAnchor = $this->matchesStartAnchors($page, $startAnchorSpecs);

            if ($currentPages === []) {
                $currentTrigger = $afterBlank
                    ? 'blank_separator'
                    : ($matchesStartAnchor ? 'start_anchor' : 'initial');
                $currentPages[] = $page;
                $afterBlank = false;

                continue;
            }

            if ($matchesStartAnchor) {
                $groups[] = [
                    'trigger' => $currentTrigger,
                    'pages' => $currentPages,
                ];
                $currentPages = [$page];
                $currentTrigger = 'start_anchor';
                $afterBlank = false;

                continue;
            }

            $currentPages[] = $page;
            $afterBlank = false;
        }

        if ($currentPages !== []) {
            $groups[] = [
                'trigger' => $currentTrigger,
                'pages' => $currentPages,
            ];
        }

        $segments = [];
        foreach ($groups as $index => $group) {
            $originalPages = array_map(static fn (OcrPageResult $p): int => $p->pageNumber, $group['pages']);
            $segmentResult = $this->buildSegmentResult($result, $group['pages'], $index);

            $segments[] = [
                'index' => $index,
                'start_page' => $originalPages[0],
                'end_page' => $originalPages[count($originalPages) - 1],
                'original_pages' => $originalPages,
                'trigger' => $group['trigger'],
                'result' => $segmentResult,
            ];
        }

        return [
            'mode' => TemplateMode::PerPage->value,
            'segments' => $segments,
            'dropped_blank_pages' => $droppedBlankPages,
            'classification' => null,
        ];
    }

    /**
     * Evaluate classification metadata and tags for a `classification_only` template.
     *
     * @return array{
     *     template_id: ?string,
     *     template_slug: string,
     *     template_name: string,
     *     mode: string,
     *     tags: list<string>,
     *     matched_rules: list<string>,
     *     filename_pattern: ?string,
     *     score: float
     * }
     */
    public function classify(OcrResult $result, OcrTemplateData $template, ?float $score = null): array
    {
        $resolvedScore = $score;
        if ($resolvedScore === null) {
            $matchResult = $this->matcher->match($result, [$template]);
            $resolvedScore = $matchResult->score;
        }

        $tags = [];
        foreach ($template->autoTags as $tag) {
            $trimmed = trim($tag);
            if ($trimmed !== '') {
                $tags[] = $trimmed;
            }
        }

        $matchedRules = [];
        $fullText = $result->text !== ''
            ? $result->text
            : implode("\n\n", array_map(static fn (OcrPageResult $p): string => $p->text(), $result->pages));
        $lowerText = mb_strtolower($fullText, 'UTF-8');

        $rules = $this->extractClassificationRules($template);
        foreach ($rules as $ruleIndex => $rule) {
            $ruleId = is_string($rule['id'] ?? null) && $rule['id'] !== ''
                ? $rule['id']
                : 'rule_'.$ruleIndex;

            $minScore = $rule['min_score'] ?? null;
            if ((is_int($minScore) || is_float($minScore)) && $resolvedScore < (float) $minScore) {
                continue;
            }

            $matched = true;
            $hasCondition = false;

            if (is_string($rule['contains'] ?? null) && $rule['contains'] !== '') {
                $hasCondition = true;
                if (! str_contains($lowerText, mb_strtolower($rule['contains'], 'UTF-8'))) {
                    $matched = false;
                }
            }

            if ($matched && is_string($rule['pattern'] ?? null) && $rule['pattern'] !== '') {
                $hasCondition = true;
                try {
                    if (TransformPipeline::safeMatch($rule['pattern'], $fullText) === null) {
                        $matched = false;
                    }
                } catch (InvalidArgumentException) {
                    $matched = false;
                }
            }

            if ($matched && ($hasCondition || is_int($minScore) || is_float($minScore))) {
                $matchedRules[] = $ruleId;
                $ruleTags = $rule['tags'] ?? null;
                if (is_array($ruleTags)) {
                    foreach ($ruleTags as $ruleTag) {
                        if (is_string($ruleTag) && trim($ruleTag) !== '') {
                            $tags[] = trim($ruleTag);
                        }
                    }
                }
            }
        }

        return [
            'template_id' => $template->id,
            'template_slug' => $template->slug,
            'template_name' => $template->name,
            'mode' => $template->mode->value,
            'tags' => array_values(array_unique($tags)),
            'matched_rules' => array_values(array_unique($matchedRules)),
            'filename_pattern' => $template->filenamePattern,
            'score' => round(max(0.0, min(1.0, $resolvedScore)), 4),
        ];
    }

    /**
     * Determine whether an individual page triggers a boundary split.
     *
     * @return 'blank_separator'|'start_anchor'|null
     */
    public function shouldSplitOnPage(OcrPageResult $page, OcrTemplateData $template): ?string
    {
        if ($this->isBlankSeparator($page, $this->resolveBlankThreshold($template))) {
            return 'blank_separator';
        }

        $startAnchors = $this->collectStartAnchors($template);
        if ($startAnchors['specs'] !== [] && $this->matchesStartAnchors($page, $startAnchors)) {
            return 'start_anchor';
        }

        return null;
    }

    private function isBlankSeparator(OcrPageResult $page, float $threshold): bool
    {
        if ($page->isBlankCandidate) {
            return true;
        }

        return $page->words === []
            && trim($page->text()) === ''
            && $page->inkCoverageRatio <= $threshold;
    }

    private function resolveBlankThreshold(OcrTemplateData $template): float
    {
        $rawRules = $template->definition['classification_rules'] ?? null;
        if (is_array($rawRules)) {
            $raw = $rawRules['blank_ink_threshold'] ?? null;
            if (is_int($raw) || is_float($raw)) {
                return max(0.0, min(0.5, (float) $raw));
            }
        }

        return max(0.0, min(0.5, $this->blankInkThreshold));
    }

    /**
     * @return array{mode: 'any'|'all', specs: list<array{text: ?string, pattern: ?string, tolerance: float, bbox: ?BoundingBox}>}
     */
    private function collectStartAnchors(OcrTemplateData $template): array
    {
        $specs = [];

        $rawRules = $template->definition['classification_rules'] ?? null;
        if (is_array($rawRules) && is_array($rawRules['start_anchors'] ?? null)) {
            foreach ($rawRules['start_anchors'] as $entry) {
                $spec = $this->normalizeStartAnchorSpec($entry);
                if ($spec !== null) {
                    $specs[] = $spec;
                }
            }

            if ($specs !== []) {
                $mode = ($rawRules['start_anchor_match'] ?? 'any') === 'all' ? 'all' : 'any';

                return ['mode' => $mode, 'specs' => $specs];
            }
        }

        $rawZones = $template->definition['zones'] ?? null;
        if (! is_array($rawZones)) {
            return ['mode' => 'any', 'specs' => []];
        }

        $explicit = [];
        $requiredPageOne = [];
        $pageOne = [];

        foreach ($rawZones as $rawZone) {
            if (! is_array($rawZone)) {
                continue;
            }

            $zone = self::stringKeyedArray($rawZone);
            if (($zone['type'] ?? null) !== 'anchor') {
                continue;
            }

            $spec = $this->normalizeStartAnchorSpec($zone);
            if ($spec === null) {
                continue;
            }

            $options = is_array($zone['options'] ?? null) ? self::stringKeyedArray($zone['options']) : [];
            if (($options['split_start'] ?? false) === true) {
                $explicit[] = $spec;
            } elseif (($zone['page_target'] ?? null) === 1 || ! array_key_exists('page_target', $zone) || $zone['page_target'] === null) {
                $pageOne[] = $spec;
                if (($zone['required'] ?? false) === true) {
                    $requiredPageOne[] = $spec;
                }
            }
        }

        if ($explicit !== []) {
            return ['mode' => 'any', 'specs' => $explicit];
        }

        if ($requiredPageOne !== []) {
            return ['mode' => 'all', 'specs' => $requiredPageOne];
        }

        return ['mode' => 'any', 'specs' => $pageOne];
    }

    /**
     * @return array{text: ?string, pattern: ?string, tolerance: float, bbox: ?BoundingBox}|null
     */
    private function normalizeStartAnchorSpec(mixed $entry): ?array
    {
        if (is_string($entry)) {
            $trimmed = trim($entry);

            return $trimmed !== '' ? [
                'text' => $trimmed,
                'pattern' => null,
                'tolerance' => self::DEFAULT_ANCHOR_TOLERANCE,
                'bbox' => null,
            ] : null;
        }

        if (! is_array($entry)) {
            return null;
        }

        $data = self::stringKeyedArray($entry);
        $text = is_string($data['text'] ?? null) && trim($data['text']) !== ''
            ? trim($data['text'])
            : null;
        $pattern = is_string($data['pattern'] ?? null) && trim($data['pattern']) !== ''
            ? trim($data['pattern'])
            : null;

        if ($text === null && $pattern === null) {
            return null;
        }

        $rawTolerance = $data['fuzzy_tolerance'] ?? self::DEFAULT_ANCHOR_TOLERANCE;
        $tolerance = is_int($rawTolerance) || is_float($rawTolerance)
            ? max(0.0, min(1.0, (float) $rawTolerance))
            : self::DEFAULT_ANCHOR_TOLERANCE;
        $bbox = is_array($data['bbox'] ?? null)
            ? BoundingBox::fromArray(self::stringKeyedArray($data['bbox']))
            : null;

        return [
            'text' => $text,
            'pattern' => $pattern,
            'tolerance' => $tolerance,
            'bbox' => $bbox,
        ];
    }

    /**
     * @param  array{mode: 'any'|'all', specs: list<array{text: ?string, pattern: ?string, tolerance: float, bbox: ?BoundingBox}>}  $specSet
     */
    private function matchesStartAnchors(OcrPageResult $page, array $specSet): bool
    {
        $specs = $specSet['specs'];
        if ($specs === []) {
            return false;
        }

        $pageText = $page->text();

        foreach ($specs as $spec) {
            $matched = false;

            if ($spec['pattern'] !== null) {
                try {
                    $matched = TransformPipeline::safeMatch($spec['pattern'], $pageText) !== null;
                } catch (InvalidArgumentException) {
                    $matched = false;
                }
            } elseif ($spec['text'] !== null) {
                $span = $this->matcher->findBestTextSpan($spec['text'], $page, $spec['bbox']);
                $matched = $span !== null && $span['similarity'] >= $spec['tolerance'];
            }

            if ($specSet['mode'] === 'any' && $matched) {
                return true;
            }

            if ($specSet['mode'] === 'all' && ! $matched) {
                return false;
            }
        }

        return $specSet['mode'] === 'all';
    }

    /**
     * @param  list<OcrPageResult>  $pages
     */
    private function buildSegmentResult(OcrResult $source, array $pages, int $segmentIndex): OcrResult
    {
        /** @var array<int, int> $pageMap */
        $pageMap = [];
        $renumberedPages = [];
        $confidenceSum = 0.0;

        foreach ($pages as $offset => $page) {
            $newPageNumber = $offset + 1;
            $pageMap[$page->pageNumber] = $newPageNumber;
            $confidenceSum += $page->averageConfidence;

            $renumberedPages[] = new OcrPageResult(
                pageNumber: $newPageNumber,
                widthPx: $page->widthPx,
                heightPx: $page->heightPx,
                sourceType: $page->sourceType,
                isBlankCandidate: $page->isBlankCandidate,
                inkCoverageRatio: $page->inkCoverageRatio,
                orientationDegrees: $page->orientationDegrees,
                averageConfidence: $page->averageConfidence,
                blocks: $page->blocks,
                lines: $page->lines,
                words: $page->words,
            );
        }

        $barcodes = [];
        foreach ($source->barcodes as $barcode) {
            if (isset($pageMap[$barcode->page])) {
                $barcodes[] = new BarcodeResult(
                    format: $barcode->format,
                    value: $barcode->value,
                    page: $pageMap[$barcode->page],
                    bbox: $barcode->bbox,
                );
            }
        }

        $figures = [];
        foreach ($source->figures as $figure) {
            if (isset($pageMap[$figure->page])) {
                $figures[] = new CroppedFigure(
                    id: $figure->id,
                    page: $pageMap[$figure->page],
                    bbox: $figure->bbox,
                    mimeType: $figure->mimeType,
                    previewUrl: $figure->previewUrl,
                    caption: $figure->caption,
                );
            }
        }

        $text = implode("\n\n", array_map(static fn (OcrPageResult $p): string => $p->text(), $renumberedPages));
        $avgConfidence = $renumberedPages !== [] ? round($confidenceSum / count($renumberedPages), 4) : 0.0;
        $segmentId = $source->id !== '' ? $source->id.'#part-'.($segmentIndex + 1) : 'part-'.($segmentIndex + 1);

        return new OcrResult(
            id: $segmentId,
            text: $text,
            markdown: null,
            averageConfidence: $avgConfidence,
            fileHash: $source->fileHash,
            pages: $renumberedPages,
            qualityReport: $source->qualityReport,
            structuredPayload: null,
            barcodes: $barcodes,
            figures: $figures,
            templateMatch: null,
            extractedFields: [],
            trace: $source->trace,
            duplicateOf: null,
            warnings: $source->warnings,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractClassificationRules(OcrTemplateData $template): array
    {
        $raw = $template->definition['classification_rules'] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $candidateList = array_is_list($raw)
            ? $raw
            : (is_array($raw['rules'] ?? null) ? $raw['rules'] : []);

        $rules = [];
        foreach ($candidateList as $entry) {
            if (is_array($entry)) {
                $rules[] = self::stringKeyedArray($entry);
            }
        }

        return $rules;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }
}
