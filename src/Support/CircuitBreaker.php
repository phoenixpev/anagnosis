<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Support;

use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * Cache-backed circuit breaker with failure threshold and cooldown state machine.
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

    public function recordSuccess(string $key): void
    {
        $this->cache->forget($this->cacheKey($key));
    }

    public function recordFailure(string $key): void
    {
        $now = $this->now();
        $state = $this->readState($key);
        $failures = $state['failures'] + 1;
        $wasHalfOpen = $state['opened_until'] !== null && $now >= $state['opened_until'];

        $openedUntil = $state['opened_until'];

        if ($wasHalfOpen || $failures >= max(1, $this->failureThreshold)) {
            $openedUntil = $now + max(1, $this->cooldownSeconds);
        }

        $ttlSeconds = max(60, $this->cooldownSeconds * 2);

        $this->cache->put(
            $this->cacheKey($key),
            [
                'failures' => $failures,
                'openedUntil' => $openedUntil,
            ],
            $ttlSeconds,
        );
    }

    public function reset(string $key): void
    {
        $this->cache->forget($this->cacheKey($key));
    }

    /**
     * @return array{status: 'closed'|'open'|'half_open', failures: int, opened_until: ?int}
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
        ];
    }

    public function cacheKey(string $key): string
    {
        return $this->prefix.':cb:'.$key;
    }

    /**
     * @return array{failures: int, opened_until: ?int}
     */
    private function readState(string $key): array
    {
        $stored = $this->cache->get($this->cacheKey($key));

        if (! is_array($stored)) {
            return ['failures' => 0, 'opened_until' => null];
        }

        $failures = isset($stored['failures']) && is_int($stored['failures']) ? $stored['failures'] : 0;
        $openedUntil = isset($stored['openedUntil']) && is_int($stored['openedUntil']) ? $stored['openedUntil'] : null;

        return [
            'failures' => $failures,
            'opened_until' => $openedUntil,
        ];
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
