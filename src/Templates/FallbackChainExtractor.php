<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use Closure;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWarning;
use Phoenixpev\Anagnosis\Data\ShiftVector;
use Phoenixpev\Anagnosis\Enums\ExtractionStrategy;
use Phoenixpev\Anagnosis\Enums\ZoneType;

/**
 * Evaluates ordered `fallbacks[]` extraction strategies on a field zone,
 * returning the first qualifying non-empty match with winning strategy metadata.
 *
 * Delegates core extraction strategies (`zone`, `anchor_relative`, `regex`, `table`)
 * to `TemplateExtractor` and supports an optional zonal re-OCR callback as a final
 * or explicit fallback step.
 *
 * @api
 */
final class FallbackChainExtractor
{
    public function __construct(
        private readonly TemplateExtractor $extractor = new TemplateExtractor,
        private readonly ShiftAligner $aligner = new ShiftAligner,
        private readonly TransformPipeline $transforms = new TransformPipeline,
        private readonly TemplateMatcher $matcher = new TemplateMatcher,
    ) {}

    /**
     * Extract all field and repeating-group zones on a template with fallback chain resolution.
     *
     * @param  (Closure(int, BoundingBox, array<string, mixed>): (array{text: string, confidence?: ?float}|string|null))|null  $zonalReocr
     * @return array{
     *     fields: array<string, mixed>,
     *     confidences: array<string, ?float>,
     *     results: array<string, array{
     *         field_key: string,
     *         zone_id: string,
     *         value: mixed,
     *         raw_text: string,
     *         confidence: ?float,
     *         page: int,
     *         bbox: ?array{x: float, y: float, w: float, h: float},
     *         winning_strategy: ?string,
     *         winning_step: ?int,
     *         attempts: list<array{step: int, strategy: string, matched: bool, confidence: ?float, reason: ?string}>,
     *         warnings: list<OcrWarning>
     *     }>,
     *     shift: array{dx: float, dy: float, sx: float, sy: float},
     *     warnings: list<OcrWarning>
     * }
     */
    public function extractAll(
        OcrResult $result,
        OcrTemplateData $template,
        ?ShiftVector $shift = null,
        ?Closure $zonalReocr = null,
    ): array {
        $resolvedShift = $shift ?? $this->matcher->shiftForTemplate($result, $template);
        $fields = [];
        $confidences = [];
        $results = [];
        /** @var list<OcrWarning> $warnings */
        $warnings = [];

        foreach ($this->extractZones($template) as $zone) {
            $rawType = is_string($zone['type'] ?? null) ? $zone['type'] : '';
            $zoneType = ZoneType::tryFrom($rawType);

            if (! in_array($zoneType, [ZoneType::Field, ZoneType::RepeatingGroup], true)) {
                continue;
            }

            $entry = $this->extractZoneWithFallbacks($result, $template, $zone, $resolvedShift, $zonalReocr);
            $fieldKey = $entry['field_key'];

            $fields[$fieldKey] = $entry['value'];
            $confidences[$fieldKey] = $entry['confidence'];
            $results[$fieldKey] = $entry;

            foreach ($entry['warnings'] as $warning) {
                $warnings[] = $warning;
            }
        }

        return [
            'fields' => $fields,
            'confidences' => $confidences,
            'results' => $results,
            'shift' => $resolvedShift->toArray(),
            'warnings' => $warnings,
        ];
    }

    /**
     * Evaluate the primary strategy and ordered `fallbacks[]` steps for a single zone.
     *
     * @param  array<string, mixed>  $zone
     * @param  (Closure(int, BoundingBox, array<string, mixed>): (array{text: string, confidence?: ?float}|string|null))|null  $zonalReocr
     * @return array{
     *     field_key: string,
     *     zone_id: string,
     *     value: mixed,
     *     raw_text: string,
     *     confidence: ?float,
     *     page: int,
     *     bbox: ?array{x: float, y: float, w: float, h: float},
     *     winning_strategy: ?string,
     *     winning_step: ?int,
     *     attempts: list<array{step: int, strategy: string, matched: bool, confidence: ?float, reason: ?string}>,
     *     warnings: list<OcrWarning>
     * }
     */
    public function extractZoneWithFallbacks(
        OcrResult $result,
        OcrTemplateData $template,
        array $zone,
        ?ShiftVector $shift = null,
        ?Closure $zonalReocr = null,
    ): array {
        $resolvedShift = $shift ?? $this->matcher->shiftForTemplate($result, $template);
        $zoneId = is_string($zone['id'] ?? null) && $zone['id'] !== '' ? $zone['id'] : 'zone';
        $fieldKey = $this->resolveFieldKey($zone, $zoneId);
        $defaultPage = $this->resolvePageNumber($zone);
        $rawType = is_string($zone['type'] ?? null) ? $zone['type'] : ZoneType::Field->value;
        $zoneType = ZoneType::tryFrom($rawType) ?? ZoneType::Field;
        $emptyValue = $zoneType === ZoneType::RepeatingGroup ? [] : '';

        $steps = $this->buildSteps($zone, $zoneType, $zonalReocr !== null);
        $maskZones = $this->collectMaskZones($template);

        /** @var list<array{step: int, strategy: string, matched: bool, confidence: ?float, reason: ?string}> $attempts */
        $attempts = [];
        /** @var list<OcrWarning> $warnings */
        $warnings = [];

        /** @var array{value: mixed, raw_text: string, confidence: ?float, page: int, bbox: ?array{x: float, y: float, w: float, h: float}, strategy: string, step: int}|null $bestPartial */
        $bestPartial = null;

        foreach ($steps as $stepIndex => $step) {
            $strategyLabel = $step['strategy'];
            $minConfidence = $this->readOptionalRatio($step['config'], 'min_confidence');

            if ($strategyLabel === 'zonal_reocr') {
                $reocrOutcome = $this->runZonalReocr(
                    $step['config'],
                    $zoneId,
                    $resolvedShift,
                    $zonalReocr,
                    $warnings,
                );

                $hasValue = $this->isNonEmptyValue($reocrOutcome['value']);
                $confidence = $reocrOutcome['confidence'];
                $meetsConfidence = $minConfidence === null || ($confidence !== null && $confidence >= $minConfidence);

                $attempts[] = [
                    'step' => $stepIndex,
                    'strategy' => $strategyLabel,
                    'matched' => $hasValue && $meetsConfidence,
                    'confidence' => $confidence,
                    'reason' => $reocrOutcome['reason'] ?? ($hasValue ? ($meetsConfidence ? null : 'below_min_confidence') : 'empty'),
                ];

                if ($hasValue && $meetsConfidence) {
                    return [
                        'field_key' => $fieldKey,
                        'zone_id' => $zoneId,
                        'value' => $reocrOutcome['value'],
                        'raw_text' => $reocrOutcome['raw_text'],
                        'confidence' => $confidence,
                        'page' => $reocrOutcome['page'],
                        'bbox' => $reocrOutcome['bbox'],
                        'winning_strategy' => $strategyLabel,
                        'winning_step' => $stepIndex,
                        'attempts' => $attempts,
                        'warnings' => $warnings,
                    ];
                }

                if ($hasValue && $this->isBetterPartial($bestPartial, $confidence)) {
                    $bestPartial = [
                        'value' => $reocrOutcome['value'],
                        'raw_text' => $reocrOutcome['raw_text'],
                        'confidence' => $confidence,
                        'page' => $reocrOutcome['page'],
                        'bbox' => $reocrOutcome['bbox'],
                        'strategy' => $strategyLabel,
                        'step' => $stepIndex,
                    ];
                }

                continue;
            }

            $candidateZone = $step['config'];
            unset($candidateZone['fallbacks']);

            $singleTemplate = new OcrTemplateData(
                id: $template->id,
                slug: $template->slug,
                name: $template->name,
                description: $template->description,
                parentTemplateId: $template->parentTemplateId,
                targetKey: $template->targetKey,
                ocrProfile: $template->ocrProfile,
                mode: $template->mode,
                schemaVersion: $template->schemaVersion,
                version: $template->version,
                definition: [
                    'margin_mask' => $template->definition['margin_mask'] ?? null,
                    'zones' => [...$maskZones, $candidateZone],
                ],
                filenamePattern: $template->filenamePattern,
                autoTags: $template->autoTags,
                autoApproveConfig: $template->autoApproveConfig,
                isActive: $template->isActive,
                matchCount: $template->matchCount,
                manualOverrideRate: $template->manualOverrideRate,
                ownerScopeKey: $template->ownerScopeKey,
                ownerType: $template->ownerType,
                ownerId: $template->ownerId,
            );

            $extracted = $this->extractor->extract($result, $singleTemplate, $resolvedShift);
            $value = $extracted['fields'][$fieldKey] ?? $emptyValue;
            $confidence = $extracted['confidences'][$fieldKey] ?? null;
            $prov = $extracted['provenance'][$fieldKey] ?? null;
            $rawText = $prov !== null ? $prov['raw_text'] : '';
            $bbox = $prov !== null ? $prov['bbox'] : null;
            $page = $prov !== null ? $prov['page'] : $defaultPage;

            foreach ($extracted['warnings'] as $warning) {
                $warnings[] = $warning;
            }

            $hasValue = $this->isNonEmptyValue($value);
            $meetsConfidence = $minConfidence === null || ($confidence !== null && $confidence >= $minConfidence);

            $attempts[] = [
                'step' => $stepIndex,
                'strategy' => $strategyLabel,
                'matched' => $hasValue && $meetsConfidence,
                'confidence' => $confidence,
                'reason' => $hasValue ? ($meetsConfidence ? null : 'below_min_confidence') : 'empty',
            ];

            if ($hasValue && $meetsConfidence) {
                return [
                    'field_key' => $fieldKey,
                    'zone_id' => $zoneId,
                    'value' => $value,
                    'raw_text' => $rawText,
                    'confidence' => $confidence,
                    'page' => $page,
                    'bbox' => $bbox,
                    'winning_strategy' => $strategyLabel,
                    'winning_step' => $stepIndex,
                    'attempts' => $attempts,
                    'warnings' => $warnings,
                ];
            }

            if ($hasValue && $this->isBetterPartial($bestPartial, $confidence)) {
                $bestPartial = [
                    'value' => $value,
                    'raw_text' => $rawText,
                    'confidence' => $confidence,
                    'page' => $page,
                    'bbox' => $bbox,
                    'strategy' => $strategyLabel,
                    'step' => $stepIndex,
                ];
            }
        }

        if ($bestPartial !== null) {
            return [
                'field_key' => $fieldKey,
                'zone_id' => $zoneId,
                'value' => $bestPartial['value'],
                'raw_text' => $bestPartial['raw_text'],
                'confidence' => $bestPartial['confidence'],
                'page' => $bestPartial['page'],
                'bbox' => $bestPartial['bbox'],
                'winning_strategy' => $bestPartial['strategy'],
                'winning_step' => $bestPartial['step'],
                'attempts' => $attempts,
                'warnings' => $warnings,
            ];
        }

        return [
            'field_key' => $fieldKey,
            'zone_id' => $zoneId,
            'value' => $emptyValue,
            'raw_text' => '',
            'confidence' => null,
            'page' => $defaultPage,
            'bbox' => null,
            'winning_strategy' => null,
            'winning_step' => null,
            'attempts' => $attempts,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  array<string, mixed>  $zone
     * @return list<array{strategy: string, config: array<string, mixed>}>
     */
    private function buildSteps(array $zone, ZoneType $zoneType, bool $hasZonalReocrCallback): array
    {
        $steps = [];
        $hasExplicitZonalReocr = false;

        $primaryStrategy = $this->resolveStrategyName($zone, $zoneType);
        $steps[] = [
            'strategy' => $primaryStrategy,
            'config' => $zone,
        ];

        $rawFallbacks = $zone['fallbacks'] ?? null;
        if (is_array($rawFallbacks)) {
            foreach ($rawFallbacks as $rawFallback) {
                if (! is_array($rawFallback)) {
                    continue;
                }

                $override = self::stringKeyedArray($rawFallback);
                $isZonalReocr = ($override['strategy'] ?? null) === 'zonal_reocr'
                    || ($override['zonal_reocr'] ?? false) === true
                    || (is_array($override['zonal_reocr'] ?? null) && $override['zonal_reocr'] !== []);

                $merged = array_merge($zone, $override);
                unset($merged['fallbacks']);

                if ($isZonalReocr) {
                    foreach (['pattern', 'capture_group', 'anchor_text', 'direction', 'max_distance'] as $strategyKey) {
                        if (! array_key_exists($strategyKey, $override)) {
                            unset($merged[$strategyKey]);
                        }
                    }

                    $hasExplicitZonalReocr = true;
                    $steps[] = [
                        'strategy' => 'zonal_reocr',
                        'config' => $merged,
                    ];

                    continue;
                }

                $strategyName = $this->resolveStrategyName($merged, $zoneType);
                if (
                    in_array($strategyName, [ExtractionStrategy::Regex->value, ExtractionStrategy::AnchorRelative->value], true)
                    && ! array_key_exists('bbox', $override)
                ) {
                    unset($merged['bbox']);
                }

                $unrelatedKeys = match ($strategyName) {
                    ExtractionStrategy::Regex->value => ['anchor_text', 'direction', 'max_distance'],
                    ExtractionStrategy::AnchorRelative->value => ['pattern', 'capture_group'],
                    default => ['pattern', 'capture_group', 'anchor_text', 'direction', 'max_distance'],
                };
                foreach ($unrelatedKeys as $strategyKey) {
                    if (! array_key_exists($strategyKey, $override)) {
                        unset($merged[$strategyKey]);
                    }
                }

                $steps[] = [
                    'strategy' => $strategyName,
                    'config' => $merged,
                ];
            }
        }

        $zoneRequestsReocr = ($zone['zonal_reocr'] ?? false) === true
            || (is_array($zone['zonal_reocr'] ?? null) && $zone['zonal_reocr'] !== []);

        if ($zoneRequestsReocr && $hasZonalReocrCallback && ! $hasExplicitZonalReocr) {
            $steps[] = [
                'strategy' => 'zonal_reocr',
                'config' => $zone,
            ];
        }

        return $steps;
    }

    /**
     * @param  array<string, mixed>  $stepConfig
     * @param  (Closure(int, BoundingBox, array<string, mixed>): (array{text: string, confidence?: ?float}|string|null))|null  $zonalReocr
     * @param  list<OcrWarning>  $warnings
     * @return array{value: string, raw_text: string, confidence: ?float, page: int, bbox: ?array{x: float, y: float, w: float, h: float}, reason: ?string}
     */
    private function runZonalReocr(
        array $stepConfig,
        string $zoneId,
        ShiftVector $shift,
        ?Closure $zonalReocr,
        array &$warnings,
    ): array {
        $page = $this->resolvePageNumber($stepConfig);

        if ($zonalReocr === null) {
            return [
                'value' => '',
                'raw_text' => '',
                'confidence' => null,
                'page' => $page,
                'bbox' => null,
                'reason' => 'zonal_reocr_unavailable',
            ];
        }

        if (! is_array($stepConfig['bbox'] ?? null)) {
            return [
                'value' => '',
                'raw_text' => '',
                'confidence' => null,
                'page' => $page,
                'bbox' => null,
                'reason' => 'missing_bbox',
            ];
        }

        $shifted = $this->aligner->alignBox(
            BoundingBox::fromArray(self::stringKeyedArray($stepConfig['bbox'])),
            $shift,
        );

        $callbackResult = $zonalReocr($page, $shifted, $stepConfig);
        $rawText = '';
        $confidence = null;

        if (is_string($callbackResult)) {
            $rawText = $callbackResult;
        } elseif (is_array($callbackResult)) {
            $rawText = $callbackResult['text'];
            $rawConf = $callbackResult['confidence'] ?? null;
            if (is_float($rawConf)) {
                $confidence = is_finite($rawConf) ? max(0.0, min(1.0, $rawConf)) : null;
            }
        }

        $value = $rawText;
        $transforms = $this->extractTransforms($stepConfig);

        if ($transforms !== [] && $value !== '') {
            try {
                $value = $this->transforms->apply($value, $transforms);
            } catch (InvalidArgumentException $e) {
                $warnings[] = new OcrWarning(
                    code: 'transform_failed',
                    message: $e->getMessage(),
                    severity: 'warning',
                    page: $page,
                    context: ['zone_id' => $zoneId],
                );
            }
        }

        return [
            'value' => $value,
            'raw_text' => $rawText,
            'confidence' => $confidence,
            'page' => $page,
            'bbox' => $shifted->toArray(),
            'reason' => null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectMaskZones(OcrTemplateData $template): array
    {
        $masks = [];

        foreach ($this->extractZones($template) as $zone) {
            $type = is_string($zone['type'] ?? null) ? ZoneType::tryFrom($zone['type']) : null;
            if (in_array($type, [ZoneType::Redaction, ZoneType::MarginMask], true)) {
                $masks[] = $zone;
            }
        }

        return $masks;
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
    private function resolveStrategyName(array $zone, ZoneType $zoneType): string
    {
        $raw = $zone['strategy'] ?? null;
        if (is_string($raw)) {
            $parsed = ExtractionStrategy::tryFrom($raw);
            if ($parsed !== null) {
                return $parsed->value;
            }
        }

        return $zoneType === ZoneType::RepeatingGroup
            ? ExtractionStrategy::Table->value
            : ExtractionStrategy::Zone->value;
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
     * @param  array<string, mixed>  $config
     */
    private function readOptionalRatio(array $config, string $key): ?float
    {
        $raw = $config[$key] ?? null;
        if (! is_int($raw) && ! is_float($raw)) {
            return null;
        }

        $float = (float) $raw;

        return is_finite($float) ? max(0.0, min(1.0, $float)) : null;
    }

    private function isNonEmptyValue(mixed $value): bool
    {
        if (is_string($value)) {
            return trim($value) !== '';
        }

        if (is_array($value)) {
            return $value !== [];
        }

        return $value !== null;
    }

    /**
     * @param  array{value: mixed, raw_text: string, confidence: ?float, page: int, bbox: ?array{x: float, y: float, w: float, h: float}, strategy: string, step: int}|null  $current
     */
    private function isBetterPartial(?array $current, ?float $candidateConfidence): bool
    {
        if ($current === null) {
            return true;
        }

        return ($candidateConfidence ?? -1.0) > ($current['confidence'] ?? -1.0);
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
