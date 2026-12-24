<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Providers;

use Illuminate\Http\Client\Response;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\AiResponse;
use Phoenixpev\Anagnosis\Data\AiStreamChunk;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

/**
 * Google Gemini REST API provider (`generateContent` / `streamGenerateContent?alt=sse` + vision).
 *
 * Authenticates via the `x-goog-api-key` header so credentials never appear in URLs.
 *
 * @api
 */
final class GeminiProvider extends AbstractHttpAiProvider
{
    public const string DEFAULT_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

    public const string DEFAULT_MODEL = 'gemini-2.5-flash';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(#[\SensitiveParameter] array $config = [], string $providerKey = 'gemini')
    {
        parent::__construct(
            config: $config,
            providerKey: $providerKey,
            defaultName: 'Google Gemini',
            defaultBaseUrl: self::DEFAULT_BASE_URL,
            defaultModel: self::DEFAULT_MODEL,
            defaultLocality: DataLocality::External,
            defaultRegion: 'Global',
            defaultVision: true,
            defaultStructuredOutput: true,
        );
    }

    public function complete(AiRequest $request): AiResponse
    {
        $url = $this->endpointUrl(stream: false);
        $headers = ['x-goog-api-key' => $this->requireApiKey()];
        $payload = $this->buildPayload($request);

        try {
            $response = $this->httpClient($headers)->post($url, $payload);
        } catch (OcrException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->handleTransportException($e);
        }

        $this->assertSuccessfulResponse($response);

        $data = $this->decodeJsonObject($response->body());
        [$content, $finishReason] = $this->extractCandidateText($data);
        [$inputTokens, $outputTokens] = $this->extractUsage($data);

        $structuredData = $request->responseSchema !== null
            ? $this->tryExtractStructuredJson($content)
            : null;

        return new AiResponse(
            content: $content,
            structuredData: $structuredData,
            provider: $this->providerKey,
            model: is_string($data['modelVersion'] ?? null) ? $data['modelVersion'] : $this->model,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            finishReason: $finishReason,
        );
    }

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    public function stream(AiRequest $request): \Generator
    {
        $url = $this->endpointUrl(stream: true);
        $headers = ['x-goog-api-key' => $this->requireApiKey()];
        $payload = $this->buildPayload($request);

        try {
            $response = $this->httpClient($headers, enableRetry: false)
                ->withOptions(['stream' => true])
                ->post($url, $payload);
        } catch (OcrException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->handleTransportException($e);
        }

        $this->assertSuccessfulResponse($response);

        return $this->consumeStream($response, $request);
    }

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    private function consumeStream(Response $response, AiRequest $request): \Generator
    {
        $accumulated = '';
        $inputTokens = null;
        $outputTokens = null;
        $finishReason = null;

        foreach ($this->iterSseEvents($response) as $event) {
            $rawData = trim($event['data']);
            if ($rawData === '' || $rawData === '[DONE]') {
                if ($rawData === '[DONE]') {
                    break;
                }

                continue;
            }

            $decoded = $this->decodeJsonObject($rawData);

            if (isset($decoded['error'])) {
                $errorMessage = is_array($decoded['error']) && is_string($decoded['error']['message'] ?? null)
                    ? $decoded['error']['message']
                    : 'Upstream streaming error.';

                throw new OcrException(
                    message: $this->sanitizeErrorMessage($errorMessage),
                    errorCode: 'ai_provider_stream_error',
                    httpStatus: 502,
                    context: ['provider' => $this->providerKey],
                );
            }

            [$deltaText, $chunkFinish] = $this->extractCandidateText($decoded);
            if ($chunkFinish !== null) {
                $finishReason = $chunkFinish;
            }

            [$chunkIn, $chunkOut] = $this->extractUsage($decoded);
            if ($chunkIn !== null) {
                $inputTokens = $chunkIn;
            }
            if ($chunkOut !== null) {
                $outputTokens = $chunkOut;
            }

            if ($deltaText !== '') {
                $accumulated .= $deltaText;

                yield new AiStreamChunk(
                    event: 'delta',
                    text: $deltaText,
                    data: ['text' => $deltaText],
                    isFinal: false,
                );
            }
        }

        $structuredData = $request->responseSchema !== null
            ? $this->tryExtractStructuredJson($accumulated)
            : null;

        yield new AiStreamChunk(
            event: 'done',
            text: '',
            data: [
                'content' => $accumulated,
                'structured_data' => $structuredData,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'finish_reason' => $finishReason,
            ],
            isFinal: true,
        );
    }

    private function endpointUrl(bool $stream): string
    {
        $modelSegment = str_starts_with($this->model, 'models/')
            ? substr($this->model, 7)
            : $this->model;

        $action = $stream ? 'streamGenerateContent?alt=sse' : 'generateContent';

        return $this->requireBaseUrl().'/models/'.rawurlencode($modelSegment).':'.$action;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(AiRequest $request): array
    {
        $parts = [
            ['text' => $this->buildUserText($request)],
        ];

        foreach ($this->encodeImages($request->imagePaths) as $image) {
            $parts[] = [
                'inlineData' => [
                    'mimeType' => $image['mime'],
                    'data' => $image['data'],
                ],
            ];
        }

        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => $parts,
                ],
            ],
        ];

        if ($request->systemPrompt !== null && trim($request->systemPrompt) !== '') {
            $payload['systemInstruction'] = [
                'parts' => [
                    ['text' => $request->systemPrompt],
                ],
            ];
        }

        $generationConfig = [];

        if ($request->temperature !== null) {
            $generationConfig['temperature'] = $request->temperature;
        }

        if ($request->maxOutputTokens !== null) {
            $generationConfig['maxOutputTokens'] = $request->maxOutputTokens;
        }

        if ($request->responseSchema !== null && $this->supportsStructuredOutput()) {
            $generationConfig['responseMimeType'] = 'application/json';
            $generationConfig['responseSchema'] = $request->responseSchema;
        }

        if ($generationConfig !== []) {
            $payload['generationConfig'] = $generationConfig;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{string, ?string}
     */
    private function extractCandidateText(array $data): array
    {
        $candidates = $data['candidates'] ?? null;
        if (! is_array($candidates) || ! isset($candidates[0]) || ! is_array($candidates[0])) {
            return ['', null];
        }

        $candidate = $this->stringKeyedArray($candidates[0]);
        $finishReason = is_string($candidate['finishReason'] ?? null) ? $candidate['finishReason'] : null;

        $content = isset($candidate['content']) && is_array($candidate['content'])
            ? $this->stringKeyedArray($candidate['content'])
            : [];

        $parts = $content['parts'] ?? null;
        if (! is_array($parts)) {
            return ['', $finishReason];
        }

        $texts = [];
        foreach ($parts as $part) {
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $texts[] = $part['text'];
            }
        }

        return [implode('', $texts), $finishReason];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{?int, ?int}
     */
    private function extractUsage(array $data): array
    {
        $usage = isset($data['usageMetadata']) && is_array($data['usageMetadata'])
            ? $this->stringKeyedArray($data['usageMetadata'])
            : [];

        $input = is_int($usage['promptTokenCount'] ?? null) ? $usage['promptTokenCount'] : null;
        $output = is_int($usage['candidatesTokenCount'] ?? null) ? $usage['candidatesTokenCount'] : null;

        return [$input, $output];
    }
}
