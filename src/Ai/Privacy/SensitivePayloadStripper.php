<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Privacy;

use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\PiiFinding;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\PiiDetector;

/**
 * Deterministically strips `->sensitive()` / `->pii()` field values and redaction-zone
 * words from outbound AI requests before an external provider sees the payload, and
 * optionally pseudonymizes detected PII spans into typed placeholders.
 *
 * @api
 */
final class SensitivePayloadStripper
{
    public const string PLACEHOLDER = LogRedactor::REDACTED;

    public function __construct(
        private readonly PiiDetector $piiDetector = new PiiDetector,
    ) {}

    /**
     * Metadata keys whose values are stripped before leaving the trust boundary.
     *
     * @var list<string>
     */
    private const array RESERVED_METADATA_KEYS = [
        'sensitive_values',
        'redaction_zones',
        'pii',
        'sensitive',
        'pdf_password',
        'password',
        'api_key',
        'token',
        'secret',
    ];

    /**
     * @param  array<string, mixed>  $sensitiveValues
     * @param  list<mixed>  $redactionZones  Zone definitions (BoundingBox, array with bbox/page, or raw words)
     * @return array{request: AiRequest, stripped_keys: list<string>, pseudonymized_count: int}
     */
    public function strip(
        AiRequest $request,
        array $sensitiveValues = [],
        array $redactionZones = [],
        ?OcrResult $ocrResult = null,
        ?PrivacyProfile $profile = null,
        bool $pseudonymizePii = false,
    ): array {
        $shouldPseudonymize = $pseudonymizePii || (($request->metadata['pseudonymize_pii'] ?? false) === true);

        if (
            $profile !== null
            && $profile->locality !== DataLocality::External
            && ! $profile->requiresConsent
        ) {
            if (! $shouldPseudonymize) {
                return [
                    'request' => $request,
                    'stripped_keys' => [],
                    'pseudonymized_count' => $request->pseudonymizedCount,
                ];
            }

            $mapping = [];
            $counters = [];
            $documentText = $request->documentText;
            $prompt = $request->prompt;
            $replacedTotal = 0;

            if ($documentText !== null) {
                [$documentText, $docCount] = $this->pseudonymizeText($documentText, $mapping, $counters);
                $replacedTotal += $docCount;
            }

            [$prompt, $promptCount] = $this->pseudonymizeText($prompt, $mapping, $counters);
            $replacedTotal += $promptCount;
            $pseudonymizedCount = $request->pseudonymizedCount + $replacedTotal;

            return [
                'request' => new AiRequest(
                    prompt: $prompt,
                    systemPrompt: $request->systemPrompt,
                    actionKey: $request->actionKey,
                    scope: $request->scope,
                    documentText: $documentText,
                    imagePaths: $request->imagePaths,
                    responseSchema: $request->responseSchema,
                    temperature: $request->temperature,
                    maxOutputTokens: $request->maxOutputTokens,
                    stream: $request->stream,
                    strippedSensitiveFields: $request->strippedSensitiveFields,
                    pseudonymizedCount: $pseudonymizedCount,
                    metadata: $request->metadata,
                ),
                'stripped_keys' => [],
                'pseudonymized_count' => $pseudonymizedCount,
            ];
        }

        $mergedSensitiveValues = $sensitiveValues;
        if (isset($request->metadata['sensitive_values']) && is_array($request->metadata['sensitive_values'])) {
            foreach ($request->metadata['sensitive_values'] as $key => $value) {
                if (is_string($key) && ! array_key_exists($key, $mergedSensitiveValues)) {
                    $mergedSensitiveValues[$key] = $value;
                }
            }
        }

        $mergedRedactionZones = $redactionZones;
        if (isset($request->metadata['redaction_zones']) && is_array($request->metadata['redaction_zones'])) {
            foreach ($request->metadata['redaction_zones'] as $zone) {
                $mergedRedactionZones[] = $zone;
            }
        }

        $flatSensitive = $this->flattenSensitiveValues($mergedSensitiveValues);
        $redactionEntries = $this->extractRedactionWords($mergedRedactionZones, $ocrResult);

        $prompt = $request->prompt;
        $systemPrompt = $request->systemPrompt;
        $documentText = $request->documentText;
        $strippedKeys = [];
        $sentinel = "\x1E\x1F".bin2hex(random_bytes(8))."\x1F\x1E";

        // Longer values are stripped first so partial substrings cannot leave fragments behind.
        usort(
            $flatSensitive,
            static fn (array $a, array $b): int => mb_strlen($b['value'], 'UTF-8') <=> mb_strlen($a['value'], 'UTF-8'),
        );

        foreach ($flatSensitive as $entry) {
            [$prompt, $replaced] = $this->replaceSensitiveValue($prompt, $entry['value'], $sentinel);

            if ($documentText !== null) {
                [$documentText, $docChanged] = $this->replaceSensitiveValue($documentText, $entry['value'], $sentinel);
                $replaced = $replaced || $docChanged;
            }

            if ($systemPrompt !== null) {
                [$systemPrompt, $sysChanged] = $this->replaceSensitiveValue($systemPrompt, $entry['value'], $sentinel);
                $replaced = $replaced || $sysChanged;
            }

            if ($replaced) {
                $strippedKeys[] = $entry['key'];
            }
        }

        usort(
            $redactionEntries,
            static fn (array $a, array $b): int => mb_strlen($b['word'], 'UTF-8') <=> mb_strlen($a['word'], 'UTF-8'),
        );

        foreach ($redactionEntries as $entry) {
            [$prompt, $replaced] = $this->replaceRedactedWord($prompt, $entry['word'], $sentinel);

            if ($documentText !== null) {
                [$documentText, $docChanged] = $this->replaceRedactedWord($documentText, $entry['word'], $sentinel);
                $replaced = $replaced || $docChanged;
            }

            if ($replaced) {
                $strippedKeys[] = $entry['key'];
            }
        }

        $sanitizedMetadata = $this->sanitizeMetadata($request->metadata, $flatSensitive, $strippedKeys, $sentinel);
        $prompt = str_replace($sentinel, self::PLACEHOLDER, $prompt);
        $systemPrompt = $systemPrompt !== null ? str_replace($sentinel, self::PLACEHOLDER, $systemPrompt) : null;
        $documentText = $documentText !== null ? str_replace($sentinel, self::PLACEHOLDER, $documentText) : null;
        $sanitizedMetadata = $this->finalizeMetadataSentinels($sanitizedMetadata, $sentinel);

        $pseudonymizedCount = $request->pseudonymizedCount;
        if ($shouldPseudonymize) {
            $mapping = [];
            $counters = [];

            if ($documentText !== null) {
                [$documentText, $docCount] = $this->pseudonymizeText($documentText, $mapping, $counters);
                $pseudonymizedCount += $docCount;
            }

            [$prompt, $promptCount] = $this->pseudonymizeText($prompt, $mapping, $counters);
            $pseudonymizedCount += $promptCount;
        }

        $allStripped = array_values(array_unique([
            ...$request->strippedSensitiveFields,
            ...$strippedKeys,
        ]));

        return [
            'request' => new AiRequest(
                prompt: $prompt,
                systemPrompt: $systemPrompt,
                actionKey: $request->actionKey,
                scope: $request->scope,
                documentText: $documentText,
                imagePaths: $request->imagePaths,
                responseSchema: $request->responseSchema,
                temperature: $request->temperature,
                maxOutputTokens: $request->maxOutputTokens,
                stream: $request->stream,
                strippedSensitiveFields: $allStripped,
                pseudonymizedCount: $pseudonymizedCount,
                metadata: $sanitizedMetadata,
            ),
            'stripped_keys' => $allStripped,
            'pseudonymized_count' => $pseudonymizedCount,
        ];
    }

    /**
     * @param  array<string, string>  $mapping
     * @param  array<string, int>  $counters
     * @return array{0: string, 1: int}
     */
    private function pseudonymizeText(string $text, array &$mapping, array &$counters): array
    {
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
            $entityKey = $finding->type.'|'.$this->normalizePiiKey($finding->type, $raw);

            if (! isset($mapping[$entityKey])) {
                $prefix = $this->placeholderPrefix($finding->type);
                $counters[$prefix] = ($counters[$prefix] ?? 0) + 1;
                $mapping[$entityKey] = '['.$prefix.'_'.$counters[$prefix].']';
            }

            $replacements[] = [
                'start' => $finding->startOffset,
                'end' => $finding->endOffset,
                'placeholder' => $mapping[$entityKey],
            ];
        }

        if ($replacements === []) {
            return [$text, 0];
        }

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

    private function normalizePiiKey(string $type, string $raw): string
    {
        return match ($type) {
            'email' => strtolower(trim($raw)),
            'iban', 'payment_card', 'national_id' => strtoupper((string) preg_replace('/[\s\-]+/', '', $raw)),
            'phone' => (string) preg_replace('/\D+/', '', $raw),
            default => trim($raw),
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<array{key: string, value: string}>
     */
    private function flattenSensitiveValues(array $values, string $prefix = ''): array
    {
        $result = [];

        foreach ($values as $key => $value) {
            $fullKey = $prefix === '' ? $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $nested = [];
                foreach ($value as $nestedKey => $nestedValue) {
                    $nested[(string) $nestedKey] = $nestedValue;
                }

                foreach ($this->flattenSensitiveValues($nested, $fullKey) as $item) {
                    $result[] = $item;
                }

                continue;
            }

            if (is_string($value) || is_int($value) || is_float($value)) {
                $trimmed = trim((string) $value);
                if ($trimmed !== '') {
                    $result[] = ['key' => $fullKey, 'value' => $trimmed];
                }
            }
        }

        return $result;
    }

    /**
     * @param  list<mixed>  $redactionZones
     * @return list<array{key: string, word: string}>
     */
    private function extractRedactionWords(array $redactionZones, ?OcrResult $ocrResult): array
    {
        $entries = [];

        foreach ($redactionZones as $zone) {
            if (is_string($zone)) {
                $trimmed = trim($zone);
                if ($trimmed !== '') {
                    $entries[] = ['key' => 'redaction_zone', 'word' => $trimmed];
                }

                continue;
            }

            if ($ocrResult === null) {
                continue;
            }

            $bbox = null;
            $pageTarget = null;

            if ($zone instanceof BoundingBox) {
                $bbox = $zone;
            } elseif (is_array($zone)) {
                if (isset($zone['page']) && is_int($zone['page'])) {
                    $pageTarget = $zone['page'];
                } elseif (isset($zone['page_target']) && is_int($zone['page_target'])) {
                    $pageTarget = $zone['page_target'];
                }

                if (isset($zone['bbox']) && $zone['bbox'] instanceof BoundingBox) {
                    $bbox = $zone['bbox'];
                } elseif (isset($zone['bbox']) && is_array($zone['bbox'])) {
                    $bbox = BoundingBox::fromArray($this->stringKeyedArray($zone['bbox']));
                } elseif (isset($zone['x'], $zone['y'], $zone['w'], $zone['h'])) {
                    $bbox = BoundingBox::fromArray($this->stringKeyedArray($zone));
                }
            }

            if ($bbox === null) {
                continue;
            }

            foreach ($ocrResult->pages as $page) {
                if ($pageTarget !== null && $page->pageNumber !== $pageTarget) {
                    continue;
                }

                foreach ($page->words as $word) {
                    if (
                        $bbox->intersects($word->bbox)
                        || $bbox->containsPoint($word->bbox->centerX(), $word->bbox->centerY())
                    ) {
                        $trimmedWord = trim($word->text);
                        if ($trimmedWord !== '') {
                            $entries[] = [
                                'key' => 'redaction_zone:p'.$page->pageNumber,
                                'word' => $trimmedWord,
                            ];
                        }
                    }
                }
            }
        }

        return $entries;
    }

    /**
     * @param  non-empty-string  $sentinel
     * @return array{string, bool}
     */
    private function replaceSensitiveValue(string $text, string $value, string $sentinel): array
    {
        if ($text === '' || $value === '') {
            return [$text, false];
        }

        $segments = explode($sentinel, $text);
        $changed = false;
        $length = mb_strlen($value, 'UTF-8');

        foreach ($segments as $index => $segment) {
            if ($segment === '') {
                continue;
            }

            if ($length >= 3) {
                $count = 0;
                $updated = str_ireplace($value, $sentinel, $segment, $count);
                if ($count > 0) {
                    $segment = $updated;
                    $changed = true;
                }

                // Match OCR spacing/hyphen variations for identifier-like values containing digits.
                $compact = (string) preg_replace('/[\s\-]+/', '', $value);
                if (strlen($compact) >= 4 && preg_match('/\d/', $compact) === 1) {
                    $chars = preg_split('//u', $compact, -1, PREG_SPLIT_NO_EMPTY);
                    if (is_array($chars)) {
                        $pattern = '/'.implode('[\s\-]*', array_map(
                            static fn (string $ch): string => preg_quote($ch, '/'),
                            $chars,
                        )).'/iu';

                        // Guard again so a second pass cannot touch sentinels inserted above.
                        $innerSegments = explode($sentinel, $segment);
                        foreach ($innerSegments as $innerIndex => $innerSegment) {
                            if ($innerSegment === '') {
                                continue;
                            }

                            $pregCount = 0;
                            $pregUpdated = preg_replace($pattern, $sentinel, $innerSegment, -1, $pregCount);
                            if (is_string($pregUpdated) && $pregCount > 0) {
                                $innerSegments[$innerIndex] = $pregUpdated;
                                $changed = true;
                            }
                        }

                        $segment = implode($sentinel, $innerSegments);
                    }
                }

                $segments[$index] = $segment;

                continue;
            }

            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($value, '/').'(?![\p{L}\p{N}])/iu';
            $pregCount = 0;
            $updated = preg_replace($pattern, $sentinel, $segment, -1, $pregCount);
            if (is_string($updated) && $pregCount > 0) {
                $segments[$index] = $updated;
                $changed = true;
            }
        }

        return [implode($sentinel, $segments), $changed];
    }

    /**
     * @param  non-empty-string  $sentinel
     * @return array{string, bool}
     */
    private function replaceRedactedWord(string $text, string $word, string $sentinel): array
    {
        if ($text === '' || $word === '') {
            return [$text, false];
        }

        $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/iu';
        $segments = explode($sentinel, $text);
        $changed = false;

        foreach ($segments as $index => $segment) {
            if ($segment === '') {
                continue;
            }

            $count = 0;
            $updated = preg_replace($pattern, $sentinel, $segment, -1, $count);
            if (is_string($updated) && $count > 0) {
                $segments[$index] = $updated;
                $changed = true;
            }
        }

        return [implode($sentinel, $segments), $changed];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  list<array{key: string, value: string}>  $flatSensitive
     * @param  list<string>  $strippedKeys
     * @param  non-empty-string  $sentinel
     * @return array<string, mixed>
     */
    private function sanitizeMetadata(array $metadata, array $flatSensitive, array &$strippedKeys, string $sentinel): array
    {
        $sanitized = [];

        foreach ($metadata as $key => $value) {
            $normalizedKey = strtolower(str_replace('-', '_', $key));
            if (in_array($normalizedKey, self::RESERVED_METADATA_KEYS, true)) {
                $strippedKeys[] = $key;

                continue;
            }

            if (is_string($value)) {
                $cleaned = $value;
                foreach ($flatSensitive as $entry) {
                    [$cleaned, $changed] = $this->replaceSensitiveValue($cleaned, $entry['value'], $sentinel);
                    if ($changed) {
                        $strippedKeys[] = $entry['key'];
                    }
                }
                $sanitized[$key] = $cleaned;

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeNestedMetadata($value, $flatSensitive, $strippedKeys, $sentinel);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  list<array{key: string, value: string}>  $flatSensitive
     * @param  list<string>  $strippedKeys
     * @param  non-empty-string  $sentinel
     * @return array<array-key, mixed>
     */
    private function sanitizeNestedMetadata(array $values, array $flatSensitive, array &$strippedKeys, string $sentinel): array
    {
        $sanitized = [];

        foreach ($values as $key => $value) {
            if (is_string($key)) {
                $normalizedKey = strtolower(str_replace('-', '_', $key));
                if (in_array($normalizedKey, self::RESERVED_METADATA_KEYS, true)) {
                    $strippedKeys[] = $key;

                    continue;
                }
            }

            if (is_string($value)) {
                $cleaned = $value;
                foreach ($flatSensitive as $entry) {
                    [$cleaned, $changed] = $this->replaceSensitiveValue($cleaned, $entry['value'], $sentinel);
                    if ($changed) {
                        $strippedKeys[] = $entry['key'];
                    }
                }
                $sanitized[$key] = $cleaned;

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeNestedMetadata($value, $flatSensitive, $strippedKeys, $sentinel);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $values
     * @return array<TKey, mixed>
     */
    private function finalizeMetadataSentinels(array $values, string $sentinel): array
    {
        $resolved = [];

        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $resolved[$key] = str_replace($sentinel, self::PLACEHOLDER, $value);
            } elseif (is_array($value)) {
                $resolved[$key] = $this->finalizeMetadataSentinels($value, $sentinel);
            } else {
                $resolved[$key] = $value;
            }
        }

        return $resolved;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }
}
