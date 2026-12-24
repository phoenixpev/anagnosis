<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Relations;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\Rules\Exists;
use Phoenixpev\Anagnosis\Targets\OcrRelation;

/**
 * Resolves belongsToMany relations using scoped fuzzy matching, Rule::exists(), and optional allowCreate.
 *
 * @api
 */
final class BelongsToManyResolver
{
    public function __construct(
        private readonly BelongsToResolver $belongsToResolver = new BelongsToResolver,
    ) {}

    /**
     * @return array{
     *     selected_ids: list<int|string>,
     *     candidates: list<array{id: int|string, label: string, match_score: float, matched_on: string}>,
     *     allow_create: bool,
     *     create_payloads: list<array<string, mixed>>,
     *     exists_rule: ?Exists,
     *     error: ?string
     * }
     */
    public function resolve(
        OcrRelation $relation,
        mixed $input,
        ?Authenticatable $user = null,
    ): array {
        $existsRule = $this->belongsToResolver->scopedExistsRule($relation, $user);

        if ($input === null || $input === '' || $input === []) {
            $minItems = $relation->getMinItems();
            $error = null;

            if ($relation->isRequired()) {
                $error = "At least one {$relation->getLabel()} selection is required.";
            } elseif ($minItems !== null && $minItems > 0) {
                $error = "{$relation->getLabel()} requires at least {$minItems} selection(s).";
            }

            return [
                'selected_ids' => [],
                'candidates' => [],
                'allow_create' => $relation->allowsCreate(),
                'create_payloads' => [],
                'exists_rule' => $existsRule,
                'error' => $error,
            ];
        }

        if (! is_array($input) || ! array_is_list($input)) {
            return [
                'selected_ids' => [],
                'candidates' => [],
                'allow_create' => $relation->allowsCreate(),
                'create_payloads' => [],
                'exists_rule' => $existsRule,
                'error' => "Expected a list of selections for {$relation->getLabel()}.",
            ];
        }

        $selectedIds = [];
        $candidatesById = [];
        $createPayloads = [];
        $error = null;

        foreach ($input as $item) {
            $resolved = $this->belongsToResolver->resolve($relation, $item, $user);

            if ($resolved['error'] !== null && $error === null) {
                $error = $resolved['error'];
            }

            if ($resolved['mode'] === 'create' && $resolved['create_payload'] !== null) {
                $createPayloads[] = $resolved['create_payload'];
            } elseif ($resolved['selected_id'] !== null && ! in_array($resolved['selected_id'], $selectedIds, true)) {
                $selectedIds[] = $resolved['selected_id'];
            }

            foreach ($resolved['candidates'] as $candidate) {
                $idKey = (string) $candidate['id'];
                if (! isset($candidatesById[$idKey]) || $candidate['match_score'] > $candidatesById[$idKey]['match_score']) {
                    $candidatesById[$idKey] = $candidate;
                }
            }
        }

        $totalSelected = count($selectedIds) + count($createPayloads);
        $minItems = $relation->getMinItems();
        $maxItems = $relation->getMaxItems();

        if ($error === null && $minItems !== null && $totalSelected < $minItems) {
            $error = "{$relation->getLabel()} requires at least {$minItems} selection(s).";
        } elseif ($error === null && $relation->isRequired() && $totalSelected === 0) {
            $error = "At least one {$relation->getLabel()} selection is required.";
        } elseif ($error === null && $maxItems !== null && $totalSelected > $maxItems) {
            $error = "{$relation->getLabel()} allows at most {$maxItems} selection(s).";
        }

        $candidates = array_values($candidatesById);
        usort(
            $candidates,
            static fn (array $a, array $b): int => $b['match_score'] <=> $a['match_score']
                ?: strcmp($a['label'], $b['label']),
        );

        return [
            'selected_ids' => $selectedIds,
            'candidates' => $candidates,
            'allow_create' => $relation->allowsCreate(),
            'create_payloads' => $createPayloads,
            'exists_rule' => $existsRule,
            'error' => $error,
        ];
    }

    /**
     * @return list<array{id: int|string, label: string, match_score: float, matched_on: string}>
     */
    public function search(
        OcrRelation $relation,
        string $query,
        ?Authenticatable $user = null,
        int $limit = 10,
    ): array {
        return $this->belongsToResolver->search($relation, $query, $user, $limit);
    }
}
