<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Events\OcrTemplateSaved;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Templates\PatternLearner;

/**
 * Owner-scoped zero-AI template correction learner wrapping `PatternLearner`.
 */
final class LearnTemplateCorrectionsAction
{
    public function __construct(
        private readonly TemplateStore $templateStore,
        private readonly PatternLearner $patternLearner = new PatternLearner,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $corrections
     * @return array{
     *     template_id: ?string,
     *     template_slug: string,
     *     applied: bool,
     *     version: int,
     *     suggestions: list<array{
     *         zone_id: string,
     *         field_key: string,
     *         changes: array{
     *             bbox?: array{x: float, y: float, w: float, h: float},
     *             anchor_text?: string,
     *             pattern?: string,
     *             strategy?: string,
     *             transforms?: list<array<string, mixed>>
     *         },
     *         reasons: list<string>,
     *         sample_count: int,
     *         confidence: float
     *     }>,
     *     template: ?array<string, mixed>
     * }
     */
    public function execute(
        string $idOrSlug,
        array $corrections,
        bool $apply = false,
        bool $incrementVersion = true,
        ?Authenticatable $user = null,
    ): array {
        $owner = $this->resolveOwner($user);
        if ($user !== null && $owner === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $template = $this->templateStore->find($idOrSlug, $owner);
        if ($template === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.template_not_found'),
                errorCode: 'template_not_found',
                httpStatus: 404,
            );
        }

        if ($apply && ! $this->canMutateTemplate($template, $user, $owner)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $normalized = $this->normalizeCorrections($corrections);
        $suggestions = $this->patternLearner->suggestUpdates($template, $normalized);

        $saved = $template;
        $applied = false;

        if ($apply && $suggestions !== []) {
            $updated = $this->patternLearner->applySuggestions($template, $suggestions, $incrementVersion);
            if ($updated->definition !== $template->definition || $updated->version !== $template->version) {
                $saved = $this->templateStore->save($updated, $owner);
                $applied = true;
                OcrTemplateSaved::dispatch($saved, false, $this->resolveUserId($user));
            }
        }

        return [
            'template_id' => $saved->id ?? $template->id,
            'template_slug' => $saved->slug,
            'applied' => $applied,
            'version' => $saved->version,
            'suggestions' => $suggestions,
            'template' => $applied ? $saved->toArray() : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $corrections
     * @return list<array{
     *     field_key: string,
     *     corrected_value: string,
     *     original_value?: ?string,
     *     original_bbox?: array{x: float, y: float, w: float, h: float}|BoundingBox|null,
     *     corrected_bbox?: array{x: float, y: float, w: float, h: float}|BoundingBox|null,
     *     page?: int,
     *     anchor_text?: ?string,
     *     zone_id?: ?string,
     *     context_text?: ?string
     * }>
     */
    private function normalizeCorrections(array $corrections): array
    {
        $normalized = [];

        foreach ($corrections as $entry) {
            $fieldKey = is_string($entry['field_key'] ?? null) ? trim($entry['field_key']) : '';
            $correctedValue = is_string($entry['corrected_value'] ?? null) ? $entry['corrected_value'] : null;

            if ($fieldKey === '' || $correctedValue === null) {
                continue;
            }

            /** @var array{
             *     field_key: string,
             *     corrected_value: string,
             *     original_value?: ?string,
             *     original_bbox?: array{x: float, y: float, w: float, h: float}|BoundingBox|null,
             *     corrected_bbox?: array{x: float, y: float, w: float, h: float}|BoundingBox|null,
             *     page?: int,
             *     anchor_text?: ?string,
             *     zone_id?: ?string,
             *     context_text?: ?string
             * } $item
             */
            $item = [
                'field_key' => $fieldKey,
                'corrected_value' => $correctedValue,
            ];

            if (is_string($entry['original_value'] ?? null)) {
                $item['original_value'] = $entry['original_value'];
            }

            $originalBbox = $this->normalizeBbox($entry['original_bbox'] ?? null);
            if ($originalBbox !== null) {
                $item['original_bbox'] = $originalBbox;
            }

            $correctedBbox = $this->normalizeBbox($entry['corrected_bbox'] ?? null);
            if ($correctedBbox !== null) {
                $item['corrected_bbox'] = $correctedBbox;
            }

            if (is_int($entry['page'] ?? null) && $entry['page'] > 0) {
                $item['page'] = $entry['page'];
            }

            if (is_string($entry['anchor_text'] ?? null)) {
                $item['anchor_text'] = $entry['anchor_text'];
            }

            if (is_string($entry['zone_id'] ?? null) && trim($entry['zone_id']) !== '') {
                $item['zone_id'] = trim($entry['zone_id']);
            }

            if (is_string($entry['context_text'] ?? null)) {
                $item['context_text'] = $entry['context_text'];
            }

            $normalized[] = $item;
        }

        return $normalized;
    }

    /**
     * @return array{x: float, y: float, w: float, h: float}|BoundingBox|null
     */
    private function normalizeBbox(mixed $raw): array|BoundingBox|null
    {
        if ($raw instanceof BoundingBox) {
            return $raw;
        }

        if (! is_array($raw)) {
            return null;
        }

        foreach (['x', 'y', 'w', 'h'] as $coord) {
            if (! isset($raw[$coord]) || (! is_int($raw[$coord]) && ! is_float($raw[$coord]) && ! is_numeric($raw[$coord]))) {
                return null;
            }
        }

        return [
            'x' => (float) $raw['x'],
            'y' => (float) $raw['y'],
            'w' => (float) $raw['w'],
            'h' => (float) $raw['h'],
        ];
    }

    private function canMutateTemplate(OcrTemplateData $template, ?Authenticatable $user, ?Model $owner): bool
    {
        if ($owner === null) {
            return $user === null && $template->ownerScopeKey === 'global';
        }

        $key = $owner->getKey();
        if (! is_string($key) && ! is_int($key)) {
            return false;
        }

        return hash_equals($owner->getMorphClass().':'.$key, $template->ownerScopeKey);
    }

    private function resolveOwner(?Authenticatable $user): ?Model
    {
        if ($user === null) {
            return null;
        }

        $resolver = config('ocr.templates.owner_resolver');
        if ((bool) config('ocr.templates.multi_tenant', false) && is_callable($resolver)) {
            $resolved = $resolver($user);

            return $resolved instanceof Model ? $resolved : null;
        }

        return $user instanceof Model ? $user : null;
    }

    private function resolveUserId(?Authenticatable $user): ?string
    {
        $id = $user?->getAuthIdentifier();

        return is_string($id) || is_int($id) ? (string) $id : null;
    }
}
