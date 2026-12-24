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

/**
 * Deterministic zero-network sandbox provider simulating an external consent-requiring AI.
 *
 * Used by `/demo` and automated tests to exercise the full consent modal, HTTP 428 gate,
 * sensitive payload stripping, and SSE delta streaming with zero outbound HTTP calls.
 *
 * @api
 */
final class FakeAiProvider implements AiProvider
{
    public const string MODEL = 'mock-v1';

    private readonly string $providerKey;

    private readonly int $chunkSize;

    private readonly PrivacyProfile $profile;

    private readonly AiProviderLimits $providerLimits;

    private readonly bool $visionSupported;

    private readonly bool $structuredOutputSupported;

    /** @var list<AiResponse|string|\Closure(AiRequest): (AiResponse|string)> */
    private array $scriptedReplies = [];

    /** @var list<AiRequest> */
    private array $recordedRequests = [];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [], string $providerKey = 'fake')
    {
        $this->providerKey = $providerKey;
        $this->chunkSize = max(1, is_int($config['chunk_size'] ?? null) ? $config['chunk_size'] : 24);
        $this->visionSupported = array_key_exists('supports_vision', $config) ? (bool) $config['supports_vision'] : true;
        $this->structuredOutputSupported = array_key_exists('supports_structured_output', $config) ? (bool) $config['supports_structured_output'] : true;

        $localityRaw = is_string($config['data_locality'] ?? null) && $config['data_locality'] !== ''
            ? $config['data_locality']
            : DataLocality::External->value;
        $locality = DataLocality::from($localityRaw);

        $requiresConsent = array_key_exists('requires_consent', $config)
            ? (bool) $config['requires_consent']
            : true;

        $this->profile = new PrivacyProfile(
            providerName: is_string($config['provider_name'] ?? null) && $config['provider_name'] !== ''
                ? $config['provider_name']
                : 'Mock External AI (Sandbox)',
            locality: $locality,
            requiresConsent: $requiresConsent,
            endpointRegion: is_string($config['endpoint_region'] ?? null) && $config['endpoint_region'] !== ''
                ? $config['endpoint_region']
                : 'Local Mock Sandbox',
            privacyPolicyUrl: is_string($config['privacy_policy_url'] ?? null) && $config['privacy_policy_url'] !== ''
                ? $config['privacy_policy_url']
                : null,
            pricingHint: is_string($config['pricing_hint'] ?? null) && $config['pricing_hint'] !== ''
                ? $config['pricing_hint']
                : '$0.00 (Mock Sandbox)',
        );

        $this->providerLimits = new AiProviderLimits(
            maxContextTokens: max(1, is_int($config['max_context_tokens'] ?? null) ? $config['max_context_tokens'] : 128000),
            maxOutputTokens: max(1, is_int($config['max_output_tokens'] ?? null) ? $config['max_output_tokens'] : 4096),
            maxImagesPerRequest: max(0, is_int($config['max_images_per_request'] ?? null) ? $config['max_images_per_request'] : 4),
            maxImageBytes: is_int($config['max_image_bytes'] ?? null) ? $config['max_image_bytes'] : 5 * 1024 * 1024,
            inputCostPerMillionUsd: 0.0,
            outputCostPerMillionUsd: 0.0,
        );

        if (isset($config['replies']) && is_array($config['replies'])) {
            foreach ($config['replies'] as $reply) {
                if ($reply instanceof AiResponse || is_string($reply) || $reply instanceof \Closure) {
                    $this->scriptedReplies[] = $reply;
                }
            }
        }
    }

    public function name(): string
    {
        return $this->providerKey;
    }

    /**
     * Queue a deterministic reply for the next call.
     *
     * @param  AiResponse|string|\Closure(AiRequest): (AiResponse|string)  $reply
     */
    public function script(AiResponse|string|\Closure $reply): self
    {
        $this->scriptedReplies[] = $reply;

        return $this;
    }

    /**
     * Clear queued replies and recorded requests.
     */
    public function reset(): void
    {
        $this->scriptedReplies = [];
        $this->recordedRequests = [];
    }

    /**
     * @return list<AiRequest>
     */
    public function recordedRequests(): array
    {
        return $this->recordedRequests;
    }

    public function complete(AiRequest $request): AiResponse
    {
        $this->recordedRequests[] = $request;

        if ($this->scriptedReplies !== []) {
            $next = array_shift($this->scriptedReplies);
            $resolved = $next instanceof \Closure ? $next($request) : $next;

            if ($resolved instanceof AiResponse) {
                return new AiResponse(
                    content: $resolved->content,
                    structuredData: $resolved->structuredData,
                    provider: $resolved->provider !== '' ? $resolved->provider : $this->providerKey,
                    model: $resolved->model !== '' ? $resolved->model : self::MODEL,
                    inputTokens: $resolved->inputTokens ?? $request->estimateInputTokens(),
                    outputTokens: $resolved->outputTokens ?? $this->estimateTokens($resolved->content),
                    finishReason: $resolved->finishReason ?? 'stop',
                    metadata: $resolved->metadata,
                );
            }

            return new AiResponse(
                content: $resolved,
                structuredData: null,
                provider: $this->providerKey,
                model: self::MODEL,
                inputTokens: $request->estimateInputTokens(),
                outputTokens: $this->estimateTokens($resolved),
                finishReason: 'stop',
            );
        }

        return $this->buildDeterministicResponse($request);
    }

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    public function stream(AiRequest $request): \Generator
    {
        $response = $this->complete($request);

        return $this->emitChunks($response);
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
     * @return \Generator<int, AiStreamChunk>
     */
    private function emitChunks(AiResponse $response): \Generator
    {
        $length = mb_strlen($response->content, 'UTF-8');

        for ($offset = 0; $offset < $length; $offset += $this->chunkSize) {
            $slice = mb_substr($response->content, $offset, $this->chunkSize, 'UTF-8');
            if ($slice !== '') {
                yield new AiStreamChunk(
                    event: 'delta',
                    text: $slice,
                    data: ['text' => $slice],
                    isFinal: false,
                );
            }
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

    private function buildDeterministicResponse(AiRequest $request): AiResponse
    {
        $sourceText = trim($request->documentText ?? '');
        $structuredData = null;

        switch ($request->actionKey) {
            case 'clean_typos':
                $content = $this->cleanSampleTypos($sourceText !== '' ? $sourceText : $request->prompt);
                break;

            case 'summarize':
                $content = $this->summarizeText($sourceText !== '' ? $sourceText : $request->prompt);
                break;

            case 'translate':
                $content = "[Mock Translation]\n".($sourceText !== '' ? $sourceText : $request->prompt);
                break;

            case 'extract_structured':
                $structuredData = $this->extractKeyValues($sourceText, $request->responseSchema);
                $content = json_encode($structuredData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                break;

            default:
                $charCount = mb_strlen($sourceText, 'UTF-8');
                $imageCount = count($request->imagePaths);
                $content = sprintf(
                    '[Mock AI Sandbox] Processed prompt (%d chars) with %d chars of document text and %d image(s).',
                    mb_strlen($request->prompt, 'UTF-8'),
                    $charCount,
                    $imageCount,
                );
                break;
        }

        return new AiResponse(
            content: $content,
            structuredData: $structuredData,
            provider: $this->providerKey,
            model: self::MODEL,
            inputTokens: $request->estimateInputTokens(),
            outputTokens: $this->estimateTokens($content),
            finishReason: 'stop',
            metadata: [
                'mock' => true,
                'stripped_sensitive_count' => count($request->strippedSensitiveFields),
            ],
        );
    }

    private function cleanSampleTypos(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $lines = preg_split('/\R/', $text) ?: [];
        $cleaned = [];

        foreach ($lines as $line) {
            $normalized = (string) preg_replace('/[ \t]{2,}/', ' ', trim($line));
            $normalized = (string) preg_replace('/\bO(\d)/', '0$1', $normalized);
            $normalized = (string) preg_replace('/(\d)O\b/', '${1}0', $normalized);
            $cleaned[] = $normalized;
        }

        return implode("\n", $cleaned);
    }

    private function summarizeText(string $text): string
    {
        if ($text === '') {
            return '- No document text was provided.';
        }

        $lines = preg_split('/\R/', $text) ?: [];
        $bullets = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $bullets[] = '- '.mb_substr($trimmed, 0, 120, 'UTF-8');
            if (count($bullets) >= 3) {
                break;
            }
        }

        return $bullets !== [] ? implode("\n", $bullets) : '- No readable content found.';
    }

    /**
     * @param  array<string, mixed>|null  $schema
     * @return array<string, mixed>
     */
    private function extractKeyValues(string $text, ?array $schema): array
    {
        $extracted = [];
        $lines = preg_split('/\R/', $text) ?: [];

        foreach ($lines as $line) {
            $colonPos = strpos($line, ':');
            if ($colonPos === false) {
                continue;
            }

            $rawKey = trim(substr($line, 0, $colonPos));
            $rawValue = trim(substr($line, $colonPos + 1));
            $normalizedKey = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $rawKey));
            $normalizedKey = trim($normalizedKey, '_');

            if ($normalizedKey !== '' && $rawValue !== '') {
                $extracted[$normalizedKey] = $rawValue;
            }
        }

        if ($schema !== null && isset($schema['properties']) && is_array($schema['properties'])) {
            $filtered = [];
            foreach ($schema['properties'] as $property => $definition) {
                if (is_string($property)) {
                    $filtered[$property] = $extracted[$property] ?? null;
                }
            }

            return $filtered;
        }

        return $extracted;
    }

    private function estimateTokens(string $text): int
    {
        return (int) ceil(strlen($text) / 4);
    }
}
