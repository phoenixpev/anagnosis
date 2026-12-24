<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Enums\ExtractionStatus;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\OptimisticLockConflictException;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Enforces dual-control (four-eyes) approval workflow on `OcrExtraction` records.
 *
 * Uses transactional `lockForUpdate()` + atomic `version_lock` conditional updates
 * to prevent race conditions, and strictly rejects self-approval with HTTP 403
 * (`four_eyes_self_approval_forbidden`).
 *
 * @api
 */
final class FourEyesApprovalService
{
    public function requestApproval(
        OcrExtraction $extraction,
        Authenticatable|int|string|null $submitter = null,
        ?int $expectedVersion = null,
        ?string $reason = null,
    ): OcrExtraction {
        $submitterId = $this->normalizeUserId($submitter);
        if ($submitterId === null) {
            throw new OcrException(
                message: 'An authenticated submitter is required to request dual-control approval.',
                errorCode: 'four_eyes_submitter_required',
                httpStatus: 403,
                context: ['extraction_id' => $extraction->id],
            );
        }

        return DB::connection(OcrSchema::connection())->transaction(function () use (
            $extraction,
            $submitterId,
            $expectedVersion,
            $reason,
        ): OcrExtraction {
            $locked = $this->lockExtraction($extraction->id);
            $versionToCheck = $this->assertVersion($locked, $expectedVersion);

            if (in_array($locked->status, [ExtractionStatus::Committed, ExtractionStatus::Rejected], true)) {
                throw new OcrException(
                    message: "Cannot request approval for extraction in status '{$locked->status->value}'.",
                    errorCode: 'invalid_extraction_state',
                    httpStatus: 409,
                    context: ['extraction_id' => $locked->id, 'status' => $locked->status->value],
                );
            }

            $notes = $this->appendNote($locked, $submitterId, 'approval_requested', $reason);
            $now = CarbonImmutable::now();

            $affected = OcrExtraction::query()
                ->whereKey($locked->id)
                ->where('version_lock', $versionToCheck)
                ->update([
                    'status' => ExtractionStatus::PendingApproval->value,
                    'committed_by_user_id' => $submitterId,
                    'approved_by_user_id' => null,
                    'approved_at' => null,
                    'locked_by_user_id' => null,
                    'locked_at' => null,
                    'reviewer_notes' => json_encode($notes, JSON_THROW_ON_ERROR),
                    'version_lock' => $versionToCheck + 1,
                    'updated_at' => $now,
                ]);

            $this->assertUpdated($affected, $locked->id, $versionToCheck);

            return $locked->refresh();
        });
    }

    public function approve(
        OcrExtraction $extraction,
        Authenticatable|int|string|null $approver,
        ?int $expectedVersion = null,
        ?string $note = null,
    ): OcrExtraction {
        $approverId = $this->normalizeUserId($approver);
        if ($approverId === null) {
            throw new OcrException(
                message: 'An authenticated approver is required for dual-control approval.',
                errorCode: 'four_eyes_approver_required',
                httpStatus: 403,
                context: ['extraction_id' => $extraction->id],
            );
        }

        return DB::connection(OcrSchema::connection())->transaction(function () use (
            $extraction,
            $approverId,
            $expectedVersion,
            $note,
        ): OcrExtraction {
            $locked = $this->lockExtraction($extraction->id);
            $versionToCheck = $this->assertVersion($locked, $expectedVersion);

            if ($locked->status !== ExtractionStatus::PendingApproval) {
                throw new OcrException(
                    message: "Only extractions in 'pending_approval' status can be approved (current: '{$locked->status->value}').",
                    errorCode: 'invalid_extraction_state',
                    httpStatus: 409,
                    context: ['extraction_id' => $locked->id, 'status' => $locked->status->value],
                );
            }

            $committerId = $this->normalizeUserId($locked->committed_by_user_id);
            if ($committerId === null) {
                throw new OcrException(
                    message: 'Cannot approve an extraction without a recorded submitter under four-eyes dual control.',
                    errorCode: 'four_eyes_submitter_required',
                    httpStatus: 403,
                    context: ['extraction_id' => $locked->id],
                );
            }

            if (hash_equals($committerId, $approverId)) {
                throw new OcrException(
                    message: 'Self-approval is forbidden under four-eyes dual control.',
                    errorCode: 'four_eyes_self_approval_forbidden',
                    httpStatus: 403,
                    context: ['extraction_id' => $locked->id],
                );
            }

            $notes = $this->appendNote($locked, $approverId, 'approval', $note);
            $now = CarbonImmutable::now();

            $affected = OcrExtraction::query()
                ->whereKey($locked->id)
                ->where('version_lock', $versionToCheck)
                ->where('status', ExtractionStatus::PendingApproval->value)
                ->update([
                    'status' => ExtractionStatus::Committed->value,
                    'approved_by_user_id' => $approverId,
                    'approved_at' => $now,
                    'locked_by_user_id' => null,
                    'locked_at' => null,
                    'reviewer_notes' => json_encode($notes, JSON_THROW_ON_ERROR),
                    'version_lock' => $versionToCheck + 1,
                    'updated_at' => $now,
                ]);

            $this->assertUpdated($affected, $locked->id, $versionToCheck);

            return $locked->refresh();
        });
    }

    public function reject(
        OcrExtraction $extraction,
        Authenticatable|int|string|null $reviewer,
        ?string $reason = null,
        ?int $expectedVersion = null,
    ): OcrExtraction {
        $reviewerId = $this->normalizeUserId($reviewer);
        if ($reviewerId === null) {
            throw new OcrException(
                message: 'An authenticated reviewer is required for dual-control rejection.',
                errorCode: 'four_eyes_reviewer_required',
                httpStatus: 403,
                context: ['extraction_id' => $extraction->id],
            );
        }

        return DB::connection(OcrSchema::connection())->transaction(function () use (
            $extraction,
            $reviewerId,
            $reason,
            $expectedVersion,
        ): OcrExtraction {
            $locked = $this->lockExtraction($extraction->id);
            $versionToCheck = $this->assertVersion($locked, $expectedVersion);

            if ($locked->status !== ExtractionStatus::PendingApproval) {
                throw new OcrException(
                    message: "Only extractions in 'pending_approval' status can be rejected via approval review (current: '{$locked->status->value}').",
                    errorCode: 'invalid_extraction_state',
                    httpStatus: 409,
                    context: ['extraction_id' => $locked->id, 'status' => $locked->status->value],
                );
            }

            $committerId = $this->normalizeUserId($locked->committed_by_user_id);
            if ($committerId === null || hash_equals($committerId, $reviewerId)) {
                throw new OcrException(
                    message: 'Self-review is forbidden under four-eyes dual control.',
                    errorCode: 'four_eyes_self_review_forbidden',
                    httpStatus: 403,
                    context: ['extraction_id' => $locked->id],
                );
            }

            $notes = $this->appendNote($locked, $reviewerId, 'rejection', $reason);
            $now = CarbonImmutable::now();

            $affected = OcrExtraction::query()
                ->whereKey($locked->id)
                ->where('version_lock', $versionToCheck)
                ->where('status', ExtractionStatus::PendingApproval->value)
                ->update([
                    'status' => ExtractionStatus::Rejected->value,
                    'approved_by_user_id' => null,
                    'approved_at' => null,
                    'locked_by_user_id' => null,
                    'locked_at' => null,
                    'reviewer_notes' => json_encode($notes, JSON_THROW_ON_ERROR),
                    'version_lock' => $versionToCheck + 1,
                    'updated_at' => $now,
                ]);

            $this->assertUpdated($affected, $locked->id, $versionToCheck);

            return $locked->refresh();
        });
    }

    public function canApprove(OcrExtraction $extraction, Authenticatable|int|string|null $approver): bool
    {
        if ($extraction->status !== ExtractionStatus::PendingApproval) {
            return false;
        }

        $approverId = $this->normalizeUserId($approver);
        if ($approverId === null) {
            return false;
        }

        $committerId = $this->normalizeUserId($extraction->committed_by_user_id);
        if ($committerId === null) {
            return false;
        }

        return ! hash_equals($committerId, $approverId);
    }

    private function lockExtraction(string $extractionId): OcrExtraction
    {
        $locked = OcrExtraction::query()->whereKey($extractionId)->lockForUpdate()->first();
        if (! $locked instanceof OcrExtraction) {
            throw new OcrException(
                message: 'OCR extraction not found.',
                errorCode: 'extraction_not_found',
                httpStatus: 404,
                context: ['extraction_id' => $extractionId],
            );
        }

        return $locked;
    }

    private function assertVersion(OcrExtraction $locked, ?int $expectedVersion): int
    {
        $versionToCheck = $expectedVersion ?? $locked->version_lock;
        if ($locked->version_lock !== $versionToCheck) {
            throw new OptimisticLockConflictException(
                message: 'This extraction was updated by another reviewer. Reload the latest version before continuing.',
                lockedBy: $locked->locked_by_user_id !== null ? (string) $locked->locked_by_user_id : null,
                expectedVersion: $versionToCheck,
                currentVersion: $locked->version_lock,
            );
        }

        return $versionToCheck;
    }

    private function assertUpdated(int $affected, string $extractionId, int $expectedVersion): void
    {
        if ($affected > 0) {
            return;
        }

        $fresh = OcrExtraction::query()->find($extractionId);

        throw new OptimisticLockConflictException(
            message: 'This extraction was updated by another reviewer. Reload the latest version before continuing.',
            lockedBy: $fresh?->locked_by_user_id !== null ? (string) $fresh->locked_by_user_id : null,
            expectedVersion: $expectedVersion,
            currentVersion: $fresh?->version_lock,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function appendNote(OcrExtraction $extraction, ?string $userId, string $type, ?string $message): array
    {
        $notes = $extraction->reviewer_notes ?? [];
        $trimmed = $message !== null ? trim($message) : '';

        if ($trimmed !== '') {
            $notes[] = [
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'field' => $type,
                'type' => $type,
                'note' => $trimmed,
                'created_at' => CarbonImmutable::now()->toIso8601String(),
            ];
        }

        return $notes;
    }

    private function normalizeUserId(Authenticatable|int|string|null $user): ?string
    {
        if ($user instanceof Authenticatable) {
            $identifier = $user->getAuthIdentifier();
            if (! is_string($identifier) && ! is_int($identifier)) {
                return null;
            }

            $trimmed = trim((string) $identifier);

            return $trimmed !== '' ? $trimmed : null;
        }

        if (is_int($user)) {
            return (string) $user;
        }

        if (is_string($user)) {
            $trimmed = trim($user);

            return $trimmed !== '' ? $trimmed : null;
        }

        return null;
    }
}
