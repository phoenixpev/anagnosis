<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Phoenixpev\Anagnosis\Exceptions\AiQuotaExceededException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

/**
 * Cache-backed atomic daily per-user token and request quota guard.
 *
 * Uses hashed user identifiers in UTC-bucketed keys and coordinates updates
 * via cache locks plus atomic `add()`/`increment()` to avoid race conditions.
 *
 * @api
 */
final class AiQuotaGuard
{
    private const int LOCK_TTL_SECONDS = 10;

    private const int LOCK_WAIT_SECONDS = 5;

    /** @var (\Closure(): \DateTimeInterface)|null */
    private readonly ?\Closure $clock;

    /**
     * @param  (\Closure(): \DateTimeInterface)|null  $clock
     */
    public function __construct(
        private readonly ?CacheRepository $cache = null,
        private readonly ?int $dailyTokenLimit = null,
        private readonly ?int $dailyRequestLimit = null,
        private readonly ?string $prefix = null,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock;
    }

    /**
     * Verify that the user has sufficient remaining daily request and token quota.
     *
     * @throws AiQuotaExceededException
     * @throws OcrException
     */
    public function check(
        Authenticatable|string|int|null $user,
        int $estimatedTokens = 0,
        int $requests = 1,
    ): void {
        $userId = $this->resolveUserId($user);
        $tokenLimit = $this->resolveLimit($this->dailyTokenLimit, 'ocr.ai.quotas.daily_tokens_per_user');
        $requestLimit = $this->resolveLimit($this->dailyRequestLimit, 'ocr.ai.quotas.daily_requests_per_user');

        if ($userId === null || ($tokenLimit === null && $requestLimit === null)) {
            return;
        }

        $repository = $this->resolveCache();
        if ($repository === null) {
            return;
        }

        $bucket = $this->windowBucket($userId);
        $safeTokens = max(0, $estimatedTokens);
        $safeRequests = max(0, $requests);

        $this->withLock($repository, $bucket['lock_key'], function () use ($repository, $bucket, $tokenLimit, $requestLimit, $safeTokens, $safeRequests): void {
            $requestsUsed = $this->readCounter($repository, $bucket['requests_key']);
            $tokensUsed = $this->readCounter($repository, $bucket['tokens_key']);

            if ($requestLimit !== null && ($requestsUsed + $safeRequests) > $requestLimit) {
                throw new AiQuotaExceededException(
                    message: 'Daily AI request quota reached.',
                    quotaType: 'requests',
                    limit: $requestLimit,
                    context: [
                        'used' => $requestsUsed,
                        'remaining' => max(0, $requestLimit - $requestsUsed),
                        'resets_at' => $bucket['resets_at'],
                    ],
                );
            }

            if ($tokenLimit !== null && ($tokensUsed + $safeTokens) > $tokenLimit) {
                throw new AiQuotaExceededException(
                    message: 'Daily AI token quota reached.',
                    quotaType: 'tokens',
                    limit: $tokenLimit,
                    context: [
                        'used' => $tokensUsed,
                        'remaining' => max(0, $tokenLimit - $tokensUsed),
                        'resets_at' => $bucket['resets_at'],
                    ],
                );
            }
        });
    }

    /**
     * Atomically record consumed tokens and requests for the user's current UTC day.
     *
     * @return array{
     *     date: string,
     *     resets_at: string,
     *     tokens_used: int,
     *     tokens_limit: ?int,
     *     tokens_remaining: ?int,
     *     requests_used: int,
     *     requests_limit: ?int,
     *     requests_remaining: ?int
     * }
     *
     * @throws OcrException
     */
    public function recordUsage(
        Authenticatable|string|int|null $user,
        int $tokens,
        int $requests = 1,
    ): array {
        $userId = $this->resolveUserId($user);
        $tokenLimit = $this->resolveLimit($this->dailyTokenLimit, 'ocr.ai.quotas.daily_tokens_per_user');
        $requestLimit = $this->resolveLimit($this->dailyRequestLimit, 'ocr.ai.quotas.daily_requests_per_user');
        $now = $this->nowUtc();
        $date = $now->format('Y-m-d');
        $resetsAt = $now->startOfDay()->addDay()->toIso8601String();

        if ($userId === null) {
            return $this->formatSnapshot($date, $resetsAt, 0, $tokenLimit, 0, $requestLimit);
        }

        $repository = $this->resolveCache();
        if ($repository === null) {
            return $this->formatSnapshot($date, $resetsAt, 0, $tokenLimit, 0, $requestLimit);
        }

        $bucket = $this->windowBucket($userId);
        $safeTokens = max(0, $tokens);
        $safeRequests = max(0, $requests);

        if ($safeTokens === 0 && $safeRequests === 0) {
            return $this->formatSnapshot(
                $bucket['date'],
                $bucket['resets_at'],
                $this->readCounter($repository, $bucket['tokens_key']),
                $tokenLimit,
                $this->readCounter($repository, $bucket['requests_key']),
                $requestLimit,
            );
        }

        return $this->withLock($repository, $bucket['lock_key'], function () use ($repository, $bucket, $safeTokens, $safeRequests, $tokenLimit, $requestLimit): array {
            $tokensUsed = $safeTokens > 0
                ? $this->incrementCounter($repository, $bucket['tokens_key'], $safeTokens, $bucket['ttl_seconds'])
                : $this->readCounter($repository, $bucket['tokens_key']);

            $requestsUsed = $safeRequests > 0
                ? $this->incrementCounter($repository, $bucket['requests_key'], $safeRequests, $bucket['ttl_seconds'])
                : $this->readCounter($repository, $bucket['requests_key']);

            return $this->formatSnapshot(
                $bucket['date'],
                $bucket['resets_at'],
                $tokensUsed,
                $tokenLimit,
                $requestsUsed,
                $requestLimit,
            );
        });
    }

    /**
     * Return current usage and remaining quota counts for the user's UTC day.
     *
     * @return array{
     *     date: string,
     *     resets_at: string,
     *     tokens_used: int,
     *     tokens_limit: ?int,
     *     tokens_remaining: ?int,
     *     requests_used: int,
     *     requests_limit: ?int,
     *     requests_remaining: ?int
     * }
     */
    public function remaining(Authenticatable|string|int|null $user): array
    {
        $userId = $this->resolveUserId($user);
        $tokenLimit = $this->resolveLimit($this->dailyTokenLimit, 'ocr.ai.quotas.daily_tokens_per_user');
        $requestLimit = $this->resolveLimit($this->dailyRequestLimit, 'ocr.ai.quotas.daily_requests_per_user');
        $now = $this->nowUtc();
        $date = $now->format('Y-m-d');
        $resetsAt = $now->startOfDay()->addDay()->toIso8601String();

        if ($userId === null) {
            return $this->formatSnapshot($date, $resetsAt, 0, $tokenLimit, 0, $requestLimit);
        }

        $repository = $this->resolveCache();
        if ($repository === null) {
            return $this->formatSnapshot($date, $resetsAt, 0, $tokenLimit, 0, $requestLimit);
        }

        $bucket = $this->windowBucket($userId);

        return $this->formatSnapshot(
            $bucket['date'],
            $bucket['resets_at'],
            $this->readCounter($repository, $bucket['tokens_key']),
            $tokenLimit,
            $this->readCounter($repository, $bucket['requests_key']),
            $requestLimit,
        );
    }

    /**
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $callback
     * @return TReturn
     *
     * @throws OcrException
     */
    private function withLock(CacheRepository $repository, string $lockKey, \Closure $callback): mixed
    {
        $store = $repository->getStore();
        if (! $store instanceof LockProvider) {
            return $callback();
        }

        $lock = $store->lock($lockKey, self::LOCK_TTL_SECONDS);

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException $e) {
            throw new OcrException(
                message: 'AI quota service is temporarily busy. Please retry.',
                errorCode: 'ai_quota_lock_timeout',
                httpStatus: 503,
                previous: $e,
            );
        }

        try {
            return $callback();
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // Best-effort release; lock TTL guarantees eventual expiry.
            }
        }
    }

    private function incrementCounter(CacheRepository $repository, string $key, int $amount, int $ttlSeconds): int
    {
        $repository->add($key, 0, $ttlSeconds);
        $incremented = $repository->increment($key, $amount);

        if (is_int($incremented)) {
            return $incremented;
        }

        $next = $this->readCounter($repository, $key) + $amount;
        $repository->put($key, $next, $ttlSeconds);

        return $next;
    }

    private function readCounter(CacheRepository $repository, string $key): int
    {
        $value = $repository->get($key, 0);

        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }

    /**
     * @return array{
     *     date: string,
     *     resets_at: string,
     *     ttl_seconds: int,
     *     tokens_key: string,
     *     requests_key: string,
     *     lock_key: string
     * }
     */
    private function windowBucket(string $userId): array
    {
        $now = $this->nowUtc();
        $date = $now->format('Y-m-d');
        $resetsAt = $now->startOfDay()->addDay()->toIso8601String();
        $secondsSinceMidnight = ((int) $now->format('G') * 3600)
            + ((int) $now->format('i') * 60)
            + (int) $now->format('s');
        // Keep keys alive 60 seconds past UTC midnight to prevent boundary races.
        $ttlSeconds = max(60, 86460 - $secondsSinceMidnight);
        $prefix = $this->resolvePrefix();
        $userHash = hash('sha256', $userId);
        $base = "{$prefix}:ai_quota:{$date}:{$userHash}";

        return [
            'date' => $date,
            'resets_at' => $resetsAt,
            'ttl_seconds' => $ttlSeconds,
            'tokens_key' => $base.':tokens',
            'requests_key' => $base.':requests',
            'lock_key' => $base.':lock',
        ];
    }

    /**
     * @return array{
     *     date: string,
     *     resets_at: string,
     *     tokens_used: int,
     *     tokens_limit: ?int,
     *     tokens_remaining: ?int,
     *     requests_used: int,
     *     requests_limit: ?int,
     *     requests_remaining: ?int
     * }
     */
    private function formatSnapshot(
        string $date,
        string $resetsAt,
        int $tokensUsed,
        ?int $tokenLimit,
        int $requestsUsed,
        ?int $requestLimit,
    ): array {
        return [
            'date' => $date,
            'resets_at' => $resetsAt,
            'tokens_used' => $tokensUsed,
            'tokens_limit' => $tokenLimit,
            'tokens_remaining' => $tokenLimit !== null ? max(0, $tokenLimit - $tokensUsed) : null,
            'requests_used' => $requestsUsed,
            'requests_limit' => $requestLimit,
            'requests_remaining' => $requestLimit !== null ? max(0, $requestLimit - $requestsUsed) : null,
        ];
    }

    private function resolveUserId(Authenticatable|string|int|null $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $raw = $user instanceof Authenticatable ? $user->getAuthIdentifier() : $user;
        if (! is_string($raw) && ! is_int($raw)) {
            return null;
        }

        $trimmed = trim((string) $raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function resolveLimit(?int $override, string $configKey): ?int
    {
        if ($override !== null) {
            return $override >= 0 ? $override : null;
        }

        if (Facade::getFacadeApplication() === null) {
            return null;
        }

        try {
            $raw = config($configKey);
        } catch (\Throwable) {
            return null;
        }

        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_int($raw)) {
            return $raw >= 0 ? $raw : null;
        }

        if (is_string($raw) && is_numeric($raw)) {
            $parsed = (int) $raw;

            return $parsed >= 0 ? $parsed : null;
        }

        return null;
    }

    private function resolveCache(): ?CacheRepository
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        if (Facade::getFacadeApplication() === null) {
            return null;
        }

        try {
            $storeName = config('ocr.workspace.cache_store');

            return is_string($storeName) && trim($storeName) !== ''
                ? Cache::store(trim($storeName))
                : Cache::store();
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolvePrefix(): string
    {
        if ($this->prefix !== null && trim($this->prefix) !== '') {
            return trim($this->prefix);
        }

        if (Facade::getFacadeApplication() !== null) {
            try {
                $raw = config('ocr.workspace.cache_prefix');
                if (is_string($raw) && trim($raw) !== '') {
                    return trim($raw);
                }
            } catch (\Throwable) {
                // Fall back to default prefix when config is unavailable.
            }
        }

        return 'anagnosis';
    }

    private function nowUtc(): CarbonImmutable
    {
        if ($this->clock !== null) {
            return CarbonImmutable::instance(($this->clock)())->utc();
        }

        return CarbonImmutable::now('UTC');
    }
}
