<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Phoenixpev\Anagnosis\Ai\Privacy\GdprManager;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

/**
 * Self-service GDPR export and confirmed erasure actions wrapping GdprManager.
 */
final class GdprAction
{
    public function __construct(
        private readonly GdprManager $gdprManager = new GdprManager,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function exportUserData(?Authenticatable $user): array
    {
        if ($user === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        return $this->gdprManager->exportUserData($user);
    }

    /**
     * @return array<string, mixed>
     */
    public function eraseUserData(
        ?Authenticatable $user,
        bool $confirmed,
        bool $anonymizeAuditLogs = true,
    ): array {
        if ($user === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        if (! $confirmed) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.confirmation_required'),
                errorCode: 'confirmation_required',
                httpStatus: 422,
            );
        }

        return $this->gdprManager->eraseUserData($user, $anonymizeAuditLogs);
    }
}
