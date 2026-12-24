<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Targets\TargetPersister;

/**
 * Rolls back a default-persister commit within the configured undo window.
 */
final class UndoCommitAction
{
    public function __construct(
        private readonly TargetPersister $persister,
        private readonly AuditLoggerContract $auditLogger,
    ) {}

    /**
     * @return array{undone: bool, message: string}
     */
    public function execute(string $undoToken, ?Authenticatable $user = null, ?string $ipAddress = null): array
    {
        $undone = $this->persister->rollbackUndoToken($undoToken, $user);

        $userId = $user?->getAuthIdentifier();
        $owner = $user instanceof Model ? $user : null;

        if ($undone) {
            $this->auditLogger->log(
                action: AuditAction::Undo,
                locality: DataLocality::LocalServer,
                userId: is_string($userId) || is_int($userId) ? (string) $userId : null,
                owner: $owner,
                ipAddress: $ipAddress,
            );
        }

        return [
            'undone' => $undone,
            'message' => $undone
                ? 'The commit was rolled back successfully.'
                : 'The target record no longer existed to roll back.',
        ];
    }
}
