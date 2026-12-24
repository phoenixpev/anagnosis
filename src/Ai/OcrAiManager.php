<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Phoenixpev\Anagnosis\Ai\Actions\AiActionRegistry;
use Phoenixpev\Anagnosis\Ai\Privacy\AiConsentValidator;
use Phoenixpev\Anagnosis\Ai\Privacy\AuditLogger;
use Phoenixpev\Anagnosis\Ai\Privacy\SensitivePayloadStripper;
use Phoenixpev\Anagnosis\Ai\Providers\AnthropicProvider;
use Phoenixpev\Anagnosis\Ai\Providers\BrowserPromptApiProvider;
use Phoenixpev\Anagnosis\Ai\Providers\FakeAiProvider;
use Phoenixpev\Anagnosis\Ai\Providers\GeminiProvider;
use Phoenixpev\Anagnosis\Ai\Providers\LaravelAiBridgeProvider;
use Phoenixpev\Anagnosis\Ai\Providers\OllamaProvider;
use Phoenixpev\Anagnosis\Ai\Providers\OpenAiCompatibleProvider;
use Phoenixpev\Anagnosis\Ai\Providers\OpenAiProvider;
use Phoenixpev\Anagnosis\Contracts\AiProvider;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\AiResponse;
use Phoenixpev\Anagnosis\Data\AiStreamChunk;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Events\AiOcrConsentGranted;
use Phoenixpev\Anagnosis\Events\AiUsageRecorded;
use Phoenixpev\Anagnosis\Exceptions\AiConsentRequiredException;
use Phoenixpev\Anagnosis\Exceptions\AiContextBudgetExceededException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\PrivacyBoundaryEscalationException;
use Phoenixpev\Anagnosis\Support\CircuitBreaker;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * Stateless, Octane-safe manager for opt-in, privacy-gated AI providers.
 *
 * Guarantees zero outbound network calls when `ocr.ai.default` is null, enforces
 * server-side consent verification (HTTP 428), prevents privacy-boundary downgrades
 * on fallback (HTTP 403), strips sensitive/redacted fields before egress, and
 * emits consent/usage events plus append-only Tier 4 audit entries.
 *
 * @api
 */
final class OcrAiManager
{
    /** @var list<string> */
    private const array BUILT_IN_SERVER_DRIVERS = [
        'openai',
        'anthropic',
        'gemini',
        'openai_compatible',
        'ollama',
        'laravel_ai_bridge',
        'fake',
    ];

    /** @var array<string, \Closure(array<string, mixed>, string): AiProvider> */
    private array $customCreators = [];

    private readonly AuditLoggerContract $auditLogger;

    private readonly LogRedactor $logRedactor;

    public function __construct(
        private readonly AiActionRegistry $actionRegistry = new AiActionRegistry,
        private readonly AiConsentValidator $consentValidator = new AiConsentValidator,
        private readonly SensitivePayloadStripper $payloadStripper = new SensitivePayloadStripper,
        ?AuditLoggerContract $auditLogger = null,
        private readonly ?CacheRepository $cache = null,
        ?LogRedactor $logRedactor = null,
    ) {
        $this->logRedactor = $logRedactor ?? new LogRedactor;
        $this->auditLogger = $auditLogger ?? new AuditLogger($this->logRedactor);
    }

    public function isEnabled(?string $providerKey = null): bool
    {
        return $this->resolveProviderKey($providerKey) !== null;
    }

    public function defaultProviderKey(): ?string
    {
        return $this->configString('ocr.ai.default');
    }

    public function fallbackProviderKey(): ?string
    {
        return $this->configString('ocr.ai.fallback');
    }

    public function actions(): AiActionRegistry
    {
        return $this->actionRegistry;
    }

    /**
     * Register a custom AI provider driver factory.
     *
     * @param  \Closure(array<string, mixed>, string): AiProvider  $creator
     */
    public function extend(string $driver, \Closure $creator): self
    {
        $this->customCreators[$driver] = $creator;

        return $this;
    }

    /**
     * Resolve a provider instance without instantiating HTTP clients or making network calls.
     *
     * @throws OcrException
     */
    public function provider(?string $providerKey = null): ?AiProvider
    {
        $key = $this->resolveProviderKey($providerKey);
        if ($key === null) {
            return null;
        }

        $providerConfig = $this->providerConfig($key);
        if ($providerConfig === null) {
            if (isset($this->customCreators[$key])) {
                return ($this->customCreators[$key])([], $key);
            }

            throw new OcrException(
                message: "AI provider [{$key}] is not configured.",
                errorCode: 'ai_provider_not_found',
                httpStatus: 404,
                context: ['provider' => $key],
            );
        }

        $driver = is_string($providerConfig['driver'] ?? null) && $providerConfig['driver'] !== ''
            ? $providerConfig['driver']
            : $key;

        if (isset($this->customCreators[$key])) {
            return ($this->customCreators[$key])($providerConfig, $key);
        }

        if (isset($this->customCreators[$driver])) {
            return ($this->customCreators[$driver])($providerConfig, $key);
        }

        return match ($driver) {
            'openai' => new OpenAiProvider($providerConfig, $key),
            'anthropic' => new AnthropicProvider($providerConfig, $key),
            'gemini' => new GeminiProvider($providerConfig, $key),
            'openai_compatible' => new OpenAiCompatibleProvider($providerConfig, $key),
            'ollama' => new OllamaProvider($providerConfig, $key),
            'browser' => new BrowserPromptApiProvider($providerConfig, $key),
            'laravel_ai_bridge' => new LaravelAiBridgeProvider($providerConfig, $key),
            'fake' => new FakeAiProvider($providerConfig, $key),
            default => throw new OcrException(
                message: "AI provider driver [{$driver}] is not supported on the server.",
                errorCode: 'ai_driver_not_supported',
                httpStatus: 500,
                context: ['provider' => $key, 'driver' => $driver],
            ),
        };
    }

    /**
     * Return server-resolvable, configured provider keys without performing any network calls.
     *
     * @return list<string>
     */
    public function availableProviders(): array
    {
        $available = [];
        $providers = $this->configArray('ocr.ai.providers');

        foreach ($providers as $key => $rawConfig) {
            if (! is_string($key) || ! is_array($rawConfig)) {
                continue;
            }

            $config = $this->stringKeyedArray($rawConfig);
            $driver = is_string($config['driver'] ?? null) && $config['driver'] !== ''
                ? $config['driver']
                : $key;

            if ($this->isProviderAvailable($key, $driver, $config)) {
                $available[] = $key;
            }
        }

        foreach (array_keys($this->customCreators) as $customKey) {
            if (! in_array($customKey, $available, true) && ! in_array($customKey, self::BUILT_IN_SERVER_DRIVERS, true)) {
                $available[] = $customKey;
            }
        }

        return $available;
    }

    public function privacyProfile(?string $providerKey = null): ?PrivacyProfile
    {
        return $this->provider($providerKey)?->privacyProfile();
    }

    public function consentPolicyHash(?string $providerKey = null): ?string
    {
        $key = $this->resolveProviderKey($providerKey);
        if ($key === null) {
            return null;
        }

        $profile = $this->privacyProfile($key);
        if ($profile === null) {
            return null;
        }

        return $this->consentValidator->policyHash($key, $profile);
    }

    public function canFallback(?string $primaryKey = null, ?string $fallbackKey = null): bool
    {
        $resolvedPrimary = $this->resolveProviderKey($primaryKey);
        $resolvedFallback = $fallbackKey ?? $this->fallbackProviderKey();

        if ($resolvedPrimary === null || $resolvedFallback === null || $resolvedPrimary === $resolvedFallback) {
            return false;
        }

        $primaryProfile = $this->privacyProfile($resolvedPrimary);
        $fallbackProfile = $this->privacyProfile($resolvedFallback);

        if ($primaryProfile === null || $fallbackProfile === null) {
            return false;
        }

        return $primaryProfile->canFallbackTo($fallbackProfile);
    }

    /**
     * @throws PrivacyBoundaryEscalationException
     */
    public function assertFallbackAllowed(string $primaryKey, string $fallbackKey): void
    {
        $primary = $this->provider($primaryKey);
        $fallback = $this->provider($fallbackKey);

        if ($primary === null || $fallback === null) {
            throw new PrivacyBoundaryEscalationException(
                message: 'Cannot fall back because one of the providers is not available.',
                primaryProvider: $primaryKey,
                fallbackProvider: $fallbackKey,
            );
        }

        if (! $primary->privacyProfile()->canFallbackTo($fallback->privacyProfile())) {
            throw new PrivacyBoundaryEscalationException(
                message: "Cannot silently fall back from [{$primaryKey}] ({$primary->privacyProfile()->locality->value}) to [{$fallbackKey}] ({$fallback->privacyProfile()->locality->value}).",
                primaryProvider: $primaryKey,
                fallbackProvider: $fallbackKey,
            );
        }
    }

    /**
     * Execute a non-streaming AI request with consent, stripping, circuit breaker,
     * privacy-boundary-safe fallback, events, and audit logging.
     *
     * @param  array<string, mixed>  $consentMeta
     * @param  array<string, mixed>  $sensitiveValues
     * @param  list<mixed>  $redactionZones
     *
     * @throws OcrException
     * @throws AiConsentRequiredException
     * @throws PrivacyBoundaryEscalationException
     * @throws AiContextBudgetExceededException
     */
    public function run(
        AiRequest $request,
        ?string $providerKey = null,
        #[\SensitiveParameter] array $consentMeta = [],
        #[\SensitiveParameter] array $sensitiveValues = [],
        ?Authenticatable $user = null,
        array $redactionZones = [],
        ?OcrResult $ocrResult = null,
        ?string $scanId = null,
        ?string $fileHash = null,
        ?Model $owner = null,
        #[\SensitiveParameter] ?string $ipAddress = null,
    ): AiResponse {
        $prepared = $this->prepareExecution(
            request: $request,
            providerKey: $providerKey,
            consentMeta: $consentMeta,
            sensitiveValues: $sensitiveValues,
            redactionZones: $redactionZones,
            ocrResult: $ocrResult,
            forceStream: false,
        );

        $userId = $this->resolveUserId($user);

        if ($prepared['consent'] !== null) {
            $this->dispatchConsentGranted(
                providerKey: $prepared['provider_key'],
                profile: $prepared['profile'],
                policyHash: $prepared['consent']['policy_hash'],
                scope: $prepared['request']->scope,
                userId: $userId,
                scanId: $scanId,
            );
        }

        try {
            $response = $prepared['provider']->complete($prepared['request']);
            $this->circuitBreaker($prepared['provider_key'])?->recordSuccess($prepared['provider_key']);
        } catch (\Throwable $e) {
            if ($this->shouldTripBreaker($e)) {
                $this->recordBreakerFailure($prepared['provider_key'], $e instanceof OcrException ? $e->errorCode : 'ai_provider_error');
            }

            if ($prepared['used_fallback'] || ! $this->canAttemptFallbackAfterError($e)) {
                throw $this->toSafeException($e, $prepared['provider_key']);
            }

            $fallbackKey = $this->fallbackProviderKey();
            if ($fallbackKey === null || $fallbackKey === $prepared['provider_key']) {
                throw $this->toSafeException($e, $prepared['provider_key']);
            }

            $fallback = $this->prepareFallback(
                primaryKey: $prepared['primary_key'],
                primaryProfile: $prepared['primary_profile'],
                fallbackKey: $fallbackKey,
                baseRequest: $prepared['base_request'],
                consentMeta: $consentMeta,
                sensitiveValues: $sensitiveValues,
                redactionZones: $redactionZones,
                ocrResult: $ocrResult,
                forceStream: false,
                previous: $e,
            );

            $this->logEvent('warning', 'anagnosis.ai.failover', [
                'primary_provider' => $prepared['primary_key'],
                'fallback_provider' => $fallback['provider_key'],
                'primary_locality' => $prepared['primary_profile']->locality->value,
                'fallback_locality' => $fallback['profile']->locality->value,
                'reason' => $e instanceof OcrException ? $e->errorCode : $e::class,
                'scan_id' => $scanId,
            ]);

            if ($fallback['consent'] !== null) {
                $this->dispatchConsentGranted(
                    providerKey: $fallback['provider_key'],
                    profile: $fallback['profile'],
                    policyHash: $fallback['consent']['policy_hash'],
                    scope: $fallback['request']->scope,
                    userId: $userId,
                    scanId: $scanId,
                );
            }

            try {
                $response = $fallback['provider']->complete($fallback['request']);
                $this->circuitBreaker($fallback['provider_key'])?->recordSuccess($fallback['provider_key']);
                $prepared = $fallback;
            } catch (\Throwable $fallbackError) {
                if ($this->shouldTripBreaker($fallbackError)) {
                    $this->recordBreakerFailure($fallback['provider_key'], $fallbackError instanceof OcrException ? $fallbackError->errorCode : 'ai_provider_error');
                }

                throw $this->toSafeException($fallbackError, $fallback['provider_key']);
            }
        }

        $inputTokens = $response->inputTokens ?? $prepared['request']->estimateInputTokens();
        $outputTokens = $response->outputTokens ?? (int) ceil(strlen($response->content) / 4);
        $model = $response->model !== '' ? $response->model : $this->resolveModelHint($prepared['provider_key']);

        $this->recordUsageAndAudit(
            providerKey: $prepared['provider_key'],
            model: $model,
            profile: $prepared['profile'],
            request: $prepared['request'],
            consent: $prepared['consent'],
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            userId: $userId,
            owner: $owner,
            scanId: $scanId,
            fileHash: $fileHash,
            ipAddress: $ipAddress,
            usedFallback: $prepared['used_fallback'],
        );

        return new AiResponse(
            content: $response->content,
            structuredData: $response->structuredData,
            provider: $response->provider !== '' ? $response->provider : $prepared['provider_key'],
            model: $model,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            finishReason: $response->finishReason,
            metadata: [
                ...$response->metadata,
                'stripped_sensitive_fields' => $prepared['request']->strippedSensitiveFields,
                'used_fallback' => $prepared['used_fallback'],
            ],
        );
    }

    /**
     * Validate synchronously and return a streaming SSE chunk generator.
     *
     * Validation errors (404 disabled, 428 consent required, 403 privacy escalation,
     * 422 budget exceeded, 503 circuit open) throw immediately BEFORE the caller begins
     * iterating or flushes HTTP 200 SSE headers.
     *
     * @param  array<string, mixed>  $consentMeta
     * @param  array<string, mixed>  $sensitiveValues
     * @param  list<mixed>  $redactionZones
     * @return \Generator<int, AiStreamChunk>
     *
     * @throws OcrException
     * @throws AiConsentRequiredException
     * @throws PrivacyBoundaryEscalationException
     * @throws AiContextBudgetExceededException
     */
    public function stream(
        AiRequest $request,
        ?string $providerKey = null,
        #[\SensitiveParameter] array $consentMeta = [],
        #[\SensitiveParameter] array $sensitiveValues = [],
        ?Authenticatable $user = null,
        array $redactionZones = [],
        ?OcrResult $ocrResult = null,
        ?string $scanId = null,
        ?string $fileHash = null,
        ?Model $owner = null,
        #[\SensitiveParameter] ?string $ipAddress = null,
    ): \Generator {
        $prepared = $this->prepareExecution(
            request: $request,
            providerKey: $providerKey,
            consentMeta: $consentMeta,
            sensitiveValues: $sensitiveValues,
            redactionZones: $redactionZones,
            ocrResult: $ocrResult,
            forceStream: true,
        );

        $userId = $this->resolveUserId($user);

        if ($prepared['consent'] !== null) {
            $this->dispatchConsentGranted(
                providerKey: $prepared['provider_key'],
                profile: $prepared['profile'],
                policyHash: $prepared['consent']['policy_hash'],
                scope: $prepared['request']->scope,
                userId: $userId,
                scanId: $scanId,
            );
        }

        try {
            $upstreamStream = $prepared['provider']->stream($prepared['request']);
        } catch (\Throwable $e) {
            if ($this->shouldTripBreaker($e)) {
                $this->recordBreakerFailure($prepared['provider_key'], $e instanceof OcrException ? $e->errorCode : 'ai_provider_error');
            }

            if ($prepared['used_fallback'] || ! $this->canAttemptFallbackAfterError($e)) {
                throw $this->toSafeException($e, $prepared['provider_key']);
            }

            $fallbackKey = $this->fallbackProviderKey();
            if ($fallbackKey === null || $fallbackKey === $prepared['provider_key']) {
                throw $this->toSafeException($e, $prepared['provider_key']);
            }

            $fallback = $this->prepareFallback(
                primaryKey: $prepared['primary_key'],
                primaryProfile: $prepared['primary_profile'],
                fallbackKey: $fallbackKey,
                baseRequest: $prepared['base_request'],
                consentMeta: $consentMeta,
                sensitiveValues: $sensitiveValues,
                redactionZones: $redactionZones,
                ocrResult: $ocrResult,
                forceStream: true,
                previous: $e,
            );

            $this->logEvent('warning', 'anagnosis.ai.failover', [
                'primary_provider' => $prepared['primary_key'],
                'fallback_provider' => $fallback['provider_key'],
                'primary_locality' => $prepared['primary_profile']->locality->value,
                'fallback_locality' => $fallback['profile']->locality->value,
                'reason' => $e instanceof OcrException ? $e->errorCode : $e::class,
                'scan_id' => $scanId,
            ]);

            if ($fallback['consent'] !== null) {
                $this->dispatchConsentGranted(
                    providerKey: $fallback['provider_key'],
                    profile: $fallback['profile'],
                    policyHash: $fallback['consent']['policy_hash'],
                    scope: $fallback['request']->scope,
                    userId: $userId,
                    scanId: $scanId,
                );
            }

            try {
                $upstreamStream = $fallback['provider']->stream($fallback['request']);
                $prepared = $fallback;
            } catch (\Throwable $fallbackError) {
                if ($this->shouldTripBreaker($fallbackError)) {
                    $this->recordBreakerFailure($fallback['provider_key'], $fallbackError instanceof OcrException ? $fallbackError->errorCode : 'ai_provider_error');
                }

                throw $this->toSafeException($fallbackError, $fallback['provider_key']);
            }
        }

        return $this->consumePreparedStream(
            prepared: $prepared,
            upstreamStream: $upstreamStream,
            userId: $userId,
            owner: $owner,
            scanId: $scanId,
            fileHash: $fileHash,
            ipAddress: $ipAddress,
        );
    }

    /**
     * Stateless manager requires no per-request cleanup; exposed for Octane reset hooks.
     */
    public function flush(): void
    {
        // Intentionally empty: custom driver creators are boot-time configuration.
    }

    /**
     * @param  array{
     *     primary_key: string,
     *     primary_profile: PrivacyProfile,
     *     provider_key: string,
     *     provider: AiProvider,
     *     profile: PrivacyProfile,
     *     base_request: AiRequest,
     *     request: AiRequest,
     *     consent: array{provider: string, policy_hash: string, accepted_at: CarbonImmutable}|null,
     *     used_fallback: bool
     * }  $prepared
     * @param  \Generator<int, AiStreamChunk>  $upstreamStream
     * @return \Generator<int, AiStreamChunk>
     */
    private function consumePreparedStream(
        array $prepared,
        \Generator $upstreamStream,
        ?string $userId,
        ?Model $owner,
        ?string $scanId,
        ?string $fileHash,
        #[\SensitiveParameter] ?string $ipAddress,
    ): \Generator {
        $modelHint = $this->resolveModelHint($prepared['provider_key']);
        $estimatedInputTokens = $prepared['request']->estimateInputTokens();

        yield new AiStreamChunk(
            event: 'meta',
            text: '',
            data: [
                'provider' => $prepared['provider_key'],
                'locality' => $prepared['profile']->locality->value,
                'model' => $modelHint,
                'pseudonymized_count' => $prepared['request']->pseudonymizedCount,
                'stripped_sensitive_fields' => $prepared['request']->strippedSensitiveFields,
                'estimated_input_tokens' => $estimatedInputTokens,
            ],
            isFinal: false,
        );

        $accumulated = '';
        $structuredData = null;
        $inputTokens = null;
        $outputTokens = null;
        $finishReason = null;
        $streamStatus = 'completed';
        $errorCode = null;
        $completedLoop = false;
        $auditLogId = null;

        try {
            foreach ($upstreamStream as $chunk) {
                if ($chunk->event === 'delta') {
                    $accumulated .= $chunk->text;

                    yield $chunk;

                    continue;
                }

                if ($chunk->event === 'grounding') {
                    yield $chunk;

                    continue;
                }

                if ($chunk->event === 'done') {
                    if (is_string($chunk->data['content'] ?? null)) {
                        $accumulated = $chunk->data['content'];
                    }
                    if (array_key_exists('structured_data', $chunk->data) && is_array($chunk->data['structured_data'])) {
                        $structuredData = $this->stringKeyedArray($chunk->data['structured_data']);
                    }
                    if (is_int($chunk->data['input_tokens'] ?? null)) {
                        $inputTokens = $chunk->data['input_tokens'];
                    }
                    if (is_int($chunk->data['output_tokens'] ?? null)) {
                        $outputTokens = $chunk->data['output_tokens'];
                    }
                    if (is_string($chunk->data['finish_reason'] ?? null)) {
                        $finishReason = $chunk->data['finish_reason'];
                    }

                    continue;
                }

                if ($chunk->event === 'error') {
                    $streamStatus = 'error';
                    $errorCode = is_string($chunk->data['code'] ?? null) ? $chunk->data['code'] : 'ai_stream_error';
                    $this->recordBreakerFailure($prepared['provider_key'], $errorCode);
                    $this->logEvent('warning', 'anagnosis.ai.stream_error', [
                        'provider' => $prepared['provider_key'],
                        'error_code' => $errorCode,
                        'scan_id' => $scanId,
                    ]);

                    yield $chunk;

                    return;
                }
            }

            $completedLoop = true;
            $this->circuitBreaker($prepared['provider_key'])?->recordSuccess($prepared['provider_key']);
        } catch (\Throwable $e) {
            $streamStatus = 'error';
            $safe = $this->toSafeException($e, $prepared['provider_key']);
            $errorCode = $safe->errorCode;

            if ($this->shouldTripBreaker($e)) {
                $this->recordBreakerFailure($prepared['provider_key'], $errorCode);
            }

            $this->logEvent('error', 'anagnosis.ai.stream_exception', [
                'provider' => $prepared['provider_key'],
                'error_code' => $errorCode,
                'exception' => $e::class,
                'scan_id' => $scanId,
            ]);

            yield new AiStreamChunk(
                event: 'error',
                text: '',
                data: [
                    'code' => $safe->errorCode,
                    'message' => $safe->getMessage(),
                ],
                isFinal: true,
            );

            return;
        } finally {
            $finalInputTokens = $inputTokens ?? $estimatedInputTokens;
            $finalOutputTokens = $outputTokens ?? (int) ceil(strlen($accumulated) / 4);

            if ($streamStatus === 'completed' && ! $completedLoop) {
                $streamStatus = 'aborted';
            }

            try {
                $auditLogId = $this->recordUsageAndAudit(
                    providerKey: $prepared['provider_key'],
                    model: $modelHint,
                    profile: $prepared['profile'],
                    request: $prepared['request'],
                    consent: $prepared['consent'],
                    inputTokens: $finalInputTokens,
                    outputTokens: $finalOutputTokens,
                    userId: $userId,
                    owner: $owner,
                    scanId: $scanId,
                    fileHash: $fileHash,
                    ipAddress: $ipAddress,
                    usedFallback: $prepared['used_fallback'],
                    streamStatus: $streamStatus,
                    errorCode: $errorCode,
                );
            } catch (\Throwable $auditError) {
                $this->logEvent('error', 'anagnosis.ai.audit_record_failed', [
                    'provider' => $prepared['provider_key'],
                    'exception' => $auditError::class,
                    'scan_id' => $scanId,
                ]);
            }
        }

        $finalInputTokens = $inputTokens ?? $estimatedInputTokens;
        $finalOutputTokens = $outputTokens ?? (int) ceil(strlen($accumulated) / 4);

        yield new AiStreamChunk(
            event: 'done',
            text: '',
            data: [
                'content' => $accumulated,
                'structured_data' => $structuredData,
                'input_tokens' => $finalInputTokens,
                'output_tokens' => $finalOutputTokens,
                'finish_reason' => $finishReason,
                'audit_log_id' => $auditLogId,
            ],
            isFinal: true,
        );
    }

    /**
     * @param  array<string, mixed>  $consentMeta
     * @param  array<string, mixed>  $sensitiveValues
     * @param  list<mixed>  $redactionZones
     * @return array{
     *     primary_key: string,
     *     primary_profile: PrivacyProfile,
     *     provider_key: string,
     *     provider: AiProvider,
     *     profile: PrivacyProfile,
     *     base_request: AiRequest,
     *     request: AiRequest,
     *     consent: array{provider: string, policy_hash: string, accepted_at: CarbonImmutable}|null,
     *     used_fallback: bool
     * }
     */
    private function prepareExecution(
        AiRequest $request,
        ?string $providerKey,
        #[\SensitiveParameter] array $consentMeta,
        #[\SensitiveParameter] array $sensitiveValues,
        array $redactionZones,
        ?OcrResult $ocrResult,
        bool $forceStream,
    ): array {
        $primaryKey = $this->resolveProviderKey($providerKey);
        if ($primaryKey === null) {
            throw new OcrException(
                message: 'AI assistance is currently disabled.',
                errorCode: 'ai_disabled',
                httpStatus: 404,
            );
        }

        if ($request->actionKey === null && ! $this->configBool('ocr.ai.allow_freeform_prompts', true)) {
            throw new OcrException(
                message: 'Freeform AI prompts are disabled by configuration.',
                errorCode: 'ai_freeform_disabled',
                httpStatus: 403,
            );
        }

        $primary = $this->provider($primaryKey);
        if ($primary === null) {
            throw new OcrException(
                message: 'AI assistance is currently disabled.',
                errorCode: 'ai_disabled',
                httpStatus: 404,
            );
        }

        $primaryProfile = $primary->privacyProfile();
        $consent = $this->consentValidator->validate($primaryKey, $primaryProfile, $consentMeta);
        $baseRequest = $this->applyActionDefaults($request, $forceStream);

        $primaryBreaker = $this->circuitBreaker($primaryKey);
        if ($primaryBreaker !== null && ! $primaryBreaker->allowRequest($primaryKey)) {
            $fallbackKey = $this->fallbackProviderKey();
            if ($fallbackKey !== null && $fallbackKey !== $primaryKey) {
                $fallback = $this->prepareFallback(
                    primaryKey: $primaryKey,
                    primaryProfile: $primaryProfile,
                    fallbackKey: $fallbackKey,
                    baseRequest: $baseRequest,
                    consentMeta: $consentMeta,
                    sensitiveValues: $sensitiveValues,
                    redactionZones: $redactionZones,
                    ocrResult: $ocrResult,
                    forceStream: $forceStream,
                    previous: null,
                );

                $this->logEvent('warning', 'anagnosis.ai.failover', [
                    'primary_provider' => $primaryKey,
                    'fallback_provider' => $fallbackKey,
                    'primary_locality' => $primaryProfile->locality->value,
                    'fallback_locality' => $fallback['profile']->locality->value,
                    'reason' => 'circuit_open',
                ]);

                return $fallback;
            }

            throw new OcrException(
                message: "AI provider [{$primaryKey}] is temporarily unavailable.",
                errorCode: 'ai_provider_unavailable',
                httpStatus: 503,
                context: ['provider' => $primaryKey],
            );
        }

        $sanitized = $this->sanitizeForProvider(
            request: $baseRequest,
            provider: $primary,
            profile: $primaryProfile,
            sensitiveValues: $sensitiveValues,
            redactionZones: $redactionZones,
            ocrResult: $ocrResult,
        );

        return [
            'primary_key' => $primaryKey,
            'primary_profile' => $primaryProfile,
            'provider_key' => $primaryKey,
            'provider' => $primary,
            'profile' => $primaryProfile,
            'base_request' => $baseRequest,
            'request' => $sanitized,
            'consent' => $consent,
            'used_fallback' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $consentMeta
     * @param  array<string, mixed>  $sensitiveValues
     * @param  list<mixed>  $redactionZones
     * @return array{
     *     primary_key: string,
     *     primary_profile: PrivacyProfile,
     *     provider_key: string,
     *     provider: AiProvider,
     *     profile: PrivacyProfile,
     *     base_request: AiRequest,
     *     request: AiRequest,
     *     consent: array{provider: string, policy_hash: string, accepted_at: CarbonImmutable}|null,
     *     used_fallback: bool
     * }
     */
    private function prepareFallback(
        string $primaryKey,
        PrivacyProfile $primaryProfile,
        string $fallbackKey,
        AiRequest $baseRequest,
        #[\SensitiveParameter] array $consentMeta,
        #[\SensitiveParameter] array $sensitiveValues,
        array $redactionZones,
        ?OcrResult $ocrResult,
        bool $forceStream,
        ?\Throwable $previous,
    ): array {
        $fallback = $this->provider($fallbackKey);
        if ($fallback === null) {
            throw new OcrException(
                message: "Fallback AI provider [{$fallbackKey}] is unavailable.",
                errorCode: 'ai_provider_unavailable',
                httpStatus: 503,
                context: ['primary_provider' => $primaryKey, 'fallback_provider' => $fallbackKey],
                previous: $previous,
            );
        }

        $fallbackProfile = $fallback->privacyProfile();

        if (! $primaryProfile->canFallbackTo($fallbackProfile)) {
            throw new PrivacyBoundaryEscalationException(
                message: "Cannot silently fall back from [{$primaryKey}] ({$primaryProfile->locality->value}) to [{$fallbackKey}] ({$fallbackProfile->locality->value}).",
                primaryProvider: $primaryKey,
                fallbackProvider: $fallbackKey,
                previous: $previous,
            );
        }

        // Prevent unconsented cross-provider fallback between two external providers.
        $fallbackConsent = $this->consentValidator->validate($fallbackKey, $fallbackProfile, $consentMeta);

        $fallbackBreaker = $this->circuitBreaker($fallbackKey);
        if ($fallbackBreaker !== null && ! $fallbackBreaker->allowRequest($fallbackKey)) {
            throw new OcrException(
                message: "Fallback AI provider [{$fallbackKey}] is temporarily unavailable.",
                errorCode: 'ai_provider_unavailable',
                httpStatus: 503,
                context: ['primary_provider' => $primaryKey, 'fallback_provider' => $fallbackKey],
                previous: $previous,
            );
        }

        $preparedBase = $forceStream !== $baseRequest->stream
            ? new AiRequest(
                prompt: $baseRequest->prompt,
                systemPrompt: $baseRequest->systemPrompt,
                actionKey: $baseRequest->actionKey,
                scope: $baseRequest->scope,
                documentText: $baseRequest->documentText,
                imagePaths: $baseRequest->imagePaths,
                responseSchema: $baseRequest->responseSchema,
                temperature: $baseRequest->temperature,
                maxOutputTokens: $baseRequest->maxOutputTokens,
                stream: $forceStream,
                strippedSensitiveFields: $baseRequest->strippedSensitiveFields,
                pseudonymizedCount: $baseRequest->pseudonymizedCount,
                metadata: $baseRequest->metadata,
            )
            : $baseRequest;

        $sanitized = $this->sanitizeForProvider(
            request: $preparedBase,
            provider: $fallback,
            profile: $fallbackProfile,
            sensitiveValues: $sensitiveValues,
            redactionZones: $redactionZones,
            ocrResult: $ocrResult,
        );

        return [
            'primary_key' => $primaryKey,
            'primary_profile' => $primaryProfile,
            'provider_key' => $fallbackKey,
            'provider' => $fallback,
            'profile' => $fallbackProfile,
            'base_request' => $preparedBase,
            'request' => $sanitized,
            'consent' => $fallbackConsent,
            'used_fallback' => true,
        ];
    }

    private function applyActionDefaults(AiRequest $request, bool $forceStream): AiRequest
    {
        $action = $request->actionKey !== null
            ? $this->actionRegistry->get($request->actionKey)
            : null;

        $systemPrompt = $request->systemPrompt ?? $action?->systemPrompt;

        if ($systemPrompt === $request->systemPrompt && $request->stream === $forceStream) {
            return $request;
        }

        return new AiRequest(
            prompt: $request->prompt,
            systemPrompt: $systemPrompt,
            actionKey: $request->actionKey,
            scope: $request->scope,
            documentText: $request->documentText,
            imagePaths: $request->imagePaths,
            responseSchema: $request->responseSchema,
            temperature: $request->temperature,
            maxOutputTokens: $request->maxOutputTokens,
            stream: $forceStream,
            strippedSensitiveFields: $request->strippedSensitiveFields,
            pseudonymizedCount: $request->pseudonymizedCount,
            metadata: $request->metadata,
        );
    }

    /**
     * @param  array<string, mixed>  $sensitiveValues
     * @param  list<mixed>  $redactionZones
     */
    private function sanitizeForProvider(
        AiRequest $request,
        AiProvider $provider,
        PrivacyProfile $profile,
        #[\SensitiveParameter] array $sensitiveValues,
        array $redactionZones,
        ?OcrResult $ocrResult,
    ): AiRequest {
        $allowImages = $request->scope === ContextScope::ImageAndText
            && $this->configBool('ocr.ai.allow_image_context', false)
            && $provider->supportsVision();

        $imageFiltered = $allowImages || $request->imagePaths === []
            ? $request
            : new AiRequest(
                prompt: $request->prompt,
                systemPrompt: $request->systemPrompt,
                actionKey: $request->actionKey,
                scope: $request->scope,
                documentText: $request->documentText,
                imagePaths: [],
                responseSchema: $request->responseSchema,
                temperature: $request->temperature,
                maxOutputTokens: $request->maxOutputTokens,
                stream: $request->stream,
                strippedSensitiveFields: $request->strippedSensitiveFields,
                pseudonymizedCount: $request->pseudonymizedCount,
                metadata: $request->metadata,
            );

        $stripped = $this->payloadStripper->strip(
            request: $imageFiltered,
            sensitiveValues: $sensitiveValues,
            redactionZones: $redactionZones,
            ocrResult: $ocrResult,
            profile: $profile,
        );

        $sanitized = $stripped['request'];
        $estimatedTokens = $sanitized->estimateInputTokens();
        $maxContextTokens = $provider->limits()->maxContextTokens;

        if ($estimatedTokens > $maxContextTokens) {
            throw new AiContextBudgetExceededException(
                estimatedTokens: $estimatedTokens,
                maxContextTokens: $maxContextTokens,
            );
        }

        return $sanitized;
    }

    /**
     * @param  array{provider: string, policy_hash: string, accepted_at: CarbonImmutable}|null  $consent
     */
    private function recordUsageAndAudit(
        string $providerKey,
        string $model,
        PrivacyProfile $profile,
        AiRequest $request,
        ?array $consent,
        int $inputTokens,
        int $outputTokens,
        ?string $userId,
        ?Model $owner,
        ?string $scanId,
        ?string $fileHash,
        #[\SensitiveParameter] ?string $ipAddress,
        bool $usedFallback,
        ?string $streamStatus = null,
        ?string $errorCode = null,
    ): ?string {
        if (Facade::getFacadeApplication() !== null) {
            AiUsageRecorded::dispatch(
                $providerKey,
                $model,
                $profile->locality,
                $inputTokens,
                $outputTokens,
                $request->actionKey,
                $userId,
                $scanId,
            );
        }

        return $this->auditLogger->log(
            action: AuditAction::AiAssist,
            locality: $profile->locality,
            driver: null,
            aiProvider: $providerKey,
            consentAcceptedAt: $consent['accepted_at'] ?? null,
            consentPolicyHash: $consent['policy_hash'] ?? null,
            fileHash: $fileHash,
            payloadScope: $request->scope->value,
            estimatedTokens: $inputTokens + $outputTokens,
            userId: $userId,
            owner: $owner,
            ipAddress: $ipAddress,
            metadata: array_filter([
                'action_key' => $request->actionKey,
                'model' => $model,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'pseudonymized_count' => $request->pseudonymizedCount,
                'stripped_sensitive_count' => count($request->strippedSensitiveFields),
                'used_fallback' => $usedFallback ? true : null,
                'stream_status' => $streamStatus,
                'error_code' => $errorCode,
                'scan_id' => $scanId,
            ], static fn (mixed $v): bool => $v !== null),
        );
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

    private function circuitBreaker(string $providerKey): ?CircuitBreaker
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

    private function recordBreakerFailure(string $providerKey, string $errorCode): void
    {
        $breaker = $this->circuitBreaker($providerKey);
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
            // Never let telemetry failures disrupt AI execution.
        }
    }

    private function shouldTripBreaker(\Throwable $e): bool
    {
        if (! $e instanceof OcrException) {
            return true;
        }

        return $e->httpStatus >= 500 || $e->httpStatus === 429;
    }

    private function canAttemptFallbackAfterError(\Throwable $e): bool
    {
        if (! $e instanceof OcrException) {
            return true;
        }

        if (
            $e instanceof AiConsentRequiredException
            || $e instanceof PrivacyBoundaryEscalationException
            || $e instanceof AiContextBudgetExceededException
        ) {
            return false;
        }

        return $e->httpStatus >= 500 || $e->httpStatus === 429;
    }

    private function toSafeException(\Throwable $e, string $providerKey): OcrException
    {
        if ($e instanceof OcrException) {
            return $e;
        }

        return new OcrException(
            message: $this->logRedactor->redactString("AI provider [{$providerKey}] failed: {$e->getMessage()}"),
            errorCode: 'ai_provider_error',
            httpStatus: 502,
            context: ['provider' => $providerKey],
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function isProviderAvailable(string $key, string $driver, array $config): bool
    {
        if (isset($this->customCreators[$key]) || isset($this->customCreators[$driver])) {
            return true;
        }

        return match ($driver) {
            'openai', 'anthropic', 'gemini' => is_string($config['api_key'] ?? null) && trim($config['api_key']) !== '',
            'openai_compatible', 'ollama' => is_string($config['base_url'] ?? null) && trim($config['base_url']) !== '',
            'laravel_ai_bridge' => is_callable($config['resolver'] ?? null),
            'fake' => true,
            default => false,
        };
    }

    private function resolveProviderKey(?string $providerKey): ?string
    {
        if ($providerKey !== null) {
            $trimmed = trim($providerKey);

            return $trimmed !== '' ? $trimmed : null;
        }

        return $this->defaultProviderKey();
    }

    private function resolveModelHint(string $providerKey): string
    {
        $config = $this->providerConfig($providerKey);
        if ($config !== null && is_string($config['model'] ?? null) && trim($config['model']) !== '') {
            return trim($config['model']);
        }

        $driver = $config !== null && is_string($config['driver'] ?? null) ? $config['driver'] : $providerKey;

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

    /**
     * @return array<string, mixed>|null
     */
    private function providerConfig(string $key): ?array
    {
        $providers = $this->configArray('ocr.ai.providers');
        $raw = $providers[$key] ?? null;

        return is_array($raw) ? $this->stringKeyedArray($raw) : null;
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

    private function configBool(string $key, bool $default): bool
    {
        if (Facade::getFacadeApplication() === null) {
            return $default;
        }

        try {
            $value = config($key, $default);
        } catch (\Throwable) {
            return $default;
        }

        return (bool) $value;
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

    /**
     * @return array<array-key, mixed>
     */
    private function configArray(string $key): array
    {
        if (Facade::getFacadeApplication() === null) {
            return [];
        }

        try {
            $value = config($key, []);
        } catch (\Throwable) {
            return [];
        }

        return is_array($value) ? $value : [];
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
