<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use InvalidArgumentException;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWarning;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Data\ShiftVector;
use Phoenixpev\Anagnosis\Enums\ExtractionStrategy;
use Phoenixpev\Anagnosis\Enums\ZoneType;

/**
 * Extracts structured values, provenance bboxes, redaction zones, and schema-drift
 * warnings from an `OcrResult` using shift-aligned template zones.
 *
 * Active v1.0 zone types: `anchor`, `negative_anchor`, `field`, `repeating_group`,
 * `redaction`, and `margin_mask`.
 *
 * @api
 */
final class TemplateExtractor
{
    private const float DEFAULT_ANCHOR_TOLERANCE = 0.78;

    private const float DEFAULT_MAX_RELATIVE_DISTANCE = 0.45;

    private const float DEFAULT_VERTICAL_RELATIVE_DISTANCE = 0.15;

    public function __construct(
        private readonly ShiftAligner $aligner = new ShiftAligner,
        private readonly TransformPipeline $transforms = new TransformPipeline,
        private readonly TemplateMatcher $matcher = new TemplateMatcher,
    ) {}

    /**
     * Extract fields, confidences, provenance, redaction boxes, and warnings.
     *
     * @param  list<string>|null  $knownTargetFieldPaths  Optional allowlisted target schema field paths for drift detection
     * @return array{
     *     fields: array<string, mixed>,
     *     confidences: array<string, ?float>,
     *     provenance: array<string, array{
     *         page: int,
     *         bbox: ?array{x: float, y: float, w: float, h: float},
     *         raw_text: string,
     *         confidence: ?float,
     *         source: 'template',
     *         template_version: int,
     *         zone_id: string
     *     }>,
     *     redaction_zones: list<array{
     *         id: string,
     *         label: ?string,
     *         page: int,
     *         bbox: array{x: float, y: float, w: float, h: float}
     *     }>,
     *     shift: array{dx: float, dy: float, sx: float, sy: float},
     *     warnings: list<OcrWarning>
     * }
     */
    public function extract(
        OcrResult $result,
        OcrTemplateData $template,
        ?ShiftVector $shift = null,
        ?array $knownTargetFieldPaths = null,
    ): array {
        $resolvedShift = $shift ?? $this->matcher->shiftForTemplate($result, $template);
        $zones = $this->extractZones($template);

        /** @var list<OcrWarning> $warnings */
        $warnings = [];
        /** @var list<array{id: string, label: ?string, page: int, bbox: array{x: float, y: float, w: float, h: float}}> $redactionZones */
        $redactionZones = [];
        /** @var array<int, list<BoundingBox>> $redactionBoxesByPage */
        $redactionBoxesByPage = [];
        /** @var array<int, list<BoundingBox>> $marginMaskBoxesByPage */
        $marginMaskBoxesByPage = [];

        $globalMargins = $this->collectGlobalMargins($template);

        // First pass: gather active redaction & margin masks so extraction skips masked tokens.
        foreach ($zones as $zone) {
            $zoneType = is_string($zone['type'] ?? null) ? ZoneType::tryFrom($zone['type']) : null;
            if ($zoneType === null) {
                continue;
            }

            $zoneId = is_string($zone['id'] ?? null) ? $zone['id'] : 'zone';
            $pageNumber = $this->resolvePageNumber($zone);
            $rawBbox = is_array($zone['bbox'] ?? null)
                ? BoundingBox::fromArray(self::stringKeyedArray($zone['bbox']))
                : null;

            if ($zoneType === ZoneType::Redaction && $rawBbox !== null) {
                $shifted = $this->aligner->alignBox($rawBbox, $resolvedShift);
                $redactionZones[] = [
                    'id' => $zoneId,
                    'label' => is_string($zone['label'] ?? null) ? $zone['label'] : null,
                    'page' => $pageNumber,
                    'bbox' => $shifted->toArray(),
                ];
                $redactionBoxesByPage[$pageNumber][] = $shifted;
            } elseif ($zoneType === ZoneType::MarginMask && $rawBbox !== null) {
                $marginMaskBoxesByPage[$pageNumber][] = $rawBbox->clamp();
            }
        }

        /** @var array<string, mixed> $fields */
        $fields = [];
        /** @var array<string, ?float> $confidences */
        $confidences = [];
        /** @var array<string, array{page: int, bbox: ?array{x: float, y: float, w: float, h: float}, raw_text: string, confidence: ?float, source: 'template', template_version: int, zone_id: string}> $provenance */
        $provenance = [];

        $knownPathsSet = $knownTargetFieldPaths !== null ? array_fill_keys($knownTargetFieldPaths, true) : null;

        // Second pass: extract fields and repeating groups.
        foreach ($zones as $zone) {
            $rawType = is_string($zone['type'] ?? null) ? $zone['type'] : '';
            $zoneType = ZoneType::tryFrom($rawType);
            $zoneId = is_string($zone['id'] ?? null) ? $zone['id'] : 'zone';
            $pageNumber = $this->resolvePageNumber($zone);

            if ($zoneType === null) {
                $warnings[] = new OcrWarning(
                    code: 'unknown_zone_type',
                    message: "Template zone '{$zoneId}' uses unknown type '{$rawType}'.",
                    severity: 'warning',
                    page: $pageNumber,
                    context: ['zone_id' => $zoneId, 'type' => $rawType],
                );

                continue;
            }

            if (in_array($zoneType, [ZoneType::Anchor, ZoneType::NegativeAnchor, ZoneType::Redaction, ZoneType::MarginMask], true)) {
                continue;
            }

            if (! in_array($zoneType, [ZoneType::Field, ZoneType::RepeatingGroup], true)) {
                $warnings[] = new OcrWarning(
                    code: 'zone_type_not_active_in_v1',
                    message: "Zone '{$zoneId}' of type '{$zoneType->value}' is reserved for a later release and was skipped.",
                    severity: 'info',
                    page: $pageNumber,
                    context: ['zone_id' => $zoneId, 'type' => $zoneType->value],
                );

                continue;
            }

            $fieldKey = $this->resolveFieldKey($zone, $zoneId);
            $targetPath = is_string($zone['target_field_path'] ?? null) && $zone['target_field_path'] !== ''
                ? $zone['target_field_path']
                : null;

            if ($knownPathsSet !== null && $targetPath !== null && ! isset($knownPathsSet[$targetPath])) {
                $warnings[] = new OcrWarning(
                    code: 'schema_drift_field_removed',
                    message: "Target field '{$targetPath}' was removed — remap or delete zone '{$zoneId}'.",
                    severity: 'warning',
                    page: $pageNumber,
                    context: [
                        'zone_id' => $zoneId,
                        'target_field_path' => $targetPath,
                    ],
                );
            }

            $page = $result->page($pageNumber);
            if ($page === null) {
                $fields[$fieldKey] = $zoneType === ZoneType::RepeatingGroup ? [] : '';
                $confidences[$fieldKey] = null;
                $provenance[$fieldKey] = [
                    'page' => $pageNumber,
                    'bbox' => null,
                    'raw_text' => '',
                    'confidence' => null,
                    'source' => 'template',
                    'template_version' => $template->version,
                    'zone_id' => $zoneId,
                ];

                continue;
            }

            $usableWords = $this->filterMaskedWords(
                $page->words,
                $globalMargins,
                $marginMaskBoxesByPage[$pageNumber] ?? [],
                $redactionBoxesByPage[$pageNumber] ?? [],
            );

            $strategy = $this->resolveStrategy($zone, $zoneType);

            if ($zoneType === ZoneType::RepeatingGroup || $strategy === ExtractionStrategy::Table) {
                $table = $this->extractTable($zone, $usableWords, $resolvedShift, $warnings, $pageNumber);
                $fields[$fieldKey] = $table['rows'];
                $confidences[$fieldKey] = $table['confidence'];
                $provenance[$fieldKey] = [
                    'page' => $pageNumber,
                    'bbox' => $table['bbox']?->toArray(),
                    'raw_text' => $table['raw_text'],
                    'confidence' => $table['confidence'],
                    'source' => 'template',
                    'template_version' => $template->version,
                    'zone_id' => $zoneId,
                ];

                continue;
            }

            $extracted = match ($strategy) {
                ExtractionStrategy::AnchorRelative => $this->extractAnchorRelative($zone, $page, $usableWords, $resolvedShift),
                ExtractionStrategy::Regex => $this->extractRegex($zone, $usableWords, $resolvedShift, $warnings, $pageNumber),
                default => $this->extractZone($zone, $usableWords, $resolvedShift),
            };

            $transformList = $this->extractTransforms($zone);
            $transformedValue = $extracted['text'];

            if ($transformList !== []) {
                try {
                    $transformedValue = $this->transforms->apply($transformedValue, $transformList);
                } catch (InvalidArgumentException $e) {
                    $warnings[] = new OcrWarning(
                        code: 'transform_failed',
                        message: $e->getMessage(),
                        severity: 'warning',
                        page: $pageNumber,
                        context: ['zone_id' => $zoneId],
                    );
                }
            }

            $fields[$fieldKey] = $transformedValue;
            $confidences[$fieldKey] = $extracted['confidence'];
            $provenance[$fieldKey] = [
                'page' => $pageNumber,
                'bbox' => $extracted['bbox']?->toArray(),
                'raw_text' => $extracted['text'],
                'confidence' => $extracted['confidence'],
                'source' => 'template',
                'template_version' => $template->version,
                'zone_id' => $zoneId,
            ];
        }

        return [
            'fields' => $fields,
            'confidences' => $confidences,
            'provenance' => $provenance,
            'redaction_zones' => $redactionZones,
            'shift' => $resolvedShift->toArray(),
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  array<string, mixed>  $zone
     * @param  list<OcrWord>  $usableWords
     * @return array{text: string, bbox: ?BoundingBox, confidence: ?float}
     */
    private function extractZone(array $zone, array $usableWords, ShiftVector $shift): array
    {
        if (! is_array($zone['bbox'] ?? null)) {
            return ['text' => '', 'bbox' => null, 'confidence' => null];
        }

        $shifted = $this->aligner->alignBox(BoundingBox::fromArray(self::stringKeyedArray($zone['bbox'])), $shift);
        $matchedWords = $this->wordsInsideBox($usableWords, $shifted);

        return $this->summarizeWords($matchedWords, $shifted);
    }

    /**
     * @param  array<string, mixed>  $zone
     * @param  list<OcrWord>  $usableWords
     * @return array{text: string, bbox: ?BoundingBox, confidence: ?float}
     */
    private function extractAnchorRelative(
        array $zone,
        OcrPageResult $page,
        array $usableWords,
        ShiftVector $shift,
    ): array {
        $anchorText = is_string($zone['anchor_text'] ?? null) && trim($zone['anchor_text']) !== ''
            ? $zone['anchor_text']
            : (is_string($zone['label'] ?? null) ? $zone['label'] : '');
        $direction = is_string($zone['direction'] ?? null) ? $zone['direction'] : 'right_of';
        $maxDistanceRaw = $zone['max_distance'] ?? null;
        $maxDistance = is_int($maxDistanceRaw) || is_float($maxDistanceRaw) || is_numeric($maxDistanceRaw)
            ? max(0.01, (float) $maxDistanceRaw)
            : (in_array($direction, ['above', 'below'], true)
                ? self::DEFAULT_VERTICAL_RELATIVE_DISTANCE
                : self::DEFAULT_MAX_RELATIVE_DISTANCE);

        $fallbackBbox = is_array($zone['bbox'] ?? null)
            ? $this->aligner->alignBox(BoundingBox::fromArray(self::stringKeyedArray($zone['bbox'])), $shift)
            : null;

        $anchorSpan = $anchorText !== '' ? $this->matcher->findBestTextSpan($anchorText, $page, $fallbackBbox) : null;
        if ($anchorSpan === null || $anchorSpan['similarity'] < self::DEFAULT_ANCHOR_TOLERANCE) {
            // Fall back cleanly to shifted zone bbox if the anchor phrase shifted out or failed OCR.
            return $this->extractZone($zone, $usableWords, $shift);
        }

        $anchorBox = $anchorSpan['bbox'];
        $bandPadY = max(0.01, $anchorBox->h * 0.65);
        $bandPadX = max(0.02, $anchorBox->w * 0.25);

        $searchBox = match ($direction) {
            'left_of' => new BoundingBox(
                x: max(0.0, $anchorBox->x - $maxDistance),
                y: max(0.0, $anchorBox->y - $bandPadY),
                w: min($anchorBox->x, $maxDistance),
                h: min(1.0, $anchorBox->h + ($bandPadY * 2.0)),
            ),
            'below' => new BoundingBox(
                x: max(0.0, $anchorBox->x - $bandPadX),
                y: min(1.0, $anchorBox->bottom()),
                w: min(1.0, $anchorBox->w + ($bandPadX * 2.0)),
                h: min(1.0 - $anchorBox->bottom(), $maxDistance),
            ),
            'above' => new BoundingBox(
                x: max(0.0, $anchorBox->x - $bandPadX),
                y: max(0.0, $anchorBox->y - $maxDistance),
                w: min(1.0, $anchorBox->w + ($bandPadX * 2.0)),
                h: min($anchorBox->y, $maxDistance),
            ),
            default => new BoundingBox(
                x: min(1.0, $anchorBox->right()),
                y: max(0.0, $anchorBox->y - $bandPadY),
                w: min(1.0 - $anchorBox->right(), $maxDistance),
                h: min(1.0, $anchorBox->h + ($bandPadY * 2.0)),
            ),
        };

        $searchBox = $searchBox->clamp();

        // Constrain to the explicit zone bbox when provided and overlapping the directional region.
        $candidates = $this->wordsInsideBox($usableWords, $searchBox);
        if ($fallbackBbox !== null && $fallbackBbox->area() > 0.0) {
            $constrained = $this->wordsInsideBox($candidates, $fallbackBbox);
            if ($constrained !== []) {
                $candidates = $constrained;
            }
        }

        // Trim horizontal runs after a wide gap so unrelated right-side columns don't bleed in.
        if (in_array($direction, ['right_of', 'left_of'], true) && count($candidates) > 1) {
            $candidates = $this->takeNearestRun($candidates, $direction === 'left_of');
        }

        return $this->summarizeWords($candidates, $searchBox);
    }

    /**
     * @param  array<string, mixed>  $zone
     * @param  list<OcrWord>  $usableWords
     * @param  list<OcrWarning>  $warnings
     * @return array{text: string, bbox: ?BoundingBox, confidence: ?float}
     */
    private function extractRegex(
        array $zone,
        array $usableWords,
        ShiftVector $shift,
        array &$warnings,
        int $pageNumber,
    ): array {
        $pattern = $zone['pattern'] ?? null;
        $zoneId = is_string($zone['id'] ?? null) ? $zone['id'] : 'zone';

        if (! is_string($pattern) || $pattern === '') {
            $warnings[] = new OcrWarning(
                code: 'missing_regex_pattern',
                message: "Regex zone '{$zoneId}' is missing a pattern.",
                severity: 'warning',
                page: $pageNumber,
                context: ['zone_id' => $zoneId],
            );

            return ['text' => '', 'bbox' => null, 'confidence' => null];
        }

        $scopeWords = $usableWords;
        $fallbackBox = null;

        if (is_array($zone['bbox'] ?? null)) {
            $box = $this->aligner->alignBox(BoundingBox::fromArray(self::stringKeyedArray($zone['bbox'])), $shift);
            if ($box->area() > 0.0) {
                $fallbackBox = $box;
                $scopeWords = $this->wordsInsideBox($usableWords, $box);
            }
        }

        $ordered = $this->sortWordsInReadingOrder($scopeWords);
        $joined = $this->joinWordsInReadingOrder($ordered);

        try {
            $matches = TransformPipeline::safeMatch($pattern, $joined);
        } catch (InvalidArgumentException $e) {
            $warnings[] = new OcrWarning(
                code: 'unsafe_regex_pattern',
                message: $e->getMessage(),
                severity: 'warning',
                page: $pageNumber,
                context: ['zone_id' => $zoneId],
            );

            return ['text' => '', 'bbox' => $fallbackBox, 'confidence' => null];
        }

        if ($matches === null) {
            return ['text' => '', 'bbox' => $fallbackBox, 'confidence' => null];
        }

        $group = is_int($zone['capture_group'] ?? null) ? $zone['capture_group'] : null;
        $value = $group !== null
            ? ($matches[$group] ?? '')
            : ($matches[1] ?? ($matches[0] ?? ''));

        $matchedWords = $this->locateWordsMatchingValue($ordered, $value);
        if ($matchedWords === []) {
            return [
                'text' => $value,
                'bbox' => $fallbackBox,
                'confidence' => $this->meanConfidence($ordered),
            ];
        }

        return [
            'text' => $value,
            'bbox' => $this->unionWordBoxes($matchedWords),
            'confidence' => $this->meanConfidence($matchedWords),
        ];
    }

    /**
     * @param  array<string, mixed>  $zone
     * @param  list<OcrWord>  $usableWords
     * @param  list<OcrWarning>  $warnings
     * @return array{rows: list<array<string, mixed>>, raw_text: string, bbox: ?BoundingBox, confidence: ?float}
     */
    private function extractTable(
        array $zone,
        array $usableWords,
        ShiftVector $shift,
        array &$warnings,
        int $pageNumber,
    ): array {
        $zoneId = is_string($zone['id'] ?? null) ? $zone['id'] : 'zone';
        $shiftedBox = is_array($zone['bbox'] ?? null)
            ? $this->aligner->alignBox(BoundingBox::fromArray(self::stringKeyedArray($zone['bbox'])), $shift)
            : new BoundingBox(0.0, 0.0, 1.0, 1.0);

        $tableWords = $this->wordsInsideBox($usableWords, $shiftedBox);
        if ($tableWords === []) {
            return [
                'rows' => [],
                'raw_text' => '',
                'bbox' => $shiftedBox,
                'confidence' => null,
            ];
        }

        $clusteredRows = $this->clusterWordsIntoRows($tableWords);
        $skipHeaders = is_int($zone['skip_header_rows'] ?? null) && $zone['skip_header_rows'] > 0
            ? $zone['skip_header_rows']
            : 0;
        $stopPattern = is_string($zone['stop_pattern'] ?? null) && $zone['stop_pattern'] !== ''
            ? $zone['stop_pattern']
            : null;
        $columns = $this->extractColumns($zone, $shift);

        $rows = [];
        $usedWords = [];
        $rawLines = [];

        foreach ($clusteredRows as $rowIndex => $rowWords) {
            if ($rowIndex < $skipHeaders) {
                continue;
            }

            $rowText = implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $rowWords));

            if ($stopPattern !== null) {
                try {
                    if (TransformPipeline::safeMatch($stopPattern, $rowText) !== null) {
                        break;
                    }
                } catch (InvalidArgumentException $e) {
                    $warnings[] = new OcrWarning(
                        code: 'unsafe_stop_pattern',
                        message: $e->getMessage(),
                        severity: 'warning',
                        page: $pageNumber,
                        context: ['zone_id' => $zoneId],
                    );
                    $stopPattern = null;
                }
            }

            foreach ($rowWords as $word) {
                $usedWords[] = $word;
            }
            $rawLines[] = $rowText;

            if ($columns !== []) {
                /** @var array<string, mixed> $row */
                $row = [];
                foreach ($columns as $column) {
                    $colWords = array_values(array_filter(
                        $rowWords,
                        static fn (OcrWord $w): bool => $w->bbox->centerX() >= $column['x']
                            && $w->bbox->centerX() <= ($column['x'] + $column['w']),
                    ));
                    $cellText = implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $colWords));
                    if ($column['transforms'] !== []) {
                        try {
                            $cellText = $this->transforms->apply($cellText, $column['transforms']);
                        } catch (InvalidArgumentException $e) {
                            $warnings[] = new OcrWarning(
                                code: 'transform_failed',
                                message: $e->getMessage(),
                                severity: 'warning',
                                page: $pageNumber,
                                context: ['zone_id' => $zoneId, 'column' => $column['key']],
                            );
                        }
                    }

                    $row[$column['key']] = $cellText;
                }

                $rows[] = $row;
            } else {
                $rows[] = [
                    'text' => $rowText,
                    'cells' => $this->splitRowByWhitespaceGap($rowWords),
                    'confidence' => $this->meanConfidence($rowWords),
                ];
            }
        }

        return [
            'rows' => $rows,
            'raw_text' => implode("\n", $rawLines),
            'bbox' => $usedWords !== [] ? $this->unionWordBoxes($usedWords) : $shiftedBox,
            'confidence' => $this->meanConfidence($usedWords),
        ];
    }

    /**
     * @param  array<string, mixed>  $zone
     * @return list<array{key: string, x: float, w: float, transforms: list<array<string, mixed>>}>
     */
    private function extractColumns(array $zone, ShiftVector $shift): array
    {
        $rawColumns = $zone['columns'] ?? null;
        if (! is_array($rawColumns)) {
            return [];
        }

        $columns = [];
        foreach ($rawColumns as $rawColumn) {
            if (! is_array($rawColumn)) {
                continue;
            }

            $col = self::stringKeyedArray($rawColumn);
            $key = is_string($col['key'] ?? null) ? trim($col['key']) : '';
            if ($key === '') {
                continue;
            }

            if (is_array($col['bbox'] ?? null)) {
                $shifted = $this->aligner->alignBox(BoundingBox::fromArray(self::stringKeyedArray($col['bbox'])), $shift);
                $x = $shifted->x;
                $w = $shifted->w;
            } else {
                $rawX = is_int($col['x'] ?? null) || is_float($col['x'] ?? null) || is_numeric($col['x'] ?? null) ? (float) $col['x'] : 0.0;
                $rawW = is_int($col['w'] ?? null) || is_float($col['w'] ?? null) || is_numeric($col['w'] ?? null) ? (float) $col['w'] : 0.0;
                $shifted = $this->aligner->alignBox(new BoundingBox($rawX, 0.0, $rawW, 1.0), $shift);
                $x = $shifted->x;
                $w = $shifted->w;
            }

            $columns[] = [
                'key' => $key,
                'x' => $x,
                'w' => $w,
                'transforms' => $this->extractTransforms($col),
            ];
        }

        return $columns;
    }

    /**
     * @return array{top_pct: float, bottom_pct: float, left_pct: float, right_pct: float}
     */
    private function collectGlobalMargins(OcrTemplateData $template): array
    {
        $raw = is_array($template->definition['margin_mask'] ?? null)
            ? self::stringKeyedArray($template->definition['margin_mask'])
            : [];

        return [
            'top_pct' => $this->toRatio($raw['top_pct'] ?? 0.0),
            'bottom_pct' => $this->toRatio($raw['bottom_pct'] ?? 0.0),
            'left_pct' => $this->toRatio($raw['left_pct'] ?? 0.0),
            'right_pct' => $this->toRatio($raw['right_pct'] ?? 0.0),
        ];
    }

    /**
     * @param  list<OcrWord>  $words
     * @param  array{top_pct: float, bottom_pct: float, left_pct: float, right_pct: float}  $globalMargins
     * @param  list<BoundingBox>  $marginBoxes
     * @param  list<BoundingBox>  $redactionBoxes
     * @return list<OcrWord>
     */
    private function filterMaskedWords(
        array $words,
        array $globalMargins,
        array $marginBoxes,
        array $redactionBoxes,
    ): array {
        $usable = [];

        foreach ($words as $word) {
            $cx = $word->bbox->centerX();
            $cy = $word->bbox->centerY();

            if (
                $cy < $globalMargins['top_pct']
                || $cy > (1.0 - $globalMargins['bottom_pct'])
                || $cx < $globalMargins['left_pct']
                || $cx > (1.0 - $globalMargins['right_pct'])
            ) {
                continue;
            }

            $masked = false;
            foreach ($marginBoxes as $box) {
                if ($box->containsPoint($cx, $cy)) {
                    $masked = true;
                    break;
                }
            }

            if ($masked) {
                continue;
            }

            foreach ($redactionBoxes as $box) {
                if ($box->containsPoint($cx, $cy)) {
                    $masked = true;
                    break;
                }
            }

            if (! $masked) {
                $usable[] = $word;
            }
        }

        return $usable;
    }

    /**
     * @param  list<OcrWord>  $words
     * @return list<OcrWord>
     */
    private function wordsInsideBox(array $words, BoundingBox $box): array
    {
        $matched = [];

        foreach ($words as $word) {
            $containsCenter = $box->containsPoint($word->bbox->centerX(), $word->bbox->centerY());
            $wordArea = $word->bbox->area();
            $overlapRatio = $wordArea > 0.0
                ? ($word->bbox->intersectionArea($box) / $wordArea)
                : 0.0;

            if ($containsCenter || $overlapRatio >= 0.35) {
                $matched[] = $word;
            }
        }

        return $matched;
    }

    /**
     * @param  list<OcrWord>  $words
     * @return list<OcrWord>
     */
    private function takeNearestRun(array $words, bool $fromRight): array
    {
        usort(
            $words,
            static fn (OcrWord $a, OcrWord $b): int => $fromRight
                ? $b->bbox->right() <=> $a->bbox->right()
                : $a->bbox->x <=> $b->bbox->x,
        );

        $selected = [$words[0]];
        $gapThreshold = max(0.05, $words[0]->bbox->h * 3.0);
        $count = count($words);

        for ($i = 1; $i < $count; $i++) {
            $prev = $words[$i - 1];
            $curr = $words[$i];
            $gap = $fromRight
                ? ($prev->bbox->x - $curr->bbox->right())
                : ($curr->bbox->x - $prev->bbox->right());

            if ($gap > $gapThreshold) {
                break;
            }

            $selected[] = $curr;
        }

        usort($selected, static fn (OcrWord $a, OcrWord $b): int => $a->bbox->x <=> $b->bbox->x);

        return $selected;
    }

    /**
     * @param  list<OcrWord>  $words
     * @return list<list<OcrWord>>
     */
    private function clusterWordsIntoRows(array $words): array
    {
        if ($words === []) {
            return [];
        }

        $heights = array_map(static fn (OcrWord $w): float => $w->bbox->h, $words);
        sort($heights, SORT_NUMERIC);
        $medianHeight = $heights[intdiv(count($heights), 2)];
        $tolerance = max(0.01, $medianHeight * 0.60);

        usort(
            $words,
            static fn (OcrWord $a, OcrWord $b): int => $a->bbox->centerY() <=> $b->bbox->centerY()
                ?: $a->bbox->x <=> $b->bbox->x,
        );

        /** @var list<array{cy: float, words: list<OcrWord>}> $rows */
        $rows = [];
        foreach ($words as $word) {
            $cy = $word->bbox->centerY();
            $placed = false;

            foreach ($rows as $index => $row) {
                if (abs($cy - $row['cy']) <= $tolerance) {
                    $rows[$index]['words'][] = $word;
                    $count = count($rows[$index]['words']);
                    $rows[$index]['cy'] = (($row['cy'] * ($count - 1)) + $cy) / $count;
                    $placed = true;
                    break;
                }
            }

            if (! $placed) {
                $rows[] = ['cy' => $cy, 'words' => [$word]];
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
     * @return list<string>
     */
    private function splitRowByWhitespaceGap(array $rowWords): array
    {
        if ($rowWords === []) {
            return [];
        }

        $heights = array_map(static fn (OcrWord $w): float => $w->bbox->h, $rowWords);
        sort($heights, SORT_NUMERIC);
        $medianHeight = $heights[intdiv(count($heights), 2)];
        $gapThreshold = max(0.025, $medianHeight * 1.8);

        $cells = [];
        $current = [$rowWords[0]->text];
        $count = count($rowWords);

        for ($i = 1; $i < $count; $i++) {
            $gap = $rowWords[$i]->bbox->x - $rowWords[$i - 1]->bbox->right();
            if ($gap > $gapThreshold) {
                $cells[] = implode(' ', $current);
                $current = [$rowWords[$i]->text];
            } else {
                $current[] = $rowWords[$i]->text;
            }
        }

        $cells[] = implode(' ', $current);

        return $cells;
    }

    /**
     * @param  list<OcrWord>  $words
     * @return list<OcrWord>
     */
    private function sortWordsInReadingOrder(array $words): array
    {
        $rows = $this->clusterWordsIntoRows($words);
        $sorted = [];

        foreach ($rows as $row) {
            foreach ($row as $word) {
                $sorted[] = $word;
            }
        }

        return $sorted;
    }

    /**
     * @param  list<OcrWord>  $words
     */
    private function joinWordsInReadingOrder(array $words): string
    {
        $rows = $this->clusterWordsIntoRows($words);
        $lines = array_map(
            static fn (array $row): string => implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $row)),
            $rows,
        );

        return implode("\n", $lines);
    }

    /**
     * @param  list<OcrWord>  $words
     * @return list<OcrWord>
     */
    private function locateWordsMatchingValue(array $words, string $value): array
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return [];
        }

        $tokens = preg_split('/\s+/u', mb_strtolower($trimmed, 'UTF-8')) ?: [];
        $matched = [];

        foreach ($words as $word) {
            $lowerWord = trim(mb_strtolower($word->text, 'UTF-8'), ":;., \t\n\r");
            if ($lowerWord === '') {
                continue;
            }

            foreach ($tokens as $token) {
                $normalizedToken = trim($token, ":;., \t\n\r");
                if ($normalizedToken === '') {
                    continue;
                }

                if (
                    $lowerWord === $normalizedToken
                    || str_contains($lowerWord, $normalizedToken)
                    || (mb_strlen($lowerWord, 'UTF-8') >= 2 && str_contains($normalizedToken, $lowerWord))
                ) {
                    $matched[] = $word;
                    break;
                }
            }
        }

        return $matched;
    }

    /**
     * @param  list<OcrWord>  $words
     * @return array{text: string, bbox: ?BoundingBox, confidence: ?float}
     */
    private function summarizeWords(array $words, ?BoundingBox $fallbackBox): array
    {
        if ($words === []) {
            return [
                'text' => '',
                'bbox' => $fallbackBox,
                'confidence' => null,
            ];
        }

        return [
            'text' => $this->joinWordsInReadingOrder($words),
            'bbox' => $this->unionWordBoxes($words),
            'confidence' => $this->meanConfidence($words),
        ];
    }

    /**
     * @param  list<OcrWord>  $words
     */
    private function unionWordBoxes(array $words): BoundingBox
    {
        $box = $words[0]->bbox;
        $count = count($words);

        for ($i = 1; $i < $count; $i++) {
            $box = $box->union($words[$i]->bbox);
        }

        return $box->clamp();
    }

    /**
     * @param  list<OcrWord>  $words
     */
    private function meanConfidence(array $words): ?float
    {
        if ($words === []) {
            return null;
        }

        $sum = array_reduce($words, static fn (float $carry, OcrWord $w): float => $carry + $w->confidence, 0.0);

        return round($sum / count($words), 4);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractZones(OcrTemplateData $template): array
    {
        $rawZones = $template->definition['zones'] ?? [];
        if (! is_array($rawZones)) {
            return [];
        }

        $zones = [];
        foreach ($rawZones as $rawZone) {
            if (is_array($rawZone)) {
                $zones[] = self::stringKeyedArray($rawZone);
            }
        }

        return $zones;
    }

    /**
     * @param  array<string, mixed>  $zone
     * @return list<array<string, mixed>>
     */
    private function extractTransforms(array $zone): array
    {
        $raw = $zone['transforms'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        $transforms = [];
        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $transforms[] = self::stringKeyedArray($entry);
            }
        }

        return $transforms;
    }

    /**
     * @param  array<string, mixed>  $zone
     */
    private function resolvePageNumber(array $zone): int
    {
        return is_int($zone['page_target'] ?? null) && $zone['page_target'] > 0
            ? $zone['page_target']
            : 1;
    }

    /**
     * @param  array<string, mixed>  $zone
     */
    private function resolveFieldKey(array $zone, string $zoneId): string
    {
        if (is_string($zone['key'] ?? null) && trim($zone['key']) !== '') {
            return trim($zone['key']);
        }

        if (is_string($zone['target_field_path'] ?? null) && trim($zone['target_field_path']) !== '') {
            return trim($zone['target_field_path']);
        }

        return $zoneId;
    }

    /**
     * @param  array<string, mixed>  $zone
     */
    private function resolveStrategy(array $zone, ZoneType $zoneType): ExtractionStrategy
    {
        $raw = $zone['strategy'] ?? null;
        if (is_string($raw)) {
            $parsed = ExtractionStrategy::tryFrom($raw);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return $zoneType === ZoneType::RepeatingGroup
            ? ExtractionStrategy::Table
            : ExtractionStrategy::Zone;
    }

    private function toRatio(mixed $value): float
    {
        if (! is_int($value) && ! is_float($value) && ! is_numeric($value)) {
            return 0.0;
        }

        return max(0.0, min(0.5, (float) $value));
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
