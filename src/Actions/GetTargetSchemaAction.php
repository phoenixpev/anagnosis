<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry as FieldTypeRegistryContract;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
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
            // No model instance exists at schema-fetch time; per-record 'update' is enforced on validate/commit.
            'can_update' => $canCreate,
        ];
    }
}
