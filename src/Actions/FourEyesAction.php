<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\OptimisticLockConflictException;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Phoenixpev\Anagnosis\Targets\FourEyesApprovalService;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;

/**
 * Dual-control (four-eyes) extraction approval workflow actions.
 *
 * Enforces owner/tenant scoping on submission, tenant isolation in multi-tenant
 * mode during review, non-self-approval (HTTP 403), and optimistic locking (HTTP 409).
 */
final class FourEyesAction
{
    public function __construct(
        private readonly FourEyesApprovalService $fourEyesService = new FourEyesApprovalService,
        private readonly ?OcrTargetRegistry $targetRegistry = null,
    ) {}

    public function requestApproval(
        string $extractionId,
        ?Authenticatable $user,
        ?int $expectedVersion = null,
        ?string $reason = null,
    ): OcrExtraction {
        if ($user === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $extraction = $this->findOwned($extractionId, $user);

        return $this->fourEyesService->requestApproval(
            extraction: $extraction,
            submitter: $user,
            expectedVersion: $expectedVersion,
            reason: $reason,
        );
    }

    public function approve(
        string $extractionId,
        ?Authenticatable $user,
        ?int $expectedVersion = null,
        ?string $note = null,
    ): OcrExtraction {
        if ($user === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.four_eyes_approver_required'),
                errorCode: 'four_eyes_approver_required',
                httpStatus: 403,
            );
        }

        $extraction = $this->findForReview($extractionId, $user);

        if ($expectedVersion === null || $expectedVersion < 1) {
            throw new OptimisticLockConflictException(
                message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                lockedBy: $extraction->locked_by_user_id !== null ? (string) $extraction->locked_by_user_id : null,
                expectedVersion: null,
                currentVersion: $extraction->version_lock,
            );
        }

        return $this->fourEyesService->approve(
            extraction: $extraction,
            approver: $user,
            expectedVersion: $expectedVersion,
            note: $note,
        );
    }

    public function reject(
        string $extractionId,
        ?Authenticatable $user,
        ?string $reason = null,
        ?int $expectedVersion = null,
    ): OcrExtraction {
        if ($user === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $extraction = $this->findForReview($extractionId, $user);

        if ($expectedVersion === null || $expectedVersion < 1) {
            throw new OptimisticLockConflictException(
                message: (string) __('anagnosis::ocr.errors.optimistic_lock_conflict'),
                lockedBy: $extraction->locked_by_user_id !== null ? (string) $extraction->locked_by_user_id : null,
                expectedVersion: null,
                currentVersion: $extraction->version_lock,
            );
        }

        return $this->fourEyesService->reject(
            extraction: $extraction,
            reviewer: $user,
            reason: $reason,
            expectedVersion: $expectedVersion,
        );
    }

    private function findOwned(string $extractionId, Authenticatable $user): OcrExtraction
    {
        $owner = $this->requireOwner($user);
        $this->assertUuid($extractionId);

        $extraction = $this->scopedQuery($owner)->whereKey($extractionId)->first();
        if (! $extraction instanceof OcrExtraction) {
            throw $this->notFoundException();
        }

        return $extraction;
    }

    private function findForReview(string $extractionId, Authenticatable $user): OcrExtraction
    {
        $this->assertUuid($extractionId);

        // Multi-tenant deployments strictly isolate dual-control reviewers to the same tenant owner.
        if ((bool) config('ocr.templates.multi_tenant', false)) {
            $owner = $this->requireOwner($user);
            $extraction = $this->scopedQuery($owner)->whereKey($extractionId)->first();
        } else {
            // Single-tenant deployments allow a distinct authenticated reviewer to act as the second pair of eyes.
            $extraction = OcrExtraction::query()->whereKey($extractionId)->first();
        }

        if (! $extraction instanceof OcrExtraction) {
            throw $this->notFoundException();
        }

        if (! Gate::forUser($user)->allows('reviewOcrExtractions', $extraction)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $targetKey = is_string($extraction->target_key) ? trim($extraction->target_key) : '';
        if ($targetKey !== '') {
            $target = $this->resolveTargetRegistry()?->get($targetKey);
            if ($target !== null && ! $target->isAuthorized($user, null, 'create')) {
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.forbidden'),
                    errorCode: 'forbidden',
                    httpStatus: 403,
                );
            }
        }

        return $extraction;
    }

    private function resolveTargetRegistry(): ?OcrTargetRegistry
    {
        if ($this->targetRegistry !== null) {
            return $this->targetRegistry;
        }

        $app = Facade::getFacadeApplication();
        if ($app !== null && $app->bound(OcrTargetRegistry::class)) {
            return $app->make(OcrTargetRegistry::class);
        }

        return null;
    }

    private function assertUuid(string $extractionId): void
    {
        if (! Str::isUuid($extractionId)) {
            throw $this->notFoundException();
        }
    }

    private function notFoundException(): OcrException
    {
        return new OcrException(
            message: (string) __('anagnosis::ocr.errors.extraction_not_found'),
            errorCode: 'extraction_not_found',
            httpStatus: 404,
        );
    }

    /**
     * @return Builder<OcrExtraction>
     */
    private function scopedQuery(Model $owner): Builder
    {
        $key = $owner->getKey();
        if (! is_string($key) && ! is_int($key)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $ownerType = $owner->getMorphClass();

        return OcrExtraction::query()->where(static function (Builder $nested) use ($ownerType, $key): void {
            $nested->whereHas('document', static function (Builder $doc) use ($ownerType, $key): void {
                $doc->where('owner_type', $ownerType)->where('owner_id', $key);
            })->orWhereHas('batch', static function (Builder $batch) use ($ownerType, $key): void {
                $batch->where('owner_type', $ownerType)->where('owner_id', $key);
            });
        });
    }

    private function requireOwner(Authenticatable $user): Model
    {
        $resolver = config('ocr.templates.owner_resolver');
        if ((bool) config('ocr.templates.multi_tenant', false) && is_callable($resolver)) {
            $resolved = $resolver($user);
            if (! $resolved instanceof Model) {
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.forbidden'),
                    errorCode: 'forbidden',
                    httpStatus: 403,
                );
            }

            return $resolved;
        }

        if (! $user instanceof Model) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        return $user;
    }
}
