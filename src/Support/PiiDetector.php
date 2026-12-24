<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Support;

use Phoenixpev\Anagnosis\Data\PiiFinding;

/**
 * Deterministic, local-only detector for common personal data patterns.
 *
 * Always masks detected values in `matchPreview` so raw PII is never exposed
 * in UI findings, exceptions, or logs.
 *
 * @api
 */
final class PiiDetector
{
    /**
     * ISO 13616 IBAN lengths by two-letter country code.
     *
     * @var array<string, int>
     */
    private const array IBAN_LENGTHS = [
        'AD' => 24, 'AE' => 23, 'AL' => 28, 'AT' => 20, 'AZ' => 28, 'BA' => 20,
        'BE' => 16, 'BG' => 22, 'BH' => 22, 'BR' => 29, 'BY' => 28, 'CH' => 21,
        'CR' => 22, 'CY' => 28, 'CZ' => 24, 'DE' => 22, 'DK' => 18, 'DO' => 28,
        'EE' => 20, 'ES' => 24, 'FI' => 18, 'FO' => 18, 'FR' => 27, 'GB' => 22,
        'GE' => 22, 'GI' => 23, 'GL' => 18, 'GR' => 27, 'GT' => 28, 'HR' => 21,
        'HU' => 28, 'IE' => 22, 'IL' => 23, 'IQ' => 23, 'IS' => 26, 'IT' => 27,
        'JO' => 30, 'KW' => 30, 'KZ' => 20, 'LB' => 28, 'LC' => 32, 'LI' => 21,
        'LT' => 20, 'LU' => 20, 'LV' => 21, 'MC' => 27, 'MD' => 24, 'ME' => 22,
        'MK' => 19, 'MR' => 27, 'MT' => 31, 'MU' => 30, 'NL' => 18, 'NO' => 15,
        'PK' => 24, 'PL' => 28, 'PS' => 29, 'PT' => 25, 'QA' => 29, 'RO' => 24,
        'RS' => 22, 'SA' => 24, 'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27,
        'TN' => 24, 'TR' => 26, 'UA' => 29, 'VA' => 22, 'VG' => 24, 'XK' => 20,
    ];

    /**
     * @return list<PiiFinding>
     */
    public function detect(string $text, int $page = 1): array
    {
        if ($text === '') {
            return [];
        }

        /** @var list<PiiFinding> $findings */
        $findings = [];

        /** @var list<array{int, int}> $occupied */
        $occupied = [];

        /** @var list<array{int, int}> $rejectedIbanSpans */
        $rejectedIbanSpans = [];

        // Higher-specificity detectors run first so overlapping matches (e.g., card vs phone) are deduplicated accurately.
        $this->collectIbans($text, $page, $findings, $occupied, $rejectedIbanSpans);
        $this->collectPaymentCards($text, $page, $findings, $occupied);
        $this->collectEmails($text, $page, $findings, $occupied);
        $this->collectNationalIds($text, $page, $findings, $occupied);
        $this->collectPhones($text, $page, $findings, $occupied, $rejectedIbanSpans);

        usort(
            $findings,
            static fn (PiiFinding $a, PiiFinding $b): int => $a->startOffset <=> $b->startOffset,
        );

        return $findings;
    }

    public function mask(string $type, string $value): string
    {
        $trimmed = trim($value);

        return match ($type) {
            'email' => $this->maskEmail($trimmed),
            'iban' => $this->maskIban($trimmed),
            'payment_card' => $this->maskPaymentCard($trimmed),
            'national_id' => $this->maskNationalId($trimmed),
            'phone' => $this->maskPhone($trimmed),
            default => '***',
        };
    }

    public static function isValidIban(string $candidate): bool
    {
        $normalized = self::normalizeIbanCandidate($candidate);

        if ($normalized === null) {
            return false;
        }

        $length = strlen($normalized);
        $rearranged = substr($normalized, 4).substr($normalized, 0, 4);
        $numeric = '';

        for ($i = 0; $i < $length; $i++) {
            $char = $rearranged[$i];
            $ord = ord($char);

            if ($ord >= 65 && $ord <= 90) {
                $numeric .= (string) ($ord - 55);
            } else {
                $numeric .= $char;
            }
        }

        $remainder = 0;
        $numericLength = strlen($numeric);

        for ($i = 0; $i < $numericLength; $i++) {
            $remainder = ($remainder * 10 + (int) $numeric[$i]) % 97;
        }

        return $remainder === 1;
    }

    public static function isValidLuhn(string $candidate): bool
    {
        $digits = (string) preg_replace('/[\s-]+/', '', $candidate);

        if (preg_match('/^\d{13,19}$/', $digits) !== 1) {
            return false;
        }

        // Reject trivial repeated-digit strings such as 0000000000000.
        if (preg_match('/^(\d)\1+$/', $digits) === 1) {
            return false;
        }

        $sum = 0;
        $shouldDouble = false;

        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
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

    private static function normalizeIbanCandidate(string $candidate): ?string
    {
        $normalized = strtoupper((string) preg_replace('/[\s-]+/', '', $candidate));

        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $normalized) !== 1) {
            return null;
        }

        $country = substr($normalized, 0, 2);
        $length = strlen($normalized);

        if (! isset(self::IBAN_LENGTHS[$country]) || self::IBAN_LENGTHS[$country] !== $length) {
            return null;
        }

        return $normalized;
    }

    /**
     * @param  list<PiiFinding>  $findings
     * @param  list<array{int, int}>  $occupied
     * @param  list<array{int, int}>  $rejectedIbanSpans
     */
    private function collectIbans(string $text, int $page, array &$findings, array &$occupied, array &$rejectedIbanSpans): void
    {
        $pattern = '/\b[A-Z]{2}\d{2}(?:[ -]?[A-Z0-9]{4}){2,7}(?:[ -]?[A-Z0-9]{1,4})?\b/i';

        foreach ($this->matchAll($pattern, $text) as [$match, $start, $end]) {
            if ($this->overlaps($start, $end, $occupied)) {
                continue;
            }

            if (! self::isValidIban($match)) {
                // Reserve structurally valid IBAN spans that fail mod-97 so collectPhones()
                // does not misclassify their trailing digit groups as phone numbers.
                if (self::normalizeIbanCandidate($match) !== null) {
                    $rejectedIbanSpans[] = [$start, $end];
                }

                continue;
            }

            $occupied[] = [$start, $end];
            $findings[] = new PiiFinding(
                type: 'iban',
                matchPreview: $this->maskIban($match),
                startOffset: $start,
                endOffset: $end,
                page: $page,
                confidence: 0.99,
            );
        }
    }

    /**
     * @param  list<PiiFinding>  $findings
     * @param  list<array{int, int}>  $occupied
     */
    private function collectPaymentCards(string $text, int $page, array &$findings, array &$occupied): void
    {
        $pattern = '/(?<!\d)(?:\d{4}[ -]){3}\d{1,7}(?!\d)|(?<!\d)\d{4}[ -]\d{6}[ -]\d{4,5}(?!\d)|(?<!\d)\d{13,19}(?!\d)/';

        foreach ($this->matchAll($pattern, $text) as [$match, $start, $end]) {
            if (! self::isValidLuhn($match) || $this->overlaps($start, $end, $occupied)) {
                continue;
            }

            $occupied[] = [$start, $end];
            $findings[] = new PiiFinding(
                type: 'payment_card',
                matchPreview: $this->maskPaymentCard($match),
                startOffset: $start,
                endOffset: $end,
                page: $page,
                confidence: 0.98,
            );
        }
    }

    /**
     * @param  list<PiiFinding>  $findings
     * @param  list<array{int, int}>  $occupied
     */
    private function collectEmails(string $text, int $page, array &$findings, array &$occupied): void
    {
        $pattern = '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,24}\b/';

        foreach ($this->matchAll($pattern, $text) as [$match, $start, $end]) {
            if ($this->overlaps($start, $end, $occupied)) {
                continue;
            }

            $occupied[] = [$start, $end];
            $findings[] = new PiiFinding(
                type: 'email',
                matchPreview: $this->maskEmail($match),
                startOffset: $start,
                endOffset: $end,
                page: $page,
                confidence: 0.99,
            );
        }
    }

    /**
     * @param  list<PiiFinding>  $findings
     * @param  list<array{int, int}>  $occupied
     */
    private function collectNationalIds(string $text, int $page, array &$findings, array &$occupied): void
    {
        $patterns = [
            // US Social Security Number format (excludes reserved/invalid prefixes).
            '/(?<!\d)(?!000|666|9\d{2})\d{3}-(?!00)\d{2}-(?!0000)\d{4}(?!\d)/' => 0.96,
            // UK National Insurance Number format (excludes invalid prefix letters).
            '/\b(?!BG|GB|NK|KN|TN|NT|ZZ)[A-CEGHJ-PR-TW-Z][A-CEGHJ-NPR-TW-Z][ ]?\d{2}[ ]?\d{2}[ ]?\d{2}[ ]?[A-D]\b/i' => 0.95,
        ];

        foreach ($patterns as $pattern => $confidence) {
            foreach ($this->matchAll($pattern, $text) as [$match, $start, $end]) {
                if ($this->overlaps($start, $end, $occupied)) {
                    continue;
                }

                $occupied[] = [$start, $end];
                $findings[] = new PiiFinding(
                    type: 'national_id',
                    matchPreview: $this->maskNationalId($match),
                    startOffset: $start,
                    endOffset: $end,
                    page: $page,
                    confidence: $confidence,
                );
            }
        }
    }

    /**
     * @param  list<PiiFinding>  $findings
     * @param  list<array{int, int}>  $occupied
     * @param  list<array{int, int}>  $rejectedIbanSpans
     */
    private function collectPhones(string $text, int $page, array &$findings, array &$occupied, array $rejectedIbanSpans): void
    {
        $pattern = '/(?<![\dA-Za-z])(?:\+\d{1,3}[ \-.]?(?:\(\d{1,4}\)[ \-.]?)?|\(\d{2,5}\)[ \-.]?|\d{2,5}[ \-.])\d{2,5}(?:[ \-.]\d{2,5}){1,3}(?![\dA-Za-z])/';

        foreach ($this->matchAll($pattern, $text) as [$match, $start, $end]) {
            $trimmed = trim($match);

            if ($trimmed === '' || $this->looksLikeDate($trimmed)) {
                continue;
            }

            $digitsOnly = (string) preg_replace('/\D+/', '', $trimmed);
            $digitCount = strlen($digitsOnly);

            if ($digitCount < 7 || $digitCount > 15) {
                continue;
            }

            // Require either a leading '+' / parentheses or >= 10 digits for bare separator strings to reduce noise.
            if (! str_starts_with($trimmed, '+') && ! str_contains($trimmed, '(') && $digitCount < 10) {
                continue;
            }

            if ($this->overlaps($start, $end, $occupied) || $this->overlaps($start, $end, $rejectedIbanSpans)) {
                continue;
            }

            $occupied[] = [$start, $end];
            $findings[] = new PiiFinding(
                type: 'phone',
                matchPreview: $this->maskPhone($trimmed),
                startOffset: $start,
                endOffset: $end,
                page: $page,
                confidence: str_starts_with($trimmed, '+') ? 0.92 : 0.82,
            );
        }
    }

    /**
     * @return list<array{string, int, int}>
     */
    private function matchAll(string $pattern, string $text): array
    {
        $result = preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);

        if ($result === false || $result === 0) {
            return [];
        }

        $items = [];
        $prevByteOffset = 0;
        $prevCharOffset = 0;

        foreach ($matches[0] as $entry) {
            $match = $entry[0];
            $byteOffset = $entry[1];

            if ($byteOffset > $prevByteOffset) {
                $prevCharOffset += mb_strlen(substr($text, $prevByteOffset, $byteOffset - $prevByteOffset), 'UTF-8');
            }

            $charStart = $prevCharOffset;
            $charEnd = $charStart + mb_strlen($match, 'UTF-8');
            $prevByteOffset = $byteOffset + strlen($match);
            $prevCharOffset = $charEnd;
            $items[] = [$match, $charStart, $charEnd];
        }

        return $items;
    }

    /**
     * @param  list<array{int, int}>  $occupied
     */
    private function overlaps(int $start, int $end, array $occupied): bool
    {
        foreach ($occupied as [$occStart, $occEnd]) {
            if ($start < $occEnd && $end > $occStart) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeDate(string $candidate): bool
    {
        return preg_match('/^\d{4}[ \-.]\d{2}[ \-.]\d{2}$/', $candidate) === 1
            || preg_match('/^\d{1,2}[ \-.]\d{1,2}[ \-.]\d{2,4}$/', $candidate) === 1;
    }

    private function maskEmail(string $email): string
    {
        $atPos = strpos($email, '@');

        if ($atPos === false) {
            return '***';
        }

        $local = substr($email, 0, $atPos);
        $domain = substr($email, $atPos + 1);
        $prefix = $local !== '' ? mb_substr($local, 0, 1, 'UTF-8') : '';

        return $prefix.'***@'.$domain;
    }

    private function maskIban(string $iban): string
    {
        $normalized = strtoupper((string) preg_replace('/[\s-]+/', '', $iban));

        if (strlen($normalized) <= 8) {
            return '****';
        }

        return substr($normalized, 0, 4).'****'.substr($normalized, -4);
    }

    private function maskPaymentCard(string $card): string
    {
        $digits = (string) preg_replace('/\D+/', '', $card);

        if (strlen($digits) < 4) {
            return '****';
        }

        return '**** **** **** '.substr($digits, -4);
    }

    private function maskNationalId(string $value): string
    {
        if (preg_match('/^\d{3}-\d{2}-\d{4}$/', $value) === 1) {
            return '***-**-'.substr($value, -4);
        }

        $compact = strtoupper((string) preg_replace('/\s+/', '', $value));

        if (strlen($compact) >= 3) {
            return substr($compact, 0, 2).'****'.substr($compact, -1);
        }

        return '****';
    }

    private function maskPhone(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);
        $suffix = strlen($digits) >= 3 ? substr($digits, -3) : '***';

        if (str_starts_with($phone, '+')) {
            $cc = substr($digits, 0, 2);

            return '+'.$cc.'***'.$suffix;
        }

        return '***-***-'.$suffix;
    }
}
