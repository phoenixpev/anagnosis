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
 * OpenAI Chat Completions compatible AI provider (JSON + SSE streaming + vision).
 *
 * @api
 */
class OpenAiProvider extends AbstractHttpAiProvider
{
    public const string DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    public const string DEFAULT_MODEL = 'gpt-4.1-mini';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        #[\SensitiveParameter] array $config = [],
        string $providerKey = 'openai',
        string $defaultName = 'OpenAI',
        string $defaultBaseUrl = self::DEFAULT_BASE_URL,
        string $defaultModel = self::DEFAULT_MODEL,
        DataLocality $defaultLocality = DataLocality::External,
        ?string $defaultRegion = 'US / Global',
        bool $defaultVision = true,
        bool $defaultStructuredOutput = true,
        private readonly bool $apiKeyRequired = true,
    ) {
        parent::__construct(
            config: $config,
            providerKey: $providerKey,
            defaultName: $defaultName,
            defaultBaseUrl: $defaultBaseUrl,
            defaultModel: $defaultModel,
            defaultLocality: $defaultLocality,
            defaultRegion: $defaultRegion,
            defaultVision: $defaultVision,
            defaultStructuredOutput: $defaultStructuredOutput,
        );
    }

    public function complete(AiRequest $request): AiResponse
    {
        $url = $this->endpointUrl();
        $headers = $this->requestHeaders();
        $payload = $this->buildPayload($request, stream: false);

        try {
            $response = $this->httpClient($headers)->post($url, $payload);
        } catch (OcrException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->handleTransportException($e);
        }

        $this->assertSuccessfulResponse($response);

        $data = $this->decodeJsonObject($response->body());
        $choices = $data['choices'] ?? null;
        $firstChoice = is_array($choices) && isset($choices[0]) && is_array($choices[0])
            ? $this->stringKeyedArray($choices[0])
            : [];

        $message = isset($firstChoice['message']) && is_array($firstChoice['message'])
            ? $this->stringKeyedArray($firstChoice['message'])
            : [];

        $content = $this->extractMessageContent($message['content'] ?? '');
        $usage = isset($data['usage']) && is_array($data['usage'])
            ? $this->stringKeyedArray($data['usage'])
            : [];

        $structuredData = $request->responseSchema !== null
            ? $this->tryExtractStructuredJson($content)
            : null;

        return new AiResponse(
            content: $content,
            structuredData: $structuredData,
            provider: $this->providerKey,
            model: is_string($data['model'] ?? null) ? $data['model'] : $this->model,
            inputTokens: is_int($usage['prompt_tokens'] ?? null) ? $usage['prompt_tokens'] : null,
            outputTokens: is_int($usage['completion_tokens'] ?? null) ? $usage['completion_tokens'] : null,
            finishReason: is_string($firstChoice['finish_reason'] ?? null) ? $firstChoice['finish_reason'] : null,
        );
    }

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    public function stream(AiRequest $request): \Generator
    {
        $url = $this->endpointUrl();
        $headers = $this->requestHeaders();
        $payload = $this->buildPayload($request, stream: true);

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

            if (isset($decoded['usage']) && is_array($decoded['usage'])) {
                $usage = $this->stringKeyedArray($decoded['usage']);
                if (is_int($usage['prompt_tokens'] ?? null)) {
                    $inputTokens = $usage['prompt_tokens'];
                }
                if (is_int($usage['completion_tokens'] ?? null)) {
                    $outputTokens = $usage['completion_tokens'];
                }
            }

            $choices = $decoded['choices'] ?? null;
            if (! is_array($choices) || ! isset($choices[0]) || ! is_array($choices[0])) {
                continue;
            }

            $choice = $this->stringKeyedArray($choices[0]);
            if (is_string($choice['finish_reason'] ?? null)) {
                $finishReason = $choice['finish_reason'];
            }

            $delta = isset($choice['delta']) && is_array($choice['delta'])
                ? $this->stringKeyedArray($choice['delta'])
                : [];

            $textDelta = is_string($delta['content'] ?? null) ? $delta['content'] : '';
            if ($textDelta !== '') {
                $accumulated .= $textDelta;

                yield new AiStreamChunk(
                    event: 'delta',
                    text: $textDelta,
                    data: ['text' => $textDelta],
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

    protected function endpointUrl(): string
    {
        return $this->requireBaseUrl().'/chat/completions';
    }

    /**
     * @return array<string, string>
     */
    protected function requestHeaders(): array
    {
        if ($this->apiKeyRequired) {
            $key = $this->requireApiKey();

            return ['Authorization' => 'Bearer '.$key];
        }

        if ($this->apiKey !== null && $this->apiKey !== '') {
            return ['Authorization' => 'Bearer '.$this->apiKey];
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildPayload(AiRequest $request, bool $stream): array
    {
        $messages = [];

        if ($request->systemPrompt !== null && trim($request->systemPrompt) !== '') {
            $messages[] = [
                'role' => 'system',
                'content' => $request->systemPrompt,
            ];
        }

        $userText = $this->buildUserText($request);
        $images = $this->encodeImages($request->imagePaths);

        if ($images !== []) {
            $parts = [['type' => 'text', 'text' => $userText]];
            foreach ($images as $image) {
                $parts[] = [
                    'type' => 'image_url',
                    'image_url' => [
                        'url' => "data:{$image['mime']};base64,{$image['data']}",
                    ],
                ];
            }

            $messages[] = ['role' => 'user', 'content' => $parts];
        } else {
            $messages[] = ['role' => 'user', 'content' => $userText];
        }

        $payload = [
            'model' => $this->model,
            'messages' => $messages,
            'stream' => $stream,
        ];

        if ($stream) {
            $payload['stream_options'] = ['include_usage' => true];
        }

        if ($request->temperature !== null) {
            $payload['temperature'] = $request->temperature;
        }

        if ($request->maxOutputTokens !== null) {
            $payload['max_tokens'] = $request->maxOutputTokens;
        }

        if ($request->responseSchema !== null && $this->supportsStructuredOutput()) {
            $payload['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'anagnosis_output',
                    'schema' => $request->responseSchema,
                    'strict' => false,
                ],
            ];
        }

        return $payload;
    }

    private function extractMessageContent(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        if (! is_array($content)) {
            return '';
        }

        $chunks = [];
        foreach ($content as $part) {
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $chunks[] = $part['text'];
            }
        }

        return implode('', $chunks);
    }
}
