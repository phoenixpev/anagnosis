<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Providers;

use Phoenixpev\Anagnosis\Contracts\AiProvider;
use Phoenixpev\Anagnosis\Data\AiProviderLimits;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\AiResponse;
use Phoenixpev\Anagnosis\Data\AiStreamChunk;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

/**
 * Server-side metadata shim for the browser on-device Prompt API provider.
 *
 * Chrome/Edge Prompt API executes strictly inside the user's browser and never
 * performs outbound server calls; `complete()` and `stream()` always reject with
 * HTTP 422 (`browser_provider_client_only`).
 *
 * @api
 */
final class BrowserPromptApiProvider implements AiProvider
{
    private const string UNAVAILABLE_REASON = 'The browser Prompt API provider executes strictly on-device in supported browsers and cannot run server-side.';

    private readonly string $providerKey;

    private readonly PrivacyProfile $profile;

    private readonly AiProviderLimits $providerLimits;

    private readonly bool $visionSupported;

    private readonly bool $structuredOutputSupported;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [], string $providerKey = 'browser')
    {
        $this->providerKey = $providerKey;
        $this->visionSupported = array_key_exists('supports_vision', $config)
            ? (bool) $config['supports_vision']
            : false;
        $this->structuredOutputSupported = array_key_exists('supports_structured_output', $config)
            ? (bool) $config['supports_structured_output']
            : false;

        $providerName = is_string($config['provider_name'] ?? null) && trim($config['provider_name']) !== ''
            ? trim($config['provider_name'])
            : 'Browser On-Device AI';
        $privacyPolicyUrl = is_string($config['privacy_policy_url'] ?? null) && trim($config['privacy_policy_url']) !== ''
            ? trim($config['privacy_policy_url'])
            : null;
        $pricingHint = is_string($config['pricing_hint'] ?? null) && trim($config['pricing_hint']) !== ''
            ? trim($config['pricing_hint'])
            : '$0.00 (On-Device)';

        // Always enforce Browser locality and no consent requirement regardless of config overrides.
        $this->profile = new PrivacyProfile(
            providerName: $providerName,
            locality: DataLocality::Browser,
            requiresConsent: false,
            endpointRegion: 'Browser (On-Device)',
            privacyPolicyUrl: $privacyPolicyUrl,
            pricingHint: $pricingHint,
        );

        $this->providerLimits = new AiProviderLimits(
            maxContextTokens: max(1, is_int($config['max_context_tokens'] ?? null) ? $config['max_context_tokens'] : 4096),
            maxOutputTokens: max(1, is_int($config['max_output_tokens'] ?? null) ? $config['max_output_tokens'] : 1024),
            maxImagesPerRequest: 0,
            maxImageBytes: null,
            inputCostPerMillionUsd: 0.0,
            outputCostPerMillionUsd: 0.0,
        );
    }

    public function name(): string
    {
        return $this->providerKey;
    }

    public function complete(AiRequest $request): AiResponse
    {
        throw $this->clientOnlyException();
    }

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    public function stream(AiRequest $request): \Generator
    {
        throw $this->clientOnlyException();
    }

    public function supportsVision(): bool
    {
        return $this->visionSupported;
    }

    public function supportsStructuredOutput(): bool
    {
        return $this->structuredOutputSupported;
    }

    public function limits(): AiProviderLimits
    {
        return $this->providerLimits;
    }

    public function privacyProfile(): PrivacyProfile
    {
        return $this->profile;
    }

    /**
     * Return server-side capability metadata describing client-only execution.
     *
     * @return array{
     *     provider: string,
     *     execution_mode: 'client_only',
     *     server_executable: false,
     *     browser_api: 'prompt_api',
     *     locality: string,
     *     requires_consent: false,
     *     supports_vision: bool,
     *     supports_structured_output: bool,
     *     limits: array{
     *         max_context_tokens: int,
     *         max_output_tokens: int,
     *         max_images_per_request: int,
     *         max_image_bytes: ?int,
     *         input_cost_per_million_usd: ?float,
     *         output_cost_per_million_usd: ?float
     *     },
     *     unavailable_reason: string
     * }
     */
    public function capabilities(): array
    {
        return [
            'provider' => $this->providerKey,
            'execution_mode' => 'client_only',
            'server_executable' => false,
            'browser_api' => 'prompt_api',
            'locality' => DataLocality::Browser->value,
            'requires_consent' => false,
            'supports_vision' => $this->visionSupported,
            'supports_structured_output' => $this->structuredOutputSupported,
            'limits' => $this->providerLimits->toArray(),
            'unavailable_reason' => self::UNAVAILABLE_REASON,
        ];
    }

    private function clientOnlyException(): OcrException
    {
        return new OcrException(
            message: self::UNAVAILABLE_REASON,
            errorCode: 'browser_provider_client_only',
            httpStatus: 422,
            context: [
                'provider' => $this->providerKey,
                'locality' => DataLocality::Browser->value,
                'execution_mode' => 'client_only',
            ],
        );
    }
}
