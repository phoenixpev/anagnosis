<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Phoenixpev\Anagnosis\Data\OcrResult;

/**
 * Contract for Tier 1 (cache) and Tier 3 (database) scan workspace persistence.
 *
 * @api
 */
interface WorkspaceStore
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function putScan(string $scanId, array $meta, ?OcrResult $result = null): void;

    /**
     * @return array<string, mixed>|null
     */
    public function getMeta(string $scanId): ?array;

    public function getResult(string $scanId): ?OcrResult;

    public function updateResult(string $scanId, OcrResult $result): void;

    public function putPagePreview(
        string $scanId,
        int $page,
        string $disk,
        string $path,
        string $mimeType,
        int $widthPx,
        int $heightPx,
        bool $redacted = false,
    ): void;

    /**
     * @return array{disk: string, path: string, mimeType: string, widthPx: int, heightPx: int, redacted: bool}|null
     */
    public function getPagePreview(string $scanId, int $page): ?array;

    public function deleteScan(string $scanId): void;
}
