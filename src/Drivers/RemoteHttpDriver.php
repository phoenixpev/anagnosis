<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Drivers;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\OcrDriver;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\DocumentQualityReport;
use Phoenixpev\Anagnosis\Data\DriverCapabilities;
use Phoenixpev\Anagnosis\Data\ExecutionTrace;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrWarning;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Enums\PageSourceType;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Support\CircuitBreaker;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * Remote or self-hosted HTTP OCR driver supporting sync and async_poll workflows
 * with secret redaction, SSRF-safe poll URL validation, and circuit-breaker protection.
 *
 * @api
 */
final class RemoteHttpDriver implements OcrDriver
{
    private const string BREAKER_KEY = 'driver:remote_http';

    /** @var list<string> */
    private const array DEFAULT_MIME_TYPES = [
        'image/png',
        'image/jpeg',
        'image/bmp',
        'image/gif',
        'image/webp',
        'image/tiff',
        'image/heic',
        'image/heif',
        'application/pdf',
    ];

    private readonly ?string $endpoint;

    private readonly ?string $token;

    private readonly string $mode;

    private readonly int $pollIntervalMs;

    private readonly int $timeoutSeconds;

    private readonly int $connectTimeoutSeconds;

    private readonly int $maxPollAttempts;

    private readonly int $circuitFailureThreshold;

    private readonly int $circuitCooldownSeconds;

    private readonly string $breakerKey;

    private readonly PrivacyProfile $profile;

    private readonly LogRedactor $logRedactor;

    private ?CircuitBreaker $resolvedBreaker = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        #[\SensitiveParameter] array $config = [],
        private readonly ?CircuitBreaker $circuitBreaker = null,
        private readonly ?CacheFactory $cacheFactory = null,
        ?LogRedactor $logRedactor = null,
    ) {
        $merged = self::mergeWithConfig($config);
        $this->logRedactor = $logRedactor ?? new LogRedactor;

        $endpoint = self::configString($merged, 'endpoint');
        $this->endpoint = $endpoint !== null ? rtrim($endpoint, '/') : null;
        $this->token = self::configString($merged, 'token');

        $modeRaw = strtolower(self::configString($merged, 'mode') ?? 'sync');
        $this->mode = $modeRaw === 'async_poll' ? 'async_poll' : 'sync';

        $this->pollIntervalMs = max(0, min(60_000, self::configInt($merged, 'poll_interval_ms', 1000)));
        $this->timeoutSeconds = max(1, min(600, self::configInt($merged, 'timeout_seconds', 120)));
        $this->connectTimeoutSeconds = max(1, min(60, self::configInt($merged, 'connect_timeout_seconds', 10)));
        $this->maxPollAttempts = max(1, min(600, self::configInt($merged, 'max_poll_attempts', 120)));

        $breakerCfg = $merged['circuit_breaker'] ?? null;
        $breakerArray = is_array($breakerCfg) ? $breakerCfg : [];
        $this->circuitFailureThreshold = max(1, self::configInt($breakerArray, 'failure_threshold', 5));
        $this->circuitCooldownSeconds = max(1, self::configInt($breakerArray, 'cooldown_seconds', 60));
        $this->breakerKey = self::configString($merged, 'breaker_key') ?? self::BREAKER_KEY;

        $localityRaw = strtolower(self::configString($merged, 'data_locality') ?? DataLocality::SelfHosted->value);
        $locality = $localityRaw === DataLocality::External->value
            ? DataLocality::External
            : DataLocality::SelfHosted;

        $requiresConsent = array_key_exists('requires_consent', $merged)
            ? (bool) $merged['requires_consent']
            : $locality->defaultRequiresConsent();

        $this->profile = new PrivacyProfile(
            providerName: self::configString($merged, 'provider_name') ?? 'Remote HTTP OCR',
            locality: $locality,
            requiresConsent: $requiresConsent,
            endpointRegion: self::configString($merged, 'endpoint_region'),
            privacyPolicyUrl: self::configString($merged, 'privacy_policy_url'),
        );
    }

    public function name(): string
    {
        return 'remote_http';
    }

    public function privacyProfile(): PrivacyProfile
    {
        return $this->profile;
    }

    public function capabilities(): DriverCapabilities
    {
        $validEndpoint = $this->endpoint !== null && $this->hasValidHttpScheme($this->endpoint);

        return new DriverCapabilities(
            available: $validEndpoint,
            locality: $this->profile->locality,
            requiresConsent: $this->profile->requiresConsent,
            unavailableReason: $validEndpoint ? null : 'Remote HTTP OCR endpoint is not configured with a valid http/https URL.',
            supportedMimeTypes: $this->supportedMimeTypes(),
            installedLanguages: ['eng'],
            supportsStreaming: true,
            supportsRegions: true,
        );
    }

    /**
     * @return \Generator<int, OcrPageResult>
     */
    public function scanPages(OcrDocumentInput $input, OcrOptions $options): \Generator
    {
        $result = $this->scan($input, $options);

        foreach ($result->pages as $index => $page) {
            yield $index => $page;
        }
    }

    public function scan(OcrDocumentInput $input, OcrOptions $options): OcrResult
    {
        $endpoint = $this->requireEndpoint();
        $breaker = $this->resolveBreaker();

        if ($breaker !== null && ! $breaker->allowRequest($this->breakerKey)) {
            throw new OcrException(
                message: 'Remote HTTP OCR circuit breaker is currently open.',
                errorCode: 'remote_http_circuit_open',
                httpStatus: 503,
                context: ['driver' => 'remote_http'],
            );
        }

        $fileBytes = $this->readInputBytes($input->path);
        $startedAt = hrtime(true);

        try {
            $payload = $this->mode === 'async_poll'
                ? $this->executeAsyncPoll($endpoint, $input, $options, $fileBytes)
                : $this->executeSync($endpoint, $input, $options, $fileBytes);

            $durationMs = round((hrtime(true) - $startedAt) / 1_000_000.0, 2);
            $result = $this->mapResponseToResult($payload, $input, $durationMs);

            $breaker?->recordSuccess($this->breakerKey);

            return $result;
        } catch (OcrException $exception) {
            $breaker?->recordFailure($this->breakerKey, $exception->errorCode);

            throw $exception;
        } catch (\Throwable $exception) {
            $breaker?->recordFailure($this->breakerKey, 'remote_http_transport_error');

            throw new OcrException(
                message: $this->sanitizeMessage('Remote HTTP OCR request failed: '.$exception->getMessage()),
                errorCode: 'remote_http_unreachable',
                httpStatus: 502,
                context: ['driver' => 'remote_http'],
            );
        } finally {
            unset($fileBytes);
        }
    }

    /**
     * Ensure bearer tokens and credentialed endpoint URLs never appear in debug dumps or error traces.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'endpoint' => $this->endpoint !== null ? $this->sanitizeMessage($this->endpoint) : null,
            'token' => $this->token !== null ? LogRedactor::REDACTED : null,
            'mode' => $this->mode,
            'pollIntervalMs' => $this->pollIntervalMs,
            'timeoutSeconds' => $this->timeoutSeconds,
            'connectTimeoutSeconds' => $this->connectTimeoutSeconds,
            'maxPollAttempts' => $this->maxPollAttempts,
            'breakerKey' => $this->breakerKey,
            'profile' => $this->profile,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function executeSync(string $endpoint, OcrDocumentInput $input, OcrOptions $options, string $fileBytes): array
    {
        $response = $this->buildClient()
            ->attach('file', $fileBytes, basename($input->originalFilename))
            ->post($endpoint, $this->buildRequestFields($input, $options));

        $this->assertSuccessful($response);

        return $this->decodeJsonObject($response->body());
    }

    /**
     * @return array<string, mixed>
     */
    private function executeAsyncPoll(string $endpoint, OcrDocumentInput $input, OcrOptions $options, string $fileBytes): array
    {
        $deadlineNs = hrtime(true) + ($this->timeoutSeconds * 1_000_000_000);

        $submitResponse = $this->buildClient()
            ->attach('file', $fileBytes, basename($input->originalFilename))
            ->post($endpoint, $this->buildRequestFields($input, $options));

        $this->assertSuccessful($submitResponse);
        $submitPayload = $this->decodeJsonObject($submitResponse->body());

        $status = strtolower(is_string($submitPayload['status'] ?? null) ? $submitPayload['status'] : '');
        if ($submitResponse->status() !== 202 && ! in_array($status, ['pending', 'queued', 'processing', 'running'], true)) {
            return $submitPayload;
        }

        $pollUrl = $this->resolvePollUrl($endpoint, $submitPayload);

        for ($attempt = 0; $attempt < $this->maxPollAttempts; $attempt++) {
            if (hrtime(true) >= $deadlineNs) {
                throw new OcrException(
                    message: 'Remote HTTP OCR polling timed out.',
                    errorCode: 'remote_http_poll_timeout',
                    httpStatus: 504,
                    context: ['driver' => 'remote_http', 'attempts' => $attempt],
                );
            }

            if ($this->pollIntervalMs > 0) {
                $remainingMs = max(0, (int) floor(($deadlineNs - hrtime(true)) / 1_000_000));
                $sleepMs = min($this->pollIntervalMs, $remainingMs);
                if ($sleepMs > 0) {
                    usleep($sleepMs * 1000);
                }
            }

            $pollResponse = $this->buildClient()->get($pollUrl);
            $this->assertSuccessful($pollResponse);
            $pollPayload = $this->decodeJsonObject($pollResponse->body());

            $pollStatus = strtolower(is_string($pollPayload['status'] ?? null) ? $pollPayload['status'] : '');

            if (in_array($pollStatus, ['completed', 'done', 'succeeded', 'success'], true)) {
                $nested = $pollPayload['result'] ?? null;

                return is_array($nested) ? $this->stringKeyedArray($nested) : $pollPayload;
            }

            if (in_array($pollStatus, ['failed', 'error', 'cancelled', 'canceled'], true)) {
                $errorDetail = is_string($pollPayload['error'] ?? null)
                    ? $this->sanitizeMessage($pollPayload['error'])
                    : 'Upstream job reported failure.';

                throw new OcrException(
                    message: "Remote HTTP OCR job failed: {$errorDetail}",
                    errorCode: 'remote_http_job_failed',
                    httpStatus: 502,
                    context: ['driver' => 'remote_http', 'status' => $pollStatus],
                );
            }

            if ($pollStatus === '' && (isset($pollPayload['pages']) || isset($pollPayload['text']))) {
                return $pollPayload;
            }
        }

        throw new OcrException(
            message: 'Remote HTTP OCR exceeded maximum poll attempts.',
            errorCode: 'remote_http_poll_timeout',
            httpStatus: 504,
            context: ['driver' => 'remote_http', 'attempts' => $this->maxPollAttempts],
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolvePollUrl(string $endpoint, array $payload): string
    {
        $rawPollUrl = self::configString($payload, 'poll_url') ?? self::configString($payload, 'status_url');
        if ($rawPollUrl !== null) {
            if (! $this->hasSameOrigin($endpoint, $rawPollUrl)) {
                throw new OcrException(
                    message: 'Remote HTTP OCR returned a poll URL outside the configured endpoint origin.',
                    errorCode: 'remote_http_invalid_poll_url',
                    httpStatus: 502,
                    context: ['driver' => 'remote_http'],
                );
            }

            return $rawPollUrl;
        }

        $jobId = self::configString($payload, 'job_id') ?? self::configString($payload, 'id');
        if ($jobId !== null && preg_match('/^[A-Za-z0-9._-]+$/', $jobId) === 1) {
            return $endpoint.'/jobs/'.$jobId;
        }

        throw new OcrException(
            message: 'Remote HTTP OCR async response did not include a valid poll_url or job_id.',
            errorCode: 'remote_http_invalid_response',
            httpStatus: 502,
            context: ['driver' => 'remote_http'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRequestFields(OcrDocumentInput $input, OcrOptions $options): array
    {
        $fields = [
            'profile' => $options->profile->value,
            'languages' => implode('+', $options->languages),
            'pdf_text_layer_mode' => $options->pdfTextLayerMode->value,
            'file_hash' => $input->fileHash,
        ];

        if ($options->dpi !== null) {
            $fields['dpi'] = $options->dpi;
        }

        if ($options->oem !== null) {
            $fields['oem'] = $options->oem;
        }

        if ($options->psm !== null) {
            $fields['psm'] = $options->psm;
        }

        if ($options->region !== null) {
            $fields['region'] = json_encode($options->region->toArray(), JSON_THROW_ON_ERROR);
        }

        if ($options->pageNumbers !== []) {
            $fields['page_numbers'] = implode(',', $options->pageNumbers);
        }

        if ($input->pdfPassword !== null && $input->pdfPassword !== '') {
            $fields['pdf_password'] = $input->pdfPassword;
        }

        return $fields;
    }

    private function buildClient(): PendingRequest
    {
        $client = Http::acceptJson()
            ->withoutRedirecting()
            ->connectTimeout($this->connectTimeoutSeconds)
            ->timeout($this->timeoutSeconds);

        if ($this->token !== null && $this->token !== '') {
            $client = $client->withToken($this->token);
        }

        return $client;
    }

    private function assertSuccessful(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $mappedStatus = $status === 429 ? 429 : 502;
        $detail = '';

        try {
            $decoded = json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                if (is_string($decoded['error'] ?? null)) {
                    $detail = $decoded['error'];
                } elseif (is_string($decoded['message'] ?? null)) {
                    $detail = $decoded['message'];
                }
            }
        } catch (\JsonException) {
            $detail = '';
        }

        $message = $detail !== ''
            ? "Remote HTTP OCR returned HTTP {$status}: {$detail}"
            : "Remote HTTP OCR returned HTTP {$status}.";

        throw new OcrException(
            message: $this->sanitizeMessage($message),
            errorCode: $status === 429 ? 'remote_http_rate_limited' : 'remote_http_error',
            httpStatus: $mappedStatus,
            context: [
                'driver' => 'remote_http',
                'upstream_status' => $status,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new OcrException(
                message: 'Remote HTTP OCR returned invalid JSON.',
                errorCode: 'remote_http_invalid_response',
                httpStatus: 502,
                context: ['driver' => 'remote_http'],
            );
        }

        if (! is_array($decoded)) {
            throw new OcrException(
                message: 'Remote HTTP OCR returned an unexpected payload shape.',
                errorCode: 'remote_http_invalid_response',
                httpStatus: 502,
                context: ['driver' => 'remote_http'],
            );
        }

        return $this->stringKeyedArray($decoded);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function mapResponseToResult(array $payload, OcrDocumentInput $input, float $durationMs): OcrResult
    {
        if (isset($payload['pages']) && is_array($payload['pages'])) {
            $normalized = $payload;
            $normalized['id'] = is_string($payload['id'] ?? null) && $payload['id'] !== '' ? $payload['id'] : (string) Str::uuid();
            $normalized['file_hash'] = is_string($payload['file_hash'] ?? null) && $payload['file_hash'] !== '' ? $payload['file_hash'] : $input->fileHash;
            $parsed = OcrResult::fromArray($normalized);

            return new OcrResult(
                id: $parsed->id,
                text: $parsed->text,
                markdown: $parsed->markdown,
                averageConfidence: $parsed->averageConfidence,
                fileHash: $parsed->fileHash,
                pages: $parsed->pages,
                qualityReport: $parsed->qualityReport,
                structuredPayload: $parsed->structuredPayload,
                barcodes: $parsed->barcodes,
                figures: $parsed->figures,
                templateMatch: $parsed->templateMatch,
                extractedFields: $parsed->extractedFields,
                trace: new ExecutionTrace(
                    engine: $parsed->trace->engine !== 'unknown' ? $parsed->trace->engine : 'remote_http',
                    driver: 'remote_http',
                    dataLocality: $this->profile->locality,
                    stageTimingsMs: [...$parsed->trace->stageTimingsMs, 'ocr' => $durationMs],
                    cacheHit: $parsed->trace->cacheHit,
                    retryCount: $parsed->trace->retryCount,
                ),
                duplicateOf: $parsed->duplicateOf,
                warnings: $parsed->warnings,
            );
        }

        $text = is_string($payload['text'] ?? null) ? $payload['text'] : '';
        $confRaw = $payload['average_confidence'] ?? $payload['confidence'] ?? ($text !== '' ? 1.0 : 0.0);
        $confidence = is_int($confRaw) || is_float($confRaw) || is_numeric($confRaw)
            ? max(0.0, min(1.0, (float) $confRaw))
            : 0.0;
        $markdown = is_string($payload['markdown'] ?? null) ? $payload['markdown'] : null;
        $structured = is_array($payload['structured_payload'] ?? null)
            ? $this->stringKeyedArray($payload['structured_payload'])
            : null;

        $page = $this->buildPageFromPlainText($text, $confidence);

        /** @var list<OcrWarning> $warnings */
        $warnings = [];
        if (isset($payload['warnings']) && is_array($payload['warnings'])) {
            foreach ($payload['warnings'] as $rawWarning) {
                if (is_array($rawWarning)) {
                    $warnings[] = OcrWarning::fromArray($this->stringKeyedArray($rawWarning));
                }
            }
        }

        return new OcrResult(
            id: is_string($payload['id'] ?? null) && $payload['id'] !== '' ? $payload['id'] : (string) Str::uuid(),
            text: $text,
            markdown: $markdown,
            averageConfidence: $confidence,
            fileHash: $input->fileHash,
            pages: [$page],
            qualityReport: DocumentQualityReport::default(),
            structuredPayload: $structured,
            trace: new ExecutionTrace(
                engine: 'remote_http',
                driver: 'remote_http',
                dataLocality: $this->profile->locality,
                stageTimingsMs: ['ocr' => $durationMs],
                cacheHit: false,
                retryCount: 0,
            ),
            warnings: $warnings,
        );
    }

    private function buildPageFromPlainText(string $text, float $confidence): OcrPageResult
    {
        $rawLines = preg_split('/\R/', trim($text)) ?: [];
        $nonEmpty = array_values(array_filter(array_map('trim', $rawLines), static fn (string $line): bool => $line !== ''));

        if ($nonEmpty === []) {
            return new OcrPageResult(
                pageNumber: 1,
                widthPx: 0,
                heightPx: 0,
                sourceType: PageSourceType::OcrImage,
                isBlankCandidate: true,
                averageConfidence: 0.0,
            );
        }

        $lineHeight = min(0.035, 0.88 / count($nonEmpty));
        $lines = [];
        $words = [];

        foreach ($nonEmpty as $lineIdx => $lineText) {
            $tokens = preg_split('/\s+/', $lineText) ?: [];
            $step = min(0.18, 0.86 / max(1, count($tokens)));
            $y = round(0.05 + ($lineIdx * $lineHeight), 4);
            $lineWords = [];

            foreach ($tokens as $tokIdx => $token) {
                $word = new OcrWord(
                    text: $token,
                    confidence: $confidence,
                    bbox: (new BoundingBox(
                        x: round(0.07 + ($tokIdx * $step), 4),
                        y: $y,
                        w: round(max(0.02, $step * 0.88), 4),
                        h: round(max(0.015, $lineHeight * 0.78), 4),
                    ))->clamp(),
                );
                $lineWords[] = $word;
                $words[] = $word;
            }

            $lineBbox = $this->unionBboxes(array_map(static fn (OcrWord $w): BoundingBox => $w->bbox, $lineWords));
            $lines[] = new OcrLine(
                text: $lineText,
                confidence: $confidence,
                bbox: $lineBbox,
                words: $lineWords,
            );
        }

        $blockBbox = $this->unionBboxes(array_map(static fn (OcrLine $l): BoundingBox => $l->bbox, $lines));

        return new OcrPageResult(
            pageNumber: 1,
            widthPx: 0,
            heightPx: 0,
            sourceType: PageSourceType::OcrImage,
            isBlankCandidate: false,
            averageConfidence: $confidence,
            blocks: [
                new OcrBlock(
                    text: implode("\n", $nonEmpty),
                    confidence: $confidence,
                    bbox: $blockBbox,
                    lines: $lines,
                ),
            ],
            lines: $lines,
            words: $words,
        );
    }

    private function readInputBytes(string $path): string
    {
        if (! $this->isReadableFile($path)) {
            throw new OcrException(
                message: 'Input document could not be read for remote OCR upload.',
                errorCode: 'remote_http_input_unreadable',
                httpStatus: 422,
                context: ['driver' => 'remote_http'],
            );
        }

        $bytes = @file_get_contents($path);
        if (! is_string($bytes) || $bytes === '') {
            throw new OcrException(
                message: 'Input document is empty or unreadable.',
                errorCode: 'remote_http_input_unreadable',
                httpStatus: 422,
                context: ['driver' => 'remote_http'],
            );
        }

        return $bytes;
    }

    private function requireEndpoint(): string
    {
        if ($this->endpoint === null || ! $this->hasValidHttpScheme($this->endpoint)) {
            throw new OcrException(
                message: 'Remote HTTP OCR driver requires a valid http or https endpoint URL.',
                errorCode: 'remote_http_misconfigured',
                httpStatus: 500,
                context: ['driver' => 'remote_http'],
            );
        }

        return $this->endpoint;
    }

    private function resolveBreaker(): ?CircuitBreaker
    {
        if ($this->circuitBreaker !== null) {
            return $this->circuitBreaker;
        }

        if ($this->resolvedBreaker !== null) {
            return $this->resolvedBreaker;
        }

        $factory = $this->cacheFactory;
        if ($factory === null) {
            $container = Container::getInstance();
            if ($container->bound(CacheFactory::class)) {
                $factory = $container->make(CacheFactory::class);
            }
        }

        if ($factory === null) {
            return null;
        }

        $store = function_exists('config') ? config('ocr.workspace.cache_store') : null;
        $prefix = function_exists('config') ? config('ocr.workspace.cache_prefix', 'anagnosis') : 'anagnosis';

        $this->resolvedBreaker = new CircuitBreaker(
            cache: $factory->store(is_string($store) && $store !== '' ? $store : null),
            failureThreshold: $this->circuitFailureThreshold,
            cooldownSeconds: $this->circuitCooldownSeconds,
            prefix: is_string($prefix) && $prefix !== '' ? $prefix : 'anagnosis',
        );

        return $this->resolvedBreaker;
    }

    private function hasValidHttpScheme(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }

    private function hasSameOrigin(string $baseUrl, string $candidateUrl): bool
    {
        if (
            str_contains($baseUrl, '\\')
            || str_contains($candidateUrl, '\\')
            || preg_match('/[\x00-\x1f\x7f]/', $baseUrl) === 1
            || preg_match('/[\x00-\x1f\x7f]/', $candidateUrl) === 1
            || filter_var($candidateUrl, FILTER_VALIDATE_URL) === false
        ) {
            return false;
        }

        if (! $this->hasValidHttpScheme($baseUrl) || ! $this->hasValidHttpScheme($candidateUrl)) {
            return false;
        }

        $baseParts = parse_url($baseUrl);
        $candParts = parse_url($candidateUrl);
        if (! is_array($baseParts) || ! is_array($candParts)) {
            return false;
        }

        if (
            array_key_exists('user', $baseParts)
            || array_key_exists('pass', $baseParts)
            || array_key_exists('user', $candParts)
            || array_key_exists('pass', $candParts)
        ) {
            return false;
        }

        $baseScheme = strtolower((string) ($baseParts['scheme'] ?? ''));
        $candScheme = strtolower((string) ($candParts['scheme'] ?? ''));
        $baseHost = strtolower((string) ($baseParts['host'] ?? ''));
        $candHost = strtolower((string) ($candParts['host'] ?? ''));
        $basePort = (int) ($baseParts['port'] ?? ($baseScheme === 'https' ? 443 : 80));
        $candPort = (int) ($candParts['port'] ?? ($candScheme === 'https' ? 443 : 80));

        return $baseScheme === $candScheme && $baseHost === $candHost && $basePort === $candPort;
    }

    private function sanitizeMessage(string $message): string
    {
        $sanitized = $message;

        if ($this->token !== null && $this->token !== '') {
            $sanitized = str_replace($this->token, LogRedactor::REDACTED, $sanitized);
        }

        $sanitized = (string) preg_replace('/:\/\/[^\/@\s]+@/', '://'.LogRedactor::REDACTED.'@', $sanitized);
        $sanitized = $this->logRedactor->redactString($sanitized);

        return mb_strlen($sanitized, 'UTF-8') > 400
            ? mb_substr($sanitized, 0, 400, 'UTF-8').'...'
            : $sanitized;
    }

    /**
     * @param  list<BoundingBox>  $boxes
     */
    private function unionBboxes(array $boxes): BoundingBox
    {
        $union = $boxes[0];
        for ($i = 1, $count = count($boxes); $i < $count; $i++) {
            $union = $union->union($boxes[$i]);
        }

        return $union;
    }

    /**
     * @return list<string>
     */
    private function supportedMimeTypes(): array
    {
        if (! function_exists('config')) {
            return self::DEFAULT_MIME_TYPES;
        }

        $configured = config('ocr.security.allowed_mime_types', self::DEFAULT_MIME_TYPES);
        if (! is_array($configured)) {
            return self::DEFAULT_MIME_TYPES;
        }

        $mimes = [];
        foreach ($configured as $mime) {
            if (is_string($mime) && trim($mime) !== '') {
                $mimes[] = trim($mime);
            }
        }

        return $mimes !== [] ? array_values(array_unique($mimes)) : self::DEFAULT_MIME_TYPES;
    }

    private function isReadableFile(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return is_readable($path);
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function mergeWithConfig(#[\SensitiveParameter] array $overrides): array
    {
        $base = [];
        if (function_exists('config')) {
            $raw = config('ocr.drivers.remote_http', []);
            if (is_array($raw)) {
                foreach ($raw as $key => $value) {
                    if (is_string($key)) {
                        $base[$key] = $value;
                    }
                }
            }
        }

        foreach ($overrides as $key => $value) {
            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $input): array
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
     * @param  array<array-key, mixed>  $config
     */
    private static function configString(#[\SensitiveParameter] array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private static function configInt(array $config, string $key, int $default): int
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
}
