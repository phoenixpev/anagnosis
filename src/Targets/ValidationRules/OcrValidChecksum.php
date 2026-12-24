<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\ValidationRules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Support\PiiDetector;

/**
 * Laravel `ValidationRule` verifying deterministic identifier checksums:
 * IBAN mod-97, Luhn mod-10, EAN-13, EAN-8, ISBN-10, and ISBN-13.
 *
 * @api
 */
final class OcrValidChecksum implements ValidationRule
{
    /** @var list<string> */
    public const array ALLOWED_ALGORITHMS = [
        'iban',
        'luhn',
        'ean13',
        'ean8',
        'isbn10',
        'isbn13',
        'isbn',
    ];

    private readonly string $algorithm;

    public function __construct(
        string $algorithm,
        private readonly int $luhnMinLength = 2,
        private readonly int $luhnMaxLength = 19,
    ) {
        $normalized = strtolower(str_replace(['-', '_'], '', trim($algorithm)));

        if (! in_array($normalized, self::ALLOWED_ALGORITHMS, true)) {
            throw new InvalidArgumentException("Unsupported checksum algorithm '{$algorithm}'.");
        }

        $this->algorithm = $normalized;
    }

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value) && ! is_int($value)) {
            $fail("The {$attribute} field must be a valid {$this->algorithm} checksum string.");

            return;
        }

        $candidate = (string) $value;
        $valid = match ($this->algorithm) {
            'iban' => self::isValidIban($candidate),
            'luhn' => self::isValidLuhn($candidate, $this->luhnMinLength, $this->luhnMaxLength),
            'ean13' => self::isValidEan13($candidate),
            'ean8' => self::isValidEan8($candidate),
            'isbn10' => self::isValidIsbn10($candidate),
            'isbn13' => self::isValidIsbn13($candidate),
            'isbn' => self::isValidIsbn($candidate),
        };

        if (! $valid) {
            $label = strtoupper($this->algorithm);
            $fail("The {$attribute} field failed {$label} checksum verification.");
        }
    }

    public static function isValidIban(string $candidate): bool
    {
        return PiiDetector::isValidIban($candidate);
    }

    public static function isValidLuhn(string $candidate, int $minLength = 2, int $maxLength = 19): bool
    {
        $digits = (string) preg_replace('/[\s-]+/', '', $candidate);
        $length = strlen($digits);

        if ($length < $minLength || $length > $maxLength || preg_match('/^\d+$/', $digits) !== 1) {
            return false;
        }

        if ($length >= 13 && $length <= 19) {
            return PiiDetector::isValidLuhn($digits);
        }

        if (preg_match('/^(\d)\1+$/', $digits) === 1) {
            return false;
        }

        $sum = 0;
        $shouldDouble = false;

        for ($i = $length - 1; $i >= 0; $i--) {
            $digit = (int) $digits[$i];

            if ($shouldDouble) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $shouldDouble = ! $shouldDouble;
        }

        return ($sum % 10) === 0;
    }

    public static function isValidEan13(string $candidate): bool
    {
        $digits = (string) preg_replace('/[\s-]+/', '', $candidate);

        if (preg_match('/^\d{13}$/', $digits) !== 1) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $weight = ($i % 2) === 0 ? 1 : 3;
            $sum += ((int) $digits[$i]) * $weight;
        }

        $checkDigit = (10 - ($sum % 10)) % 10;

        return $checkDigit === (int) $digits[12];
    }

    public static function isValidEan8(string $candidate): bool
    {
        $digits = (string) preg_replace('/[\s-]+/', '', $candidate);

        if (preg_match('/^\d{8}$/', $digits) !== 1) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 7; $i++) {
            $weight = ($i % 2) === 0 ? 3 : 1;
            $sum += ((int) $digits[$i]) * $weight;
        }

        $checkDigit = (10 - ($sum % 10)) % 10;

        return $checkDigit === (int) $digits[7];
    }

    public static function isValidIsbn10(string $candidate): bool
    {
        $normalized = strtoupper((string) preg_replace('/[\s-]+/', '', $candidate));

        if (preg_match('/^\d{9}[\dX]$/', $normalized) !== 1) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $char = $normalized[$i];
            $digit = $char === 'X' ? 10 : (int) $char;
            $sum += $digit * (10 - $i);
        }

        return ($sum % 11) === 0;
    }

    public static function isValidIsbn13(string $candidate): bool
    {
        $digits = (string) preg_replace('/[\s-]+/', '', $candidate);

        if (! str_starts_with($digits, '978') && ! str_starts_with($digits, '979')) {
            return false;
        }

        return self::isValidEan13($digits);
    }

    public static function isValidIsbn(string $candidate): bool
    {
        return self::isValidIsbn10($candidate) || self::isValidIsbn13($candidate);
    }
}
