<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use SensitiveParameter;

/**
 * Cache-backed opaque undo token store keyed by `{prefix}:undo:{sha256(token)}`.
 *
 * @api
 */
final class UndoTokenStore
{
    public function __construct(
        private readonly ?CacheRepository $cache = null,
        private readonly ?string $prefix = null,
        private readonly ?int $defaultTtlSeconds = null,
    ) {}

    /**
     * Issue a single-use opaque undo token storing only its SHA-256 digest in cache.
     *
     * @param  array<string, mixed>  $previousAttributes
     * @return array{token: string, expires_at: string}
     */
    public function issue(
        string $targetKey,
        string $modelClass,
        string $modelId,
        string $mode,
        array $previousAttributes,
        ?string $actorId,
        ?int $ttlSeconds = null,
    ): array {
        $ttl = max(1, $ttlSeconds ?? $this->resolveTtlSeconds());
        $token = bin2hex(random_bytes(32));
        $expiresAt = (new DateTimeImmutable)->modify("+{$ttl} seconds");

        $payload = [
            'targetKey' => $targetKey,
            'modelClass' => $modelClass,
            'modelKey' => $modelId,
            'mode' => $mode,
            'previousAttributes' => $previousAttributes,
            'actorId' => $actorId,
            'expiresAt' => $expiresAt->format(DateTimeInterface::ATOM),
        ];

        $this->cache()->put($this->cacheKey($token), $payload, $ttl);

        return [
            'token' => $token,
            'expires_at' => $expiresAt->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * Read undo metadata without consuming it.
     *
     * @return array{
     *     targetKey: string,
     *     modelClass: string,
     *     modelKey: string,
     *     mode: string,
     *     previousAttributes: array<string, mixed>,
     *     actorId: ?string,
     *     expiresAt: string
     * }|null
     */
    public function peek(#[SensitiveParameter] string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        $raw = $this->cache()->get($this->cacheKey($token));

        if (! is_array($raw)) {
            return null;
        }

        $expiresAt = is_string($raw['expiresAt'] ?? null) ? $raw['expiresAt'] : '';
        if ($expiresAt !== '') {
            $expires = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $expiresAt);
            if ($expires !== false && $expires < new DateTimeImmutable) {
                $this->cache()->forget($this->cacheKey($token));

                return null;
            }
        }

        $previousAttributes = [];
        if (is_array($raw['previousAttributes'] ?? null)) {
            foreach ($raw['previousAttributes'] as $k => $v) {
                if (is_string($k)) {
                    $previousAttributes[$k] = $v;
                }
            }
        }

        return [
            'targetKey' => is_string($raw['targetKey'] ?? null) ? $raw['targetKey'] : '',
            'modelClass' => is_string($raw['modelClass'] ?? null) ? $raw['modelClass'] : '',
            'modelKey' => is_string($raw['modelKey'] ?? null) ? $raw['modelKey'] : '',
            'mode' => is_string($raw['mode'] ?? null) ? $raw['mode'] : 'create',
            'previousAttributes' => $previousAttributes,
            'actorId' => is_string($raw['actorId'] ?? null) ? $raw['actorId'] : null,
            'expiresAt' => $expiresAt,
        ];
    }

    /**
     * Verify actor ownership and atomically consume an undo token.
     *
     * @return array{
     *     targetKey: string,
     *     modelClass: string,
     *     modelKey: string,
     *     mode: string,
     *     previousAttributes: array<string, mixed>,
     *     actorId: ?string,
     *     expiresAt: string
     * }
     */
    public function consume(#[SensitiveParameter] string $token, ?string $actorId): array
    {
        /** @var array{
         *     targetKey: string,
         *     modelClass: string,
         *     modelKey: string,
         *     mode: string,
         *     previousAttributes: array<string, mixed>,
         *     actorId: ?string,
         *     expiresAt: string
         * } $entry
         */
        $entry = $this->runLocked($token, function () use ($token, $actorId): array {
            $verified = $this->verifyAndPeek($token, $actorId);
            $this->cache()->forget($this->cacheKey($token));

            return $verified;
        });

        return $entry;
    }

    /**
     * Atomically verify actor ownership, invoke `$callback($entry)`, and delete the token only when it returns true.
     *
     * @param  Closure(array{
     *     targetKey: string,
     *     modelClass: string,
     *     modelKey: string,
     *     mode: string,
     *     previousAttributes: array<string, mixed>,
     *     actorId: ?string,
     *     expiresAt: string
     * }): bool  $callback
     * @return array{
     *     entry: array{
     *         targetKey: string,
     *         modelClass: string,
     *         modelKey: string,
     *         mode: string,
     *         previousAttributes: array<string, mixed>,
     *         actorId: ?string,
     *         expiresAt: string
     *     },
     *     committed: bool
     * }
     */
    public function consumeIf(#[SensitiveParameter] string $token, ?string $actorId, Closure $callback): array
    {
        /** @var array{
         *     entry: array{
         *         targetKey: string,
         *         modelClass: string,
         *         modelKey: string,
         *         mode: string,
         *         previousAttributes: array<string, mixed>,
         *         actorId: ?string,
         *         expiresAt: string
         *     },
         *     committed: bool
         * } $outcome
         */
        $outcome = $this->runLocked($token, function () use ($token, $actorId, $callback): array {
            $verified = $this->verifyAndPeek($token, $actorId);
            $committed = $callback($verified);

            if ($committed) {
                $this->cache()->forget($this->cacheKey($token));
            }

            return [
                'entry' => $verified,
                'committed' => $committed,
            ];
        });

        return $outcome;
    }

    /**
     * @return array{
     *     targetKey: string,
     *     modelClass: string,
     *     modelKey: string,
     *     mode: string,
     *     previousAttributes: array<string, mixed>,
     *     actorId: ?string,
     *     expiresAt: string
     * }
     */
    private function verifyAndPeek(#[SensitiveParameter] string $token, ?string $actorId): array
    {
        $entry = $this->peek($token);

        if ($entry === null) {
            throw new OcrException(
                message: 'The undo token is invalid or has expired.',
                errorCode: 'undo_token_expired',
                httpStatus: 404,
            );
        }

        if ($entry['actorId'] !== null) {
            if ($actorId === null || ! hash_equals($entry['actorId'], $actorId)) {
                throw new OcrException(
                    message: 'You are not authorized to undo this commit.',
                    errorCode: 'forbidden',
                    httpStatus: 403,
                );
            }
        }

        return $entry;
    }

    /**
     * @param  Closure(): mixed  $callback
     */
    private function runLocked(#[SensitiveParameter] string $token, Closure $callback): mixed
    {
        $cache = $this->cache();
        $lockKey = $this->cacheKey($token).':lock';
        $lockProvider = null;

        if ($cache instanceof LockProvider) {
            $lockProvider = $cache;
        } elseif (method_exists($cache, 'getStore')) {
            $store = $cache->getStore();
            if ($store instanceof LockProvider) {
                $lockProvider = $store;
            }
        }

        if ($lockProvider === null) {
            return $callback();
        }

        try {
            return $lockProvider->lock($lockKey, 10)->block(5, $callback);
        } catch (LockTimeoutException $e) {
            throw new OcrException(
                message: 'Undo operation is already in progress.',
                errorCode: 'undo_conflict',
                httpStatus: 409,
                previous: $e,
            );
        }
    }

    private function cacheKey(#[SensitiveParameter] string $token): string
    {
        return $this->resolvePrefix().':undo:'.hash('sha256', $token);
    }

    private function cache(): CacheRepository
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $store = config('ocr.workspace.cache_store');

        return is_string($store) && $store !== ''
            ? Cache::store($store)
            : Cache::store();
    }

    private function resolvePrefix(): string
    {
        if ($this->prefix !== null && $this->prefix !== '') {
            return $this->prefix;
        }

        $configured = config('ocr.workspace.cache_prefix', 'anagnosis');

        return is_string($configured) && $configured !== '' ? $configured : 'anagnosis';
    }

    private function resolveTtlSeconds(): int
    {
        if ($this->defaultTtlSeconds !== null) {
            return $this->defaultTtlSeconds;
        }

        $configured = config('ocr.targets.undo_window_seconds', 300);

        return is_int($configured) && $configured > 0 ? $configured : 300;
    }
}
