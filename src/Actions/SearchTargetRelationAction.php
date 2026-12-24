<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Targets\OcrRelation;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Phoenixpev\Anagnosis\Targets\Relations\BelongsToManyResolver;
use Phoenixpev\Anagnosis\Targets\Relations\BelongsToResolver;

/**
 * Executes scoped async candidate search for BelongsTo / BelongsToMany target relations.
 */
final class SearchTargetRelationAction
{
    public function __construct(
        private readonly OcrTargetRegistry $targetRegistry,
        private readonly BelongsToResolver $belongsToResolver = new BelongsToResolver,
        private readonly BelongsToManyResolver $belongsToManyResolver = new BelongsToManyResolver,
    ) {}

    /**
     * @return array{candidates: list<array{id: int|string, label: string, match_score: float, matched_on: string}>, allow_create: bool}
     */
    public function execute(
        string $targetKey,
        string $relationKey,
        string $query,
        ?Authenticatable $user = null,
        int $limit = 10,
    ): array {
        $target = $this->targetRegistry->getOrFail($targetKey);

        if (! $target->isAuthorized($user, null, 'create') && ! $target->isAuthorized($user, null, 'viewAny')) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $relation = $target->relation($relationKey);
        if ($relation === null || ! in_array($relation->kind(), [OcrRelation::KIND_BELONGS_TO, OcrRelation::KIND_BELONGS_TO_MANY], true)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.relation_not_found'),
                errorCode: 'relation_not_found',
                httpStatus: 404,
                context: ['target_key' => $targetKey, 'relation' => $relationKey],
            );
        }

        $safeLimit = max(1, min(50, $limit));
        $candidates = $relation->kind() === OcrRelation::KIND_BELONGS_TO_MANY
            ? $this->belongsToManyResolver->search($relation, $query, $user, $safeLimit)
            : $this->belongsToResolver->search($relation, $query, $user, $safeLimit);

        return [
            'candidates' => $candidates,
            'allow_create' => $relation->allowsCreate(),
        ];
    }
}
