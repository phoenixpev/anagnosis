<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai;

use Phoenixpev\Anagnosis\Ai\Privacy\AiConsentValidator;
use Phoenixpev\Anagnosis\Ai\Privacy\SensitivePayloadStripper;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Exceptions\AiConsentRequiredException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * Executes an `AiRequest` side-by-side across multiple configured providers safely.
 *
 * For EVERY requested provider independently, enforces:
 * - `ocr.ai.allowed_providers` allowlist (locked to `ocr.ai.default` when null),
 * - explicit per-provider consent verification (`AiConsentValidator`, HTTP 428),
 * - sensitive field / redaction zone stripping (`SensitivePayloadStripper`),
 * - zero silent fallback across locality boundaries.
 *
 * @api
 */
final class MultiProviderComparator
{
    private readonly LogRedactor $logRedactor;

    public function __construct(
        private readonly OcrAiManager $aiManager,
        private readonly AiConsentValidator $consentValidator = new AiConsentValidator,
        private readonly SensitivePayloadStripper $payloadStripper = new SensitivePayloadStripper,
        ?LogRedactor $logRedactor = null,
    ) {
        $this->logRedactor = $logRedactor ?? new LogRedactor;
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
    ): array {
        $normalizedKeys = $this->normalizeProviderKeys($providerKeys);
        $allowedProviders = $this->resolveAllowedProviders($allowedProvidersOverride);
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
    ): array {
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
            $provider = $this->aiManager->provider($providerKey);
        } catch (OcrException $e) {
            return $this->errorRow(
                provider: $providerKey,
                locality: null,
                error: $this->logRedactor->redactString($e->getMessage()),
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
            $this->consentValidator->validate($providerKey, $profile, $consentMeta);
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

        $startedAt = hrtime(true);

        try {
            $response = $provider->complete($stripped['request']);
            $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000.0, 2);

            return [
                'provider' => $providerKey,
                'locality' => $locality,
                'content' => $response->content,
                'input_tokens' => $response->inputTokens ?? $stripped['request']->estimateInputTokens(),
                'output_tokens' => $response->outputTokens ?? (int) ceil(strlen($response->content) / 4),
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

            return $this->errorRow(
                provider: $providerKey,
                locality: $locality,
                error: $this->logRedactor->redactString("AI provider [{$providerKey}] failed: {$e->getMessage()}"),
                errorCode: 'ai_provider_error',
                httpStatus: 502,
                status: 'error',
                latencyMs: $latencyMs,
                strippedSensitiveFields: $stripped['stripped_keys'],
            );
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
        if (function_exists('app') && app()->bound('config')) {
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
}
