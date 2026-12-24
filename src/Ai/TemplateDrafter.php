<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai;

use Phoenixpev\Anagnosis\Contracts\AiProvider;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Enums\ExtractionStrategy;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\TemplateMode;
use Phoenixpev\Anagnosis\Enums\ZoneType;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Templates\TemplatePackValidator;
use Phoenixpev\Anagnosis\Templates\TransformPipeline;

/**
 * One-time AI-assisted template drafting helper.
 *
 * Callers MUST enforce user consent verification and privacy boundaries before invoking
 * `draft()`. Proposals are stripped of forbidden executable/base64 keys, unsafe regexes
 * are removed, and the resulting v1 candidate is validated strictly via
 * `TemplatePackValidator`.
 *
 * @api
 */
final class TemplateDrafter
{
    private const int MAX_PROMPT_LINES = 120;

    private const int MAX_PROMPT_BYTES = 16_384;

    /** @var list<string> */
    private const array ALLOWED_TEMPLATE_KEYS = [
        'slug',
        'name',
        'description',
        'target_key',
        'ocr_profile',
        'mode',
        'schema_version',
        'version',
        'filename_pattern',
        'auto_tags',
        'definition',
    ];

    /** @var list<string> */
    private const array ALLOWED_ZONE_KEYS = [
        'id',
        'type',
        'key',
        'label',
        'page_target',
        'bbox',
        'text',
        'weight',
        'required',
        'fuzzy_tolerance',
        'strategy',
        'anchor_text',
        'direction',
        'pattern',
        'capture_group',
        'target_field_path',
        'transforms',
        'fallbacks',
        'zonal_reocr',
        'dual_profile_check',
        'when',
        'columns',
        'skip_header_rows',
        'stop_pattern',
        'max_distance',
        'options',
    ];

    /** @var list<string> */
    private const array ALLOWED_DIRECTIONS = [
        'right_of',
        'below',
        'left_of',
        'above',
    ];

    /** @var list<string> */
    private const array ALLOWED_VISUAL_HASH_KEYS = [
        'header_dhash',
        'full_dhash',
    ];

    /** @var list<string> */
    private const array ALLOWED_MARGIN_MASK_KEYS = [
        'top_pct',
        'bottom_pct',
        'left_pct',
        'right_pct',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_KEYS = [
        'image',
        'images',
        'image_data',
        'image_base64',
        'thumbnail',
        'preview',
        'screenshot',
        'bitmap',
        'png',
        'jpg',
        'jpeg',
        'webp',
        'gif',
        'tiff',
        'pdf_data',
        'raw_bytes',
        'base64',
        'data_uri',
        'data_url',
        'blob',
        'binary',
        'file_content',
        'code',
        'script',
        'eval',
        'exec',
        'shell',
        'command',
        'cmd',
        'php',
        'javascript',
        'js',
        'html',
        'callback',
        'closure',
        'callable',
        'handler',
        'class',
        'method',
        'function',
        'sql',
        'query',
        'template_code',
        'expression',
        'webhook',
        'endpoint',
        '__proto__',
        'constructor',
        'prototype',
    ];

    public function __construct(
        private readonly StructuredOutputNegotiator $negotiator = new StructuredOutputNegotiator,
        private readonly TemplatePackValidator $validator = new TemplatePackValidator,
    ) {}

    /**
     * Propose a strictly validated schema v1 `OcrTemplateData` candidate.
     *
     * @param  array<string, mixed>  $targetSchema
     *
     * @throws OcrException
     */
    public function draft(
        OcrResult $ocrResult,
        array $targetSchema,
        AiProvider $provider,
        ?string $suggestedName = null,
        ?string $suggestedSlug = null,
    ): OcrTemplateData {
        $draftSchema = $this->buildDraftJsonSchema();
        $documentSummary = $this->buildDocumentSummary($ocrResult);
        $encodedTargetSchema = json_encode(
            $this->stripForbiddenValues($targetSchema),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $prompt = implode("\n\n", [
            'Draft a single reusable v1 OCR template JSON object matching the target schema below.',
            "Target schema:\n{$encodedTargetSchema}",
            'Use normalized [0.0, 1.0] bounding boxes for zones, avoid embedding personal data as anchors, omit any base64 or executable code, and keep any regex short and free of nested quantifiers.',
        ]);

        $baseRequest = new AiRequest(
            prompt: $prompt,
            systemPrompt: 'You design deterministic OCR extraction templates. Return a single JSON object containing slug, name, description, ocr_profile, mode, filename_pattern, auto_tags, and definition.zones.',
            actionKey: 'draft_template',
            scope: ContextScope::TextOnly,
            documentText: $documentSummary,
            responseSchema: $draftSchema,
            temperature: 0.0,
        );

        $negotiated = $this->negotiator->negotiateRequest(
            request: $baseRequest,
            provider: $provider,
            schema: $draftSchema,
            schemaName: 'ocr_template_draft_v1',
            strictAdditionalProperties: false,
            requireAllProperties: false,
        );

        $response = $provider->complete($negotiated);

        // Parse with loose additionalProperties so forbidden stray keys are stripped cleanly below.
        $rawCandidate = $this->negotiator->parseAndValidate($response, $draftSchema);
        $sanitized = $this->sanitizeCandidate(
            candidate: $rawCandidate,
            targetSchema: $targetSchema,
            suggestedName: $suggestedName,
            suggestedSlug: $suggestedSlug,
        );

        $errors = $this->validator->validateTemplate($sanitized);
        if ($errors !== []) {
            throw new OcrException(
                message: 'AI-drafted template did not pass TemplatePackValidator checks.',
                errorCode: 'ai_template_draft_invalid',
                httpStatus: 422,
                context: ['errors' => $errors],
            );
        }

        return OcrTemplateData::fromArray($sanitized);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDraftJsonSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'slug' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'description' => ['type' => ['string', 'null']],
                'ocr_profile' => [
                    'type' => 'string',
                    'enum' => array_map(static fn (OcrProfile $profile): string => $profile->value, OcrProfile::cases()),
                ],
                'mode' => [
                    'type' => 'string',
                    'enum' => array_map(static fn (TemplateMode $mode): string => $mode->value, TemplateMode::cases()),
                ],
                'filename_pattern' => ['type' => ['string', 'null']],
                'auto_tags' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
                'definition' => [
                    'type' => 'object',
                    'properties' => [
                        'page_aspect_ratio' => ['type' => ['number', 'null']],
                        'expected_page_count' => ['type' => ['integer', 'null']],
                        'zones' => [
                            'type' => 'array',
                            'items' => ['type' => 'object'],
                        ],
                    ],
                    'required' => ['zones'],
                ],
            ],
            'required' => ['definition'],
        ];
    }

    private function buildDocumentSummary(OcrResult $ocrResult): string
    {
        $lines = [];
        $bytes = 0;

        foreach ($ocrResult->pages as $page) {
            foreach ($page->lines as $line) {
                if (count($lines) >= self::MAX_PROMPT_LINES) {
                    break 2;
                }

                $entry = sprintf(
                    'p%d [%.3f,%.3f,%.3f,%.3f] %s',
                    $page->pageNumber,
                    $line->bbox->x,
                    $line->bbox->y,
                    $line->bbox->w,
                    $line->bbox->h,
                    trim($line->text),
                );
                $entryBytes = strlen($entry) + 1;

                if ($bytes + $entryBytes > self::MAX_PROMPT_BYTES) {
                    break 2;
                }

                $lines[] = $entry;
                $bytes += $entryBytes;
            }
        }

        if ($lines !== []) {
            return implode("\n", $lines);
        }

        return mb_strcut($ocrResult->text, 0, self::MAX_PROMPT_BYTES, 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $targetSchema
     * @return array<string, mixed>
     */
    private function sanitizeCandidate(
        array $candidate,
        array $targetSchema,
        ?string $suggestedName,
        ?string $suggestedSlug,
    ): array {
        $cleaned = $this->stripForbiddenValues($candidate);
        $rawName = is_string($cleaned['name'] ?? null) && trim($cleaned['name']) !== ''
            ? trim($cleaned['name'])
            : ($suggestedName !== null && trim($suggestedName) !== '' ? trim($suggestedName) : 'Draft Template');
        $name = mb_substr($rawName, 0, 191, 'UTF-8');

        $rawSlug = is_string($cleaned['slug'] ?? null) && trim($cleaned['slug']) !== ''
            ? $cleaned['slug']
            : ($suggestedSlug !== null && trim($suggestedSlug) !== '' ? $suggestedSlug : $name);
        $slug = $this->sanitizeSlug($rawSlug);

        $rawProfile = is_string($cleaned['ocr_profile'] ?? null) ? $cleaned['ocr_profile'] : '';
        $profile = OcrProfile::tryFrom($rawProfile)?->value ?? OcrProfile::Balanced->value;

        $rawMode = is_string($cleaned['mode'] ?? null) ? $cleaned['mode'] : '';
        $mode = TemplateMode::tryFrom($rawMode)?->value ?? TemplateMode::Standard->value;

        $targetKey = null;
        if (is_string($targetSchema['key'] ?? null) && preg_match('/^[a-z0-9][a-z0-9_.-]{0,119}$/', $targetSchema['key']) === 1) {
            $targetKey = $targetSchema['key'];
        }

        $description = isset($cleaned['description']) && is_string($cleaned['description'])
            ? $cleaned['description']
            : null;

        $filenamePattern = $this->sanitizeFilenamePattern($cleaned['filename_pattern'] ?? null);
        $autoTags = $this->sanitizeAutoTags($cleaned['auto_tags'] ?? null);

        $rawDefinition = isset($cleaned['definition']) && is_array($cleaned['definition'])
            ? $this->stringKeyedArray($cleaned['definition'])
            : [];

        $result = [
            'slug' => $slug,
            'name' => $name,
            'description' => $description,
            'target_key' => $targetKey,
            'ocr_profile' => $profile,
            'mode' => $mode,
            'schema_version' => TemplatePackValidator::CURRENT_SCHEMA_VERSION,
            'version' => 1,
            'filename_pattern' => $filenamePattern,
            'auto_tags' => $autoTags,
            'definition' => $this->sanitizeDefinition($rawDefinition),
        ];

        return array_intersect_key($result, array_flip(self::ALLOWED_TEMPLATE_KEYS));
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function sanitizeDefinition(array $definition): array
    {
        $sanitized = [];

        if (array_key_exists('page_aspect_ratio', $definition)) {
            $ratio = $definition['page_aspect_ratio'];
            if ($this->isFiniteNumber($ratio) && (float) $ratio > 0.0 && (float) $ratio <= 10.0) {
                $sanitized['page_aspect_ratio'] = (float) $ratio;
            }
        }

        if (array_key_exists('expected_page_count', $definition)) {
            $count = $definition['expected_page_count'];
            if (is_int($count) && $count >= 1 && $count <= 1000) {
                $sanitized['expected_page_count'] = $count;
            }
        }

        if (isset($definition['visual_hashes']) && is_array($definition['visual_hashes'])) {
            $hashes = [];
            foreach ($definition['visual_hashes'] as $hashKey => $hashValue) {
                if (
                    is_string($hashKey)
                    && in_array($hashKey, self::ALLOWED_VISUAL_HASH_KEYS, true)
                    && is_string($hashValue)
                    && preg_match('/^[0-9a-fA-F]{16}$/', $hashValue) === 1
                ) {
                    $hashes[$hashKey] = strtolower($hashValue);
                }
            }
            if ($hashes !== []) {
                $sanitized['visual_hashes'] = $hashes;
            }
        }

        if (isset($definition['margin_mask']) && is_array($definition['margin_mask'])) {
            $mask = [];
            foreach ($definition['margin_mask'] as $maskKey => $maskValue) {
                if (
                    is_string($maskKey)
                    && in_array($maskKey, self::ALLOWED_MARGIN_MASK_KEYS, true)
                    && $this->isFiniteNumber($maskValue)
                    && (float) $maskValue >= 0.0
                    && (float) $maskValue <= 0.5
                ) {
                    $mask[$maskKey] = (float) $maskValue;
                }
            }
            $top = $mask['top_pct'] ?? 0.0;
            $bottom = $mask['bottom_pct'] ?? 0.0;
            $left = $mask['left_pct'] ?? 0.0;
            $right = $mask['right_pct'] ?? 0.0;
            if ($mask !== [] && ($top + $bottom) < 1.0 && ($left + $right) < 1.0) {
                $sanitized['margin_mask'] = $mask;
            }
        }

        $zones = [];
        $rawZones = isset($definition['zones']) && is_array($definition['zones']) ? $definition['zones'] : [];
        $position = 0;

        foreach ($rawZones as $rawZone) {
            if (count($zones) >= TemplatePackValidator::MAX_ZONES_PER_TEMPLATE) {
                break;
            }

            if (! is_array($rawZone)) {
                continue;
            }

            $position++;
            $zone = $this->sanitizeZone($this->stringKeyedArray($rawZone), $position);
            if ($zone !== null) {
                $zones[] = $zone;
            }
        }

        $sanitized['zones'] = $zones;

        return $sanitized;
    }

    /**
     * @param  array<string, mixed>  $zone
     * @return array<string, mixed>|null
     */
    private function sanitizeZone(array $zone, int $position): ?array
    {
        $type = is_string($zone['type'] ?? null) ? $zone['type'] : '';
        if (ZoneType::tryFrom($type) === null) {
            return null;
        }

        $sanitized = array_intersect_key($zone, array_flip(self::ALLOWED_ZONE_KEYS));
        $sanitized['type'] = $type;

        $rawId = is_string($sanitized['id'] ?? null) ? trim($sanitized['id']) : '';
        $sanitized['id'] = preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,99}$/', $rawId) === 1
            ? $rawId
            : 'zone_'.$position;

        if (array_key_exists('bbox', $sanitized)) {
            $bbox = $this->sanitizeBbox($sanitized['bbox']);
            if ($bbox !== null) {
                $sanitized['bbox'] = $bbox;
            } else {
                unset($sanitized['bbox']);
            }
        }

        if (array_key_exists('page_target', $sanitized)) {
            if (! is_int($sanitized['page_target']) || $sanitized['page_target'] < 1) {
                unset($sanitized['page_target']);
            }
        }

        if (array_key_exists('weight', $sanitized)) {
            if ($this->isFiniteNumber($sanitized['weight']) && (float) $sanitized['weight'] >= 0.0 && (float) $sanitized['weight'] <= 100.0) {
                $sanitized['weight'] = (float) $sanitized['weight'];
            } else {
                unset($sanitized['weight']);
            }
        }

        if (array_key_exists('fuzzy_tolerance', $sanitized)) {
            if ($this->isFiniteNumber($sanitized['fuzzy_tolerance']) && (float) $sanitized['fuzzy_tolerance'] >= 0.0 && (float) $sanitized['fuzzy_tolerance'] <= 1.0) {
                $sanitized['fuzzy_tolerance'] = (float) $sanitized['fuzzy_tolerance'];
            } else {
                unset($sanitized['fuzzy_tolerance']);
            }
        }

        if (array_key_exists('required', $sanitized) && ! is_bool($sanitized['required'])) {
            unset($sanitized['required']);
        }

        if (array_key_exists('direction', $sanitized)) {
            if (! is_string($sanitized['direction']) || ! in_array($sanitized['direction'], self::ALLOWED_DIRECTIONS, true)) {
                unset($sanitized['direction']);
            }
        }

        if (array_key_exists('pattern', $sanitized)) {
            if (! is_string($sanitized['pattern']) || TemplatePackValidator::validateRegex($sanitized['pattern']) !== null) {
                unset($sanitized['pattern']);
            }
        }

        if (array_key_exists('stop_pattern', $sanitized)) {
            if (! is_string($sanitized['stop_pattern']) || TemplatePackValidator::validateRegex($sanitized['stop_pattern']) !== null) {
                unset($sanitized['stop_pattern']);
            }
        }

        if (array_key_exists('strategy', $sanitized)) {
            if (! is_string($sanitized['strategy']) || ExtractionStrategy::tryFrom($sanitized['strategy']) === null) {
                unset($sanitized['strategy']);
            } elseif ($sanitized['strategy'] === ExtractionStrategy::Regex->value && ! isset($sanitized['pattern'])) {
                if (isset($sanitized['anchor_text']) && is_string($sanitized['anchor_text']) && trim($sanitized['anchor_text']) !== '') {
                    $sanitized['strategy'] = ExtractionStrategy::AnchorRelative->value;
                } elseif (isset($sanitized['bbox'])) {
                    $sanitized['strategy'] = ExtractionStrategy::Zone->value;
                } else {
                    unset($sanitized['strategy']);
                }
            }
        }

        if (array_key_exists('transforms', $sanitized)) {
            $sanitized['transforms'] = $this->sanitizeTransforms($sanitized['transforms']);
        }

        if (array_key_exists('fallbacks', $sanitized)) {
            $sanitized['fallbacks'] = $this->sanitizeFallbacks($sanitized['fallbacks']);
        }

        if (array_key_exists('columns', $sanitized)) {
            $sanitized['columns'] = $this->sanitizeColumns($sanitized['columns']);
        }

        return $sanitized;
    }

    /**
     * @return array{x: float, y: float, w: float, h: float}|null
     */
    private function sanitizeBbox(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        foreach (['x', 'y', 'w', 'h'] as $coord) {
            if (! array_key_exists($coord, $raw) || ! $this->isFiniteNumber($raw[$coord])) {
                return null;
            }
        }

        $x = (float) $raw['x'];
        $y = (float) $raw['y'];
        $w = (float) $raw['w'];
        $h = (float) $raw['h'];

        if (
            $x < 0.0 || $x > 1.0
            || $y < 0.0 || $y > 1.0
            || $w < 0.0 || $w > 1.0
            || $h < 0.0 || $h > 1.0
            || ($x + $w) > 1.0001
            || ($y + $h) > 1.0001
        ) {
            return null;
        }

        return [
            'x' => round($x, 6),
            'y' => round($y, 6),
            'w' => round($w, 6),
            'h' => round($h, 6),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sanitizeTransforms(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            return [];
        }

        $safe = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $transform = $this->stringKeyedArray($entry);
            $type = $transform['type'] ?? null;
            if (! is_string($type) || ! in_array($type, TransformPipeline::ALLOWED_TYPES, true)) {
                continue;
            }

            if ($type === 'regex_extract') {
                $pattern = $transform['pattern'] ?? null;
                if (! is_string($pattern) || TemplatePackValidator::validateRegex($pattern) !== null) {
                    continue;
                }
            }

            $safe[] = $transform;
        }

        return $safe;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sanitizeFallbacks(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            return [];
        }

        $safe = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $fallback = $this->stringKeyedArray($entry);

            if (array_key_exists('strategy', $fallback)) {
                if (! is_string($fallback['strategy']) || ExtractionStrategy::tryFrom($fallback['strategy']) === null) {
                    unset($fallback['strategy']);
                }
            }

            if (array_key_exists('direction', $fallback)) {
                if (! is_string($fallback['direction']) || ! in_array($fallback['direction'], self::ALLOWED_DIRECTIONS, true)) {
                    unset($fallback['direction']);
                }
            }

            if (array_key_exists('bbox', $fallback)) {
                $bbox = $this->sanitizeBbox($fallback['bbox']);
                if ($bbox !== null) {
                    $fallback['bbox'] = $bbox;
                } else {
                    unset($fallback['bbox']);
                }
            }

            if (array_key_exists('pattern', $fallback)) {
                if (! is_string($fallback['pattern']) || TemplatePackValidator::validateRegex($fallback['pattern']) !== null) {
                    unset($fallback['pattern']);
                }
            }

            if (array_key_exists('transforms', $fallback)) {
                $fallback['transforms'] = $this->sanitizeTransforms($fallback['transforms']);
            }

            if ($fallback !== []) {
                $safe[] = $fallback;
            }
        }

        return $safe;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sanitizeColumns(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            return [];
        }

        $safe = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $column = $this->stringKeyedArray($entry);
            $key = $column['key'] ?? null;
            if (! is_string($key) || trim($key) === '') {
                continue;
            }

            if (array_key_exists('bbox', $column)) {
                $bbox = $this->sanitizeBbox($column['bbox']);
                if ($bbox === null) {
                    continue;
                }
                $column['bbox'] = $bbox;
            } else {
                $x = $column['x'] ?? null;
                $w = $column['w'] ?? null;
                if (
                    ! $this->isFiniteNumber($x)
                    || ! $this->isFiniteNumber($w)
                    || (float) $x < 0.0 || (float) $x > 1.0
                    || (float) $w < 0.0 || (float) $w > 1.0
                    || ((float) $x + (float) $w) > 1.0001
                ) {
                    continue;
                }
                $column['x'] = round((float) $x, 6);
                $column['w'] = round((float) $w, 6);
            }

            if (array_key_exists('transforms', $column)) {
                $column['transforms'] = $this->sanitizeTransforms($column['transforms']);
            }

            $safe[] = $column;
        }

        return $safe;
    }

    /**
     * Recursively drop forbidden base64, image, and executable keys/values.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $data
     * @return array<TKey, mixed>
     */
    private function stripForbiddenValues(array $data): array
    {
        $cleaned = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_KEYS, true)) {
                continue;
            }

            if (is_string($value)) {
                if (
                    preg_match('/^\s*data:(?:image|application|text\/html|text\/javascript|audio|video)\//i', $value) === 1
                    || stripos($value, ';base64,') !== false
                ) {
                    continue;
                }

                $cleaned[$key] = $value;

                continue;
            }

            if (is_array($value)) {
                $cleaned[$key] = $this->stripForbiddenValues($value);

                continue;
            }

            $cleaned[$key] = $value;
        }

        return $cleaned;
    }

    private function sanitizeSlug(string $raw): string
    {
        $slug = strtolower(trim($raw));
        $slug = (string) preg_replace('/[^a-z0-9_-]+/', '-', $slug);
        $slug = (string) preg_replace('/-+/', '-', $slug);
        $slug = trim($slug, '-_');
        $slug = substr($slug, 0, TemplatePackValidator::MAX_SLUG_LENGTH);
        $slug = trim($slug, '-_');

        if ($slug === '' || ! TemplatePackValidator::isValidSlug($slug)) {
            return 'ai-draft-template';
        }

        return $slug;
    }

    private function sanitizeFilenamePattern(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if (
            $trimmed === ''
            || str_contains($trimmed, '..')
            || str_contains($trimmed, '/')
            || str_contains($trimmed, '\\')
            || str_contains($trimmed, "\0")
            || mb_strlen($trimmed, 'UTF-8') > 255
        ) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @return list<string>
     */
    private function sanitizeAutoTags(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            return [];
        }

        $tags = [];
        foreach ($raw as $tag) {
            if (! is_string($tag)) {
                continue;
            }

            $trimmed = trim($tag);
            if ($trimmed !== '' && mb_strlen($trimmed, 'UTF-8') <= 64) {
                $tags[] = $trimmed;
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * @phpstan-assert-if-true int|float $value
     */
    private function isFiniteNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
