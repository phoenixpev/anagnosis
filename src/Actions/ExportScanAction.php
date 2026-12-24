<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;
use Phoenixpev\Anagnosis\Exporters\ExporterRegistry;
use Phoenixpev\Anagnosis\Pdf\PurePhpSearchablePdfBuilder;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;

/**
 * Exports a scan result in any registered ExportFormat, passing searchable PDF bytes for `pdf`.
 */
final class ExportScanAction
{
    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
        private readonly ExporterRegistry $exporterRegistry,
        private readonly PurePhpSearchablePdfBuilder $pdfBuilder = new PurePhpSearchablePdfBuilder,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function execute(string $scanId, ExportFormat|string $format, array $options = []): ExportArtifact
    {
        $resolvedFormat = $format instanceof ExportFormat
            ? $format
            : (ExportFormat::tryFrom($format) ?? throw new UnsupportedFormatException("Export format '{$format}' is not supported."));

        $meta = $this->workspaceStore->getMeta($scanId);
        $result = $this->workspaceStore->getResult($scanId);

        if ($meta === null || $result === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $exporter = $this->exporterRegistry->getOrFail($resolvedFormat);

        if ($resolvedFormat === ExportFormat::Pdf && ! isset($options['pdf_bytes'])) {
            $pdfBytes = $this->resolveSearchablePdfBytes($scanId, $meta, $result);
            if ($pdfBytes !== null) {
                $options['pdf_bytes'] = $pdfBytes;
            }
        }

        if (! isset($options['filename']) && is_string($meta['originalFilename'] ?? null) && $meta['originalFilename'] !== '') {
            $baseName = pathinfo($meta['originalFilename'], PATHINFO_FILENAME);
            if ($baseName !== '') {
                $options['filename'] = $baseName.'.'.$exporter->extension();
            }
        }

        return $exporter->export($result, $options);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function resolveSearchablePdfBytes(string $scanId, array $meta, OcrResult $result): ?string
    {
        $diskName = is_string($meta['disk'] ?? null) && $meta['disk'] !== ''
            ? $meta['disk']
            : (is_string(config('ocr.storage.temp_disk')) ? (string) config('ocr.storage.temp_disk') : 'local');
        $disk = Storage::disk($diskName);

        $searchablePath = $meta['searchablePdfPath'] ?? null;
        if (is_string($searchablePath) && $searchablePath !== '' && $disk->exists($searchablePath)) {
            $bytes = $disk->get($searchablePath);
            if (is_string($bytes) && str_starts_with($bytes, '%PDF-')) {
                return $bytes;
            }
        }

        $pageCount = max(count($result->pages), is_int($meta['pageCount'] ?? null) ? $meta['pageCount'] : 0);
        if ($pageCount === 0) {
            return null;
        }

        return $this->scratchFiles->withWorkspace(function (string $workspace) use ($scanId, $pageCount, $result): ?string {
            $localImages = [];

            for ($page = 1; $page <= $pageCount; $page++) {
                $preview = $this->workspaceStore->getPagePreview($scanId, $page);
                if ($preview === null || $preview['path'] === '') {
                    continue;
                }

                $previewDisk = Storage::disk($preview['disk']);
                if (! $previewDisk->exists($preview['path'])) {
                    continue;
                }

                $bytes = $previewDisk->get($preview['path']);
                if (! is_string($bytes) || $bytes === '') {
                    continue;
                }

                $ext = str_contains($preview['mimeType'], 'jpeg') ? 'jpg' : 'png';
                $tmpPath = $workspace.DIRECTORY_SEPARATOR."page-{$page}.{$ext}";
                if (@file_put_contents($tmpPath, $bytes, LOCK_EX) !== false) {
                    $localImages[$page] = $tmpPath;
                }
            }

            if ($localImages === []) {
                return null;
            }

            try {
                return $this->pdfBuilder->build($localImages, $result);
            } catch (\Throwable) {
                return null;
            }
        });
    }
}
