<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Ai\ContextBudgetGuard;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Ai\Privacy\AiConsentValidator;
use Phoenixpev\Anagnosis\Ai\Privacy\AiQuotaGuard;
use Phoenixpev\Anagnosis\Ai\Privacy\SensitivePayloadStripper;
use Phoenixpev\Anagnosis\Ai\TemplateDrafter;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry as FieldTypeRegistryContract;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Events\AiOcrConsentGranted;
use Phoenixpev\Anagnosis\Events\AiUsageRecorded;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;

/**
 * Privacy-gated, consent-verified AI template drafting action.
 *
 * Enforces AI enablement (404), provider allowlist (403), scan ownership (403),
 * explicit consent hash verification (428), sensitive/redaction stripping,
 * context budget guard (422), and daily quota guard (429) before calling TemplateDrafter::draft().
 */
final class DraftTemplateWithAiAction
{
    private const int MAX_TARGET_SCHEMA_BYTES = 16384;

    private const int MAX_TARGET_SCHEMA_DEPTH = 8;

    public function __construct(
        private readonly OcrAiManager $aiManager,
        private readonly WorkspaceStore $workspaceStore,
        private readonly OcrTargetRegistry $targetRegistry,
        private readonly FieldTypeRegistryContract $fieldTypes,
        private readonly AuditLoggerContract $auditLogger,
        private readonly TemplateDrafter $templateDrafter = new TemplateDrafter,
        private readonly AiConsentValidator $consentValidator = new AiConsentValidator,
        private readonly AiQuotaGuard $quotaGuard = new AiQuotaGuard,
        private readonly ContextBudgetGuard $budgetGuard = new ContextBudgetGuard,
        private readonly SensitivePayloadStripper $payloadStripper = new SensitivePayloadStripper,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array{
     *     template: array<string, mixed>,
     *     stripped_sensitive_fields: list<string>,
     *     provider: string
     * }
     */
    public function execute(
        array $params,
        ?Authenticatable $user = null,
        ?string $sessionId = null,
        ?string $ipAddress = null,
    ): array {
        $defaultProvider = $this->aiManager->defaultProviderKey();
        if ($defaultProvider === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.ai_disabled'),
                errorCode: 'ai_disabled',
                httpStatus: 404,
            );
        }

        $rawProvider = $params['provider'] ?? null;
        if ($rawProvider !== null && ! is_string($rawProvider)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'ai_provider_not_allowed',
                httpStatus: 403,
            );
        }

        $providerKey = is_string($rawProvider) && trim($rawProvider) !== '' ? trim($rawProvider) : null;
        if ($providerKey !== null && $providerKey !== $defaultProvider && ! $this->isProviderAllowlisted($providerKey)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.forbidden'),
                errorCode: 'ai_provider_not_allowed',
                httpStatus: 403,
                context: ['provider' => $providerKey],
            );
        }

        $effectiveProviderKey = $providerKey ?? $defaultProvider;
        $provider = $this->aiManager->provider($effectiveProviderKey);
        if ($provider === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.ai_disabled'),
                errorCode: 'ai_disabled',
                httpStatus: 404,
            );
        }

        $scanId = is_string($params['scan_id'] ?? null) ? trim($params['scan_id']) : '';
        if ($scanId === '') {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $meta = $this->workspaceStore->getMeta($scanId);
        $result = $this->workspaceStore->getResult($scanId);
        if ($meta === null || $result === null) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.scan_not_found'),
                errorCode: 'scan_not_found',
                httpStatus: 404,
            );
        }

        $this->assertScanAuthorized($meta, $user, $sessionId);

        $profile = $provider->privacyProfile();
        $consentMeta = [
            'ai_consent_confirmed' => filter_var($params['ai_consent_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'ai_consent_provider' => $params['ai_consent_provider'] ?? null,
            'ai_consent_policy_hash' => $params['ai_consent_policy_hash'] ?? null,
        ];
        $consent = $this->consentValidator->validate($effectiveProviderKey, $profile, $consentMeta);

        $rawTargetSchema = $params['target_schema'] ?? null;
        if ($rawTargetSchema !== null) {
            $this->assertTargetSchemaBounds($rawTargetSchema);
        }

        $targetKey = is_string($params['target_key'] ?? null) && trim($params['target_key']) !== ''
            ? trim($params['target_key'])
            : (is_string($meta['targetKey'] ?? null) ? $meta['targetKey'] : null);
        $targetSchema = $this->resolveTargetSchema($targetKey, $rawTargetSchema, $user);

        $sensitiveValues = $this->collectSensitiveValues($targetKey, $result, $params);
        $redactionZones = $this->collectRedactionZones($meta, $params);
        $pseudonymize = filter_var(
            $params['pseudonymize_pii'] ?? config('ocr.ai.pseudonymize_pii_default', false),
            FILTER_VALIDATE_BOOLEAN,
        );

        $stripped = $this->payloadStripper->strip(
            request: new AiRequest(
                prompt: 'Draft a reusable v1 OCR template JSON object matching the target schema.',
                actionKey: 'draft_template',
                scope: ContextScope::TextOnly,
                documentText: $result->text,
            ),
            sensitiveValues: $sensitiveValues,
            redactionZones: $redactionZones,
            ocrResult: $result,
            profile: $profile,
            pseudonymizePii: $pseudonymize,
        );

        $serializedSchema = json_encode(
            $targetSchema,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        $budgetRequest = new AiRequest(
            prompt: $stripped['request']->prompt."\n\nTarget schema:\n".$serializedSchema,
            systemPrompt: 'Draft deterministic OCR extraction templates.',
            actionKey: 'draft_template',
            scope: ContextScope::TextOnly,
            documentText: $stripped['request']->documentText,
        );

        $budget = $this->budgetGuard->assertWithinBudget($budgetRequest, $provider->limits(), $effectiveProviderKey);
        $this->quotaGuard->check($user, $budget['estimated_input_tokens'], 1);

        $sanitizedResult = $this->sanitizeResultForDraft(
            result: $result,
            sensitiveValues: $sensitiveValues,
            redactionZones: $redactionZones,
            profile: $profile,
            pseudonymizePii: $pseudonymize,
        );

        $userId = $this->resolveUserId($user);
        $owner = $this->resolveOwner($user);

        if ($consent !== null) {
            AiOcrConsentGranted::dispatch(
                $effectiveProviderKey,
                $profile->locality,
                $consent['policy_hash'],
                ContextScope::TextOnly,
                $userId,
                $scanId,
            );
        }

        $suggestedName = is_string($params['name'] ?? null) && trim($params['name']) !== ''
            ? trim($params['name'])
            : null;
        $suggestedSlug = is_string($params['slug'] ?? null) && trim($params['slug']) !== ''
            ? trim($params['slug'])
            : null;

        $draft = $this->templateDrafter->draft(
            ocrResult: $sanitizedResult,
            targetSchema: $targetSchema,
            provider: $provider,
            suggestedName: $suggestedName,
            suggestedSlug: $suggestedSlug,
        );

        $outputTokens = (int) ceil(strlen((string) json_encode($draft->toPackTemplateArray())) / 4);
        $this->quotaGuard->recordUsage($user, max(0, $budget['estimated_input_tokens'] + $outputTokens), 1);

        AiUsageRecorded::dispatch(
            $effectiveProviderKey,
            (string) config("ocr.ai.providers.{$effectiveProviderKey}.model", 'default'),
            $profile->locality,
            $budget['estimated_input_tokens'],
            $outputTokens,
            'draft_template',
            $userId,
            $scanId,
        );

        $this->auditLogger->log(
            action: AuditAction::AiAssist,
            locality: $profile->locality,
            driver: null,
            aiProvider: $effectiveProviderKey,
            consentAcceptedAt: $consent['accepted_at'] ?? null,
            consentPolicyHash: $consent['policy_hash'] ?? null,
            fileHash: $result->fileHash !== '' ? $result->fileHash : null,
            payloadScope: ContextScope::TextOnly->value,
            estimatedTokens: $budget['estimated_input_tokens'] + $outputTokens,
            userId: $userId,
            owner: $owner,
            ipAddress: $ipAddress,
            metadata: [
                'action_key' => 'draft_template',
                'scan_id' => $scanId,
                'stripped_sensitive_count' => count($stripped['stripped_keys']),
                'pseudonymized_count' => $stripped['pseudonymized_count'],
            ],
        );

        return [
            'template' => $draft->toArray(),
            'stripped_sensitive_fields' => $stripped['stripped_keys'],
            'provider' => $effectiveProviderKey,
        ];
    }

    /**
     * @param  array<string, mixed>  $sensitiveValues
     * @param  list<mixed>  $redactionZones
     */
    private function sanitizeResultForDraft(
        OcrResult $result,
        array $sensitiveValues,
        array $redactionZones,
        PrivacyProfile $profile,
        bool $pseudonymizePii = false,
    ): OcrResult {
        $sanitizedText = $this->payloadStripper->strip(
            request: new AiRequest(prompt: '', documentText: $result->text),
            sensitiveValues: $sensitiveValues,
            redactionZones: $redactionZones,
            ocrResult: $result,
            profile: $profile,
            pseudonymizePii: $pseudonymizePii,
        )['request']->documentText ?? '';

        $sanitizedPages = [];
        foreach ($result->pages as $page) {
            $sanitizedLines = [];
            foreach ($page->lines as $line) {
                $cleanLineText = $this->payloadStripper->strip(
                    request: new AiRequest(prompt: '', documentText: $line->text),
                    sensitiveValues: $sensitiveValues,
                    redactionZones: $redactionZones,
                    ocrResult: $result,
                    profile: $profile,
                    pseudonymizePii: $pseudonymizePii,
                )['request']->documentText ?? '';

                $sanitizedLines[] = new OcrLine(
                    text: $cleanLineText,
                    confidence: $line->confidence,
                    bbox: $line->bbox,
                    words: [],
                    readingDirection: $line->readingDirection,
                );
            }

            $sanitizedBlocks = array_map(
                static fn (OcrBlock $block): OcrBlock => new OcrBlock(
                    text: '',
                    confidence: $block->confidence,
                    bbox: $block->bbox,
                    lines: [],
                    readingDirection: $block->readingDirection,
                    blockType: $block->blockType,
                ),
                $page->blocks,
            );

            $sanitizedPages[] = new OcrPageResult(
                pageNumber: $page->pageNumber,
                widthPx: $page->widthPx,
                heightPx: $page->heightPx,
                sourceType: $page->sourceType,
                isBlankCandidate: $page->isBlankCandidate,
                inkCoverageRatio: $page->inkCoverageRatio,
                orientationDegrees: $page->orientationDegrees,
                averageConfidence: $page->averageConfidence,
                blocks: $sanitizedBlocks,
                lines: $sanitizedLines,
                // TemplateDrafter only consumes page lines (falling back to result text).
                words: [],
            );
        }

        return new OcrResult(
            id: $result->id,
            text: $sanitizedText,
            markdown: null,
            averageConfidence: $result->averageConfidence,
            fileHash: $result->fileHash,
            pages: $sanitizedPages,
            qualityReport: $result->qualityReport,
            trace: $result->trace,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveTargetSchema(?string $targetKey, mixed $rawSchema, ?Authenticatable $user): array
    {
        if ($targetKey !== null && $targetKey !== '') {
            $target = $this->targetRegistry->get($targetKey);
            if ($target !== null) {
                if (! $target->isAuthorized($user, null, 'create') && ! $target->isAuthorized($user, null, 'viewAny')) {
                    throw new OcrException(
                        message: (string) __('anagnosis::ocr.errors.forbidden'),
                        errorCode: 'forbidden',
                        httpStatus: 403,
                    );
                }

                return $target->toSchemaArray($this->fieldTypes);
            }
        }

        if (is_array($rawSchema)) {
            $schema = [];
            foreach ($rawSchema as $k => $v) {
                if (is_string($k)) {
                    $schema[$k] = $v;
                }
            }

            return $schema;
        }

        return ['fields' => []];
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
     * @param  array<string, mixed>  $meta
     */
    private function assertScanAuthorized(array $meta, ?Authenticatable $user, ?string $sessionId): void
    {
        $ownerId = $meta['ownerId'] ?? null;
        $ownerType = $meta['ownerType'] ?? null;
        $expectedSession = $meta['sessionId'] ?? null;
        $hasOwner = (is_string($ownerId) && $ownerId !== '') || is_int($ownerId);

        if ($hasOwner) {
            if ($user === null) {
                throw new OcrException((string) __('anagnosis::ocr.errors.forbidden'), 'forbidden', 403);
            }

            $expectedId = (string) $ownerId;
            $expectedType = is_string($ownerType) && $ownerType !== '' ? $ownerType : null;
            $userId = $user->getAuthIdentifier();
            $matchesUser = (is_string($userId) || is_int($userId))
                && hash_equals($expectedId, (string) $userId)
                && ($expectedType === null || ! ($user instanceof Model) || hash_equals($expectedType, $user->getMorphClass()));

            if ($matchesUser) {
                return;
            }

            $owner = $this->resolveOwner($user);
            if ($owner !== null) {
                $ownerKey = $owner->getKey();
                if (
                    (is_string($ownerKey) || is_int($ownerKey))
                    && hash_equals($expectedId, (string) $ownerKey)
                    && ($expectedType === null || hash_equals($expectedType, $owner->getMorphClass()))
                ) {
                    return;
                }
            }

            throw new OcrException((string) __('anagnosis::ocr.errors.forbidden'), 'forbidden', 403);
        }

        if (is_string($expectedSession) && $expectedSession !== '' && $sessionId !== null && hash_equals($expectedSession, $sessionId)) {
            return;
        }

        throw new OcrException((string) __('anagnosis::ocr.errors.forbidden'), 'forbidden', 403);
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

    private function resolveUserId(?Authenticatable $user): ?string
    {
        $id = $user?->getAuthIdentifier();

        return is_string($id) || is_int($id) ? (string) $id : null;
    }

    private function assertTargetSchemaBounds(mixed $rawSchema): void
    {
        if (! is_array($rawSchema)) {
            throw new OcrException(
                message: 'The target_schema field must be an object or array.',
                errorCode: 'invalid_target_schema',
                httpStatus: 422,
            );
        }

        try {
            $encoded = json_encode($rawSchema, JSON_THROW_ON_ERROR, self::MAX_TARGET_SCHEMA_DEPTH);
        } catch (\JsonException $e) {
            throw new OcrException(
                message: 'The target_schema field exceeds maximum nesting depth or contains invalid JSON data.',
                errorCode: 'invalid_target_schema',
                httpStatus: 422,
                previous: $e,
            );
        }

        if (strlen($encoded) > self::MAX_TARGET_SCHEMA_BYTES) {
            throw new OcrException(
                message: 'The target_schema field must not exceed '.self::MAX_TARGET_SCHEMA_BYTES.' bytes when serialized.',
                errorCode: 'invalid_target_schema',
                httpStatus: 422,
            );
        }
    }
}
