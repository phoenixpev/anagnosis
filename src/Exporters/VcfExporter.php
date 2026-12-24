<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;

/**
 * RFC 6350 vCard 4.0 exporter deterministically extracting contact details
 * (name, organization, emails, phone numbers, URLs) with proper escaping and CRLF folding.
 *
 * @api
 */
final class VcfExporter implements OcrExporter
{
    public function format(): ExportFormat
    {
        return ExportFormat::Vcf;
    }

    public function mimeType(): string
    {
        return 'text/vcard; charset=UTF-8';
    }

    public function extension(): string
    {
        return 'vcf';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $sourceText = $this->collectSourceText($result);
        $emails = $this->extractEmails($result, $sourceText);
        $phones = $this->extractPhones($result, $sourceText);
        $urls = $this->extractUrls($result, $sourceText);
        $fullName = $this->extractFullName($result, $options);
        $org = $this->extractOrganization($result, $options);

        $lines = [
            'BEGIN:VCARD',
            'VERSION:4.0',
            'PRODID:-//Phoenixpev Anagnosis//OCR Export//EN',
            'UID:urn:uuid:'.$this->deterministicUid($result),
            'FN:'.self::escapeValue($fullName),
        ];

        if ($org !== null && $org !== '') {
            $lines[] = 'ORG:'.self::escapeValue($org);
        }

        foreach ($emails as $email) {
            $lines[] = 'EMAIL:'.self::escapeValue($email);
        }

        foreach ($phones as $phone) {
            $lines[] = 'TEL;VALUE=uri:tel:'.$this->sanitizeTelUri($phone);
        }

        foreach ($urls as $url) {
            $lines[] = 'URL:'.self::escapeValue($url);
        }

        $note = trim($sourceText);
        if ($note !== '' && ($options['include_note'] ?? true) === true) {
            $lines[] = 'NOTE:'.self::escapeValue(mb_substr($note, 0, 500, 'UTF-8'));
        }

        $lines[] = 'REV:'.gmdate('Ymd\THis\Z');
        $lines[] = 'END:VCARD';

        $folded = array_map(static fn (string $line): string => self::foldLine($line), $lines);
        $contents = implode("\r\n", $folded)."\r\n";
        $filename = TxtExporter::buildFilename($result, $this->extension(), $options['filename'] ?? null);

        return new ExportArtifact(
            format: $this->format(),
            filename: $filename,
            mimeType: $this->mimeType(),
            contents: $contents,
            headers: [
                'Content-Type' => $this->mimeType(),
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ],
        );
    }

    /**
     * Escape a vCard 4.0 property value according to RFC 6350 Section 3.4.
     */
    public static function escapeValue(string $value): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $value);
        $escaped = str_replace('\\', '\\\\', $normalized);
        $escaped = str_replace(',', '\\,', $escaped);
        $escaped = str_replace(';', '\\;', $escaped);

        return str_replace("\n", '\\n', $escaped);
    }

    /**
     * Fold a content line to at most 75 UTF-8 octets using CRLF + single space (RFC 6350 Section 3.2).
     */
    public static function foldLine(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $segments = [];
        $current = '';
        $currentBytes = 0;
        $charCount = mb_strlen($line, 'UTF-8');
        $limit = 75;

        for ($i = 0; $i < $charCount; $i++) {
            $char = mb_substr($line, $i, 1, 'UTF-8');
            $charBytes = strlen($char);

            if ($currentBytes > 0 && ($currentBytes + $charBytes) > $limit) {
                $segments[] = $current;
                $current = ' '.$char;
                $currentBytes = 1 + $charBytes;
                $limit = 75;
            } else {
                $current .= $char;
                $currentBytes += $charBytes;
            }
        }

        if ($current !== '') {
            $segments[] = $current;
        }

        return implode("\r\n", $segments);
    }

    private function collectSourceText(OcrResult $result): string
    {
        if (trim($result->text) !== '') {
            return $result->text;
        }

        $parts = [];
        foreach ($result->pages as $page) {
            $pageText = trim($page->text());
            if ($pageText !== '') {
                $parts[] = $pageText;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @return list<string>
     */
    private function extractEmails(OcrResult $result, string $sourceText): array
    {
        $found = [];

        foreach ($result->extractedFields as $key => $value) {
            if (is_string($value) && str_contains(strtolower((string) $key), 'email')) {
                $trimmed = trim($value);
                if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false) {
                    $found[] = $trimmed;
                }
            }
        }

        if (preg_match_all('/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,24}\b/', $sourceText, $matches) > 0) {
            foreach ($matches[0] as $email) {
                $found[] = $email;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @return list<string>
     */
    private function extractPhones(OcrResult $result, string $sourceText): array
    {
        $found = [];

        foreach ($result->extractedFields as $key => $value) {
            if (is_string($value) && (str_contains(strtolower((string) $key), 'phone') || str_contains(strtolower((string) $key), 'tel'))) {
                $trimmed = trim($value);
                if (strlen((string) preg_replace('/\D+/', '', $trimmed)) >= 7) {
                    $found[] = $trimmed;
                }
            }
        }

        $pattern = '/(?<![\dA-Za-z])(?:\+\d{1,3}[ \-.]?(?:\(\d{1,4}\)[ \-.]?)?|\(\d{2,5}\)[ \-.]?|\d{2,5}[ \-.])\d{2,5}(?:[ \-.]\d{2,5}){1,3}(?![\dA-Za-z])/';
        if (preg_match_all($pattern, $sourceText, $matches) > 0) {
            foreach ($matches[0] as $candidate) {
                $trimmed = trim($candidate);
                $digits = (string) preg_replace('/\D+/', '', $trimmed);
                if (strlen($digits) >= 7 && strlen($digits) <= 15 && ! $this->looksLikeDate($trimmed)) {
                    if (str_starts_with($trimmed, '+') || str_contains($trimmed, '(') || strlen($digits) >= 10) {
                        $found[] = $trimmed;
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @return list<string>
     */
    private function extractUrls(OcrResult $result, string $sourceText): array
    {
        $found = [];

        foreach ($result->extractedFields as $key => $value) {
            if (is_string($value) && (str_contains(strtolower((string) $key), 'url') || str_contains(strtolower((string) $key), 'website'))) {
                $trimmed = trim($value);
                if (preg_match('#^https?://#i', $trimmed) === 1) {
                    $found[] = $trimmed;
                }
            }
        }

        if (preg_match_all('#https?://[^\s<>"\')]+#i', $sourceText, $matches) > 0) {
            foreach ($matches[0] as $url) {
                $clean = rtrim($url, '.,;:');
                if (filter_var($clean, FILTER_VALIDATE_URL) !== false) {
                    $found[] = $clean;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function extractFullName(OcrResult $result, array $options): string
    {
        if (is_string($options['full_name'] ?? null) && trim($options['full_name']) !== '') {
            return trim($options['full_name']);
        }

        foreach (['full_name', 'name', 'contact_name'] as $key) {
            $value = $result->extractedFields[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        $firstLine = trim((string) (preg_split('/\R/', $this->collectSourceText($result))[0] ?? ''));
        if ($firstLine !== '' && mb_strlen($firstLine, 'UTF-8') <= 80 && ! str_contains($firstLine, '@')) {
            return $firstLine;
        }

        return $result->id !== '' ? $result->id : 'OCR Contact';
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function extractOrganization(OcrResult $result, array $options): ?string
    {
        if (is_string($options['organization'] ?? null) && trim($options['organization']) !== '') {
            return trim($options['organization']);
        }

        foreach (['organization', 'org', 'company'] as $key) {
            $value = $result->extractedFields[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function sanitizeTelUri(string $phone): string
    {
        $clean = (string) preg_replace('/[^0-9+\-()]/', '', $phone);

        return $clean !== '' ? $clean : '0';
    }

    private function looksLikeDate(string $candidate): bool
    {
        return preg_match('/^\d{4}[ \-.]\d{2}[ \-.]\d{2}$/', $candidate) === 1
            || preg_match('/^\d{1,2}[ \-.]\d{1,2}[ \-.]\d{2,4}$/', $candidate) === 1;
    }

    private function deterministicUid(OcrResult $result): string
    {
        $hash = hash('sha256', ($result->id !== '' ? $result->id : 'ocr').'|'.$result->fileHash);

        return sprintf(
            '%s-%s-4%s-a%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 12, 3),
            substr($hash, 15, 3),
            substr($hash, 18, 12),
        );
    }
}
