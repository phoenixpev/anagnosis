<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Data\TargetCommitResult;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Phoenixpev\Anagnosis\Targets\TargetPersister;

/**
 * Executes a transactional OcrTarget create or update commit with audit logging and undo token issuance.
 */
final class CommitTargetAction
{
    public function __construct(
        private readonly OcrTargetRegistry $targetRegistry,
        private readonly TargetPersister $persister,
        private readonly AuditLoggerContract $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $options
     */
    public function execute(
        string $targetKey,
        array $values,
        array $options = [],
        ?Authenticatable $user = null,
        int|string|null $existingModelId = null,
        ?string $ipAddress = null,
    ): TargetCommitResult {
        $target = $this->targetRegistry->getOrFail($targetKey);
        $existingModel = $this->resolveExistingModel($target, $existingModelId, $user);

        $commitOptions = [
            ...$options,
            'user' => $user,
            'existing_model' => $existingModel,
        ];

        $result = $this->persister->commit($target, $values, $commitOptions);

        $userId = $user?->getAuthIdentifier();
        $owner = $user instanceof Model ? $user : null;

        $this->auditLogger->log(
            action: AuditAction::Commit,
            locality: DataLocality::LocalServer,
            userId: is_string($userId) || is_int($userId) ? (string) $userId : null,
            owner: $owner,
            ipAddress: $ipAddress,
            metadata: [
                'target_key' => $targetKey,
                'status' => $result->status->value,
                'mode' => $existingModel !== null ? 'update' : 'create',
                'model_type' => $result->modelType,
                'model_id' => $result->modelId,
                'scan_id' => is_string($options['scan_id'] ?? null) ? $options['scan_id'] : null,
            ],
        );

        return $result;
    }

    private function resolveExistingModel(OcrTarget $target, int|string|null $modelId, ?Authenticatable $user): ?Model
    {
        $modelClass = $target->getModelClass();
        if ($modelId === null || $modelId === '' || $modelClass === null) {
            return null;
        }

        $model = $modelClass::query()->find($modelId);

        // Return identical 404 for missing and unauthorized records to prevent ID enumeration.
        if (! $model instanceof Model || ! $target->isAuthorized($user, $model, 'update')) {
            throw new OcrException(
                message: 'The target record could not be found.',
                errorCode: 'model_not_found',
                httpStatus: 404,
            );
        }

        return $model;
    }
}
