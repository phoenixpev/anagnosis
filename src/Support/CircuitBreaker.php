<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Support;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;

/**
 * Cache-backed circuit breaker with atomic failure window counting,
 * single-flight half-open probes via cache locks, and transition logging.
 *
 * Cache key format matches the workspace layout: `{prefix}:cb:{key}`.
 *
 * @api
 */
final class CircuitBreaker
{
    /** @var (\Closure(): int)|null */
    private readonly ?\Closure $clock;

    /**
     * @param  (\Closure(): int)|null  $clock
     */
    public function __construct(
        private readonly CacheRepository $cache,
        private readonly int $failureThreshold = 5,
        private readonly int $cooldownSeconds = 60,
        private readonly string $prefix = 'anagnosis',
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock;
    }

    public function isOpen(string $key): bool
    {
        $state = $this->readState($key);

        if ($state['opened_until'] === null) {
            return false;
        }

        return $this->now() < $state['opened_until'];
    }

    public function isClosed(string $key): bool
    {
        return ! $this->isOpen($key);
    }

    /**
     * Determine whether a request may proceed, allowing only a single concurrent
     * half-open probe when the cache store supports locks.
     */
    public function allowRequest(string $key): bool
    {
        $state = $this->state($key);

        if ($state['status'] === 'closed') {
            return true;
        }

        if ($state['status'] === 'open') {
            return false;
        }

        $store = $this->cache->getStore();
        if ($store instanceof LockProvider) {
            $probeTtl = max(5, min(30, $this->cooldownSeconds));
            $lock = $store->lock($this->probeLockKey($key), $probeTtl);
            $acquired = (bool) $lock->get();

            if ($acquired) {
                $this->logTransition(
                    level: 'info',
                    event: 'anagnosis.circuit_breaker.half_open_probe',
                    key: $key,
                    failures: $state['failures'],
                    openedAt: $state['opened_at'],
                    openedUntil: $state['opened_until'],
                    lastErrorCode: $state['last_error_code'],
                );
            }

            return $acquired;
        }

        return true;
    }

    public function recordSuccess(string $key): void
    {
        $previous = $this->state($key);

        $this->cache->forget($this->cacheKey($key));
        $this->cache->forget($this->counterKey($key));
        $this->releaseProbeLock($key);

        if ($previous['status'] !== 'closed') {
            $this->logTransition(
                level: 'info',
                event: 'anagnosis.circuit_breaker.closed',
                key: $key,
                failures: 0,
                openedAt: null,
                openedUntil: null,
                lastErrorCode: $previous['last_error_code'],
            );
        }
    }

    public function recordFailure(string $key, ?string $errorCode = null): void
    {
        $now = $this->now();
        $ttlSeconds = max(60, $this->cooldownSeconds * 2);
        $state = $this->readState($key);
        $wasOpen = $state['opened_until'] !== null && $now < $state['opened_until'];
        $wasHalfOpen = $state['opened_until'] !== null && $now >= $state['opened_until'];

        $failures = $this->incrementFailureCounter($key, $state['failures'], $ttlSeconds);
        $openedAt = $state['opened_at'];
        $openedUntil = $state['opened_until'];
        $lastErrorCode = $errorCode !== null && $errorCode !== '' ? $errorCode : $state['last_error_code'];
        $transitionedToOpen = false;

        if ($wasHalfOpen || $failures >= max(1, $this->failureThreshold)) {
            $openedAt = $now;
            $openedUntil = $now + max(1, $this->cooldownSeconds);
            $transitionedToOpen = ! $wasOpen;
        }

        $this->cache->put(
            $this->cacheKey($key),
            [
                'failures' => $failures,
                'openedAt' => $openedAt,
                'openedUntil' => $openedUntil,
                'lastErrorCode' => $lastErrorCode,
            ],
            $ttlSeconds,
        );

        $this->releaseProbeLock($key);

        if ($transitionedToOpen) {
            $this->logTransition(
                level: 'warning',
                event: 'anagnosis.circuit_breaker.opened',
                key: $key,
                failures: $failures,
                openedAt: $openedAt,
                openedUntil: $openedUntil,
                lastErrorCode: $lastErrorCode,
            );
        }
    }

    public function reset(string $key): void
    {
        $this->cache->forget($this->cacheKey($key));
        $this->cache->forget($this->counterKey($key));
        $this->releaseProbeLock($key);
    }

    /**
     * @return array{status: 'closed'|'open'|'half_open', failures: int, opened_until: ?int, opened_at: ?int, last_error_code: ?string}
     */
    public function state(string $key): array
    {
        $raw = $this->readState($key);
        $openedUntil = $raw['opened_until'];

        if ($openedUntil === null) {
            $status = 'closed';
        } elseif ($this->now() < $openedUntil) {
            $status = 'open';
        } else {
            $status = 'half_open';
        }

        return [
            'status' => $status,
            'failures' => $raw['failures'],
            'opened_until' => $openedUntil,
            'opened_at' => $raw['opened_at'],
            'last_error_code' => $raw['last_error_code'],
        ];
    }

    public function cacheKey(string $key): string
    {
        return $this->prefix.':cb:'.$key;
    }

    private function counterKey(string $key): string
    {
        return $this->cacheKey($key).':failures';
    }

    private function probeLockKey(string $key): string
    {
        return $this->cacheKey($key).':probe';
    }

    private function incrementFailureCounter(string $key, int $currentFailures, int $ttlSeconds): int
    {
        $counterKey = $this->counterKey($key);
        $this->cache->add($counterKey, $currentFailures, $ttlSeconds);

        $incremented = $this->cache->increment($counterKey);
        if (is_int($incremented)) {
            return $incremented;
        }

        $fallback = $currentFailures + 1;
        $this->cache->put($counterKey, $fallback, $ttlSeconds);

        return $fallback;
    }

    private function releaseProbeLock(string $key): void
    {
        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return;
        }

        try {
            $store->lock($this->probeLockKey($key))->forceRelease();
        } catch (\Throwable) {
            // Best-effort release; lock TTL guarantees eventual expiry.
        }
    }

    /**
     * @param  'info'|'warning'  $level
     */
    private function logTransition(
        string $level,
        string $event,
        string $key,
        int $failures,
        ?int $openedAt,
        ?int $openedUntil,
        ?string $lastErrorCode,
    ): void {
        if (Facade::getFacadeApplication() === null) {
            return;
        }

        try {
            $channel = config('ocr.security.log_channel');
            $context = array_filter([
                'breaker_key' => $key,
                'failures' => $failures,
                'opened_at' => $openedAt,
                'opened_until' => $openedUntil,
                'last_error_code' => $lastErrorCode,
            ], static fn (mixed $v): bool => $v !== null);

            if (is_string($channel) && $channel !== '') {
                $level === 'warning'
                    ? Log::channel($channel)->warning($event, $context)
                    : Log::channel($channel)->info($event, $context);
            } else {
                $level === 'warning'
                    ? Log::warning($event, $context)
                    : Log::info($event, $context);
            }
        } catch (\Throwable) {
            // Never let logging failures break circuit breaker transitions.
        }
    }

    /**
     * @return array{failures: int, opened_until: ?int, opened_at: ?int, last_error_code: ?string}
     */
    private function readState(string $key): array
    {
        $stored = $this->cache->get($this->cacheKey($key));

        if (! is_array($stored)) {
            return ['failures' => 0, 'opened_until' => null, 'opened_at' => null, 'last_error_code' => null];
        }

        $failures = isset($stored['failures']) && is_int($stored['failures']) ? $stored['failures'] : 0;
        $openedUntil = isset($stored['openedUntil']) && is_int($stored['openedUntil']) ? $stored['openedUntil'] : null;
        $openedAt = isset($stored['openedAt']) && is_int($stored['openedAt']) ? $stored['openedAt'] : null;
        $lastErrorCode = isset($stored['lastErrorCode']) && is_string($stored['lastErrorCode']) ? $stored['lastErrorCode'] : null;

        return [
            'failures' => $failures,
            'opened_until' => $openedUntil,
            'opened_at' => $openedAt,
            'last_error_code' => $lastErrorCode,
        ];
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
