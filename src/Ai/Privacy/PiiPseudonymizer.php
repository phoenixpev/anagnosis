<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Privacy;

use Phoenixpev\Anagnosis\Data\PiiFinding;
use Phoenixpev\Anagnosis\Support\PiiDetector;

/**
 * Reversible, deterministic placeholder pseudonymizer backed by `PiiDetector`.
 *
 * Replaces detected personal data spans with typed placeholders (`[EMAIL_1]`,
 * `[PHONE_1]`, `[IBAN_1]`, `[CARD_1]`, `[NATIONAL_ID_1]`) consistently across
 * document text and prompt, and restores placeholders in a single non-recursive pass.
 *
 * @api
 */
final class PiiPseudonymizer
{
    public function __construct(
        private readonly PiiDetector $piiDetector = new PiiDetector,
    ) {}

    /**
     * Pseudonymize document text and prompt together so identical entities share
     * the same deterministic placeholder across both strings.
     *
     * `count` reports the total number of replaced occurrences (duplicate mentions
     * increment `count` while reusing the same entry in `map`).
     *
     * @return array{
     *     maskedText: ?string,
     *     maskedPrompt: string,
     *     map: array<string, string>,
     *     count: int
     * }
     */
    public function pseudonymize(
        #[\SensitiveParameter] ?string $documentText,
        #[\SensitiveParameter] string $prompt = '',
    ): array {
        /** @var array<string, string> $entityToPlaceholder */
        $entityToPlaceholder = [];

        /** @var array<string, string> $placeholderToRaw */
        $placeholderToRaw = [];

        /** @var array<string, int> $counters */
        $counters = [];

        $existingSource = ($documentText ?? '')."\n".$prompt;
        $totalReplaced = 0;
        $maskedDocument = $documentText;

        if ($documentText !== null) {
            [$maskedDocument, $docCount] = $this->replaceSpans(
                text: $documentText,
                existingSource: $existingSource,
                entityToPlaceholder: $entityToPlaceholder,
                placeholderToRaw: $placeholderToRaw,
                counters: $counters,
            );
            $totalReplaced += $docCount;
        }

        [$maskedPrompt, $promptCount] = $this->replaceSpans(
            text: $prompt,
            existingSource: $existingSource,
            entityToPlaceholder: $entityToPlaceholder,
            placeholderToRaw: $placeholderToRaw,
            counters: $counters,
        );
        $totalReplaced += $promptCount;

        return [
            'maskedText' => $maskedDocument,
            'maskedPrompt' => $maskedPrompt,
            'map' => $placeholderToRaw,
            'count' => $totalReplaced,
        ];
    }

    /**
     * Restore typed placeholders back to their original values in a single pass.
     *
     * Using `strtr()` guarantees longest-placeholder-first matching (so `[EMAIL_1]`
     * never corrupts `[EMAIL_10]`) and prevents restored values from being re-scanned.
     *
     * @param  array<string, string>  $map  Map of placeholder token => original raw value
     */
    public function restore(
        string $text,
        #[\SensitiveParameter] array $map,
    ): string {
        if ($text === '' || $map === []) {
            return $text;
        }

        /** @var array<string, string> $filtered */
        $filtered = [];
        foreach ($map as $placeholder => $original) {
            if ($placeholder !== '') {
                $filtered[$placeholder] = $original;
            }
        }

        if ($filtered === []) {
            return $text;
        }

        return strtr($text, $filtered);
    }

    /**
     * Ensure debug dumps never expose internal state or raw personal data.
     *
     * @return array{detector: class-string<PiiDetector>}
     */
    public function __debugInfo(): array
    {
        return [
            'detector' => $this->piiDetector::class,
        ];
    }

    /**
     * @param  array<string, string>  $entityToPlaceholder
     * @param  array<string, string>  $placeholderToRaw
     * @param  array<string, int>  $counters
     * @return array{0: string, 1: int}
     */
    private function replaceSpans(
        #[\SensitiveParameter] string $text,
        #[\SensitiveParameter] string $existingSource,
        array &$entityToPlaceholder,
        array &$placeholderToRaw,
        array &$counters,
    ): array {
        if ($text === '') {
            return ['', 0];
        }

        $findings = $this->piiDetector->detect($text);
        if ($findings === []) {
            return [$text, 0];
        }

        usort(
            $findings,
            static fn (PiiFinding $a, PiiFinding $b): int => $a->startOffset <=> $b->startOffset,
        );

        /** @var list<array{start: int, end: int, placeholder: string}> $replacements */
        $replacements = [];

        foreach ($findings as $finding) {
            $length = $finding->endOffset - $finding->startOffset;
            if ($length <= 0) {
                continue;
            }

            $raw = mb_substr($text, $finding->startOffset, $length, 'UTF-8');
            $entityKey = $finding->type.'|'.$this->normalizeEntityKey($finding->type, $raw);

            if (! isset($entityToPlaceholder[$entityKey])) {
                $placeholder = $this->allocatePlaceholder($finding->type, $existingSource, $placeholderToRaw, $counters);
                $entityToPlaceholder[$entityKey] = $placeholder;
                $placeholderToRaw[$placeholder] = $raw;
            }

            $replacements[] = [
                'start' => $finding->startOffset,
                'end' => $finding->endOffset,
                'placeholder' => $entityToPlaceholder[$entityKey],
            ];
        }

        if ($replacements === []) {
            return [$text, 0];
        }

        // Apply replacements from right to left so character offsets remain valid.
        usort(
            $replacements,
            static fn (array $a, array $b): int => $b['start'] <=> $a['start'],
        );

        $previousStart = PHP_INT_MAX;
        $replacedCount = 0;

        foreach ($replacements as $replacement) {
            if ($replacement['end'] > $previousStart) {
                continue;
            }

            $prefix = mb_substr($text, 0, $replacement['start'], 'UTF-8');
            $suffix = mb_substr($text, $replacement['end'], null, 'UTF-8');
            $text = $prefix.$replacement['placeholder'].$suffix;
            $previousStart = $replacement['start'];
            $replacedCount++;
        }

        return [$text, $replacedCount];
    }

    /**
     * @param  array<string, string>  $placeholderToRaw
     * @param  array<string, int>  $counters
     */
    private function allocatePlaceholder(
        string $type,
        #[\SensitiveParameter] string $existingSource,
        array $placeholderToRaw,
        array &$counters,
    ): string {
        $prefix = $this->placeholderPrefix($type);
        $index = $counters[$prefix] ?? 0;

        do {
            $index++;
            $candidate = '['.$prefix.'_'.$index.']';
        } while (isset($placeholderToRaw[$candidate]) || str_contains($existingSource, $candidate));

        $counters[$prefix] = $index;

        return $candidate;
    }

    private function placeholderPrefix(string $type): string
    {
        return match ($type) {
            'email' => 'EMAIL',
            'iban' => 'IBAN',
            'payment_card' => 'CARD',
            'phone' => 'PHONE',
            'national_id' => 'NATIONAL_ID',
            default => strtoupper($type),
        };
    }

    private function normalizeEntityKey(string $type, #[\SensitiveParameter] string $raw): string
    {
        return match ($type) {
            'email' => strtolower(trim($raw)),
            'iban', 'payment_card', 'national_id' => strtoupper((string) preg_replace('/[\s\-]+/', '', $raw)),
            'phone' => (string) preg_replace('/\D+/', '', $raw),
            default => trim($raw),
        };
    }
}
