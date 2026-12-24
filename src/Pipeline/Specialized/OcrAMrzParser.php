<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Specialized;

/**
 * ICAO Doc 9303 MRZ (OCR-B/OCR-A) detector and parser for TD1 (3x30), TD2 (2x36),
 * and TD3 (2x44) machine-readable zones with full 7-3-1 check-digit verification.
 *
 * @api
 */
final class OcrAMrzParser
{
    /** @var list<int> */
    private const array WEIGHTS = [7, 3, 1];

    /**
     * Compute the ICAO Doc 9303 mod-10 check digit using repeating weights 7, 3, 1.
     */
    public static function computeCheckDigit(string $input): int
    {
        $upper = strtoupper($input);
        $length = strlen($upper);
        $sum = 0;

        for ($i = 0; $i < $length; $i++) {
            $char = $upper[$i];
            if ($char === '<') {
                $value = 0;
            } elseif ($char >= '0' && $char <= '9') {
                $value = ord($char) - 48;
            } elseif ($char >= 'A' && $char <= 'Z') {
                $value = ord($char) - 55;
            } else {
                $value = 0;
            }

            $sum += $value * self::WEIGHTS[$i % 3];
        }

        return $sum % 10;
    }

    /**
     * Verify a single ICAO check digit character against the given field string.
     */
    public static function verifyCheckDigit(string $input, string $checkChar, bool $allowFillerForEmpty = false): bool
    {
        if ($allowFillerForEmpty && trim($input, '<') === '' && ($checkChar === '<' || $checkChar === '0')) {
            return true;
        }

        if (strlen($checkChar) !== 1 || ! ctype_digit($checkChar)) {
            return false;
        }

        return self::computeCheckDigit($input) === (int) $checkChar;
    }

    /**
     * Detect and parse the first valid TD1, TD2, or TD3 MRZ block from OCR text.
     *
     * @return array{
     *     format: 'TD1'|'TD2'|'TD3',
     *     raw_lines: list<string>,
     *     document_type: string,
     *     issuing_state: string,
     *     primary_identifier: string,
     *     secondary_identifier: string,
     *     document_number: string,
     *     nationality: string,
     *     date_of_birth: string,
     *     sex: string,
     *     expiry_date: string,
     *     optional_data: string,
     *     checks: array<string, bool>,
     *     valid_composite: bool,
     *     all_checks_valid: bool
     * }|null
     */
    public function parse(string $text): ?array
    {
        $rawLines = preg_split('/\R/', $text) ?: [];
        $candidates = [];

        foreach ($rawLines as $line) {
            $compact = strtoupper((string) preg_replace('/\s+/', '', trim($line)));
            if (preg_match('/^[A-Z0-9<]{30,44}$/', $compact) === 1) {
                $candidates[] = $compact;
            }
        }

        $count = count($candidates);

        // TD3 (2 lines x 44 chars)
        for ($i = 0; $i < $count - 1; $i++) {
            if (strlen($candidates[$i]) === 44 && strlen($candidates[$i + 1]) === 44) {
                return $this->parseTd3($candidates[$i], $candidates[$i + 1]);
            }
        }

        // TD2 (2 lines x 36 chars)
        for ($i = 0; $i < $count - 1; $i++) {
            if (strlen($candidates[$i]) === 36 && strlen($candidates[$i + 1]) === 36) {
                return $this->parseTd2($candidates[$i], $candidates[$i + 1]);
            }
        }

        // TD1 (3 lines x 30 chars)
        for ($i = 0; $i < $count - 2; $i++) {
            if (strlen($candidates[$i]) === 30 && strlen($candidates[$i + 1]) === 30 && strlen($candidates[$i + 2]) === 30) {
                return $this->parseTd1($candidates[$i], $candidates[$i + 1], $candidates[$i + 2]);
            }
        }

        return null;
    }

    /**
     * @return array{
     *     format: 'TD3',
     *     raw_lines: list<string>,
     *     document_type: string,
     *     issuing_state: string,
     *     primary_identifier: string,
     *     secondary_identifier: string,
     *     document_number: string,
     *     nationality: string,
     *     date_of_birth: string,
     *     sex: string,
     *     expiry_date: string,
     *     optional_data: string,
     *     checks: array<string, bool>,
     *     valid_composite: bool,
     *     all_checks_valid: bool
     * }
     */
    private function parseTd3(string $line1, string $line2): array
    {
        $docNumberRaw = substr($line2, 0, 9);
        $docNumberCheck = substr($line2, 9, 1);
        $dobRaw = substr($line2, 13, 6);
        $dobCheck = substr($line2, 19, 1);
        $expiryRaw = substr($line2, 21, 6);
        $expiryCheck = substr($line2, 27, 1);
        $optionalRaw = substr($line2, 28, 14);
        $optionalCheck = substr($line2, 42, 1);
        $compositeCheck = substr($line2, 43, 1);
        $compositeInput = substr($line2, 0, 10).substr($line2, 13, 7).substr($line2, 21, 22);

        $checks = [
            'document_number' => self::verifyCheckDigit($docNumberRaw, $docNumberCheck),
            'date_of_birth' => self::verifyCheckDigit($dobRaw, $dobCheck),
            'expiry_date' => self::verifyCheckDigit($expiryRaw, $expiryCheck),
            'optional_data' => self::verifyCheckDigit($optionalRaw, $optionalCheck, true),
            'composite' => self::verifyCheckDigit($compositeInput, $compositeCheck),
        ];

        [$primary, $secondary] = $this->splitNameField(substr($line1, 5, 39));

        return [
            'format' => 'TD3',
            'raw_lines' => [$line1, $line2],
            'document_type' => $this->stripFillers(substr($line1, 0, 2)),
            'issuing_state' => $this->stripFillers(substr($line1, 2, 3)),
            'primary_identifier' => $primary,
            'secondary_identifier' => $secondary,
            'document_number' => $this->stripFillers($docNumberRaw),
            'nationality' => $this->stripFillers(substr($line2, 10, 3)),
            'date_of_birth' => $dobRaw,
            'sex' => $this->stripFillers(substr($line2, 20, 1)),
            'expiry_date' => $expiryRaw,
            'optional_data' => $this->stripFillers($optionalRaw),
            'checks' => $checks,
            'valid_composite' => $checks['composite'],
            'all_checks_valid' => ! in_array(false, $checks, true),
        ];
    }

    /**
     * @return array{
     *     format: 'TD2',
     *     raw_lines: list<string>,
     *     document_type: string,
     *     issuing_state: string,
     *     primary_identifier: string,
     *     secondary_identifier: string,
     *     document_number: string,
     *     nationality: string,
     *     date_of_birth: string,
     *     sex: string,
     *     expiry_date: string,
     *     optional_data: string,
     *     checks: array<string, bool>,
     *     valid_composite: bool,
     *     all_checks_valid: bool
     * }
     */
    private function parseTd2(string $line1, string $line2): array
    {
        $docNumberRaw = substr($line2, 0, 9);
        $docNumberCheck = substr($line2, 9, 1);
        $dobRaw = substr($line2, 13, 6);
        $dobCheck = substr($line2, 19, 1);
        $expiryRaw = substr($line2, 21, 6);
        $expiryCheck = substr($line2, 27, 1);
        $optionalRaw = substr($line2, 28, 7);
        $compositeCheck = substr($line2, 35, 1);
        $compositeInput = substr($line2, 0, 10).substr($line2, 13, 7).substr($line2, 21, 14);

        $checks = [
            'document_number' => self::verifyCheckDigit($docNumberRaw, $docNumberCheck),
            'date_of_birth' => self::verifyCheckDigit($dobRaw, $dobCheck),
            'expiry_date' => self::verifyCheckDigit($expiryRaw, $expiryCheck),
            'composite' => self::verifyCheckDigit($compositeInput, $compositeCheck),
        ];

        [$primary, $secondary] = $this->splitNameField(substr($line1, 5, 31));

        return [
            'format' => 'TD2',
            'raw_lines' => [$line1, $line2],
            'document_type' => $this->stripFillers(substr($line1, 0, 2)),
            'issuing_state' => $this->stripFillers(substr($line1, 2, 3)),
            'primary_identifier' => $primary,
            'secondary_identifier' => $secondary,
            'document_number' => $this->stripFillers($docNumberRaw),
            'nationality' => $this->stripFillers(substr($line2, 10, 3)),
            'date_of_birth' => $dobRaw,
            'sex' => $this->stripFillers(substr($line2, 20, 1)),
            'expiry_date' => $expiryRaw,
            'optional_data' => $this->stripFillers($optionalRaw),
            'checks' => $checks,
            'valid_composite' => $checks['composite'],
            'all_checks_valid' => ! in_array(false, $checks, true),
        ];
    }

    /**
     * @return array{
     *     format: 'TD1',
     *     raw_lines: list<string>,
     *     document_type: string,
     *     issuing_state: string,
     *     primary_identifier: string,
     *     secondary_identifier: string,
     *     document_number: string,
     *     nationality: string,
     *     date_of_birth: string,
     *     sex: string,
     *     expiry_date: string,
     *     optional_data: string,
     *     checks: array<string, bool>,
     *     valid_composite: bool,
     *     all_checks_valid: bool
     * }
     */
    private function parseTd1(string $line1, string $line2, string $line3): array
    {
        $docNumberRaw = substr($line1, 5, 9);
        $docNumberCheck = substr($line1, 14, 1);
        $optional1 = substr($line1, 15, 15);
        $dobRaw = substr($line2, 0, 6);
        $dobCheck = substr($line2, 6, 1);
        $expiryRaw = substr($line2, 8, 6);
        $expiryCheck = substr($line2, 14, 1);
        $optional2 = substr($line2, 18, 11);
        $compositeCheck = substr($line2, 29, 1);
        $compositeInput = substr($line1, 5, 25).substr($line2, 0, 7).substr($line2, 8, 7).substr($line2, 18, 11);

        $checks = [
            'document_number' => self::verifyCheckDigit($docNumberRaw, $docNumberCheck),
            'date_of_birth' => self::verifyCheckDigit($dobRaw, $dobCheck),
            'expiry_date' => self::verifyCheckDigit($expiryRaw, $expiryCheck),
            'composite' => self::verifyCheckDigit($compositeInput, $compositeCheck),
        ];

        [$primary, $secondary] = $this->splitNameField($line3);

        return [
            'format' => 'TD1',
            'raw_lines' => [$line1, $line2, $line3],
            'document_type' => $this->stripFillers(substr($line1, 0, 2)),
            'issuing_state' => $this->stripFillers(substr($line1, 2, 3)),
            'primary_identifier' => $primary,
            'secondary_identifier' => $secondary,
            'document_number' => $this->stripFillers($docNumberRaw),
            'nationality' => $this->stripFillers(substr($line2, 15, 3)),
            'date_of_birth' => $dobRaw,
            'sex' => $this->stripFillers(substr($line2, 7, 1)),
            'expiry_date' => $expiryRaw,
            'optional_data' => trim($this->stripFillers($optional1).' '.$this->stripFillers($optional2)),
            'checks' => $checks,
            'valid_composite' => $checks['composite'],
            'all_checks_valid' => ! in_array(false, $checks, true),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitNameField(string $field): array
    {
        $parts = explode('<<', $field, 2);
        $primary = $this->stripFillers($parts[0]);
        $secondary = isset($parts[1]) ? $this->stripFillers($parts[1]) : '';

        return [$primary, $secondary];
    }

    private function stripFillers(string $value): string
    {
        return trim(str_replace('<', ' ', $value));
    }
}
