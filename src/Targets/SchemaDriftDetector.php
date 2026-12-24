<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Phoenixpev\Anagnosis\Data\OcrTemplateData;

/**
 * Compares template target_field_path entries against an OcrTarget schema without crashing on drift.
 *
 * @api
 */
final class SchemaDriftDetector
{
    /**
     * @param  OcrTemplateData|array<string, mixed>  $template
     * @return list<array{
     *     code: string,
     *     zone_id: string,
     *     target_field_path: string,
     *     message: string
     * }>
     */
    public function detect(OcrTemplateData|array $template, OcrTarget $target): array
    {
        $definition = $template instanceof OcrTemplateData
            ? $template->definition
            : (isset($template['definition']) && is_array($template['definition']) ? $template['definition'] : $template);

        $zones = $definition['zones'] ?? null;

        if (! is_array($zones)) {
            return [];
        }

        $warnings = [];

        foreach ($zones as $zone) {
            if (! is_array($zone)) {
                continue;
            }

            $this->inspectZone($zone, $target, $warnings, null);
        }

        return $warnings;
    }

    /**
     * @param  array<array-key, mixed>  $zone
     * @param  list<array{code: string, zone_id: string, target_field_path: string, message: string}>  $warnings
     */
    private function inspectZone(array $zone, OcrTarget $target, array &$warnings, ?string $parentRelationPath): void
    {
        $zoneId = is_string($zone['id'] ?? null) ? $zone['id'] : '';
        $path = $zone['target_field_path'] ?? null;

        if (is_string($path) && trim($path) !== '') {
            $normalizedPath = trim($path);
            $effectivePath = $parentRelationPath !== null && ! str_contains($normalizedPath, '.')
                ? $parentRelationPath.'.'.$normalizedPath
                : $normalizedPath;

            if (! $this->pathExistsInTarget($effectivePath, $target)) {
                $warnings[] = [
                    'code' => 'schema_drift_field_removed',
                    'zone_id' => $zoneId,
                    'target_field_path' => $effectivePath,
                    'message' => "Field '{$effectivePath}' was removed from target '{$target->key()}' — remap or delete zone.",
                ];
            }
        }

        $childZones = $zone['fields'] ?? ($zone['columns'] ?? ($zone['zones'] ?? null));
        if (is_array($childZones)) {
            $nextParent = is_string($path) && trim($path) !== '' ? trim($path) : $parentRelationPath;

            foreach ($childZones as $childZone) {
                if (is_array($childZone)) {
                    $this->inspectZone($childZone, $target, $warnings, $nextParent);
                }
            }
        }
    }

    private function pathExistsInTarget(string $path, OcrTarget $target): bool
    {
        $segments = explode('.', $path);
        $first = $segments[0];

        if (count($segments) === 1) {
            return $target->field($first) !== null || $target->relation($first) !== null;
        }

        $relation = $target->relation($first);

        if ($relation === null) {
            return false;
        }

        $allowedNested = $relation->allowedNestedFieldKeys();

        if ($relation->kind() === OcrRelation::KIND_HAS_MANY) {
            if (count($segments) === 2 && ($segments[1] === '*' || ctype_digit($segments[1]))) {
                return true;
            }

            if (count($segments) === 3 && ($segments[1] === '*' || ctype_digit($segments[1]))) {
                return in_array($segments[2], $allowedNested, true);
            }

            return count($segments) === 2 && in_array($segments[1], $allowedNested, true);
        }

        if ($relation->kind() === OcrRelation::KIND_HAS_ONE) {
            return count($segments) === 2 && in_array($segments[1], $allowedNested, true);
        }

        if (count($segments) === 2) {
            $fieldName = $segments[1];

            return $fieldName === 'id'
                || $fieldName === 'raw_text'
                || $fieldName === $relation->getDisplayColumn()
                || in_array($fieldName, $allowedNested, true);
        }

        return false;
    }
}
