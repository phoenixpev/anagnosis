<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Pdf\PurePhpSearchablePdfBuilder;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;

/**
 * Rebuilds the invisible searchable PDF text-layer overlay from edited words without re-OCRing.
 */
final class PatchTextLayerAction
{
    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
        private readonly PurePhpSearchablePdfBuilder $pdfBuilder = new PurePhpSearchablePdfBuilder,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $editedPages
     * @return array{scan_id: string, searchable_pdf_path: string, size_bytes: int, page_count: int}
     */
    public function execute(string $scanId, array $editedPages = [], ?string $editedText = null, int $dpi = 300): array
    {
        $meta = $this->workspaceStore->getMeta($scanId);
        $result = $this->workspaceStore->getResult($scanId);

        if ($meta === null || $result === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $updatedResult = $this->applyEdits($result, $editedPages, $editedText);
        $diskName = is_string($meta['disk'] ?? null) && $meta['disk'] !== ''
            ? $meta['disk']
            : (is_string(config('ocr.storage.temp_disk')) ? (string) config('ocr.storage.temp_disk') : 'local');
        $disk = Storage::disk($diskName);

        $pdfBytes = $this->scratchFiles->withWorkspace(function (string $workspace) use ($scanId, $updatedResult, $meta, $dpi): string {
            $pageCount = max(count($updatedResult->pages), is_int($meta['pageCount'] ?? null) ? $meta['pageCount'] : 0);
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
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.no_page_images'),
                    errorCode: 'no_page_images',
                    httpStatus: 422,
                );
            }

            return $this->pdfBuilder->patchTextLayer($localImages, $updatedResult, $dpi);
        });

        $pdfPath = "anagnosis/scans/{$scanId}/searchable.pdf";
        $disk->put($pdfPath, $pdfBytes);

        $meta['searchablePdfPath'] = $pdfPath;
        $this->workspaceStore->putScan($scanId, $meta, $updatedResult);

        return [
            'scan_id' => $scanId,
            'searchable_pdf_path' => $pdfPath,
            'size_bytes' => strlen($pdfBytes),
            'page_count' => count($updatedResult->pages),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $editedPages
     */
    private function applyEdits(OcrResult $result, array $editedPages, ?string $editedText): OcrResult
    {
        if ($editedPages === [] && $editedText === null) {
            return $result;
        }

        $pagesByNumber = [];
        foreach ($result->pages as $page) {
            $pagesByNumber[$page->pageNumber] = $page;
        }

        foreach ($editedPages as $pagePayload) {
            $pageNumber = is_int($pagePayload['page_number'] ?? null) ? $pagePayload['page_number'] : null;
            if ($pageNumber === null || ! isset($pagesByNumber[$pageNumber])) {
                continue;
            }

            $existing = $pagesByNumber[$pageNumber];
            $rawWords = $pagePayload['words'] ?? null;
            if (! is_array($rawWords)) {
                continue;
            }

            $words = [];
            foreach ($rawWords as $rawWord) {
                if (! is_array($rawWord)) {
                    continue;
                }
                $stringKeyed = [];
                foreach ($rawWord as $k => $v) {
                    if (is_string($k)) {
                        $stringKeyed[$k] = $v;
                    }
                }
                $words[] = OcrWord::fromArray($stringKeyed);
            }

            $lines = $existing->lines;
            $blocks = $existing->blocks;
            if (is_array($pagePayload['lines'] ?? null)) {
                $lines = [];
                foreach ($pagePayload['lines'] as $rawLine) {
                    if (! is_array($rawLine)) {
                        continue;
                    }
                    $stringKeyed = [];
                    foreach ($rawLine as $k => $v) {
                        if (is_string($k)) {
                            $stringKeyed[$k] = $v;
                        }
                    }
                    $lines[] = OcrLine::fromArray($stringKeyed);
                }
            }

            if (is_array($pagePayload['blocks'] ?? null)) {
                $blocks = [];
                foreach ($pagePayload['blocks'] as $rawBlock) {
                    if (! is_array($rawBlock)) {
                        continue;
                    }
                    $stringKeyed = [];
                    foreach ($rawBlock as $k => $v) {
                        if (is_string($k)) {
                            $stringKeyed[$k] = $v;
                        }
                    }
                    $blocks[] = OcrBlock::fromArray($stringKeyed);
                }
            }

            $pagesByNumber[$pageNumber] = new OcrPageResult(
                pageNumber: $existing->pageNumber,
                widthPx: $existing->widthPx,
                heightPx: $existing->heightPx,
                sourceType: $existing->sourceType,
                isBlankCandidate: $existing->isBlankCandidate,
                inkCoverageRatio: $existing->inkCoverageRatio,
                orientationDegrees: $existing->orientationDegrees,
                averageConfidence: $existing->averageConfidence,
                blocks: $blocks,
                lines: $lines,
                words: $words,
            );
        }

        ksort($pagesByNumber);
        $updatedPages = array_values($pagesByNumber);
        $newText = $editedText ?? implode("\n\n", array_map(static fn (OcrPageResult $p): string => $p->text(), $updatedPages));

        return new OcrResult(
            id: $result->id,
            text: $newText,
            markdown: $result->markdown,
            averageConfidence: $result->averageConfidence,
            fileHash: $result->fileHash,
            pages: $updatedPages,
            qualityReport: $result->qualityReport,
            structuredPayload: $result->structuredPayload,
            barcodes: $result->barcodes,
            figures: $result->figures,
            templateMatch: $result->templateMatch,
            extractedFields: $result->extractedFields,
            trace: $result->trace,
            duplicateOf: $result->duplicateOf,
            warnings: $result->warnings,
        );
    }
}
