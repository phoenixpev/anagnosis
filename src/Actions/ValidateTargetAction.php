<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Data\TargetValidationResult;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Phoenixpev\Anagnosis\Targets\TargetValidator;

/**
 * Performs Precognition-compatible 2-phase parse -> validate dry-run against an OcrTarget.
 */
final class ValidateTargetAction
{
    public function __construct(
        private readonly OcrTargetRegistry $targetRegistry,
        private readonly TargetValidator $validator,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $context
     * @param  list<string>|null  $onlyFields
     */
    public function execute(
        string $targetKey,
        array $values,
        array $context = [],
        ?array $onlyFields = null,
        ?Authenticatable $user = null,
        int|string|null $existingModelId = null,
    ): TargetValidationResult {
        $target = $this->targetRegistry->getOrFail($targetKey);
        $existingModel = $this->resolveExistingModel($target, $existingModelId, $user);

        return $this->validator->validate(
            target: $target,
            inputValues: $values,
            context: $context,
            onlyFields: $onlyFields,
            user: $user,
            existingModel: $existingModel,
            dispatchEvents: false,
        );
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
