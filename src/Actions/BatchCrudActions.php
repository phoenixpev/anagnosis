<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Enums\BatchStatus;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrBatch;
use Phoenixpev\Anagnosis\Models\OcrBatch;

/**
 * Owner-scoped CRUD actions for multi-document OCR batches including simplex-to-duplex collation.
 */
final class BatchCrudActions
{
    public function __construct(
        private readonly ?WorkspaceStore $workspaceStore = null,
    ) {}
    /**
     * @return Collection<int, OcrBatch>
     */
    public function index(?Authenticatable $user = null): Collection
    {
        $owner = $this->requireOwner($user);

        return $this->scopedQuery($owner)
            ->latest('created_at')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function store(array $attributes, ?Authenticatable $user = null): OcrBatch
    {
        $owner = $this->requireOwner($user);
        [$ownerType, $ownerId] = $this->ownerColumns($owner);

        $scanIds = $this->normalizeStringList($attributes['scan_ids'] ?? null);
        if ($scanIds !== []) {
            $this->assertScansOwned($scanIds, $owner, $user);
        }
        $driver = is_string($attributes['driver'] ?? null) && trim($attributes['driver']) !== ''
            ? trim($attributes['driver'])
            : (is_string(config('ocr.default')) ? (string) config('ocr.default') : 'tesseract');
        $profile = is_string($attributes['profile'] ?? null) && trim($attributes['profile']) !== ''
            ? trim($attributes['profile'])
            : (is_string(config('ocr.default_profile')) ? (string) config('ocr.default_profile') : 'balanced');
        $targetKey = is_string($attributes['target_key'] ?? null) && trim($attributes['target_key']) !== ''
            ? trim($attributes['target_key'])
            : null;
        $metadata = is_array($attributes['metadata'] ?? null) ? $this->stringKeyedArray($attributes['metadata']) : [];
        if ($scanIds !== []) {
            $metadata['scan_ids'] = $scanIds;
        }

        $batch = new OcrBatch([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'status' => $scanIds !== [] ? BatchStatus::Processing : BatchStatus::Pending,
            'total_files' => count($scanIds),
            'processed_files' => 0,
            'failed_files' => 0,
            'target_key' => $targetKey,
            'metadata' => $metadata,
        ]);
        $batch->save();

        if ($scanIds !== []) {
            $userId = $user?->getAuthIdentifier();
            dispatch(new ProcessOcrBatch(
                batchId: $batch->id,
                scanIds: $scanIds,
                driver: $driver,
                profile: $profile,
                targetKey: $targetKey,
                userId: is_string($userId) || is_int($userId) ? (string) $userId : null,
            ));
        }

        return $batch;
    }

    public function show(string $batchId, ?Authenticatable $user = null): OcrBatch
    {
        $batch = $this->findOwned($batchId, $user);
        $batch->loadMissing('extractions');

        return $batch;
    }

    public function destroy(string $batchId, ?Authenticatable $user = null): void
    {
        $batch = $this->findOwned($batchId, $user);
        $batch->delete();
    }

    /**
     * Interleave simplex-scanned odd fronts and reversed even backs into natural duplex order.
     *
     * @param  list<string>  $frontOrder
     * @param  list<string>  $backOrder
     * @return array{batch: OcrBatch, collated_order: list<string>}
     */
    public function collateDuplex(
        string $batchId,
        array $frontOrder = [],
        array $backOrder = [],
        ?Authenticatable $user = null,
    ): array {
        $batch = $this->findOwned($batchId, $user);
        $fronts = array_values(array_filter(array_map('trim', $frontOrder), static fn (string $s): bool => $s !== ''));
        $backs = array_values(array_filter(array_map('trim', $backOrder), static fn (string $s): bool => $s !== ''));

        if ($fronts === [] && $backs === []) {
            $metadata = is_array($batch->metadata) ? $batch->metadata : [];
            $existingIds = $this->normalizeStringList($metadata['scan_ids'] ?? null);

            if ($existingIds === []) {
                foreach ($batch->extractions()->orderBy('created_at')->orderBy('id')->pluck('id') as $rawId) {
                    if (is_string($rawId) && $rawId !== '') {
                        $existingIds[] = $rawId;
                    }
                }
            }

            $half = (int) ceil(count($existingIds) / 2);
            $fronts = array_slice($existingIds, 0, $half);
            $backs = array_slice($existingIds, $half);
        }

        // Simplex scanner back stacks emerge in reverse page order.
        $reversedBacks = array_reverse($backs);
        $collated = [];
        $max = max(count($fronts), count($reversedBacks));

        for ($i = 0; $i < $max; $i++) {
            if (isset($fronts[$i])) {
                $collated[] = $fronts[$i];
            }
            if (isset($reversedBacks[$i])) {
                $collated[] = $reversedBacks[$i];
            }
        }

        $metadata = is_array($batch->metadata) ? $batch->metadata : [];
        $metadata['collated_order'] = $collated;
        $metadata['duplex_collated'] = true;
        $metadata['collated_at'] = now()->toIso8601String();
        $batch->metadata = $metadata;
        $batch->save();

        return [
            'batch' => $batch,
            'collated_order' => $collated,
        ];
    }

    private function findOwned(string $batchId, ?Authenticatable $user): OcrBatch
    {
        $owner = $this->requireOwner($user);

        if (! Str::isUuid($batchId)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.batch_not_found'),
                errorCode: 'batch_not_found',
                httpStatus: 404,
            );
        }

        $batch = $this->scopedQuery($owner)
            ->whereKey($batchId)
            ->first();

        if (! $batch instanceof OcrBatch) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.batch_not_found'),
                errorCode: 'batch_not_found',
                httpStatus: 404,
            );
        }

        return $batch;
    }

    /**
     * @return Builder<OcrBatch>
     */
    private function scopedQuery(?Model $owner): Builder
    {
        $query = OcrBatch::query();
        [$ownerType, $ownerId] = $this->ownerColumns($owner);

        if ($ownerType !== null && $ownerId !== null) {
            $query->where('owner_type', $ownerType)->where('owner_id', $ownerId);
        } else {
            $query->whereNull('owner_type')->whereNull('owner_id');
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

    /**
     * Prevent users from enqueueing another tenant's scan IDs inside a batch.
     *
     * @param  list<string>  $scanIds
     */
    private function assertScansOwned(array $scanIds, ?Model $owner, ?Authenticatable $user): void
    {
        if ($this->workspaceStore === null) {
            return;
        }

        [$expectedType, $expectedId] = $this->ownerColumns($owner);
        $userId = $user?->getAuthIdentifier();
        $userIdStr = is_string($userId) || is_int($userId) ? (string) $userId : null;
        $userType = $user instanceof Model ? $user->getMorphClass() : null;

        foreach ($scanIds as $scanId) {
            $meta = $this->workspaceStore->getMeta($scanId);
            if ($meta === null) {
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                    errorCode: 'scan_not_found',
                    httpStatus: 404,
                );
            }

            $metaOwnerId = $meta['ownerId'] ?? null;
            $metaOwnerType = is_string($meta['ownerType'] ?? null) && $meta['ownerType'] !== '' ? $meta['ownerType'] : null;
            $hasOwner = (is_string($metaOwnerId) && $metaOwnerId !== '') || is_int($metaOwnerId);

            if (! $hasOwner) {
                if ($user !== null) {
                    throw new OcrException((string) __('anagnosis::ocr.errors.forbidden'), 'forbidden', 403);
                }

                continue;
            }

            $actualId = (string) $metaOwnerId;
            $matchesOwner = $expectedId !== null
                && hash_equals($actualId, (string) $expectedId)
                && ($metaOwnerType === null || $expectedType === null || hash_equals($metaOwnerType, $expectedType));
            $matchesUser = $userIdStr !== null
                && hash_equals($actualId, $userIdStr)
                && ($metaOwnerType === null || $userType === null || hash_equals($metaOwnerType, $userType));

            if (! $matchesOwner && ! $matchesUser) {
                throw new OcrException((string) __('anagnosis::ocr.errors.forbidden'), 'forbidden', 403);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $list = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $list[] = trim($entry);
            }
        }

        return array_values($list);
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
