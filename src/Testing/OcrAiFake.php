<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Testing;

use Closure;
use Illuminate\Support\Facades\Facade;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Contracts\AiProvider;
use Phoenixpev\Anagnosis\Data\AiProviderLimits;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\AiResponse;
use Phoenixpev\Anagnosis\Data\AiStreamChunk;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use PHPUnit\Framework\Assert;

/**
 * Deterministic AI provider fake with consent and egress assertion helpers.
 *
 * @api
 */
final class OcrAiFake implements AiProvider
{
    /** @var list<array{provider: string, request: AiRequest, response: AiResponse}> */
    private array $recorded = [];

    /** @var list<string> */
    private array $verifiedConsentProviders = [];

    private ?AiResponse $defaultResponse = null;

    /** @var (Closure(AiRequest): AiResponse)|null */
    private ?Closure $callback = null;

    private readonly PrivacyProfile $profile;

    /**
     * @param  AiResponse|string|Closure(AiRequest): AiResponse|null  $responses
     */
    public function __construct(
        AiResponse|string|Closure|null $responses = null,
        private readonly string $providerName = 'fake',
        ?PrivacyProfile $profile = null,
    ) {
        if ($responses instanceof AiResponse) {
            $this->defaultResponse = $responses;
        } elseif (is_string($responses)) {
            $this->defaultResponse = new AiResponse(
                content: $responses,
                provider: $providerName,
                model: 'fake-v1',
            );
        } elseif ($responses instanceof Closure) {
            $this->callback = $responses;
        }

        $this->profile = $profile ?? new PrivacyProfile(
            providerName: 'Mock External AI (Sandbox)',
            locality: DataLocality::External,
            requiresConsent: true,
            endpointRegion: 'Local Test Sandbox',
        );
    }

    /**
     * Instantiate and register this fake on the active OcrAiManager.
     *
     * @param  AiResponse|string|Closure(AiRequest): AiResponse|null  $responses
     */
    public static function fake(
        AiResponse|string|Closure|null $responses = null,
        string $providerKey = 'fake',
        ?PrivacyProfile $profile = null,
        ?OcrAiManager $manager = null,
    ): self {
        $fake = new self($responses, $providerKey, $profile);

        if ($manager !== null) {
            $manager->extend($providerKey, static fn (): AiProvider => $fake);

            return $fake;
        }

        $app = Facade::getFacadeApplication();
        if ($app !== null && $app->bound(OcrAiManager::class)) {
            $resolved = $app->make(OcrAiManager::class);
            if ($resolved instanceof OcrAiManager) {
                $resolved->extend($providerKey, static fn (): AiProvider => $fake);
            }
        }

        return $fake;
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function privacyProfile(): PrivacyProfile
    {
        return $this->profile;
    }

    public function supportsVision(): bool
    {
        return true;
    }

    public function supportsStructuredOutput(): bool
    {
        return true;
    }

    public function limits(): AiProviderLimits
    {
        return new AiProviderLimits(
            maxContextTokens: 128000,
            maxOutputTokens: 8192,
        );
    }

    public function complete(AiRequest $request): AiResponse
    {
        $response = $this->resolveResponse($request);

        $this->recorded[] = [
            'provider' => $this->providerName,
            'request' => $request,
            'response' => $response,
        ];

        return $response;
    }

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    public function stream(AiRequest $request): \Generator
    {
        $response = $this->complete($request);

        yield new AiStreamChunk(
            event: 'delta',
            text: $response->content,
            data: ['text' => $response->content],
            isFinal: false,
        );

        yield new AiStreamChunk(
            event: 'done',
            data: [
                'content' => $response->content,
                'structured_data' => $response->structuredData,
                'input_tokens' => $response->inputTokens ?? $request->estimateInputTokens(),
                'output_tokens' => $response->outputTokens ?? (int) ceil(strlen($response->content) / 4),
            ],
            isFinal: true,
        );
    }

    public function recordConsentVerified(string $providerKey): self
    {
        $this->verifiedConsentProviders[] = $providerKey;

        return $this;
    }

    /**
     * @return list<array{provider: string, request: AiRequest, response: AiResponse}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    public function assertNothingSent(): self
    {
        Assert::assertEmpty($this->recorded, 'Expected zero AI requests, but '.count($this->recorded).' were sent.');

        return $this;
    }

    /**
     * @param  (Closure(AiRequest): bool)|null  $callback
     */
    public function assertSentTo(string $providerKey, ?Closure $callback = null): self
    {
        $matches = array_filter(
            $this->recorded,
            static fn (array $entry): bool => $entry['provider'] === $providerKey
                && ($callback === null || $callback($entry['request'])),
        );

        Assert::assertNotEmpty($matches, "Expected an AI request sent to [{$providerKey}], but none matched.");

        return $this;
    }

    public function assertConsentVerifiedFor(string $providerKey): self
    {
        Assert::assertContains(
            $providerKey,
            $this->verifiedConsentProviders,
            "Expected consent verification to be recorded for AI provider [{$providerKey}].",
        );

        return $this;
    }

    private function resolveResponse(AiRequest $request): AiResponse
    {
        if ($this->callback !== null) {
            return ($this->callback)($request);
        }

        return $this->defaultResponse ?? new AiResponse(
            content: 'Fake AI response.',
            provider: $this->providerName,
            model: 'fake-v1',
            inputTokens: $request->estimateInputTokens(),
            outputTokens: 5,
        );
    }
}
