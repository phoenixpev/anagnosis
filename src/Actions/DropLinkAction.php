<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\RetentionPolicy;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\PdfPasswordRequiredException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrDocument;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Models\OcrDropLink;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Manages guest signed upload drop links backed by SHA-256 hashed tokens,
 * atomic upload quotas, expiration checks, and strict MIME/AV validation.
 */
final class DropLinkAction
{
    /** @var list<string> */
    private const array DEFAULT_ALLOWED_MIME_TYPES = [
        'image/png',
        'image/jpeg',
        'image/bmp',
        'image/gif',
        'image/webp',
        'image/tiff',
        'image/heic',
        'image/heif',
        'application/pdf',
    ];

    /** @var array<string, string> */
    private const array MIME_NORMALIZATION = [
        'image/x-ms-bmp' => 'image/bmp',
        'image/x-bmp' => 'image/bmp',
        'image/jpg' => 'image/jpeg',
        'image/pjpeg' => 'image/jpeg',
        'image/x-png' => 'image/png',
        'image/x-tiff' => 'image/tiff',
        'application/x-pdf' => 'application/pdf',
    ];

    public function __construct(
        private readonly FileSecurityValidator $securityValidator = new FileSecurityValidator,
        private readonly ?WorkspaceStore $workspaceStore = null,
        private readonly PurePhpPdfInspector $pdfInspector = new PurePhpPdfInspector,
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
        if ($this->workspaceStore === null) {
            throw new OcrException(
                message: 'Workspace store is unavailable.',
                errorCode: 'workspace_store_unavailable',
                httpStatus: 500,
            );
        }

        $workspaceStore = $this->workspaceStore;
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
        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
            throw new OcrException(
                message: 'Uploaded file could not be read.',
                errorCode: 'upload_path_invalid',
                httpStatus: 422,
            );
        }

        // Cheap pre-lock DoS defense: reject empty, oversized, and disallowed-MIME files before hashing, PDF parsing, or AV hooks.
        $sizeBytes = @filesize($realPath);
        if (! is_int($sizeBytes) || $sizeBytes <= 0) {
            throw new SecurityViolationException(
                'The uploaded document is empty or unreadable.',
                'file_empty',
            );
        }

        $rawMaxKb = config('ocr.limits.max_file_size_kb', 25600);
        $maxSizeKb = is_int($rawMaxKb) || is_numeric($rawMaxKb) ? max(1, (int) $rawMaxKb) : 25600;
        if ($sizeBytes > $maxSizeKb * 1024) {
            throw new SecurityViolationException(
                "The uploaded document exceeds the maximum allowed size of {$maxSizeKb} KB.",
                'file_size_exceeded',
                ['max_file_size_kb' => $maxSizeKb, 'actual_size_bytes' => $sizeBytes],
            );
        }

        $sniffedMime = $this->securityValidator->detectMagicMimeType($realPath);
        if (! in_array($sniffedMime, $this->allowedMimeTypes(), true)) {
            throw new UnsupportedFormatException(
                "Detected MIME type '{$sniffedMime}' is not allowed.",
                $sniffedMime,
            );
        }

        $originalFilename = $this->sanitizeFilename($file->getClientOriginalName());
        $updatedLink = null;
        $verifiedMime = $sniffedMime;
        $safeExt = 'bin';
        $estimatedPages = 1;
        $fileHash = '';

        try {
            Cache::lock("anagnosis:drop_link:{$link->id}", 10)->block(5, function () use (
                $link,
                $errorPrefix,
                $realPath,
                $originalFilename,
                $sniffedMime,
                $sizeBytes,
                &$updatedLink,
                &$verifiedMime,
                &$safeExt,
                &$estimatedPages,
                &$fileHash,
            ): void {
                $freshLink = OcrDropLink::query()->find($link->id);
                if (! $freshLink instanceof OcrDropLink) {
                    throw new OcrException(
                        message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_not_found"),
                        errorCode: "{$errorPrefix}_not_found",
                        httpStatus: 404,
                    );
                }

                if ($freshLink->isExpired()) {
                    throw new OcrException(
                        message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_expired"),
                        errorCode: "{$errorPrefix}_expired",
                        httpStatus: 410,
                    );
                }

                if (! $freshLink->hasRemainingUploads()) {
                    throw new OcrException(
                        message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_quota_exceeded"),
                        errorCode: "{$errorPrefix}_quota_exceeded",
                        httpStatus: 429,
                    );
                }

                $input = new OcrDocumentInput(
                    path: $realPath,
                    originalFilename: $originalFilename,
                    mimeType: $sniffedMime,
                    fileHash: '',
                    sizeBytes: $sizeBytes,
                );

                // Enforce magic-byte MIME, size, megapixels, PDF page limit, and AV scanner BEFORE consuming quota.
                $verifiedMime = $this->securityValidator->validate($input);
                $safeExt = $this->securityValidator->safeExtensionForMime($verifiedMime);

                if ($verifiedMime === 'application/pdf') {
                    if ($this->pdfInspector->isEncrypted($realPath)) {
                        throw new PdfPasswordRequiredException(
                            message: (string) __('anagnosis::ocr.errors.pdf_password_required'),
                        );
                    }

                    $estimatedPages = max(1, $this->pdfInspector->pageCount($realPath));
                }

                $computedHash = hash_file('sha256', $realPath);
                $fileHash = is_string($computedHash) ? $computedHash : '';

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
            });
        } catch (LockTimeoutException) {
            throw new OcrException(
                message: (string) __("anagnosis::ocr.errors.{$errorPrefix}_quota_exceeded"),
                errorCode: "{$errorPrefix}_busy",
                httpStatus: 429,
            );
        }

        if (! $updatedLink instanceof OcrDropLink) {
            throw new OcrException(
                message: 'Failed to reserve upload slot.',
                errorCode: "{$errorPrefix}_reservation_failed",
                httpStatus: 500,
            );
        }

        $scanId = (string) Str::uuid();
        $diskName = is_string(config('ocr.storage.temp_disk')) && config('ocr.storage.temp_disk') !== ''
            ? (string) config('ocr.storage.temp_disk')
            : 'local';
        $storedPath = "anagnosis/scans/{$scanId}/original.{$safeExt}";
        $disk = Storage::disk($diskName);
        $writeStarted = false;
        $scanPersisted = false;

        try {
            $stream = @fopen($realPath, 'rb');
            if ($stream === false) {
                throw new OcrException(
                    message: 'Uploaded file could not be opened.',
                    errorCode: 'upload_path_invalid',
                    httpStatus: 422,
                );
            }

            $writeStarted = true;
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

            $driverValue = config('ocr.default', 'tesseract');
            $driverName = is_string($driverValue) && trim($driverValue) !== '' ? trim($driverValue) : 'tesseract';
            $profileValue = config('ocr.default_profile', OcrProfile::Balanced->value);
            $profile = (is_string($profileValue) ? OcrProfile::tryFrom(trim($profileValue)) : null) ?? OcrProfile::Balanced;
            $retentionValue = config('ocr.storage.retention.default_policy', RetentionPolicy::Ephemeral->value);
            $retentionPolicy = is_string($retentionValue) && trim($retentionValue) !== ''
                ? trim($retentionValue)
                : RetentionPolicy::Ephemeral->value;

            $meta = [
                'scanId' => $scanId,
                'status' => 'queued',
                'progress' => ['processed_pages' => 0, 'total_pages' => $estimatedPages, 'percent' => 0],
                'ownerType' => $updatedLink->owner_type,
                'ownerId' => $updatedLink->owner_id !== null ? (string) $updatedLink->owner_id : null,
                'sessionId' => null,
                'originalFilename' => $originalFilename,
                'mimeType' => $verifiedMime,
                'fileHash' => $fileHash,
                'disk' => $diskName,
                'originalPath' => $storedPath,
                'pageCount' => $estimatedPages,
                'driver' => $driverName,
                'profile' => $profile->value,
                'targetKey' => $updatedLink->target_key,
                'retentionPolicy' => $retentionPolicy,
                'source' => $source,
                'dropLinkId' => $updatedLink->id,
                'batchId' => $updatedLink->batch_id,
                'passwordRequired' => false,
                'createdAt' => CarbonImmutable::now()->toIso8601String(),
            ];

            $scanPersisted = true;
            $workspaceStore->putScan($scanId, $meta);

            dispatch(new ProcessOcrDocument(
                scanId: $scanId,
                driver: $driverName,
                profile: $profile->value,
                targetKey: $updatedLink->target_key,
                userId: $updatedLink->created_by_user_id !== null ? (string) $updatedLink->created_by_user_id : null,
                batchId: $updatedLink->batch_id,
            ));
        } catch (\Throwable $e) {
            if ($writeStarted) {
                try {
                    $disk->delete($storedPath);
                } catch (\Throwable $cleanupErr) {
                    $this->logEvent('warning', 'anagnosis.drop_link_cleanup_failed', [
                        'scan_id' => $scanId,
                        'drop_link_id' => $updatedLink->id,
                        'source' => $source,
                        'stage' => 'file_delete',
                        'exception' => $cleanupErr::class,
                        'error' => $cleanupErr->getMessage(),
                    ]);
                }
            }

            if ($scanPersisted) {
                try {
                    $workspaceStore->deleteScan($scanId);
                } catch (\Throwable $cleanupErr) {
                    $this->logEvent('warning', 'anagnosis.drop_link_cleanup_failed', [
                        'scan_id' => $scanId,
                        'drop_link_id' => $updatedLink->id,
                        'source' => $source,
                        'stage' => 'workspace_delete',
                        'exception' => $cleanupErr::class,
                        'error' => $cleanupErr->getMessage(),
                    ]);
                }
            }

            try {
                OcrDropLink::query()
                    ->whereKey($updatedLink->id)
                    ->where('upload_count', '>', 0)
                    ->decrement('upload_count');
            } catch (\Throwable $cleanupErr) {
                $this->logEvent('error', 'anagnosis.drop_link_quota_rollback_failed', [
                    'scan_id' => $scanId,
                    'drop_link_id' => $updatedLink->id,
                    'source' => $source,
                    'exception' => $cleanupErr::class,
                    'error' => $cleanupErr->getMessage(),
                ]);
            }

            throw $e;
        }

        $remainingUploads = max(0, $updatedLink->max_uploads - $updatedLink->upload_count);

        $this->logEvent('info', 'anagnosis.drop_link_upload_queued', [
            'scan_id' => $scanId,
            'drop_link_id' => $updatedLink->id,
            'source' => $source,
            'driver' => $driverName,
            'profile' => $profile->value,
            'mime_type' => $verifiedMime,
            'page_count' => $estimatedPages,
            'upload_count' => $updatedLink->upload_count,
            'remaining_uploads' => $remainingUploads,
        ]);

        return [
            'scan_id' => $scanId,
            'status' => 'queued',
            'upload_count' => $updatedLink->upload_count,
            'remaining_uploads' => $remainingUploads,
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
        $tz = $now->getTimezone();

        if (is_string($params['expires_at'] ?? null) && trim($params['expires_at']) !== '') {
            $trimmed = trim($params['expires_at']);
            try {
                $parsed = CarbonImmutable::parse($trimmed, $tz)->setTimezone($tz);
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

    /**
     * @return list<string>
     */
    private function allowedMimeTypes(): array
    {
        $configured = config('ocr.security.allowed_mime_types', self::DEFAULT_ALLOWED_MIME_TYPES);
        if (! is_array($configured)) {
            return self::DEFAULT_ALLOWED_MIME_TYPES;
        }

        $result = [];
        foreach ($configured as $mime) {
            if (is_string($mime) && trim($mime) !== '') {
                $normalized = strtolower(trim($mime));
                $result[] = self::MIME_NORMALIZATION[$normalized] ?? $normalized;
            }
        }

        return $result !== [] ? array_values(array_unique($result)) : self::DEFAULT_ALLOWED_MIME_TYPES;
    }

    /**
     * @param  'info'|'warning'|'error'  $level
     * @param  array<string, mixed>  $context
     */
    private function logEvent(string $level, string $event, array $context): void
    {
        try {
            $redacted = (new LogRedactor)->redact($context);
            $channel = config('ocr.security.log_channel');

            if (is_string($channel) && $channel !== '') {
                match ($level) {
                    'error' => Log::channel($channel)->error($event, $redacted),
                    'warning' => Log::channel($channel)->warning($event, $redacted),
                    default => Log::channel($channel)->info($event, $redacted),
                };
            } else {
                match ($level) {
                    'error' => Log::error($event, $redacted),
                    'warning' => Log::warning($event, $redacted),
                    default => Log::info($event, $redacted),
                };
            }
        } catch (\Throwable) {
            // Never let logging failures mask upload errors or responses.
        }
    }
}
