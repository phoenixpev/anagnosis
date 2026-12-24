<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Phoenixpev\Anagnosis\Data\TargetCommitResult;
use Phoenixpev\Anagnosis\Data\TargetValidationResult;
use Phoenixpev\Anagnosis\Enums\ExtractionStatus;
use Phoenixpev\Anagnosis\Events\OcrCommitUndone;
use Phoenixpev\Anagnosis\Events\OcrRecordCommitted;
use Phoenixpev\Anagnosis\Events\OcrRecordPendingApproval;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use SensitiveParameter;

/**
 * Transactional persistence engine for OcrTarget commits, updates, duplicate conflicts, and undo rollbacks.
 *
 * @api
 */
final class TargetPersister
{
    private const int IDEMPOTENCY_TTL_SECONDS = 86400;

    public function __construct(
        private readonly TargetValidator $validator = new TargetValidator,
        private readonly UndoTokenStore $undoTokenStore = new UndoTokenStore,
    ) {}

    /**
     * Validate and persist an OcrTarget submission inside a database transaction.
     *
     * @param  array<string, mixed>  $inputValues
     * @param  array<string, mixed>  $options
     */
    public function commit(
        OcrTarget $target,
        array $inputValues,
        array $options = [],
    ): TargetCommitResult {
        $user = ($options['user'] ?? null) instanceof Authenticatable ? $options['user'] : null;
        $existingModel = ($options['existing_model'] ?? null) instanceof Model ? $options['existing_model'] : null;
        $idempotencyKey = is_string($options['idempotency_key'] ?? null) && trim($options['idempotency_key']) !== ''
            ? trim($options['idempotency_key'])
            : null;
        $actorId = $user !== null ? (string) $user->getAuthIdentifier() : null;

        if ($idempotencyKey === null) {
            return $this->executeCommit($target, $inputValues, $options, $user, $existingModel, $actorId, null);
        }

        $ability = $existingModel !== null ? 'update' : 'create';
        if (! $target->isAuthorized($user, $existingModel, $ability)) {
            throw new OcrException(
                message: "You are not authorized to {$ability} records for target '{$target->key()}'.",
                errorCode: 'forbidden',
                httpStatus: 403,
                context: ['target_key' => $target->key(), 'ability' => $ability],
            );
        }

        $cacheKey = $this->resolveIdempotencyCacheKey($target, $actorId, $existingModel, $idempotencyKey);

        /** @var TargetCommitResult $result */
        $result = $this->runIdempotencyLocked($cacheKey, function () use (
            $target,
            $inputValues,
            $options,
            $user,
            $existingModel,
            $actorId,
            $cacheKey,
        ): TargetCommitResult {
            $cached = $this->cache()->get($cacheKey);
            if (is_array($cached)) {
                $hydrated = $this->hydrateIdempotencyResult($this->stringKeyed($cached));
                if ($hydrated !== null) {
                    return $hydrated;
                }
            }

            return $this->executeCommit($target, $inputValues, $options, $user, $existingModel, $actorId, $cacheKey);
        });

        return $result;
    }

    /**
     * @param  array<string, mixed>  $inputValues
     * @param  array<string, mixed>  $options
     */
    private function executeCommit(
        OcrTarget $target,
        array $inputValues,
        array $options,
        ?Authenticatable $user,
        ?Model $existingModel,
        ?string $actorId,
        ?string $idempotencyCacheKey,
    ): TargetCommitResult {
        $scanId = is_string($options['scan_id'] ?? null) ? $options['scan_id'] : null;
        $extractionId = is_string($options['extraction_id'] ?? null) ? $options['extraction_id'] : null;
        $acknowledgeWarnings = (bool) ($options['acknowledge_warnings'] ?? false);
        $duplicateResolution = is_string($options['duplicate_resolution'] ?? null)
            ? $options['duplicate_resolution']
            : null;

        /** @var list<string> $sourceScanIds */
        $sourceScanIds = [];
        if (is_array($options['source_scan_ids'] ?? null)) {
            foreach ($options['source_scan_ids'] as $id) {
                if (is_string($id) && $id !== '') {
                    $sourceScanIds[] = $id;
                }
            }
        }
        if ($scanId !== null && ! in_array($scanId, $sourceScanIds, true)) {
            array_unshift($sourceScanIds, $scanId);
        }

        /** @var array<string, mixed> $provenance */
        $provenance = [];
        if (is_array($options['provenance'] ?? null)) {
            foreach ($options['provenance'] as $k => $v) {
                if (is_string($k)) {
                    $provenance[$k] = $v;
                }
            }
        }

        $context = is_array($options['context'] ?? null) ? $this->stringKeyed($options['context']) : [];
        if ($scanId !== null) {
            $context['scan_id'] = $scanId;
        }
        if (is_array($options['field_confidences'] ?? null)) {
            $context['field_confidences'] = $options['field_confidences'];
        }
        if (is_array($options['manually_verified_fields'] ?? null)) {
            $context['manually_verified_fields'] = $options['manually_verified_fields'];
        }

        $validation = $this->validator->validate(
            target: $target,
            inputValues: $inputValues,
            context: $context,
            onlyFields: null,
            user: $user,
            existingModel: $existingModel,
            dispatchEvents: true,
        );

        if ($validation->hasErrors()) {
            throw $this->makeStructuredException(
                message: 'Validation failed for OCR target submission.',
                errorCode: 'validation_failed',
                httpStatus: 422,
                extraPayload: [
                    'errors' => $validation->errors,
                    'warnings' => $validation->warnings,
                ],
                context: ['target_key' => $target->key(), 'error_fields' => array_keys($validation->errors)],
            );
        }

        if ($validation->hasWarnings() && ! $acknowledgeWarnings) {
            throw $this->makeStructuredException(
                message: 'Warnings must be acknowledged before committing this record.',
                errorCode: 'warnings_unacknowledged',
                httpStatus: 422,
                extraPayload: [
                    'warnings' => $validation->warnings,
                ],
                context: ['target_key' => $target->key(), 'warning_fields' => array_keys($validation->warnings)],
            );
        }

        $explicitInputKeys = array_keys($this->validator->stripUnannouncedKeys($target, $inputValues));
        $normalizedFields = $this->extractNormalizedFields($target, $validation);
        $mode = $existingModel !== null ? 'update' : 'create';
        $custodyHash = $this->computeChainOfCustodyHash($target->key(), $normalizedFields, $sourceScanIds, $actorId);

        $duplicateCheckData = $normalizedFields;
        if ($existingModel !== null) {
            foreach ($target->allowedFieldKeys() as $fieldKey) {
                if (! in_array($fieldKey, $explicitInputKeys, true)) {
                    $duplicateCheckData[$fieldKey] = $existingModel->getAttribute($fieldKey);
                }
            }
        }
        $duplicateCheckData = [
            ...$duplicateCheckData,
            ...$this->extractBelongsToForeignKeys($target, $validation->resolvedRelations, $existingModel, $explicitInputKeys),
        ];

        $connectionName = $this->resolveConnectionName($target, $existingModel);
        $dbConnection = ($connectionName !== null && $connectionName !== '')
            ? DB::connection($connectionName)
            : DB::connection();
        $isNested = $dbConnection->transactionLevel() > 0;

        $commitState = new class
        {
            /** @var array{token: string, expires_at: string}|null */
            public ?array $issuedUndo = null;

            public bool $shouldDispatchPendingApproval = false;
        };

        try {
            $result = $dbConnection->transaction(function () use (
                $dbConnection,
                $isNested,
                $target,
                $validation,
                $normalizedFields,
                $duplicateCheckData,
                $duplicateResolution,
                $existingModel,
                $mode,
                $provenance,
                $sourceScanIds,
                $scanId,
                $extractionId,
                $actorId,
                $user,
                $custodyHash,
                $explicitInputKeys,
                $idempotencyCacheKey,
                $commitState,
            ): TargetCommitResult {
                // Duplicate detection runs inside the transaction on the target model's connection.
                $duplicate = $target->checkDuplicate($duplicateCheckData, $existingModel, $user);

                if ($duplicate !== null) {
                    if ($duplicateResolution === 'skip') {
                        $canViewDuplicate = $this->canViewDuplicate($target, $duplicate, $user);

                        return new TargetCommitResult(
                            status: ExtractionStatus::Rejected,
                            modelType: $duplicate['model_type'],
                            modelId: $canViewDuplicate ? $duplicate['model_id'] : '',
                            modelSummary: $canViewDuplicate ? $duplicate['summary'] : null,
                            extractionId: $extractionId,
                        );
                    }

                    if ($duplicateResolution === 'update_existing') {
                        $duplicateClass = $duplicate['model_type'];
                        if (is_subclass_of($duplicateClass, Model::class)) {
                            $found = $duplicateClass::query()->find($duplicate['model_id']);
                            if (! $found instanceof Model) {
                                throw new OcrException(
                                    message: 'The duplicate record could not be loaded for update.',
                                    errorCode: 'duplicate_not_found',
                                    httpStatus: 404,
                                    context: ['target_key' => $target->key(), 'model_id' => $duplicate['model_id']],
                                );
                            }

                            if (! $target->isAuthorized($user, $found, 'update')) {
                                throw new OcrException(
                                    message: "You are not authorized to update records for target '{$target->key()}'.",
                                    errorCode: 'forbidden',
                                    httpStatus: 403,
                                    context: ['target_key' => $target->key()],
                                );
                            }

                            $existingModel = $found;
                            $mode = 'update';
                        }
                    } else {
                        $canViewDuplicate = $this->canViewDuplicate($target, $duplicate, $user);
                        $safeDuplicate = $canViewDuplicate
                            ? $duplicate
                            : [
                                'model_type' => $duplicate['model_type'],
                                'model_id' => null,
                                'summary' => null,
                                'matched_on' => $duplicate['matched_on'],
                            ];
                        $exceptionContext = [
                            'target_key' => $target->key(),
                            'matched_on' => $duplicate['matched_on'],
                        ];
                        if ($canViewDuplicate) {
                            $exceptionContext['model_id'] = $duplicate['model_id'];
                        }

                        throw $this->makeStructuredException(
                            message: 'A matching record already exists.',
                            errorCode: 'duplicate_conflict',
                            httpStatus: 409,
                            extraPayload: [
                                'duplicate' => $safeDuplicate,
                            ],
                            context: $exceptionContext,
                        );
                    }
                }

                if ($target->shouldRequireApproval($normalizedFields, $user)) {
                    $summary = $this->extractSummary($target, $normalizedFields, $existingModel);
                    $commitState->shouldDispatchPendingApproval = true;

                    return new TargetCommitResult(
                        status: ExtractionStatus::PendingApproval,
                        modelType: $target->getModelClass() ?? $target->key(),
                        modelId: $existingModel !== null && is_scalar($existingModel->getKey())
                            ? (string) $existingModel->getKey()
                            : '',
                        modelSummary: $summary,
                        extractionId: $extractionId,
                        chainOfCustodyHash: $custodyHash,
                    );
                }

                $diff = null;
                $pendingUndoData = null;

                if ($target->hasCustomPersister()) {
                    $persisted = $target->runPersistUsing($normalizedFields, [
                        'mode' => $mode,
                        'existing_model' => $existingModel,
                        'provenance' => $provenance,
                        'source_scan_ids' => $sourceScanIds,
                        'user' => $user,
                        'target' => $target,
                        'parsed_values' => $validation->parsedValues,
                        'computed_values' => $validation->computedValues,
                        'resolved_relations' => $validation->resolvedRelations,
                    ]);

                    if ($persisted instanceof Model) {
                        $modelType = $persisted::class;
                        $modelId = is_scalar($persisted->getKey()) ? (string) $persisted->getKey() : '';
                        $summary = $this->extractSummary($target, $normalizedFields, $persisted);
                    } elseif (is_array($persisted)) {
                        $modelType = is_string($persisted['model_type'] ?? null)
                            ? $persisted['model_type']
                            : ($target->getModelClass() ?? $target->key());
                        $modelId = is_scalar($persisted['model_id'] ?? null) ? (string) $persisted['model_id'] : '';
                        $summary = is_string($persisted['model_summary'] ?? null)
                            ? $persisted['model_summary']
                            : $this->extractSummary($target, $normalizedFields, $existingModel);
                    } else {
                        $modelType = $target->getModelClass() ?? $target->key();
                        $modelId = is_scalar($persisted) ? (string) $persisted : '';
                        $summary = $this->extractSummary($target, $normalizedFields, $existingModel);
                    }
                } else {
                    $modelClass = $target->getModelClass();

                    if ($modelClass === null || ! is_subclass_of($modelClass, Model::class)) {
                        throw new OcrException(
                            message: "Target '{$target->key()}' must define model() or persistUsing().",
                            errorCode: 'target_misconfigured',
                            httpStatus: 500,
                            context: ['target_key' => $target->key()],
                        );
                    }

                    $model = $existingModel ?? new $modelClass;
                    $belongsToForeignKeys = $this->resolveBelongsToForeignKeys(
                        $target,
                        $model,
                        $validation->resolvedRelations,
                        $mode,
                        $explicitInputKeys,
                        $user,
                    );

                    // In update mode, write ONLY scalar fields & BelongsTo FKs present in $explicitInputKeys.
                    $attributesToWrite = [];
                    foreach ($normalizedFields as $fieldKey => $fieldValue) {
                        if ($mode === 'update' && ! in_array($fieldKey, $explicitInputKeys, true)) {
                            continue;
                        }

                        $attributesToWrite[$fieldKey] = $fieldValue;
                    }

                    foreach ($belongsToForeignKeys as $fkColumn => $fkValue) {
                        $attributesToWrite[$fkColumn] = $fkValue;
                    }

                    $provenanceColumn = $target->getProvenanceColumn();
                    if ($provenanceColumn !== null && $provenanceColumn !== '') {
                        $attributesToWrite[$provenanceColumn] = [
                            'fields' => $provenance,
                            'source_scan_ids' => $sourceScanIds,
                            'target_key' => $target->key(),
                            'chain_of_custody_hash' => $custodyHash,
                        ];
                    }

                    $previousAttributes = [];
                    if ($mode === 'update') {
                        $diff = [];
                        foreach ($attributesToWrite as $column => $newValue) {
                            $oldValue = $model->getAttribute($column);
                            $previousAttributes[$column] = $oldValue;

                            if ($column !== $provenanceColumn && ! $this->valuesAreEqual($oldValue, $newValue)) {
                                $diff[$column] = [
                                    'before' => $oldValue,
                                    'after' => $newValue,
                                ];
                            }
                        }
                    }

                    $model->forceFill($attributesToWrite);
                    $model->save();

                    $this->persistPostSaveRelations(
                        $target,
                        $model,
                        $validation->resolvedRelations,
                        $mode,
                        $explicitInputKeys,
                        $user,
                    );

                    $modelType = $model::class;
                    $modelId = is_scalar($model->getKey()) ? (string) $model->getKey() : '';
                    $summary = $this->extractSummary($target, $normalizedFields, $model);

                    $pendingUndoData = [
                        'targetKey' => $target->key(),
                        'modelClass' => $modelType,
                        'modelId' => $modelId,
                        'mode' => $mode,
                        'previousAttributes' => $previousAttributes,
                        'actorId' => $actorId,
                    ];
                }

                $commitResult = new TargetCommitResult(
                    status: ExtractionStatus::Committed,
                    modelType: $modelType,
                    modelId: $modelId,
                    modelSummary: $summary,
                    diff: $diff,
                    undoToken: null,
                    undoExpiresAt: null,
                    extractionId: $extractionId,
                    chainOfCustodyHash: $custodyHash,
                );

                $committedEvent = new OcrRecordCommitted(
                    targetKey: $target->key(),
                    modelType: $modelType,
                    modelId: $modelId,
                    mode: $mode,
                    scanId: $scanId,
                    extractionId: $extractionId,
                    userId: $actorId,
                );

                $issueUndoToken = function () use ($pendingUndoData, $commitState): void {
                    if ($pendingUndoData === null) {
                        return;
                    }

                    $commitState->issuedUndo = $this->undoTokenStore->issue(
                        targetKey: $pendingUndoData['targetKey'],
                        modelClass: $pendingUndoData['modelClass'],
                        modelId: $pendingUndoData['modelId'],
                        mode: $pendingUndoData['mode'],
                        previousAttributes: $pendingUndoData['previousAttributes'],
                        actorId: $pendingUndoData['actorId'],
                    );
                };

                // Nested savepoints defer afterCommit() until the outer transaction ends,
                // so issue eagerly here and revoke in the catch block if the savepoint fails.
                if ($isNested) {
                    $issueUndoToken();
                }

                $afterCommitIssue = $isNested ? null : $issueUndoToken;
                $dbConnection->afterCommit(function () use (
                    $afterCommitIssue,
                    $committedEvent,
                    $idempotencyCacheKey,
                    $commitResult,
                ): void {
                    if ($afterCommitIssue !== null) {
                        $afterCommitIssue();
                    }

                    event($committedEvent);

                    if ($idempotencyCacheKey !== null) {
                        $this->storeIdempotencyResult($idempotencyCacheKey, $commitResult);
                    }
                });

                return $commitResult;
            });
        } catch (\Throwable $e) {
            $issuedUndo = $commitState->issuedUndo;
            if ($isNested && $issuedUndo !== null) {
                try {
                    $this->undoTokenStore->consume($issuedUndo['token'], $actorId);
                } catch (\Throwable) {
                    // Best-effort cleanup; never mask the original savepoint exception.
                }
                $commitState->issuedUndo = null;
            }

            throw $e;
        }

        if ($commitState->shouldDispatchPendingApproval) {
            event(new OcrRecordPendingApproval(
                targetKey: $target->key(),
                extractionId: $extractionId ?? '',
                scanId: $scanId,
                userId: $actorId,
            ));
        }

        if ($result->status !== ExtractionStatus::Committed && $idempotencyCacheKey !== null) {
            $this->storeIdempotencyResult($idempotencyCacheKey, $result);
        }

        $issuedUndo = $commitState->issuedUndo;
        if ($result->status === ExtractionStatus::Committed && $issuedUndo !== null) {
            return new TargetCommitResult(
                status: $result->status,
                modelType: $result->modelType,
                modelId: $result->modelId,
                modelSummary: $result->modelSummary,
                diff: $result->diff,
                undoToken: $issuedUndo['token'],
                undoExpiresAt: $issuedUndo['expires_at'],
                extractionId: $result->extractionId,
                chainOfCustodyHash: $result->chainOfCustodyHash,
            );
        }

        return $result;
    }

    /**
     * Roll back a default-persister commit using its single-use opaque undo token.
     */
    public function rollbackUndoToken(#[SensitiveParameter] string $undoToken, ?Authenticatable $user = null): bool
    {
        $actorId = $user !== null ? (string) $user->getAuthIdentifier() : null;

        $outcome = $this->undoTokenStore->consumeIf(
            $undoToken,
            $actorId,
            static function (array $entry): bool {
                $modelClass = $entry['modelClass'];
                if (! is_subclass_of($modelClass, Model::class)) {
                    throw new OcrException(
                        message: 'The undo target model class is no longer valid.',
                        errorCode: 'undo_failed',
                        httpStatus: 422,
                    );
                }

                $connectionName = (new $modelClass)->getConnectionName();
                $dbConnection = ($connectionName !== null && $connectionName !== '')
                    ? DB::connection($connectionName)
                    : DB::connection();

                return (bool) $dbConnection->transaction(static function () use ($entry, $modelClass): bool {
                    $model = $modelClass::query()->find($entry['modelKey']);

                    if (! $model instanceof Model) {
                        return false;
                    }

                    if ($entry['mode'] === 'create') {
                        return (bool) $model->delete();
                    }

                    $model->forceFill($entry['previousAttributes']);

                    return $model->save();
                });
            },
        );

        if ($outcome['committed']) {
            $entry = $outcome['entry'];
            event(new OcrCommitUndone(
                targetKey: $entry['targetKey'],
                modelType: $entry['modelClass'],
                modelId: $entry['modelKey'],
                mode: $entry['mode'],
                userId: $actorId,
            ));
        }

        return $outcome['committed'];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractNormalizedFields(OcrTarget $target, TargetValidationResult $validation): array
    {
        $fields = [];

        foreach ($target->allowedFieldKeys() as $key) {
            if (array_key_exists($key, $validation->parsedValues)) {
                $fields[$key] = $validation->parsedValues[$key]->normalized;
            }
        }

        return $fields;
    }

    /**
     * Extract resolved belongsTo foreign key values without persisting new records,
     * for read-only checks such as duplicate detection.
     *
     * @param  array<string, mixed>  $resolvedRelations
     * @param  list<string>  $explicitInputKeys
     * @return array<string, int|string|null>
     */
    private function extractBelongsToForeignKeys(
        OcrTarget $target,
        array $resolvedRelations,
        ?Model $existingModel,
        array $explicitInputKeys = [],
    ): array {
        $foreignKeys = [];
        $modelForIntrospection = $existingModel;
        $modelClass = $target->getModelClass();

        foreach ($target->getRelations() as $relationKey => $relation) {
            if ($relation->kind() !== OcrRelation::KIND_BELONGS_TO) {
                continue;
            }

            if ($modelForIntrospection === null && $modelClass !== null && is_subclass_of($modelClass, Model::class)) {
                $modelForIntrospection = new $modelClass;
            }

            $fkName = $this->resolveBelongsToForeignKeyName($relationKey, $modelForIntrospection);

            if ($existingModel !== null && ! in_array($relationKey, $explicitInputKeys, true)) {
                $existingFk = $existingModel->getAttribute($fkName);
                $foreignKeys[$fkName] = is_int($existingFk) || is_string($existingFk) ? $existingFk : null;

                continue;
            }

            $resolved = $resolvedRelations[$relationKey] ?? null;
            if (! is_array($resolved)) {
                continue;
            }

            $mode = is_string($resolved['mode'] ?? null) ? $resolved['mode'] : 'match';
            if ($mode === 'create') {
                continue;
            }

            if ($mode === 'clear') {
                $foreignKeys[$fkName] = null;
            } else {
                $selectedId = $resolved['selected_id'] ?? null;
                $foreignKeys[$fkName] = is_int($selectedId) || is_string($selectedId) ? $selectedId : null;
            }
        }

        return $foreignKeys;
    }

    private function resolveBelongsToForeignKeyName(string $relationKey, ?Model $model): string
    {
        if ($model !== null && method_exists($model, $relationKey)) {
            $eloquentRelation = $model->{$relationKey}();
            if ($eloquentRelation instanceof BelongsTo) {
                return $eloquentRelation->getForeignKeyName();
            }
        }

        return $relationKey.'_id';
    }

    /**
     * Resolve belongsTo foreign keys, creating new related records when allowCreate is enabled.
     *
     * @param  array<string, mixed>  $resolvedRelations
     * @param  list<string>  $explicitInputKeys
     * @return array<string, int|string|null>
     */
    private function resolveBelongsToForeignKeys(
        OcrTarget $target,
        Model $model,
        array $resolvedRelations,
        string $mode,
        array $explicitInputKeys,
        ?Authenticatable $user,
    ): array {
        $foreignKeys = [];

        foreach ($target->getRelations() as $relationKey => $relation) {
            if ($relation->kind() !== OcrRelation::KIND_BELONGS_TO) {
                continue;
            }

            if ($mode === 'update' && ! in_array($relationKey, $explicitInputKeys, true)) {
                continue;
            }

            $resolved = $resolvedRelations[$relationKey] ?? null;
            if (! is_array($resolved)) {
                continue;
            }

            $fkName = $this->resolveBelongsToForeignKeyName($relationKey, $model);

            $relationMode = is_string($resolved['mode'] ?? null) ? $resolved['mode'] : 'match';

            if ($relationMode === 'create' && $relation->allowsCreate() && is_array($resolved['create_payload'] ?? null)) {
                $relatedClass = $relation->getModelClass();
                if ($relatedClass !== null && is_subclass_of($relatedClass, Model::class)) {
                    $this->assertCanCreateRelated($relatedClass, $user, $relationKey);
                    $related = new $relatedClass;
                    $related->forceFill($this->stringKeyed($resolved['create_payload']));
                    $related->save();
                    $relatedKey = $related->getKey();
                    $foreignKeys[$fkName] = is_int($relatedKey) || is_string($relatedKey) ? $relatedKey : null;
                }
            } elseif ($relationMode === 'clear') {
                $foreignKeys[$fkName] = null;
            } else {
                $selectedId = $resolved['selected_id'] ?? null;
                $foreignKeys[$fkName] = is_int($selectedId) || is_string($selectedId) ? $selectedId : null;
            }
        }

        return $foreignKeys;
    }

    /**
     * @param  array<string, mixed>  $resolvedRelations
     * @param  list<string>  $explicitInputKeys
     */
    private function persistPostSaveRelations(
        OcrTarget $target,
        Model $model,
        array $resolvedRelations,
        string $mode,
        array $explicitInputKeys,
        ?Authenticatable $user,
    ): void {
        foreach ($target->getRelations() as $relationKey => $relation) {
            if ($relation->kind() === OcrRelation::KIND_BELONGS_TO) {
                continue;
            }

            if ($mode === 'update' && ! in_array($relationKey, $explicitInputKeys, true)) {
                continue;
            }

            if (! method_exists($model, $relationKey)) {
                continue;
            }

            $resolved = $resolvedRelations[$relationKey] ?? null;
            if (! is_array($resolved)) {
                continue;
            }

            $eloquentRelation = $model->{$relationKey}();

            if ($relation->kind() === OcrRelation::KIND_HAS_ONE && $eloquentRelation instanceof HasOne) {
                $data = $resolved['data'] ?? null;
                $existing = $eloquentRelation->first();

                if (is_array($data)) {
                    $safeData = $this->stringKeyed($data);
                    if ($existing instanceof Model) {
                        $existing->forceFill($safeData)->save();
                    } else {
                        $child = $eloquentRelation->make();
                        $child->forceFill($safeData);
                        $eloquentRelation->save($child);
                    }
                } elseif ($existing instanceof Model && $mode === 'update') {
                    $existing->delete();
                }
            } elseif ($relation->kind() === OcrRelation::KIND_HAS_MANY && $eloquentRelation instanceof HasMany) {
                if ($mode === 'update') {
                    $eloquentRelation->delete();
                }

                $items = is_array($resolved['items'] ?? null) ? $resolved['items'] : [];
                foreach ($items as $item) {
                    if (is_array($item)) {
                        $child = $eloquentRelation->make();
                        $child->forceFill($this->stringKeyed($item));
                        $eloquentRelation->save($child);
                    }
                }
            } elseif ($relation->kind() === OcrRelation::KIND_BELONGS_TO_MANY && $eloquentRelation instanceof BelongsToMany) {
                $ids = [];
                if (is_array($resolved['selected_ids'] ?? null)) {
                    foreach ($resolved['selected_ids'] as $id) {
                        if (is_int($id) || is_string($id)) {
                            $ids[] = $id;
                        }
                    }
                }

                if ($relation->allowsCreate() && is_array($resolved['create_payloads'] ?? null) && $resolved['create_payloads'] !== []) {
                    $relatedClass = $relation->getModelClass();
                    if ($relatedClass !== null && is_subclass_of($relatedClass, Model::class)) {
                        $this->assertCanCreateRelated($relatedClass, $user, $relationKey);
                        foreach ($resolved['create_payloads'] as $payload) {
                            if (is_array($payload)) {
                                $created = new $relatedClass;
                                $created->forceFill($this->stringKeyed($payload));
                                $created->save();
                                $createdKey = $created->getKey();
                                if (is_int($createdKey) || is_string($createdKey)) {
                                    $ids[] = $createdKey;
                                }
                            }
                        }
                    }
                }

                $eloquentRelation->sync(array_values(array_unique($ids, SORT_REGULAR)));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $normalizedFields
     */
    private function extractSummary(OcrTarget $target, array $normalizedFields, ?Model $model): ?string
    {
        $summaryColumn = $target->getSummaryColumn();

        if ($summaryColumn === null || $summaryColumn === '') {
            return null;
        }

        if (array_key_exists($summaryColumn, $normalizedFields) && is_scalar($normalizedFields[$summaryColumn])) {
            return (string) $normalizedFields[$summaryColumn];
        }

        if ($model !== null) {
            $attr = $model->getAttribute($summaryColumn);
            if (is_scalar($attr)) {
                return (string) $attr;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $normalizedFields
     * @param  list<string>  $sourceScanIds
     */
    private function computeChainOfCustodyHash(
        string $targetKey,
        array $normalizedFields,
        array $sourceScanIds,
        ?string $actorId,
    ): string {
        ksort($normalizedFields);

        $payload = [
            'schema_version' => 1,
            'target_key' => $targetKey,
            'source_scan_ids' => $sourceScanIds,
            'actor_id' => $actorId,
            'fields' => $normalizedFields,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function valuesAreEqual(mixed $before, mixed $after): bool
    {
        if ($before instanceof \DateTimeInterface) {
            $before = $before->format('Y-m-d');
        }

        if ($after instanceof \DateTimeInterface) {
            $after = $after->format('Y-m-d');
        }

        return $before === $after;
    }

    /**
     * @param  array<string, mixed>  $extraPayload
     * @param  array<string, mixed>  $context
     */
    private function makeStructuredException(
        string $message,
        string $errorCode,
        int $httpStatus,
        array $extraPayload,
        array $context,
    ): OcrException {
        return new class($message, $errorCode, $httpStatus, $extraPayload, $context) extends OcrException
        {
            /**
             * @param  array<string, mixed>  $extraPayload
             * @param  array<string, mixed>  $context
             */
            public function __construct(
                string $message,
                string $errorCode,
                int $httpStatus,
                public readonly array $extraPayload,
                array $context,
            ) {
                parent::__construct($message, $errorCode, $httpStatus, $context);
            }

            /**
             * @return array<string, mixed>
             */
            public function toArray(): array
            {
                return [
                    'code' => $this->errorCode,
                    'message' => $this->getMessage(),
                    ...$this->extraPayload,
                ];
            }
        };
    }

    /**
     * @param  array{model_type: string, model_id: string, summary: ?string, matched_on: string}  $duplicate
     */
    private function canViewDuplicate(OcrTarget $target, array $duplicate, ?Authenticatable $user): bool
    {
        $duplicateClass = $duplicate['model_type'];
        if (! is_subclass_of($duplicateClass, Model::class)) {
            return false;
        }

        $duplicateModel = $duplicateClass::query()->find($duplicate['model_id']);
        if (! $duplicateModel instanceof Model) {
            return false;
        }

        return $target->isAuthorized($user, $duplicateModel, 'view');
    }

    /**
     * Enforce Gate/Policy 'create' check when allowCreate inserts a related model.
     *
     * @param  class-string<Model>  $relatedClass
     */
    private function assertCanCreateRelated(string $relatedClass, ?Authenticatable $user, string $relationKey): void
    {
        $container = Container::getInstance();
        if (! $container->bound(GateContract::class)) {
            return;
        }

        /** @var GateContract $gate */
        $gate = $container->make(GateContract::class);

        if ($gate->getPolicyFor($relatedClass) === null) {
            return;
        }

        if (! $gate->forUser($user)->allows('create', $relatedClass)) {
            throw new OcrException(
                message: "You are not authorized to create related records for '{$relationKey}'.",
                errorCode: 'forbidden',
                httpStatus: 403,
                context: ['relation' => $relationKey],
            );
        }
    }

    private function resolveConnectionName(OcrTarget $target, ?Model $existingModel): ?string
    {
        if ($existingModel !== null) {
            return $existingModel->getConnectionName();
        }

        $modelClass = $target->getModelClass();
        if ($modelClass !== null && is_subclass_of($modelClass, Model::class)) {
            return (new $modelClass)->getConnectionName();
        }

        return null;
    }

    private function resolveIdempotencyCacheKey(
        OcrTarget $target,
        ?string $actorId,
        ?Model $existingModel,
        string $idempotencyKey,
    ): string {
        $configured = config('ocr.workspace.cache_prefix', 'anagnosis');
        $prefix = is_string($configured) && $configured !== '' ? $configured : 'anagnosis';
        $actorScope = $actorId !== null ? hash('sha256', $actorId) : 'anonymous';
        $existingScope = $existingModel !== null && is_scalar($existingModel->getKey())
            ? hash('sha256', $existingModel::class.':'.$existingModel->getKey())
            : 'create';

        return $prefix.':idempotency:'.hash('sha256', $target->key().'|'.$actorScope.'|'.$existingScope.'|'.$idempotencyKey);
    }

    private function storeIdempotencyResult(string $cacheKey, TargetCommitResult $result): void
    {
        $payload = $result->toArray();
        // Never persist raw single-use undo tokens inside idempotency cache entries.
        $payload['undo_token'] = null;
        $payload['undo_expires_at'] = null;

        $this->cache()->put($cacheKey, $payload, self::IDEMPOTENCY_TTL_SECONDS);
    }

    /**
     * @param  array<string, mixed>  $cached
     */
    private function hydrateIdempotencyResult(array $cached): ?TargetCommitResult
    {
        $statusRaw = $cached['status'] ?? null;
        $status = is_string($statusRaw) ? ExtractionStatus::tryFrom($statusRaw) : null;
        if ($status === null) {
            return null;
        }

        /** @var array<string, array{before: mixed, after: mixed}>|null $diff */
        $diff = is_array($cached['diff'] ?? null) ? $cached['diff'] : null;

        return new TargetCommitResult(
            status: $status,
            modelType: is_string($cached['model_type'] ?? null) ? $cached['model_type'] : '',
            modelId: is_string($cached['model_id'] ?? null) ? $cached['model_id'] : '',
            modelSummary: is_string($cached['model_summary'] ?? null) ? $cached['model_summary'] : null,
            diff: $diff,
            undoToken: null,
            undoExpiresAt: null,
            extractionId: is_string($cached['extraction_id'] ?? null) ? $cached['extraction_id'] : null,
            chainOfCustodyHash: is_string($cached['chain_of_custody_hash'] ?? null) ? $cached['chain_of_custody_hash'] : null,
        );
    }

    /**
     * @param  Closure(): mixed  $callback
     */
    private function runIdempotencyLocked(string $cacheKey, Closure $callback): mixed
    {
        $cache = $this->cache();
        $lockProvider = null;

        if ($cache instanceof LockProvider) {
            $lockProvider = $cache;
        } elseif (method_exists($cache, 'getStore')) {
            $store = $cache->getStore();
            if ($store instanceof LockProvider) {
                $lockProvider = $store;
            }
        }

        if ($lockProvider === null) {
            return $callback();
        }

        try {
            return $lockProvider->lock($cacheKey.':lock', 10)->block(5, $callback);
        } catch (LockTimeoutException $e) {
            throw new OcrException(
                message: 'A commit with this idempotency key is already in progress.',
                errorCode: 'idempotency_conflict',
                httpStatus: 409,
                previous: $e,
            );
        }
    }

    private function cache(): CacheRepository
    {
        $store = config('ocr.workspace.cache_store');

        return is_string($store) && $store !== ''
            ? Cache::store($store)
            : Cache::store();
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyed(array $input): array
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
