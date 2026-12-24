<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry as FieldTypeRegistryContract;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;

/**
 * Returns an allowlisted OcrTarget JSON schema descriptor gated by target authorization.
 */
final class GetTargetSchemaAction
{
    public function __construct(
        private readonly OcrTargetRegistry $targetRegistry,
        private readonly FieldTypeRegistryContract $fieldTypes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(string $targetKey, ?Authenticatable $user = null): array
    {
        $target = $this->targetRegistry->getOrFail($targetKey);
        $canCreate = $target->isAuthorized($user, null, 'create');

        if (! $canCreate && ! $target->isAuthorized($user, null, 'viewAny')) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $schema = $target->toSchemaArray($this->fieldTypes);

        return [
            ...$schema,
            'can_create' => $canCreate,
            'can_update' => $this->canUpdate($target, $user),
        ];
    }

    private function canUpdate(OcrTarget $target, ?Authenticatable $user): bool
    {
        $customAbility = $target->authorizeAbility();

        if (! $target->hasCustomAuthorizeHandler() || $customAbility !== null) {
            $modelClass = $target->getModelClass();
            $container = Container::getInstance();

            if ($modelClass !== null && $container->bound(GateContract::class)) {
                /** @var GateContract $gate */
                $gate = $container->make(GateContract::class);
                $policy = $gate->getPolicyFor($modelClass);
                $policyMethod = Str::camel($customAbility ?? 'update');

                if (is_object($policy) && method_exists($policy, $policyMethod)) {
                    $method = new \ReflectionMethod($policy, $policyMethod);
                    if ($method->getNumberOfRequiredParameters() >= 2) {
                        // Instance-level policy requires a model record; never invoke policy(Model::class).
                        return false;
                    }
                }
            }
        }

        return $target->isAuthorized($user, null, 'update');
    }
}
