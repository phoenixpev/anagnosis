<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Phoenixpev\Anagnosis\Ai\Privacy\AiConsentValidator;
use Phoenixpev\Anagnosis\Ai\Privacy\AuditLogger;
use Phoenixpev\Anagnosis\Ai\Privacy\SensitivePayloadStripper;
use Phoenixpev\Anagnosis\Ai\Providers\AnthropicProvider;
use Phoenixpev\Anagnosis\Ai\Providers\FakeAiProvider;
use Phoenixpev\Anagnosis\Ai\Providers\GeminiProvider;
use Phoenixpev\Anagnosis\Ai\Providers\OllamaProvider;
use Phoenixpev\Anagnosis\Ai\Providers\OpenAiProvider;
use Phoenixpev\Anagnosis\Contracts\AiProvider;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Events\AiOcrConsentGranted;
use Phoenixpev\Anagnosis\Events\AiUsageRecorded;
use Phoenixpev\Anagnosis\Exceptions\AiConsentRequiredException;
use Phoenixpev\Anagnosis\Exceptions\AiContextBudgetExceededException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Support\CircuitBreaker;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * Executes an `AiRequest` side-by-side across multiple configured providers safely.
 *
 * For EVERY requested provider independently, enforces:
 * - `ocr.ai.allowed_providers` allowlist (locked to `ocr.ai.default` when null),
 * - explicit per-provider consent verification (`AiConsentValidator`, HTTP 428),
 * - sensitive field / redaction zone stripping (`SensitivePayloadStripper`),
 * - per-provider context budget (`ContextBudgetGuard`, HTTP 422),
 * - shared circuit breaker protection (`CircuitBreaker`, HTTP 503),
 * - consent/usage event dispatch and Tier 4 audit logging,
 * - zero silent fallback across locality boundaries.
 *
 * @api
 */
final class MultiProviderComparator
{
    private const int MAX_COMPARE_TIMEOUT_SECONDS = 20;

    /** @var list<string> */
    private const array HTTP_TIMEOUT_DRIVERS = [
        'openai',
        'anthropic',
        'gemini',
        'openai_compatible',
        'ollama',
    ];

    private readonly LogRedactor $logRedactor;

    private readonly ?AuditLoggerContract $auditLogger;

    private readonly ContextBudgetGuard $budgetGuard;

    public function __construct(
        private readonly OcrAiManager $aiManager,
        private readonly AiConsentValidator $consentValidator = new AiConsentValidator,
        private readonly SensitivePayloadStripper $payloadStripper = new SensitivePayloadStripper,
        ?LogRedactor $logRedactor = null,
        ?AuditLoggerContract $auditLogger = null,
        ?ContextBudgetGuard $budgetGuard = null,
        private readonly ?CacheRepository $cache = null,
    ) {
        $this->logRedactor = $logRedactor ?? new LogRedactor;
        $this->auditLogger = $auditLogger;
        $this->budgetGuard = $budgetGuard ?? new ContextBudgetGuard;
    }

    /**
     * @param  list<string>  $providerKeys
     * @param  array<string, array<string, mixed>>  $consentMetaByProvider
     * @param  array<string, mixed>  $sensitiveValues
     * @param  list<mixed>  $redactionZones
     * @param  list<string>|null  $allowedProvidersOverride  Optional explicit allowlist overriding config
     * @return list<array{
     *     provider: string,
     *     locality: ?string,
     *     content: ?string,
     *     input_tokens: ?int,
     *     output_tokens: ?int,
     *     latency_ms: float,
     *     error: ?string,
     *     error_code: ?string,
     *     http_status: int,
     *     status: 'completed'|'consent_required'|'forbidden'|'client_only'|'unavailable'|'error',
     *     stripped_sensitive_fields: list<string>,
     *     consent_policy_hash: ?string
     * }>
     */
    public function compare(
        AiRequest $request,
        array $providerKeys,
        #[\SensitiveParameter] array $consentMetaByProvider = [],
        #[\SensitiveParameter] array $sensitiveValues = [],
        array $redactionZones = [],
        ?OcrResult $ocrResult = null,
        bool $pseudonymizePii = false,
        ?array $allowedProvidersOverride = null,
        ?Authenticatable $user = null,
        ?Model $owner = null,
        ?string $fileHash = null,
        #[\SensitiveParameter] ?string $ipAddress = null,
        ?ContextBudgetGuard $budgetGuard = null,
        ?AuditLoggerContract $auditLogger = null,
    ): array {
        $normalizedKeys = $this->normalizeProviderKeys($providerKeys);
        $allowedProviders = $this->resolveAllowedProviders($allowedProvidersOverride);
        $effectiveBudgetGuard = $budgetGuard ?? $this->budgetGuard;
        $effectiveAuditLogger = $this->resolveAuditLogger($auditLogger);
        $results = [];

        foreach ($normalizedKeys as $providerKey) {
            $results[] = $this->evaluateProvider(
                providerKey: $providerKey,
                request: $request,
                allowedProviders: $allowedProviders,
                consentMeta: $this->extractProviderConsentMeta($consentMetaByProvider, $providerKey),
                sensitiveValues: $sensitiveValues,
                redactionZones: $redactionZones,
                ocrResult: $ocrResult,
                pseudonymizePii: $pseudonymizePii,
                user: $user,
                owner: $owner,
                fileHash: $fileHash,
                ipAddress: $ipAddress,
                budgetGuard: $effectiveBudgetGuard,
                auditLogger: $effectiveAuditLogger,
            );
        }

        return $results;
    }

    /**
     * @param  list<string>  $allowedProviders
     * @param  array<string, mixed>  $consentMeta
     * @param  array<string, mixed>  $sensitiveValues
     * @param  list<mixed>  $redactionZones
     * @return array{
     *     provider: string,
     *     locality: ?string,
     *     content: ?string,
     *     input_tokens: ?int,
     *     output_tokens: ?int,
     *     latency_ms: float,
     *     error: ?string,
     *     error_code: ?string,
     *     http_status: int,
     *     status: 'completed'|'consent_required'|'forbidden'|'client_only'|'unavailable'|'error',
     *     stripped_sensitive_fields: list<string>,
     *     consent_policy_hash: ?string
     * }
     */
    private function evaluateProvider(
        string $providerKey,
        AiRequest $request,
        array $allowedProviders,
        #[\SensitiveParameter] array $consentMeta,
        #[\SensitiveParameter] array $sensitiveValues,
        array $redactionZones,
        ?OcrResult $ocrResult,
        bool $pseudonymizePii,
        ?Authenticatable $user,
        ?Model $owner,
        ?string $fileHash,
        #[\SensitiveParameter] ?string $ipAddress,
        ContextBudgetGuard $budgetGuard,
        AuditLoggerContract $auditLogger,
    ): array {
        $rawScanId = $request->metadata['scan_id'] ?? null;
        $scanId = is_string($rawScanId) && trim($rawScanId) !== '' ? trim($rawScanId) : null;
        $userId = $this->resolveUserId($user);

        if (! in_array($providerKey, $allowedProviders, true)) {
            return $this->errorRow(
                provider: $providerKey,
                locality: null,
                error: "AI provider [{$providerKey}] is not in the configured allowlist.",
                errorCode: 'ai_provider_not_allowed',
                httpStatus: 403,
                status: 'forbidden',
                latencyMs: 0.0,
            );
        }

        try {
            $provider = $this->resolveProviderWithCompareTimeout($providerKey);
        } catch (OcrException $e) {
            if ($e->httpStatus >= 500) {
                $this->reportThrowable($e);
                $this->logEvent('error', 'anagnosis.ai_compare.provider_resolve_error', [
                    'provider' => $providerKey,
                    'scan_id' => $scanId,
                    'error_code' => $e->errorCode,
                    'http_status' => $e->httpStatus,
                    'detail' => $e->getMessage(),
                ]);
            }

            return $this->errorRow(
                provider: $providerKey,
                locality: null,
                error: $e->httpStatus >= 500
                    ? "AI provider [{$providerKey}] is currently unavailable."
                    : $this->logRedactor->redactString($e->getMessage()),
                errorCode: $e->errorCode,
                httpStatus: $e->httpStatus,
                status: 'unavailable',
                latencyMs: 0.0,
            );
        }

        if ($provider === null) {
            return $this->errorRow(
                provider: $providerKey,
                locality: null,
                error: "AI provider [{$providerKey}] is unavailable.",
                errorCode: 'ai_provider_not_found',
                httpStatus: 404,
                status: 'unavailable',
                latencyMs: 0.0,
            );
        }

        $profile = $provider->privacyProfile();
        $locality = $profile->locality->value;

        try {
            $consent = $this->consentValidator->validate($providerKey, $profile, $consentMeta);
        } catch (AiConsentRequiredException $e) {
            return $this->errorRow(
                provider: $providerKey,
                locality: $locality,
                error: $this->logRedactor->redactString($e->getMessage()),
                errorCode: $e->errorCode,
                httpStatus: 428,
                status: 'consent_required',
                latencyMs: 0.0,
                consentPolicyHash: $e->consentPolicyHash,
            );
        }

        $stripped = $this->payloadStripper->strip(
            request: $request,
            sensitiveValues: $sensitiveValues,
            redactionZones: $redactionZones,
            ocrResult: $ocrResult,
            profile: $profile,
            pseudonymizePii: $pseudonymizePii,
        );

        try {
            $budgetGuard->assertWithinBudget(
                request: $stripped['request'],
                limits: $provider->limits(),
                providerKey: $providerKey,
            );
        } catch (AiContextBudgetExceededException $e) {
            return $this->errorRow(
                provider: $providerKey,
                locality: $locality,
                error: $this->logRedactor->redactString($e->getMessage()),
                errorCode: $e->errorCode,
                httpStatus: 422,
                status: 'error',
                latencyMs: 0.0,
                strippedSensitiveFields: $stripped['stripped_keys'],
            );
        }

        $breaker = $this->circuitBreaker();
        if ($breaker !== null && ! $breaker->allowRequest($providerKey)) {
            return $this->errorRow(
                provider: $providerKey,
                locality: $locality,
                error: "AI provider [{$providerKey}] is temporarily unavailable.",
                errorCode: 'ai_provider_unavailable',
                httpStatus: 503,
                status: 'unavailable',
                latencyMs: 0.0,
                strippedSensitiveFields: $stripped['stripped_keys'],
            );
        }

        if ($consent !== null) {
            $this->dispatchConsentGranted(
                providerKey: $providerKey,
                profile: $profile,
                policyHash: $consent['policy_hash'],
                scope: $stripped['request']->scope,
                userId: $userId,
                scanId: $scanId,
            );
        }

        $startedAt = hrtime(true);

        try {
            $response = $provider->complete($stripped['request']);
            $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000.0, 2);
            $breaker?->recordSuccess($providerKey);

            $inputTokens = $response->inputTokens ?? $stripped['request']->estimateInputTokens();
            $outputTokens = $response->outputTokens ?? (int) ceil(strlen($response->content) / 4);
            $model = $response->model !== '' ? $response->model : $this->resolveModelHint($providerKey);

            $this->dispatchUsageRecorded(
                providerKey: $providerKey,
                model: $model,
                profile: $profile,
                inputTokens: $inputTokens,
                outputTokens: $outputTokens,
                actionKey: $stripped['request']->actionKey,
                userId: $userId,
                scanId: $scanId,
            );

            $auditLogger->log(
                action: AuditAction::AiAssist,
                locality: $profile->locality,
                driver: null,
                aiProvider: $providerKey,
                consentAcceptedAt: $consent['accepted_at'] ?? null,
                consentPolicyHash: $consent['policy_hash'] ?? null,
                fileHash: $fileHash,
                payloadScope: $stripped['request']->scope->value,
                estimatedTokens: $inputTokens + $outputTokens,
                userId: $userId,
                owner: $owner,
                ipAddress: $ipAddress,
                metadata: array_filter([
                    'mode' => 'compare',
                    'action_key' => $stripped['request']->actionKey,
                    'model' => $model,
                    'input_tokens' => $inputTokens,
                    'output_tokens' => $outputTokens,
                    'pseudonymized_count' => $stripped['request']->pseudonymizedCount,
                    'stripped_sensitive_count' => count($stripped['stripped_keys']),
                    'scan_id' => $scanId,
                ], static fn (mixed $v): bool => $v !== null),
            );

            return [
                'provider' => $providerKey,
                'locality' => $locality,
                'content' => $response->content,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'latency_ms' => $latencyMs,
                'error' => null,
                'error_code' => null,
                'http_status' => 200,
                'status' => 'completed',
                'stripped_sensitive_fields' => $stripped['stripped_keys'],
                'consent_policy_hash' => null,
            ];
        } catch (OcrException $e) {
            $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000.0, 2);
            $status = $e->errorCode === 'browser_provider_client_only' ? 'client_only' : 'error';

            if ($this->shouldTripBreaker($e)) {
                $this->recordBreakerFailure($breaker, $providerKey, $e->errorCode);
                $this->logEvent($e->httpStatus >= 500 ? 'error' : 'warning', 'anagnosis.ai_compare.provider_error', [
                    'provider' => $providerKey,
                    'scan_id' => $scanId,
                    'error_code' => $e->errorCode,
                    'http_status' => $e->httpStatus,
                    'exception' => $e::class,
                    'detail' => $e->getMessage(),
                ]);
            }

            if ($e->httpStatus >= 500) {
                $this->reportThrowable($e);
            }

            return $this->errorRow(
                provider: $providerKey,
                locality: $locality,
                error: $this->logRedactor->redactString($e->getMessage()),
                errorCode: $e->errorCode,
                httpStatus: $e->httpStatus,
                status: $status,
                latencyMs: $latencyMs,
                strippedSensitiveFields: $stripped['stripped_keys'],
            );
        } catch (\Throwable $e) {
            $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000.0, 2);
            $this->recordBreakerFailure($breaker, $providerKey, 'ai_provider_error');
            $this->reportThrowable($e);
            $this->logEvent('error', 'anagnosis.ai_compare.unexpected_error', [
                'provider' => $providerKey,
                'scan_id' => $scanId,
                'exception' => $e::class,
                'detail' => $e->getMessage(),
            ]);

            return $this->errorRow(
                provider: $providerKey,
                locality: $locality,
                error: "AI provider [{$providerKey}] encountered an unexpected error.",
                errorCode: 'ai_provider_error',
                httpStatus: 502,
                status: 'error',
                latencyMs: $latencyMs,
                strippedSensitiveFields: $stripped['stripped_keys'],
            );
        }
    }

    private function resolveProviderWithCompareTimeout(string $providerKey): ?AiProvider
    {
        $app = Facade::getFacadeApplication();
        $configKey = "ocr.ai.providers.{$providerKey}";
        $configRepo = null;
        $originalConfig = null;

        if ($app !== null && $app->bound('config')) {
            $candidate = $app->make('config');
            if ($candidate instanceof ConfigRepository) {
                $rawConfig = $candidate->get($configKey);
                if (is_array($rawConfig)) {
                    $driver = is_string($rawConfig['driver'] ?? null) && $rawConfig['driver'] !== ''
                        ? $rawConfig['driver']
                        : $providerKey;

                    if (in_array($driver, self::HTTP_TIMEOUT_DRIVERS, true)) {
                        $configRepo = $candidate;
                        $originalConfig = $rawConfig;
                        $compareTimeout = min(
                            self::MAX_COMPARE_TIMEOUT_SECONDS,
                            max(1, $this->configInt('ocr.ai.compare_timeout_seconds', self::MAX_COMPARE_TIMEOUT_SECONDS)),
                        );
                        $existingTimeout = $rawConfig['timeout_seconds'] ?? 60;
                        $timeoutInt = is_int($existingTimeout)
                            ? $existingTimeout
                            : (is_string($existingTimeout) && is_numeric($existingTimeout) ? (int) $existingTimeout : 60);
                        $existingConnect = $rawConfig['connect_timeout_seconds'] ?? 10;
                        $connectInt = is_int($existingConnect)
                            ? $existingConnect
                            : (is_string($existingConnect) && is_numeric($existingConnect) ? (int) $existingConnect : 10);

                        $patched = $rawConfig;
                        $patched['timeout_seconds'] = min($compareTimeout, max(1, $timeoutInt));
                        $patched['connect_timeout_seconds'] = min(10, $compareTimeout, max(1, $connectInt));
                        $patched['retry_times'] = 0;

                        $configRepo->set($configKey, $patched);
                    }
                }
            }
        }

        try {
            return $this->aiManager->provider($providerKey);
        } finally {
            if ($configRepo !== null && $originalConfig !== null) {
                $configRepo->set($configKey, $originalConfig);
            }
        }
    }

    /**
     * @param  list<string>  $providerKeys
     * @return list<string>
     */
    private function normalizeProviderKeys(array $providerKeys): array
    {
        $seen = [];
        $normalized = [];

        foreach ($providerKeys as $key) {
            $trimmed = trim($key);
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }

            $seen[$trimmed] = true;
            $normalized[] = $trimmed;
        }

        return $normalized;
    }

    /**
     * @param  list<string>|null  $override
     * @return list<string>
     */
    private function resolveAllowedProviders(?array $override): array
    {
        if ($override !== null) {
            return $this->normalizeProviderKeys($override);
        }

        $configured = null;
        $app = Facade::getFacadeApplication();
        if ($app !== null && $app->bound('config')) {
            $configured = config('ocr.ai.allowed_providers');
        }

        if (is_array($configured)) {
            $allowed = [];
            foreach ($configured as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $allowed[] = trim($entry);
                }
            }

            return $this->normalizeProviderKeys($allowed);
        }

        $default = $this->aiManager->defaultProviderKey();

        return $default !== null && $default !== '' ? [$default] : [];
    }

    /**
     * @param  array<string, array<string, mixed>>  $consentMetaByProvider
     * @return array<string, mixed>
     */
    private function extractProviderConsentMeta(#[\SensitiveParameter] array $consentMetaByProvider, string $providerKey): array
    {
        return $consentMetaByProvider[$providerKey] ?? [];
    }

    /**
     * @param  'consent_required'|'forbidden'|'client_only'|'unavailable'|'error'  $status
     * @param  list<string>  $strippedSensitiveFields
     * @return array{
     *     provider: string,
     *     locality: ?string,
     *     content: null,
     *     input_tokens: null,
     *     output_tokens: null,
     *     latency_ms: float,
     *     error: string,
     *     error_code: string,
     *     http_status: int,
     *     status: 'consent_required'|'forbidden'|'client_only'|'unavailable'|'error',
     *     stripped_sensitive_fields: list<string>,
     *     consent_policy_hash: ?string
     * }
     */
    private function errorRow(
        string $provider,
        ?string $locality,
        string $error,
        string $errorCode,
        int $httpStatus,
        string $status,
        float $latencyMs,
        array $strippedSensitiveFields = [],
        ?string $consentPolicyHash = null,
    ): array {
        return [
            'provider' => $provider,
            'locality' => $locality,
            'content' => null,
            'input_tokens' => null,
            'output_tokens' => null,
            'latency_ms' => $latencyMs,
            'error' => $error,
            'error_code' => $errorCode,
            'http_status' => $httpStatus,
            'status' => $status,
            'stripped_sensitive_fields' => $strippedSensitiveFields,
            'consent_policy_hash' => $consentPolicyHash,
        ];
    }

    private function dispatchConsentGranted(
        string $providerKey,
        PrivacyProfile $profile,
        string $policyHash,
        ContextScope $scope,
        ?string $userId,
        ?string $scanId,
    ): void {
        if (Facade::getFacadeApplication() === null) {
            return;
        }

        AiOcrConsentGranted::dispatch(
            $providerKey,
            $profile->locality,
            $policyHash,
            $scope,
            $userId,
            $scanId,
        );
    }

    private function dispatchUsageRecorded(
        string $providerKey,
        string $model,
        PrivacyProfile $profile,
        int $inputTokens,
        int $outputTokens,
        ?string $actionKey,
        ?string $userId,
        ?string $scanId,
    ): void {
        if (Facade::getFacadeApplication() === null) {
            return;
        }

        AiUsageRecorded::dispatch(
            $providerKey,
            $model,
            $profile->locality,
            $inputTokens,
            $outputTokens,
            $actionKey,
            $userId,
            $scanId,
        );
    }

    private function resolveAuditLogger(?AuditLoggerContract $override): AuditLoggerContract
    {
        if ($override !== null) {
            return $override;
        }

        if ($this->auditLogger !== null) {
            return $this->auditLogger;
        }

        $app = Facade::getFacadeApplication();
        if ($app !== null && $app->bound(AuditLoggerContract::class)) {
            try {
                return $app->make(AuditLoggerContract::class);
            } catch (\Throwable) {
                // Fall back to default AuditLogger instance.
            }
        }

        return new AuditLogger($this->logRedactor);
    }

    private function circuitBreaker(): ?CircuitBreaker
    {
        $repository = $this->cache;

        if ($repository === null) {
            if (Facade::getFacadeApplication() === null) {
                return null;
            }

            try {
                $storeName = $this->configString('ocr.workspace.cache_store');
                $repository = $storeName !== null ? Cache::store($storeName) : Cache::store();
            } catch (\Throwable) {
                return null;
            }
        }

        $prefix = $this->configString('ocr.workspace.cache_prefix') ?? 'anagnosis';
        $threshold = $this->configInt('ocr.ai.circuit_breaker.failure_threshold', 5);
        $cooldown = $this->configInt('ocr.ai.circuit_breaker.cooldown_seconds', 60);

        return new CircuitBreaker(
            cache: $repository,
            failureThreshold: max(1, $threshold),
            cooldownSeconds: max(1, $cooldown),
            prefix: $prefix,
        );
    }

    private function recordBreakerFailure(?CircuitBreaker $breaker, string $providerKey, string $errorCode): void
    {
        if ($breaker === null) {
            return;
        }

        $previousStatus = $breaker->state($providerKey)['status'];
        $breaker->recordFailure($providerKey, $errorCode);
        $nextState = $breaker->state($providerKey);

        if ($previousStatus !== 'open' && $nextState['status'] === 'open') {
            $this->logEvent('warning', 'anagnosis.ai.circuit_opened', [
                'provider' => $providerKey,
                'error_code' => $errorCode,
                'failures' => $nextState['failures'],
                'opened_until' => $nextState['opened_until'],
            ]);
        }
    }

    private function shouldTripBreaker(OcrException $e): bool
    {
        return $e->httpStatus >= 500 || $e->httpStatus === 429;
    }

    private function reportThrowable(\Throwable $e): void
    {
        if (Facade::getFacadeApplication() === null) {
            return;
        }

        try {
            report($e);
        } catch (\Throwable) {
            // Never let exception reporting disrupt remaining comparison rows.
        }
    }

    /**
     * @param  'warning'|'error'|'info'  $level
     * @param  array<string, mixed>  $context
     */
    private function logEvent(string $level, string $event, array $context): void
    {
        if (Facade::getFacadeApplication() === null) {
            return;
        }

        try {
            $channel = $this->configString('ocr.security.log_channel');
            $sanitized = array_filter($this->logRedactor->redact($context), static fn (mixed $v): bool => $v !== null);

            if ($channel !== null) {
                match ($level) {
                    'error' => Log::channel($channel)->error($event, $sanitized),
                    'warning' => Log::channel($channel)->warning($event, $sanitized),
                    default => Log::channel($channel)->info($event, $sanitized),
                };
            } else {
                match ($level) {
                    'error' => Log::error($event, $sanitized),
                    'warning' => Log::warning($event, $sanitized),
                    default => Log::info($event, $sanitized),
                };
            }
        } catch (\Throwable) {
            // Never let telemetry failures disrupt AI comparison execution.
        }
    }

    private function resolveModelHint(string $providerKey): string
    {
        $configuredModel = $this->configString("ocr.ai.providers.{$providerKey}.model");
        if ($configuredModel !== null) {
            return $configuredModel;
        }

        $driver = $this->configString("ocr.ai.providers.{$providerKey}.driver") ?? $providerKey;

        return match ($driver) {
            'openai' => OpenAiProvider::DEFAULT_MODEL,
            'anthropic' => AnthropicProvider::DEFAULT_MODEL,
            'gemini' => GeminiProvider::DEFAULT_MODEL,
            'ollama' => OllamaProvider::DEFAULT_MODEL,
            'fake' => FakeAiProvider::MODEL,
            'laravel_ai_bridge' => 'bridge',
            default => 'default',
        };
    }

    private function resolveUserId(?Authenticatable $user): ?string
    {
        $identifier = $user?->getAuthIdentifier();

        return is_string($identifier) || is_int($identifier) ? (string) $identifier : null;
    }

    private function configString(string $key): ?string
    {
        if (Facade::getFacadeApplication() === null) {
            return null;
        }

        try {
            $value = config($key);
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function configInt(string $key, int $default): int
    {
        if (Facade::getFacadeApplication() === null) {
            return $default;
        }

        try {
            $value = config($key, $default);
        } catch (\Throwable) {
            return $default;
        }

        return is_int($value) ? $value : (is_string($value) && is_numeric($value) ? (int) $value : $default);
    }
}
