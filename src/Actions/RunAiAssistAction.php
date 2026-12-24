<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Ai\ContextBudgetGuard;
use Phoenixpev\Anagnosis\Ai\DiffHunkBuilder;
use Phoenixpev\Anagnosis\Ai\Grounding\HallucinationGrounder;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Ai\Privacy\AiQuotaGuard;
use Phoenixpev\Anagnosis\Ai\Privacy\PiiPseudonymizer;
use Phoenixpev\Anagnosis\Ai\Privacy\SensitivePayloadStripper;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\AiStreamChunk;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Invokes OcrAiManager::run() or stream() with consent validation (428),
 * locality enforcement (403), budget guard (422), quota guard (429),
 * sensitive/redaction stripping, reversible PII pseudonymization, grounding,
 * diff hunks, and §3.7C SSE framing.
 */
final class RunAiAssistAction
{
    public function __construct(
        private readonly OcrAiManager $aiManager,
        private readonly WorkspaceStore $workspaceStore,
        private readonly OcrTargetRegistry $targetRegistry,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
        private readonly AiQuotaGuard $quotaGuard = new AiQuotaGuard,
        private readonly ContextBudgetGuard $budgetGuard = new ContextBudgetGuard,
        private readonly HallucinationGrounder $grounder = new HallucinationGrounder,
        private readonly DiffHunkBuilder $diffBuilder = new DiffHunkBuilder,
        private readonly PiiPseudonymizer $pseudonymizer = new PiiPseudonymizer,
        private readonly SensitivePayloadStripper $payloadStripper = new SensitivePayloadStripper,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return StreamedResponse|array<string, mixed>
     */
    public function execute(
        string $scanId,
        array $params,
        ?Authenticatable $user = null,
        ?string $ipAddress = null,
    ): StreamedResponse|array {
        $meta = $this->workspaceStore->getMeta($scanId);
        $result = $this->workspaceStore->getResult($scanId);

        if ($meta === null || $result === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $defaultProvider = $this->aiManager->defaultProviderKey();
        $rawProvider = $params['provider'] ?? null;
        if ($rawProvider !== null && ! is_string($rawProvider)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'ai_provider_not_allowed',
                httpStatus: 403,
            );
        }

        $providerKey = is_string($rawProvider) && trim($rawProvider) !== ''
            ? trim($rawProvider)
            : null;

        if ($defaultProvider === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.ai_disabled'),
                errorCode: 'ai_disabled',
                httpStatus: 404,
            );
        }

        if ($providerKey !== null && $providerKey !== $defaultProvider && ! $this->isProviderAllowlisted($providerKey)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'ai_provider_not_allowed',
                httpStatus: 403,
                context: ['provider' => $providerKey],
            );
        }

        $effectiveProviderKey = $providerKey ?? $defaultProvider;
        $actionKey = is_string($params['action_key'] ?? null) && trim($params['action_key']) !== ''
            ? trim($params['action_key'])
            : null;
        $scopeValue = is_string($params['scope'] ?? null) ? $params['scope'] : ContextScope::TextOnly->value;
        $scope = ContextScope::tryFrom($scopeValue) ?? ContextScope::TextOnly;
        $selectedText = is_string($params['selected_text'] ?? null) ? $params['selected_text'] : null;
        $pageNumbers = $this->normalizePageNumbers($params['page_numbers'] ?? null);
        $targetKey = is_string($params['target_key'] ?? null) && trim($params['target_key']) !== ''
            ? trim($params['target_key'])
            : (is_string($meta['targetKey'] ?? null) ? $meta['targetKey'] : null);
        $pseudonymize = (bool) ($params['pseudonymize_pii'] ?? config('ocr.ai.pseudonymize_pii_default', false));
        $stream = array_key_exists('stream', $params) ? (bool) $params['stream'] : true;

        $documentText = $this->buildScopedDocumentText($result, $scope, $selectedText, $pageNumbers);
        $prompt = $this->resolvePrompt($actionKey, $params['prompt'] ?? null);
        $sensitiveValues = $this->collectSensitiveValues($targetKey, $result, $params);
        $redactionZones = $this->collectRedactionZones($meta, $params);
        $consentMeta = [
            'ai_consent_confirmed' => filter_var($params['ai_consent_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'ai_consent_provider' => $params['ai_consent_provider'] ?? null,
            'ai_consent_policy_hash' => $params['ai_consent_policy_hash'] ?? null,
        ];

        $owner = $this->resolveOwner($user);
        $fileHash = $result->fileHash !== ''
            ? $result->fileHash
            : (is_string($meta['fileHash'] ?? null) ? $meta['fileHash'] : null);

        $effectiveProvider = $this->aiManager->provider($effectiveProviderKey);
        if ($effectiveProvider === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.ai_disabled'),
                errorCode: 'ai_disabled',
                httpStatus: 404,
            );
        }

        $profile = $effectiveProvider->privacyProfile();
        $isExternalVision = $profile->locality === DataLocality::External
            || $profile->requiresConsent;

        $imagePaths = [];
        $scratchDirToClean = null;
        if ($scope === ContextScope::ImageAndText && (bool) config('ocr.ai.allow_image_context', false)) {
            [$imagePaths, $scratchDirToClean] = $this->materializePageImages(
                $scanId,
                $pageNumbers,
                $result,
                $meta,
                $redactionZones,
                $isExternalVision,
            );
        }

        $originalDocumentText = $documentText;
        $requestDocumentText = $documentText;
        $requestPrompt = $prompt;
        $strippedSensitiveFields = [];
        $pseudonymizedCount = 0;
        /** @var array<string, string> $piiMap */
        $piiMap = [];

        if ($pseudonymize) {
            // Strip sensitive fields and redaction zones BEFORE pseudonymizing so redacted values never enter $piiMap.
            $preStripped = $this->payloadStripper->strip(
                request: new AiRequest(
                    prompt: $requestPrompt,
                    actionKey: $actionKey,
                    scope: $scope,
                    documentText: $requestDocumentText,
                    imagePaths: $imagePaths,
                    stream: $stream,
                ),
                sensitiveValues: $sensitiveValues,
                redactionZones: $redactionZones,
                ocrResult: $result,
                profile: $profile,
                pseudonymizePii: false,
            );
            $requestDocumentText = $preStripped['request']->documentText ?? '';
            $requestPrompt = $preStripped['request']->prompt;
            $strippedSensitiveFields = $preStripped['stripped_keys'];

            $masked = $this->pseudonymizer->pseudonymize($requestDocumentText, $requestPrompt);
            $requestDocumentText = $masked['maskedText'] ?? '';
            $requestPrompt = $masked['maskedPrompt'];
            $piiMap = $masked['map'];
            $pseudonymizedCount = $masked['count'];
        }

        $aiRequest = new AiRequest(
            prompt: $requestPrompt,
            actionKey: $actionKey,
            scope: $scope,
            documentText: $requestDocumentText,
            imagePaths: $imagePaths,
            stream: $stream,
            strippedSensitiveFields: $strippedSensitiveFields,
            pseudonymizedCount: $pseudonymizedCount,
            metadata: [
                'scan_id' => $scanId,
                'target_key' => $targetKey,
                'page_numbers' => $pageNumbers,
                // Disable duplicate pseudonymization inside SensitivePayloadStripper when handled locally above.
                'pseudonymize_pii' => false,
            ],
        );

        try {
            $budget = $this->budgetGuard->assertWithinBudget(
                request: $aiRequest,
                limits: $effectiveProvider->limits(),
                providerKey: $effectiveProviderKey,
            );
            $this->quotaGuard->check($user, $budget['estimated_input_tokens'], 1);
        } catch (\Throwable $e) {
            unset($piiMap);
            if ($scratchDirToClean !== null) {
                $this->scratchFiles->cleanupDirectory($scratchDirToClean);
            }

            throw $e;
        }

        if (! $stream) {
            try {
                $response = $this->aiManager->run(
                    request: $aiRequest,
                    providerKey: $providerKey,
                    consentMeta: $consentMeta,
                    sensitiveValues: $sensitiveValues,
                    user: $user,
                    redactionZones: $redactionZones,
                    ocrResult: $result,
                    scanId: $scanId,
                    fileHash: $fileHash,
                    owner: $owner,
                    ipAddress: $ipAddress,
                );

                $restoredContent = $piiMap !== []
                    ? $this->pseudonymizer->restore($response->content, $piiMap)
                    : $response->content;
                $restoredStructured = $response->structuredData !== null && $piiMap !== []
                    ? $this->restoreStructuredData($response->structuredData, $piiMap)
                    : $response->structuredData;

                $usedTokens = max(0, ($response->inputTokens ?? $budget['estimated_input_tokens']) + ($response->outputTokens ?? (int) ceil(strlen($restoredContent) / 4)));
                $this->quotaGuard->recordUsage($user, $usedTokens, 1);

                $payload = $response->toArray();
                $payload['content'] = $restoredContent;
                $payload['structured_data'] = $restoredStructured;
                $payload['diff_hunks'] = $this->diffBuilder->build($originalDocumentText, $restoredContent);

                $groundingTarget = $this->resolveGroundingTarget($actionKey, $restoredStructured, $restoredContent);
                if ($groundingTarget !== null) {
                    $payload['grounding'] = $this->grounder->verify($groundingTarget, $result);
                }

                return $payload;
            } finally {
                unset($piiMap);
                if ($scratchDirToClean !== null) {
                    $this->scratchFiles->cleanupDirectory($scratchDirToClean);
                }
            }
        }

        // Validate and open the generator BEFORE returning StreamedResponse so 404/428/403/422/429 emit proper HTTP status.
        try {
            $generator = $this->aiManager->stream(
                request: $aiRequest,
                providerKey: $providerKey,
                consentMeta: $consentMeta,
                sensitiveValues: $sensitiveValues,
                user: $user,
                redactionZones: $redactionZones,
                ocrResult: $result,
                scanId: $scanId,
                fileHash: $fileHash,
                owner: $owner,
                ipAddress: $ipAddress,
            );
        } catch (\Throwable $e) {
            unset($piiMap);
            if ($scratchDirToClean !== null) {
                $this->scratchFiles->cleanupDirectory($scratchDirToClean);
            }

            throw $e;
        }

        $estimatedInputTokens = $budget['estimated_input_tokens'];

        return new StreamedResponse(function () use (
            $generator,
            $scratchDirToClean,
            $scanId,
            $effectiveProviderKey,
            $originalDocumentText,
            $result,
            $actionKey,
            $user,
            $estimatedInputTokens,
            &$piiMap,
        ): void {
            $deltaBuffer = '';
            $accumulatedRestored = '';
            $recordedUsage = false;
            $hadStreamError = false;
            $inputTokens = $estimatedInputTokens;
            $outputTokens = 0;

            try {
                foreach ($generator as $chunk) {
                    if (connection_aborted() === 1) {
                        break;
                    }

                    if ($chunk->event === 'delta') {
                        $deltaText = $chunk->text !== ''
                            ? $chunk->text
                            : (is_string($chunk->data['text'] ?? null) ? $chunk->data['text'] : '');

                        if ($piiMap !== []) {
                            [$emitText, $deltaBuffer] = $this->restoreStreamingDelta($deltaBuffer.$deltaText, $piiMap, flush: false);
                        } else {
                            $emitText = $deltaText;
                        }

                        if ($emitText !== '') {
                            $accumulatedRestored .= $emitText;
                            $emittedChunk = new AiStreamChunk(
                                event: 'delta',
                                text: $emitText,
                                data: ['text' => $emitText],
                                isFinal: false,
                            );
                            echo $emittedChunk->toSse();
                            if (ob_get_level() > 0) {
                                @ob_flush();
                            }
                            flush();
                        }

                        continue;
                    }

                    if ($chunk->event === 'done') {
                        if ($deltaBuffer !== '') {
                            [$flushed, $deltaBuffer] = $this->restoreStreamingDelta($deltaBuffer, $piiMap, flush: true);
                            if ($flushed !== '') {
                                $accumulatedRestored .= $flushed;
                                echo (new AiStreamChunk('delta', $flushed, ['text' => $flushed], false))->toSse();
                            }
                        }

                        $doneData = $chunk->data;
                        $rawContent = is_string($doneData['content'] ?? null) ? $doneData['content'] : $accumulatedRestored;
                        $restoredContent = $piiMap !== []
                            ? $this->pseudonymizer->restore($rawContent, $piiMap)
                            : $rawContent;
                        $accumulatedRestored = $restoredContent;

                        $rawStructured = array_key_exists('structured_data', $doneData) && is_array($doneData['structured_data'])
                            ? $this->stringKeyedArray($doneData['structured_data'])
                            : null;
                        $restoredStructured = $rawStructured !== null && $piiMap !== []
                            ? $this->restoreStructuredData($rawStructured, $piiMap)
                            : $rawStructured;

                        $inputTokens = is_int($doneData['input_tokens'] ?? null) ? $doneData['input_tokens'] : $estimatedInputTokens;
                        $outputTokens = is_int($doneData['output_tokens'] ?? null) ? $doneData['output_tokens'] : (int) ceil(strlen($restoredContent) / 4);

                        $groundingTarget = $this->resolveGroundingTarget($actionKey, $restoredStructured, $restoredContent);
                        if ($groundingTarget !== null) {
                            $groundingReport = $this->grounder->verify($groundingTarget, $result);
                            echo (new AiStreamChunk(
                                event: 'grounding',
                                text: '',
                                data: ['fields' => $groundingReport],
                                isFinal: false,
                            ))->toSse();
                        }

                        $doneData['content'] = $restoredContent;
                        $doneData['structured_data'] = $restoredStructured;
                        $doneData['diff_hunks'] = $this->diffBuilder->build($originalDocumentText, $restoredContent);

                        $this->quotaGuard->recordUsage($user, max(0, $inputTokens + $outputTokens), 1);
                        $recordedUsage = true;

                        echo (new AiStreamChunk('done', '', $doneData, true))->toSse();
                        if (ob_get_level() > 0) {
                            @ob_flush();
                        }
                        flush();

                        continue;
                    }

                    if ($chunk->event === 'error') {
                        $hadStreamError = true;
                        $this->logStreamError(
                            scanId: $scanId,
                            providerKey: $effectiveProviderKey,
                            errorCode: is_string($chunk->data['code'] ?? null) ? $chunk->data['code'] : 'ai_stream_error',
                            message: is_string($chunk->data['message'] ?? null) ? $chunk->data['message'] : 'Stream error.',
                        );
                    }

                    echo $chunk->toSse();

                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                }
            } catch (\Throwable $e) {
                $this->logStreamError(
                    scanId: $scanId,
                    providerKey: $effectiveProviderKey,
                    errorCode: $e instanceof OcrException ? $e->errorCode : 'ai_stream_exception',
                    message: $e->getMessage(),
                    exception: $e,
                );
            } finally {
                if (! $recordedUsage && ! $hadStreamError && $accumulatedRestored !== '') {
                    try {
                        $this->quotaGuard->recordUsage($user, max(0, $inputTokens + max($outputTokens, (int) ceil(strlen($accumulatedRestored) / 4))), 1);
                    } catch (\Throwable) {
                        // Never mask stream cleanup with quota persistence errors.
                    }
                }
                $piiMap = [];
                if ($scratchDirToClean !== null) {
                    $this->scratchFiles->cleanupDirectory($scratchDirToClean);
                }
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * @param  list<int>  $pageNumbers
     */
    private function buildScopedDocumentText(
        OcrResult $result,
        ContextScope $scope,
        ?string $selectedText,
        array $pageNumbers,
    ): string {
        if ($scope === ContextScope::SelectedExcerpt && $selectedText !== null && trim($selectedText) !== '') {
            return $selectedText;
        }

        if ($pageNumbers === [] || $result->pages === []) {
            return $result->text;
        }

        $chunks = [];
        foreach ($result->pages as $page) {
            if (in_array($page->pageNumber, $pageNumbers, true)) {
                $chunks[] = $page->text();
            }
        }

        return $chunks !== [] ? implode("\n\n", $chunks) : $result->text;
    }

    private function resolvePrompt(?string $actionKey, mixed $rawPrompt): string
    {
        if (is_string($rawPrompt) && trim($rawPrompt) !== '') {
            return trim($rawPrompt);
        }

        if ($actionKey !== null) {
            $action = $this->aiManager->actions()->get($actionKey);
            if ($action !== null) {
                return $action->description !== '' ? $action->description : $action->label;
            }
        }

        return 'Assist with reviewing and refining the provided OCR text.';
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function collectSensitiveValues(?string $targetKey, OcrResult $result, array $params): array
    {
        $sensitive = [];

        if (is_array($params['sensitive_values'] ?? null)) {
            foreach ($params['sensitive_values'] as $key => $value) {
                if (is_string($key)) {
                    $sensitive[$key] = $value;
                }
            }
        }

        if ($targetKey !== null && $targetKey !== '') {
            $target = $this->targetRegistry->get($targetKey);
            if ($target !== null) {
                $protectedKeys = array_unique([...$target->sensitiveFieldKeys(), ...$target->piiFieldKeys()]);
                foreach ($protectedKeys as $fieldPath) {
                    if (array_key_exists($fieldPath, $result->extractedFields)) {
                        $value = $result->extractedFields[$fieldPath];
                        if ($value !== null && $value !== '') {
                            $sensitive[$fieldPath] = $value;
                        }

                        continue;
                    }

                    $value = data_get($result->extractedFields, $fieldPath);
                    if ($value !== null && $value !== '') {
                        $sensitive[$fieldPath] = $value;

                        continue;
                    }

                    $dotPos = strpos($fieldPath, '.');
                    if ($dotPos !== false) {
                        $relationKey = substr($fieldPath, 0, $dotPos);
                        $nestedPath = substr($fieldPath, $dotPos + 1);
                        if ($relationKey !== '' && $nestedPath !== '' && ! str_contains($nestedPath, '*')) {
                            $wildcardValues = data_get($result->extractedFields, "{$relationKey}.*.{$nestedPath}");
                            if (is_array($wildcardValues)) {
                                foreach ($wildcardValues as $index => $itemValue) {
                                    if ($itemValue !== null && $itemValue !== '') {
                                        $sensitive["{$relationKey}.{$index}.{$nestedPath}"] = $itemValue;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        return $sensitive;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $params
     * @return list<mixed>
     */
    private function collectRedactionZones(array $meta, array $params): array
    {
        $zones = [];

        if (is_array($meta['redactionZones'] ?? null)) {
            foreach ($meta['redactionZones'] as $zone) {
                $zones[] = $zone;
            }
        }

        if (is_array($params['redaction_zones'] ?? null)) {
            foreach ($params['redaction_zones'] as $zone) {
                $zones[] = $zone;
            }
        }

        return $zones;
    }

    /**
     * @param  list<int>  $pageNumbers
     * @param  array<string, mixed>  $meta
     * @param  list<mixed>  $redactionZones
     * @return array{0: list<string>, 1: ?string}
     */
    private function materializePageImages(
        string $scanId,
        array $pageNumbers,
        OcrResult $result,
        array $meta,
        array $redactionZones,
        bool $isExternalVision,
    ): array {
        $targets = $pageNumbers !== []
            ? $pageNumbers
            : array_map(static fn ($page): int => $page->pageNumber, $result->pages);

        if ($targets === []) {
            return [[], null];
        }

        $redactedMeta = is_array($meta['redactedPreviews'] ?? null) ? $meta['redactedPreviews'] : [];
        $redactedHashes = is_array($meta['redactedPreviewHashes'] ?? null) ? $meta['redactedPreviewHashes'] : [];
        $slot = $this->scratchFiles->allocate('bin');
        $paths = [];

        try {
            foreach ($targets as $page) {
                $preview = null;
                $hasRedactedPreview = false;

                $rawRedacted = $redactedMeta[(string) $page] ?? null;
                if (is_array($rawRedacted) && is_string($rawRedacted['path'] ?? null) && $rawRedacted['path'] !== '') {
                    $candidateDisk = is_string($rawRedacted['disk'] ?? null) && $rawRedacted['disk'] !== ''
                        ? $rawRedacted['disk']
                        : (is_string(config('ocr.storage.temp_disk')) ? (string) config('ocr.storage.temp_disk') : 'local');
                    $candidateMime = is_string($rawRedacted['mimeType'] ?? null) && $rawRedacted['mimeType'] !== ''
                        ? $rawRedacted['mimeType']
                        : 'image/png';
                    $preview = [
                        'disk' => $candidateDisk,
                        'path' => $rawRedacted['path'],
                        'mimeType' => $candidateMime,
                    ];
                    $hasRedactedPreview = true;
                }

                $pageHasRedactionZone = $this->pageHasRedactionZone($redactionZones, $page);
                if ($isExternalVision && $pageHasRedactionZone) {
                    $expectedZonesHash = RedactScanAction::hashZonesForPage($redactionZones, $page);
                    $rawStoredHash = $redactedHashes[(string) $page] ?? null;
                    $storedZonesHash = is_string($rawStoredHash) && $rawStoredHash !== '' ? $rawStoredHash : null;

                    if (
                        ! $hasRedactedPreview
                        || $expectedZonesHash === null
                        || $storedZonesHash === null
                        || ! hash_equals($expectedZonesHash, $storedZonesHash)
                    ) {
                        throw new OcrException(
                            message: "Page {$page} has redaction zones without a flattened redacted preview covering all active zones; cannot send unredacted image to an external AI provider.",
                            errorCode: 'redaction_preview_required',
                            httpStatus: 422,
                            context: ['scan_id' => $scanId, 'page' => $page],
                        );
                    }
                }

                if ($preview === null) {
                    $preview = $this->workspaceStore->getPagePreview($scanId, $page);
                }

                if ($preview === null || $preview['path'] === '') {
                    if ($isExternalVision && $pageHasRedactionZone) {
                        throw new OcrException(
                            message: "Page {$page} has redaction zones without a readable redacted preview; cannot send image to an external AI provider.",
                            errorCode: 'redaction_preview_required',
                            httpStatus: 422,
                            context: ['scan_id' => $scanId, 'page' => $page],
                        );
                    }

                    continue;
                }

                $disk = Storage::disk($preview['disk']);
                if (! $disk->exists($preview['path'])) {
                    if ($isExternalVision && ($pageHasRedactionZone || $hasRedactedPreview)) {
                        throw new OcrException(
                            message: "Flattened redacted preview for page {$page} is missing; cannot send image to an external AI provider.",
                            errorCode: 'redaction_preview_required',
                            httpStatus: 422,
                            context: ['scan_id' => $scanId, 'page' => $page],
                        );
                    }

                    continue;
                }

                $bytes = $disk->get($preview['path']);
                if (! is_string($bytes) || $bytes === '') {
                    if ($isExternalVision && ($pageHasRedactionZone || $hasRedactedPreview)) {
                        throw new OcrException(
                            message: "Flattened redacted preview for page {$page} could not be read; cannot send image to an external AI provider.",
                            errorCode: 'redaction_preview_required',
                            httpStatus: 422,
                            context: ['scan_id' => $scanId, 'page' => $page],
                        );
                    }

                    continue;
                }

                $ext = str_contains($preview['mimeType'], 'jpeg') ? 'jpg' : 'png';
                $targetPath = $slot['dir'].DIRECTORY_SEPARATOR."page-{$page}.{$ext}";
                if (@file_put_contents($targetPath, $bytes, LOCK_EX) !== false) {
                    $paths[] = $targetPath;
                }
            }
        } catch (\Throwable $e) {
            $this->scratchFiles->cleanupDirectory($slot['dir']);

            throw $e;
        }

        if ($paths === []) {
            $this->scratchFiles->cleanupDirectory($slot['dir']);

            return [[], null];
        }

        return [$paths, $slot['dir']];
    }

    /**
     * @param  list<mixed>  $redactionZones
     */
    private function pageHasRedactionZone(array $redactionZones, int $page): bool
    {
        foreach ($redactionZones as $zone) {
            if ($zone instanceof BoundingBox || is_string($zone)) {
                return true;
            }

            if (! is_array($zone)) {
                continue;
            }

            $zonePage = null;
            if (is_int($zone['page'] ?? null)) {
                $zonePage = $zone['page'];
            } elseif (is_string($zone['page'] ?? null) && ctype_digit($zone['page'])) {
                $zonePage = (int) $zone['page'];
            } elseif (is_int($zone['page_target'] ?? null)) {
                $zonePage = $zone['page_target'];
            } elseif (is_string($zone['page_target'] ?? null) && ctype_digit($zone['page_target'])) {
                $zonePage = (int) $zone['page_target'];
            }

            if ($zonePage === null || $zonePage === $page) {
                return true;
            }
        }

        return false;
    }

    private function isProviderAllowlisted(string $providerKey): bool
    {
        $allowed = config('ocr.ai.allowed_providers');
        if (! is_array($allowed)) {
            return false;
        }

        foreach ($allowed as $entry) {
            if (is_string($entry) && trim($entry) === $providerKey) {
                return true;
            }
        }

        return false;
    }

    private function logStreamError(
        string $scanId,
        string $providerKey,
        string $errorCode,
        string $message,
        ?\Throwable $exception = null,
    ): void {
        if ($exception !== null) {
            report($exception);
        }

        try {
            $channel = config('ocr.security.log_channel');
            $redactor = new LogRedactor;
            $context = $redactor->redact([
                'scan_id' => $scanId,
                'provider' => $providerKey,
                'error_code' => $errorCode,
                'exception' => $exception !== null ? $exception::class : null,
                'detail' => $message,
            ]);
            $filtered = array_filter($context, static fn (mixed $v): bool => $v !== null);

            if (is_string($channel) && $channel !== '') {
                Log::channel($channel)->error('anagnosis.ai_stream_error', $filtered);
            } else {
                Log::error('anagnosis.ai_stream_error', $filtered);
            }
        } catch (\Throwable) {
            // Never let logging failures interrupt stream cleanup.
        }
    }

    /**
     * @return list<int>
     */
    private function normalizePageNumbers(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $pages = [];
        foreach ($raw as $page) {
            if (is_int($page) && $page > 0) {
                $pages[] = $page;
            } elseif (is_string($page) && ctype_digit($page) && (int) $page > 0) {
                $pages[] = (int) $page;
            }
        }

        return array_values(array_unique($pages));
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
     * Restore placeholders across streaming deltas while holding back an incomplete `[TOKEN` suffix.
     *
     * @param  array<string, string>  $piiMap
     * @return array{0: string, 1: string}
     */
    private function restoreStreamingDelta(string $text, #[\SensitiveParameter] array $piiMap, bool $flush): array
    {
        if ($flush || $text === '') {
            return [$this->pseudonymizer->restore($text, $piiMap), ''];
        }

        $openPos = strrpos($text, '[');
        if ($openPos !== false) {
            $tail = substr($text, $openPos);
            if (! str_contains($tail, ']') && strlen($tail) <= 32) {
                $ready = substr($text, 0, $openPos);

                return [$this->pseudonymizer->restore($ready, $piiMap), $tail];
            }
        }

        return [$this->pseudonymizer->restore($text, $piiMap), ''];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $piiMap
     * @return array<string, mixed>
     */
    private function restoreStructuredData(array $data, #[\SensitiveParameter] array $piiMap): array
    {
        $restored = [];
        foreach ($data as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            if (is_string($value)) {
                $restored[$key] = $this->pseudonymizer->restore($value, $piiMap);
            } elseif (is_array($value)) {
                $restored[$key] = $this->restoreNestedArray($value, $piiMap);
            } else {
                $restored[$key] = $value;
            }
        }

        return $restored;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string, string>  $piiMap
     * @return array<array-key, mixed>
     */
    private function restoreNestedArray(array $values, #[\SensitiveParameter] array $piiMap): array
    {
        $restored = [];
        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $restored[$key] = $this->pseudonymizer->restore($value, $piiMap);
            } elseif (is_array($value)) {
                $restored[$key] = $this->restoreNestedArray($value, $piiMap);
            } else {
                $restored[$key] = $value;
            }
        }

        return $restored;
    }

    /**
     * @param  array<string, mixed>|null  $structuredData
     * @return array<string, mixed>|null
     */
    private function resolveGroundingTarget(?string $actionKey, ?array $structuredData, string $content): ?array
    {
        if ($structuredData !== null && $structuredData !== []) {
            return $structuredData;
        }

        if ($actionKey !== 'extract_structured' || trim($content) === '') {
            return null;
        }

        $candidate = trim($content);
        if (preg_match('/```(?:json)?\s*(.*?)\s*```/is', $candidate, $match) === 1) {
            $candidate = trim($match[1]);
        }

        try {
            $decoded = json_decode($candidate, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) && $decoded !== [] ? $this->stringKeyedArray($decoded) : null;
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
