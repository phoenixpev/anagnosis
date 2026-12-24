<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Storage;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\RetentionPolicy;
use Phoenixpev\Anagnosis\Models\OcrDocument;

/**
 * Tier 3 scan workspace backed by OcrDocument when package document tables are migrated.
 * Page previews delegate cleanly to the CacheWorkspaceStore.
 *
 * @api
 */
final class DatabaseWorkspaceStore implements WorkspaceStore
{
    /** @var list<string> */
    private const array COLUMN_KEYS = [
        'scanId',
        'ownerType',
        'ownerId',
        'originalFilename',
        'mimeType',
        'fileHash',
        'disk',
        'originalPath',
        'redactedPath',
        'searchablePdfPath',
        'pageCount',
        'retentionPolicy',
    ];

    /** @var array<string, bool> */
    private array $documentsTableCache = [];

    public function __construct(
        private readonly CacheWorkspaceStore $previewStore,
    ) {}

    /**
     * Reset per-connection table existence cache (Octane-safe).
     */
    public function flush(): void
    {
        $this->documentsTableCache = [];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function putScan(string $scanId, array $meta, ?OcrResult $result = null): void
    {
        if (! $this->hasDocumentsTable() || ! Str::isUuid($scanId)) {
            $this->previewStore->putScan($scanId, $meta, $result);

            return;
        }

        $retentionValue = is_string($meta['retentionPolicy'] ?? null)
            ? $meta['retentionPolicy']
            : RetentionPolicy::Ephemeral->value;
        $retention = RetentionPolicy::tryFrom($retentionValue) ?? RetentionPolicy::Ephemeral;

        $metadata = [
            'status' => $meta['status'] ?? 'pending',
            'progress' => $meta['progress'] ?? null,
            'sessionId' => $meta['sessionId'] ?? null,
            'driver' => $meta['driver'] ?? null,
            'profile' => $meta['profile'] ?? null,
            'targetKey' => $meta['targetKey'] ?? null,
            'passwordRequired' => (bool) ($meta['passwordRequired'] ?? false),
            'createdAt' => $meta['createdAt'] ?? (new \DateTimeImmutable)->format(\DateTimeInterface::ATOM),
            'redactionZones' => is_array($meta['redactionZones'] ?? null) ? $meta['redactionZones'] : [],
            'redactedPreviews' => is_array($meta['redactedPreviews'] ?? null) ? $meta['redactedPreviews'] : [],
            'preprocessedPreviews' => is_array($meta['preprocessedPreviews'] ?? null) ? $meta['preprocessedPreviews'] : [],
            'piiFindings' => is_array($meta['piiFindings'] ?? null) ? $meta['piiFindings'] : [],
            'extraPaths' => is_array($meta['extraPaths'] ?? null) ? $meta['extraPaths'] : [],
            'templateProvenance' => is_array($meta['templateProvenance'] ?? null) ? $meta['templateProvenance'] : [],
            'zeroServerImage' => (bool) ($meta['zeroServerImage'] ?? false),
        ];

        foreach ($meta as $key => $value) {
            if (! in_array($key, self::COLUMN_KEYS, true) && ! array_key_exists($key, $metadata)) {
                $metadata[$key] = $value;
            }
        }

        $attributes = [
            'owner_type' => is_string($meta['ownerType'] ?? null) ? $meta['ownerType'] : null,
            'owner_id' => $this->nullableScalarString($meta['ownerId'] ?? null),
            'original_filename' => is_string($meta['originalFilename'] ?? null) ? $meta['originalFilename'] : 'document',
            'mime_type' => is_string($meta['mimeType'] ?? null) ? $meta['mimeType'] : 'application/octet-stream',
            'disk' => is_string($meta['disk'] ?? null) ? $meta['disk'] : $this->defaultTempDisk(),
            'original_path' => is_string($meta['originalPath'] ?? null) ? $meta['originalPath'] : null,
            'redacted_path' => is_string($meta['redactedPath'] ?? null) ? $meta['redactedPath'] : null,
            'searchable_pdf_path' => is_string($meta['searchablePdfPath'] ?? null) ? $meta['searchablePdfPath'] : null,
            'retention_policy' => $retention,
            'file_hash' => is_string($meta['fileHash'] ?? null) ? $meta['fileHash'] : ($result->fileHash ?? ''),
            'page_count' => is_int($meta['pageCount'] ?? null)
                ? max(0, $meta['pageCount'])
                : ($result !== null ? count($result->pages) : 0),
            'metadata' => $metadata,
        ];

        if ($result !== null) {
            $attributes['average_confidence'] = $result->averageConfidence;
            $attributes['extracted_text'] = $result->text;
            $attributes['extracted_markdown'] = $result->markdown;
            $attributes['result_payload'] = $result->toArray();
        }

        OcrDocument::query()->updateOrCreate(
            ['id' => $scanId],
            $attributes,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getMeta(string $scanId): ?array
    {
        if (! $this->hasDocumentsTable() || ! Str::isUuid($scanId)) {
            return $this->previewStore->getMeta($scanId);
        }

        $document = OcrDocument::query()->find($scanId);

        if (! $document instanceof OcrDocument) {
            return null;
        }

        $metadata = is_array($document->metadata) ? $document->metadata : [];

        $rehydrated = [
            'scanId' => $document->id,
            'status' => $metadata['status'] ?? 'completed',
            'progress' => $metadata['progress'] ?? null,
            'ownerType' => $document->owner_type,
            'ownerId' => $document->owner_id !== null ? (string) $document->owner_id : null,
            'sessionId' => is_string($metadata['sessionId'] ?? null) ? $metadata['sessionId'] : null,
            'originalFilename' => $document->original_filename,
            'mimeType' => $document->mime_type,
            'fileHash' => $document->file_hash,
            'disk' => $document->disk,
            'originalPath' => $document->original_path,
            'redactedPath' => $document->redacted_path,
            'searchablePdfPath' => $document->searchable_pdf_path,
            'extraPaths' => is_array($metadata['extraPaths'] ?? null) ? $metadata['extraPaths'] : [],
            'pageCount' => $document->page_count,
            'driver' => is_string($metadata['driver'] ?? null) ? $metadata['driver'] : null,
            'profile' => is_string($metadata['profile'] ?? null) ? $metadata['profile'] : null,
            'targetKey' => is_string($metadata['targetKey'] ?? null) ? $metadata['targetKey'] : null,
            'retentionPolicy' => $document->retention_policy->value,
            'passwordRequired' => (bool) ($metadata['passwordRequired'] ?? false),
            'zeroServerImage' => (bool) ($metadata['zeroServerImage'] ?? false),
            'piiFindings' => is_array($metadata['piiFindings'] ?? null) ? $metadata['piiFindings'] : [],
            'templateProvenance' => is_array($metadata['templateProvenance'] ?? null) ? $metadata['templateProvenance'] : [],
            'redactionZones' => is_array($metadata['redactionZones'] ?? null) ? $metadata['redactionZones'] : [],
            'redactedPreviews' => is_array($metadata['redactedPreviews'] ?? null) ? $metadata['redactedPreviews'] : [],
            'preprocessedPreviews' => is_array($metadata['preprocessedPreviews'] ?? null) ? $metadata['preprocessedPreviews'] : [],
            'createdAt' => is_string($metadata['createdAt'] ?? null)
                ? $metadata['createdAt']
                : $document->created_at?->toIso8601String(),
        ];

        foreach ($metadata as $key => $value) {
            if (is_string($key) && ! array_key_exists($key, $rehydrated)) {
                $rehydrated[$key] = $value;
            }
        }

        return $rehydrated;
    }

    public function getResult(string $scanId): ?OcrResult
    {
        if (! $this->hasDocumentsTable() || ! Str::isUuid($scanId)) {
            return $this->previewStore->getResult($scanId);
        }

        $document = OcrDocument::query()->find($scanId);

        if (! $document instanceof OcrDocument || ! is_array($document->result_payload)) {
            return null;
        }

        return OcrResult::fromArray($document->result_payload);
    }

    public function updateResult(string $scanId, OcrResult $result): void
    {
        if (! $this->hasDocumentsTable() || ! Str::isUuid($scanId)) {
            $this->previewStore->updateResult($scanId, $result);

            return;
        }

        $document = OcrDocument::query()->find($scanId);

        if (! $document instanceof OcrDocument) {
            return;
        }

        $document->fill([
            'page_count' => count($result->pages),
            'average_confidence' => $result->averageConfidence,
            'extracted_text' => $result->text,
            'extracted_markdown' => $result->markdown,
            'result_payload' => $result->toArray(),
        ]);

        if ($result->fileHash !== '') {
            $document->file_hash = $result->fileHash;
        }

        $document->save();
    }

    public function putPagePreview(
        string $scanId,
        int $page,
        string $disk,
        string $path,
        string $mimeType,
        int $widthPx,
        int $heightPx,
        bool $redacted = false,
    ): void {
        $this->previewStore->putPagePreview($scanId, $page, $disk, $path, $mimeType, $widthPx, $heightPx, $redacted);
    }

    /**
     * @return array{disk: string, path: string, mimeType: string, widthPx: int, heightPx: int, redacted: bool}|null
     */
    public function getPagePreview(string $scanId, int $page): ?array
    {
        return $this->previewStore->getPagePreview($scanId, $page);
    }

    public function deleteScan(string $scanId): void
    {
        if ($this->hasDocumentsTable() && Str::isUuid($scanId)) {
            OcrDocument::query()->whereKey($scanId)->delete();
        }

        $this->previewStore->deleteScan($scanId);
    }

    private function hasDocumentsTable(): bool
    {
        $connection = config('ocr.database.connection');
        $connName = is_string($connection) && $connection !== '' ? $connection : null;
        $defaultConnection = config('database.default');
        $cacheKey = $connName ?? (is_string($defaultConnection) && $defaultConnection !== '' ? $defaultConnection : '__default__');

        if (array_key_exists($cacheKey, $this->documentsTableCache)) {
            return $this->documentsTableCache[$cacheKey];
        }

        try {
            $exists = Schema::connection($connName)->hasTable('ocr_documents');
            $this->documentsTableCache[$cacheKey] = $exists;

            return $exists;
        } catch (\Throwable) {
            return false;
        }
    }

    private function defaultTempDisk(): string
    {
        $disk = config('ocr.storage.temp_disk', 'local');

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }

    private function nullableScalarString(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return null;
    }
}
