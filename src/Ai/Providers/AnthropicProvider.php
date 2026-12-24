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
 * Anthropic Messages API provider (JSON + SSE streaming + vision).
 *
 * @api
 */
final class AnthropicProvider extends AbstractHttpAiProvider
{
    public const string DEFAULT_BASE_URL = 'https://api.anthropic.com/v1';

    public const string DEFAULT_MODEL = 'claude-sonnet-4-6';

    public const string ANTHROPIC_VERSION = '2023-06-01';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(#[\SensitiveParameter] array $config = [], string $providerKey = 'anthropic')
    {
        parent::__construct(
            config: $config,
            providerKey: $providerKey,
            defaultName: 'Anthropic',
            defaultBaseUrl: self::DEFAULT_BASE_URL,
            defaultModel: self::DEFAULT_MODEL,
            defaultLocality: DataLocality::External,
            defaultRegion: 'US / Global',
            defaultVision: true,
            defaultStructuredOutput: true,
        );
    }

    public function complete(AiRequest $request): AiResponse
    {
        $url = $this->requireBaseUrl().'/messages';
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
        $contentBlocks = $data['content'] ?? null;
        $texts = [];

        if (is_array($contentBlocks)) {
            foreach ($contentBlocks as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                    $texts[] = $block['text'];
                }
            }
        }

        $content = implode('', $texts);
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
            inputTokens: is_int($usage['input_tokens'] ?? null) ? $usage['input_tokens'] : null,
            outputTokens: is_int($usage['output_tokens'] ?? null) ? $usage['output_tokens'] : null,
            finishReason: is_string($data['stop_reason'] ?? null) ? $data['stop_reason'] : null,
        );
    }

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    public function stream(AiRequest $request): \Generator
    {
        $url = $this->requireBaseUrl().'/messages';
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
            if ($rawData === '') {
                continue;
            }

            $decoded = $this->decodeJsonObject($rawData);
            $eventType = is_string($decoded['type'] ?? null) ? $decoded['type'] : ($event['event'] ?? '');

            if ($eventType === 'error') {
                $errorMessage = is_array($decoded['error'] ?? null) && is_string($decoded['error']['message'] ?? null)
                    ? $decoded['error']['message']
                    : 'Upstream streaming error.';

                throw new OcrException(
                    message: $this->sanitizeErrorMessage($errorMessage),
                    errorCode: 'ai_provider_stream_error',
                    httpStatus: 502,
                    context: ['provider' => $this->providerKey],
                );
            }

            if ($eventType === 'message_start' && is_array($decoded['message'] ?? null)) {
                $message = $this->stringKeyedArray($decoded['message']);
                if (isset($message['usage']) && is_array($message['usage'])) {
                    $usage = $this->stringKeyedArray($message['usage']);
                    if (is_int($usage['input_tokens'] ?? null)) {
                        $inputTokens = $usage['input_tokens'];
                    }
                }

                continue;
            }

            if ($eventType === 'content_block_delta' && is_array($decoded['delta'] ?? null)) {
                $delta = $this->stringKeyedArray($decoded['delta']);
                if (($delta['type'] ?? null) === 'text_delta' && is_string($delta['text'] ?? null) && $delta['text'] !== '') {
                    $accumulated .= $delta['text'];

                    yield new AiStreamChunk(
                        event: 'delta',
                        text: $delta['text'],
                        data: ['text' => $delta['text']],
                        isFinal: false,
                    );
                }

                continue;
            }

            if ($eventType === 'message_delta') {
                if (isset($decoded['delta']) && is_array($decoded['delta'])) {
                    $delta = $this->stringKeyedArray($decoded['delta']);
                    if (is_string($delta['stop_reason'] ?? null)) {
                        $finishReason = $delta['stop_reason'];
                    }
                }

                if (isset($decoded['usage']) && is_array($decoded['usage'])) {
                    $usage = $this->stringKeyedArray($decoded['usage']);
                    if (is_int($usage['output_tokens'] ?? null)) {
                        $outputTokens = $usage['output_tokens'];
                    }
                }

                continue;
            }

            if ($eventType === 'message_stop') {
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
        return [
            'x-api-key' => $this->requireApiKey(),
            'anthropic-version' => self::ANTHROPIC_VERSION,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(AiRequest $request, bool $stream): array
    {
        $content = [];
        $images = $this->encodeImages($request->imagePaths);

        foreach ($images as $image) {
            $content[] = [
                'type' => 'image',
                'source' => [
                    'type' => 'base64',
                    'media_type' => $image['mime'],
                    'data' => $image['data'],
                ],
            ];
        }

        $content[] = [
            'type' => 'text',
            'text' => $this->buildUserText($request),
        ];

        $payload = [
            'model' => $this->model,
            'max_tokens' => $request->maxOutputTokens ?? $this->providerLimits->maxOutputTokens,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $content,
                ],
            ],
            'stream' => $stream,
        ];

        $systemParts = [];
        if ($request->systemPrompt !== null && trim($request->systemPrompt) !== '') {
            $systemParts[] = $request->systemPrompt;
        }

        if ($request->responseSchema !== null && $this->supportsStructuredOutput()) {
            $encodedSchema = json_encode($request->responseSchema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $systemParts[] = 'Respond with a single valid JSON object matching this schema: '.$encodedSchema;
        }

        if ($systemParts !== []) {
            $payload['system'] = implode("\n\n", $systemParts);
        }

        if ($request->temperature !== null) {
            $payload['temperature'] = $request->temperature;
        }

        return $payload;
    }
}
