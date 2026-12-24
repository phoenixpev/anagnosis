<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as ConcretePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Models\OcrAuditLog;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Returns paginated Tier 4 `ocr_audit_logs`, gated by `viewOcrAuditLogs`.
 * Gracefully returns an empty paginator when the optional table is not migrated.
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

        $safePerPage = max(1, min(100, $perPage));
        $safePage = max(1, $page);

        if (! $this->tableExists()) {
            return new ConcretePaginator([], 0, $safePerPage, $safePage);
        }

        $query = OcrAuditLog::query()->orderByDesc('created_at');

        if (is_string($filters['action'] ?? null) && $filters['action'] !== '') {
            $query->where('action', $filters['action']);
        }

        if (is_string($filters['data_locality'] ?? null) && $filters['data_locality'] !== '') {
            $query->where('data_locality', $filters['data_locality']);
        }

        if (is_string($filters['ai_provider'] ?? null) && $filters['ai_provider'] !== '') {
            $query->where('ai_provider', $filters['ai_provider']);
        }

        if (is_string($filters['file_hash'] ?? null) && $filters['file_hash'] !== '') {
            $query->where('file_hash', $filters['file_hash']);
        }

        if (is_string($filters['user_id'] ?? null) && $filters['user_id'] !== '') {
            $query->where('user_id', $filters['user_id']);
        }

        return $query->paginate(perPage: $safePerPage, page: $safePage);
    }

    private function tableExists(): bool
    {
        try {
            return Schema::connection(OcrSchema::connection())->hasTable('ocr_audit_logs');
        } catch (\Throwable) {
            return false;
        }
    }
}
