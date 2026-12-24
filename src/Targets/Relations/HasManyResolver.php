<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Relations;

use Phoenixpev\Anagnosis\Targets\OcrRelation;

/**
 * Strips unannounced keys and validates item-count bounds for a nested hasMany relation payload.
 *
 * @api
 */
final class HasManyResolver
{
    /**
     * @return array{
     *     items: list<array<string, mixed>>,
     *     error: ?string
     * }
     */
    public function resolve(OcrRelation $relation, mixed $input): array
    {
        if ($input === null || $input === '' || $input === []) {
            $minItems = $relation->getMinItems();
            $error = null;

            if ($relation->isRequired() && ($minItems === null || $minItems < 1)) {
                $error = "At least one item is required for {$relation->getLabel()}.";
            } elseif ($minItems !== null && $minItems > 0) {
                $error = "{$relation->getLabel()} requires at least {$minItems} item(s).";
            }

            return [
                'items' => [],
                'error' => $error,
            ];
        }

        if (! is_array($input) || ! array_is_list($input)) {
            return [
                'items' => [],
                'error' => "Expected a list of items for {$relation->getLabel()}.",
            ];
        }

        $allowed = $relation->allowedNestedFieldKeys();
        $items = [];

        foreach ($input as $index => $rawItem) {
            if (! is_array($rawItem)) {
                return [
                    'items' => [],
                    'error' => "Item #{$index} in {$relation->getLabel()} must be an object.",
                ];
            }

            $filtered = [];
            foreach ($allowed as $key) {
                if (array_key_exists($key, $rawItem)) {
                    $filtered[$key] = $rawItem[$key];
                }
            }

            $items[] = $filtered;
        }

        $count = count($items);
        $minItems = $relation->getMinItems();
        $maxItems = $relation->getMaxItems();

        if ($minItems !== null && $count < $minItems) {
            return [
                'items' => $items,
                'error' => "{$relation->getLabel()} requires at least {$minItems} item(s).",
            ];
        }

        if ($maxItems !== null && $count > $maxItems) {
            return [
                'items' => $items,
                'error' => "{$relation->getLabel()} allows at most {$maxItems} item(s).",
            ];
        }

        return [
            'items' => $items,
            'error' => null,
        ];
    }
}
