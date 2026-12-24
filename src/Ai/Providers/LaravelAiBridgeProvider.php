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
 * Bridge provider delegating to an application-supplied callable resolver without requiring
 * any third-party AI SDK package.
 *
 * @api
 */
final class LaravelAiBridgeProvider implements AiProvider
{
    /** @var (callable(AiRequest): AiResponse)|null */
    private readonly mixed $resolver;

    /** @var (callable(AiRequest): iterable<int, AiStreamChunk|string>)|null */
    private readonly mixed $streamResolver;

    private readonly string $providerKey;

    private readonly bool $visionSupported;

    private readonly bool $structuredOutputSupported;

    private readonly AiProviderLimits $providerLimits;

    private readonly PrivacyProfile $profile;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(#[\SensitiveParameter] array $config = [], string $providerKey = 'laravel_ai_bridge')
    {
        $this->providerKey = $providerKey;
        $this->resolver = is_callable($config['resolver'] ?? null) ? $config['resolver'] : null;
        $this->streamResolver = is_callable($config['stream_resolver'] ?? null) ? $config['stream_resolver'] : null;
        $this->visionSupported = array_key_exists('supports_vision', $config) ? (bool) $config['supports_vision'] : false;
        $this->structuredOutputSupported = array_key_exists('supports_structured_output', $config) ? (bool) $config['supports_structured_output'] : true;

        $localityRaw = is_string($config['data_locality'] ?? null) && $config['data_locality'] !== ''
            ? $config['data_locality']
            : DataLocality::External->value;
        $locality = DataLocality::from($localityRaw);

        $requiresConsent = array_key_exists('requires_consent', $config)
            ? (bool) $config['requires_consent']
            : $locality->defaultRequiresConsent();

        $this->profile = new PrivacyProfile(
            providerName: is_string($config['provider_name'] ?? null) && $config['provider_name'] !== ''
                ? $config['provider_name']
                : 'Laravel AI Bridge',
            locality: $locality,
            requiresConsent: $requiresConsent,
            endpointRegion: is_string($config['endpoint_region'] ?? null) && $config['endpoint_region'] !== ''
                ? $config['endpoint_region']
                : null,
            privacyPolicyUrl: is_string($config['privacy_policy_url'] ?? null) && $config['privacy_policy_url'] !== ''
                ? $config['privacy_policy_url']
                : null,
            pricingHint: is_string($config['pricing_hint'] ?? null) && $config['pricing_hint'] !== ''
                ? $config['pricing_hint']
                : null,
        );

        $maxContext = is_int($config['max_context_tokens'] ?? null) ? max(1, $config['max_context_tokens']) : 128000;
        $maxOutput = is_int($config['max_output_tokens'] ?? null) ? max(1, $config['max_output_tokens']) : 4096;
        $maxImages = is_int($config['max_images_per_request'] ?? null)
            ? max(0, $config['max_images_per_request'])
            : ($this->visionSupported ? 4 : 0);

        $this->providerLimits = new AiProviderLimits(
            maxContextTokens: $maxContext,
            maxOutputTokens: $maxOutput,
            maxImagesPerRequest: $maxImages,
            maxImageBytes: is_int($config['max_image_bytes'] ?? null) ? $config['max_image_bytes'] : null,
        );
    }

    public function name(): string
    {
        return $this->providerKey;
    }

    public function complete(AiRequest $request): AiResponse
    {
        if (! is_callable($this->resolver)) {
            throw new OcrException(
                message: "AI bridge provider [{$this->providerKey}] has no configured resolver callable.",
                errorCode: 'ai_provider_misconfigured',
                httpStatus: 500,
                context: ['provider' => $this->providerKey],
            );
        }

        $result = ($this->resolver)($request);

        if (! $result instanceof AiResponse) {
            throw new OcrException(
                message: "AI bridge provider [{$this->providerKey}] resolver must return an AiResponse instance.",
                errorCode: 'ai_provider_invalid_response',
                httpStatus: 500,
                context: ['provider' => $this->providerKey],
            );
        }

        return new AiResponse(
            content: $result->content,
            structuredData: $result->structuredData,
            provider: $result->provider !== '' ? $result->provider : $this->providerKey,
            model: $result->model !== '' ? $result->model : 'bridge',
            inputTokens: $result->inputTokens,
            outputTokens: $result->outputTokens,
            finishReason: $result->finishReason,
            metadata: $result->metadata,
        );
    }

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    public function stream(AiRequest $request): \Generator
    {
        if (is_callable($this->streamResolver)) {
            $iterable = ($this->streamResolver)($request);

            return $this->iterateCustomStream($iterable);
        }

        $response = $this->complete($request);

        return $this->iterateBufferedResponse($response);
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
     * @param  iterable<int, AiStreamChunk|string>  $iterable
     * @return \Generator<int, AiStreamChunk>
     */
    private function iterateCustomStream(iterable $iterable): \Generator
    {
        $accumulated = '';
        $sawFinal = false;

        foreach ($iterable as $item) {
            if ($item instanceof AiStreamChunk) {
                if ($item->event === 'delta') {
                    $accumulated .= $item->text;
                }
                if ($item->isFinal) {
                    $sawFinal = true;
                }

                yield $item;

                continue;
            }

            if ($item !== '') {
                $accumulated .= $item;

                yield new AiStreamChunk(
                    event: 'delta',
                    text: $item,
                    data: ['text' => $item],
                    isFinal: false,
                );
            }
        }

        if (! $sawFinal) {
            yield new AiStreamChunk(
                event: 'done',
                text: '',
                data: [
                    'content' => $accumulated,
                    'structured_data' => null,
                    'input_tokens' => null,
                    'output_tokens' => null,
                ],
                isFinal: true,
            );
        }
    }

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    private function iterateBufferedResponse(AiResponse $response): \Generator
    {
        if ($response->content !== '') {
            yield new AiStreamChunk(
                event: 'delta',
                text: $response->content,
                data: ['text' => $response->content],
                isFinal: false,
            );
        }

        yield new AiStreamChunk(
            event: 'done',
            text: '',
            data: [
                'content' => $response->content,
                'structured_data' => $response->structuredData,
                'input_tokens' => $response->inputTokens,
                'output_tokens' => $response->outputTokens,
                'finish_reason' => $response->finishReason,
            ],
            isFinal: true,
        );
    }
}
