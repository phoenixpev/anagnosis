<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Storage;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Facade;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * AES-256-GCM envelope encryption wrapper for Laravel Flysystem disks.
 * Wraps each file's random 256-bit DEK with either an injected secret (HKDF-SHA256 KEK)
 * or Laravel's configured Encrypter/Crypt app key, binding the storage path as AAD.
 *
 * @api
 */
final class EncryptedDiskWrapper
{
    private const string MAGIC = 'ANAG1';

    private const int HEADER_MAX_BYTES = 16_384;

    private const int NONCE_BYTES = 12;

    private const int TAG_BYTES = 16;

    private const int DEK_BYTES = 32;

    private readonly ?string $secret;

    public function __construct(
        private readonly Filesystem $disk,
        #[\SensitiveParameter] ?string $secret = null,
        private readonly ?Encrypter $encrypter = null,
    ) {
        $this->secret = $secret !== null && $secret !== '' ? $secret : null;
    }

    public function disk(): Filesystem
    {
        return $this->disk;
    }

    public function put(string $path, string $contents): bool
    {
        $normalized = $this->normalizePath($path);
        $envelope = $this->encrypt($contents, $normalized);

        return $this->disk->put($normalized, $envelope);
    }

    public function get(string $path): ?string
    {
        $normalized = $this->normalizePath($path);
        if (! $this->disk->exists($normalized)) {
            return null;
        }

        $envelope = $this->disk->get($normalized);
        if (! is_string($envelope)) {
            return null;
        }

        return $this->decrypt($envelope, $normalized);
    }

    public function exists(string $path): bool
    {
        return $this->disk->exists($this->normalizePath($path));
    }

    public function delete(string $path): bool
    {
        return $this->disk->delete($this->normalizePath($path));
    }

    public function encrypt(string $plaintext, string $aadContext = ''): string
    {
        if (! extension_loaded('openssl')) {
            throw new OcrException('The OpenSSL extension is required for envelope encryption.', 'openssl_unavailable', 503);
        }

        $dek = random_bytes(self::DEK_BYTES);
        $nonce = random_bytes(self::NONCE_BYTES);

        try {
            [$kekMode, $wrappedDek] = $this->wrapDek($dek);
            $aad = $this->buildAad($kekMode, $wrappedDek, $aadContext);
            $tag = '';
            $ciphertext = openssl_encrypt(
                $plaintext,
                'aes-256-gcm',
                $dek,
                OPENSSL_RAW_DATA,
                $nonce,
                $tag,
                $aad,
                self::TAG_BYTES,
            );

            if (! is_string($ciphertext) || strlen($tag) !== self::TAG_BYTES) {
                throw new OcrException('AES-256-GCM encryption failed.', 'encryption_failed', 500);
            }

            $headerJson = json_encode([
                'v' => 1,
                'alg' => 'aes-256-gcm',
                'kek_mode' => $kekMode,
                'dek' => $wrappedDek,
                'nonce' => base64_encode($nonce),
                'tag' => base64_encode($tag),
            ], JSON_THROW_ON_ERROR);

            return self::MAGIC.pack('N', strlen($headerJson)).$headerJson.$ciphertext;
        } finally {
            if (function_exists('sodium_memzero')) {
                try {
                    sodium_memzero($dek);
                } catch (\Throwable) {
                    // Best-effort memory wipe.
                }
            }
        }
    }

    public function decrypt(string $envelope, string $aadContext = ''): string
    {
        if (! extension_loaded('openssl')) {
            throw new OcrException('The OpenSSL extension is required for envelope decryption.', 'openssl_unavailable', 503);
        }

        $minLen = strlen(self::MAGIC) + 4;
        if (strlen($envelope) < $minLen || ! str_starts_with($envelope, self::MAGIC)) {
            throw new SecurityViolationException('Encrypted payload envelope header is invalid.', 'decryption_invalid_envelope');
        }

        $unpacked = unpack('Nlen', substr($envelope, strlen(self::MAGIC), 4));
        $headerLen = is_array($unpacked) && isset($unpacked['len']) ? (int) $unpacked['len'] : 0;

        if ($headerLen <= 0 || $headerLen > self::HEADER_MAX_BYTES || strlen($envelope) < ($minLen + $headerLen)) {
            throw new SecurityViolationException('Encrypted payload header length is out of bounds.', 'decryption_invalid_envelope');
        }

        $headerJson = substr($envelope, $minLen, $headerLen);
        $ciphertext = substr($envelope, $minLen + $headerLen);

        try {
            $header = json_decode($headerJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new SecurityViolationException('Encrypted payload header JSON is malformed.', 'decryption_invalid_envelope');
        }

        if (
            ! is_array($header)
            || ($header['v'] ?? null) !== 1
            || ($header['alg'] ?? null) !== 'aes-256-gcm'
            || ! is_string($header['kek_mode'] ?? null)
            || ! is_string($header['dek'] ?? null)
            || ! is_string($header['nonce'] ?? null)
            || ! is_string($header['tag'] ?? null)
        ) {
            throw new SecurityViolationException('Encrypted payload header fields are invalid.', 'decryption_invalid_envelope');
        }

        $nonce = base64_decode($header['nonce'], true);
        $tag = base64_decode($header['tag'], true);
        if (! is_string($nonce) || strlen($nonce) !== self::NONCE_BYTES || ! is_string($tag) || strlen($tag) !== self::TAG_BYTES) {
            throw new SecurityViolationException('Encrypted payload nonce or auth tag is malformed.', 'decryption_invalid_envelope');
        }

        $dek = $this->unwrapDek($header['kek_mode'], $header['dek']);

        try {
            $aad = $this->buildAad($header['kek_mode'], $header['dek'], $aadContext);
            $plaintext = openssl_decrypt(
                $ciphertext,
                'aes-256-gcm',
                $dek,
                OPENSSL_RAW_DATA,
                $nonce,
                $tag,
                $aad,
            );

            if (! is_string($plaintext)) {
                throw new SecurityViolationException('Encrypted payload authentication failed.', 'decryption_failed');
            }

            return $plaintext;
        } finally {
            if (function_exists('sodium_memzero')) {
                try {
                    sodium_memzero($dek);
                } catch (\Throwable) {
                    // Best-effort memory wipe.
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'disk' => $this->disk::class,
            'secret' => $this->secret !== null ? LogRedactor::REDACTED : null,
            'hasEncrypter' => $this->encrypter !== null,
        ];
    }

    /**
     * @return array{0: 'secret'|'laravel_crypt', 1: string}
     */
    private function wrapDek(string $dek): array
    {
        if ($this->secret !== null) {
            $kek = $this->deriveKek($this->secret);
            try {
                $nonce = random_bytes(self::NONCE_BYTES);
                $tag = '';
                $wrapped = openssl_encrypt($dek, 'aes-256-gcm', $kek, OPENSSL_RAW_DATA, $nonce, $tag, 'anagnosis-dek-v1', self::TAG_BYTES);

                if (! is_string($wrapped) || strlen($tag) !== self::TAG_BYTES) {
                    throw new OcrException('Failed to wrap data encryption key.', 'encryption_failed', 500);
                }

                return ['secret', base64_encode($nonce.$tag.$wrapped)];
            } finally {
                if (function_exists('sodium_memzero')) {
                    try {
                        sodium_memzero($kek);
                    } catch (\Throwable) {
                        // Best-effort memory wipe.
                    }
                }
            }
        }

        $encrypter = $this->resolveEncrypter();
        if ($encrypter !== null) {
            $encodedDek = base64_encode($dek);
            $wrapped = $encrypter instanceof StringEncrypter
                ? $encrypter->encryptString($encodedDek)
                : $encrypter->encrypt($encodedDek, false);

            return ['laravel_crypt', $wrapped];
        }

        $appKey = $this->resolveAppKeySecret();
        if ($appKey !== null) {
            $kek = $this->deriveKek($appKey);
            try {
                $nonce = random_bytes(self::NONCE_BYTES);
                $tag = '';
                $wrapped = openssl_encrypt($dek, 'aes-256-gcm', $kek, OPENSSL_RAW_DATA, $nonce, $tag, 'anagnosis-dek-v1', self::TAG_BYTES);

                if (! is_string($wrapped) || strlen($tag) !== self::TAG_BYTES) {
                    throw new OcrException('Failed to wrap data encryption key.', 'encryption_failed', 500);
                }

                return ['secret', base64_encode($nonce.$tag.$wrapped)];
            } finally {
                if (function_exists('sodium_memzero')) {
                    try {
                        sodium_memzero($kek);
                    } catch (\Throwable) {
                        // Best-effort memory wipe.
                    }
                }
            }
        }

        throw new OcrException('No encryption secret or Laravel app key is configured for EncryptedDiskWrapper.', 'encryption_key_missing', 500);
    }

    private function unwrapDek(string $kekMode, string $wrappedDek): string
    {
        if ($this->secret !== null && $kekMode !== 'secret') {
            throw new SecurityViolationException('Encrypted payload key wrapping mode does not match configured secret mode.', 'decryption_invalid_envelope');
        }

        if ($this->secret === null && $this->encrypter !== null && $kekMode !== 'laravel_crypt') {
            throw new SecurityViolationException('Encrypted payload key wrapping mode does not match configured encrypter mode.', 'decryption_invalid_envelope');
        }

        if ($kekMode === 'laravel_crypt') {
            $encrypter = $this->resolveEncrypter();
            if ($encrypter === null) {
                throw new OcrException('Laravel Encrypter is unavailable to decrypt payload.', 'encryption_key_missing', 500);
            }

            try {
                $plaintextDek = $encrypter instanceof StringEncrypter
                    ? $encrypter->decryptString($wrappedDek)
                    : $encrypter->decrypt($wrappedDek, false);
                $decoded = is_string($plaintextDek) ? base64_decode($plaintextDek, true) : false;
            } catch (\Throwable) {
                throw new SecurityViolationException('Failed to unwrap data encryption key.', 'decryption_failed');
            }

            if (! is_string($decoded) || strlen($decoded) !== self::DEK_BYTES) {
                throw new SecurityViolationException('Unwrapped data encryption key has invalid length.', 'decryption_failed');
            }

            return $decoded;
        }

        if ($kekMode !== 'secret') {
            throw new SecurityViolationException('Unsupported key wrapping mode.', 'decryption_invalid_envelope');
        }

        $master = $this->secret ?? $this->resolveAppKeySecret();
        if ($master === null) {
            throw new OcrException('Encryption secret is required to decrypt payload.', 'encryption_key_missing', 500);
        }

        $raw = base64_decode($wrappedDek, true);
        if (! is_string($raw) || strlen($raw) <= (self::NONCE_BYTES + self::TAG_BYTES)) {
            throw new SecurityViolationException('Wrapped data encryption key is malformed.', 'decryption_invalid_envelope');
        }

        $nonce = substr($raw, 0, self::NONCE_BYTES);
        $tag = substr($raw, self::NONCE_BYTES, self::TAG_BYTES);
        $cipher = substr($raw, self::NONCE_BYTES + self::TAG_BYTES);
        $kek = $this->deriveKek($master);

        try {
            $dek = openssl_decrypt($cipher, 'aes-256-gcm', $kek, OPENSSL_RAW_DATA, $nonce, $tag, 'anagnosis-dek-v1');
        } finally {
            if (function_exists('sodium_memzero')) {
                try {
                    sodium_memzero($kek);
                } catch (\Throwable) {
                    // Best-effort memory wipe.
                }
            }
        }

        if (! is_string($dek) || strlen($dek) !== self::DEK_BYTES) {
            throw new SecurityViolationException('Data encryption key authentication failed.', 'decryption_failed');
        }

        return $dek;
    }

    private function deriveKek(#[\SensitiveParameter] string $secret): string
    {
        return hash_hkdf('sha256', $secret, 32, 'anagnosis-envelope-kek-v1');
    }

    private function buildAad(string $kekMode, string $wrappedDek, string $aadContext): string
    {
        return self::MAGIC.'|'.$kekMode.'|'.$wrappedDek.'|'.$aadContext;
    }

    private function resolveEncrypter(): ?Encrypter
    {
        if ($this->encrypter !== null) {
            return $this->encrypter;
        }

        if (Facade::getFacadeApplication() !== null) {
            try {
                $root = Crypt::getFacadeRoot();
                if ($root instanceof Encrypter) {
                    return $root;
                }
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    private function resolveAppKeySecret(): ?string
    {
        if (! function_exists('config')) {
            return null;
        }

        $raw = config('app.key');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $key = trim($raw);
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            return is_string($decoded) && $decoded !== '' ? $decoded : null;
        }

        return $key;
    }

    private function normalizePath(string $path): string
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new SecurityViolationException('Invalid encrypted storage path.', 'invalid_storage_path');
        }

        $normalized = ltrim(str_replace('\\', '/', $path), '/');
        if ($normalized === '' || preg_match('/^[A-Za-z]:/', $normalized) === 1) {
            throw new SecurityViolationException('Invalid encrypted storage path.', 'invalid_storage_path');
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '..') {
                throw new SecurityViolationException('Encrypted storage path traversal is not allowed.', 'storage_path_traversal');
            }
        }

        return $normalized;
    }
}
