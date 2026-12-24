<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Targets\TargetPersister;
use Phoenixpev\Anagnosis\Targets\UndoTokenStore;

/**
 * Rolls back a default-persister commit within the configured undo window.
 */
final class UndoCommitAction
{
    public function __construct(
        private readonly TargetPersister $persister,
        private readonly AuditLoggerContract $auditLogger,
        private readonly ?UndoTokenStore $undoTokenStore = null,
    ) {}

    /**
     * @return array{undone: bool, message: string}
     */
    public function execute(string $undoToken, ?Authenticatable $user = null, ?string $ipAddress = null): array
    {
        $tokenMeta = ($this->undoTokenStore ?? new UndoTokenStore)->peek($undoToken);
        $undone = $this->persister->rollbackUndoToken($undoToken, $user);

        $userId = $user?->getAuthIdentifier();
        $owner = $user instanceof Model ? $user : null;

        if ($undone) {
            $metadata = $tokenMeta !== null
                ? array_filter([
                    'target_key' => $tokenMeta['targetKey'] !== '' ? $tokenMeta['targetKey'] : null,
                    'model_type' => $tokenMeta['modelClass'] !== '' ? $tokenMeta['modelClass'] : null,
                    'model_id' => $tokenMeta['modelKey'] !== '' ? $tokenMeta['modelKey'] : null,
                    'mode' => $tokenMeta['mode'] !== '' ? $tokenMeta['mode'] : null,
                    'scan_id' => $this->extractScanId($tokenMeta),
                ], static fn (mixed $v): bool => $v !== null)
                : [];

            $this->auditLogger->log(
                action: AuditAction::Undo,
                locality: DataLocality::LocalServer,
                userId: is_string($userId) || is_int($userId) ? (string) $userId : null,
                owner: $owner,
                ipAddress: $ipAddress,
                metadata: $metadata,
            );
        }

        return [
            'undone' => $undone,
            'message' => $undone
                ? 'The commit was rolled back successfully.'
                : 'The target record no longer existed to roll back.',
        ];
    }

    /**
     * @param  array{
     *     targetKey: string,
     *     modelClass: string,
     *     modelKey: string,
     *     mode: string,
     *     previousAttributes: array<string, mixed>,
     *     actorId: ?string,
     *     expiresAt: string
     * }  $tokenMeta
     */
    private function extractScanId(array $tokenMeta): ?string
    {
        foreach ($tokenMeta['previousAttributes'] as $value) {
            if (
                is_array($value)
                && is_string($value['chain_of_custody_hash'] ?? null)
                && is_array($value['source_scan_ids'] ?? null)
            ) {
                $first = $value['source_scan_ids'][0] ?? null;
                if (is_string($first) && $first !== '') {
                    return $first;
                }
            }
        }

        return null;
    }
}
