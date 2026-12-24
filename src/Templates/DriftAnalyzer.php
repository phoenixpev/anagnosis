<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Events\OcrTemplateDriftDetected;

/**
 * Computes per-zone manual override rates, detects drift against the configured
 * threshold, builds normalized heatmap payloads, and proposes outlier-robust
 * zone-update patches from reviewer corrections without requiring DB writes.
 *
 * @api
 */
final class DriftAnalyzer
{
    private const float DEFAULT_DRIFT_THRESHOLD = 0.25;

    private const float DEFAULT_MIN_PATCH_DELTA = 0.005;

    private readonly ?float $thresholdOverride;

    public function __construct(
        ?float $threshold = null,
        private readonly float $minPatchDelta = self::DEFAULT_MIN_PATCH_DELTA,
        private readonly int $minSamples = 1,
    ) {
        $this->thresholdOverride = $threshold !== null ? max(0.0, min(1.0, $threshold)) : null;
    }

    /**
     * Analyze manual override events and bounding-box corrections for a template.
     *
     * @param  list<array{
     *     zone_id?: string,
     *     field_key?: string,
     *     page?: int,
     *     overridden?: bool,
     *     original_bbox?: array{x: float|int, y: float|int, w: float|int, h: float|int}|null,
     *     corrected_bbox?: array{x: float|int, y: float|int, w: float|int, h: float|int}|null
     * }>  $records
     * @return array{
     *     template_id: ?string,
     *     template_slug: string,
     *     threshold: float,
     *     sample_count: int,
     *     override_count: int,
     *     overall_override_rate: float,
     *     drift_detected: bool,
     *     drifted_fields: list<string>,
     *     zones: list<array{
     *         zone_id: string,
     *         field_key: string,
     *         page: int,
     *         samples: int,
     *         overrides: int,
     *         override_rate: float,
     *         drifted: bool,
     *         suggested_patch: array{
     *             zone_id: string,
     *             page: int,
     *             current_bbox: array{x: float, y: float, w: float, h: float},
     *             suggested_bbox: array{x: float, y: float, w: float, h: float},
     *             delta: array{dx: float, dy: float, dw: float, dh: float},
     *             correction_count: int
     *         }|null
     *     }>,
     *     heatmap: list<array{
     *         zone_id: string,
     *         field_key: string,
     *         page: int,
     *         bbox: array{x: float, y: float, w: float, h: float},
     *         intensity: float,
     *         override_rate: float,
     *         drifted: bool
     *     }>
     * }
     */
    public function analyze(
        OcrTemplateData $template,
        array $records,
        bool $dispatchEvent = false,
    ): array {
        $threshold = $this->resolveThreshold();
        $zoneMeta = $this->indexTemplateZones($template);

        /** @var array<string, array{zone_id: string, field_key: string, page: int, samples: int, overrides: int, corrections: list<BoundingBox>, current_bbox: ?BoundingBox}> $buckets */
        $buckets = [];
        $totalSamples = 0;
        $totalOverrides = 0;

        foreach ($records as $record) {
            $zoneId = $this->resolveRecordZoneId($record, $zoneMeta['by_field']);
            $meta = $zoneMeta['by_id'][$zoneId] ?? null;
            $fieldKey = is_string($record['field_key'] ?? null) && trim($record['field_key']) !== ''
                ? trim($record['field_key'])
                : ($meta['field_key'] ?? $zoneId);
            $page = is_int($record['page'] ?? null) && $record['page'] > 0
                ? $record['page']
                : ($meta['page'] ?? 1);
            $overridden = (bool) ($record['overridden'] ?? false);

            if (! isset($buckets[$zoneId])) {
                $currentBbox = $meta['bbox'] ?? (
                    is_array($record['original_bbox'] ?? null)
                        ? BoundingBox::fromArray($record['original_bbox'])->clamp()
                        : null
                );

                $buckets[$zoneId] = [
                    'zone_id' => $zoneId,
                    'field_key' => $fieldKey,
                    'page' => $page,
                    'samples' => 0,
                    'overrides' => 0,
                    'corrections' => [],
                    'current_bbox' => $currentBbox,
                ];
            }

            $buckets[$zoneId]['samples']++;
            $totalSamples++;

            if ($overridden) {
                $buckets[$zoneId]['overrides']++;
                $totalOverrides++;
            }

            if (is_array($record['corrected_bbox'] ?? null)) {
                $corrected = BoundingBox::fromArray($record['corrected_bbox'])->clamp();
                if ($corrected->area() > 0.0) {
                    $buckets[$zoneId]['corrections'][] = $corrected;
                }
            }
        }

        $zonesReport = [];
        $heatmap = [];
        $driftedFields = [];

        foreach ($buckets as $bucket) {
            $overrideRate = $bucket['samples'] > 0
                ? round($bucket['overrides'] / $bucket['samples'], 4)
                : 0.0;
            $drifted = $bucket['samples'] >= $this->minSamples && $overrideRate >= $threshold;

            if ($drifted) {
                $driftedFields[] = $bucket['field_key'];
            }

            $suggestedPatch = $this->computeSuggestedPatch(
                $bucket['zone_id'],
                $bucket['page'],
                $bucket['current_bbox'],
                $bucket['corrections'],
            );

            $zonesReport[] = [
                'zone_id' => $bucket['zone_id'],
                'field_key' => $bucket['field_key'],
                'page' => $bucket['page'],
                'samples' => $bucket['samples'],
                'overrides' => $bucket['overrides'],
                'override_rate' => $overrideRate,
                'drifted' => $drifted,
                'suggested_patch' => $suggestedPatch,
            ];

            if ($bucket['current_bbox'] !== null) {
                $heatmap[] = [
                    'zone_id' => $bucket['zone_id'],
                    'field_key' => $bucket['field_key'],
                    'page' => $bucket['page'],
                    'bbox' => $bucket['current_bbox']->toArray(),
                    'intensity' => round(max(0.0, min(1.0, $overrideRate)), 4),
                    'override_rate' => $overrideRate,
                    'drifted' => $drifted,
                ];
            }
        }

        usort(
            $zonesReport,
            static fn (array $a, array $b): int => $b['override_rate'] <=> $a['override_rate']
                ?: strcmp($a['zone_id'], $b['zone_id']),
        );
        usort(
            $heatmap,
            static fn (array $a, array $b): int => $b['intensity'] <=> $a['intensity']
                ?: strcmp($a['zone_id'], $b['zone_id']),
        );

        $driftedFields = array_values(array_unique($driftedFields));
        $overallOverrideRate = $totalSamples > 0 ? round($totalOverrides / $totalSamples, 4) : 0.0;
        $driftDetected = $driftedFields !== []
            || ($totalSamples >= $this->minSamples && $overallOverrideRate >= $threshold);

        if ($dispatchEvent && $driftDetected) {
            OcrTemplateDriftDetected::dispatch(
                $template->id ?? $template->slug,
                $template->slug,
                $overallOverrideRate,
                $threshold,
                $driftedFields,
            );
        }

        return [
            'template_id' => $template->id,
            'template_slug' => $template->slug,
            'threshold' => $threshold,
            'sample_count' => $totalSamples,
            'override_count' => $totalOverrides,
            'overall_override_rate' => $overallOverrideRate,
            'drift_detected' => $driftDetected,
            'drifted_fields' => $driftedFields,
            'zones' => $zonesReport,
            'heatmap' => $heatmap,
        ];
    }

    /**
     * Immutably apply a suggested zone bounding-box patch to an `OcrTemplateData` instance.
     *
     * @param  array{
     *     zone_id: string,
     *     suggested_bbox: array{x: float, y: float, w: float, h: float},
     *     page?: int
     * }  $patch
     */
    public function applyPatch(OcrTemplateData $template, array $patch): OcrTemplateData
    {
        $definition = $template->definition;
        $rawZones = is_array($definition['zones'] ?? null) ? $definition['zones'] : [];
        $updatedZones = [];
        $clampedBox = BoundingBox::fromArray($patch['suggested_bbox'])->clamp()->toArray();

        foreach ($rawZones as $rawZone) {
            if (! is_array($rawZone)) {
                continue;
            }

            $zone = self::stringKeyedArray($rawZone);
            if (($zone['id'] ?? null) === $patch['zone_id']) {
                $zone['bbox'] = $clampedBox;
                if (isset($patch['page']) && $patch['page'] > 0) {
                    $zone['page_target'] = $patch['page'];
                }
            }

            $updatedZones[] = $zone;
        }

        $definition['zones'] = $updatedZones;

        return new OcrTemplateData(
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
            definition: $definition,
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
    }

    /**
     * @param  list<BoundingBox>  $corrections
     * @return array{
     *     zone_id: string,
     *     page: int,
     *     current_bbox: array{x: float, y: float, w: float, h: float},
     *     suggested_bbox: array{x: float, y: float, w: float, h: float},
     *     delta: array{dx: float, dy: float, dw: float, dh: float},
     *     correction_count: int
     * }|null
     */
    private function computeSuggestedPatch(
        string $zoneId,
        int $page,
        ?BoundingBox $currentBbox,
        array $corrections,
    ): ?array {
        if ($currentBbox === null || $corrections === []) {
            return null;
        }

        $xs = array_map(static fn (BoundingBox $b): float => $b->x, $corrections);
        $ys = array_map(static fn (BoundingBox $b): float => $b->y, $corrections);
        $ws = array_map(static fn (BoundingBox $b): float => $b->w, $corrections);
        $hs = array_map(static fn (BoundingBox $b): float => $b->h, $corrections);

        $suggested = (new BoundingBox(
            x: round($this->median($xs), 4),
            y: round($this->median($ys), 4),
            w: round($this->median($ws), 4),
            h: round($this->median($hs), 4),
        ))->clamp();

        $dx = round($suggested->x - $currentBbox->x, 4);
        $dy = round($suggested->y - $currentBbox->y, 4);
        $dw = round($suggested->w - $currentBbox->w, 4);
        $dh = round($suggested->h - $currentBbox->h, 4);

        if (max(abs($dx), abs($dy), abs($dw), abs($dh)) < $this->minPatchDelta) {
            return null;
        }

        return [
            'zone_id' => $zoneId,
            'page' => $page,
            'current_bbox' => $currentBbox->toArray(),
            'suggested_bbox' => $suggested->toArray(),
            'delta' => [
                'dx' => $dx,
                'dy' => $dy,
                'dw' => $dw,
                'dh' => $dh,
            ],
            'correction_count' => count($corrections),
        ];
    }

    /**
     * @return array{
     *     by_id: array<string, array{zone_id: string, field_key: string, page: int, bbox: ?BoundingBox}>,
     *     by_field: array<string, string>
     * }
     */
    private function indexTemplateZones(OcrTemplateData $template): array
    {
        $byId = [];
        $byField = [];
        $rawZones = $template->definition['zones'] ?? [];

        if (! is_array($rawZones)) {
            return ['by_id' => [], 'by_field' => []];
        }

        foreach ($rawZones as $rawZone) {
            if (! is_array($rawZone)) {
                continue;
            }

            $zone = self::stringKeyedArray($rawZone);
            $zoneId = is_string($zone['id'] ?? null) && $zone['id'] !== '' ? $zone['id'] : null;
            if ($zoneId === null) {
                continue;
            }

            $fieldKey = is_string($zone['key'] ?? null) && trim($zone['key']) !== ''
                ? trim($zone['key'])
                : (is_string($zone['target_field_path'] ?? null) && trim($zone['target_field_path']) !== ''
                    ? trim($zone['target_field_path'])
                    : $zoneId);
            $page = is_int($zone['page_target'] ?? null) && $zone['page_target'] > 0
                ? $zone['page_target']
                : 1;
            $bbox = is_array($zone['bbox'] ?? null)
                ? BoundingBox::fromArray(self::stringKeyedArray($zone['bbox']))->clamp()
                : null;

            $byId[$zoneId] = [
                'zone_id' => $zoneId,
                'field_key' => $fieldKey,
                'page' => $page,
                'bbox' => $bbox,
            ];
            $byField[$fieldKey] = $zoneId;
        }

        return ['by_id' => $byId, 'by_field' => $byField];
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $byField
     */
    private function resolveRecordZoneId(array $record, array $byField): string
    {
        if (is_string($record['zone_id'] ?? null) && trim($record['zone_id']) !== '') {
            return trim($record['zone_id']);
        }

        $fieldKey = is_string($record['field_key'] ?? null) ? trim($record['field_key']) : '';
        if ($fieldKey !== '' && isset($byField[$fieldKey])) {
            return $byField[$fieldKey];
        }

        return $fieldKey !== '' ? $fieldKey : 'unknown';
    }

    /**
     * @param  list<float>  $values
     */
    private function median(array $values): float
    {
        sort($values, SORT_NUMERIC);
        $count = count($values);
        $middle = intdiv($count, 2);

        if (($count % 2) === 1) {
            return $values[$middle];
        }

        return ($values[$middle - 1] + $values[$middle]) / 2.0;
    }

    private function resolveThreshold(): float
    {
        if ($this->thresholdOverride !== null) {
            return $this->thresholdOverride;
        }

        if (! function_exists('app') || ! app()->bound('config')) {
            return self::DEFAULT_DRIFT_THRESHOLD;
        }

        $configured = config('ocr.templates.drift_override_rate_threshold', self::DEFAULT_DRIFT_THRESHOLD);
        $float = is_int($configured) || is_float($configured) || is_numeric($configured)
            ? (float) $configured
            : self::DEFAULT_DRIFT_THRESHOLD;

        return max(0.0, min(1.0, $float));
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
