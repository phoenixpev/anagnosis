<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Models\OcrAuditLog;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Models\OcrDateTrigger;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Models\OcrDossier;
use Phoenixpev\Anagnosis\Models\OcrDropLink;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Phoenixpev\Anagnosis\Models\OcrSavedPrompt;
use Phoenixpev\Anagnosis\Models\OcrTemplate;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Data-subject export and erasure helper covering all optional Tier 3/4 OCR tables.
 *
 * Gracefully skips tables absent from Tier 1/2 installations, anonymizes append-only
 * compliance audit logs by default instead of deleting history, and force-deletes
 * soft-deleted templates so erased records cannot linger.
 *
 * @api
 */
final class GdprManager
{
    private const string TABLE_DOCUMENTS = 'ocr_documents';

    private const string TABLE_TEMPLATES = 'ocr_templates';

    private const string TABLE_SAVED_PROMPTS = 'ocr_saved_prompts';

    private const string TABLE_BATCHES = 'ocr_batches';

    private const string TABLE_EXTRACTIONS = 'ocr_extractions';

    private const string TABLE_DOSSIERS = 'ocr_dossiers';

    private const string TABLE_DROP_LINKS = 'ocr_drop_links';

    private const string TABLE_DATE_TRIGGERS = 'ocr_date_triggers';

    private const string TABLE_AUDIT_LOGS = 'ocr_audit_logs';

    public function __construct(
        private readonly ?string $defaultOwnerType = null,
    ) {}

    /**
     * Erase all records owned by or associated with the given user subject.
     *
     * Pass an `Authenticatable` model (or explicit `$ownerType`) when polymorphic
     * `owner_type` disambiguation is required; scalar IDs are rejected in
     * multi-tenant mode without an explicit `$ownerType` to prevent cross-morph collisions.
     *
     * @return array{
     *     user_id: string,
     *     owner_type: ?string,
     *     audit_logs_anonymized: int,
     *     audit_logs_deleted: int,
     *     deleted: array{
     *         documents: int,
     *         templates: int,
     *         saved_prompts: int,
     *         batches: int,
     *         extractions: int,
     *         dossiers: int,
     *         drop_links: int,
     *         date_triggers: int
     *     },
     *     extractions_unlinked: int,
     *     files_deleted: int,
     *     skipped_tables: list<string>
     * }
     */
    public function eraseUserData(
        Authenticatable|string|int $user,
        bool $anonymizeAuditLogs = true,
        ?string $ownerType = null,
    ): array {
        $subject = $this->resolveSubject($user, $ownerType);
        $tables = $this->detectTables();
        $skipped = $tables['skipped'];
        $available = $tables['available'];

        $deleted = [
            'documents' => 0,
            'templates' => 0,
            'saved_prompts' => 0,
            'batches' => 0,
            'extractions' => 0,
            'dossiers' => 0,
            'drop_links' => 0,
            'date_triggers' => 0,
        ];
        $extractionsUnlinked = 0;
        $auditLogsAnonymized = 0;
        $auditLogsDeleted = 0;

        /** @var list<array{disk: string, path: string}> $filesToDelete */
        $filesToDelete = [];

        if ($available === []) {
            return [
                'user_id' => $subject['user_id'],
                'owner_type' => $subject['owner_type'],
                'audit_logs_anonymized' => 0,
                'audit_logs_deleted' => 0,
                'deleted' => $deleted,
                'extractions_unlinked' => 0,
                'files_deleted' => 0,
                'skipped_tables' => $skipped,
            ];
        }

        $connection = OcrSchema::connection();
        $columnUserId = $subject['column_user_id'];

        DB::connection($connection)->transaction(function () use (
            $subject,
            $columnUserId,
            $available,
            $anonymizeAuditLogs,
            &$deleted,
            &$extractionsUnlinked,
            &$auditLogsAnonymized,
            &$auditLogsDeleted,
            &$filesToDelete,
        ): void {
            $ownedDossierIds = isset($available[self::TABLE_DOSSIERS]) && $columnUserId !== null
                ? $this->collectIds($this->scopeByOwner(OcrDossier::query(), $subject['owner_type'], $columnUserId))
                : [];

            $ownedBatchIds = isset($available[self::TABLE_BATCHES]) && $columnUserId !== null
                ? $this->collectIds($this->scopeByOwner(OcrBatch::query(), $subject['owner_type'], $columnUserId))
                : [];

            $ownedDocumentIds = [];
            if (isset($available[self::TABLE_DOCUMENTS]) && $columnUserId !== null) {
                $docQuery = $this->documentsQuery($subject['owner_type'], $columnUserId, $ownedDossierIds);
                $ownedDocumentIds = $this->collectIds(clone $docQuery);

                foreach ((clone $docQuery)->select(['id', 'disk', 'original_path', 'redacted_path', 'searchable_pdf_path'])->lazyById(200) as $doc) {
                    $disk = trim($doc->disk);
                    if ($disk === '') {
                        continue;
                    }

                    foreach ([$doc->original_path, $doc->redacted_path, $doc->searchable_pdf_path] as $path) {
                        if (is_string($path) && $this->isSafeRelativePath($path)) {
                            $filesToDelete[] = ['disk' => $disk, 'path' => $path];
                        }
                    }
                }
            }

            $ownedExtractionIds = [];
            if (isset($available[self::TABLE_EXTRACTIONS]) && ($ownedDocumentIds !== [] || $ownedBatchIds !== [])) {
                $ownedExtractionIds = $this->collectIds(
                    $this->ownedExtractionsQuery($ownedDocumentIds, $ownedBatchIds),
                );
            }

            // Delete child records before parents so returned counts are exact even with FK cascades.
            if (isset($available[self::TABLE_DATE_TRIGGERS]) && $columnUserId !== null) {
                $triggerQuery = $this->dateTriggersQuery($subject['owner_type'], $columnUserId, $ownedDocumentIds, $ownedExtractionIds);
                $deleted['date_triggers'] = $triggerQuery->delete();
            }

            if (isset($available[self::TABLE_EXTRACTIONS])) {
                if ($ownedExtractionIds !== []) {
                    $deleted['extractions'] = OcrExtraction::query()
                        ->whereIn('id', $ownedExtractionIds)
                        ->delete();
                }

                if ($columnUserId !== null) {
                    $extractionsUnlinked = $this->unlinkUserFromOtherExtractions($columnUserId);
                }
            }

            if (isset($available[self::TABLE_DROP_LINKS]) && $columnUserId !== null) {
                $deleted['drop_links'] = $this->ownedDropLinksQuery($subject['owner_type'], $columnUserId, $ownedBatchIds)->delete();
                $this->nonOwnedCreatedDropLinksQuery($subject['owner_type'], $columnUserId)
                    ->update(['created_by_user_id' => null]);
            }

            if (isset($available[self::TABLE_DOCUMENTS]) && $ownedDocumentIds !== []) {
                $deleted['documents'] = OcrDocument::query()
                    ->whereIn('id', $ownedDocumentIds)
                    ->delete();
            }

            if (isset($available[self::TABLE_DOSSIERS]) && $ownedDossierIds !== []) {
                $deleted['dossiers'] = OcrDossier::query()
                    ->whereIn('id', $ownedDossierIds)
                    ->delete();
            }

            if (isset($available[self::TABLE_BATCHES]) && $ownedBatchIds !== []) {
                $deleted['batches'] = OcrBatch::query()
                    ->whereIn('id', $ownedBatchIds)
                    ->delete();
            }

            if (isset($available[self::TABLE_TEMPLATES]) && $columnUserId !== null) {
                $templateQuery = $this->scopeByOwner(OcrTemplate::withTrashed(), $subject['owner_type'], $columnUserId);
                $forceDeleteCount = $templateQuery->forceDelete();
                $deleted['templates'] = is_int($forceDeleteCount) ? $forceDeleteCount : 0;
            }

            if (isset($available[self::TABLE_SAVED_PROMPTS]) && $columnUserId !== null) {
                $deleted['saved_prompts'] = OcrSavedPrompt::query()
                    ->where('user_id', $columnUserId)
                    ->delete();
            }

            if (isset($available[self::TABLE_AUDIT_LOGS]) && $columnUserId !== null) {
                $auditQuery = $this->auditLogsQuery($subject['owner_type'], $columnUserId);

                foreach ($auditQuery->lazyById(200) as $entry) {
                    if ($anonymizeAuditLogs) {
                        if ($entry->anonymizeForGdpr()) {
                            $auditLogsAnonymized++;
                        }
                    } else {
                        if ($entry->forceDeleteForGdpr() === true) {
                            $auditLogsDeleted++;
                        }
                    }
                }
            }
        });

        // Remove stored files only after the DB transaction commits successfully.
        $filesDeleted = $this->deleteStoredFiles($filesToDelete);

        return [
            'user_id' => $subject['user_id'],
            'owner_type' => $subject['owner_type'],
            'audit_logs_anonymized' => $auditLogsAnonymized,
            'audit_logs_deleted' => $auditLogsDeleted,
            'deleted' => $deleted,
            'extractions_unlinked' => $extractionsUnlinked,
            'files_deleted' => $filesDeleted,
            'skipped_tables' => $skipped,
        ];
    }

    /**
     * Export all records owned by or referencing the given user subject.
     *
     * @return array{
     *     user_id: string,
     *     owner_type: ?string,
     *     exported_at: string,
     *     documents: list<array<string, mixed>>,
     *     templates: list<array<string, mixed>>,
     *     saved_prompts: list<array<string, mixed>>,
     *     batches: list<array<string, mixed>>,
     *     extractions: list<array<string, mixed>>,
     *     dossiers: list<array<string, mixed>>,
     *     drop_links: list<array<string, mixed>>,
     *     date_triggers: list<array<string, mixed>>,
     *     audit_logs: list<array<string, mixed>>,
     *     skipped_tables: list<string>
     * }
     */
    public function exportUserData(
        Authenticatable|string|int $user,
        ?string $ownerType = null,
    ): array {
        $subject = $this->resolveSubject($user, $ownerType);
        $tables = $this->detectTables();
        $available = $tables['available'];
        $columnUserId = $subject['column_user_id'];

        $dossiers = [];
        $ownedDossierIds = [];
        if (isset($available[self::TABLE_DOSSIERS]) && $columnUserId !== null) {
            $models = $this->scopeByOwner(OcrDossier::query(), $subject['owner_type'], $columnUserId)->get();
            foreach ($models as $model) {
                $ownedDossierIds[] = $model->id;
                $dossiers[] = $model->toArray();
            }
        }

        $batches = [];
        $ownedBatchIds = [];
        if (isset($available[self::TABLE_BATCHES]) && $columnUserId !== null) {
            $models = $this->scopeByOwner(OcrBatch::query(), $subject['owner_type'], $columnUserId)->get();
            foreach ($models as $model) {
                $ownedBatchIds[] = $model->id;
                $batches[] = $model->toArray();
            }
        }

        $documents = [];
        $ownedDocumentIds = [];
        if (isset($available[self::TABLE_DOCUMENTS]) && $columnUserId !== null) {
            $models = $this->documentsQuery($subject['owner_type'], $columnUserId, $ownedDossierIds)->get();
            foreach ($models as $model) {
                $ownedDocumentIds[] = $model->id;
                $documents[] = $model->toArray();
            }
        }

        $ownedDocumentIdMap = array_fill_keys($ownedDocumentIds, true);
        $ownedBatchIdMap = array_fill_keys($ownedBatchIds, true);

        $extractions = [];
        $ownedExtractionIds = [];
        if (isset($available[self::TABLE_EXTRACTIONS]) && $columnUserId !== null) {
            $models = $this->allRelatedExtractionsQuery($columnUserId, $ownedDocumentIds, $ownedBatchIds)->get();
            foreach ($models as $model) {
                $isOwned = isset($ownedDocumentIdMap[$model->document_id])
                    || ($model->batch_id !== null && isset($ownedBatchIdMap[$model->batch_id]));

                if ($isOwned) {
                    $ownedExtractionIds[] = $model->id;
                    $extractions[] = $model->toArray();
                } else {
                    $extractions[] = $this->serializeRelatedExtractionMetadata($model, $columnUserId);
                }
            }
        }

        $templates = [];
        if (isset($available[self::TABLE_TEMPLATES]) && $columnUserId !== null) {
            foreach ($this->scopeByOwner(OcrTemplate::withTrashed(), $subject['owner_type'], $columnUserId)->get() as $model) {
                $templates[] = $model->toArray();
            }
        }

        $savedPrompts = [];
        if (isset($available[self::TABLE_SAVED_PROMPTS]) && $columnUserId !== null) {
            foreach (OcrSavedPrompt::query()->where('user_id', $columnUserId)->get() as $model) {
                $savedPrompts[] = $model->toArray();
            }
        }

        $dropLinks = [];
        if (isset($available[self::TABLE_DROP_LINKS]) && $columnUserId !== null) {
            $ownedDropLinkIds = [];
            foreach ($this->ownedDropLinksQuery($subject['owner_type'], $columnUserId, $ownedBatchIds)->get() as $model) {
                $ownedDropLinkIds[$model->id] = true;
                $dropLinks[] = $model->toArray();
            }

            foreach ($this->nonOwnedCreatedDropLinksQuery($subject['owner_type'], $columnUserId)->get() as $model) {
                if (isset($ownedDropLinkIds[$model->id])) {
                    continue;
                }

                $dropLinks[] = [
                    'id' => $model->id,
                    'created_by_user_id' => $model->created_by_user_id,
                    'expires_at' => $model->expires_at->toIso8601String(),
                    'created_at' => $model->created_at?->toIso8601String(),
                    'updated_at' => $model->updated_at?->toIso8601String(),
                    'is_creator' => true,
                ];
            }
        }

        $dateTriggers = [];
        if (isset($available[self::TABLE_DATE_TRIGGERS]) && $columnUserId !== null) {
            foreach ($this->dateTriggersQuery($subject['owner_type'], $columnUserId, $ownedDocumentIds, $ownedExtractionIds)->get() as $model) {
                $dateTriggers[] = $model->toArray();
            }
        }

        $auditLogs = [];
        if (isset($available[self::TABLE_AUDIT_LOGS]) && $columnUserId !== null) {
            foreach ($this->auditLogsQuery($subject['owner_type'], $columnUserId)->get() as $model) {
                $auditLogs[] = $model->toArray();
            }
        }

        return [
            'user_id' => $subject['user_id'],
            'owner_type' => $subject['owner_type'],
            'exported_at' => CarbonImmutable::now()->utc()->toIso8601String(),
            'documents' => $documents,
            'templates' => $templates,
            'saved_prompts' => $savedPrompts,
            'batches' => $batches,
            'extractions' => $extractions,
            'dossiers' => $dossiers,
            'drop_links' => $dropLinks,
            'date_triggers' => $dateTriggers,
            'audit_logs' => $auditLogs,
            'skipped_tables' => $tables['skipped'],
        ];
    }

    /**
     * @return array{user_id: string, column_user_id: string|int|null, owner_type: ?string}
     */
    private function resolveSubject(Authenticatable|string|int $user, ?string $explicitOwnerType): array
    {
        if ($user instanceof Authenticatable) {
            $rawId = $user->getAuthIdentifier();
            if (! is_string($rawId) && ! is_int($rawId)) {
                throw new InvalidArgumentException('Authenticated user identifier must be a string or integer.');
            }

            $userId = trim((string) $rawId);
            $ownerType = $explicitOwnerType !== null && trim($explicitOwnerType) !== ''
                ? trim($explicitOwnerType)
                : ($user instanceof Model ? $user->getMorphClass() : $user::class);
        } else {
            $userId = trim((string) $user);
            $trimmedExplicit = $explicitOwnerType !== null ? trim($explicitOwnerType) : '';
            $trimmedDefault = $this->defaultOwnerType !== null ? trim($this->defaultOwnerType) : '';

            $ownerType = $trimmedExplicit !== ''
                ? $trimmedExplicit
                : ($trimmedDefault !== '' ? $trimmedDefault : null);

            if ($ownerType === null && $this->isMultiTenantMode()) {
                throw new InvalidArgumentException(
                    'An Authenticatable model or explicit $ownerType is required when multi_tenant mode is enabled.',
                );
            }
        }

        if ($userId === '') {
            throw new InvalidArgumentException('GDPR subject identifier must not be empty.');
        }

        return [
            'user_id' => $userId,
            'column_user_id' => $this->normalizeIdentifierForColumn($userId),
            'owner_type' => $ownerType,
        ];
    }

    private function normalizeIdentifierForColumn(string $userId): string|int|null
    {
        if (Facade::getFacadeApplication() === null) {
            return $userId;
        }

        $morphKeyType = OcrSchema::morphKeyType();
        if ($morphKeyType === 'id') {
            return ctype_digit($userId) ? (int) $userId : null;
        }

        return $userId;
    }

    private function isMultiTenantMode(): bool
    {
        if (Facade::getFacadeApplication() === null) {
            return false;
        }

        try {
            return (bool) config('ocr.templates.multi_tenant', false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array{available: array<string, true>, skipped: list<string>}
     */
    private function detectTables(): array
    {
        $allTables = [
            self::TABLE_DOCUMENTS,
            self::TABLE_TEMPLATES,
            self::TABLE_SAVED_PROMPTS,
            self::TABLE_BATCHES,
            self::TABLE_EXTRACTIONS,
            self::TABLE_DOSSIERS,
            self::TABLE_DROP_LINKS,
            self::TABLE_DATE_TRIGGERS,
            self::TABLE_AUDIT_LOGS,
        ];

        $available = [];
        $skipped = [];

        if (Facade::getFacadeApplication() === null) {
            return ['available' => [], 'skipped' => $allTables];
        }

        $connection = OcrSchema::connection();
        $schema = Schema::connection($connection);

        foreach ($allTables as $table) {
            try {
                if ($schema->hasTable($table)) {
                    $available[$table] = true;
                } else {
                    $skipped[] = $table;
                }
            } catch (\Throwable $e) {
                if ($this->isMissingTableException($e)) {
                    $skipped[] = $table;

                    continue;
                }

                throw $e;
            }
        }

        return ['available' => $available, 'skipped' => $skipped];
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

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function scopeByOwner(Builder $query, ?string $ownerType, string|int $columnUserId): Builder
    {
        return $query->where(static function (Builder $nested) use ($ownerType, $columnUserId): void {
            if ($ownerType !== null) {
                $nested->where('owner_type', $ownerType)
                    ->where('owner_id', $columnUserId);
            } else {
                $nested->where('owner_id', $columnUserId);
            }
        });
    }

    /**
     * @param  list<string>  $ownedDossierIds
     * @return Builder<OcrDocument>
     */
    private function documentsQuery(?string $ownerType, string|int|null $columnUserId, array $ownedDossierIds): Builder
    {
        return OcrDocument::query()->where(static function (Builder $nested) use ($ownerType, $columnUserId, $ownedDossierIds): void {
            $hasCondition = false;

            if ($columnUserId !== null) {
                $nested->where(static function (Builder $owner) use ($ownerType, $columnUserId): void {
                    if ($ownerType !== null) {
                        $owner->where('owner_type', $ownerType)
                            ->where('owner_id', $columnUserId);
                    } else {
                        $owner->where('owner_id', $columnUserId);
                    }
                });
                $hasCondition = true;
            }

            if ($ownedDossierIds !== []) {
                $hasCondition
                    ? $nested->orWhereIn('dossier_id', $ownedDossierIds)
                    : $nested->whereIn('dossier_id', $ownedDossierIds);
            }
        });
    }

    /**
     * @param  list<string>  $ownedDocumentIds
     * @param  list<string>  $ownedBatchIds
     * @return Builder<OcrExtraction>
     */
    private function ownedExtractionsQuery(array $ownedDocumentIds, array $ownedBatchIds): Builder
    {
        return OcrExtraction::query()->where(static function (Builder $nested) use ($ownedDocumentIds, $ownedBatchIds): void {
            $hasCondition = false;

            if ($ownedDocumentIds !== []) {
                $nested->whereIn('document_id', $ownedDocumentIds);
                $hasCondition = true;
            }

            if ($ownedBatchIds !== []) {
                $hasCondition
                    ? $nested->orWhereIn('batch_id', $ownedBatchIds)
                    : $nested->whereIn('batch_id', $ownedBatchIds);
            }
        });
    }

    /**
     * @param  list<string>  $ownedDocumentIds
     * @param  list<string>  $ownedBatchIds
     * @return Builder<OcrExtraction>
     */
    private function allRelatedExtractionsQuery(string|int|null $columnUserId, array $ownedDocumentIds, array $ownedBatchIds): Builder
    {
        return OcrExtraction::query()->where(static function (Builder $nested) use ($columnUserId, $ownedDocumentIds, $ownedBatchIds): void {
            $hasCondition = false;

            if ($ownedDocumentIds !== []) {
                $nested->whereIn('document_id', $ownedDocumentIds);
                $hasCondition = true;
            }

            if ($ownedBatchIds !== []) {
                $hasCondition
                    ? $nested->orWhereIn('batch_id', $ownedBatchIds)
                    : $nested->whereIn('batch_id', $ownedBatchIds);
                $hasCondition = true;
            }

            if ($columnUserId !== null) {
                $userColumnsScope = static function (Builder $userCols) use ($columnUserId): void {
                    $userCols->where('locked_by_user_id', $columnUserId)
                        ->orWhere('committed_by_user_id', $columnUserId)
                        ->orWhere('approved_by_user_id', $columnUserId);
                };

                $hasCondition
                    ? $nested->orWhere($userColumnsScope)
                    : $nested->where($userColumnsScope);
            }
        });
    }

    /**
     * Null out user references on other subjects' extractions without deleting their business records.
     */
    private function unlinkUserFromOtherExtractions(string|int $columnUserId): int
    {
        $distinctCount = OcrExtraction::query()
            ->where(static function (Builder $nested) use ($columnUserId): void {
                $nested->where('locked_by_user_id', $columnUserId)
                    ->orWhere('committed_by_user_id', $columnUserId)
                    ->orWhere('approved_by_user_id', $columnUserId);
            })
            ->count();

        if ($distinctCount === 0) {
            return 0;
        }

        foreach (['locked_by_user_id', 'committed_by_user_id', 'approved_by_user_id'] as $column) {
            OcrExtraction::query()
                ->where($column, $columnUserId)
                ->update([$column => null]);
        }

        return $distinctCount;
    }

    /**
     * Export only the subject's own action metadata for extractions owned by another owner/tenant.
     *
     * @return array{
     *     id: string,
     *     status: string,
     *     created_at: ?string,
     *     updated_at: ?string,
     *     locked_at: ?string,
     *     approved_at: ?string,
     *     was_locked_by_user: bool,
     *     was_committed_by_user: bool,
     *     was_approved_by_user: bool
     * }
     */
    private function serializeRelatedExtractionMetadata(OcrExtraction $model, string|int $columnUserId): array
    {
        $userIdStr = (string) $columnUserId;

        return [
            'id' => $model->id,
            'status' => $model->status->value,
            'created_at' => $model->created_at?->toIso8601String(),
            'updated_at' => $model->updated_at?->toIso8601String(),
            'locked_at' => $model->locked_at?->toIso8601String(),
            'approved_at' => $model->approved_at?->toIso8601String(),
            'was_locked_by_user' => $model->locked_by_user_id !== null && (string) $model->locked_by_user_id === $userIdStr,
            'was_committed_by_user' => $model->committed_by_user_id !== null && (string) $model->committed_by_user_id === $userIdStr,
            'was_approved_by_user' => $model->approved_by_user_id !== null && (string) $model->approved_by_user_id === $userIdStr,
        ];
    }

    /**
     * @param  list<string>  $ownedBatchIds
     * @return Builder<OcrDropLink>
     */
    private function ownedDropLinksQuery(?string $ownerType, string|int|null $columnUserId, array $ownedBatchIds): Builder
    {
        return OcrDropLink::query()->where(static function (Builder $nested) use ($ownerType, $columnUserId, $ownedBatchIds): void {
            $hasCondition = false;

            if ($columnUserId !== null) {
                $nested->where(static function (Builder $owner) use ($ownerType, $columnUserId): void {
                    if ($ownerType !== null) {
                        $owner->where('owner_type', $ownerType)
                            ->where('owner_id', $columnUserId);
                    } else {
                        $owner->where('owner_id', $columnUserId);
                    }
                });
                $hasCondition = true;
            }

            if ($ownedBatchIds !== []) {
                $hasCondition
                    ? $nested->orWhereIn('batch_id', $ownedBatchIds)
                    : $nested->whereIn('batch_id', $ownedBatchIds);
            }
        });
    }

    /**
     * @return Builder<OcrDropLink>
     */
    private function nonOwnedCreatedDropLinksQuery(?string $ownerType, string|int $columnUserId): Builder
    {
        return OcrDropLink::query()->where(static function (Builder $nested) use ($ownerType, $columnUserId): void {
            $nested->where('created_by_user_id', $columnUserId);

            if ($ownerType !== null) {
                $nested->where(static function (Builder $typeScope) use ($ownerType): void {
                    $typeScope->where('owner_type', $ownerType)
                        ->orWhereNull('owner_type');
                });
            }
        });
    }

    /**
     * @param  list<string>  $ownedDocumentIds
     * @param  list<string>  $ownedExtractionIds
     * @return Builder<OcrDateTrigger>
     */
    private function dateTriggersQuery(
        ?string $ownerType,
        string|int|null $columnUserId,
        array $ownedDocumentIds,
        array $ownedExtractionIds,
    ): Builder {
        return OcrDateTrigger::query()->where(static function (Builder $nested) use ($ownerType, $columnUserId, $ownedDocumentIds, $ownedExtractionIds): void {
            $hasCondition = false;

            if ($columnUserId !== null) {
                $nested->where(static function (Builder $owner) use ($ownerType, $columnUserId): void {
                    if ($ownerType !== null) {
                        $owner->where('owner_type', $ownerType)
                            ->where('owner_id', $columnUserId);
                    } else {
                        $owner->where('owner_id', $columnUserId);
                    }
                });
                $hasCondition = true;
            }

            if ($ownedDocumentIds !== []) {
                $hasCondition
                    ? $nested->orWhereIn('document_id', $ownedDocumentIds)
                    : $nested->whereIn('document_id', $ownedDocumentIds);
                $hasCondition = true;
            }

            if ($ownedExtractionIds !== []) {
                $hasCondition
                    ? $nested->orWhereIn('extraction_id', $ownedExtractionIds)
                    : $nested->whereIn('extraction_id', $ownedExtractionIds);
            }
        });
    }

    /**
     * @return Builder<OcrAuditLog>
     */
    private function auditLogsQuery(?string $ownerType, string|int $columnUserId): Builder
    {
        return OcrAuditLog::query()->where(static function (Builder $nested) use ($ownerType, $columnUserId): void {
            $nested->where(static function (Builder $userScope) use ($ownerType, $columnUserId): void {
                $userScope->where('user_id', $columnUserId);
                if ($ownerType !== null) {
                    $userScope->where(static function (Builder $typeScope) use ($ownerType): void {
                        $typeScope->where('owner_type', $ownerType)
                            ->orWhereNull('owner_type');
                    });
                }
            })->orWhere(static function (Builder $owner) use ($ownerType, $columnUserId): void {
                if ($ownerType !== null) {
                    $owner->where('owner_type', $ownerType)
                        ->where('owner_id', $columnUserId);
                } else {
                    $owner->where('owner_id', $columnUserId);
                }
            });
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return list<string>
     */
    private function collectIds(Builder $query): array
    {
        $ids = [];

        foreach ($query->pluck('id') as $rawId) {
            if (is_string($rawId) && $rawId !== '') {
                $ids[] = $rawId;
            }
        }

        return $ids;
    }

    /**
     * @param  list<array{disk: string, path: string}>  $files
     */
    private function deleteStoredFiles(array $files): int
    {
        if ($files === [] || Facade::getFacadeApplication() === null) {
            return 0;
        }

        $seen = [];
        $deletedCount = 0;

        foreach ($files as $file) {
            $key = $file['disk']."\0".$file['path'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $disk = Storage::disk($file['disk']);
            if ($disk->exists($file['path']) && $disk->delete($file['path'])) {
                $deletedCount++;
            }
        }

        return $deletedCount;
    }

    private function isSafeRelativePath(string $path): bool
    {
        $trimmed = trim($path);

        return $trimmed !== ''
            && ! str_contains($trimmed, "\0")
            && ! str_contains($trimmed, '..')
            && ! str_contains($trimmed, '://');
    }
}
