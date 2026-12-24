<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWarning;

/**
 * Dry-runs a candidate `OcrTemplateData` against stored regression snapshots,
 * reporting field-by-field diffs (`unchanged`, `improved`, `regressed`, `broken`)
 * and overall pass rate without modifying any persisted state.
 *
 * @api
 */
final class ImpactSimulator
{
    /** @var list<string> */
    private const array BROKEN_WARNING_CODES = [
        'unknown_zone_type',
        'missing_regex_pattern',
        'unsafe_regex_pattern',
        'unsafe_stop_pattern',
        'transform_failed',
    ];

    public function __construct(
        private readonly FallbackChainExtractor $extractor = new FallbackChainExtractor,
    ) {}

    /**
     * Simulate `$candidate` against regression snapshots and optionally diff against `$baseline`.
     *
     * Each entry in `$snapshots` may be an `OcrResult` instance or a fixture array containing
     * `result` (`OcrResult` or serialized `OcrResult::toArray()` payload), optional `expected_fields`,
     * and optional `baseline_fields`.
     *
     * @param  list<OcrResult|array<string, mixed>>  $snapshots
     * @return array{
     *     template_id: ?string,
     *     template_slug: string,
     *     snapshot_count: int,
     *     passed_count: int,
     *     failed_count: int,
     *     pass_rate: float,
     *     counts: array{unchanged: int, improved: int, regressed: int, broken: int},
     *     snapshots: list<array{
     *         id: string,
     *         label: string,
     *         passed: bool,
     *         fields: list<array{
     *             field: string,
     *             status: 'unchanged'|'improved'|'regressed'|'broken',
     *             baseline: mixed,
     *             expected: mixed,
     *             candidate: mixed,
     *             baseline_confidence: ?float,
     *             candidate_confidence: ?float
     *         }>,
     *         warnings: list<array{code: string, message: string, severity: 'info'|'warning'|'error', page: ?int, context: array<string, mixed>}>
     *     }>
     * }
     */
    public function simulate(
        OcrTemplateData $candidate,
        array $snapshots,
        ?OcrTemplateData $baseline = null,
    ): array {
        $counts = [
            'unchanged' => 0,
            'improved' => 0,
            'regressed' => 0,
            'broken' => 0,
        ];
        $passedCount = 0;
        $snapshotReports = [];

        foreach ($snapshots as $index => $rawSnapshot) {
            $snapshot = $this->normalizeSnapshot($rawSnapshot, $index);
            $result = $snapshot['result'];

            $candidateExtraction = $this->extractor->extractAll($result, $candidate);
            $candidateFields = $candidateExtraction['fields'];
            $candidateConfidences = $candidateExtraction['confidences'];
            $brokenFields = $this->detectBrokenFields($candidateExtraction['warnings'], $candidateExtraction['results']);

            $hasBaseline = $snapshot['baseline_fields'] !== null || $baseline !== null;
            $baselineFields = $snapshot['baseline_fields'] ?? [];
            $baselineConfidences = [];

            if ($snapshot['baseline_fields'] === null && $baseline !== null) {
                $baselineExtraction = $this->extractor->extractAll($result, $baseline);
                $baselineFields = $baselineExtraction['fields'];
                $baselineConfidences = $baselineExtraction['confidences'];
            }

            $expectedFields = $snapshot['expected_fields'];

            /** @var list<string> $allKeys */
            $allKeys = array_values(array_unique([
                ...array_keys($candidateFields),
                ...array_keys($baselineFields),
                ...array_keys($expectedFields ?? []),
            ]));
            sort($allKeys, SORT_STRING);

            $fieldDiffs = [];
            $snapshotPassed = true;

            foreach ($allKeys as $fieldKey) {
                $candidateValue = $candidateFields[$fieldKey] ?? null;
                $baselineValue = $baselineFields[$fieldKey] ?? null;
                $expectedValue = $expectedFields[$fieldKey] ?? null;
                $isExpectedPresent = $expectedFields !== null && array_key_exists($fieldKey, $expectedFields);
                $isBrokenByWarning = isset($brokenFields[$fieldKey]);

                $status = $this->classifyField(
                    candidateValue: $candidateValue,
                    baselineValue: $baselineValue,
                    expectedValue: $expectedValue,
                    hasBaseline: $hasBaseline,
                    hasExpected: $isExpectedPresent,
                    brokenByWarning: $isBrokenByWarning,
                );

                $counts[$status]++;
                if ($status === 'regressed' || $status === 'broken') {
                    $snapshotPassed = false;
                }

                $fieldDiffs[] = [
                    'field' => $fieldKey,
                    'status' => $status,
                    'baseline' => $baselineValue,
                    'expected' => $expectedValue,
                    'candidate' => $candidateValue,
                    'baseline_confidence' => $baselineConfidences[$fieldKey] ?? null,
                    'candidate_confidence' => $candidateConfidences[$fieldKey] ?? null,
                ];
            }

            if ($snapshotPassed) {
                $passedCount++;
            }

            $snapshotReports[] = [
                'id' => $snapshot['id'],
                'label' => $snapshot['label'],
                'passed' => $snapshotPassed,
                'fields' => $fieldDiffs,
                'warnings' => array_map(
                    static fn (OcrWarning $w): array => $w->toArray(),
                    $candidateExtraction['warnings'],
                ),
            ];
        }

        $snapshotCount = count($snapshotReports);
        $failedCount = $snapshotCount - $passedCount;
        $passRate = $snapshotCount > 0 ? round($passedCount / $snapshotCount, 4) : 1.0;

        return [
            'template_id' => $candidate->id,
            'template_slug' => $candidate->slug,
            'snapshot_count' => $snapshotCount,
            'passed_count' => $passedCount,
            'failed_count' => $failedCount,
            'pass_rate' => $passRate,
            'counts' => $counts,
            'snapshots' => $snapshotReports,
        ];
    }

    /**
     * @param  OcrResult|array<string, mixed>  $raw
     * @return array{
     *     id: string,
     *     label: string,
     *     result: OcrResult,
     *     expected_fields: array<string, mixed>|null,
     *     baseline_fields: array<string, mixed>|null
     * }
     */
    private function normalizeSnapshot(OcrResult|array $raw, int $index): array
    {
        if ($raw instanceof OcrResult) {
            $id = $raw->id !== '' ? $raw->id : 'snapshot_'.$index;

            return [
                'id' => $id,
                'label' => $id,
                'result' => $raw,
                'expected_fields' => null,
                'baseline_fields' => null,
            ];
        }

        $rawResult = $raw['result'] ?? $raw;
        $result = $rawResult instanceof OcrResult
            ? $rawResult
            : (is_array($rawResult) ? OcrResult::fromArray(self::stringKeyedArray($rawResult)) : OcrResult::mock(''));

        $id = is_string($raw['id'] ?? null) && $raw['id'] !== ''
            ? $raw['id']
            : ($result->id !== '' ? $result->id : 'snapshot_'.$index);
        $label = is_string($raw['label'] ?? null) && $raw['label'] !== ''
            ? $raw['label']
            : $id;

        $expected = is_array($raw['expected_fields'] ?? null)
            ? self::stringKeyedArray($raw['expected_fields'])
            : null;
        $baseline = is_array($raw['baseline_fields'] ?? null)
            ? self::stringKeyedArray($raw['baseline_fields'])
            : null;

        return [
            'id' => $id,
            'label' => $label,
            'result' => $result,
            'expected_fields' => $expected,
            'baseline_fields' => $baseline,
        ];
    }

    /**
     * @return 'unchanged'|'improved'|'regressed'|'broken'
     */
    private function classifyField(
        mixed $candidateValue,
        mixed $baselineValue,
        mixed $expectedValue,
        bool $hasBaseline,
        bool $hasExpected,
        bool $brokenByWarning,
    ): string {
        if ($brokenByWarning) {
            return 'broken';
        }

        $candidateEmpty = $this->isEmpty($candidateValue);
        $baselineEmpty = $this->isEmpty($baselineValue);

        if ($hasExpected) {
            $expectedEmpty = $this->isEmpty($expectedValue);
            $candidateMatchesExpected = $this->valuesEqual($candidateValue, $expectedValue);
            $baselineMatchesExpected = $hasBaseline && $this->valuesEqual($baselineValue, $expectedValue);

            if (! $expectedEmpty && $candidateEmpty) {
                return 'broken';
            }

            if ($candidateMatchesExpected) {
                return ($hasBaseline && ! $baselineMatchesExpected) ? 'improved' : 'unchanged';
            }

            if ($hasBaseline && ! $baselineMatchesExpected && $this->valuesEqual($candidateValue, $baselineValue)) {
                return 'unchanged';
            }

            return 'regressed';
        }

        if (! $hasBaseline) {
            return 'unchanged';
        }

        if ($this->valuesEqual($candidateValue, $baselineValue)) {
            return 'unchanged';
        }

        if ($baselineEmpty && ! $candidateEmpty) {
            return 'improved';
        }

        if (! $baselineEmpty && $candidateEmpty) {
            return 'broken';
        }

        return 'regressed';
    }

    /**
     * @param  list<OcrWarning>  $warnings
     * @param  array<string, array{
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
     * }>  $results
     * @return array<string, true>
     */
    private function detectBrokenFields(array $warnings, array $results): array
    {
        /** @var array<string, string> $fieldByZone */
        $fieldByZone = [];
        foreach ($results as $fieldKey => $entry) {
            $fieldByZone[$entry['zone_id']] = $fieldKey;
        }

        /** @var array<string, true> $broken */
        $broken = [];
        foreach ($warnings as $warning) {
            if (! in_array($warning->code, self::BROKEN_WARNING_CODES, true)) {
                continue;
            }

            $zoneId = is_string($warning->context['zone_id'] ?? null) ? $warning->context['zone_id'] : null;
            if ($zoneId !== null && isset($fieldByZone[$zoneId])) {
                $broken[$fieldByZone[$zoneId]] = true;
            }
        }

        return $broken;
    }

    private function isEmpty(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        if (is_array($value)) {
            return $value === [];
        }

        return false;
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        return $this->normalizeComparable($a) === $this->normalizeComparable($b);
    }

    private function normalizeComparable(mixed $value): mixed
    {
        if (is_string($value)) {
            return trim((string) preg_replace('/\s+/u', ' ', $value));
        }

        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $k => $v) {
                $normalized[$k] = $this->normalizeComparable($v);
            }

            if (! array_is_list($normalized)) {
                ksort($normalized);
            }

            return $normalized;
        }

        return $value;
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
