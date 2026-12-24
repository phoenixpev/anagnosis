<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Ai\Privacy\AiConsentValidator;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\ExecutionTrace;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\PiiFinding;
use Phoenixpev\Anagnosis\Data\TemplateMatchResult;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\PdfTextLayerMode;
use Phoenixpev\Anagnosis\Enums\RetentionPolicy;
use Phoenixpev\Anagnosis\Events\OcrCompleted;
use Phoenixpev\Anagnosis\Events\OcrFailed;
use Phoenixpev\Anagnosis\Events\OcrLowConfidenceDetected;
use Phoenixpev\Anagnosis\Events\OcrPageProcessed;
use Phoenixpev\Anagnosis\Events\OcrPagesProcessed;
use Phoenixpev\Anagnosis\Events\OcrStarted;
use Phoenixpev\Anagnosis\Events\OcrTemplateApplied;
use Phoenixpev\Anagnosis\Events\OcrTemplateMatched;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\PdfPasswordRequiredException;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrDocument;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\PiiDetector;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Phoenixpev\Anagnosis\Templates\TemplateExtractor;
use Phoenixpev\Anagnosis\Templates\TemplateMatcher;
use Symfony\Component\Process\Process;

/**
 * Orchestrates sync and queued OCR scan creation across multipart uploads and browser_wasm JSON payloads.
 */
final class CreateScanAction
{
    public function __construct(
        private readonly OcrManager $ocrManager,
        private readonly WorkspaceStore $workspaceStore,
        private readonly TemplateStore $templateStore,
        private readonly TemplateMatcher $templateMatcher,
        private readonly TemplateExtractor $templateExtractor,
        private readonly OcrTargetRegistry $targetRegistry,
        private readonly AuditLoggerContract $auditLogger,
        private readonly GetScanAction $getScanAction,
        private readonly PiiDetector $piiDetector = new PiiDetector,
        private readonly PurePhpPdfInspector $pdfInspector = new PurePhpPdfInspector,
        private readonly FileSecurityValidator $securityValidator = new FileSecurityValidator,
        private readonly BinaryLocator $binaryLocator = new BinaryLocator,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array{http_status: int, payload: array<string, mixed>}
     */
    public function execute(
        array $params,
        ?Authenticatable $user = null,
        ?string $sessionId = null,
        ?string $ipAddress = null,
    ): array {
        $scanId = is_string($params['scan_id'] ?? null) && $params['scan_id'] !== ''
            ? $params['scan_id']
            : (string) Str::uuid();

        $driverName = is_string($params['driver'] ?? null) && trim($params['driver']) !== ''
            ? trim($params['driver'])
            : $this->ocrManager->defaultDriver();

        try {
            $resolvedDriver = $this->ocrManager->resolveDriver($driverName);
        } catch (\InvalidArgumentException $e) {
            throw new OcrException(
                message: $e->getMessage(),
                errorCode: 'invalid_driver',
                httpStatus: 422,
                context: ['driver' => $driverName],
                previous: $e,
            );
        }

        $driverProfile = $resolvedDriver->privacyProfile();
        if ($driverProfile->requiresConsent) {
            (new AiConsentValidator)->validate($driverName, $driverProfile, [
                'ai_consent_confirmed' => filter_var($params['ai_consent_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'ai_consent_provider' => $params['ai_consent_provider'] ?? null,
                'ai_consent_policy_hash' => $params['ai_consent_policy_hash'] ?? null,
            ]);
        }

        $profileValue = is_string($params['profile'] ?? null) && trim($params['profile']) !== ''
            ? trim($params['profile'])
            : $this->ocrManager->defaultProfile()->value;
        $profile = OcrProfile::tryFrom($profileValue) ?? $this->ocrManager->defaultProfile();
        $languages = $this->normalizeStringList($params['languages'] ?? null);
        $pdfTextLayerMode = is_string($params['pdf_text_layer_mode'] ?? null)
            ? (PdfTextLayerMode::tryFrom($params['pdf_text_layer_mode']) ?? PdfTextLayerMode::Skip)
            : PdfTextLayerMode::Skip;
        $pdfPassword = is_string($params['pdf_password'] ?? null) && $params['pdf_password'] !== ''
            ? $params['pdf_password']
            : null;
        $targetKey = is_string($params['target_key'] ?? null) && trim($params['target_key']) !== ''
            ? trim($params['target_key'])
            : null;
        $templateId = is_string($params['template_id'] ?? null) && trim($params['template_id']) !== ''
            ? trim($params['template_id'])
            : 'auto';
        $fixtureKey = is_string($params['fixture_key'] ?? null) && trim($params['fixture_key']) !== ''
            ? trim($params['fixture_key'])
            : null;
        $preprocessOverrides = $this->normalizeArray($params['preprocess_overrides'] ?? null);
        $async = (bool) ($params['async'] ?? false);
        $deferred = (bool) ($params['deferred'] ?? false);
        $zeroServerImage = (bool) ($params['zero_server_image'] ?? false);
        $retentionValue = config('ocr.storage.retention.default_policy', RetentionPolicy::Ephemeral->value);
        $retentionPolicy = is_string($retentionValue) ? $retentionValue : RetentionPolicy::Ephemeral->value;

        $owner = $this->resolveOwner($user);
        [$ownerType, $ownerId] = $this->resolveOwnerIdentifiers($user, $owner);
        $userId = $this->resolveUserId($user);
        $diskName = $this->defaultTempDisk();

        // Branch 1: pre-extracted browser_wasm JSON payload (zero server OCR or image retention).
        if ($driverName === 'browser_wasm' && array_key_exists('browser_result', $params)) {
            return $this->handleBrowserWasm(
                scanId: $scanId,
                browserResult: $params['browser_result'],
                originalFilename: is_string($params['original_filename'] ?? null) && $params['original_filename'] !== ''
                    ? $params['original_filename']
                    : 'browser-scan',
                profile: $profile,
                targetKey: $targetKey,
                templateId: $templateId,
                owner: $owner,
                ownerType: $ownerType,
                ownerId: $ownerId,
                sessionId: $sessionId,
                userId: $userId,
                diskName: $diskName,
                retentionPolicy: $retentionPolicy,
                zeroServerImage: $zeroServerImage,
                ipAddress: $ipAddress,
            );
        }

        $files = $this->extractUploadedFiles($params);
        if ($files === []) {
            throw new OcrException(
                message: 'Please provide a file, files[], or browser_result payload.',
                errorCode: 'missing_document',
                httpStatus: 422,
            );
        }

        $maxChunkTotalKb = $this->intConfig('ocr.limits.max_chunk_total_kb', 102400);
        $totalSizeBytes = 0;
        foreach ($files as $uploadedFile) {
            $filePath = $uploadedFile->getRealPath();
            if (! is_string($filePath) || $filePath === '') {
                throw new OcrException('Uploaded file could not be read.', 'upload_path_invalid', 422);
            }
            $size = @filesize($filePath);
            if ($size !== false && $size > 0) {
                $totalSizeBytes += $size;
            }
        }
        if ($totalSizeBytes > $maxChunkTotalKb * 1024) {
            throw new OcrException(
                message: "Combined upload size exceeds the maximum allowed limit of {$maxChunkTotalKb} KB.",
                errorCode: 'chunk_size_exceeded',
                httpStatus: 422,
                context: [
                    'max_chunk_total_kb' => $maxChunkTotalKb,
                    'actual_total_bytes' => $totalSizeBytes,
                ],
            );
        }

        $primaryFile = $files[0];
        $originalFilename = $primaryFile->getClientOriginalName() !== ''
            ? $primaryFile->getClientOriginalName()
            : 'document';
        $realPath = $primaryFile->getRealPath();
        if (! is_string($realPath) || $realPath === '') {
            throw new OcrException('Uploaded file could not be read.', 'upload_path_invalid', 422);
        }

        $sniffedMime = $this->securityValidator->detectMagicMimeType($realPath);
        $documentInput = OcrDocumentInput::fromPath(
            path: $realPath,
            originalFilename: $originalFilename,
            mimeType: $sniffedMime,
            pdfPassword: $pdfPassword,
        );

        // Validate magic-byte MIME, size, page count, and AV hook before persisting or executing.
        $verifiedMime = $this->securityValidator->validate($documentInput);
        $safeExt = $this->securityValidator->safeExtensionForMime($verifiedMime);
        $storedPath = "anagnosis/scans/{$scanId}/original.{$safeExt}";
        $disk = Storage::disk($diskName);

        $stream = @fopen($realPath, 'rb');
        if ($stream === false) {
            throw new OcrException('Uploaded file could not be opened.', 'upload_path_invalid', 422);
        }

        try {
            $disk->put($storedPath, $stream);
        } finally {
            fclose($stream);
        }

        // Check encrypted PDFs before rasterizing or queueing (never log or persist pdfPassword).
        if ($verifiedMime === 'application/pdf' && $pdfPassword === null && $this->pdfInspector->isEncrypted($realPath)) {
            $meta = $this->buildMeta(
                scanId: $scanId,
                status: 'failed',
                progress: ['processed_pages' => 0, 'total_pages' => 0, 'percent' => 0],
                ownerType: $ownerType,
                ownerId: $ownerId,
                sessionId: $sessionId,
                originalFilename: $originalFilename,
                mimeType: $verifiedMime,
                fileHash: $documentInput->fileHash,
                disk: $diskName,
                originalPath: $storedPath,
                pageCount: 0,
                driver: $driverName,
                profile: $profile->value,
                targetKey: $targetKey,
                retentionPolicy: $retentionPolicy,
                passwordRequired: true,
            );
            $this->workspaceStore->putScan($scanId, $meta);

            throw new PdfPasswordRequiredException(
                scanId: $scanId,
                message: (string) __('anagnosis::ocr.errors.pdf_password_required'),
            );
        }

        // Store additional uploaded files privately for multi-file virtual documents.
        $storedPaths = [$storedPath];
        foreach (array_slice($files, 1) as $index => $extraFile) {
            $extraPath = $extraFile->getRealPath();
            if (! is_string($extraPath) || $extraPath === '') {
                continue;
            }
            $extraInput = OcrDocumentInput::fromPath($extraPath, $extraFile->getClientOriginalName());
            $extraMime = $this->securityValidator->validate($extraInput);
            $extraExt = $this->securityValidator->safeExtensionForMime($extraMime);
            $extraTarget = "anagnosis/scans/{$scanId}/source-".($index + 2).".{$extraExt}";
            $extraStream = @fopen($extraPath, 'rb');
            if ($extraStream !== false) {
                try {
                    $disk->put($extraTarget, $extraStream);
                    $storedPaths[] = $extraTarget;
                } finally {
                    fclose($extraStream);
                }
            }
        }

        $estimatedPages = $verifiedMime === 'application/pdf'
            ? max(1, $this->pdfInspector->pageCount($realPath))
            : count($storedPaths);

        $meta = $this->buildMeta(
            scanId: $scanId,
            status: $async || $deferred ? 'queued' : 'processing',
            progress: ['processed_pages' => 0, 'total_pages' => $estimatedPages, 'percent' => 0],
            ownerType: $ownerType,
            ownerId: $ownerId,
            sessionId: $sessionId,
            originalFilename: $originalFilename,
            mimeType: $verifiedMime,
            fileHash: $documentInput->fileHash,
            disk: $diskName,
            originalPath: $storedPath,
            pageCount: $estimatedPages,
            driver: $driverName,
            profile: $profile->value,
            targetKey: $targetKey,
            retentionPolicy: $retentionPolicy,
            passwordRequired: false,
            extraPaths: count($storedPaths) > 1 ? array_slice($storedPaths, 1) : [],
        );

        $this->workspaceStore->putScan($scanId, $meta);

        if ($deferred) {
            return [
                'http_status' => 202,
                'payload' => $this->getScanAction->execute($scanId, $meta),
            ];
        }

        if ($async) {
            $queueName = is_string(config('ocr.queues.queue')) && config('ocr.queues.queue') !== ''
                ? (string) config('ocr.queues.queue')
                : 'ocr';
            $queueConnection = config('ocr.queues.connection');

            $job = new ProcessOcrDocument(
                scanId: $scanId,
                driver: $driverName,
                profile: $profile->value,
                languages: $languages,
                pdfTextLayerMode: $pdfTextLayerMode->value,
                targetKey: $targetKey,
                templateId: $templateId,
                fixtureKey: $fixtureKey,
                preprocessOverrides: $preprocessOverrides,
                userId: $userId,
                encryptedPdfPassword: $pdfPassword !== null ? Crypt::encryptString($pdfPassword) : null,
            );
            $job->onQueue($queueName);
            if (is_string($queueConnection) && $queueConnection !== '') {
                $job->onConnection($queueConnection);
            }

            dispatch($job);

            return [
                'http_status' => 202,
                'payload' => $this->getScanAction->execute($scanId, $meta),
            ];
        }

        $completedMeta = $this->runScan(
            scanId: $scanId,
            meta: $meta,
            localFiles: array_map(static fn (UploadedFile $file): array => [
                'path' => (string) $file->getRealPath(),
                'originalFilename' => $file->getClientOriginalName() !== '' ? $file->getClientOriginalName() : 'document',
            ], $files),
            driverName: $driverName,
            profile: $profile,
            languages: $languages,
            pdfTextLayerMode: $pdfTextLayerMode,
            pdfPassword: $pdfPassword,
            targetKey: $targetKey,
            templateId: $templateId,
            fixtureKey: $fixtureKey,
            preprocessOverrides: $preprocessOverrides,
            owner: $owner,
            userId: $userId,
            ipAddress: $ipAddress,
        );

        return [
            'http_status' => 200,
            'payload' => $this->getScanAction->execute($scanId, $completedMeta),
        ];
    }

    /**
     * Execute OCR synchronously for an already-persisted scan (reused by ProcessOcrDocument job).
     *
     * @param  array<string, mixed>  $meta
     * @param  list<array{path: string, originalFilename: string}>  $localFiles
     * @param  list<string>  $languages
     * @param  array<string, mixed>  $preprocessOverrides
     * @return array<string, mixed>
     */
    public function runScan(
        string $scanId,
        array $meta,
        array $localFiles,
        string $driverName,
        OcrProfile $profile,
        array $languages,
        PdfTextLayerMode $pdfTextLayerMode,
        #[\SensitiveParameter] ?string $pdfPassword,
        ?string $targetKey,
        ?string $templateId,
        ?string $fixtureKey,
        array $preprocessOverrides,
        ?Model $owner,
        ?string $userId,
        ?string $ipAddress,
    ): array {
        $pending = $this->ocrManager->driver($driverName)
            ->usingProfile($profile)
            ->pdfTextLayerMode($pdfTextLayerMode);

        if ($languages !== []) {
            $pending = $pending->languages($languages);
        }

        if ($pdfPassword !== null) {
            $pending = $pending->withPassword($pdfPassword);
        }

        if ($fixtureKey !== null) {
            $pending = $pending->withFixtureKey($fixtureKey);
        }

        if ($preprocessOverrides !== []) {
            $pending = $pending->withPreprocessOverrides($preprocessOverrides);
        }

        if ($targetKey !== null) {
            $pending = $pending->withTarget($targetKey);
        }

        if ($templateId !== null && $templateId !== 'auto') {
            $pending = $pending->withTemplate($templateId);
        }

        $locality = $pending->driver()->privacyProfile()->locality;
        $primaryFileHash = is_string($meta['fileHash'] ?? null) ? $meta['fileHash'] : null;

        OcrStarted::dispatch($scanId, $driverName, $profile, $locality, $userId, $primaryFileHash);

        try {
            $results = [];
            foreach ($localFiles as $entry) {
                $input = OcrDocumentInput::fromPath(
                    path: $entry['path'],
                    originalFilename: $entry['originalFilename'],
                    pdfPassword: $pdfPassword,
                );
                $results[] = $pending->scan($input);
            }

            $result = count($results) === 1 ? $results[0] : $this->mergeResults($scanId, $results);
        } catch (\Throwable $e) {
            $errorCode = $e instanceof OcrException ? $e->errorCode : 'scan_failed';
            $meta['status'] = 'failed';
            $this->workspaceStore->putScan($scanId, $meta);

            OcrFailed::dispatch($scanId, $driverName, $errorCode, $e->getMessage(), $userId);

            throw $e;
        }

        $diskName = is_string($meta['disk'] ?? null) && $meta['disk'] !== '' ? $meta['disk'] : $this->defaultTempDisk();
        $firstPreviewLocalPath = $this->generateAndStorePreviews($scanId, $diskName, $localFiles, $result, $pdfPassword);

        [$result, $templateMeta] = $this->applyTemplates(
            scanId: $scanId,
            result: $result,
            templateId: $templateId,
            targetKey: $targetKey,
            owner: $owner,
            userId: $userId,
            documentImagePath: $firstPreviewLocalPath,
        );

        $piiFindings = $this->detectPii($result);
        $this->dispatchPageAndCompletionEvents($scanId, $result, $userId);

        $meta['status'] = 'completed';
        $meta['pageCount'] = count($result->pages);
        $meta['progress'] = [
            'processed_pages' => count($result->pages),
            'total_pages' => count($result->pages),
            'percent' => 100,
        ];
        $meta['piiFindings'] = array_map(static fn (PiiFinding $finding): array => $finding->toArray(), $piiFindings);
        $meta['templateProvenance'] = $templateMeta['provenance'];
        $meta['redactionZones'] = $templateMeta['redaction_zones'];

        $this->workspaceStore->putScan($scanId, $meta, $result);

        $this->auditLogger->log(
            action: AuditAction::Scan,
            locality: $result->trace->dataLocality,
            driver: $result->trace->driver,
            fileHash: $result->fileHash !== '' ? $result->fileHash : $primaryFileHash,
            userId: $userId,
            owner: $owner,
            ipAddress: $ipAddress,
            metadata: [
                'scan_id' => $scanId,
                'page_count' => count($result->pages),
                'profile' => $profile->value,
                'average_confidence' => $result->averageConfidence,
            ],
        );

        return $meta;
    }

    /**
     * @return array{http_status: int, payload: array<string, mixed>}
     */
    private function handleBrowserWasm(
        string $scanId,
        mixed $browserResult,
        string $originalFilename,
        OcrProfile $profile,
        ?string $targetKey,
        ?string $templateId,
        ?Model $owner,
        ?string $ownerType,
        ?string $ownerId,
        ?string $sessionId,
        ?string $userId,
        string $diskName,
        string $retentionPolicy,
        bool $zeroServerImage,
        ?string $ipAddress,
    ): array {
        $pending = $this->ocrManager->driver('browser_wasm')
            ->usingProfile($profile)
            ->withCustomOptions(['browser_result' => $browserResult]);

        if ($targetKey !== null) {
            $pending = $pending->withTarget($targetKey);
        }

        // Synthetic metadata descriptor since zero server image bytes were uploaded.
        $input = new OcrDocumentInput(
            path: '',
            originalFilename: $originalFilename,
            mimeType: 'application/json',
            fileHash: is_array($browserResult) && is_string($browserResult['file_hash'] ?? null)
                ? $browserResult['file_hash']
                : '',
            sizeBytes: 0,
            metadata: ['browser_result' => $browserResult, 'zero_server_image' => $zeroServerImage],
        );

        OcrStarted::dispatch($scanId, 'browser_wasm', $profile, DataLocality::Browser, $userId, $input->fileHash);

        try {
            $result = $pending->scan($input);
        } catch (\Throwable $e) {
            $errorCode = $e instanceof OcrException ? $e->errorCode : 'browser_wasm_failed';
            $redactedMessage = (new LogRedactor)->redactString($e->getMessage());
            OcrFailed::dispatch($scanId, 'browser_wasm', $errorCode, $redactedMessage, $userId);

            throw $e;
        }

        [$result, $templateMeta] = $this->applyTemplates(
            scanId: $scanId,
            result: $result,
            templateId: $templateId,
            targetKey: $targetKey,
            owner: $owner,
            userId: $userId,
            documentImagePath: null,
        );

        $piiFindings = $this->detectPii($result);
        $this->dispatchPageAndCompletionEvents($scanId, $result, $userId);

        $meta = $this->buildMeta(
            scanId: $scanId,
            status: 'completed',
            progress: [
                'processed_pages' => count($result->pages),
                'total_pages' => count($result->pages),
                'percent' => 100,
            ],
            ownerType: $ownerType,
            ownerId: $ownerId,
            sessionId: $sessionId,
            originalFilename: $originalFilename,
            mimeType: 'application/json',
            fileHash: $result->fileHash,
            disk: $diskName,
            originalPath: null,
            pageCount: count($result->pages),
            driver: 'browser_wasm',
            profile: $profile->value,
            targetKey: $targetKey,
            retentionPolicy: $retentionPolicy,
            passwordRequired: false,
        );
        $meta['zeroServerImage'] = $zeroServerImage;
        $meta['piiFindings'] = array_map(static fn (PiiFinding $finding): array => $finding->toArray(), $piiFindings);
        $meta['templateProvenance'] = $templateMeta['provenance'];
        $meta['redactionZones'] = $templateMeta['redaction_zones'];

        $this->workspaceStore->putScan($scanId, $meta, $result);

        $this->auditLogger->log(
            action: AuditAction::Scan,
            locality: DataLocality::Browser,
            driver: 'browser_wasm',
            fileHash: $result->fileHash !== '' ? $result->fileHash : null,
            userId: $userId,
            owner: $owner,
            ipAddress: $ipAddress,
            metadata: [
                'scan_id' => $scanId,
                'page_count' => count($result->pages),
                'zero_server_image' => $zeroServerImage,
            ],
        );

        return [
            'http_status' => 200,
            'payload' => $this->getScanAction->execute($scanId, $meta),
        ];
    }

    /**
     * @param  list<array{path: string, originalFilename: string}>  $localFiles
     */
    private function generateAndStorePreviews(
        string $scanId,
        string $diskName,
        array $localFiles,
        OcrResult $result,
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): ?string {
        $disk = Storage::disk($diskName);
        $pageNumber = 1;
        $firstLocalPath = null;

        foreach ($localFiles as $entry) {
            $filePath = $entry['path'];
            if (! is_file($filePath)) {
                continue;
            }

            $mime = $this->securityValidator->detectMagicMimeType($filePath);

            if (str_starts_with($mime, 'image/')) {
                $pngInfo = $this->renderImageAsPng($filePath);
                if ($pngInfo !== null) {
                    $previewPath = "anagnosis/scans/{$scanId}/previews/page-{$pageNumber}.png";
                    $disk->put($previewPath, $pngInfo['bytes']);
                    $this->workspaceStore->putPagePreview(
                        $scanId,
                        $pageNumber,
                        $diskName,
                        $previewPath,
                        'image/png',
                        $pngInfo['width'],
                        $pngInfo['height'],
                        false,
                    );
                    if ($firstLocalPath === null) {
                        $firstLocalPath = $filePath;
                    }
                    $pageNumber++;

                    continue;
                }
            }

            if ($mime === 'application/pdf') {
                $pdftoppm = $this->binaryLocator->locate(
                    'pdftoppm',
                    is_string(config('ocr.drivers.pdf_native.pdftoppm_binary'))
                        ? (string) config('ocr.drivers.pdf_native.pdftoppm_binary')
                        : null,
                );

                if ($pdftoppm !== null) {
                    $pageNumber = $this->renderPdfPreviewsWithPoppler(
                        scanId: $scanId,
                        diskName: $diskName,
                        pdfPath: $filePath,
                        pdftoppm: $pdftoppm,
                        startPageNumber: $pageNumber,
                        maxPages: max(1, count($result->pages)),
                        pdfPassword: $pdfPassword,
                    );
                } else {
                    $pageNumber += max(1, count($result->pages));
                }

                continue;
            }

            $pageNumber++;
        }

        return $firstLocalPath;
    }

    /**
     * @return array{bytes: string, width: int, height: int}|null
     */
    private function renderImageAsPng(string $path): ?array
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $info = @getimagesize($path);
        $maxMp = $this->intConfig('ocr.limits.max_image_megapixels', 50);
        if (is_array($info) && $info[0] > 0 && $info[1] > 0 && (($info[0] * $info[1]) / 1_000_000.0) > $maxMp) {
            return null;
        }

        $bytes = @file_get_contents($path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (! $image instanceof \GdImage) {
            return null;
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            ob_start();
            $ok = imagepng($image, null, 6);
            $pngBytes = ob_get_clean();
            if (! $ok || ! is_string($pngBytes) || $pngBytes === '') {
                return null;
            }

            return ['bytes' => $pngBytes, 'width' => $width, 'height' => $height];
        } finally {
            unset($image);
        }
    }

    private function renderPdfPreviewsWithPoppler(
        string $scanId,
        string $diskName,
        string $pdfPath,
        string $pdftoppm,
        int $startPageNumber,
        int $maxPages,
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): int {
        $disk = Storage::disk($diskName);
        $nextPage = $startPageNumber;
        $effectiveMaxPages = max(1, min($maxPages, $this->intConfig('ocr.limits.max_pdf_pages', 50)));
        $configuredMaxMp = $this->intConfig('ocr.limits.max_image_megapixels', 50);
        $maxSide = max(1, (int) floor(sqrt($configuredMaxMp * 1_000_000.0)));
        $scaleTo = min($maxSide, 1650);

        $this->scratchFiles->withWorkspace(function (string $workspace) use (
            $scanId,
            $diskName,
            $disk,
            $pdfPath,
            $pdftoppm,
            $effectiveMaxPages,
            $scaleTo,
            $pdfPassword,
            &$nextPage,
        ): void {
            $outPrefix = $workspace.DIRECTORY_SEPARATOR.'page';
            $timeout = $this->intConfig('ocr.limits.process_timeout_seconds', 60);

            $args = [
                $pdftoppm,
                '-png',
                '-r', '150',
                '-scale-to', (string) $scaleTo,
                '-f', '1',
                '-l', (string) $effectiveMaxPages,
            ];

            if ($pdfPassword !== null && $pdfPassword !== '') {
                $args[] = '-upw';
                $args[] = $pdfPassword;
            }

            $args[] = $pdfPath;
            $args[] = $outPrefix;

            $process = new Process($args);
            $process->setTimeout($timeout);
            $process->run();

            if (! $process->isSuccessful()) {
                return;
            }

            $files = glob($workspace.DIRECTORY_SEPARATOR.'page-*.png') ?: [];
            sort($files, SORT_NATURAL);

            foreach ($files as $pngFile) {
                $bytes = @file_get_contents($pngFile);
                $info = @getimagesize($pngFile);
                if (! is_string($bytes) || $bytes === '' || ! is_array($info)) {
                    continue;
                }

                $previewPath = "anagnosis/scans/{$scanId}/previews/page-{$nextPage}.png";
                $disk->put($previewPath, $bytes);
                $this->workspaceStore->putPagePreview(
                    $scanId,
                    $nextPage,
                    $diskName,
                    $previewPath,
                    'image/png',
                    $info[0],
                    $info[1],
                    false,
                );
                $nextPage++;
            }
        });

        return $nextPage;
    }

    /**
     * @return array{0: OcrResult, 1: array{provenance: array<string, mixed>, redaction_zones: list<array<string, mixed>>}}
     */
    private function applyTemplates(
        string $scanId,
        OcrResult $result,
        ?string $templateId,
        ?string $targetKey,
        ?Model $owner,
        ?string $userId,
        ?string $documentImagePath,
    ): array {
        $emptyMeta = ['provenance' => [], 'redaction_zones' => []];

        if ($templateId === 'none') {
            return [$result, $emptyMeta];
        }

        $selectedTemplate = null;
        $matchResult = null;

        if ($templateId !== null && $templateId !== '' && $templateId !== 'auto') {
            try {
                $selectedTemplate = $this->templateStore->find($templateId, $owner);
            } catch (\Throwable) {
                return [$result, $emptyMeta];
            }

            if ($selectedTemplate === null) {
                return [$result, $emptyMeta];
            }

            $shift = $this->templateMatcher->shiftForTemplate($result, $selectedTemplate);
            $matchResult = new TemplateMatchResult(
                decision: 'manual',
                appliedTemplateId: $selectedTemplate->id ?? $selectedTemplate->slug,
                appliedTemplateName: $selectedTemplate->name,
                score: 1.0,
                shift: $shift,
            );
        } else {
            try {
                $templates = $this->templateStore->activeFor($owner);
            } catch (\Throwable) {
                // Tier 1 apps run without ocr_templates table migrated.
                return [$result, $emptyMeta];
            }

            if ($templates->isEmpty()) {
                return [$result, $emptyMeta];
            }

            $matchResult = $this->templateMatcher->match(
                result: $result,
                templates: $templates,
                documentImagePath: $documentImagePath,
                dispatchEvents: false,
                userId: $userId,
            );

            if ($matchResult->decision === 'auto_applied' && $matchResult->appliedTemplateId !== null) {
                $selectedTemplate = $templates->first(
                    static fn (OcrTemplateData $t): bool => ($t->id === $matchResult->appliedTemplateId || $t->slug === $matchResult->appliedTemplateId),
                );
            }
        }

        if (! $selectedTemplate instanceof OcrTemplateData) {
            if ($matchResult->decision !== 'none') {
                OcrTemplateMatched::dispatch($scanId, $matchResult, $userId);
            }

            return [$result->withTemplateMatch($matchResult), $emptyMeta];
        }

        $knownPaths = $this->knownTargetFieldPaths($targetKey ?? $selectedTemplate->targetKey);
        $extracted = $this->templateExtractor->extract($result, $selectedTemplate, $matchResult->shift, $knownPaths);

        if ($matchResult->decision === 'auto_applied') {
            OcrTemplateMatched::dispatch($scanId, $matchResult, $userId);
            OcrTemplateApplied::dispatch(
                $scanId,
                $selectedTemplate->id ?? $selectedTemplate->slug,
                $selectedTemplate->version,
                'auto_applied',
                $extracted['fields'],
                $userId,
            );
        } elseif ($matchResult->decision === 'manual') {
            OcrTemplateApplied::dispatch(
                $scanId,
                $selectedTemplate->id ?? $selectedTemplate->slug,
                $selectedTemplate->version,
                'manual',
                $extracted['fields'],
                $userId,
            );
        }

        $updated = $result->withTemplateMatch($matchResult, $extracted['fields']);
        if ($extracted['warnings'] !== []) {
            $updated = $updated->withWarnings([...$updated->warnings, ...$extracted['warnings']]);
        }

        return [
            $updated,
            [
                'provenance' => $extracted['provenance'],
                'redaction_zones' => $extracted['redaction_zones'],
            ],
        ];
    }

    /**
     * @return list<string>|null
     */
    private function knownTargetFieldPaths(?string $targetKey): ?array
    {
        if ($targetKey === null || $targetKey === '') {
            return null;
        }

        $target = $this->targetRegistry->get($targetKey);
        if ($target === null) {
            return null;
        }

        $paths = [...$target->allowedFieldKeys()];
        foreach ($target->getRelations() as $relation) {
            $paths[] = $relation->key();
            foreach ($relation->getFields() as $field) {
                $paths[] = $relation->key().'.'.$field->key();
            }
        }

        return $paths;
    }

    /**
     * @return list<PiiFinding>
     */
    private function detectPii(OcrResult $result): array
    {
        $findings = [];
        foreach ($result->pages as $page) {
            foreach ($this->piiDetector->detect($page->text(), $page->pageNumber) as $finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    private function dispatchPageAndCompletionEvents(string $scanId, OcrResult $result, ?string $userId): void
    {
        $totalPages = count($result->pages);
        $rawThreshold = config('ocr.drivers.tesseract.auto_retry_threshold', 0.55);
        $threshold = is_int($rawThreshold) || is_float($rawThreshold) || is_numeric($rawThreshold)
            ? (float) $rawThreshold
            : 0.55;

        foreach ($result->pages as $page) {
            OcrPageProcessed::dispatch(
                $scanId,
                $page->pageNumber,
                $totalPages,
                $page->averageConfidence,
                $page->sourceType,
                $page->isBlankCandidate,
            );

            if ($page->averageConfidence < $threshold && ! $page->isBlankCandidate) {
                OcrLowConfidenceDetected::dispatch(
                    $scanId,
                    $page->averageConfidence,
                    $threshold,
                    $page->pageNumber,
                );
            }
        }

        if ($totalPages > 0 && $result->averageConfidence < $threshold) {
            OcrLowConfidenceDetected::dispatch($scanId, $result->averageConfidence, $threshold);
        }

        OcrCompleted::dispatch($scanId, $result, $userId);
        OcrPagesProcessed::dispatch(
            $scanId,
            $totalPages,
            $result->trace->driver,
            $result->trace->dataLocality,
            $userId,
            $result->fileHash !== '' ? $result->fileHash : null,
            $result->trace->stageTimingsMs,
        );
    }

    /**
     * @param  list<OcrResult>  $results
     */
    private function mergeResults(string $scanId, array $results): OcrResult
    {
        $pages = [];
        $pageNumber = 1;
        $texts = [];
        $markdowns = [];
        $warnings = [];
        $confidenceSum = 0.0;
        $stageTimings = [];
        $allCacheHit = true;
        $retryCount = 0;

        foreach ($results as $subResult) {
            $texts[] = $subResult->text;
            if ($subResult->markdown !== null && $subResult->markdown !== '') {
                $markdowns[] = $subResult->markdown;
            }
            foreach ($subResult->warnings as $warning) {
                $warnings[] = $warning;
            }
            foreach ($subResult->trace->stageTimingsMs as $stage => $ms) {
                $stageTimings[$stage] = round(($stageTimings[$stage] ?? 0.0) + $ms, 2);
            }
            $allCacheHit = $allCacheHit && $subResult->trace->cacheHit;
            $retryCount += $subResult->trace->retryCount;
            foreach ($subResult->pages as $page) {
                $pages[] = new OcrPageResult(
                    pageNumber: $pageNumber++,
                    widthPx: $page->widthPx,
                    heightPx: $page->heightPx,
                    sourceType: $page->sourceType,
                    isBlankCandidate: $page->isBlankCandidate,
                    inkCoverageRatio: $page->inkCoverageRatio,
                    orientationDegrees: $page->orientationDegrees,
                    averageConfidence: $page->averageConfidence,
                    blocks: $page->blocks,
                    lines: $page->lines,
                    words: $page->words,
                );
                $confidenceSum += $page->averageConfidence;
            }
        }

        $first = $results[0];

        return new OcrResult(
            id: $scanId,
            text: implode("\n\n", $texts),
            markdown: $markdowns !== [] ? implode("\n\n---\n\n", $markdowns) : null,
            averageConfidence: $pages !== [] ? $confidenceSum / count($pages) : 0.0,
            fileHash: $first->fileHash,
            pages: $pages,
            qualityReport: $first->qualityReport,
            structuredPayload: $first->structuredPayload,
            barcodes: $first->barcodes,
            figures: $first->figures,
            templateMatch: null,
            extractedFields: [],
            trace: new ExecutionTrace(
                engine: $first->trace->engine,
                driver: $first->trace->driver,
                dataLocality: $first->trace->dataLocality,
                stageTimingsMs: $stageTimings,
                cacheHit: $allCacheHit,
                retryCount: $retryCount,
            ),
            duplicateOf: $first->duplicateOf,
            warnings: $warnings,
        );
    }

    /**
     * @param  array{processed_pages: int, total_pages: int, percent: int}  $progress
     * @param  list<string>  $extraPaths
     * @return array<string, mixed>
     */
    private function buildMeta(
        string $scanId,
        string $status,
        array $progress,
        ?string $ownerType,
        ?string $ownerId,
        ?string $sessionId,
        string $originalFilename,
        string $mimeType,
        string $fileHash,
        string $disk,
        ?string $originalPath,
        int $pageCount,
        string $driver,
        string $profile,
        ?string $targetKey,
        string $retentionPolicy,
        bool $passwordRequired,
        array $extraPaths = [],
    ): array {
        return [
            'scanId' => $scanId,
            'status' => $status,
            'progress' => $progress,
            'ownerType' => $ownerType,
            'ownerId' => $ownerId,
            'sessionId' => $sessionId,
            'originalFilename' => $originalFilename,
            'mimeType' => $mimeType,
            'fileHash' => $fileHash,
            'disk' => $disk,
            'originalPath' => $originalPath,
            'redactedPath' => null,
            'searchablePdfPath' => null,
            'extraPaths' => $extraPaths,
            'pageCount' => $pageCount,
            'driver' => $driver,
            'profile' => $profile,
            'targetKey' => $targetKey,
            'retentionPolicy' => $retentionPolicy,
            'passwordRequired' => $passwordRequired,
            'createdAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<UploadedFile>
     */
    private function extractUploadedFiles(array $params): array
    {
        $files = [];
        if (($params['file'] ?? null) instanceof UploadedFile) {
            $files[] = $params['file'];
        }

        if (is_array($params['files'] ?? null)) {
            foreach ($params['files'] as $file) {
                if ($file instanceof UploadedFile) {
                    $files[] = $file;
                }
            }
        }

        return $files;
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

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveOwnerIdentifiers(?Authenticatable $user, ?Model $owner): array
    {
        if ($owner !== null) {
            $key = $owner->getKey();
            if (is_string($key) || is_int($key)) {
                return [$owner->getMorphClass(), (string) $key];
            }
        }

        if ($user !== null) {
            $id = $user->getAuthIdentifier();
            if (is_string($id) || is_int($id)) {
                return [$user instanceof Model ? $user->getMorphClass() : null, (string) $id];
            }
        }

        return [null, null];
    }

    private function resolveUserId(?Authenticatable $user): ?string
    {
        $id = $user?->getAuthIdentifier();

        return is_string($id) || is_int($id) ? (string) $id : null;
    }

    private function defaultTempDisk(): string
    {
        $disk = config('ocr.storage.temp_disk', 'local');

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $result[] = trim($item);
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeArray(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function intConfig(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_int($value) || is_numeric($value) ? max(1, (int) $value) : $default;
    }
}
