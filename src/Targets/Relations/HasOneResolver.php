<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Relations;

use Phoenixpev\Anagnosis\Targets\OcrRelation;

/**
 * Strips unannounced keys and resolves a nested hasOne relation payload.
 *
 * @api
 */
final class HasOneResolver
{
    /**
     * @return array{
     *     data: array<string, mixed>|null,
     *     error: ?string
     * }
     */
    public function resolve(OcrRelation $relation, mixed $input): array
    {
        if ($input === null || $input === '' || $input === []) {
            return [
                'data' => null,
                'error' => $relation->isRequired()
                    ? "The {$relation->getLabel()} section is required."
                    : null,
            ];
        }

        if (! is_array($input) || array_is_list($input)) {
            return [
                'data' => null,
                'error' => "Expected an object for {$relation->getLabel()}.",
            ];
        }

        $allowed = $relation->allowedNestedFieldKeys();
        $filtered = [];

        foreach ($allowed as $key) {
            if (array_key_exists($key, $input)) {
                $filtered[$key] = $input[$key];
            }
        }

        $hasAnyValue = false;
        foreach ($filtered as $value) {
            if ($value !== null && $value !== '') {
                $hasAnyValue = true;
                break;
            }
        }

        if (! $hasAnyValue) {
            return [
                'data' => null,
                'error' => $relation->isRequired()
                    ? "The {$relation->getLabel()} section is required."
                    : null,
            ];
        }

        return [
            'data' => $filtered,
            'error' => null,
        ];
    }
}
