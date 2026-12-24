<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use InvalidArgumentException;
use Phoenixpev\Anagnosis\Enums\ExtractionStrategy;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\TemplateMode;
use Phoenixpev\Anagnosis\Enums\ZoneType;

/**
 * Strict validator for portable JSON Template Packs (`schema_version: 1`).
 *
 * Enforces allowlisted enums and keys, normalized `[0.0, 1.0]` bounding boxes,
 * ReDoS-safe regexes (max 256 bytes), path-traversal-safe slugs, and rejects
 * embedded base64/image payloads or executable code fields.
 *
 * @api
 */
final class TemplatePackValidator
{
    public const string FORMAT_IDENTIFIER = 'phoenixpev.anagnosis.template_pack';

    public const int CURRENT_SCHEMA_VERSION = 1;

    public const int MAX_REGEX_LENGTH = 256;

    public const int MAX_TEMPLATES_PER_PACK = 100;

    public const int MAX_ZONES_PER_TEMPLATE = 500;

    public const int MAX_SLUG_LENGTH = 120;

    /** @var list<string> */
    private const array ALLOWED_PACK_KEYS = [
        'format',
        'schema_version',
        'exported_at',
        'templates',
    ];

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
    private const array ALLOWED_DEFINITION_KEYS = [
        'page_aspect_ratio',
        'expected_page_count',
        'visual_hashes',
        'margin_mask',
        'zones',
        'conditional_branches',
        'classification_rules',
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

    /** @var list<string> */
    private const array WINDOWS_RESERVED_SLUGS = [
        'con', 'prn', 'aux', 'nul',
        'com1', 'com2', 'com3', 'com4', 'com5', 'com6', 'com7', 'com8', 'com9',
        'lpt1', 'lpt2', 'lpt3', 'lpt4', 'lpt5', 'lpt6', 'lpt7', 'lpt8', 'lpt9',
    ];

    /**
     * @param  array<array-key, mixed>  $pack
     */
    public function isValidPack(array $pack): bool
    {
        return $this->validatePack($pack) === [];
    }

    /**
     * @param  array<array-key, mixed>  $pack
     */
    public function assertValidPack(array $pack): void
    {
        $errors = $this->validatePack($pack);

        if ($errors !== []) {
            throw new InvalidArgumentException('Invalid template pack: '.implode('; ', $errors));
        }
    }

    /**
     * @param  array<array-key, mixed>  $pack
     * @return list<string>
     */
    public function validatePack(array $pack): array
    {
        /** @var list<string> $errors */
        $errors = [];

        $this->scanForForbiddenPayload($pack, '$', $errors);

        foreach (array_keys($pack) as $key) {
            if (! is_string($key) || ! in_array($key, self::ALLOWED_PACK_KEYS, true)) {
                $errors[] = "Unexpected top-level pack key [{$key}].";
            }
        }

        if (($pack['format'] ?? null) !== self::FORMAT_IDENTIFIER) {
            $errors[] = 'Pack format must equal "'.self::FORMAT_IDENTIFIER.'".';
        }

        if (($pack['schema_version'] ?? null) !== self::CURRENT_SCHEMA_VERSION) {
            $errors[] = 'Pack schema_version must equal '.self::CURRENT_SCHEMA_VERSION.'.';
        }

        if (isset($pack['exported_at']) && (! is_string($pack['exported_at']) || strtotime($pack['exported_at']) === false)) {
            $errors[] = 'Pack exported_at must be a valid ISO-8601 timestamp string.';
        }

        $templates = $pack['templates'] ?? null;
        if (! is_array($templates) || ! array_is_list($templates)) {
            $errors[] = 'Pack templates must be a JSON array.';

            return array_values(array_unique($errors));
        }

        if (count($templates) > self::MAX_TEMPLATES_PER_PACK) {
            $errors[] = 'Pack exceeds maximum of '.self::MAX_TEMPLATES_PER_PACK.' templates.';

            return array_values(array_unique($errors));
        }

        foreach ($templates as $index => $template) {
            if (! is_array($template)) {
                $errors[] = "templates[{$index}] must be an object.";

                continue;
            }

            foreach ($this->validateTemplate($template, $index) as $templateError) {
                $errors[] = $templateError;
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  array<array-key, mixed>  $template
     * @return list<string>
     */
    public function validateTemplate(array $template, int $index = 0): array
    {
        /** @var list<string> $errors */
        $errors = [];
        $prefix = "templates[{$index}]";

        $this->scanForForbiddenPayload($template, $prefix, $errors);

        foreach (array_keys($template) as $key) {
            if (! is_string($key) || ! in_array($key, self::ALLOWED_TEMPLATE_KEYS, true)) {
                $errors[] = "{$prefix} contains unexpected key [{$key}].";
            }
        }

        $slug = $template['slug'] ?? null;
        if (! is_string($slug) || ! self::isValidSlug($slug)) {
            $errors[] = "{$prefix}.slug must match lowercase alphanumeric/hyphen/underscore format without path traversal.";
        }

        $name = $template['name'] ?? null;
        if (! is_string($name) || trim($name) === '' || mb_strlen($name, 'UTF-8') > 191) {
            $errors[] = "{$prefix}.name must be a non-empty string up to 191 characters.";
        }

        if (array_key_exists('description', $template) && $template['description'] !== null && ! is_string($template['description'])) {
            $errors[] = "{$prefix}.description must be a string or null.";
        }

        if (array_key_exists('target_key', $template) && $template['target_key'] !== null) {
            if (! is_string($template['target_key']) || preg_match('/^[a-z0-9][a-z0-9_.-]{0,119}$/', $template['target_key']) !== 1) {
                $errors[] = "{$prefix}.target_key must be a safe identifier string or null.";
            }
        }

        $profile = $template['ocr_profile'] ?? null;
        if (! is_string($profile) || OcrProfile::tryFrom($profile) === null) {
            $errors[] = "{$prefix}.ocr_profile must be a valid allowlisted OcrProfile value.";
        }

        $mode = $template['mode'] ?? null;
        if (! is_string($mode) || TemplateMode::tryFrom($mode) === null) {
            $errors[] = "{$prefix}.mode must be a valid allowlisted TemplateMode value.";
        }

        if (($template['schema_version'] ?? null) !== self::CURRENT_SCHEMA_VERSION) {
            $errors[] = "{$prefix}.schema_version must equal ".self::CURRENT_SCHEMA_VERSION.'.';
        }

        $version = $template['version'] ?? null;
        if (! is_int($version) || $version < 1) {
            $errors[] = "{$prefix}.version must be a positive integer.";
        }

        if (array_key_exists('filename_pattern', $template) && $template['filename_pattern'] !== null) {
            $pattern = $template['filename_pattern'];
            if (
                ! is_string($pattern)
                || str_contains($pattern, '..')
                || str_contains($pattern, '/')
                || str_contains($pattern, '\\')
                || str_contains($pattern, "\0")
                || mb_strlen($pattern, 'UTF-8') > 255
            ) {
                $errors[] = "{$prefix}.filename_pattern must not contain path separators or traversal sequences.";
            }
        }

        if (array_key_exists('auto_tags', $template)) {
            $tags = $template['auto_tags'];
            if (! is_array($tags) || ! array_is_list($tags)) {
                $errors[] = "{$prefix}.auto_tags must be a list of strings.";
            } else {
                foreach ($tags as $tagIndex => $tag) {
                    if (! is_string($tag) || trim($tag) === '' || mb_strlen($tag, 'UTF-8') > 64) {
                        $errors[] = "{$prefix}.auto_tags[{$tagIndex}] must be a non-empty string up to 64 characters.";
                    }
                }
            }
        }

        $definition = $template['definition'] ?? null;
        if (! is_array($definition)) {
            $errors[] = "{$prefix}.definition must be an object.";

            return array_values(array_unique($errors));
        }

        $this->validateDefinition($definition, "{$prefix}.definition", $errors);

        return array_values(array_unique($errors));
    }

    public static function isValidSlug(string $slug): bool
    {
        if (
            $slug === ''
            || strlen($slug) > self::MAX_SLUG_LENGTH
            || str_contains($slug, '..')
            || str_contains($slug, '/')
            || str_contains($slug, '\\')
            || str_contains($slug, "\0")
        ) {
            return false;
        }

        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,119}$/', $slug) !== 1) {
            return false;
        }

        return ! in_array($slug, self::WINDOWS_RESERVED_SLUGS, true);
    }

    public static function isSafeRegex(string $pattern): bool
    {
        return self::validateRegex($pattern) === null;
    }

    /**
     * Validate regex length, catastrophic backtracking heuristics, and PCRE compilation.
     *
     * Returns `null` when safe, or a descriptive error string when rejected.
     */
    public static function validateRegex(string $pattern): ?string
    {
        if ($pattern === '') {
            return 'Regex pattern must not be empty.';
        }

        if (strlen($pattern) > self::MAX_REGEX_LENGTH) {
            return 'Regex pattern exceeds maximum length of '.self::MAX_REGEX_LENGTH.' characters.';
        }

        if (str_contains($pattern, "\0")) {
            return 'Regex pattern must not contain null bytes.';
        }

        [$body, $flags, $formatError] = self::splitRegex($pattern);
        if ($formatError !== null) {
            return $formatError;
        }

        if (preg_match('/^[imsux]*$/', $flags) !== 1) {
            return "Regex contains unsupported flags [{$flags}].";
        }

        // Disallow backreferences, recursion, subroutines, and PCRE callouts.
        if (preg_match('/(?<!\\\\)(?:\\\\[1-9]|\\\\k<|\\(\?(?:R|0|\d+|&[A-Za-z_]\w*|C))/', $body) === 1) {
            return 'Regex pattern must not use backreferences, recursion, subroutines, or callouts.';
        }

        if (self::hasNestedVariableQuantifiers($body)) {
            return 'Regex pattern rejected due to nested or overlapping quantifiers (ReDoS risk).';
        }

        $compiled = self::compileRegex($pattern);
        $warning = null;

        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            $result = preg_match($compiled, '');
        } finally {
            restore_error_handler();
        }

        if ($result === false || $warning !== null) {
            return 'Regex pattern failed to compile safely.';
        }

        return null;
    }

    /**
     * Compile either a raw pattern body or an already-delimited `/body/flags` pattern.
     */
    public static function compileRegex(string $pattern): string
    {
        [$body, $flags] = self::splitRegex($pattern);
        $escapedBody = self::escapeDelimiter($body, '~');
        $resolvedFlags = str_contains($flags, 'u') ? $flags : $flags.'u';

        return '~'.$escapedBody.'~'.$resolvedFlags;
    }

    /**
     * @param  array<array-key, mixed>  $definition
     * @param  list<string>  $errors
     */
    private function validateDefinition(array $definition, string $prefix, array &$errors): void
    {
        foreach (array_keys($definition) as $key) {
            if (! is_string($key) || ! in_array($key, self::ALLOWED_DEFINITION_KEYS, true)) {
                $errors[] = "{$prefix} contains unexpected key [{$key}].";
            }
        }

        if (array_key_exists('page_aspect_ratio', $definition) && $definition['page_aspect_ratio'] !== null) {
            $ratio = $definition['page_aspect_ratio'];
            if (! $this->isFiniteNumber($ratio) || (float) $ratio <= 0.0 || (float) $ratio > 10.0) {
                $errors[] = "{$prefix}.page_aspect_ratio must be a finite number between 0 and 10.";
            }
        }

        if (array_key_exists('expected_page_count', $definition) && $definition['expected_page_count'] !== null) {
            $count = $definition['expected_page_count'];
            if (! is_int($count) || $count < 1 || $count > 1000) {
                $errors[] = "{$prefix}.expected_page_count must be an integer between 1 and 1000.";
            }
        }

        if (array_key_exists('visual_hashes', $definition) && $definition['visual_hashes'] !== null) {
            $hashes = $definition['visual_hashes'];
            if (! is_array($hashes)) {
                $errors[] = "{$prefix}.visual_hashes must be an object or null.";
            } else {
                foreach ($hashes as $hashKey => $hashValue) {
                    if (! is_string($hashKey) || ! in_array($hashKey, self::ALLOWED_VISUAL_HASH_KEYS, true)) {
                        $errors[] = "{$prefix}.visual_hashes contains unexpected key [{$hashKey}].";

                        continue;
                    }

                    if ($hashValue !== null && (! is_string($hashValue) || preg_match('/^[0-9a-fA-F]{16}$/', $hashValue) !== 1)) {
                        $errors[] = "{$prefix}.visual_hashes.{$hashKey} must be a 16-character hex dHash string.";
                    }
                }
            }
        }

        if (array_key_exists('margin_mask', $definition) && $definition['margin_mask'] !== null) {
            $mask = $definition['margin_mask'];
            if (! is_array($mask)) {
                $errors[] = "{$prefix}.margin_mask must be an object or null.";
            } else {
                foreach ($mask as $maskKey => $maskValue) {
                    if (! is_string($maskKey) || ! in_array($maskKey, self::ALLOWED_MARGIN_MASK_KEYS, true)) {
                        $errors[] = "{$prefix}.margin_mask contains unexpected key [{$maskKey}].";

                        continue;
                    }

                    if (! $this->isFiniteNumber($maskValue) || (float) $maskValue < 0.0 || (float) $maskValue > 0.5) {
                        $errors[] = "{$prefix}.margin_mask.{$maskKey} must be a finite ratio in [0.0, 0.5].";
                    }
                }

                $top = $this->isFiniteNumber($mask['top_pct'] ?? null) ? (float) $mask['top_pct'] : 0.0;
                $bottom = $this->isFiniteNumber($mask['bottom_pct'] ?? null) ? (float) $mask['bottom_pct'] : 0.0;
                $left = $this->isFiniteNumber($mask['left_pct'] ?? null) ? (float) $mask['left_pct'] : 0.0;
                $right = $this->isFiniteNumber($mask['right_pct'] ?? null) ? (float) $mask['right_pct'] : 0.0;

                if ($top + $bottom >= 1.0 || $left + $right >= 1.0) {
                    $errors[] = "{$prefix}.margin_mask opposing percentages must sum to less than 1.0.";
                }
            }
        }

        $zones = $definition['zones'] ?? null;
        if (! is_array($zones) || ! array_is_list($zones)) {
            $errors[] = "{$prefix}.zones must be a list of zone objects.";

            return;
        }

        if (count($zones) > self::MAX_ZONES_PER_TEMPLATE) {
            $errors[] = "{$prefix}.zones exceeds maximum of ".self::MAX_ZONES_PER_TEMPLATE.' zones.';

            return;
        }

        foreach ($zones as $zoneIndex => $zone) {
            if (! is_array($zone)) {
                $errors[] = "{$prefix}.zones[{$zoneIndex}] must be an object.";

                continue;
            }

            $this->validateZone($zone, "{$prefix}.zones[{$zoneIndex}]", $errors);
        }
    }

    /**
     * @param  array<array-key, mixed>  $zone
     * @param  list<string>  $errors
     */
    private function validateZone(array $zone, string $prefix, array &$errors): void
    {
        foreach (array_keys($zone) as $key) {
            if (! is_string($key) || ! in_array($key, self::ALLOWED_ZONE_KEYS, true)) {
                $errors[] = "{$prefix} contains unexpected key [{$key}].";
            }
        }

        $id = $zone['id'] ?? null;
        if (! is_string($id) || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,99}$/', $id) !== 1) {
            $errors[] = "{$prefix}.id must be a safe alphanumeric identifier.";
        }

        $type = $zone['type'] ?? null;
        if (! is_string($type) || ZoneType::tryFrom($type) === null) {
            $errors[] = "{$prefix}.type must be a valid allowlisted ZoneType value.";
        }

        if (array_key_exists('bbox', $zone) && $zone['bbox'] !== null) {
            $this->validateBbox($zone['bbox'], "{$prefix}.bbox", $errors);
        }

        if (array_key_exists('page_target', $zone) && $zone['page_target'] !== null) {
            $pageTarget = $zone['page_target'];
            if (! is_int($pageTarget) || $pageTarget < 1) {
                $errors[] = "{$prefix}.page_target must be a positive integer or null.";
            }
        }

        if (array_key_exists('weight', $zone) && (! $this->isFiniteNumber($zone['weight']) || (float) $zone['weight'] < 0.0 || (float) $zone['weight'] > 100.0)) {
            $errors[] = "{$prefix}.weight must be a finite number in [0.0, 100.0].";
        }

        if (array_key_exists('fuzzy_tolerance', $zone) && (! $this->isFiniteNumber($zone['fuzzy_tolerance']) || (float) $zone['fuzzy_tolerance'] < 0.0 || (float) $zone['fuzzy_tolerance'] > 1.0)) {
            $errors[] = "{$prefix}.fuzzy_tolerance must be a finite number in [0.0, 1.0].";
        }

        if (array_key_exists('required', $zone) && ! is_bool($zone['required'])) {
            $errors[] = "{$prefix}.required must be a boolean.";
        }

        if (array_key_exists('strategy', $zone) && $zone['strategy'] !== null) {
            if (! is_string($zone['strategy']) || ExtractionStrategy::tryFrom($zone['strategy']) === null) {
                $errors[] = "{$prefix}.strategy must be a valid allowlisted ExtractionStrategy value.";
            }
        }

        if (array_key_exists('direction', $zone) && $zone['direction'] !== null) {
            if (! is_string($zone['direction']) || ! in_array($zone['direction'], self::ALLOWED_DIRECTIONS, true)) {
                $errors[] = "{$prefix}.direction must be one of: ".implode(', ', self::ALLOWED_DIRECTIONS).'.';
            }
        }

        if (array_key_exists('pattern', $zone) && $zone['pattern'] !== null) {
            if (! is_string($zone['pattern'])) {
                $errors[] = "{$prefix}.pattern must be a string.";
            } else {
                $regexError = self::validateRegex($zone['pattern']);
                if ($regexError !== null) {
                    $errors[] = "{$prefix}.pattern: {$regexError}";
                }
            }
        }

        if (array_key_exists('stop_pattern', $zone) && $zone['stop_pattern'] !== null) {
            if (! is_string($zone['stop_pattern'])) {
                $errors[] = "{$prefix}.stop_pattern must be a string.";
            } else {
                $regexError = self::validateRegex($zone['stop_pattern']);
                if ($regexError !== null) {
                    $errors[] = "{$prefix}.stop_pattern: {$regexError}";
                }
            }
        }

        if (array_key_exists('transforms', $zone)) {
            $this->validateTransforms($zone['transforms'], "{$prefix}.transforms", $errors);
        }

        if (array_key_exists('fallbacks', $zone) && $zone['fallbacks'] !== null) {
            $this->validateFallbacks($zone['fallbacks'], "{$prefix}.fallbacks", $errors);
        }

        if (array_key_exists('columns', $zone) && $zone['columns'] !== null) {
            $this->validateColumns($zone['columns'], "{$prefix}.columns", $errors);
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateBbox(mixed $bbox, string $path, array &$errors): void
    {
        if (! is_array($bbox)) {
            $errors[] = "{$path} must be an object with x, y, w, h.";

            return;
        }

        foreach (['x', 'y', 'w', 'h'] as $coord) {
            if (! array_key_exists($coord, $bbox) || ! $this->isFiniteNumber($bbox[$coord])) {
                $errors[] = "{$path}.{$coord} must be a finite number in [0.0, 1.0].";

                return;
            }
        }

        $x = (float) $bbox['x'];
        $y = (float) $bbox['y'];
        $w = (float) $bbox['w'];
        $h = (float) $bbox['h'];

        if (
            $x < 0.0 || $x > 1.0
            || $y < 0.0 || $y > 1.0
            || $w < 0.0 || $w > 1.0
            || $h < 0.0 || $h > 1.0
            || ($x + $w) > 1.0001
            || ($y + $h) > 1.0001
        ) {
            $errors[] = "{$path} coordinates must be normalized within [0.0, 1.0].";
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateTransforms(mixed $transforms, string $path, array &$errors): void
    {
        if (! is_array($transforms) || ! array_is_list($transforms)) {
            $errors[] = "{$path} must be a list of transform objects.";

            return;
        }

        foreach ($transforms as $i => $transform) {
            if (! is_array($transform)) {
                $errors[] = "{$path}[{$i}] must be an object.";

                continue;
            }

            $type = $transform['type'] ?? null;
            if (! is_string($type) || ! in_array($type, TransformPipeline::ALLOWED_TYPES, true)) {
                $errors[] = "{$path}[{$i}].type must be an allowlisted transform type.";

                continue;
            }

            if ($type === 'regex_extract') {
                $pattern = $transform['pattern'] ?? null;
                if (! is_string($pattern)) {
                    $errors[] = "{$path}[{$i}].pattern must be a string.";
                } else {
                    $regexError = self::validateRegex($pattern);
                    if ($regexError !== null) {
                        $errors[] = "{$path}[{$i}].pattern: {$regexError}";
                    }
                }
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateFallbacks(mixed $fallbacks, string $path, array &$errors): void
    {
        if (! is_array($fallbacks) || ! array_is_list($fallbacks)) {
            $errors[] = "{$path} must be a list of fallback objects.";

            return;
        }

        foreach ($fallbacks as $i => $fallback) {
            if (! is_array($fallback)) {
                $errors[] = "{$path}[{$i}] must be an object.";

                continue;
            }

            if (array_key_exists('strategy', $fallback) && $fallback['strategy'] !== null) {
                if (! is_string($fallback['strategy']) || ExtractionStrategy::tryFrom($fallback['strategy']) === null) {
                    $errors[] = "{$path}[{$i}].strategy must be a valid allowlisted ExtractionStrategy value.";
                }
            }

            if (array_key_exists('direction', $fallback) && $fallback['direction'] !== null) {
                if (! is_string($fallback['direction']) || ! in_array($fallback['direction'], self::ALLOWED_DIRECTIONS, true)) {
                    $errors[] = "{$path}[{$i}].direction must be one of: ".implode(', ', self::ALLOWED_DIRECTIONS).'.';
                }
            }

            if (array_key_exists('bbox', $fallback) && $fallback['bbox'] !== null) {
                $this->validateBbox($fallback['bbox'], "{$path}[{$i}].bbox", $errors);
            }

            if (array_key_exists('pattern', $fallback) && $fallback['pattern'] !== null) {
                if (! is_string($fallback['pattern'])) {
                    $errors[] = "{$path}[{$i}].pattern must be a string.";
                } else {
                    $regexError = self::validateRegex($fallback['pattern']);
                    if ($regexError !== null) {
                        $errors[] = "{$path}[{$i}].pattern: {$regexError}";
                    }
                }
            }

            if (array_key_exists('transforms', $fallback) && $fallback['transforms'] !== null) {
                $this->validateTransforms($fallback['transforms'], "{$path}[{$i}].transforms", $errors);
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateColumns(mixed $columns, string $path, array &$errors): void
    {
        if (! is_array($columns) || ! array_is_list($columns)) {
            $errors[] = "{$path} must be a list of column objects.";

            return;
        }

        foreach ($columns as $i => $column) {
            if (! is_array($column)) {
                $errors[] = "{$path}[{$i}] must be an object.";

                continue;
            }

            if (! is_string($column['key'] ?? null) || trim($column['key']) === '') {
                $errors[] = "{$path}[{$i}].key must be a non-empty string.";
            }

            if (array_key_exists('bbox', $column) && $column['bbox'] !== null) {
                $this->validateBbox($column['bbox'], "{$path}[{$i}].bbox", $errors);
            } else {
                foreach (['x', 'w'] as $coord) {
                    if (! array_key_exists($coord, $column) || ! $this->isFiniteNumber($column[$coord])) {
                        $errors[] = "{$path}[{$i}].{$coord} must be a finite number in [0.0, 1.0].";
                    } elseif ((float) $column[$coord] < 0.0 || (float) $column[$coord] > 1.0) {
                        $errors[] = "{$path}[{$i}].{$coord} must be within [0.0, 1.0].";
                    }
                }

                if (
                    $this->isFiniteNumber($column['x'] ?? null)
                    && $this->isFiniteNumber($column['w'] ?? null)
                    && ((float) $column['x'] + (float) $column['w']) > 1.0001
                ) {
                    $errors[] = "{$path}[{$i}] horizontal span x + w must not exceed 1.0.";
                }
            }

            if (array_key_exists('transforms', $column)) {
                $this->validateTransforms($column['transforms'], "{$path}[{$i}].transforms", $errors);
            }
        }
    }

    /**
     * Recursively reject forbidden base64, image, and executable keys/values.
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $errors
     */
    private function scanForForbiddenPayload(array $data, string $path, array &$errors): void
    {
        foreach ($data as $key => $value) {
            $childPath = is_string($key) ? "{$path}.{$key}" : "{$path}[{$key}]";

            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_KEYS, true)) {
                $errors[] = "Forbidden key [{$key}] at {$childPath}.";
            }

            if (is_string($value)) {
                if (
                    preg_match('/^\s*data:(?:image|application|text\/html|text\/javascript|audio|video)\//i', $value) === 1
                    || stripos($value, ';base64,') !== false
                ) {
                    $errors[] = "Embedded base64/data URI payload is forbidden at {$childPath}.";
                }
            } elseif (is_array($value)) {
                $this->scanForForbiddenPayload($value, $childPath, $errors);
            }
        }
    }

    /**
     * @phpstan-assert-if-true int|float $value
     */
    private function isFiniteNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    private static function escapeDelimiter(string $body, string $delimiter): string
    {
        $escaped = '';
        $length = strlen($body);

        for ($i = 0; $i < $length; $i++) {
            $char = $body[$i];

            if ($char === '\\' && ($i + 1) < $length) {
                $escaped .= $char.$body[$i + 1];
                $i++;

                continue;
            }

            $escaped .= $char === $delimiter ? '\\'.$delimiter : $char;
        }

        return $escaped;
    }

    /**
     * Split optional regex delimiters (e.g. `/foo/i`) from the raw pattern body and flags.
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    private static function splitRegex(string $pattern): array
    {
        $length = strlen($pattern);

        if ($length >= 2 && in_array($pattern[0], ['/', '#', '~'], true)) {
            $delimiter = $pattern[0];
            $lastPos = strrpos($pattern, $delimiter);

            if ($lastPos !== false && $lastPos > 0) {
                $escaped = false;
                for ($i = $lastPos - 1; $i >= 0 && $pattern[$i] === '\\'; $i--) {
                    $escaped = ! $escaped;
                }

                $trailing = substr($pattern, $lastPos + 1);
                if (! $escaped && preg_match('/^[a-zA-Z]*$/', $trailing) === 1) {
                    return [substr($pattern, 1, $lastPos - 1), $trailing, null];
                }
            }
        }

        return [$pattern, '', null];
    }

    /**
     * Detect nested variable quantifiers and quantified overlapping alternations.
     */
    private static function hasNestedVariableQuantifiers(string $body): bool
    {
        $length = strlen($body);
        $inCharClass = false;
        $i = 0;

        /** @var list<array{hasVariableQuantifier: bool, hasAlternation: bool, start: int}> $stack */
        $stack = [];
        $current = ['hasVariableQuantifier' => false, 'hasAlternation' => false, 'start' => 0];

        while ($i < $length) {
            $char = $body[$i];

            if ($char === '\\') {
                $i += 2;

                continue;
            }

            if ($inCharClass) {
                if ($char === ']') {
                    $inCharClass = false;
                }
                $i++;

                continue;
            }

            if ($char === '[') {
                $inCharClass = true;
                $i++;

                continue;
            }

            if ($char === '(') {
                $groupStart = $i + 1;
                if ($i + 1 < $length && $body[$i + 1] === '?') {
                    // Advance past non-capturing, assertion, inline-option, and named-group prefixes
                    // so the prefix `?` is never misread as a quantifier inside the group.
                    if ($i + 2 < $length && in_array($body[$i + 2], [':', '=', '!', '>', 'i', 'm', 's', 'u', 'x'], true)) {
                        $groupStart = $i + 3;
                    } elseif ($i + 3 < $length && $body[$i + 2] === 'P' && $body[$i + 3] === '<') {
                        $closeAngle = strpos($body, '>', $i + 4);
                        if ($closeAngle !== false) {
                            $groupStart = $closeAngle + 1;
                        }
                    } elseif ($i + 2 < $length && $body[$i + 2] === '<') {
                        if ($i + 3 < $length && in_array($body[$i + 3], ['=', '!'], true)) {
                            $groupStart = $i + 4;
                        } else {
                            $closeAngle = strpos($body, '>', $i + 3);
                            if ($closeAngle !== false) {
                                $groupStart = $closeAngle + 1;
                            }
                        }
                    }
                }

                $stack[] = $current;
                $current = ['hasVariableQuantifier' => false, 'hasAlternation' => false, 'start' => $groupStart];
                $i = $groupStart;

                continue;
            }

            if ($char === '|') {
                $current['hasAlternation'] = true;
                $i++;

                continue;
            }

            if ($char === ')') {
                if ($stack === []) {
                    return true;
                }

                $closed = $current;
                $current = array_pop($stack);
                $innerBody = substr($body, $closed['start'], max(0, $i - $closed['start']));
                [$isRepeatingQuantifier, $isVariableQuantifier, $advance] = self::readQuantifier($body, $i + 1);

                if ($isRepeatingQuantifier) {
                    if ($closed['hasVariableQuantifier']) {
                        return true;
                    }

                    if ($closed['hasAlternation'] && self::hasOverlappingAlternation($innerBody)) {
                        return true;
                    }
                }

                if ($isVariableQuantifier || $closed['hasVariableQuantifier']) {
                    $current['hasVariableQuantifier'] = true;
                }

                $i += 1 + $advance;

                continue;
            }

            if ($char === '+' || $char === '*' || $char === '?' || $char === '{') {
                [$isRepeatingQuantifier, $isVariableQuantifier, $advance] = self::readQuantifier($body, $i);

                if ($advance > 0) {
                    if ($isVariableQuantifier) {
                        $current['hasVariableQuantifier'] = true;
                    }

                    $i += $advance;

                    // Adjacent ungrouped quantifier check (e.g. a+* or a++*).
                    if ($isRepeatingQuantifier && $i < $length && in_array($body[$i], ['+', '*', '{'], true)) {
                        return true;
                    }

                    continue;
                }
            }

            $i++;
        }

        return $stack !== [];
    }

    /**
     * Read a quantifier starting at `$offset`.
     *
     * Returns `[isRepeating (can match >=2), isVariable (min != max), consumedBytes]`.
     *
     * @return array{0: bool, 1: bool, 2: int}
     */
    private static function readQuantifier(string $body, int $offset): array
    {
        $length = strlen($body);
        if ($offset >= $length) {
            return [false, false, 0];
        }

        $char = $body[$offset];
        $consumed = 0;
        $isRepeating = false;
        $isVariable = false;

        if ($char === '+' || $char === '*') {
            $isRepeating = true;
            $isVariable = true;
            $consumed = 1;
        } elseif ($char === '?') {
            $isRepeating = false;
            $isVariable = true;
            $consumed = 1;
        } elseif ($char === '{') {
            if (preg_match('/^\{(\d+)(?:,(\d*))?\}/', substr($body, $offset), $matches) !== 1) {
                return [false, false, 0];
            }

            $consumed = strlen($matches[0]);
            $min = (int) $matches[1];
            $hasComma = str_contains($matches[0], ',');
            $maxStr = $matches[2] ?? '';

            if (! $hasComma) {
                $isRepeating = $min > 1;
                $isVariable = false;
            } elseif ($maxStr === '') {
                $isRepeating = true;
                $isVariable = true;
            } else {
                $max = (int) $maxStr;
                $isRepeating = $max > 1;
                $isVariable = $max !== $min;
            }
        } else {
            return [false, false, 0];
        }

        // Consume optional lazy `?` or possessive `+` modifier.
        if (($offset + $consumed) < $length && in_array($body[$offset + $consumed], ['?', '+'], true)) {
            $consumed++;
        }

        return [$isRepeating, $isVariable, $consumed];
    }

    /**
     * Conservative check for quantified alternation branches that can overlap catastrophically.
     */
    private static function hasOverlappingAlternation(string $innerBody): bool
    {
        $branches = self::splitTopLevelAlternations($innerBody);
        $seenFirstTokens = [];

        foreach ($branches as $branch) {
            $trimmed = ltrim($branch, '^');
            if ($trimmed === '') {
                return true;
            }

            // Wildcards or shorthand classes inside repeated alternations can easily overlap.
            if (
                str_contains($trimmed, '.')
                || str_contains($trimmed, '\\w')
                || str_contains($trimmed, '\\d')
                || str_contains($trimmed, '\\s')
                || str_contains($trimmed, '[')
            ) {
                return true;
            }

            $firstToken = $trimmed[0];
            if (isset($seenFirstTokens[$firstToken])) {
                return true;
            }

            $seenFirstTokens[$firstToken] = true;
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function splitTopLevelAlternations(string $body): array
    {
        $branches = [];
        $current = '';
        $depth = 0;
        $inCharClass = false;
        $length = strlen($body);

        for ($i = 0; $i < $length; $i++) {
            $char = $body[$i];

            if ($char === '\\' && ($i + 1) < $length) {
                $current .= $char.$body[$i + 1];
                $i++;

                continue;
            }

            if ($inCharClass) {
                $current .= $char;
                if ($char === ']') {
                    $inCharClass = false;
                }

                continue;
            }

            if ($char === '[') {
                $inCharClass = true;
                $current .= $char;

                continue;
            }

            if ($char === '(') {
                $depth++;
                $current .= $char;

                continue;
            }

            if ($char === ')') {
                $depth = max(0, $depth - 1);
                $current .= $char;

                continue;
            }

            if ($char === '|' && $depth === 0) {
                $branches[] = $current;
                $current = '';

                continue;
            }

            $current .= $char;
        }

        $branches[] = $current;

        return $branches;
    }
}
