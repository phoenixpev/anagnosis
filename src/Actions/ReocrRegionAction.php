<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Drivers\FixtureDriver;
use Phoenixpev\Anagnosis\Drivers\TesseractDriver;
use Phoenixpev\Anagnosis\Exceptions\BinaryNotFoundException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;

/**
 * Performs low-latency single-region re-OCR using TesseractDriver::reocrRegion(),
 * falling back to FixtureDriver when explicitly requested or faked, and returning
 * HTTP 503 when no compatible OCR binary is installed.
 */
final class ReocrRegionAction
{
    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
        private readonly OcrManager $ocrManager,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{
     *     scan_id: string,
     *     page: int,
     *     bbox: array{x: float, y: float, w: float, h: float},
     *     text: string,
     *     confidence: float,
     *     average_confidence: float,
     *     words: list<array<string, mixed>>,
     *     duration_ms: float,
     *     driver: string
     * }
     */
    public function execute(
        string $scanId,
        int $page,
        BoundingBox $bbox,
        array $overrides = [],
    ): array {
        $meta = $this->workspaceStore->getMeta($scanId);
        if ($meta === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $preview = $this->workspaceStore->getPagePreview($scanId, $page);
        if ($preview === null || $preview['path'] === '') {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.preview_not_found'),
                errorCode: 'preview_not_found',
                httpStatus: 404,
            );
        }

        $disk = Storage::disk($preview['disk']);
        if (! $disk->exists($preview['path'])) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.preview_not_found'),
                errorCode: 'preview_not_found',
                httpStatus: 404,
            );
        }

        $region = $bbox->clamp();
        if ($region->w <= 0.0 || $region->h <= 0.0) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.validation.invalid_bbox'),
                errorCode: 'invalid_bbox',
                httpStatus: 422,
            );
        }

        $requestedDriver = is_string($overrides['driver'] ?? null) && trim($overrides['driver']) !== ''
            ? trim($overrides['driver'])
            : null;
        $startedAt = hrtime(true);

        return $this->scratchFiles->withWorkspace(function (string $workspace) use (
            $scanId,
            $page,
            $region,
            $preview,
            $disk,
            $overrides,
            $requestedDriver,
            $startedAt,
        ): array {
            $ext = str_contains($preview['mimeType'], 'jpeg') ? 'jpg' : 'png';
            $localPath = $workspace.DIRECTORY_SEPARATOR."page-{$page}.{$ext}";
            $bytes = $disk->get($preview['path']);

            if (! is_string($bytes) || $bytes === '' || @file_put_contents($localPath, $bytes, LOCK_EX) === false) {
                throw new OcrException(
                    message: (string) __('anagnosis::ocr.errors.preview_not_found'),
                    errorCode: 'preview_not_found',
                    httpStatus: 404,
                );
            }

            $mergedOverrides = [
                ...$overrides,
                'page_number' => $page,
            ];

            if (! array_key_exists('user_words_path', $mergedOverrides)) {
                $userWords = config('ocr.drivers.tesseract.user_words_path');
                if (is_string($userWords) && trim($userWords) !== '') {
                    $mergedOverrides['user_words_path'] = trim($userWords);
                }
            }

            if (! array_key_exists('user_patterns_path', $mergedOverrides)) {
                $userPatterns = config('ocr.drivers.tesseract.user_patterns_path');
                if (is_string($userPatterns) && trim($userPatterns) !== '') {
                    $mergedOverrides['user_patterns_path'] = trim($userPatterns);
                }
            }

            $driverUsed = 'tesseract';

            if ($this->ocrManager->isFaked() || $requestedDriver === 'fixture') {
                $driver = $this->ocrManager->isFaked()
                    ? $this->ocrManager->resolveDriver()
                    : new FixtureDriver;
                $driverUsed = $driver->name();
                $input = OcrDocumentInput::fromPath($localPath, basename($localPath), $preview['mimeType']);
                $options = new OcrOptions(
                    region: $region,
                    pageNumbers: [$page],
                    useCache: false,
                    fixtureKey: is_string($overrides['fixture_key'] ?? null) ? $overrides['fixture_key'] : null,
                );
                $scanResult = $driver->scan($input, $options);
                $pageResult = $scanResult->page($page) ?? ($scanResult->pages[0] ?? null);
            } else {
                $tesseract = $this->ocrManager->resolveDriver('tesseract');
                if (! $tesseract instanceof TesseractDriver) {
                    throw new OcrException(
                        message: (string) __('anagnosis::ocr.errors.reocr_unavailable'),
                        errorCode: 'reocr_unavailable',
                        httpStatus: 503,
                    );
                }

                try {
                    $pageResult = $tesseract->reocrRegion($localPath, $region, $mergedOverrides);
                } catch (BinaryNotFoundException $e) {
                    throw new BinaryNotFoundException(
                        binary: $e->binary,
                        message: (string) __('anagnosis::ocr.errors.reocr_unavailable'),
                        previous: $e,
                    );
                }
            }

            $durationMs = round((hrtime(true) - $startedAt) / 1_000_000.0, 2);
            $confidence = $pageResult !== null ? $pageResult->averageConfidence : 0.0;

            return [
                'scan_id' => $scanId,
                'page' => $page,
                'bbox' => $region->toArray(),
                'text' => $pageResult !== null ? $pageResult->text() : '',
                'confidence' => $confidence,
                'average_confidence' => $confidence,
                'words' => $pageResult !== null
                    ? array_map(static fn (OcrWord $word): array => $word->toArray(), $pageResult->words)
                    : [],
                'duration_ms' => $durationMs,
                'driver' => $driverUsed,
            ];
        });
    }
}
