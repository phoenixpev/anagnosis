<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Phoenixpev\Anagnosis\Contracts\AiProvider;
use Phoenixpev\Anagnosis\Data\AiProviderLimits;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * Shared HTTP client, error redaction, image encoding, and SSE/NDJSON streaming helpers
 * for remote and self-hosted HTTP AI providers.
 */
abstract class AbstractHttpAiProvider implements AiProvider
{
    /** @var list<string> */
    private const array ALLOWED_IMAGE_MIMES = [
        'image/png',
        'image/jpeg',
        'image/webp',
        'image/gif',
    ];

    protected readonly string $providerKey;

    protected readonly string $model;

    protected readonly ?string $apiKey;

    protected readonly string $baseUrl;

    protected readonly int $timeoutSeconds;

    protected readonly int $connectTimeoutSeconds;

    protected readonly int $retryTimes;

    protected readonly int $retrySleepMs;

    protected readonly bool $visionSupported;

    protected readonly bool $structuredOutputSupported;

    protected readonly AiProviderLimits $providerLimits;

    protected readonly PrivacyProfile $profile;

    protected readonly LogRedactor $logRedactor;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        #[\SensitiveParameter] array $config,
        string $providerKey,
        string $defaultName,
        string $defaultBaseUrl,
        string $defaultModel,
        DataLocality $defaultLocality,
        ?string $defaultRegion = null,
        bool $defaultVision = true,
        bool $defaultStructuredOutput = true,
        ?LogRedactor $logRedactor = null,
    ) {
        $this->providerKey = $providerKey;
        $this->model = self::configString($config, 'model') ?? $defaultModel;
        $this->apiKey = self::configString($config, 'api_key');
        $this->baseUrl = rtrim(self::configString($config, 'base_url') ?? $defaultBaseUrl, '/');
        $this->timeoutSeconds = max(1, self::configInt($config, 'timeout_seconds', 60));
        $this->connectTimeoutSeconds = max(1, self::configInt($config, 'connect_timeout_seconds', 10));
        $this->retryTimes = max(0, self::configInt($config, 'retry_times', 1));
        $this->retrySleepMs = max(0, self::configInt($config, 'retry_sleep_ms', 250));
        $this->visionSupported = self::configBool($config, 'supports_vision', $defaultVision);
        $this->structuredOutputSupported = self::configBool($config, 'supports_structured_output', $defaultStructuredOutput);
        $this->logRedactor = $logRedactor ?? new LogRedactor;

        $this->profile = self::buildPrivacyProfile(
            config: $config,
            defaultName: $defaultName,
            defaultLocality: $defaultLocality,
            defaultRegion: $defaultRegion,
        );

        $this->providerLimits = new AiProviderLimits(
            maxContextTokens: max(1, self::configInt($config, 'max_context_tokens', 128000)),
            maxOutputTokens: max(1, self::configInt($config, 'max_output_tokens', 4096)),
            maxImagesPerRequest: max(0, self::configInt($config, 'max_images_per_request', $this->visionSupported ? 4 : 0)),
            maxImageBytes: self::configNullableInt($config, 'max_image_bytes', 5 * 1024 * 1024),
            inputCostPerMillionUsd: self::configNullableFloat($config, 'input_cost_per_million_usd'),
            outputCostPerMillionUsd: self::configNullableFloat($config, 'output_cost_per_million_usd'),
        );
    }

    public function name(): string
    {
        return $this->providerKey;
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
     * Ensure API keys and credentialed base URLs never appear in debug dumps or traces.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'providerKey' => $this->providerKey,
            'model' => $this->model,
            'apiKey' => $this->apiKey !== null ? LogRedactor::REDACTED : null,
            'baseUrl' => $this->sanitizeErrorMessage($this->baseUrl),
            'timeoutSeconds' => $this->timeoutSeconds,
            'connectTimeoutSeconds' => $this->connectTimeoutSeconds,
            'retryTimes' => $this->retryTimes,
            'retrySleepMs' => $this->retrySleepMs,
            'visionSupported' => $this->visionSupported,
            'structuredOutputSupported' => $this->structuredOutputSupported,
            'providerLimits' => $this->providerLimits,
            'profile' => $this->profile,
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function httpClient(array $headers = [], bool $enableRetry = true): PendingRequest
    {
        $client = Http::acceptJson()
            ->withHeaders($headers)
            ->connectTimeout($this->connectTimeoutSeconds)
            ->timeout($this->timeoutSeconds);

        if ($enableRetry && $this->retryTimes > 0) {
            $client = $client->retry(
                times: $this->retryTimes + 1,
                sleepMilliseconds: $this->retrySleepMs,
                when: static function (\Throwable $exception, PendingRequest $request): bool {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    return false;
                },
                throw: false,
            );
        }

        return $client;
    }

    protected function requireBaseUrl(): string
    {
        if ($this->baseUrl === '') {
            throw new OcrException(
                message: "AI provider [{$this->providerKey}] is missing a configured base URL.",
                errorCode: 'ai_provider_misconfigured',
                httpStatus: 500,
                context: ['provider' => $this->providerKey],
            );
        }

        $scheme = parse_url($this->baseUrl, PHP_URL_SCHEME);
        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true)) {
            throw new OcrException(
                message: "AI provider [{$this->providerKey}] base URL must use http or https.",
                errorCode: 'ai_provider_misconfigured',
                httpStatus: 500,
                context: ['provider' => $this->providerKey],
            );
        }

        return $this->baseUrl;
    }

    protected function requireApiKey(): string
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            throw new OcrException(
                message: "AI provider [{$this->providerKey}] is missing an API key.",
                errorCode: 'ai_provider_misconfigured',
                httpStatus: 500,
                context: ['provider' => $this->providerKey],
            );
        }

        return $this->apiKey;
    }

    protected function buildUserText(AiRequest $request): string
    {
        $parts = [];

        if ($request->documentText !== null && trim($request->documentText) !== '') {
            $parts[] = "Document text:\n".$request->documentText;
        }

        if (trim($request->prompt) !== '') {
            $parts[] = $request->prompt;
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param  list<string>  $imagePaths
     * @return list<array{mime: string, data: string}>
     */
    protected function encodeImages(array $imagePaths): array
    {
        if (! $this->supportsVision() || $imagePaths === []) {
            return [];
        }

        $maxImages = $this->providerLimits->maxImagesPerRequest;
        if ($maxImages <= 0) {
            return [];
        }

        $maxBytes = $this->providerLimits->maxImageBytes ?? (5 * 1024 * 1024);
        $encoded = [];

        foreach (array_slice($imagePaths, 0, $maxImages) as $path) {
            if (! is_file($path) || ! is_readable($path)) {
                throw new OcrException(
                    message: 'One of the attached image files could not be read.',
                    errorCode: 'ai_invalid_image',
                    httpStatus: 422,
                    context: ['provider' => $this->providerKey],
                );
            }

            $size = filesize($path);
            if ($size === false || $size <= 0 || $size > $maxBytes) {
                throw new OcrException(
                    message: 'Attached image exceeds the configured size limit for this AI provider.',
                    errorCode: 'ai_invalid_image',
                    httpStatus: 422,
                    context: ['provider' => $this->providerKey, 'max_image_bytes' => $maxBytes],
                );
            }

            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($path);
            if (! is_string($mime) || ! in_array($mime, self::ALLOWED_IMAGE_MIMES, true)) {
                throw new OcrException(
                    message: 'Unsupported image MIME type for AI vision context.',
                    errorCode: 'ai_invalid_image',
                    httpStatus: 422,
                    context: ['provider' => $this->providerKey],
                );
            }

            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new OcrException(
                    message: 'Failed to read attached image data.',
                    errorCode: 'ai_invalid_image',
                    httpStatus: 422,
                    context: ['provider' => $this->providerKey],
                );
            }

            $encoded[] = [
                'mime' => $mime,
                'data' => base64_encode($bytes),
            ];
        }

        return $encoded;
    }

    protected function assertSuccessfulResponse(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $mappedStatus = $status === 429 ? 429 : 502;
        $rawBody = '';

        try {
            $rawBody = $response->body();
        } catch (\Throwable) {
            $rawBody = '';
        }

        $detail = $this->extractSafeErrorDetail($rawBody);
        $message = $detail !== ''
            ? "AI provider [{$this->providerKey}] returned HTTP {$status}: {$detail}"
            : "AI provider [{$this->providerKey}] returned HTTP {$status}.";

        throw new OcrException(
            message: $this->sanitizeErrorMessage($message),
            errorCode: $status === 429 ? 'ai_provider_rate_limited' : 'ai_provider_error',
            httpStatus: $mappedStatus,
            context: [
                'provider' => $this->providerKey,
                'upstream_status' => $status,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJsonObject(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new OcrException(
                message: "AI provider [{$this->providerKey}] returned invalid JSON.",
                errorCode: 'ai_provider_invalid_response',
                httpStatus: 502,
                context: ['provider' => $this->providerKey],
                previous: $this->wrapSanitizedThrowable($e),
            );
        }

        if (! is_array($decoded)) {
            throw new OcrException(
                message: "AI provider [{$this->providerKey}] returned an unexpected response payload.",
                errorCode: 'ai_provider_invalid_response',
                httpStatus: 502,
                context: ['provider' => $this->providerKey],
            );
        }

        return $this->stringKeyedArray($decoded);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function tryExtractStructuredJson(string $content): ?array
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/```(?:json)?\s*(.*?)\s*```/is', $trimmed, $matches) === 1) {
            $trimmed = trim($matches[1]);
        }

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $this->stringKeyedArray($decoded) : null;
    }

    /**
     * Parse Server-Sent Events incrementally from a PSR-7 response body.
     *
     * @return \Generator<int, array{event: ?string, data: string}>
     */
    protected function iterSseEvents(Response $response): \Generator
    {
        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $eventName = null;
        $dataLines = [];

        try {
            while (! $body->eof()) {
                $chunk = $body->read(4096);
                if ($chunk === '') {
                    continue;
                }

                $buffer .= str_replace(["\r\n", "\r"], "\n", $chunk);

                while (($newlinePos = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $newlinePos);
                    $buffer = substr($buffer, $newlinePos + 1);

                    if ($line === '') {
                        if ($dataLines !== []) {
                            yield [
                                'event' => $eventName,
                                'data' => implode("\n", $dataLines),
                            ];
                            $eventName = null;
                            $dataLines = [];
                        }

                        continue;
                    }

                    if (str_starts_with($line, ':')) {
                        continue;
                    }

                    $colonPos = strpos($line, ':');
                    $field = $colonPos === false ? $line : substr($line, 0, $colonPos);
                    $value = $colonPos === false ? '' : substr($line, $colonPos + 1);
                    if (str_starts_with($value, ' ')) {
                        $value = substr($value, 1);
                    }

                    if ($field === 'event') {
                        $eventName = $value !== '' ? $value : null;
                    } elseif ($field === 'data') {
                        $dataLines[] = $value;
                    }
                }
            }

            if ($buffer !== '') {
                $line = rtrim($buffer, "\r\n");
                if (str_starts_with($line, 'data:')) {
                    $value = substr($line, 5);
                    if (str_starts_with($value, ' ')) {
                        $value = substr($value, 1);
                    }
                    $dataLines[] = $value;
                }
            }

            if ($dataLines !== []) {
                yield [
                    'event' => $eventName,
                    'data' => implode("\n", $dataLines),
                ];
            }
        } finally {
            $body->close();
        }
    }

    /**
     * Parse newline-delimited JSON objects incrementally from a PSR-7 response body.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    protected function iterNdjsonLines(Response $response): \Generator
    {
        $body = $response->toPsrResponse()->getBody();
        $buffer = '';

        try {
            while (! $body->eof()) {
                $chunk = $body->read(4096);
                if ($chunk === '') {
                    continue;
                }

                $buffer .= str_replace(["\r\n", "\r"], "\n", $chunk);

                while (($newlinePos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $newlinePos));
                    $buffer = substr($buffer, $newlinePos + 1);

                    if ($line === '') {
                        continue;
                    }

                    yield $this->decodeJsonObject($line);
                }
            }

            $trailing = trim($buffer);
            if ($trailing !== '') {
                yield $this->decodeJsonObject($trailing);
            }
        } finally {
            $body->close();
        }
    }

    protected function sanitizeErrorMessage(string $message): string
    {
        $sanitized = $message;

        if ($this->apiKey !== null && $this->apiKey !== '') {
            $sanitized = str_replace($this->apiKey, LogRedactor::REDACTED, $sanitized);
        }

        $sanitized = (string) preg_replace(
            '/:\/\/[^\/@\s]+@/',
            '://'.LogRedactor::REDACTED.'@',
            $sanitized,
        );

        $sanitized = (string) preg_replace(
            '/([?&](?:key|api_key|token|access_token)=)[^&\s]+/i',
            '$1'.LogRedactor::REDACTED,
            $sanitized,
        );

        $sanitized = $this->logRedactor->redactString($sanitized);

        if (strlen($sanitized) > 400) {
            return substr($sanitized, 0, 400).'...';
        }

        return $sanitized;
    }

    protected function handleTransportException(\Throwable $e): never
    {
        throw new OcrException(
            message: $this->sanitizeErrorMessage("AI provider [{$this->providerKey}] request failed: {$e->getMessage()}"),
            errorCode: 'ai_provider_unreachable',
            httpStatus: 502,
            context: ['provider' => $this->providerKey],
            previous: $this->wrapSanitizedThrowable($e),
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected static function buildPrivacyProfile(
        #[\SensitiveParameter] array $config,
        string $defaultName,
        DataLocality $defaultLocality,
        ?string $defaultRegion = null,
    ): PrivacyProfile {
        $localityRaw = self::configString($config, 'data_locality');
        $locality = $localityRaw !== null ? DataLocality::from($localityRaw) : $defaultLocality;

        $requiresConsent = array_key_exists('requires_consent', $config)
            ? (bool) $config['requires_consent']
            : $locality->defaultRequiresConsent();

        return new PrivacyProfile(
            providerName: self::configString($config, 'provider_name') ?? $defaultName,
            locality: $locality,
            requiresConsent: $requiresConsent,
            endpointRegion: self::configString($config, 'endpoint_region') ?? $defaultRegion,
            privacyPolicyUrl: self::configString($config, 'privacy_policy_url'),
            pricingHint: self::configString($config, 'pricing_hint'),
        );
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    protected function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected static function configString(#[\SensitiveParameter] array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected static function configInt(array $config, string $key, int $default): int
    {
        $value = $config[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return $default;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected static function configNullableInt(array $config, string $key, ?int $default): ?int
    {
        if (! array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        return self::configInt($config, $key, $default ?? 0);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected static function configNullableFloat(array $config, string $key): ?float
    {
        $value = $config[$key] ?? null;

        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected static function configBool(array $config, string $key, bool $default): bool
    {
        if (! array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        return (bool) $config[$key];
    }

    private function extractSafeErrorDetail(string $rawBody): string
    {
        if ($rawBody === '') {
            return '';
        }

        try {
            $decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return '';
        }

        if (! is_array($decoded)) {
            return '';
        }

        $error = $decoded['error'] ?? null;
        if (is_string($error)) {
            return $error;
        }

        if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
            return $error['message'];
        }

        if (isset($decoded['message']) && is_string($decoded['message'])) {
            return $decoded['message'];
        }

        return '';
    }

    private function wrapSanitizedThrowable(\Throwable $e): \Throwable
    {
        $sanitized = $this->sanitizeErrorMessage($e->getMessage());

        // Drop HTTP/Guzzle transport exceptions so attached request/response headers never leak.
        if ($this->isHttpRequestException($e)) {
            return new \RuntimeException($sanitized, 0);
        }

        return $sanitized === $e->getMessage() ? $e : new \RuntimeException($sanitized, 0);
    }

    private function isHttpRequestException(\Throwable $e): bool
    {
        if ($e instanceof RequestException) {
            return true;
        }

        if (class_exists('GuzzleHttp\\Exception\\RequestException') && is_a($e, 'GuzzleHttp\\Exception\\RequestException')) {
            return true;
        }

        return class_exists('GuzzleHttp\\Exception\\TransferException') && is_a($e, 'GuzzleHttp\\Exception\\TransferException');
    }
}
