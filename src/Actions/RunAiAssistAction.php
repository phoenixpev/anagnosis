<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Invokes OcrAiManager::run() or stream() with consent validation (428),
 * locality enforcement (403), sensitive/redaction stripping, and §3.7C SSE framing.
 */
final class RunAiAssistAction
{
    public function __construct(
        private readonly OcrAiManager $aiManager,
        private readonly WorkspaceStore $workspaceStore,
        private readonly OcrTargetRegistry $targetRegistry,
        private readonly ScratchFileManager $scratchFiles = new ScratchFileManager,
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

        $providerKey = is_string($params['provider'] ?? null) && trim($params['provider']) !== ''
            ? trim($params['provider'])
            : null;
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
            'ai_consent_confirmed' => ($params['ai_consent_confirmed'] ?? false) === true,
            'ai_consent_provider' => $params['ai_consent_provider'] ?? null,
            'ai_consent_policy_hash' => $params['ai_consent_policy_hash'] ?? null,
        ];

        $owner = $this->resolveOwner($user);
        $fileHash = $result->fileHash !== ''
            ? $result->fileHash
            : (is_string($meta['fileHash'] ?? null) ? $meta['fileHash'] : null);

        $imagePaths = [];
        $scratchDirToClean = null;
        if ($scope === ContextScope::ImageAndText && (bool) config('ocr.ai.allow_image_context', false)) {
            [$imagePaths, $scratchDirToClean] = $this->materializePageImages($scanId, $pageNumbers, $result);
        }

        $aiRequest = new AiRequest(
            prompt: $prompt,
            actionKey: $actionKey,
            scope: $scope,
            documentText: $documentText,
            imagePaths: $imagePaths,
            stream: $stream,
            metadata: [
                'scan_id' => $scanId,
                'target_key' => $targetKey,
                'page_numbers' => $pageNumbers,
                'pseudonymize_pii' => $pseudonymize,
            ],
        );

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

                return $response->toArray();
            } finally {
                if ($scratchDirToClean !== null) {
                    $this->scratchFiles->cleanupDirectory($scratchDirToClean);
                }
            }
        }

        // Validate and open the generator BEFORE returning StreamedResponse so 404/428/403/422 emit proper HTTP status.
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
            if ($scratchDirToClean !== null) {
                $this->scratchFiles->cleanupDirectory($scratchDirToClean);
            }

            throw $e;
        }

        return new StreamedResponse(function () use ($generator, $scratchDirToClean): void {
            try {
                foreach ($generator as $chunk) {
                    if (connection_aborted() === 1) {
                        break;
                    }

                    echo $chunk->toSse();

                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                }
            } finally {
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
                    $value = data_get($result->extractedFields, $fieldPath);
                    if ($value !== null && $value !== '') {
                        $sensitive[$fieldPath] = $value;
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
     * @return array{0: list<string>, 1: ?string}
     */
    private function materializePageImages(string $scanId, array $pageNumbers, OcrResult $result): array
    {
        $targets = $pageNumbers !== []
            ? $pageNumbers
            : array_map(static fn ($page): int => $page->pageNumber, $result->pages);

        if ($targets === []) {
            return [[], null];
        }

        $slot = $this->scratchFiles->allocate('bin');
        $paths = [];

        foreach ($targets as $page) {
            $preview = $this->workspaceStore->getPagePreview($scanId, $page);
            if ($preview === null || $preview['path'] === '') {
                continue;
            }

            $disk = Storage::disk($preview['disk']);
            if (! $disk->exists($preview['path'])) {
                continue;
            }

            $bytes = $disk->get($preview['path']);
            if (! is_string($bytes) || $bytes === '') {
                continue;
            }

            $ext = str_contains($preview['mimeType'], 'jpeg') ? 'jpg' : 'png';
            $targetPath = $slot['dir'].DIRECTORY_SEPARATOR."page-{$page}.{$ext}";
            if (@file_put_contents($targetPath, $bytes, LOCK_EX) !== false) {
                $paths[] = $targetPath;
            }
        }

        if ($paths === []) {
            $this->scratchFiles->cleanupDirectory($slot['dir']);

            return [[], null];
        }

        return [$paths, $slot['dir']];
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
}
