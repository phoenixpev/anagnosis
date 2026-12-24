<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Models\OcrSavedPrompt;

/**
 * User-scoped CRUD actions for reusable AI prompts (fail-closed without auth identity).
 */
final class SavedPromptCrudActions
{
    /**
     * @return Collection<int, OcrSavedPrompt>
     */
    public function index(?Authenticatable $user): Collection
    {
        $userId = $this->requireUserId($user);

        return OcrSavedPrompt::query()
            ->where('user_id', $userId)
            ->orderBy('label')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function store(array $attributes, ?Authenticatable $user): OcrSavedPrompt
    {
        $userId = $this->requireUserId($user);
        $label = is_string($attributes['label'] ?? null) ? trim($attributes['label']) : '';
        $promptText = is_string($attributes['prompt'] ?? null) ? trim($attributes['prompt']) : '';
        $scopeValue = is_string($attributes['default_scope'] ?? null)
            ? $attributes['default_scope']
            : ContextScope::TextOnly->value;
        $scope = ContextScope::tryFrom($scopeValue) ?? ContextScope::TextOnly;

        $model = new OcrSavedPrompt([
            'user_id' => $userId,
            'label' => $label,
            'prompt' => $promptText,
            'default_scope' => $scope,
        ]);
        $model->save();

        return $model;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(string $promptId, array $attributes, ?Authenticatable $user): OcrSavedPrompt
    {
        $model = $this->findOwned($promptId, $user);

        if (array_key_exists('label', $attributes) && is_string($attributes['label']) && trim($attributes['label']) !== '') {
            $model->label = trim($attributes['label']);
        }

        if (array_key_exists('prompt', $attributes) && is_string($attributes['prompt']) && trim($attributes['prompt']) !== '') {
            $model->prompt = trim($attributes['prompt']);
        }

        if (array_key_exists('default_scope', $attributes) && is_string($attributes['default_scope'])) {
            $scope = ContextScope::tryFrom($attributes['default_scope']);
            if ($scope !== null) {
                $model->default_scope = $scope;
            }
        }

        $model->save();

        return $model;
    }

    public function destroy(string $promptId, ?Authenticatable $user): void
    {
        $model = $this->findOwned($promptId, $user);
        $model->delete();
    }

    private function findOwned(string $promptId, ?Authenticatable $user): OcrSavedPrompt
    {
        $userId = $this->requireUserId($user);

        if (! Str::isUuid($promptId)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.prompt_not_found'),
                errorCode: 'prompt_not_found',
                httpStatus: 404,
            );
        }

        $model = OcrSavedPrompt::query()
            ->where('user_id', $userId)
            ->where('id', $promptId)
            ->first();

        if (! $model instanceof OcrSavedPrompt) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.prompt_not_found'),
                errorCode: 'prompt_not_found',
                httpStatus: 404,
            );
        }

        return $model;
    }

    private function requireUserId(?Authenticatable $user): string|int
    {
        $id = $user?->getAuthIdentifier();
        if (! is_string($id) && ! is_int($id)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        if (is_string($id) && trim($id) === '') {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        return $id;
    }
}
