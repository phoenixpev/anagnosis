<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Enums\ExtractionStatus;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\OptimisticLockConflictException;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Owner-scoped extraction review queue actions with atomic optimistic locking
 * (`version_lock` -> HTTP 409 optimistic_lock_conflict) and soft-lock heartbeats.
 */
final class ExtractionCrudActions
{
    private const int LOCK_TTL_SECONDS = 300;

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, OcrExtraction>
     */
    public function index(?Authenticatable $user = null, array $filters = []): Collection
    {
        $owner = $this->requireOwner($user);
        $query = $this->scopedQuery($owner);

        if (is_string($filters['status'] ?? null) && ExtractionStatus::tryFrom($filters['status']) !== null) {
            $query->where('status', $filters['status']);
        }

        if (is_string($filters['batch_id'] ?? null) && Str::isUuid($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }

        return $query->orderBy('created_at')->orderBy('id')->get();
    }

    public function show(string $extractionId, ?Authenticatable $user = null): OcrExtraction
    {
        return $this->findOwned($extractionId, $user);
    }

    /**
     * Update mapped payload/status atomically enforcing `version_lock` (HTTP 409 on conflict).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(string $extractionId, array $attributes, ?Authenticatable $user = null): OcrExtraction
    {
        $extraction = $this->findOwned($extractionId, $user);
        $rawVersion = $attributes['version_lock'] ?? null;
        $expectedVersion = is_int($rawVersion)
            ? $rawVersion
            : (is_string($rawVersion) && ctype_digit($rawVersion) ? (int) $rawVersion : null);

        if ($expectedVersion === null || $expectedVersion < 1) {
            throw new OptimisticLockConflictException(
                message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                lockedBy: $extraction->locked_by_user_id !== null ? (string) $extraction->locked_by_user_id : null,
                expectedVersion: null,
                currentVersion: $extraction->version_lock,
            );
        }

        $protectedStatuses = [ExtractionStatus::PendingApproval, ExtractionStatus::Committed];
        $parsedStatus = null;
        if (array_key_exists('status', $attributes) && is_string($attributes['status'])) {
            $parsedStatus = ExtractionStatus::tryFrom($attributes['status']);
        }

        $hasPayloadEdit = array_key_exists('mapped_payload', $attributes);
        $nextStatus = $parsedStatus !== null && $parsedStatus !== $extraction->status ? $parsedStatus : null;
        $hasStatusChange = $nextStatus !== null;

        if ($extraction->status === ExtractionStatus::PendingApproval && ($hasPayloadEdit || $hasStatusChange)) {
            throw new OcrException(
                message: 'Extractions pending dual-control approval cannot be modified or transitioned directly.',
                errorCode: 'four_eyes_approval_required',
                httpStatus: 409,
                context: ['extraction_id' => $extraction->id, 'status' => $extraction->status->value],
            );
        }

        if ($extraction->status === ExtractionStatus::Committed && ($hasPayloadEdit || $hasStatusChange)) {
            throw new OcrException(
                message: 'Committed extractions cannot be modified or transitioned directly.',
                errorCode: 'invalid_extraction_state',
                httpStatus: 409,
                context: ['extraction_id' => $extraction->id, 'status' => $extraction->status->value],
            );
        }

        if ($nextStatus !== null && in_array($nextStatus, $protectedStatuses, true)) {
            throw new OcrException(
                message: "Cannot transition extraction directly to '{$nextStatus->value}' via PATCH.",
                errorCode: 'four_eyes_approval_required',
                httpStatus: 409,
                context: ['extraction_id' => $extraction->id, 'status' => $nextStatus->value],
            );
        }

        $changes = [];

        if ($hasPayloadEdit) {
            $changes['mapped_payload'] = is_array($attributes['mapped_payload'])
                ? json_encode($this->stringKeyedArray($attributes['mapped_payload']), JSON_THROW_ON_ERROR)
                : null;
        }

        if (array_key_exists('validation_errors', $attributes)) {
            $changes['validation_errors'] = is_array($attributes['validation_errors'])
                ? json_encode($attributes['validation_errors'], JSON_THROW_ON_ERROR)
                : null;
        }

        if (array_key_exists('soft_warnings', $attributes)) {
            $changes['soft_warnings'] = is_array($attributes['soft_warnings'])
                ? json_encode($attributes['soft_warnings'], JSON_THROW_ON_ERROR)
                : null;
        }

        if ($nextStatus !== null) {
            $changes['status'] = $nextStatus->value;
        }

        $changes['version_lock'] = $expectedVersion + 1;
        $changes['updated_at'] = now();

        $query = OcrExtraction::query()
            ->whereKey($extraction->id)
            ->where('version_lock', $expectedVersion);

        if ($hasPayloadEdit || $hasStatusChange) {
            $query->whereNotIn('status', [
                ExtractionStatus::PendingApproval->value,
                ExtractionStatus::Committed->value,
            ]);
        }

        $affected = $query->update($changes);

        if ($affected === 0) {
            $fresh = OcrExtraction::query()->find($extraction->id);
            if (
                ($hasPayloadEdit || $hasStatusChange)
                && $fresh instanceof OcrExtraction
                && $fresh->version_lock === $expectedVersion
                && in_array($fresh->status, $protectedStatuses, true)
            ) {
                throw new OcrException(
                    message: $fresh->status === ExtractionStatus::PendingApproval
                        ? 'Extractions pending dual-control approval cannot be modified or transitioned directly.'
                        : 'Committed extractions cannot be modified or transitioned directly.',
                    errorCode: $fresh->status === ExtractionStatus::PendingApproval
                        ? 'four_eyes_approval_required'
                        : 'invalid_extraction_state',
                    httpStatus: 409,
                    context: ['extraction_id' => $fresh->id, 'status' => $fresh->status->value],
                );
            }

            throw new OptimisticLockConflictException(
                message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                lockedBy: $fresh?->locked_by_user_id !== null ? (string) $fresh->locked_by_user_id : null,
                expectedVersion: $expectedVersion,
                currentVersion: $fresh?->version_lock,
            );
        }

        return $extraction->refresh();
    }

    /**
     * Approve an extraction (optionally checking `version_lock` and atomically persisting
     * `mapped_payload` / `target_key`) and return the next pending item.
     *
     * @param  array<string, mixed>|null  $mappedPayload
     * @return array{extraction: OcrExtraction, next_extraction_id: ?string, next_extraction: ?array<string, mixed>}
     */
    public function approveAndNext(
        string $extractionId,
        ?int $expectedVersion = null,
        ?Authenticatable $user = null,
        ?array $mappedPayload = null,
        ?string $targetKey = null,
    ): array {
        $owner = $this->requireOwner($user);
        $extraction = $this->findOwned($extractionId, $user);

        if ($extraction->status === ExtractionStatus::PendingApproval) {
            throw new OcrException(
                message: 'Extractions pending dual-control approval must be approved through the four-eyes workflow.',
                errorCode: 'four_eyes_approval_required',
                httpStatus: 409,
                context: ['extraction_id' => $extraction->id, 'status' => $extraction->status->value],
            );
        }

        $userId = $this->resolveUserId($user);
        $versionToCheck = $expectedVersion ?? $extraction->version_lock;

        $updates = [
            'status' => ExtractionStatus::Committed->value,
            'approved_by_user_id' => $userId,
            'approved_at' => now(),
            'locked_by_user_id' => null,
            'locked_at' => null,
            'version_lock' => $versionToCheck + 1,
            'updated_at' => now(),
        ];

        if ($mappedPayload !== null) {
            $updates['mapped_payload'] = json_encode($this->stringKeyedArray($mappedPayload), JSON_THROW_ON_ERROR);
        }

        if ($targetKey !== null) {
            $trimmedTargetKey = trim($targetKey);
            $updates['target_key'] = $trimmedTargetKey !== '' ? $trimmedTargetKey : null;
        }

        $affected = OcrExtraction::query()
            ->whereKey($extraction->id)
            ->where('version_lock', $versionToCheck)
            ->where('status', '!=', ExtractionStatus::PendingApproval->value)
            ->update($updates);

        if ($affected === 0) {
            $fresh = OcrExtraction::query()->find($extraction->id);
            if ($fresh instanceof OcrExtraction && $fresh->status === ExtractionStatus::PendingApproval) {
                throw new OcrException(
                    message: 'Extractions pending dual-control approval must be approved through the four-eyes workflow.',
                    errorCode: 'four_eyes_approval_required',
                    httpStatus: 409,
                    context: ['extraction_id' => $fresh->id, 'status' => $fresh->status->value],
                );
            }

            throw new OptimisticLockConflictException(
                message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                lockedBy: $fresh?->locked_by_user_id !== null ? (string) $fresh->locked_by_user_id : null,
                expectedVersion: $versionToCheck,
                currentVersion: $fresh?->version_lock,
            );
        }

        $extraction->refresh();

        $nextQuery = $this->scopedQuery($owner)
            ->whereKeyNot($extraction->id)
            ->whereIn('status', [
                ExtractionStatus::NeedsReview->value,
                ExtractionStatus::NeedsClarification->value,
                ExtractionStatus::PendingApproval->value,
                ExtractionStatus::Draft->value,
            ]);

        if ($extraction->batch_id !== null) {
            $nextQuery->where('batch_id', $extraction->batch_id);
        }

        $next = $nextQuery->orderBy('created_at')->orderBy('id')->first();

        return [
            'extraction' => $extraction,
            'next_extraction_id' => $next?->id,
            'next_extraction' => $next?->toArray(),
        ];
    }

    public function rejectOrDelete(
        string $extractionId,
        ?string $reason = null,
        ?int $expectedVersion = null,
        bool $delete = false,
        ?Authenticatable $user = null,
    ): ?OcrExtraction {
        $extraction = $this->findOwned($extractionId, $user);
        $versionToCheck = $expectedVersion ?? $extraction->version_lock;

        if ($delete) {
            $affected = OcrExtraction::query()
                ->whereKey($extraction->id)
                ->where('version_lock', $versionToCheck)
                ->delete();

            if ($affected === 0) {
                $fresh = OcrExtraction::query()->find($extraction->id);
                if (! $fresh instanceof OcrExtraction) {
                    throw new OcrException(
                        message: (string) __('anagnosis::ocr.errors.extraction_not_found'),
                        errorCode: 'extraction_not_found',
                        httpStatus: 404,
                    );
                }

                throw new OptimisticLockConflictException(
                    message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                    lockedBy: $fresh->locked_by_user_id !== null ? (string) $fresh->locked_by_user_id : null,
                    expectedVersion: $versionToCheck,
                    currentVersion: $fresh->version_lock,
                );
            }

            return null;
        }

        return DB::connection(OcrSchema::connection())->transaction(function () use ($extraction, $reason, $versionToCheck, $user): OcrExtraction {
            $locked = OcrExtraction::query()->whereKey($extraction->id)->lockForUpdate()->first();
            if (! $locked instanceof OcrExtraction) {
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.extraction_not_found'),
                    errorCode: 'extraction_not_found',
                    httpStatus: 404,
                );
            }

            if ($locked->version_lock !== $versionToCheck) {
                throw new OptimisticLockConflictException(
                    message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                    lockedBy: $locked->locked_by_user_id !== null ? (string) $locked->locked_by_user_id : null,
                    expectedVersion: $versionToCheck,
                    currentVersion: $locked->version_lock,
                );
            }

            $notes = is_array($locked->reviewer_notes) ? $locked->reviewer_notes : [];
            if ($reason !== null && trim($reason) !== '') {
                $notes[] = [
                    'id' => (string) Str::uuid(),
                    'user_id' => $this->resolveUserId($user),
                    'note' => trim($reason),
                    'type' => 'rejection',
                    'created_at' => now()->toIso8601String(),
                ];
            }

            $affected = OcrExtraction::query()
                ->whereKey($locked->id)
                ->where('version_lock', $versionToCheck)
                ->update([
                    'status' => ExtractionStatus::Rejected->value,
                    'reviewer_notes' => json_encode($notes, JSON_THROW_ON_ERROR),
                    'locked_by_user_id' => null,
                    'locked_at' => null,
                    'version_lock' => $versionToCheck + 1,
                    'updated_at' => now(),
                ]);

            if ($affected === 0) {
                $fresh = OcrExtraction::query()->find($locked->id);
                throw new OptimisticLockConflictException(
                    message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                    lockedBy: $fresh?->locked_by_user_id !== null ? (string) $fresh->locked_by_user_id : null,
                    expectedVersion: $versionToCheck,
                    currentVersion: $fresh?->version_lock,
                );
            }

            return $locked->refresh();
        });
    }

    public function addNote(
        string $extractionId,
        string $note,
        ?Authenticatable $user = null,
        string $field = 'general',
        ?int $expectedVersion = null,
    ): OcrExtraction {
        $extraction = $this->findOwned($extractionId, $user);
        $trimmed = trim($note);
        if ($trimmed === '') {
            throw new OcrException('Reviewer note must not be empty.', 'invalid_note', 422);
        }

        $trimmedField = trim($field);
        $normalizedField = $trimmedField !== '' ? $trimmedField : 'general';
        $userId = $this->resolveUserId($user);

        return DB::connection(OcrSchema::connection())->transaction(function () use ($extraction, $trimmed, $normalizedField, $userId, $expectedVersion): OcrExtraction {
            $locked = OcrExtraction::query()->whereKey($extraction->id)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== null && $locked->version_lock !== $expectedVersion) {
                throw new OptimisticLockConflictException(
                    message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                    lockedBy: $locked->locked_by_user_id !== null ? (string) $locked->locked_by_user_id : null,
                    expectedVersion: $expectedVersion,
                    currentVersion: $locked->version_lock,
                );
            }

            $notes = is_array($locked->reviewer_notes) ? $locked->reviewer_notes : [];
            $notes[] = [
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'field' => $normalizedField,
                'note' => $trimmed,
                'created_at' => now()->toIso8601String(),
            ];
            $locked->reviewer_notes = $notes;
            $locked->save();

            return $locked;
        });
    }

    /**
     * Acquire or renew a soft reviewer lock; throws HTTP 409 if held by another active reviewer
     * or if `version_lock` does not match the current row version.
     *
     * @return array{extraction_id: string, locked_by_user_id: string|int|null, locked_at: string, expires_at: string, version_lock: int}
     */
    public function lockHeartbeat(
        string $extractionId,
        ?Authenticatable $user = null,
        ?int $expectedVersion = null,
    ): array {
        $extraction = $this->findOwned($extractionId, $user);
        $userId = $this->resolveUserId($user);
        $now = CarbonImmutable::now();

        return DB::connection(OcrSchema::connection())->transaction(function () use ($extraction, $userId, $now, $expectedVersion): array {
            $locked = OcrExtraction::query()->whereKey($extraction->id)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== null && $locked->version_lock !== $expectedVersion) {
                throw new OptimisticLockConflictException(
                    message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                    lockedBy: $locked->locked_by_user_id !== null ? (string) $locked->locked_by_user_id : null,
                    expectedVersion: $expectedVersion,
                    currentVersion: $locked->version_lock,
                );
            }

            $holder = $locked->locked_by_user_id;
            $lockedAt = $locked->locked_at;

            $isHeldByAnother = $holder !== null
                && $userId !== null
                && ! hash_equals((string) $holder, (string) $userId)
                && $lockedAt !== null
                && $lockedAt->addSeconds(self::LOCK_TTL_SECONDS)->gt($now);

            if ($isHeldByAnother) {
                throw new OptimisticLockConflictException(
                    message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                    lockedBy: (string) $holder,
                    expectedVersion: $locked->version_lock,
                    currentVersion: $locked->version_lock,
                );
            }

            $locked->locked_by_user_id = $userId;
            $locked->locked_at = $now;
            $locked->save();

            return [
                'extraction_id' => $locked->id,
                'locked_by_user_id' => $userId,
                'locked_at' => $now->toIso8601String(),
                'expires_at' => $now->addSeconds(self::LOCK_TTL_SECONDS)->toIso8601String(),
                'version_lock' => (int) $locked->version_lock,
            ];
        });
    }

    private function findOwned(string $extractionId, ?Authenticatable $user): OcrExtraction
    {
        $owner = $this->requireOwner($user);

        if (! Str::isUuid($extractionId)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.extraction_not_found'),
                errorCode: 'extraction_not_found',
                httpStatus: 404,
            );
        }

        $extraction = $this->scopedQuery($owner)->whereKey($extractionId)->first();
        if (! $extraction instanceof OcrExtraction) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.extraction_not_found'),
                errorCode: 'extraction_not_found',
                httpStatus: 404,
            );
        }

        return $extraction;
    }

    /**
     * @return Builder<OcrExtraction>
     */
    private function scopedQuery(?Model $owner): Builder
    {
        $query = OcrExtraction::query();
        [$ownerType, $ownerId] = $this->ownerColumns($owner);

        if ($ownerType !== null && $ownerId !== null) {
            $query->where(static function (Builder $nested) use ($ownerType, $ownerId): void {
                $nested->whereHas('document', static function (Builder $doc) use ($ownerType, $ownerId): void {
                    $doc->where('owner_type', $ownerType)->where('owner_id', $ownerId);
                })->orWhereHas('batch', static function (Builder $batch) use ($ownerType, $ownerId): void {
                    $batch->where('owner_type', $ownerType)->where('owner_id', $ownerId);
                });
            });
        } else {
            $query->where(static function (Builder $nested): void {
                $nested->whereHas('document', static function (Builder $doc): void {
                    $doc->whereNull('owner_type')->whereNull('owner_id');
                })->orWhereHas('batch', static function (Builder $batch): void {
                    $batch->whereNull('owner_type')->whereNull('owner_id');
                });
            });
        }

        return $query;
    }

    private function requireOwner(?Authenticatable $user): ?Model
    {
        if ($user === null) {
            return null;
        }

        $resolver = config('ocr.templates.owner_resolver');
        if ((bool) config('ocr.templates.multi_tenant', false) && is_callable($resolver)) {
            $resolved = $resolver($user);
            if (! $resolved instanceof Model) {
                throw new OcrException((string) __('anagnosis::ocr.errors.forbidden'), 'forbidden', 403);
            }

            return $resolved;
        }

        if (! $user instanceof Model) {
            throw new OcrException((string) __('anagnosis::ocr.errors.forbidden'), 'forbidden', 403);
        }

        return $user;
    }

    /**
     * @return array{0: ?string, 1: string|int|null}
     */
    private function ownerColumns(?Model $owner): array
    {
        if ($owner === null) {
            return [null, null];
        }

        $key = $owner->getKey();
        if (! is_string($key) && ! is_int($key)) {
            return [null, null];
        }

        return [$owner->getMorphClass(), $key];
    }

    private function resolveUserId(?Authenticatable $user): string|int|null
    {
        $id = $user?->getAuthIdentifier();

        return is_string($id) || is_int($id) ? $id : null;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
