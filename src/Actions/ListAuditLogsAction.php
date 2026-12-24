<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator as ConcretePaginator;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Models\OcrAuditLog;
use Phoenixpev\Anagnosis\OcrServiceProvider;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Returns paginated Tier 4 `ocr_audit_logs`, gated by `viewOcrAuditLogs`.
 * Gracefully returns an empty paginator when the optional table is not migrated,
 * while surfacing real database errors distinctly.
 */
final class ListAuditLogsAction
{
    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, OcrAuditLog>
     */
    public function execute(?Authenticatable $user = null, array $filters = [], int $perPage = 25, int $page = 1): LengthAwarePaginator
    {
        if (! Gate::forUser($user)->allows('viewOcrAuditLogs')) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $isGlobalAdmin = $this->hasGlobalAdminGate();
        if (! $isGlobalAdmin && $user === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        $safePerPage = max(1, min(100, $perPage));
        $safePage = max(1, $page);

        if (! $this->tableExists()) {
            return new ConcretePaginator([], 0, $safePerPage, $safePage);
        }

        $query = OcrAuditLog::query()->orderByDesc('created_at');

        if (! $isGlobalAdmin) {
            $this->applyOwnerScope($query, $user);
        } elseif (is_string($filters['user_id'] ?? null) && trim($filters['user_id']) !== '') {
            $query->where('user_id', trim($filters['user_id']));
        }

        if (is_string($filters['action'] ?? null) && trim($filters['action']) !== '') {
            $query->where('action', trim($filters['action']));
        }

        if (is_string($filters['data_locality'] ?? null) && trim($filters['data_locality']) !== '') {
            $query->where('data_locality', trim($filters['data_locality']));
        }

        if (is_string($filters['ai_provider'] ?? null) && trim($filters['ai_provider']) !== '') {
            $query->where('ai_provider', trim($filters['ai_provider']));
        }

        if (is_string($filters['driver'] ?? null) && trim($filters['driver']) !== '') {
            $query->where('driver', trim($filters['driver']));
        }

        if (is_string($filters['file_hash'] ?? null) && trim($filters['file_hash']) !== '') {
            $query->where('file_hash', trim($filters['file_hash']));
        }

        if (is_string($filters['scan_id'] ?? null) && trim($filters['scan_id']) !== '') {
            $query->where('metadata->scan_id', trim($filters['scan_id']));
        }

        $from = $this->parseDateFilter($filters['from'] ?? null, endOfDay: false, filterName: 'from');
        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }

        $to = $this->parseDateFilter($filters['to'] ?? null, endOfDay: true, filterName: 'to');
        if ($to !== null) {
            $query->where('created_at', '<=', $to);
        }

        try {
            return $query->paginate(perPage: $safePerPage, page: $safePage);
        } catch (\Throwable $e) {
            if ($this->isMissingTableException($e)) {
                return new ConcretePaginator([], 0, $safePerPage, $safePage);
            }

            report($e);
            $this->logDbError('query', $e);

            throw new OcrException(
                message: 'Audit logs are temporarily unavailable.',
                errorCode: 'audit_log_unavailable',
                httpStatus: 503,
                context: ['operation' => 'query'],
            );
        }
    }

    private function hasGlobalAdminGate(): bool
    {
        $app = Facade::getFacadeApplication();
        if ($app !== null && $app->bound(OcrServiceProvider::DEFAULT_AUDIT_GATE_BINDING)) {
            $defaultGate = $app->make(OcrServiceProvider::DEFAULT_AUDIT_GATE_BINDING);
            $abilities = Gate::abilities();
            if (($abilities['viewOcrAuditLogs'] ?? null) === $defaultGate) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Builder<OcrAuditLog>  $query
     */
    private function applyOwnerScope(Builder $query, ?Authenticatable $user): void
    {
        if ($user === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $owner = $this->resolveOwner($user);
        $userId = $user->getAuthIdentifier();
        $userIdStr = is_int($userId) || is_string($userId) ? (string) $userId : null;

        if ((bool) config('ocr.templates.multi_tenant', false)) {
            if ($owner === null) {
                $query->whereRaw('1 = 0');

                return;
            }

            $ownerKey = $owner->getKey();
            $query->where('owner_type', $owner->getMorphClass())
                ->where('owner_id', is_int($ownerKey) || is_string($ownerKey) ? (string) $ownerKey : '');

            return;
        }

        $query->where(static function (Builder $sub) use ($userIdStr, $owner): void {
            /** @var Builder<OcrAuditLog> $sub */
            $matched = false;

            if ($userIdStr !== null && $userIdStr !== '') {
                $sub->where('user_id', $userIdStr);
                $matched = true;
            }

            if ($owner !== null) {
                $ownerKey = $owner->getKey();
                if (is_int($ownerKey) || is_string($ownerKey)) {
                    $ownerScope = static function (Builder $ownerSub) use ($owner, $ownerKey): void {
                        /** @var Builder<OcrAuditLog> $ownerSub */
                        $ownerSub->where('owner_type', $owner->getMorphClass())
                            ->where('owner_id', (string) $ownerKey);
                    };

                    if ($matched) {
                        $sub->orWhere($ownerScope);
                    } else {
                        $sub->where($ownerScope);
                    }
                    $matched = true;
                }
            }

            if (! $matched) {
                $sub->whereRaw('1 = 0');
            }
        });
    }

    private function resolveOwner(Authenticatable $user): ?Model
    {
        $resolver = config('ocr.templates.owner_resolver');
        if ((bool) config('ocr.templates.multi_tenant', false) && is_callable($resolver)) {
            $resolved = $resolver($user);

            return $resolved instanceof Model ? $resolved : null;
        }

        return $user instanceof Model ? $user : null;
    }

    private function parseDateFilter(mixed $raw, bool $endOfDay, string $filterName): ?CarbonImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $trimmed = trim($raw);

        try {
            $parsed = CarbonImmutable::parse($trimmed);

            return $endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1
                ? $parsed->endOfDay()
                : $parsed;
        } catch (\Throwable) {
            throw new OcrException(
                message: "Invalid '{$filterName}' date filter.",
                errorCode: 'invalid_filter',
                httpStatus: 422,
                context: ['filter' => $filterName],
            );
        }
    }

    private function tableExists(): bool
    {
        try {
            return Schema::connection(OcrSchema::connection())->hasTable('ocr_audit_logs');
        } catch (\Throwable $e) {
            if ($this->isMissingTableException($e)) {
                return false;
            }

            report($e);
            $this->logDbError('has_table', $e);

            throw new OcrException(
                message: 'Audit logs are temporarily unavailable.',
                errorCode: 'audit_log_unavailable',
                httpStatus: 503,
                context: ['operation' => 'has_table'],
            );
        }
    }

    private function isMissingTableException(\Throwable $e): bool
    {
        if (! $e instanceof QueryException) {
            return false;
        }

        $sqlState = $e->errorInfo[0] ?? null;
        if (is_string($sqlState) && in_array($sqlState, ['42S02', '42P01'], true)) {
            return true;
        }

        $message = strtolower($e->getMessage());

        return str_contains($message, 'no such table')
            || str_contains($message, "doesn't exist")
            || str_contains($message, 'does not exist');
    }

    private function logDbError(string $operation, \Throwable $e): void
    {
        try {
            $channel = config('ocr.security.log_channel');
            $redactor = new LogRedactor;
            $context = $redactor->redact([
                'operation' => $operation,
                'exception' => $e::class,
                'error_code' => 'audit_log_unavailable',
            ]);

            if (is_string($channel) && $channel !== '') {
                Log::channel($channel)->error('anagnosis.audit_log_db_error', $context);
            } else {
                Log::error('anagnosis.audit_log_db_error', $context);
            }
        } catch (\Throwable) {
            // Never let logging failures mask the 503 exception.
        }
    }
}
