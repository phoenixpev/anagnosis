<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use Closure;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;

/**
 * Resolves `parent_template_id` inheritance chains (with cycle detection) and merges
 * parent zones, `margin_mask`, `auto_tags`, `filename_pattern`, and `auto_approve_config`
 * with child overrides and conditional `when` branch evaluation.
 *
 * @api
 */
final class TemplateInheritanceResolver
{
    public const int MAX_INHERITANCE_DEPTH = 32;

    /**
     * Resolve a template's full inheritance chain from root ancestor down to `$template`
     * and optionally evaluate conditional `when` branches against `$context` / `$result`.
     *
     * @param  iterable<OcrTemplateData>  $templates
     * @param  (Closure(string): ?OcrTemplateData)|null  $loader
     * @param  array<string, mixed>  $context
     */
    public function resolve(
        OcrTemplateData $template,
        iterable $templates = [],
        ?Closure $loader = null,
        array $context = [],
        ?OcrResult $result = null,
        bool $evaluateConditions = true,
    ): OcrTemplateData {
        $index = $this->buildTemplateIndex($templates);
        $chain = $this->resolveChain($template, $index, $loader);

        $merged = array_shift($chain);
        if (! $merged instanceof OcrTemplateData) {
            return $template;
        }

        foreach ($chain as $child) {
            $merged = $this->mergePair($merged, $child);
        }

        if ($evaluateConditions && ($context !== [] || $result !== null)) {
            return $this->applyConditionalBranches($merged, $context, $result);
        }

        return $merged;
    }

    /**
     * Evaluate `definition.conditional_branches` and zone-level `when` predicates.
     *
     * @param  array<string, mixed>  $context
     */
    public function applyConditionalBranches(
        OcrTemplateData $template,
        array $context = [],
        ?OcrResult $result = null,
    ): OcrTemplateData {
        $definition = $template->definition;
        $autoTags = $template->autoTags;
        $filenamePattern = $template->filenamePattern;

        $branches = $definition['conditional_branches'] ?? null;
        if (is_array($branches)) {
            foreach ($branches as $rawBranch) {
                if (! is_array($rawBranch)) {
                    continue;
                }

                $branch = self::stringKeyedArray($rawBranch);
                $predicate = $branch['when'] ?? null;

                if (! is_array($predicate) || ! $this->evaluateCondition(self::stringKeyedArray($predicate), $context, $result)) {
                    continue;
                }

                if (is_array($branch['margin_mask'] ?? null)) {
                    $existingMask = is_array($definition['margin_mask'] ?? null)
                        ? self::stringKeyedArray($definition['margin_mask'])
                        : [];
                    $definition['margin_mask'] = array_merge($existingMask, self::stringKeyedArray($branch['margin_mask']));
                }

                if (is_array($branch['zones'] ?? null)) {
                    $baseZones = $this->normalizeZoneList($definition['zones'] ?? []);
                    $overrideZones = $this->normalizeZoneList($branch['zones']);
                    $definition['zones'] = $this->mergeZones($baseZones, $overrideZones);
                }

                if (is_array($branch['auto_tags'] ?? null)) {
                    $branchTags = $this->normalizeStringList($branch['auto_tags']);
                    $autoTags = array_values(array_unique([...$autoTags, ...$branchTags]));
                }

                if (is_string($branch['filename_pattern'] ?? null) && $branch['filename_pattern'] !== '') {
                    $filenamePattern = $branch['filename_pattern'];
                }
            }
        }

        // Filter zone-level `when` predicates once branches have merged.
        $filteredZones = [];
        foreach ($this->normalizeZoneList($definition['zones'] ?? []) as $zone) {
            $zoneWhen = $zone['when'] ?? null;
            if (is_array($zoneWhen) && ! $this->evaluateCondition(self::stringKeyedArray($zoneWhen), $context, $result)) {
                continue;
            }

            $filteredZones[] = $zone;
        }

        $definition['zones'] = $filteredZones;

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
            filenamePattern: $filenamePattern,
            autoTags: $autoTags,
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
     * Evaluate a declarative `when` predicate against `$context` and an optional `OcrResult`.
     *
     * Supports combinators (`all`, `any`, `not`), field comparisons (`eq`, `neq`, `gt`, `gte`,
     * `lt`, `lte`, `in`, `contains`, `regex`, `exists`), and document checks (`page_count`,
     * `text_contains`, `text_pattern`).
     *
     * @param  array<string, mixed>  $predicate
     * @param  array<string, mixed>  $context
     */
    public function evaluateCondition(array $predicate, array $context = [], ?OcrResult $result = null): bool
    {
        if (isset($predicate['all']) && is_array($predicate['all'])) {
            foreach ($predicate['all'] as $sub) {
                if (! is_array($sub) || ! $this->evaluateCondition(self::stringKeyedArray($sub), $context, $result)) {
                    return false;
                }
            }

            return true;
        }

        if (isset($predicate['any']) && is_array($predicate['any'])) {
            foreach ($predicate['any'] as $sub) {
                if (is_array($sub) && $this->evaluateCondition(self::stringKeyedArray($sub), $context, $result)) {
                    return true;
                }
            }

            return false;
        }

        if (isset($predicate['not']) && is_array($predicate['not'])) {
            return ! $this->evaluateCondition(self::stringKeyedArray($predicate['not']), $context, $result);
        }

        if (is_string($predicate['text_contains'] ?? null) && $predicate['text_contains'] !== '') {
            $text = $this->resolveDocumentText($result, $context);
            if (! str_contains(mb_strtolower($text, 'UTF-8'), mb_strtolower($predicate['text_contains'], 'UTF-8'))) {
                return false;
            }
        }

        if (is_string($predicate['text_pattern'] ?? null) && $predicate['text_pattern'] !== '') {
            $text = $this->resolveDocumentText($result, $context);
            try {
                if (TransformPipeline::safeMatch($predicate['text_pattern'], $text) === null) {
                    return false;
                }
            } catch (InvalidArgumentException) {
                return false;
            }
        }

        $field = $predicate['field'] ?? null;
        if (! is_string($field) || $field === '') {
            return true;
        }

        [$exists, $actual] = $this->lookupFieldValue($field, $context, $result);
        $operator = is_string($predicate['operator'] ?? null) ? strtolower($predicate['operator']) : 'eq';
        $expected = $predicate['value'] ?? null;

        return match ($operator) {
            'exists' => $expected === false ? ! $exists : $exists,
            'eq', '=' => $exists && $this->valuesEqual($actual, $expected),
            'neq', '!=' => ! $exists || ! $this->valuesEqual($actual, $expected),
            'gt', '>' => $exists && $this->compareNumbers($actual, $expected, '>'),
            'gte', '>=' => $exists && $this->compareNumbers($actual, $expected, '>='),
            'lt', '<' => $exists && $this->compareNumbers($actual, $expected, '<'),
            'lte', '<=' => $exists && $this->compareNumbers($actual, $expected, '<='),
            'in' => $exists && is_array($expected) && $this->inList($actual, $expected),
            'contains' => $exists && is_string($actual) && is_string($expected)
                && str_contains(mb_strtolower($actual, 'UTF-8'), mb_strtolower($expected, 'UTF-8')),
            'regex' => $exists && is_string($actual) && is_string($expected) && $this->safeRegexMatch($expected, $actual),
            default => false,
        };
    }

    /**
     * @param  array<string, OcrTemplateData>  $index
     * @param  (Closure(string): ?OcrTemplateData)|null  $loader
     * @return list<OcrTemplateData> Ordered root-first ending with `$template`
     */
    private function resolveChain(OcrTemplateData $template, array $index, ?Closure $loader): array
    {
        /** @var list<OcrTemplateData> $reversed */
        $reversed = [];
        /** @var array<string, true> $visited */
        $visited = [];
        /** @var list<string> $path */
        $path = [];

        $current = $template;
        $depth = 0;

        while (true) {
            $key = $this->templateKey($current);
            if (isset($visited[$key])) {
                $path[] = $key;

                throw new InvalidArgumentException(
                    'Template inheritance cycle detected: '.implode(' -> ', $path).'.',
                );
            }

            if ($depth >= self::MAX_INHERITANCE_DEPTH) {
                throw new InvalidArgumentException(
                    'Template inheritance chain exceeds maximum depth of '.self::MAX_INHERITANCE_DEPTH.'.',
                );
            }

            $visited[$key] = true;
            $path[] = $key;
            $reversed[] = $current;

            $parentId = $current->parentTemplateId;
            if ($parentId === null || trim($parentId) === '') {
                break;
            }

            if (isset($visited[$parentId])) {
                $path[] = $parentId;

                throw new InvalidArgumentException(
                    'Template inheritance cycle detected: '.implode(' -> ', $path).'.',
                );
            }

            $parent = $index[$parentId] ?? ($loader !== null ? $loader($parentId) : null);
            if ($parent === null) {
                throw new InvalidArgumentException(
                    "Parent template '{$parentId}' referenced by '{$key}' could not be resolved.",
                );
            }

            $current = $parent;
            $depth++;
        }

        return array_reverse($reversed);
    }

    private function mergePair(OcrTemplateData $parent, OcrTemplateData $child): OcrTemplateData
    {
        $definition = $parent->definition;
        $childDefinition = $child->definition;

        foreach ($childDefinition as $key => $value) {
            if ($key === 'zones') {
                continue;
            }

            if ($key === 'margin_mask' && is_array($value)) {
                $parentMask = is_array($definition['margin_mask'] ?? null)
                    ? self::stringKeyedArray($definition['margin_mask'])
                    : [];
                $definition['margin_mask'] = array_merge($parentMask, self::stringKeyedArray($value));

                continue;
            }

            if ($key === 'visual_hashes' && is_array($value)) {
                $parentHashes = is_array($definition['visual_hashes'] ?? null)
                    ? self::stringKeyedArray($definition['visual_hashes'])
                    : [];
                $definition['visual_hashes'] = array_merge($parentHashes, self::stringKeyedArray($value));

                continue;
            }

            if ($key === 'conditional_branches' && is_array($value)) {
                $parentBranches = is_array($definition['conditional_branches'] ?? null)
                    ? array_values($definition['conditional_branches'])
                    : [];
                $definition['conditional_branches'] = [...$parentBranches, ...array_values($value)];

                continue;
            }

            $definition[$key] = $value;
        }

        $parentZones = $this->normalizeZoneList($parent->definition['zones'] ?? []);
        $childZones = $this->normalizeZoneList($childDefinition['zones'] ?? []);
        $definition['zones'] = $this->mergeZones($parentZones, $childZones);

        $autoTags = array_values(array_unique([...$parent->autoTags, ...$child->autoTags]));
        $filenamePattern = $child->filenamePattern !== null && $child->filenamePattern !== ''
            ? $child->filenamePattern
            : $parent->filenamePattern;

        $autoApproveConfig = $parent->autoApproveConfig;
        if ($child->autoApproveConfig !== null) {
            $autoApproveConfig = array_merge($autoApproveConfig ?? [], $child->autoApproveConfig);
        }

        return new OcrTemplateData(
            id: $child->id,
            slug: $child->slug,
            name: $child->name,
            description: $child->description ?? $parent->description,
            parentTemplateId: $child->parentTemplateId,
            targetKey: $child->targetKey ?? $parent->targetKey,
            ocrProfile: $child->ocrProfile,
            mode: $child->mode,
            schemaVersion: max($parent->schemaVersion, $child->schemaVersion),
            version: $child->version,
            definition: $definition,
            filenamePattern: $filenamePattern,
            autoTags: $autoTags,
            autoApproveConfig: $autoApproveConfig,
            isActive: $child->isActive,
            matchCount: $child->matchCount,
            manualOverrideRate: $child->manualOverrideRate,
            ownerScopeKey: $child->ownerScopeKey,
            ownerType: $child->ownerType,
            ownerId: $child->ownerId,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $parentZones
     * @param  list<array<string, mixed>>  $childZones
     * @return list<array<string, mixed>>
     */
    private function mergeZones(array $parentZones, array $childZones): array
    {
        /** @var array<string, int> $positions */
        $positions = [];
        /** @var array<int, array<string, mixed>> $merged */
        $merged = [];

        foreach ($parentZones as $zone) {
            $id = is_string($zone['id'] ?? null) ? $zone['id'] : null;
            $merged[] = $zone;
            if ($id !== null && $id !== '') {
                $positions[$id] = array_key_last($merged);
            }
        }

        foreach ($childZones as $childZone) {
            $id = is_string($childZone['id'] ?? null) ? $childZone['id'] : null;
            $options = is_array($childZone['options'] ?? null) ? self::stringKeyedArray($childZone['options']) : [];
            $remove = ($options['remove'] ?? false) === true || ($options['disabled'] ?? false) === true;

            if ($id !== null && isset($positions[$id])) {
                $pos = $positions[$id];
                if ($remove) {
                    unset($merged[$pos]);
                    unset($positions[$id]);

                    continue;
                }

                // Override zone keys with child values while preserving unset parent keys.
                $merged[$pos] = array_merge($merged[$pos], $childZone);

                continue;
            }

            if ($remove) {
                continue;
            }

            $merged[] = $childZone;
            if ($id !== null && $id !== '') {
                $positions[$id] = array_key_last($merged);
            }
        }

        return array_values($merged);
    }

    /**
     * @param  iterable<OcrTemplateData>  $templates
     * @return array<string, OcrTemplateData>
     */
    private function buildTemplateIndex(iterable $templates): array
    {
        $index = [];

        foreach ($templates as $entry) {
            if ($entry->id !== null && $entry->id !== '') {
                $index[$entry->id] = $entry;
            }

            if ($entry->slug !== '') {
                $index[$entry->slug] = $entry;
            }
        }

        return $index;
    }

    private function templateKey(OcrTemplateData $template): string
    {
        return $template->id !== null && $template->id !== '' ? $template->id : $template->slug;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: bool, 1: mixed}
     */
    private function lookupFieldValue(string $field, array $context, ?OcrResult $result): array
    {
        if ($field === 'page_count' && $result !== null) {
            return [true, count($result->pages)];
        }

        if ($field === 'average_confidence' && $result !== null) {
            return [true, $result->averageConfidence];
        }

        if (array_key_exists($field, $context)) {
            return [true, $context[$field]];
        }

        if ($result !== null && array_key_exists($field, $result->extractedFields)) {
            return [true, $result->extractedFields[$field]];
        }

        $segments = explode('.', $field);
        $cursor = $context;
        $found = true;

        foreach ($segments as $segment) {
            if (is_array($cursor) && array_key_exists($segment, $cursor)) {
                $cursor = $cursor[$segment];
            } else {
                $found = false;
                break;
            }
        }

        if ($found) {
            return [true, $cursor];
        }

        return [false, null];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveDocumentText(?OcrResult $result, array $context): string
    {
        if ($result !== null) {
            return $result->text;
        }

        return is_string($context['text'] ?? null) ? $context['text'] : '';
    }

    private function valuesEqual(mixed $actual, mixed $expected): bool
    {
        if (is_string($actual) && is_string($expected)) {
            return trim($actual) === trim($expected);
        }

        if ((is_int($actual) || is_float($actual)) && (is_int($expected) || is_float($expected))) {
            return abs((float) $actual - (float) $expected) < 1e-9;
        }

        return $actual === $expected;
    }

    private function compareNumbers(mixed $actual, mixed $expected, string $operator): bool
    {
        if (! is_numeric($actual) || ! is_numeric($expected)) {
            return false;
        }

        $a = (float) $actual;
        $b = (float) $expected;

        return match ($operator) {
            '>' => $a > $b,
            '>=' => $a >= $b,
            '<' => $a < $b,
            '<=' => $a <= $b,
            default => false,
        };
    }

    /**
     * @param  array<array-key, mixed>  $list
     */
    private function inList(mixed $actual, array $list): bool
    {
        foreach ($list as $item) {
            if ($this->valuesEqual($actual, $item)) {
                return true;
            }
        }

        return false;
    }

    private function safeRegexMatch(string $pattern, string $subject): bool
    {
        try {
            return TransformPipeline::safeMatch($pattern, $subject) !== null;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeZoneList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $zones = [];
        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $zones[] = self::stringKeyedArray($entry);
            }
        }

        return $zones;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return list<string>
     */
    private function normalizeStringList(array $raw): array
    {
        $items = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $items[] = trim($entry);
            }
        }

        return $items;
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
