<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Data\TargetValidationResult;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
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
        $existingModel = $this->resolveExistingModel($target->getModelClass(), $existingModelId);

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

    /**
     * @param  class-string<Model>|null  $modelClass
     */
    private function resolveExistingModel(?string $modelClass, int|string|null $modelId): ?Model
    {
        if ($modelId === null || $modelId === '' || $modelClass === null) {
            return null;
        }

        $model = $modelClass::query()->find($modelId);

        if (! $model instanceof Model) {
            throw new OcrException(
                message: 'The target record could not be found.',
                errorCode: 'model_not_found',
                httpStatus: 404,
            );
        }

        return $model;
    }
}
