<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

/**
 * Parses E-13B MICR lines using Unicode MICR symbols or common OCR ASCII delimiter tokens,
 * extracting routing, account, check, and optional amount segments with ABA check-digit verification.
 *
 * @api
 */
final class MicrLineParser
{
    /**
     * Verify a 9-digit US ABA routing number using weights 3, 7, 1 mod 10.
     */
    public static function isValidAbaRouting(string $routing): bool
    {
        if (preg_match('/^\d{9}$/', $routing) !== 1) {
            return false;
        }

        if ($routing === '000000000') {
            return false;
        }

        $sum = (3 * ((int) $routing[0] + (int) $routing[3] + (int) $routing[6]))
            + (7 * ((int) $routing[1] + (int) $routing[4] + (int) $routing[7]))
            + ((int) $routing[2] + (int) $routing[5] + (int) $routing[8]);

        return ($sum % 10) === 0;
    }

    /**
     * Detect and parse an E-13B MICR line from OCR text.
     *
     * @return array{
     *     raw_line: string,
     *     routing_number: string,
     *     routing_valid: bool,
     *     account_number: ?string,
     *     check_number: ?string,
     *     amount_cents: ?int
     * }|null
     */
    public function parse(string $text): ?array
    {
        $lines = preg_split('/\R/', $text) ?: [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $normalized = $this->normalizeDelimiters($trimmed);
            if (! str_contains($normalized, 'T')) {
                continue;
            }

            // Transit block: T<9 digits>T
            if (preg_match('/T\s*(\d{9})\s*T/', $normalized, $transitMatch) !== 1) {
                continue;
            }

            $routing = $transitMatch[1];
            $routingValid = self::isValidAbaRouting($routing);

            $accountNumber = null;
            $checkNumber = null;
            $amountCents = null;

            // Optional amount block: M<digits>M
            if (preg_match('/M\s*(\d{1,12})\s*M/', $normalized, $amountMatch) === 1) {
                $amountCents = (int) $amountMatch[1];
            }

            // On-Us segments delimited by O (may appear as account + O + check, or check before transit).
            $transitPos = strpos($normalized, $transitMatch[0]);
            if ($transitPos === false) {
                continue;
            }
            $afterTransit = substr($normalized, $transitPos + strlen($transitMatch[0]));
            $beforeTransit = substr($normalized, 0, $transitPos);

            if (preg_match('/M\s*\d{1,12}\s*M/', $afterTransit, $amtStrip) === 1) {
                $afterTransit = (string) str_replace($amtStrip[0], '', $afterTransit);
            }

            $afterTokens = preg_split('/O+/', trim($afterTransit)) ?: [];
            $cleanAfter = [];
            foreach ($afterTokens as $token) {
                $digits = (string) preg_replace('/[^0-9]/', '', $token);
                if ($digits !== '') {
                    $cleanAfter[] = $digits;
                }
            }

            if ($cleanAfter !== []) {
                $accountNumber = $cleanAfter[0];
                if (isset($cleanAfter[1])) {
                    $checkNumber = $cleanAfter[1];
                }
            }

            if ($checkNumber === null && trim($beforeTransit) !== '') {
                $beforeDigits = (string) preg_replace('/[^0-9]/', '', $beforeTransit);
                if ($beforeDigits !== '') {
                    $checkNumber = $beforeDigits;
                }
            }

            return [
                'raw_line' => $trimmed,
                'routing_number' => $routing,
                'routing_valid' => $routingValid,
                'account_number' => $accountNumber,
                'check_number' => $checkNumber,
                'amount_cents' => $amountCents,
            ];
        }

        return null;
    }

    private function normalizeDelimiters(string $line): string
    {
        // Map standard Unicode E-13B symbols first: ⑆ transit, ⑇ amount, ⑈ on-us, ⑉ dash.
        $hasUnicode = preg_match('/[\x{2446}-\x{2449}]/u', $line) === 1;
        $replaced = str_replace(
            ['⑆', '⑇', '⑈', '⑉'],
            ['T', 'M', 'O', '-'],
            $line,
        );

        if ($hasUnicode) {
            return $replaced;
        }

        // Map conventional ASCII stand-ins (A/t=transit, B/$=amount, C/o=on-us, D=dash).
        if (preg_match('/^[ABCD\s0-9-]+$/', $line) === 1) {
            return str_replace(['A', 'B', 'C', 'D'], ['T', 'M', 'O', '-'], $line);
        }

        return str_replace(['t', 'c', ':'], ['T', 'O', 'T'], $replaced);
    }
}
