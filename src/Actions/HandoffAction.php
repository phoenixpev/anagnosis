<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;

/**
 * Manages short-lived desktop-to-mobile QR handoff links using `OcrDropLink`,
 * signed temporary URLs, hashed tokens, upload quotas, and MIME/AV checks.
 */
final class HandoffAction
{
    public function __construct(
        private readonly DropLinkAction $dropLinkAction,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array{
     *     id: string,
     *     token: string,
     *     url: ?string,
     *     qr_url: ?string,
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
        $created = $this->dropLinkAction->createLink(
            params: $params,
            user: $user,
            showWebRoute: 'ocr.handoff.show',
            showApiRoute: 'api.ocr.handoff.show',
            uploadWebRoute: 'ocr.handoff.upload',
            uploadApiRoute: 'api.ocr.handoff.upload',
            defaultMaxUploads: 1,
            maxAllowedUploads: 10,
            defaultExpiresMinutes: 15,
            maxExpiresMinutes: 60,
        );

        return [
            ...$created,
            'qr_url' => $created['url'],
        ];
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
        return $this->dropLinkAction->showLink(
            token: $token,
            uploadWebRoute: 'ocr.handoff.upload',
            uploadApiRoute: 'api.ocr.handoff.upload',
            errorPrefix: 'handoff',
        );
    }

    /**
     * @return array{scan_id: string, status: 'queued', upload_count: int, remaining_uploads: int}
     */
    public function upload(string $token, UploadedFile $file): array
    {
        return $this->dropLinkAction->uploadFile(
            token: $token,
            file: $file,
            source: 'handoff',
            errorPrefix: 'handoff',
        );
    }
}
