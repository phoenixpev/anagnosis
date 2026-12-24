<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Enums\ExtractionStrategy;

/**
 * Zero-AI "Learn from Corrections" pattern learner for deterministic templates.
 *
 * Compares original extracted values and bounding boxes against human-corrected
 * values and provenances to propose ReDoS-safe regex, anchor, bbox, and transform
 * updates, and applies them as non-destructive immutable patches.
 *
 * @api
 */
final class PatternLearner
{
    private const float BBOX_IOU_UPDATE_THRESHOLD = 0.90;

    private const int MAX_ANCHOR_LENGTH = 48;

    private const int MAX_AFFIX_LENGTH = 16;

    public function __construct(
        private readonly PiiAnchorGuard $piiAnchorGuard = new PiiAnchorGuard,
    ) {}

    /**
     * Suggest deterministic zone updates from human corrections without invoking AI.
     *
     * @param  list<array{
     *     field_key: string,
     *     corrected_value: string,
     *     original_value?: ?string,
     *     original_bbox?: array{x: float, y: float, w: float, h: float}|BoundingBox|null,
     *     corrected_bbox?: array{x: float, y: float, w: float, h: float}|BoundingBox|null,
     *     page?: int,
     *     anchor_text?: ?string,
     *     zone_id?: ?string,
     *     context_text?: ?string
     * }>  $corrections
     * @return list<array{
     *     zone_id: string,
     *     field_key: string,
     *     changes: array{
     *         bbox?: array{x: float, y: float, w: float, h: float},
     *         anchor_text?: string,
     *         pattern?: string,
     *         strategy?: string,
     *         transforms?: list<array<string, mixed>>
     *     },
     *     reasons: list<string>,
     *     sample_count: int,
     *     confidence: float
     * }>
     */
    public function suggestUpdates(OcrTemplateData $template, array $corrections): array
    {
        if ($corrections === []) {
            return [];
        }

        $zones = $this->extractZones($template);
        $grouped = $this->groupCorrectionsByField($corrections);
        $suggestions = [];

        foreach ($grouped as $fieldKey => $samples) {
            $zone = $this->findMatchingZone($zones, $fieldKey, $samples);
            if ($zone === null) {
                continue;
            }

            $zoneId = is_string($zone['id'] ?? null) && $zone['id'] !== '' ? $zone['id'] : $fieldKey;
            /** @var array{bbox?: array{x: float, y: float, w: float, h: float}, anchor_text?: string, pattern?: string, strategy?: string, transforms?: list<array<string, mixed>>} $changes */
            $changes = [];
            $reasons = [];

            $suggestedBbox = $this->suggestBoundingBox($zone, $samples);
            if ($suggestedBbox !== null) {
                $changes['bbox'] = $suggestedBbox;
                $reasons[] = 'bbox_relocated_from_corrections';
            }

            $suggestedTransforms = $this->suggestTransforms($zone, $samples);
            if ($suggestedTransforms !== []) {
                $changes['transforms'] = $suggestedTransforms;
                $reasons[] = 'transforms_inferred_from_value_diffs';
            }

            $suggestedAnchor = $this->suggestAnchor($zone, $samples);
            if ($suggestedAnchor !== null) {
                $changes['anchor_text'] = $suggestedAnchor;
                $changes['strategy'] = ExtractionStrategy::AnchorRelative->value;
                $reasons[] = 'anchor_text_learned_from_corrections';
            }

            $hasExistingAnchor = ($zone['strategy'] ?? null) === ExtractionStrategy::AnchorRelative->value
                && is_string($zone['anchor_text'] ?? null)
                && trim($zone['anchor_text']) !== '';

            $suggestedPattern = $this->suggestRegexPattern($zone, $samples);
            if ($suggestedPattern !== null) {
                $changes['pattern'] = $suggestedPattern;
                if (! isset($changes['strategy']) && ! $hasExistingAnchor) {
                    $changes['strategy'] = ExtractionStrategy::Regex->value;
                }
                $reasons[] = 'regex_pattern_inferred_from_values';
            }

            if ($changes === []) {
                continue;
            }

            $sampleCount = count($samples);
            $confidence = round(min(0.95, 0.55 + (min($sampleCount, 5) * 0.08)), 2);

            $suggestions[] = [
                'zone_id' => $zoneId,
                'field_key' => $fieldKey,
                'changes' => $changes,
                'reasons' => $reasons,
                'sample_count' => $sampleCount,
                'confidence' => $confidence,
            ];
        }

        return $suggestions;
    }

    /**
     * Apply suggested patches non-destructively, returning a new `OcrTemplateData` instance.
     *
     * Existing zones are never deleted and existing transforms are preserved; only
     * allowlisted keys (`bbox`, `anchor_text`, `pattern`, `strategy`, `transforms`)
     * are patched after safety validation.
     *
     * @param  list<array{
     *     zone_id: string,
     *     field_key: string,
     *     changes: array{
     *         bbox?: array{x: float, y: float, w: float, h: float},
     *         anchor_text?: string,
     *         pattern?: string,
     *         strategy?: string,
     *         transforms?: list<array<string, mixed>>
     *     },
     *     reasons?: list<string>,
     *     sample_count?: int,
     *     confidence?: float
     * }>  $suggestions
     */
    public function applySuggestions(
        OcrTemplateData $template,
        array $suggestions,
        bool $incrementVersion = true,
    ): OcrTemplateData {
        if ($suggestions === []) {
            return $template;
        }

        $zones = $this->extractZones($template);
        $modified = false;

        foreach ($suggestions as $suggestion) {
            $targetIndex = $this->findZoneIndex($zones, $suggestion['zone_id'], $suggestion['field_key']);
            if ($targetIndex === null) {
                continue;
            }

            $zone = $zones[$targetIndex];
            $changes = $suggestion['changes'];
            $zoneChanged = false;

            if (isset($changes['bbox'])) {
                $zone['bbox'] = BoundingBox::fromArray($changes['bbox'])->clamp()->toArray();
                $zoneChanged = true;
            }

            if (isset($changes['anchor_text'])) {
                $anchor = trim($changes['anchor_text']);
                if (
                    $anchor !== ''
                    && mb_strlen($anchor, 'UTF-8') <= self::MAX_ANCHOR_LENGTH
                    && $this->piiAnchorGuard->inspectText($anchor) === []
                ) {
                    $zone['anchor_text'] = $anchor;
                    $zoneChanged = true;
                }
            }

            if (isset($changes['pattern'])) {
                $pattern = $changes['pattern'];
                if ($pattern !== '' && TemplatePackValidator::validateRegex($pattern) === null) {
                    $zone['pattern'] = $pattern;
                    $zoneChanged = true;
                }
            }

            if (isset($changes['strategy'])) {
                $strategy = ExtractionStrategy::tryFrom($changes['strategy']);
                if ($strategy !== null) {
                    $zone['strategy'] = $strategy->value;
                    $zoneChanged = true;
                }
            }

            if (isset($changes['transforms'])) {
                $existingTransforms = $this->extractTransforms($zone);
                $existingFingerprints = array_fill_keys(
                    array_map(static fn (array $t): string => self::fingerprintTransform($t), $existingTransforms),
                    true,
                );

                foreach ($changes['transforms'] as $transform) {
                    $type = $transform['type'] ?? null;
                    if (! is_string($type) || ! in_array($type, TransformPipeline::ALLOWED_TYPES, true)) {
                        continue;
                    }

                    if ($type === 'regex_extract') {
                        $transformPattern = $transform['pattern'] ?? null;
                        if (! is_string($transformPattern) || TemplatePackValidator::validateRegex($transformPattern) !== null) {
                            continue;
                        }
                    }

                    $fingerprint = self::fingerprintTransform($transform);
                    if (isset($existingFingerprints[$fingerprint])) {
                        continue;
                    }

                    $existingTransforms[] = $transform;
                    $existingFingerprints[$fingerprint] = true;
                    $zoneChanged = true;
                }

                if ($existingTransforms !== []) {
                    $zone['transforms'] = $existingTransforms;
                }
            }

            if ($zoneChanged) {
                $zones[$targetIndex] = $zone;
                $modified = true;
            }
        }

        if (! $modified) {
            return $template;
        }

        $definition = $template->definition;
        $definition['zones'] = $zones;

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
            version: $incrementVersion ? $template->version + 1 : $template->version,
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
     * @param  array<string, mixed>  $zone
     * @param  list<array<string, mixed>>  $samples
     * @return array{x: float, y: float, w: float, h: float}|null
     */
    private function suggestBoundingBox(array $zone, array $samples): ?array
    {
        $boxes = [];
        foreach ($samples as $sample) {
            $box = $this->normalizeBox($sample['corrected_bbox'] ?? null);
            if ($box !== null && $box->area() > 0.0) {
                $boxes[] = $box;
            }
        }

        if ($boxes === []) {
            return null;
        }

        $count = count($boxes);
        $sumX = 0.0;
        $sumY = 0.0;
        $sumW = 0.0;
        $sumH = 0.0;

        foreach ($boxes as $box) {
            $sumX += $box->x;
            $sumY += $box->y;
            $sumW += $box->w;
            $sumH += $box->h;
        }

        $candidate = (new BoundingBox(
            x: round($sumX / $count, 4),
            y: round($sumY / $count, 4),
            w: round($sumW / $count, 4),
            h: round($sumH / $count, 4),
        ))->clamp();

        $existing = $this->normalizeBox($zone['bbox'] ?? null);
        if ($existing !== null && $existing->iou($candidate) >= self::BBOX_IOU_UPDATE_THRESHOLD) {
            return null;
        }

        return $candidate->toArray();
    }

    /**
     * @param  array<string, mixed>  $zone
     * @param  list<array<string, mixed>>  $samples
     * @return list<array<string, mixed>>
     */
    private function suggestTransforms(array $zone, array $samples): array
    {
        $pairs = [];
        foreach ($samples as $sample) {
            $orig = $sample['original_value'] ?? null;
            $corr = $sample['corrected_value'] ?? null;
            if (! is_string($orig) || ! is_string($corr) || $orig === $corr) {
                continue;
            }
            $pairs[] = ['orig' => $orig, 'corr' => $corr];
        }

        if ($pairs === []) {
            return [];
        }

        $existingFingerprints = array_fill_keys(
            array_map(static fn (array $t): string => self::fingerprintTransform($t), $this->extractTransforms($zone)),
            true,
        );

        $candidates = [];

        if ($this->allPairsMatch($pairs, static fn (string $o, string $c): bool => trim($o) === $c)) {
            $candidates[] = ['type' => 'trim'];
        } elseif ($this->allPairsMatch($pairs, static fn (string $o, string $c): bool => trim((string) preg_replace('/\s+/u', ' ', $o)) === $c)) {
            $candidates[] = ['type' => 'collapse_spaces'];
        } elseif ($this->allPairsMatch($pairs, static fn (string $o, string $c): bool => (string) preg_replace('/\s+/u', '', $o) === $c)) {
            $candidates[] = ['type' => 'strip_whitespace'];
        } elseif ($this->allPairsMatch($pairs, static fn (string $o, string $c): bool => mb_strtoupper($o, 'UTF-8') === $c)) {
            $candidates[] = ['type' => 'uppercase'];
        } elseif ($this->allPairsMatch($pairs, static fn (string $o, string $c): bool => mb_strtolower($o, 'UTF-8') === $c)) {
            $candidates[] = ['type' => 'lowercase'];
        } elseif ($this->allPairsMatch($pairs, static fn (string $o, string $c): bool => (string) preg_replace('/\D+/', '', $o) === $c)) {
            $candidates[] = ['type' => 'digits_only'];
        } else {
            $prefix = $this->detectCommonStrippedPrefix($pairs);
            if ($prefix !== null) {
                $candidates[] = ['type' => 'strip_prefix', 'prefix' => $prefix];
            }

            $suffix = $this->detectCommonStrippedSuffix($pairs);
            if ($suffix !== null) {
                $candidates[] = ['type' => 'strip_suffix', 'suffix' => $suffix];
            }
        }

        $filtered = [];
        foreach ($candidates as $candidate) {
            if (! isset($existingFingerprints[self::fingerprintTransform($candidate)])) {
                $filtered[] = $candidate;
            }
        }

        return $filtered;
    }

    /**
     * @param  array<string, mixed>  $zone
     * @param  list<array<string, mixed>>  $samples
     */
    private function suggestAnchor(array $zone, array $samples): ?string
    {
        $existingAnchor = is_string($zone['anchor_text'] ?? null) ? trim($zone['anchor_text']) : '';
        /** @var array<string, array{text: non-empty-string, count: int}> $votes */
        $votes = [];

        foreach ($samples as $sample) {
            $explicit = is_string($sample['anchor_text'] ?? null) ? trim($sample['anchor_text']) : '';
            $candidate = $explicit !== '' ? $explicit : $this->inferAnchorFromContext($sample);

            if (
                $candidate === null
                || $candidate === ''
                || mb_strlen($candidate, 'UTF-8') > self::MAX_ANCHOR_LENGTH
                || $this->piiAnchorGuard->inspectText($candidate) !== []
            ) {
                continue;
            }

            $key = 'k:'.$candidate;
            if (! isset($votes[$key])) {
                $votes[$key] = ['text' => $candidate, 'count' => 0];
            }
            $votes[$key]['count']++;
        }

        if ($votes === []) {
            return null;
        }

        $best = null;
        foreach ($votes as $entry) {
            if ($best === null || $entry['count'] > $best['count']) {
                $best = $entry;
            }
        }

        if (strcasecmp($best['text'], $existingAnchor) === 0) {
            return null;
        }

        return $best['text'];
    }

    /**
     * @param  array<string, mixed>  $zone
     * @param  list<array<string, mixed>>  $samples
     */
    private function suggestRegexPattern(array $zone, array $samples): ?string
    {
        $values = [];
        foreach ($samples as $sample) {
            $val = $sample['corrected_value'] ?? null;
            if (is_string($val) && trim($val) !== '') {
                $values[] = trim($val);
            }
        }

        if ($values === []) {
            return null;
        }

        $pattern = $this->deriveSafePattern($values);
        if ($pattern === null) {
            return null;
        }

        $existing = is_string($zone['pattern'] ?? null) ? trim($zone['pattern']) : '';
        if ($existing === $pattern) {
            return null;
        }

        if (TemplatePackValidator::validateRegex($pattern) !== null) {
            return null;
        }

        foreach ($values as $value) {
            try {
                $matches = TransformPipeline::safeMatch($pattern, $value);
            } catch (\InvalidArgumentException) {
                return null;
            }

            if ($matches === null || ($matches[1] ?? $matches[0]) !== $value) {
                return null;
            }
        }

        return $pattern;
    }

    /**
     * @param  list<string>  $values
     */
    private function deriveSafePattern(array $values): ?string
    {
        if ($values === []) {
            return null;
        }

        $lengths = array_map(static fn (string $v): int => strlen($v), $values);
        $minLen = min($lengths);
        $maxLen = max($lengths);

        if ($minLen === 0 || $maxLen > 64) {
            return null;
        }

        if ($this->allValuesMatch($values, '/^\d{4}-\d{2}-\d{2}$/')) {
            return '(\d{4}-\d{2}-\d{2})';
        }

        if ($this->allValuesMatch($values, '/^\d{2}\/\d{2}\/\d{4}$/')) {
            return '(\d{2}/\d{2}/\d{4})';
        }

        if ($this->allValuesMatch($values, '/^\d+$/')) {
            return $minLen === $maxLen ? "(\\d{{$minLen}})" : "(\\d{{$minLen},{$maxLen}})";
        }

        if ($this->allValuesMatch($values, '/^\d+[.,]\d{1,4}$/')) {
            return '(\d+[.,]\d{1,4})';
        }

        if ($this->allValuesMatch($values, '/^[A-Z]{1,6}-\d{1,12}$/')) {
            return '([A-Z]{1,6}-\d{1,12})';
        }

        if ($this->allValuesMatch($values, '/^[A-Z0-9\-]+$/')) {
            return $minLen === $maxLen ? "([A-Z0-9\\-]{{$minLen}})" : "([A-Z0-9\\-]{{$minLen},{$maxLen}})";
        }

        return null;
    }

    /**
     * @param  list<string>  $values
     */
    private function allValuesMatch(array $values, string $pattern): bool
    {
        foreach ($values as $value) {
            if (preg_match($pattern, $value) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{orig: string, corr: string}>  $pairs
     * @param  callable(string, string): bool  $predicate
     */
    private function allPairsMatch(array $pairs, callable $predicate): bool
    {
        foreach ($pairs as $pair) {
            if (! $predicate($pair['orig'], $pair['corr'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{orig: string, corr: string}>  $pairs
     */
    private function detectCommonStrippedPrefix(array $pairs): ?string
    {
        $detected = null;

        foreach ($pairs as $pair) {
            if ($pair['corr'] === '' || ! str_ends_with($pair['orig'], $pair['corr'])) {
                return null;
            }

            $prefixLen = strlen($pair['orig']) - strlen($pair['corr']);
            if ($prefixLen <= 0 || $prefixLen > self::MAX_AFFIX_LENGTH) {
                return null;
            }

            $prefix = substr($pair['orig'], 0, $prefixLen);
            if ($detected === null) {
                $detected = $prefix;
            } elseif ($detected !== $prefix) {
                return null;
            }
        }

        return $detected;
    }

    /**
     * @param  list<array{orig: string, corr: string}>  $pairs
     */
    private function detectCommonStrippedSuffix(array $pairs): ?string
    {
        $detected = null;

        foreach ($pairs as $pair) {
            if ($pair['corr'] === '' || ! str_starts_with($pair['orig'], $pair['corr'])) {
                return null;
            }

            $suffixLen = strlen($pair['orig']) - strlen($pair['corr']);
            if ($suffixLen <= 0 || $suffixLen > self::MAX_AFFIX_LENGTH) {
                return null;
            }

            $suffix = substr($pair['orig'], strlen($pair['corr']));
            if ($detected === null) {
                $detected = $suffix;
            } elseif ($detected !== $suffix) {
                return null;
            }
        }

        return $detected;
    }

    /**
     * @param  array<string, mixed>  $sample
     */
    private function inferAnchorFromContext(array $sample): ?string
    {
        $context = $sample['context_text'] ?? null;
        $corrected = $sample['corrected_value'] ?? null;

        if (! is_string($context) || ! is_string($corrected) || trim($context) === '' || trim($corrected) === '') {
            return null;
        }

        $pos = strpos($context, trim($corrected));
        if ($pos === false || $pos === 0) {
            return null;
        }

        $before = rtrim(substr($context, 0, $pos));
        if ($before === '') {
            return null;
        }

        $lines = preg_split('/\R/', $before) ?: [];
        $line = trim((string) end($lines));
        if ($line === '') {
            return null;
        }

        if (preg_match('/([A-Za-z][A-Za-z0-9\s#\/\-]{0,36}[:#]?)\s*$/', $line, $matches) !== 1) {
            return null;
        }

        $anchor = trim($matches[1]);
        $wordCount = count(preg_split('/\s+/', $anchor) ?: []);

        return $anchor !== '' && $wordCount <= 4 ? $anchor : null;
    }

    /**
     * @param  list<array<string, mixed>>  $corrections
     * @return array<string, list<array<string, mixed>>>
     */
    private function groupCorrectionsByField(array $corrections): array
    {
        $grouped = [];

        foreach ($corrections as $correction) {
            $fieldKey = $correction['field_key'] ?? null;
            if (! is_string($fieldKey) || trim($fieldKey) === '') {
                continue;
            }

            $grouped[trim($fieldKey)][] = $correction;
        }

        return $grouped;
    }

    /**
     * @param  list<array<string, mixed>>  $zones
     * @param  list<array<string, mixed>>  $samples
     * @return array<string, mixed>|null
     */
    private function findMatchingZone(array $zones, string $fieldKey, array $samples): ?array
    {
        $preferredZoneId = null;
        foreach ($samples as $sample) {
            if (is_string($sample['zone_id'] ?? null) && trim($sample['zone_id']) !== '') {
                $preferredZoneId = trim($sample['zone_id']);
                break;
            }
        }

        $index = $this->findZoneIndex($zones, $preferredZoneId, $fieldKey);

        return $index !== null ? $zones[$index] : null;
    }

    /**
     * @param  list<array<string, mixed>>  $zones
     */
    private function findZoneIndex(array $zones, ?string $zoneId, string $fieldKey): ?int
    {
        if ($zoneId !== null && $zoneId !== '') {
            foreach ($zones as $index => $zone) {
                if (($zone['type'] ?? 'field') !== 'field') {
                    continue;
                }
                if (($zone['id'] ?? null) === $zoneId) {
                    return $index;
                }
            }
        }

        foreach ($zones as $index => $zone) {
            if (($zone['type'] ?? 'field') !== 'field') {
                continue;
            }
            if (($zone['key'] ?? null) === $fieldKey || ($zone['target_field_path'] ?? null) === $fieldKey || ($zone['id'] ?? null) === $fieldKey) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractZones(OcrTemplateData $template): array
    {
        $raw = $template->definition['zones'] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $zones = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $zones[] = self::stringKeyedArray($item);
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
        $raw = $zone['transforms'] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $transforms = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $transforms[] = self::stringKeyedArray($item);
            }
        }

        return $transforms;
    }

    private function normalizeBox(mixed $value): ?BoundingBox
    {
        if ($value instanceof BoundingBox) {
            return $value->clamp();
        }

        if (is_array($value)) {
            return BoundingBox::fromArray(self::stringKeyedArray($value))->clamp();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $transform
     */
    private static function fingerprintTransform(array $transform): string
    {
        ksort($transform);

        return (string) json_encode($transform, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
