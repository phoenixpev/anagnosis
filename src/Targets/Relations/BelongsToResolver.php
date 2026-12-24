<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Relations;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Phoenixpev\Anagnosis\Targets\OcrRelation;

/**
 * Resolves belongsTo relations with identical scopeQuery() enforcement across search and Rule::exists().
 *
 * @api
 */
final class BelongsToResolver
{
    public const float AUTO_SELECT_THRESHOLD = 0.75;

    public const float CANDIDATE_THRESHOLD = 0.35;

    /**
     * Resolve a raw relation input ({id, raw_text, mode, ...fields}) against scoped candidates.
     *
     * @return array{
     *     selected_id: int|string|null,
     *     mode: string,
     *     candidates: list<array{id: int|string, label: string, match_score: float, matched_on: string}>,
     *     allow_create: bool,
     *     create_payload: array<string, mixed>|null,
     *     exists_rule: ?Exists,
     *     error: ?string
     * }
     */
    public function resolve(
        OcrRelation $relation,
        mixed $input,
        ?Authenticatable $user = null,
    ): array {
        $existsRule = $this->scopedExistsRule($relation, $user);

        if ($input === null || $input === '' || $input === []) {
            return [
                'selected_id' => null,
                'mode' => 'clear',
                'candidates' => [],
                'allow_create' => $relation->allowsCreate(),
                'create_payload' => null,
                'exists_rule' => $existsRule,
                'error' => ($relation->kind() === OcrRelation::KIND_BELONGS_TO && $relation->isRequired())
                    ? "The {$relation->getLabel()} relation is required."
                    : null,
            ];
        }

        if (is_int($input) || (is_string($input) && ctype_digit(trim($input)))) {
            $id = is_int($input) ? $input : trim($input);

            return $this->resolveById($relation, $id, $user, $existsRule);
        }

        if (is_string($input)) {
            return $this->resolveByText($relation, trim($input), $user, $existsRule);
        }

        if (! is_array($input)) {
            return [
                'selected_id' => null,
                'mode' => 'match',
                'candidates' => [],
                'allow_create' => $relation->allowsCreate(),
                'create_payload' => null,
                'exists_rule' => $existsRule,
                'error' => "Invalid input provided for {$relation->getLabel()}.",
            ];
        }

        $mode = is_string($input['mode'] ?? null) ? $input['mode'] : 'match';
        $explicitId = $input['id'] ?? null;
        $rawText = is_string($input['raw_text'] ?? null) ? trim($input['raw_text']) : '';

        if ($mode === 'create') {
            return $this->resolveCreate($relation, $input, $rawText, $existsRule);
        }

        if ($explicitId !== null && $explicitId !== '') {
            if (! is_int($explicitId) && ! is_string($explicitId)) {
                return [
                    'selected_id' => null,
                    'mode' => 'match',
                    'candidates' => [],
                    'allow_create' => $relation->allowsCreate(),
                    'create_payload' => null,
                    'exists_rule' => $existsRule,
                    'error' => "Invalid identifier provided for {$relation->getLabel()}.",
                ];
            }

            return $this->resolveById($relation, $explicitId, $user, $existsRule, $rawText);
        }

        if ($rawText !== '') {
            return $this->resolveByText($relation, $rawText, $user, $existsRule);
        }

        return [
            'selected_id' => null,
            'mode' => 'clear',
            'candidates' => [],
            'allow_create' => $relation->allowsCreate(),
            'create_payload' => null,
            'exists_rule' => $existsRule,
            'error' => ($relation->kind() === OcrRelation::KIND_BELONGS_TO && $relation->isRequired())
                ? "The {$relation->getLabel()} relation is required."
                : null,
        ];
    }

    /**
     * Scoped async search used by GET /targets/{target}/relations/{relation}/search and fuzzy resolution.
     *
     * @return list<array{id: int|string, label: string, match_score: float, matched_on: string}>
     */
    public function search(
        OcrRelation $relation,
        string $query,
        ?Authenticatable $user = null,
        int $limit = 10,
    ): array {
        $modelClass = $relation->getModelClass();

        if ($modelClass === null || $limit <= 0) {
            return [];
        }

        $needle = trim($query);
        $displayColumn = $relation->getDisplayColumn();
        $searchColumns = $relation->getSearchColumns();

        $builder = $this->scopedQuery($modelClass, $relation, $user);

        if ($needle !== '') {
            $lowerNeedle = mb_strtolower($needle, 'UTF-8');

            $builder->where(static function (Builder $sub) use ($searchColumns, $lowerNeedle): void {
                $query = $sub->getQuery();
                $grammar = $query->getGrammar();
                $escaped = self::escapeLike($lowerNeedle, '!', $grammar instanceof SqlServerGrammar);
                $pattern = '%'.$escaped.'%';
                $wheres = [];
                $bindings = [];

                foreach ($searchColumns as $index => $column) {
                    $wrapped = $grammar->wrap($column);
                    $wheres[] = [
                        'type' => 'raw',
                        'sql' => "LOWER({$wrapped}) LIKE ? ESCAPE '!'",
                        'boolean' => $index === 0 ? 'and' : 'or',
                    ];
                    $bindings[] = $pattern;
                }

                // Append raw entries via mergeWheres so grammar-wrapped columns keep bound ESCAPE '!' semantics.
                $query->mergeWheres($wheres, $bindings);
            });
        }

        /** @var Collection<int, Model> $records */
        $records = $builder->limit(max($limit * 3, 25))->get();

        // Fallback to a bounded fuzzy scan when SQL LIKE misses OCR typos.
        if ($records->isEmpty() && $needle !== '') {
            $records = $this->scopedQuery($modelClass, $relation, $user)
                ->limit(100)
                ->get();
        }

        $scored = [];

        foreach ($records as $record) {
            $key = $record->getKey();
            if (! is_int($key) && ! is_string($key)) {
                continue;
            }

            $rawLabel = $record->getAttribute($displayColumn);
            $label = is_scalar($rawLabel) ? (string) $rawLabel : (string) $key;

            $bestScore = $needle === '' ? 1.0 : 0.0;
            $matchedOn = $displayColumn;

            if ($needle !== '') {
                foreach ($searchColumns as $column) {
                    $candidateValue = $record->getAttribute($column);
                    if (! is_scalar($candidateValue)) {
                        continue;
                    }

                    $score = self::similarity($needle, (string) $candidateValue);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $matchedOn = $column;
                    }
                }

                if ($bestScore < self::CANDIDATE_THRESHOLD) {
                    continue;
                }
            }

            $scored[] = [
                'id' => $key,
                'label' => $label,
                'match_score' => round($bestScore, 4),
                'matched_on' => $matchedOn,
            ];
        }

        usort(
            $scored,
            static fn (array $a, array $b): int => $b['match_score'] <=> $a['match_score']
                ?: strcmp($a['label'], $b['label']),
        );

        return array_slice($scored, 0, $limit);
    }

    /**
     * Build a native Laravel Rule::exists() carrying the EXACT same scopeQuery() constraints.
     */
    public function scopedExistsRule(OcrRelation $relation, ?Authenticatable $user = null): ?Exists
    {
        $modelClass = $relation->getModelClass();

        if ($modelClass === null) {
            return null;
        }

        $model = new $modelClass;
        $connection = $model->getConnectionName();
        $table = $connection !== null && $connection !== ''
            ? $connection.'.'.$model->getTable()
            : $model->getTable();
        $keyName = $model->getKeyName();

        $rule = Rule::exists($table, $keyName);
        $modelQuery = $this->scopedQuery($modelClass, $relation, $user);
        $baseQuery = $modelQuery->toBase();

        if ($baseQuery->wheres !== []) {
            $rule->where(static function (QueryBuilder $query) use ($baseQuery): void {
                $query->where(static function (QueryBuilder $nested) use ($baseQuery): void {
                    $nested->mergeWheres($baseQuery->wheres, $baseQuery->getRawBindings()['where']);
                });
            });
        }

        return $rule;
    }

    /**
     * Build a scoped Eloquent query for the relation model.
     *
     * @param  class-string<Model>  $modelClass
     * @return Builder<Model>
     */
    public function scopedQuery(
        string $modelClass,
        OcrRelation $relation,
        ?Authenticatable $user = null,
    ): Builder {
        /** @var Builder<Model> $builder */
        $builder = $modelClass::query();
        $scope = $relation->getScopeQuery();

        if ($scope !== null) {
            $scope($builder, $user);
        }

        return $builder;
    }

    /**
     * Compute normalized case-insensitive similarity between query text and candidate value [0.0..1.0].
     */
    public static function similarity(string $needle, string $haystack): float
    {
        $a = self::normalizeForMatch($needle);
        $b = self::normalizeForMatch($haystack);

        if ($a === '' || $b === '') {
            return 0.0;
        }

        if ($a === $b) {
            return 1.0;
        }

        $percent = 0.0;
        similar_text($a, $b, $percent);
        $score = $percent / 100.0;

        if (str_contains($b, $a) || str_contains($a, $b)) {
            $shorter = min(strlen($a), strlen($b));
            $longer = max(strlen($a), strlen($b));
            $ratio = $shorter / $longer;
            $score = max($score, 0.72 + (0.23 * $ratio));
        }

        if (strlen($a) <= 255 && strlen($b) <= 255) {
            $maxLen = max(strlen($a), strlen($b));
            $levScore = 1.0 - (levenshtein($a, $b) / $maxLen);
            $score = max($score, $levScore);
        }

        return max(0.0, min(1.0, $score));
    }

    /**
     * Escape LIKE metacharacters for safe parameterized wildcard queries.
     */
    public static function escapeLike(string $value, string $escape = '\\', bool $escapeBrackets = false): string
    {
        $search = [$escape, '%', '_'];
        $replace = [$escape.$escape, $escape.'%', $escape.'_'];

        if ($escapeBrackets) {
            $search[] = '[';
            $replace[] = $escape.'[';
        }

        return str_replace($search, $replace, $value);
    }

    /**
     * @return array{
     *     selected_id: int|string|null,
     *     mode: string,
     *     candidates: list<array{id: int|string, label: string, match_score: float, matched_on: string}>,
     *     allow_create: bool,
     *     create_payload: array<string, mixed>|null,
     *     exists_rule: ?Exists,
     *     error: ?string
     * }
     */
    private function resolveById(
        OcrRelation $relation,
        int|string $id,
        ?Authenticatable $user,
        ?Exists $existsRule,
        string $rawText = '',
    ): array {
        $modelClass = $relation->getModelClass();

        if ($modelClass === null) {
            return [
                'selected_id' => $id,
                'mode' => 'match',
                'candidates' => [],
                'allow_create' => $relation->allowsCreate(),
                'create_payload' => null,
                'exists_rule' => $existsRule,
                'error' => null,
            ];
        }

        $record = $this->scopedQuery($modelClass, $relation, $user)
            ->whereKey($id)
            ->first();

        if (! $record instanceof Model) {
            $candidates = $rawText !== '' ? $this->search($relation, $rawText, $user) : [];

            return [
                'selected_id' => null,
                'mode' => 'match',
                'candidates' => $candidates,
                'allow_create' => $relation->allowsCreate(),
                'create_payload' => null,
                'exists_rule' => $existsRule,
                'error' => "The selected {$relation->getLabel()} is invalid or inaccessible.",
            ];
        }

        $key = $record->getKey();
        $resolvedId = is_int($key) || is_string($key) ? $key : $id;
        $rawLabel = $record->getAttribute($relation->getDisplayColumn());
        $label = is_scalar($rawLabel) ? (string) $rawLabel : (string) $resolvedId;

        return [
            'selected_id' => $resolvedId,
            'mode' => 'match',
            'candidates' => [
                [
                    'id' => $resolvedId,
                    'label' => $label,
                    'match_score' => 1.0,
                    'matched_on' => (new $modelClass)->getKeyName(),
                ],
            ],
            'allow_create' => $relation->allowsCreate(),
            'create_payload' => null,
            'exists_rule' => $existsRule,
            'error' => null,
        ];
    }

    /**
     * @return array{
     *     selected_id: int|string|null,
     *     mode: string,
     *     candidates: list<array{id: int|string, label: string, match_score: float, matched_on: string}>,
     *     allow_create: bool,
     *     create_payload: array<string, mixed>|null,
     *     exists_rule: ?Exists,
     *     error: ?string
     * }
     */
    private function resolveByText(
        OcrRelation $relation,
        string $rawText,
        ?Authenticatable $user,
        ?Exists $existsRule,
    ): array {
        $candidates = $this->search($relation, $rawText, $user);
        $top = $candidates[0] ?? null;
        $selectedId = $top !== null && $top['match_score'] >= self::AUTO_SELECT_THRESHOLD
            ? $top['id']
            : null;

        return [
            'selected_id' => $selectedId,
            'mode' => 'match',
            'candidates' => $candidates,
            'allow_create' => $relation->allowsCreate(),
            'create_payload' => null,
            'exists_rule' => $existsRule,
            'error' => ($selectedId === null && $relation->kind() === OcrRelation::KIND_BELONGS_TO && $relation->isRequired())
                ? "The {$relation->getLabel()} relation is required."
                : null,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array{
     *     selected_id: int|string|null,
     *     mode: string,
     *     candidates: list<array{id: int|string, label: string, match_score: float, matched_on: string}>,
     *     allow_create: bool,
     *     create_payload: array<string, mixed>|null,
     *     exists_rule: ?Exists,
     *     error: ?string
     * }
     */
    private function resolveCreate(
        OcrRelation $relation,
        array $input,
        string $rawText,
        ?Exists $existsRule,
    ): array {
        if (! $relation->allowsCreate()) {
            return [
                'selected_id' => null,
                'mode' => 'create',
                'candidates' => [],
                'allow_create' => false,
                'create_payload' => null,
                'exists_rule' => $existsRule,
                'error' => "Creating new {$relation->getLabel()} records is not allowed.",
            ];
        }

        $displayColumn = $relation->getDisplayColumn();
        $payload = [];
        $allowedKeys = $relation->allowedNestedFieldKeys();

        if ($allowedKeys !== []) {
            $rawAttributes = isset($input['attributes']) && is_array($input['attributes'])
                ? $input['attributes']
                : $input;

            foreach ($allowedKeys as $key) {
                if (array_key_exists($key, $rawAttributes)) {
                    $payload[$key] = $rawAttributes[$key];
                }
            }
        }

        if (! isset($payload[$displayColumn]) || $payload[$displayColumn] === '') {
            if ($rawText !== '') {
                $payload[$displayColumn] = $rawText;
            }
        }

        $labelValue = $payload[$displayColumn] ?? null;
        if (! is_scalar($labelValue) || trim((string) $labelValue) === '') {
            return [
                'selected_id' => null,
                'mode' => 'create',
                'candidates' => [],
                'allow_create' => true,
                'create_payload' => null,
                'exists_rule' => $existsRule,
                'error' => "A {$displayColumn} value is required to create {$relation->getLabel()}.",
            ];
        }

        return [
            'selected_id' => null,
            'mode' => 'create',
            'candidates' => [],
            'allow_create' => true,
            'create_payload' => $payload,
            'exists_rule' => $existsRule,
            'error' => null,
        ];
    }

    private static function normalizeForMatch(string $value): string
    {
        $lower = mb_strtolower(trim($value), 'UTF-8');
        $collapsed = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $lower);

        return trim((string) preg_replace('/\s+/u', ' ', $collapsed));
    }
}
