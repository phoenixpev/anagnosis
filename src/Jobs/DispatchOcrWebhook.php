<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\WebhookSigner;

/**
 * Queued outbound webhook delivery job with HMAC-SHA256 signing, strict SSRF
 * protections, redirect blocking, exponential backoff, and redacted telemetry.
 *
 * @api
 */
final class DispatchOcrWebhook implements ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 3;

    public int $timeout = 30;

    public readonly string $deliveryId;

    /** @var list<string> */
    private const array BLOCKED_HOST_SUFFIXES = [
        '.localhost',
        '.local',
        '.internal',
    ];

    /** @var list<string> */
    private const array BLOCKED_EXACT_HOSTS = [
        'localhost',
        'metadata',
        'metadata.google.internal',
    ];

    private const int MAX_RESPONSE_BYTES = 4096;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $url,
        public readonly string $event,
        public readonly array $payload,
        #[\SensitiveParameter] private readonly ?string $encryptedSecret = null,
        ?string $deliveryId = null,
    ) {
        $this->deliveryId = $deliveryId !== null && $deliveryId !== ''
            ? $deliveryId
            : (string) Str::uuid();

        $rawMaxRetries = function_exists('app') && app()->bound('config') ? config('ocr.webhooks.max_retries', 3) : 3;
        $this->maxExceptions = is_int($rawMaxRetries) || is_numeric($rawMaxRetries) ? max(1, (int) $rawMaxRetries) : 3;

        $queueName = function_exists('app') && app()->bound('config') ? config('ocr.queues.queue', 'ocr') : 'ocr';
        $this->onQueue(is_string($queueName) && $queueName !== '' ? $queueName : 'ocr');

        $connection = function_exists('app') && app()->bound('config') ? config('ocr.queues.connection') : null;
        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection);
        }
    }

    /**
     * Construct a webhook job encrypting the signing secret before queue serialization.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function forEndpoint(
        string $url,
        string $event,
        array $payload,
        #[\SensitiveParameter] ?string $secret = null,
        ?string $deliveryId = null,
    ): self {
        $encryptedSecret = $secret !== null && $secret !== ''
            ? Crypt::encryptString($secret)
            : null;
        $resolvedDeliveryId = $deliveryId !== null && $deliveryId !== ''
            ? $deliveryId
            : (string) Str::uuid();

        return new self(
            url: $url,
            event: $event,
            payload: $payload,
            encryptedSecret: $encryptedSecret,
            deliveryId: $resolvedDeliveryId,
        );
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    /**
     * Exponential retry delays with bounded random jitter.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        $jittered = [];
        foreach ([10, 60, 300] as $seconds) {
            $maxJitter = max(1, (int) floor($seconds * 0.2));
            $jittered[] = $seconds + random_int(0, $maxJitter);
        }

        return $jittered;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            new RateLimited('ocr'),
        ];
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return [
            'ocr',
            'webhook',
            "event:{$this->event}",
            "delivery:{$this->deliveryId}",
        ];
    }

    public function handle(WebhookSigner $signer = new WebhookSigner): void
    {
        $startedAt = hrtime(true);
        $deliveryId = $this->deliveryId;

        try {
            $target = self::validateTargetUrl($this->url, $this->allowInsecureLocal());
        } catch (OcrException $e) {
            $this->logFailure(
                deliveryId: $deliveryId,
                errorCode: $e->errorCode,
                detail: $e->getMessage(),
                secret: null,
                latencyMs: self::elapsedMs($startedAt),
                terminal: true,
            );
            $this->fail($e);

            return;
        }

        $secret = $this->resolveSigningSecret();
        if ($secret === null || $secret === '') {
            $exception = new OcrException(
                message: 'Webhook signing secret is not configured.',
                errorCode: 'webhook_secret_missing',
                httpStatus: 500,
                context: ['delivery_id' => $deliveryId, 'event' => $this->event],
            );
            $this->logFailure(
                deliveryId: $deliveryId,
                errorCode: $exception->errorCode,
                detail: $exception->getMessage(),
                secret: null,
                latencyMs: self::elapsedMs($startedAt),
                terminal: true,
            );
            $this->fail($exception);

            return;
        }

        $timestamp = time();
        $rawBody = json_encode([
            'id' => $deliveryId,
            'event' => $this->event,
            'timestamp' => $timestamp,
            'data' => $this->payload,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $signature = $signer->sign($rawBody, $secret, $timestamp);

        $options = [];
        $curlOptions = [];
        if ($target['resolved_ips'] !== [] && filter_var($target['host'], FILTER_VALIDATE_IP) === false) {
            if (! defined('CURLOPT_RESOLVE')) {
                $exception = self::ssrfException('Webhook DNS pinning requires CURLOPT_RESOLVE.');
                $this->logFailure(
                    deliveryId: $deliveryId,
                    errorCode: $exception->errorCode,
                    detail: $exception->getMessage(),
                    secret: $secret,
                    latencyMs: self::elapsedMs($startedAt),
                    terminal: true,
                );
                $this->fail($exception);

                return;
            }

            $formattedIps = array_map(
                static fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip,
                $target['resolved_ips'],
            );
            $curlOptions[CURLOPT_RESOLVE] = [
                "{$target['host']}:{$target['port']}:".implode(',', $formattedIps),
            ];
        }

        $capturedBytes = 0;
        $bodyCapExceeded = false;
        $cappedHttpStatus = null;
        if (defined('CURLOPT_WRITEFUNCTION')) {
            $curlOptions[CURLOPT_WRITEFUNCTION] = static function (mixed $ch, string $chunk) use (
                &$capturedBytes,
                &$bodyCapExceeded,
                &$cappedHttpStatus,
            ): int {
                $length = strlen($chunk);
                $capturedBytes += $length;
                if ($capturedBytes > self::MAX_RESPONSE_BYTES) {
                    $bodyCapExceeded = true;
                    if ($ch instanceof \CurlHandle && defined('CURLINFO_RESPONSE_CODE')) {
                        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                        $cappedHttpStatus = is_int($code) && $code > 0 ? $code : null;
                    }

                    return 0;
                }

                return $length;
            };
        }

        if ($curlOptions !== []) {
            $options['curl'] = $curlOptions;
        }

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                WebhookSigner::SIGNATURE_HEADER => $signature,
                'X-Anagnosis-Event' => $this->event,
                'X-Anagnosis-Delivery' => $deliveryId,
            ])
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(15)
                ->withOptions($options)
                ->withBody($rawBody, 'application/json')
                ->post($target['url']);
        } catch (\Throwable $e) {
            if ($bodyCapExceeded && $cappedHttpStatus !== null) {
                $this->handleHttpStatus(
                    status: $cappedHttpStatus,
                    deliveryId: $deliveryId,
                    targetUrl: $target['url'],
                    secret: $secret,
                    latencyMs: self::elapsedMs($startedAt),
                );

                return;
            }

            $this->logFailure(
                deliveryId: $deliveryId,
                errorCode: 'webhook_transport_error',
                detail: $e->getMessage(),
                secret: $secret,
                exceptionClass: $e::class,
                latencyMs: self::elapsedMs($startedAt),
                terminal: false,
            );

            throw new OcrException(
                message: 'Webhook delivery failed due to a transport error.',
                errorCode: 'webhook_transport_error',
                httpStatus: 502,
                context: [
                    'delivery_id' => $deliveryId,
                    'event' => $this->event,
                    'target_origin' => self::safeTargetOrigin($target['url']),
                ],
            );
        }

        $this->handleHttpStatus(
            status: $response->status(),
            deliveryId: $deliveryId,
            targetUrl: $target['url'],
            secret: $secret,
            latencyMs: self::elapsedMs($startedAt),
        );
    }

    public function failed(\Throwable $e): void
    {
        $secret = null;
        try {
            $secret = $this->resolveSigningSecret();
        } catch (\Throwable) {
            // Never mask terminal failure logging when secret decryption fails.
        }

        $this->logFailure(
            deliveryId: $this->deliveryId,
            errorCode: $e instanceof OcrException ? $e->errorCode : 'webhook_job_failed',
            detail: $e->getMessage(),
            secret: $secret,
            exceptionClass: $e::class,
            terminal: true,
            eventName: 'anagnosis.webhook_delivery_exhausted',
            level: 'error',
        );
    }

    /**
     * Prevent encrypted secrets, payload PII, and URL query strings from leaking in dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'url' => self::safeTargetOrigin($this->url),
            'event' => $this->event,
            'deliveryId' => $this->deliveryId,
            'payload' => LogRedactor::REDACTED,
            'encryptedSecret' => $this->encryptedSecret !== null ? LogRedactor::REDACTED : null,
        ];
    }

    /**
     * Validate a webhook URL against scheme, host, and SSRF IP restrictions.
     *
     * Private, loopback, link-local, multicast, CGNAT, and reserved IPs are always
     * rejected regardless of environment. Plain HTTP is rejected outside local/testing.
     *
     * @return array{url: string, host: string, port: int, resolved_ips: list<string>}
     */
    public static function validateTargetUrl(string $url, bool $allowInsecureLocal = false): array
    {
        $trimmed = trim($url);

        if (
            $trimmed === ''
            || str_contains($trimmed, '\\')
            || preg_match('/[\x00-\x1f\x7f\s]/', $trimmed) === 1
            || filter_var($trimmed, FILTER_VALIDATE_URL) === false
        ) {
            throw self::ssrfException('Webhook URL is invalid.');
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            throw self::ssrfException('Webhook URL could not be parsed.');
        }

        if (array_key_exists('user', $parts) || array_key_exists('pass', $parts)) {
            throw self::ssrfException('Webhook URL must not contain embedded credentials.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowedSchemes = $allowInsecureLocal ? ['https', 'http'] : ['https'];
        if (! in_array($scheme, $allowedSchemes, true)) {
            throw self::ssrfException('Webhook URL must use HTTPS.');
        }

        $rawHost = (string) ($parts['host'] ?? '');
        $host = strtolower(trim($rawHost, '[]'));
        if (
            $host === ''
            || str_contains($host, '%')
            || str_starts_with($host, '.')
            || str_ends_with($host, '.')
            || str_contains($host, '..')
        ) {
            throw self::ssrfException('Webhook URL host is invalid.');
        }

        if (in_array($host, self::BLOCKED_EXACT_HOSTS, true)) {
            throw self::ssrfException('Webhook URL host is blocked.');
        }

        foreach (self::BLOCKED_HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw self::ssrfException('Webhook URL host is blocked.');
            }
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw self::ssrfException('Webhook URL port is invalid.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isDisallowedIp($host)) {
                throw self::ssrfException('Webhook URL IP is blocked.');
            }

            return [
                'url' => $trimmed,
                'host' => $host,
                'port' => $port,
                'resolved_ips' => [$host],
            ];
        }

        // Reject decimal/hex/octal numeric IPv4 shorthand forms.
        if (preg_match('/^(?:0x[0-9a-f]+|\d+)(?:\.(?:0x[0-9a-f]+|\d+))*$/i', $host) === 1) {
            throw self::ssrfException('Webhook URL uses a disallowed numeric host format.');
        }

        $resolvedIps = self::resolveHostIps($host);
        if ($resolvedIps === []) {
            throw self::ssrfException('Webhook URL host could not be resolved.');
        }

        foreach ($resolvedIps as $ip) {
            if (self::isDisallowedIp($ip)) {
                throw self::ssrfException('Webhook URL resolves to a blocked IP.');
            }
        }

        return [
            'url' => $trimmed,
            'host' => $host,
            'port' => $port,
            'resolved_ips' => $resolvedIps,
        ];
    }

    public static function isDisallowedIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        $packed = @inet_pton($ip);
        if (! is_string($packed)) {
            return true;
        }

        if (strlen($packed) === 4) {
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            $b2 = ord($packed[2]);

            if (
                $b0 === 0
                || $b0 === 10
                || $b0 === 127
                || ($b0 === 100 && $b1 >= 64 && $b1 <= 127)
                || ($b0 === 169 && $b1 === 254)
                || ($b0 === 172 && $b1 >= 16 && $b1 <= 31)
                || ($b0 === 192 && $b1 === 0 && $b2 === 0) // IETF protocol assignments 192.0.0.0/24
                || ($b0 === 192 && $b1 === 0 && $b2 === 2) // TEST-NET-1 192.0.2.0/24
                || ($b0 === 192 && $b1 === 168)
                || ($b0 === 198 && ($b1 === 18 || $b1 === 19)) // Benchmarking 198.18.0.0/15
                || ($b0 === 198 && $b1 === 51 && $b2 === 100) // TEST-NET-2 198.51.100.0/24
                || ($b0 === 203 && $b1 === 0 && $b2 === 113) // TEST-NET-3 203.0.113.0/24
                || $b0 >= 224
            ) {
                return true;
            }

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        if (strlen($packed) === 16) {
            if ($packed === str_repeat("\x00", 16) || $packed === str_repeat("\x00", 15)."\x01") {
                return true;
            }

            // IPv4-translated prefix (::ffff:0:0:0/96, RFC 2765).
            if (substr($packed, 0, 12) === str_repeat("\x00", 8)."\xff\xff\x00\x00") {
                return true;
            }

            // NAT64 local-use prefix (64:ff9b:1::/48, RFC 8215).
            if (substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01") {
                return true;
            }

            // IPv4-mapped (::ffff:a.b.c.d) and IPv4-compatible (::a.b.c.d) IPv6.
            if (
                substr($packed, 0, 12) === str_repeat("\x00", 10)."\xff\xff"
                || substr($packed, 0, 12) === str_repeat("\x00", 12)
            ) {
                $embedded = @inet_ntop(substr($packed, 12, 4));

                return ! is_string($embedded) || self::isDisallowedIp($embedded);
            }

            // NAT64 well-known prefix (64:ff9b::/96).
            if (substr($packed, 0, 12) === "\x00\x64\xff\x9b".str_repeat("\x00", 8)) {
                $embedded = @inet_ntop(substr($packed, 12, 4));

                return ! is_string($embedded) || self::isDisallowedIp($embedded);
            }

            // Discard-only prefix (100::/64, RFC 6666) and benchmarking (2001:2::/48, RFC 5180).
            if (
                substr($packed, 0, 8) === "\x01\x00\x00\x00\x00\x00\x00\x00"
                || substr($packed, 0, 6) === "\x20\x01\x00\x02\x00\x00"
            ) {
                return true;
            }

            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            $b2 = ord($packed[2]);
            $b3 = ord($packed[3]);

            if (
                ($b0 & 0xFE) === 0xFC // Unique local fc00::/7
                || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) // Link-local fe80::/10
                || ($b0 === 0xFE && ($b1 & 0xC0) === 0xC0) // Site-local fec0::/10
                || $b0 === 0xFF // Multicast ff00::/8
                || ($b0 === 0x20 && $b1 === 0x02) // 6to4 2002::/16
                || ($b0 === 0x20 && $b1 === 0x01 && $b2 === 0x00 && $b3 === 0x00) // Teredo 2001:0000::/32
                || ($b0 === 0x20 && $b1 === 0x01 && $b2 === 0x00 && ($b3 & 0xF0) === 0x10) // ORCHID 2001:10::/28
                || ($b0 === 0x20 && $b1 === 0x01 && $b2 === 0x00 && ($b3 & 0xF0) === 0x20) // ORCHIDv2 2001:20::/28
                || ($b0 === 0x20 && $b1 === 0x01 && $b2 === 0x0D && $b3 === 0xB8) // Documentation 2001:db8::/32
                || ($b0 === 0x3F && $b1 === 0xFF && ($b2 & 0xF0) === 0x00) // Documentation 3fff::/20
            ) {
                return true;
            }

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function resolveHostIps(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                if (is_string($record['ip'] ?? null) && $record['ip'] !== '') {
                    $ips[] = $record['ip'];
                }
                if (is_string($record['ipv6'] ?? null) && $record['ipv6'] !== '') {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $ipv4s = @gethostbynamel($host);
            if (is_array($ipv4s)) {
                foreach ($ipv4s as $ipv4) {
                    if ($ipv4 !== '') {
                        $ips[] = $ipv4;
                    }
                }
            }
        }

        $ipv4 = [];
        $ipv6 = [];
        foreach (array_values(array_unique($ips)) as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ipv4[] = $ip;
            } else {
                $ipv6[] = $ip;
            }
        }

        return [...$ipv4, ...$ipv6];
    }

    private function handleHttpStatus(
        int $status,
        string $deliveryId,
        string $targetUrl,
        #[\SensitiveParameter] string $secret,
        int $latencyMs,
    ): void {
        if ($status >= 200 && $status < 300) {
            return;
        }

        $isRedirect = $status >= 300 && $status < 400;
        $isPermanentClientError = $status >= 400 && $status < 500 && $status !== 408 && $status !== 429;
        $terminal = $isRedirect || $isPermanentClientError;
        $errorCode = $isRedirect ? 'webhook_redirect_blocked' : 'webhook_delivery_failed';

        $this->logFailure(
            deliveryId: $deliveryId,
            errorCode: $errorCode,
            detail: "Webhook endpoint returned HTTP {$status}.",
            secret: $secret,
            httpStatus: $status,
            latencyMs: $latencyMs,
            terminal: $terminal,
        );

        $exception = new OcrException(
            message: "Webhook delivery failed with HTTP {$status}.",
            errorCode: $errorCode,
            httpStatus: 502,
            context: [
                'delivery_id' => $deliveryId,
                'event' => $this->event,
                'target_origin' => self::safeTargetOrigin($targetUrl),
                'upstream_status' => $status,
            ],
        );

        if ($terminal) {
            $this->fail($exception);

            return;
        }

        throw $exception;
    }

    private function resolveSigningSecret(): ?string
    {
        if ($this->encryptedSecret !== null && $this->encryptedSecret !== '') {
            return Crypt::decryptString($this->encryptedSecret);
        }

        if (! function_exists('app') || ! app()->bound('config')) {
            return null;
        }

        $configured = config('ocr.webhooks.signing_secret');

        return is_string($configured) && $configured !== '' ? $configured : null;
    }

    private function allowInsecureLocal(): bool
    {
        if (! function_exists('app') || ! app()->bound('env')) {
            return false;
        }

        return app()->environment(['local', 'testing']);
    }

    private function logFailure(
        string $deliveryId,
        string $errorCode,
        string $detail,
        #[\SensitiveParameter] ?string $secret,
        ?int $httpStatus = null,
        ?string $exceptionClass = null,
        ?int $latencyMs = null,
        bool $terminal = false,
        string $eventName = 'anagnosis.webhook_delivery_failed',
        string $level = 'warning',
    ): void {
        try {
            $redactor = new LogRedactor;
            $safeOrigin = self::safeTargetOrigin($this->url);
            $sanitizedDetail = $detail;
            if ($secret !== null && $secret !== '') {
                $sanitizedDetail = str_replace($secret, LogRedactor::REDACTED, $sanitizedDetail);
            }
            $sanitizedDetail = $this->scrubUrlFromDetail($sanitizedDetail, $this->url, $safeOrigin);

            $context = $redactor->redact(array_filter([
                'delivery_id' => $deliveryId,
                'event' => $this->event,
                'target_origin' => $safeOrigin,
                'error_code' => $errorCode,
                'http_status' => $httpStatus,
                'exception' => $exceptionClass,
                'attempt' => $this->attempts(),
                'max_tries' => $this->maxExceptions,
                'latency_ms' => $latencyMs,
                'terminal' => $terminal,
                'detail' => $sanitizedDetail,
            ], static fn (mixed $v): bool => $v !== null));

            $channel = function_exists('app') && app()->bound('config') ? config('ocr.security.log_channel') : null;
            if (is_string($channel) && $channel !== '') {
                $level === 'error'
                    ? Log::channel($channel)->error($eventName, $context)
                    : Log::channel($channel)->warning($eventName, $context);
            } else {
                $level === 'error'
                    ? Log::error($eventName, $context)
                    : Log::warning($eventName, $context);
            }
        } catch (\Throwable) {
            // Never let logging failures mask webhook delivery errors.
        }
    }

    private function scrubUrlFromDetail(string $detail, string $rawUrl, string $safeOrigin): string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return $detail;
        }

        $sanitized = str_replace([$rawUrl, $trimmed], $safeOrigin, $detail);

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return $sanitized;
        }

        $fragmentPos = strpos($trimmed, '#');
        if ($fragmentPos !== false) {
            $withoutFragment = substr($trimmed, 0, $fragmentPos);
            if ($withoutFragment !== '') {
                $sanitized = str_replace($withoutFragment, $safeOrigin, $sanitized);
            }
        }

        $host = is_string($parts['host'] ?? null) ? $parts['host'] : '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = is_string($parts['path'] ?? null) ? $parts['path'] : '';
        $query = is_string($parts['query'] ?? null) && $parts['query'] !== '' ? '?'.$parts['query'] : '';
        $pathAndQuery = $path.$query;

        if ($host !== '' && $pathAndQuery !== '') {
            $sanitized = str_replace($host.$port.$pathAndQuery, $host.$port, $sanitized);
            $sanitized = str_replace($host.$pathAndQuery, $host, $sanitized);
        }

        if ($pathAndQuery !== '' && strlen($pathAndQuery) > 1) {
            $sanitized = str_replace($pathAndQuery, '[REDACTED_PATH]', $sanitized);
        }

        if ($query !== '') {
            $sanitized = str_replace($query, '', $sanitized);
        }

        return $sanitized;
    }

    private static function elapsedMs(int $startedAt): int
    {
        return (int) max(0, round((hrtime(true) - $startedAt) / 1_000_000.0));
    }

    private static function safeTargetOrigin(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return '[invalid_url]';
        }

        $scheme = is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : '';
        $host = is_string($parts['host'] ?? null) ? strtolower($parts['host']) : '';
        if ($scheme === '' || $host === '') {
            return '[invalid_url]';
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return "{$scheme}://{$host}{$port}";
    }

    private static function ssrfException(string $message): OcrException
    {
        return new OcrException(
            message: $message,
            errorCode: 'webhook_ssrf_blocked',
            httpStatus: 422,
        );
    }
}
