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
 * Self-hosted Ollama `/api/chat` provider (JSON + NDJSON streaming + vision).
 *
 * Defaults to `DataLocality::SelfHosted` with `requiresConsent: false`.
 *
 * @api
 */
final class OllamaProvider extends AbstractHttpAiProvider
{
    public const string DEFAULT_BASE_URL = 'http://127.0.0.1:11434';

    public const string DEFAULT_MODEL = 'llama3.2-vision';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(#[\SensitiveParameter] array $config = [], string $providerKey = 'ollama')
    {
        parent::__construct(
            config: $config,
            providerKey: $providerKey,
            defaultName: 'Ollama (Self-Hosted)',
            defaultBaseUrl: self::DEFAULT_BASE_URL,
            defaultModel: self::DEFAULT_MODEL,
            defaultLocality: DataLocality::SelfHosted,
            defaultRegion: 'Local / Private VPC',
            defaultVision: true,
            defaultStructuredOutput: false,
        );
    }

    public function complete(AiRequest $request): AiResponse
    {
        $url = $this->requireBaseUrl().'/api/chat';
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
        $message = isset($data['message']) && is_array($data['message'])
            ? $this->stringKeyedArray($data['message'])
            : [];

        $content = is_string($message['content'] ?? null) ? $message['content'] : '';
        $structuredData = $request->responseSchema !== null
            ? $this->tryExtractStructuredJson($content)
            : null;

        return new AiResponse(
            content: $content,
            structuredData: $structuredData,
            provider: $this->providerKey,
            model: is_string($data['model'] ?? null) ? $data['model'] : $this->model,
            inputTokens: is_int($data['prompt_eval_count'] ?? null) ? $data['prompt_eval_count'] : null,
            outputTokens: is_int($data['eval_count'] ?? null) ? $data['eval_count'] : null,
            finishReason: is_string($data['done_reason'] ?? null) ? $data['done_reason'] : null,
        );
    }

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    public function stream(AiRequest $request): \Generator
    {
        $url = $this->requireBaseUrl().'/api/chat';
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

        foreach ($this->iterNdjsonLines($response) as $decoded) {
            if (isset($decoded['error']) && is_string($decoded['error'])) {
                throw new OcrException(
                    message: $this->sanitizeErrorMessage($decoded['error']),
                    errorCode: 'ai_provider_stream_error',
                    httpStatus: 502,
                    context: ['provider' => $this->providerKey],
                );
            }

            $message = isset($decoded['message']) && is_array($decoded['message'])
                ? $this->stringKeyedArray($decoded['message'])
                : [];

            $deltaText = is_string($message['content'] ?? null) ? $message['content'] : '';
            if ($deltaText !== '') {
                $accumulated .= $deltaText;

                yield new AiStreamChunk(
                    event: 'delta',
                    text: $deltaText,
                    data: ['text' => $deltaText],
                    isFinal: false,
                );
            }

            if (($decoded['done'] ?? false) === true) {
                $inputTokens = is_int($decoded['prompt_eval_count'] ?? null) ? $decoded['prompt_eval_count'] : $inputTokens;
                $outputTokens = is_int($decoded['eval_count'] ?? null) ? $decoded['eval_count'] : $outputTokens;
                $finishReason = is_string($decoded['done_reason'] ?? null) ? $decoded['done_reason'] : $finishReason;
                break;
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

    /**
     * @return array<string, string>
     */
    private function requestHeaders(): array
    {
        if ($this->apiKey !== null && $this->apiKey !== '') {
            return ['Authorization' => 'Bearer '.$this->apiKey];
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(AiRequest $request, bool $stream): array
    {
        $messages = [];

        if ($request->systemPrompt !== null && trim($request->systemPrompt) !== '') {
            $messages[] = [
                'role' => 'system',
                'content' => $request->systemPrompt,
            ];
        }

        $userMessage = [
            'role' => 'user',
            'content' => $this->buildUserText($request),
        ];

        $images = $this->encodeImages($request->imagePaths);
        if ($images !== []) {
            $userMessage['images'] = array_map(
                static fn (array $image): string => $image['data'],
                $images,
            );
        }

        $messages[] = $userMessage;

        $payload = [
            'model' => $this->model,
            'messages' => $messages,
            'stream' => $stream,
        ];

        if ($request->responseSchema !== null) {
            $payload['format'] = $this->supportsStructuredOutput()
                ? $request->responseSchema
                : 'json';
        }

        $options = [];
        if ($request->temperature !== null) {
            $options['temperature'] = $request->temperature;
        }
        if ($request->maxOutputTokens !== null) {
            $options['num_predict'] = $request->maxOutputTokens;
        }
        if ($options !== []) {
            $payload['options'] = $options;
        }

        return $payload;
    }
}
