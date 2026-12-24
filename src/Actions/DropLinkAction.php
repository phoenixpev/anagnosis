<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Models\OcrDropLink;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Manages guest signed upload drop links backed by SHA-256 hashed tokens,
 * atomic upload quotas, expiration checks, and strict MIME/AV validation.
 */
final class DropLinkAction
{
    public function __construct(
        private readonly FileSecurityValidator $securityValidator = new FileSecurityValidator,
        private readonly ?WorkspaceStore $workspaceStore = null,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array{
     *     id: string,
     *     token: string,
     *     url: ?string,
     *     upload_url: ?string,
     *     target_key: ?string,
     *     max_uploads: int,
     *     upload_count: int,
     *     remaining_uploads: int,
     *     expires_at: string
     * }
     */
    public function create(array $params, ?Authenticatable $user = null): array
    {
        return $this->createLink(
            params: $params,
            user: $user,
            showWebRoute: 'ocr.drop.show',
            showApiRoute: 'api.ocr.drop.show',
            uploadWebRoute: 'ocr.drop.upload',
            uploadApiRoute: 'api.ocr.drop.upload',
            defaultMaxUploads: 5,
            maxAllowedUploads: 100,
            defaultExpiresMinutes: 1440,
            maxExpiresMinutes: 10080,
        );
    }

    /**
     * @return array{
     *     id: string,
     *     target_key: ?string,
     *     max_uploads: int,
     *     upload_count: int,
     *     remaining_uploads: int,
     *     expires_at: string,
     *     active: bool,
     *     upload_url: ?string
     * }
     */
    public function show(string $token): array
    {
        return $this->showLink(
            token: $token,
            uploadWebRoute: 'ocr.drop.upload',
            uploadApiRoute: 'api.ocr.drop.upload',
            errorPrefix: 'drop_link',
        );
    }

    /**
     * @return array{scan_id: string, status: 'queued', upload_count: int, remaining_uploads: int}
     */
    public function upload(string $token, UploadedFile $file): array
    {
        return $this->uploadFile(
            token: $token,
            file: $file,
            source: 'drop_link',
            errorPrefix: 'drop_link',
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{
     *     id: string,
     *     token: string,
     *     url: ?string,
     *     upload_url: ?string,
     *     target_key: ?string,
     *     max_uploads: int,
     *     upload_count: int,
     *     remaining_uploads: int,
     *     expires_at: string
     * }
     */
    public function createLink(
        array $params,
        ?Authenticatable $user,
        string $showWebRoute,
        string $showApiRoute,
        string $uploadWebRoute,
        string $uploadApiRoute,
        int $defaultMaxUploads,
        int $maxAllowedUploads,
        int $defaultExpiresMinutes,
        int $maxExpiresMinutes,
    ): array {
        $owner = $this->requireOwner($user);
        [$ownerType, $ownerId] = $this->ownerColumns($owner);
        $userId = $this->resolveUserId($user);

        $batchId = $this->resolveOwnedBatchId($params['batch_id'] ?? null, $ownerType, $ownerId);
        $targetKey = is_string($params['target_key'] ?? null) && trim($params['target_key']) !== ''
            ? trim($params['target_key'])
            : null;
        $maxUploads = $this->clampInt($params['max_uploads'] ?? null, $defaultMaxUploads, 1, $maxAllowedUploads);
        $expiresAt = $this->resolveExpiresAt($params, $defaultExpiresMinutes, $maxExpiresMinutes);

        $plainToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $tokenHash = hash('sha256', $plainToken);

        $link = new OcrDropLink([
            'token_hash' => $tokenHash,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'created_by_user_id' => $userId,
            'target_key' => $targetKey,
            'batch_id' => $batchId,
            'max_uploads' => $maxUploads,
            'upload_count' => 0,
            'expires_at' => $expiresAt,
        ]);
        $link->save();

        $showRoute = $this->resolveRouteName($showWebRoute, $showApiRoute);
        $uploadRoute = $this->resolveRouteName($uploadWebRoute, $uploadApiRoute);

        return [
            'id' => $link->id,
            'token' => $plainToken,
            'url' => $showRoute !== null ? URL::temporarySignedRoute($showRoute, $expiresAt, ['token' => $plainToken]) : null,
            'upload_url' => $uploadRoute !== null ? URL::temporarySignedRoute($uploadRoute, $expiresAt, ['token' => $plainToken]) : null,
            'target_key' => $link->target_key,
            'max_uploads' => $link->max_uploads,
            'upload_count' => 0,
            'remaining_uploads' => $link->max_uploads,
            'expires_at' => $link->expires_at->toIso8601String(),
        ];
    }

    /**
     * @param  'drop_link'|'handoff'  $errorPrefix
     * @return array{
     *     id: string,
     *     target_key: ?string,
     *     max_uploads: int,
     *     upload_count: int,
     *     remaining_uploads: int,
     *     expires_at: string,
     *     active: bool,
     *     upload_url: ?string
     * }
     */
    public function showLink(
        string $token,
        string $uploadWebRoute,
        string $uploadApiRoute,
        string $errorPrefix,
    ): array {
        $link = $this->findByToken($token, $errorPrefix);

        if ($link->isExpired()) {
            throw new OcrException(
                message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_expired"),
                errorCode: "{$errorPrefix}_expired",
                httpStatus: 410,
            );
        }

        $remaining = max(0, $link->max_uploads - $link->upload_count);
        $active = $remaining > 0;
        $uploadRoute = $active ? $this->resolveRouteName($uploadWebRoute, $uploadApiRoute) : null;

        return [
            'id' => $link->id,
            'target_key' => $link->target_key,
            'max_uploads' => $link->max_uploads,
            'upload_count' => $link->upload_count,
            'remaining_uploads' => $remaining,
            'expires_at' => $link->expires_at->toIso8601String(),
            'active' => $active,
            'upload_url' => $uploadRoute !== null
                ? URL::temporarySignedRoute($uploadRoute, $link->expires_at, ['token' => $token])
                : null,
        ];
    }

    /**
     * @param  'drop_link'|'handoff'  $source
     * @param  'drop_link'|'handoff'  $errorPrefix
     * @return array{scan_id: string, status: 'queued', upload_count: int, remaining_uploads: int}
     */
    public function uploadFile(
        string $token,
        UploadedFile $file,
        string $source,
        string $errorPrefix,
    ): array {
        $link = $this->findByToken($token, $errorPrefix);

        if ($link->isExpired()) {
            throw new OcrException(
                message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_expired"),
                errorCode: "{$errorPrefix}_expired",
                httpStatus: 410,
            );
        }

        if (! $link->hasRemainingUploads()) {
            throw new OcrException(
                message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_quota_exceeded"),
                errorCode: "{$errorPrefix}_quota_exceeded",
                httpStatus: 429,
            );
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '') {
            throw new OcrException(
                message: 'Uploaded file could not be read.',
                errorCode: 'upload_path_invalid',
                httpStatus: 422,
            );
        }

        $originalFilename = $this->sanitizeFilename($file->getClientOriginalName());
        $sniffedMime = $this->securityValidator->detectMagicMimeType($realPath);
        $input = OcrDocumentInput::fromPath(
            path: $realPath,
            originalFilename: $originalFilename,
            mimeType: $sniffedMime,
        );

        // Enforce magic-byte MIME, size, megapixels, PDF page limit, and AV scanner BEFORE consuming quota.
        $verifiedMime = $this->securityValidator->validate($input);
        $safeExt = $this->securityValidator->safeExtensionForMime($verifiedMime);

        // Atomically reserve one upload slot so concurrent requests cannot exceed max_uploads or expiry.
        $updatedLink = DB::connection(OcrSchema::connection())->transaction(function () use ($link, $errorPrefix): OcrDropLink {
            $affected = OcrDropLink::query()
                ->whereKey($link->id)
                ->where('expires_at', '>', CarbonImmutable::now())
                ->whereColumn('upload_count', '<', 'max_uploads')
                ->increment('upload_count');

            if ($affected === 0) {
                $fresh = OcrDropLink::query()->find($link->id);
                if (! $fresh instanceof OcrDropLink) {
                    throw new OcrException(
                        message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_not_found"),
                        errorCode: "{$errorPrefix}_not_found",
                        httpStatus: 404,
                    );
                }

                if ($fresh->isExpired()) {
                    throw new OcrException(
                        message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_expired"),
                        errorCode: "{$errorPrefix}_expired",
                        httpStatus: 410,
                    );
                }

                throw new OcrException(
                    message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_quota_exceeded"),
                    errorCode: "{$errorPrefix}_quota_exceeded",
                    httpStatus: 429,
                );
            }

            $fresh = OcrDropLink::query()->find($link->id);
            if (! $fresh instanceof OcrDropLink) {
                throw new OcrException(
                    message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_not_found"),
                    errorCode: "{$errorPrefix}_not_found",
                    httpStatus: 404,
                );
            }

            return $fresh;
        });

        $scanId = (string) Str::uuid();
        $diskName = is_string(config('ocr.storage.temp_disk')) && config('ocr.storage.temp_disk') !== ''
            ? (string) config('ocr.storage.temp_disk')
            : 'local';
        $storedPath = "anagnosis/scans/{$scanId}/original.{$safeExt}";
        $disk = Storage::disk($diskName);
        $fileWritten = false;

        try {
            $stream = @fopen($realPath, 'rb');
            if ($stream === false) {
                throw new OcrException(
                    message: 'Uploaded file could not be opened.',
                    errorCode: 'upload_path_invalid',
                    httpStatus: 422,
                );
            }

            try {
                $stored = $disk->put($storedPath, $stream);
            } finally {
                fclose($stream);
            }

            if (! $stored) {
                throw new OcrException(
                    message: 'Failed to store uploaded file.',
                    errorCode: 'upload_storage_failed',
                    httpStatus: 500,
                );
            }

            $fileWritten = true;

            $meta = [
                'scanId' => $scanId,
                'status' => 'queued',
                'progress' => ['processed_pages' => 0, 'total_pages' => 0, 'percent' => 0],
                'ownerType' => $updatedLink->owner_type,
                'ownerId' => $updatedLink->owner_id !== null ? (string) $updatedLink->owner_id : null,
                'sessionId' => null,
                'originalFilename' => $originalFilename,
                'mimeType' => $verifiedMime,
                'fileHash' => $input->fileHash,
                'disk' => $diskName,
                'originalPath' => $storedPath,
                'pageCount' => 0,
                'targetKey' => $updatedLink->target_key,
                'source' => $source,
                'dropLinkId' => $updatedLink->id,
                'batchId' => $updatedLink->batch_id,
                'passwordRequired' => false,
                'createdAt' => CarbonImmutable::now()->toIso8601String(),
            ];

            $this->workspaceStore?->putScan($scanId, $meta);
        } catch (\Throwable $e) {
            if ($fileWritten) {
                try {
                    $disk->delete($storedPath);
                } catch (\Throwable) {
                    // Best-effort cleanup of partially persisted upload.
                }
            }

            OcrDropLink::query()
                ->whereKey($updatedLink->id)
                ->where('upload_count', '>', 0)
                ->decrement('upload_count');

            throw $e;
        }

        return [
            'scan_id' => $scanId,
            'status' => 'queued',
            'upload_count' => $updatedLink->upload_count,
            'remaining_uploads' => max(0, $updatedLink->max_uploads - $updatedLink->upload_count),
        ];
    }

    /**
     * @param  'drop_link'|'handoff'  $errorPrefix
     */
    private function findByToken(string $token, string $errorPrefix): OcrDropLink
    {
        $trimmed = trim($token);
        if ($trimmed === '' || strlen($trimmed) > 256 || str_contains($trimmed, "\0")) {
            throw new OcrException(
                message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_not_found"),
                errorCode: "{$errorPrefix}_not_found",
                httpStatus: 404,
            );
        }

        $tokenHash = hash('sha256', $trimmed);
        $link = OcrDropLink::query()->where('token_hash', $tokenHash)->first();

        if (! $link instanceof OcrDropLink || ! hash_equals($link->token_hash, $tokenHash)) {
            throw new OcrException(
                message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_not_found"),
                errorCode: "{$errorPrefix}_not_found",
                httpStatus: 404,
            );
        }

        return $link;
    }

    private function resolveOwnedBatchId(mixed $rawBatchId, ?string $ownerType, string|int|null $ownerId): ?string
    {
        if (! is_string($rawBatchId) || trim($rawBatchId) === '') {
            return null;
        }

        $batchId = trim($rawBatchId);
        if (! Str::isUuid($batchId)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.batch_not_found'),
                errorCode: 'batch_not_found',
                httpStatus: 404,
            );
        }

        $query = OcrBatch::query()->whereKey($batchId);
        if ($ownerType !== null && $ownerId !== null) {
            $query->where('owner_type', $ownerType)->where('owner_id', $ownerId);
        } else {
            $query->whereNull('owner_type')->whereNull('owner_id');
        }

        if (! $query->exists()) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.batch_not_found'),
                errorCode: 'batch_not_found',
                httpStatus: 404,
            );
        }

        return $batchId;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function resolveExpiresAt(array $params, int $defaultMinutes, int $maxMinutes): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        if (is_string($params['expires_at'] ?? null) && trim($params['expires_at']) !== '') {
            try {
                $parsed = CarbonImmutable::parse(trim($params['expires_at']));
            } catch (\Throwable) {
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.invalid_date_filter'),
                    errorCode: 'invalid_expiry',
                    httpStatus: 422,
                );
            }

            if (! $parsed->isFuture()) {
                throw new OcrException(
                    message: 'Expiry timestamp must be in the future.',
                    errorCode: 'invalid_expiry',
                    httpStatus: 422,
                );
            }

            $maxAt = $now->addMinutes($maxMinutes);

            return $parsed->greaterThan($maxAt) ? $maxAt : $parsed;
        }

        $minutes = $this->clampInt($params['expires_in_minutes'] ?? null, $defaultMinutes, 1, $maxMinutes);

        return $now->addMinutes($minutes);
    }

    private function clampInt(mixed $raw, int $default, int $min, int $max): int
    {
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && ctype_digit(trim($raw))) {
            $value = (int) trim($raw);
        } else {
            $value = $default;
        }

        return max($min, min($max, $value));
    }

    private function sanitizeFilename(string $rawName): string
    {
        $normalized = str_replace('\\', '/', $rawName);
        $base = basename($normalized);
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', $base) ?? '';
        $trimmed = trim($cleaned);

        if ($trimmed === '' || $trimmed === '.' || $trimmed === '..') {
            return 'document';
        }

        return substr($trimmed, 0, 180);
    }

    private function requireOwner(?Authenticatable $user): Model
    {
        if ($user === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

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

    /**
     * @return array{0: string, 1: string|int}
     */
    private function ownerColumns(Model $owner): array
    {
        $key = $owner->getKey();
        if (! is_string($key) && ! is_int($key)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        return [$owner->getMorphClass(), $key];
    }

    private function resolveUserId(?Authenticatable $user): string|int|null
    {
        $id = $user?->getAuthIdentifier();

        return is_string($id) || is_int($id) ? $id : null;
    }

    private function resolveRouteName(string $webRoute, string $apiRoute): ?string
    {
        $container = Container::getInstance();
        $request = $container->bound('request') ? $container->make('request') : null;
        $preferApi = $request instanceof Request && $request->routeIs('api.ocr.*');

        $primary = $preferApi ? $apiRoute : $webRoute;
        $fallback = $preferApi ? $webRoute : $apiRoute;

        if (Route::has($primary)) {
            return $primary;
        }

        if (Route::has($fallback)) {
            return $fallback;
        }

        return null;
    }
}
