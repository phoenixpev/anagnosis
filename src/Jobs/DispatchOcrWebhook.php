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

    public int $tries = 3;

    public int $maxExceptions = 3;

    public int $timeout = 30;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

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

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $url,
        public readonly string $event,
        public readonly array $payload,
        #[\SensitiveParameter] private readonly ?string $encryptedSecret = null,
        public readonly ?string $deliveryId = null,
    ) {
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

        return new self(
            url: $url,
            event: $event,
            payload: $payload,
            encryptedSecret: $encryptedSecret,
            deliveryId: $deliveryId,
        );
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
        $tags = [
            'ocr',
            'webhook',
            "event:{$this->event}",
        ];

        if ($this->deliveryId !== null && $this->deliveryId !== '') {
            $tags[] = "delivery:{$this->deliveryId}";
        }

        return $tags;
    }

    public function handle(WebhookSigner $signer = new WebhookSigner): void
    {
        $deliveryId = $this->deliveryId !== null && $this->deliveryId !== ''
            ? $this->deliveryId
            : (string) Str::uuid();
        $target = self::validateTargetUrl($this->url, $this->allowInsecureLocal());
        $secret = $this->resolveSigningSecret();

        if ($secret === null || $secret === '') {
            $this->logFailure(
                deliveryId: $deliveryId,
                errorCode: 'webhook_secret_missing',
                detail: 'Webhook signing secret is not configured.',
                secret: null,
            );

            throw new OcrException(
                message: 'Webhook signing secret is not configured.',
                errorCode: 'webhook_secret_missing',
                httpStatus: 500,
                context: ['delivery_id' => $deliveryId, 'event' => $this->event],
            );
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
        if ($target['resolved_ips'] !== [] && filter_var($target['host'], FILTER_VALIDATE_IP) === false && defined('CURLOPT_RESOLVE')) {
            $pinnedIp = $target['resolved_ips'][0];
            $formattedIp = str_contains($pinnedIp, ':') ? "[{$pinnedIp}]" : $pinnedIp;
            $options['curl'] = [
                CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$formattedIp}"],
            ];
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
            $this->logFailure(
                deliveryId: $deliveryId,
                errorCode: 'webhook_transport_error',
                detail: $e->getMessage(),
                secret: $secret,
                exceptionClass: $e::class,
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

        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $errorCode = $status >= 300 && $status < 400
            ? 'webhook_redirect_blocked'
            : 'webhook_delivery_failed';

        $this->logFailure(
            deliveryId: $deliveryId,
            errorCode: $errorCode,
            detail: "Webhook endpoint returned HTTP {$status}.",
            secret: $secret,
            httpStatus: $status,
        );

        throw new OcrException(
            message: "Webhook delivery failed with HTTP {$status}.",
            errorCode: $errorCode,
            httpStatus: 502,
            context: [
                'delivery_id' => $deliveryId,
                'event' => $this->event,
                'target_origin' => self::safeTargetOrigin($target['url']),
                'upstream_status' => $status,
            ],
        );
    }

    public function failed(\Throwable $e): void
    {
        $this->logFailure(
            deliveryId: $this->deliveryId,
            errorCode: $e instanceof OcrException ? $e->errorCode : 'webhook_job_failed',
            detail: $e->getMessage(),
            secret: null,
            exceptionClass: $e::class,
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
        if ($host === '' || str_contains($host, '%')) {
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

            if (
                $b0 === 0
                || $b0 === 10
                || $b0 === 127
                || ($b0 === 100 && $b1 >= 64 && $b1 <= 127)
                || ($b0 === 169 && $b1 === 254)
                || ($b0 === 172 && $b1 >= 16 && $b1 <= 31)
                || ($b0 === 192 && $b1 === 168)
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

        return array_values(array_unique($ips));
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
        ?string $deliveryId,
        string $errorCode,
        string $detail,
        #[\SensitiveParameter] ?string $secret,
        ?int $httpStatus = null,
        ?string $exceptionClass = null,
    ): void {
        try {
            $redactor = new LogRedactor;
            $sanitizedDetail = $detail;
            if ($secret !== null && $secret !== '') {
                $sanitizedDetail = str_replace($secret, LogRedactor::REDACTED, $sanitizedDetail);
            }

            $context = $redactor->redact(array_filter([
                'delivery_id' => $deliveryId,
                'event' => $this->event,
                'target_origin' => self::safeTargetOrigin($this->url),
                'error_code' => $errorCode,
                'http_status' => $httpStatus,
                'exception' => $exceptionClass,
                'detail' => $sanitizedDetail,
            ], static fn (mixed $v): bool => $v !== null));

            $channel = function_exists('app') && app()->bound('config') ? config('ocr.security.log_channel') : null;
            if (is_string($channel) && $channel !== '') {
                Log::channel($channel)->warning('anagnosis.webhook_delivery_failed', $context);
            } else {
                Log::warning('anagnosis.webhook_delivery_failed', $context);
            }
        } catch (\Throwable) {
            // Never let logging failures mask webhook delivery errors.
        }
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
