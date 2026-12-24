<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;

/**
 * RFC 5545 iCalendar (.ics) exporter extracting valid calendar dates from OCR text
 * and extracted fields into all-day VEVENT entries with CRLF line folding.
 *
 * @api
 */
final class IcsExporter implements OcrExporter
{
    /** @var array<string, int> */
    private const array MONTHS = [
        'jan' => 1, 'january' => 1,
        'feb' => 2, 'february' => 2,
        'mar' => 3, 'march' => 3,
        'apr' => 4, 'april' => 4,
        'may' => 5,
        'jun' => 6, 'june' => 6,
        'jul' => 7, 'july' => 7,
        'aug' => 8, 'august' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9,
        'oct' => 10, 'october' => 10,
        'nov' => 11, 'november' => 11,
        'dec' => 12, 'december' => 12,
    ];

    public function format(): ExportFormat
    {
        return ExportFormat::Ics;
    }

    public function mimeType(): string
    {
        return 'text/calendar; charset=UTF-8';
    }

    public function extension(): string
    {
        return 'ics';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $events = $this->extractEvents($result, $options);
        $stamp = gmdate('Ymd\THis\Z');

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Phoenixpev Anagnosis//OCR Export//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
        ];

        foreach ($events as $index => $event) {
            $dtStart = $event['date']->format('Ymd');
            $dtEnd = $event['date']->modify('+1 day')->format('Ymd');
            $uidHash = hash('sha256', $result->id.'|'.$dtStart.'|'.$event['summary'].'|'.$index);

            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:'.$uidHash.'@anagnosis.local';
            $lines[] = 'DTSTAMP:'.$stamp;
            $lines[] = 'DTSTART;VALUE=DATE:'.$dtStart;
            $lines[] = 'DTEND;VALUE=DATE:'.$dtEnd;
            $lines[] = 'SUMMARY:'.VcfExporter::escapeValue($event['summary']);
            if ($event['description'] !== '') {
                $lines[] = 'DESCRIPTION:'.VcfExporter::escapeValue($event['description']);
            }
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';

        $folded = array_map(static fn (string $line): string => VcfExporter::foldLine($line), $lines);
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
     * @param  array<string, mixed>  $options
     * @return list<array{date: \DateTimeImmutable, summary: string, description: string}>
     */
    private function extractEvents(OcrResult $result, array $options): array
    {
        $events = [];
        $seen = [];
        $defaultSummary = is_string($options['summary'] ?? null) && trim($options['summary']) !== ''
            ? trim($options['summary'])
            : 'Document date';

        foreach ($result->extractedFields as $key => $value) {
            if (! is_string($value)) {
                continue;
            }
            foreach ($this->findDatesInLine($value) as $date) {
                $keyStr = $date->format('Y-m-d').'|'.$key;
                if (isset($seen[$keyStr])) {
                    continue;
                }
                $seen[$keyStr] = true;
                $events[] = [
                    'date' => $date,
                    'summary' => ucfirst(str_replace(['_', '-'], ' ', (string) $key)),
                    'description' => trim($value),
                ];
            }
        }

        $sourceText = trim($result->text);
        if ($sourceText === '' && $result->pages !== []) {
            $sourceText = implode("\n", array_map(static fn ($page): string => $page->text(), $result->pages));
        }

        $rawLines = preg_split('/\R/', $sourceText) ?: [];
        foreach ($rawLines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }
            foreach ($this->findDatesInLine($line) as $date) {
                $dateKey = $date->format('Y-m-d');
                if (isset($seen[$dateKey])) {
                    continue;
                }
                $seen[$dateKey] = true;
                $events[] = [
                    'date' => $date,
                    'summary' => mb_substr($line, 0, 80, 'UTF-8') ?: $defaultSummary,
                    'description' => mb_substr($line, 0, 240, 'UTF-8'),
                ];
            }
        }

        return $events;
    }

    /**
     * @return list<\DateTimeImmutable>
     */
    private function findDatesInLine(string $line): array
    {
        $dates = [];
        $utc = new \DateTimeZone('UTC');

        // ISO: YYYY-MM-DD or YYYY/MM/DD or YYYY.MM.DD
        if (preg_match_all('/(?<!\d)(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?!\d)/', $line, $isoMatches, PREG_SET_ORDER) > 0) {
            foreach ($isoMatches as $match) {
                $y = (int) $match[1];
                $m = (int) $match[2];
                $d = (int) $match[3];
                if ($y >= 1900 && $y <= 2199 && checkdate($m, $d, $y)) {
                    $dates[] = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, $d), $utc);
                }
            }
        }

        // Numeric DMY/MDY: DD/MM/YYYY or MM/DD/YYYY
        if (preg_match_all('/(?<!\d)(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})(?!\d)/', $line, $numMatches, PREG_SET_ORDER) > 0) {
            foreach ($numMatches as $match) {
                $a = (int) $match[1];
                $b = (int) $match[2];
                $y = (int) $match[3];
                if ($y < 1900 || $y > 2199) {
                    continue;
                }
                if ($a > 12 && checkdate($b, $a, $y)) {
                    $dates[] = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $b, $a), $utc);
                } elseif (checkdate($a, $b, $y)) {
                    $dates[] = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $a, $b), $utc);
                } elseif (checkdate($b, $a, $y)) {
                    $dates[] = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $b, $a), $utc);
                }
            }
        }

        // English month-first: Jan 15, 2026 / January 15 2026
        if (preg_match_all('/\b(Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t|tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})\b/i', $line, $mfMatches, PREG_SET_ORDER) > 0) {
            foreach ($mfMatches as $match) {
                $month = self::MONTHS[strtolower($match[1])] ?? 0;
                $day = (int) $match[2];
                $year = (int) $match[3];
                if ($month > 0 && $year >= 1900 && $year <= 2199 && checkdate($month, $day, $year)) {
                    $dates[] = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day), $utc);
                }
            }
        }

        // English day-first: 15 Jan 2026 / 15 January 2026
        if (preg_match_all('/\b(\d{1,2})(?:st|nd|rd|th)?\s+(Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t|tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?),?\s+(\d{4})\b/i', $line, $dfMatches, PREG_SET_ORDER) > 0) {
            foreach ($dfMatches as $match) {
                $day = (int) $match[1];
                $month = self::MONTHS[strtolower($match[2])] ?? 0;
                $year = (int) $match[3];
                if ($month > 0 && $year >= 1900 && $year <= 2199 && checkdate($month, $day, $year)) {
                    $dates[] = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day), $utc);
                }
            }
        }

        return $dates;
    }
}
