<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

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
    public function peek(string $token): ?array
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
    public function consume(string $token, ?string $actorId): array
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

        $this->cache()->forget($this->cacheKey($token));

        return $entry;
    }

    private function cacheKey(string $token): string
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
