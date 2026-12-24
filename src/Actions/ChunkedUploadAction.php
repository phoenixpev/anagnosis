<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Storage\ChunkedUploadManager;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;

/**
 * Orchestrates resumable chunked uploads with strict caller ownership scoping
 * and hands assembled files directly into CreateScanAction.
 */
final class ChunkedUploadAction
{
    public function __construct(
        private readonly ChunkedUploadManager $chunkManager,
        private readonly CreateScanAction $createScanAction,
        private readonly FileSecurityValidator $securityValidator = new FileSecurityValidator,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    /**
     * @return array{upload_id: string, expires_at: string}
     */
    public function initiate(
        ?int $expectedTotalBytes = null,
        ?string $originalFilename = null,
        ?Authenticatable $user = null,
        ?string $sessionId = null,
    ): array {
        $ownerKey = $this->resolveCallerScope($user, $sessionId);

        try {
            return $this->chunkManager->initiate(
                expectedTotalBytes: $expectedTotalBytes,
                originalFilename: $originalFilename,
                ownerId: $ownerKey,
            );
        } catch (SecurityViolationException $e) {
            throw $this->mapSecurityException($e);
        }
    }

    /**
     * @return array{upload_id: string, chunk_index: int, received_bytes: int, total_chunks: int}
     */
    public function append(
        string $uploadId,
        int $chunkIndex,
        string $chunkBytes,
        ?Authenticatable $user = null,
        ?string $sessionId = null,
    ): array {
        $ownerKey = $this->resolveCallerScope($user, $sessionId);

        try {
            return $this->chunkManager->appendChunk(
                uploadId: $uploadId,
                chunkIndex: $chunkIndex,
                chunkBytes: $chunkBytes,
                ownerId: $ownerKey,
            );
        } catch (SecurityViolationException $e) {
            throw $this->mapSecurityException($e);
        }
    }

    /**
     * Assemble all chunks inside an isolated scratch directory and hand off to CreateScanAction.
     *
     * @param  array<string, mixed>  $scanParams
     * @return array{http_status: int, payload: array<string, mixed>}
     */
    public function assemble(
        string $uploadId,
        array $scanParams = [],
        ?Authenticatable $user = null,
        ?string $sessionId = null,
        ?string $ipAddress = null,
    ): array {
        $ownerKey = $this->resolveCallerScope($user, $sessionId);

        return $this->scratchFiles->withWorkspace(function (string $workspace) use (
            $uploadId,
            $scanParams,
            $ownerKey,
            $user,
            $sessionId,
            $ipAddress,
        ): array {
            $destination = $workspace.DIRECTORY_SEPARATOR.'assembled.bin';

            try {
                $assembled = $this->chunkManager->assemble(
                    uploadId: $uploadId,
                    destinationPath: $destination,
                    ownerId: $ownerKey,
                );
            } catch (SecurityViolationException $e) {
                throw $this->mapSecurityException($e);
            }

            $safeExt = $this->securityValidator->safeExtensionForMime($assembled['mime_type']);
            $assembledFilename = is_string($assembled['original_filename'] ?? null) && trim($assembled['original_filename']) !== ''
                ? basename(trim($assembled['original_filename']))
                : null;
            $rawName = is_string($scanParams['original_filename'] ?? null) && trim($scanParams['original_filename']) !== ''
                ? basename(trim($scanParams['original_filename']))
                : ($assembledFilename ?? "upload.{$safeExt}");

            if (pathinfo($rawName, PATHINFO_EXTENSION) === '') {
                $rawName .= ".{$safeExt}";
            }

            $uploadedFile = new UploadedFile(
                path: $assembled['path'],
                originalName: $rawName,
                mimeType: $assembled['mime_type'],
                error: null,
                test: true,
            );

            $params = [
                ...$scanParams,
                'file' => $uploadedFile,
                'original_filename' => $rawName,
            ];

            return $this->createScanAction->execute(
                params: $params,
                user: $user,
                sessionId: $sessionId,
                ipAddress: $ipAddress,
            );
        });
    }

    /**
     * @return array{aborted: bool, upload_id: string}
     */
    public function abort(
        string $uploadId,
        ?Authenticatable $user = null,
        ?string $sessionId = null,
    ): array {
        $ownerKey = $this->resolveCallerScope($user, $sessionId);

        try {
            $aborted = $this->chunkManager->abort($uploadId, $ownerKey);
        } catch (SecurityViolationException $e) {
            throw $this->mapSecurityException($e);
        }

        return [
            'aborted' => $aborted,
            'upload_id' => $uploadId,
        ];
    }

    private function resolveCallerScope(?Authenticatable $user, ?string $sessionId): ?string
    {
        if ($user !== null) {
            $owner = $this->resolveOwner($user);
            if ($owner === null) {
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.forbidden'),
                    errorCode: 'forbidden',
                    httpStatus: 403,
                );
            }

            $key = $owner->getKey();
            if (! is_string($key) && ! is_int($key)) {
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.forbidden'),
                    errorCode: 'forbidden',
                    httpStatus: 403,
                );
            }

            return 'owner:'.$owner->getMorphClass().':'.$key;
        }

        if ($sessionId !== null && trim($sessionId) !== '') {
            return 'session:'.trim($sessionId);
        }

        return null;
    }

    private function resolveOwner(?Authenticatable $user): ?Model
    {
        if ($user === null) {
            return null;
        }

        $resolver = config('ocr.templates.owner_resolver');
        if ((bool) config('ocr.templates.multi_tenant', false) && is_callable($resolver)) {
            $resolved = $resolver($user);

            return $resolved instanceof Model ? $resolved : null;
        }

        return $user instanceof Model ? $user : null;
    }

    private function mapSecurityException(SecurityViolationException $e): OcrException
    {
        return match ($e->reason) {
            'upload_not_found' => new OcrException(
                message: (string) __('anagnosis::ocr.errors.upload_not_found'),
                errorCode: 'upload_not_found',
                httpStatus: 404,
                previous: $e,
            ),
            'chunk_owner_mismatch' => new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
                previous: $e,
            ),
            default => $e,
        };
    }
}
