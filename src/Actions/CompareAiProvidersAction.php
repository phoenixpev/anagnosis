<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Ai\MultiProviderComparator;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;

/**
 * Side-by-side multi-provider AI comparison enforcing allowlists, per-provider
 * consent (HTTP 428), and sensitive/redaction payload stripping.
 */
final class CompareAiProvidersAction
{
    private const int MAX_PROVIDERS = 5;

    public function __construct(
        private readonly OcrAiManager $aiManager,
        private readonly MultiProviderComparator $comparator,
        private readonly ?WorkspaceStore $workspaceStore = null,
        private readonly ?OcrTargetRegistry $targetRegistry = null,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array{
     *     providers: list<string>,
     *     results: list<array{
     *         provider: string,
     *         locality: ?string,
     *         content: ?string,
     *         input_tokens: ?int,
     *         output_tokens: ?int,
     *         latency_ms: float,
     *         error: ?string,
     *         error_code: ?string,
     *         http_status: int,
     *         status: 'completed'|'consent_required'|'forbidden'|'client_only'|'unavailable'|'error',
     *         stripped_sensitive_fields: list<string>,
     *         consent_policy_hash: ?string
     *     }>
     * }
     */
    public function execute(array $params, ?Authenticatable $user = null): array
    {
        if ($this->aiManager->defaultProviderKey() === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.ai_disabled'),
                errorCode: 'ai_disabled',
                httpStatus: 404,
            );
        }

        $providers = $this->normalizeProviders($params['providers'] ?? null);
        if ($providers === []) {
            throw new OcrException(
                message: 'Please specify at least one AI provider to compare.',
                errorCode: 'missing_providers',
                httpStatus: 422,
            );
        }

        if (count($providers) > self::MAX_PROVIDERS) {
            throw new OcrException(
                message: 'Cannot compare more than '.self::MAX_PROVIDERS.' AI providers at once.',
                errorCode: 'too_many_providers',
                httpStatus: 422,
                context: ['max_providers' => self::MAX_PROVIDERS],
            );
        }

        $actionKey = is_string($params['action_key'] ?? null) && trim($params['action_key']) !== ''
            ? trim($params['action_key'])
            : null;
        $prompt = $this->resolvePrompt($actionKey, $params['prompt'] ?? null);
        $systemPrompt = is_string($params['system_prompt'] ?? null) && trim($params['system_prompt']) !== ''
            ? trim($params['system_prompt'])
            : null;
        $scopeValue = is_string($params['scope'] ?? null) ? $params['scope'] : ContextScope::TextOnly->value;
        $scope = ContextScope::tryFrom($scopeValue) ?? ContextScope::TextOnly;
        $pseudonymize = array_key_exists('pseudonymize_pii', $params)
            ? (bool) $params['pseudonymize_pii']
            : (bool) config('ocr.ai.pseudonymize_pii_default', false);

        $ocrResult = null;
        $scanMeta = null;
        $scanId = is_string($params['scan_id'] ?? null) && trim($params['scan_id']) !== ''
            ? trim($params['scan_id'])
            : null;

        if ($scanId !== null && $this->workspaceStore !== null) {
            [$scanMeta, $ocrResult] = $this->loadOwnedScan($scanId, $user);
        }

        $documentText = $this->resolveDocumentText($params, $scope, $ocrResult);

        $targetKey = is_string($params['target_key'] ?? null) && trim($params['target_key']) !== ''
            ? trim($params['target_key'])
            : (is_string($scanMeta['targetKey'] ?? null) ? $scanMeta['targetKey'] : null);

        $sensitiveValues = $this->collectSensitiveValues($targetKey, $ocrResult, $params);
        $redactionZones = $this->collectRedactionZones($scanMeta, $params);
        $consentByProvider = $this->normalizeConsentByProvider($params['consent_by_provider'] ?? null);

        $request = new AiRequest(
            prompt: $prompt,
            systemPrompt: $systemPrompt,
            actionKey: $actionKey,
            scope: $scope === ContextScope::ImageAndText ? ContextScope::TextOnly : $scope,
            documentText: $documentText,
            imagePaths: [],
            stream: false,
            metadata: $scanId !== null ? ['scan_id' => $scanId] : [],
        );

        $results = $this->comparator->compare(
            request: $request,
            providerKeys: $providers,
            consentMetaByProvider: $consentByProvider,
            sensitiveValues: $sensitiveValues,
            redactionZones: $redactionZones,
            ocrResult: $ocrResult,
            pseudonymizePii: $pseudonymize,
        );

        return [
            'providers' => $providers,
            'results' => $results,
        ];
    }

    /**
     * @return list<string>
     */
    private function normalizeProviders(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $seen = [];
        $providers = [];

        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $trimmed = trim($entry);
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }

            $seen[$trimmed] = true;
            $providers[] = $trimmed;
        }

        return $providers;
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

        throw new OcrException(
            message: 'Please provide a prompt or valid action_key for comparison.',
            errorCode: 'missing_prompt',
            httpStatus: 422,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function resolveDocumentText(array $params, ContextScope $scope, ?OcrResult $ocrResult): ?string
    {
        $selectedText = $params['selected_text'] ?? null;
        if ($scope === ContextScope::SelectedExcerpt && is_string($selectedText) && trim($selectedText) !== '') {
            return $selectedText;
        }

        $documentText = $params['document_text'] ?? null;
        if (is_string($documentText)) {
            return $documentText;
        }

        if ($ocrResult === null) {
            return null;
        }

        $pageNumbers = $this->normalizePageNumbers($params['page_numbers'] ?? null);
        if ($pageNumbers === [] || $ocrResult->pages === []) {
            return $ocrResult->text;
        }

        $chunks = [];
        foreach ($ocrResult->pages as $page) {
            if (in_array($page->pageNumber, $pageNumbers, true)) {
                $chunks[] = $page->text();
            }
        }

        return $chunks !== [] ? implode("\n\n", $chunks) : $ocrResult->text;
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

    /**
     * @return array{0: array<string, mixed>, 1: ?OcrResult}
     */
    private function loadOwnedScan(string $scanId, ?Authenticatable $user): array
    {
        $meta = $this->workspaceStore?->getMeta($scanId);
        if ($meta === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        if (! $this->isScanAuthorized($meta, $user)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'forbidden',
                httpStatus: 403,
            );
        }

        return [$meta, $this->workspaceStore->getResult($scanId)];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function isScanAuthorized(array $meta, ?Authenticatable $user): bool
    {
        $ownerId = $meta['ownerId'] ?? null;
        $ownerType = $meta['ownerType'] ?? null;
        $hasOwner = (is_string($ownerId) && $ownerId !== '') || is_int($ownerId);

        if (! $hasOwner || $user === null) {
            return false;
        }

        $expectedId = (string) $ownerId;
        $expectedType = is_string($ownerType) && $ownerType !== '' ? $ownerType : null;
        $userIdentifier = $user->getAuthIdentifier();

        if (
            (is_string($userIdentifier) || is_int($userIdentifier))
            && hash_equals($expectedId, (string) $userIdentifier)
            && ($expectedType === null || ! ($user instanceof Model) || hash_equals($expectedType, $user->getMorphClass()))
        ) {
            return true;
        }

        $resolver = config('ocr.templates.owner_resolver');
        if (is_callable($resolver)) {
            $resolvedOwner = $resolver($user);
            if ($resolvedOwner instanceof Model) {
                $resolvedKey = $resolvedOwner->getKey();
                if (
                    (is_string($resolvedKey) || is_int($resolvedKey))
                    && hash_equals($expectedId, (string) $resolvedKey)
                    && ($expectedType === null || hash_equals($expectedType, $resolvedOwner->getMorphClass()))
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function collectSensitiveValues(?string $targetKey, ?OcrResult $result, array $params): array
    {
        $sensitive = [];

        if (is_array($params['sensitive_values'] ?? null)) {
            foreach ($params['sensitive_values'] as $key => $value) {
                if (is_string($key)) {
                    $sensitive[$key] = $value;
                }
            }
        }

        if ($result !== null && $targetKey !== null && $targetKey !== '' && $this->targetRegistry !== null) {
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
                    }
                }
            }
        }

        return $sensitive;
    }

    /**
     * @param  array<string, mixed>|null  $meta
     * @param  array<string, mixed>  $params
     * @return list<mixed>
     */
    private function collectRedactionZones(?array $meta, array $params): array
    {
        $zones = [];

        if ($meta !== null && is_array($meta['redactionZones'] ?? null)) {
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
     * @return array<string, array<string, mixed>>
     */
    private function normalizeConsentByProvider(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $normalized = [];

        foreach ($raw as $providerKey => $entry) {
            if (! is_string($providerKey) || trim($providerKey) === '' || ! is_array($entry)) {
                continue;
            }

            $normalized[trim($providerKey)] = [
                'ai_consent_confirmed' => filter_var($entry['ai_consent_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'ai_consent_provider' => is_string($entry['ai_consent_provider'] ?? null) ? $entry['ai_consent_provider'] : null,
                'ai_consent_policy_hash' => is_string($entry['ai_consent_policy_hash'] ?? null) ? $entry['ai_consent_policy_hash'] : null,
            ];
        }

        return $normalized;
    }
}
