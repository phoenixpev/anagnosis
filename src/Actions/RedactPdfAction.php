<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\RedactionVerificationFailedException;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Pdf\PdfRedactor;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Permanently redacts PDF content streams, annotations, and metadata via PdfRedactor,
 * verifying zero surviving text before persisting the redacted artifact and recording an audit entry.
 */
final class RedactPdfAction
{
    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
        private readonly AuditLoggerContract $auditLogger,
        private readonly PdfRedactor $pdfRedactor = new PdfRedactor,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $boxes
     * @return array{
     *     scan_id: string,
     *     redacted_preview_url: ?string,
     *     verified: bool,
     *     redacted_box_count: int,
     *     stripped_operator_count: int,
     *     removed_annotation_count: int,
     *     remaining_glyph_count: int
     * }
     */
    public function execute(
        string $scanId,
        array $boxes,
        #[\SensitiveParameter] ?string $pdfPassword = null,
        ?Authenticatable $user = null,
        ?string $ipAddress = null,
    ): array {
        $meta = $this->workspaceStore->getMeta($scanId);
        if ($meta === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $mimeType = is_string($meta['mimeType'] ?? null) ? strtolower($meta['mimeType']) : '';
        $originalPath = is_string($meta['originalPath'] ?? null) ? $meta['originalPath'] : '';

        if ($mimeType !== 'application/pdf' || $originalPath === '') {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.not_a_pdf'),
                errorCode: 'not_a_pdf',
                httpStatus: 422,
            );
        }

        $diskName = is_string($meta['disk'] ?? null) && $meta['disk'] !== ''
            ? $meta['disk']
            : (is_string(config('ocr.storage.temp_disk')) ? (string) config('ocr.storage.temp_disk') : 'local');
        $disk = Storage::disk($diskName);

        if (! $disk->exists($originalPath)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $rawExistingZones = is_array($meta['redactionZones'] ?? null) ? array_values($meta['redactionZones']) : [];
        /** @var list<array<string, mixed>> $existingBoxZones */
        $existingBoxZones = [];
        foreach ($rawExistingZones as $zone) {
            if (is_array($zone)) {
                $existingBoxZones[] = $this->stringKeyedArray($zone);
            }
        }

        $normalizedIncoming = $this->normalizeBoxes($boxes);
        if ($normalizedIncoming === []) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.validation.invalid_bbox'),
                errorCode: 'invalid_redaction_boxes',
                httpStatus: 422,
            );
        }

        $normalizedBoxes = [...$this->normalizeBoxes($existingBoxZones), ...$normalizedIncoming];

        $targetStoragePath = "anagnosis/scans/{$scanId}/redacted.pdf";

        $report = $this->scratchFiles->withWorkspace(function (string $workspace) use (
            $disk,
            $originalPath,
            $targetStoragePath,
            $normalizedBoxes,
            $pdfPassword,
        ): array {
            $inputPath = $workspace.DIRECTORY_SEPARATOR.'source.pdf';
            $outputPath = $workspace.DIRECTORY_SEPARATOR.'redacted.pdf';

            $readStream = $disk->readStream($originalPath);
            if (! is_resource($readStream)) {
                throw new OcrException('Unable to read original PDF document.', 'pdf_unreadable', 500);
            }

            $writeStream = @fopen($inputPath, 'wb');
            if ($writeStream === false) {
                fclose($readStream);
                throw new OcrException('Unable to allocate temporary PDF workspace.', 'pdf_redaction_write_failed', 500);
            }

            try {
                stream_copy_to_stream($readStream, $writeStream);
            } finally {
                fclose($writeStream);
                fclose($readStream);
            }

            // PdfRedactor scrubs /Info + XMP metadata and verifies zero surviving text before writing $outputPath.
            $report = $this->pdfRedactor->redact($inputPath, $outputPath, $normalizedBoxes, $pdfPassword);

            if (! $report['verified'] || $report['remaining_glyph_count'] > 0) {
                throw new RedactionVerificationFailedException(
                    remainingGlyphCount: $report['remaining_glyph_count'],
                    message: (string) __('anagnosis::ocr.errors.redaction_verification_failed'),
                );
            }

            $redactedStream = @fopen($outputPath, 'rb');
            if ($redactedStream === false) {
                throw new OcrException('Failed to read verified redacted PDF.', 'pdf_redaction_write_failed', 500);
            }

            try {
                $disk->put($targetStoragePath, $redactedStream);
            } finally {
                fclose($redactedStream);
            }

            return $report;
        });

        $meta['redactedPath'] = $targetStoragePath;
        $meta['redactionZones'] = [...$rawExistingZones, ...$boxes];
        $this->workspaceStore->putScan($scanId, $meta);

        $this->syncDocumentRedactedPath($scanId, $targetStoragePath);

        $userId = $user?->getAuthIdentifier();
        $owner = $user instanceof Model ? $user : null;

        $this->auditLogger->log(
            action: AuditAction::Redaction,
            locality: DataLocality::LocalServer,
            fileHash: is_string($meta['fileHash'] ?? null) ? $meta['fileHash'] : null,
            userId: is_string($userId) || is_int($userId) ? (string) $userId : null,
            owner: $owner,
            ipAddress: $ipAddress,
            metadata: [
                'scan_id' => $scanId,
                'pdf_redaction' => true,
                'redacted_box_count' => $report['redacted_box_count'],
                'stripped_operator_count' => $report['stripped_operator_count'],
                'removed_annotation_count' => $report['removed_annotation_count'],
                'verified' => $report['verified'],
            ],
        );

        $routeName = $this->resolveRouteName('ocr.scans.redacted_preview', 'api.ocr.scans.redacted_preview');
        $ttlRaw = config('ocr.routes.signed_preview_ttl_minutes', 15);
        $ttl = is_int($ttlRaw) || is_numeric($ttlRaw) ? max(1, (int) $ttlRaw) : 15;
        $previewUrl = $routeName !== null
            ? URL::temporarySignedRoute($routeName, now()->addMinutes($ttl), ['scan' => $scanId])
            : null;

        return [
            'scan_id' => $scanId,
            'redacted_preview_url' => $previewUrl,
            'verified' => $report['verified'],
            'redacted_box_count' => $report['redacted_box_count'],
            'stripped_operator_count' => $report['stripped_operator_count'],
            'removed_annotation_count' => $report['removed_annotation_count'],
            'remaining_glyph_count' => $report['remaining_glyph_count'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $boxes
     * @return list<array{bbox: BoundingBox, page?: int|null, fill_color?: string}>
     */
    private function normalizeBoxes(array $boxes): array
    {
        $normalized = [];

        foreach ($boxes as $box) {
            $bboxData = is_array($box['bbox'] ?? null) ? $this->stringKeyedArray($box['bbox']) : $box;
            $bbox = BoundingBox::fromArray($bboxData)->clamp();

            if (! is_finite($bbox->x) || ! is_finite($bbox->y) || ! is_finite($bbox->w) || ! is_finite($bbox->h) || $bbox->w <= 0.0 || $bbox->h <= 0.0) {
                continue;
            }

            $entry = ['bbox' => $bbox];
            if (is_int($box['page'] ?? null) && $box['page'] > 0) {
                $entry['page'] = $box['page'];
            } elseif (is_string($box['page'] ?? null) && ctype_digit($box['page']) && (int) $box['page'] > 0) {
                $entry['page'] = (int) $box['page'];
            }
            if (is_string($box['fill_color'] ?? null) && preg_match('/^#?[0-9a-fA-F]{6}$/', trim($box['fill_color'])) === 1) {
                $entry['fill_color'] = trim($box['fill_color']);
            }

            $normalized[] = $entry;
        }

        return $normalized;
    }

    private function syncDocumentRedactedPath(string $scanId, string $path): void
    {
        if (! Str::isUuid($scanId)) {
            return;
        }

        try {
            if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_documents')) {
                return;
            }

            OcrDocument::query()->whereKey($scanId)->update(['redacted_path' => $path]);
        } catch (\Throwable) {
            // Tier 1/2 apps run without ocr_documents migrated.
        }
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

        return Route::has($fallback) ? $fallback : null;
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
