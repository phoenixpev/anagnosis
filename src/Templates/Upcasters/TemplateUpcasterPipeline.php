<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates\Upcasters;

use InvalidArgumentException;

/**
 * Immutable, chainable template schema migration pipeline (v0 -> v1 -> ...).
 *
 * @api
 */
final class TemplateUpcasterPipeline
{
    public const int CURRENT_SCHEMA_VERSION = 1;

    /** @var array<int, callable(array<string, mixed>): array<string, mixed>> */
    private array $upcasters = [];

    /**
     * @param  array<int, callable(array<string, mixed>): array<string, mixed>>  $upcasters
     */
    public function __construct(array $upcasters = [], private readonly bool $includeDefaults = true)
    {
        if ($this->includeDefaults) {
            $this->upcasters[0] = self::upcastV0ToV1(...);
        }

        foreach ($upcasters as $fromVersion => $upcaster) {
            $this->upcasters[$fromVersion] = $upcaster;
        }
    }

    /**
     * Return a new pipeline instance with the given version upcaster registered.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $upcaster
     */
    public function withUpcaster(int $fromVersion, callable $upcaster): self
    {
        $merged = $this->upcasters;
        $merged[$fromVersion] = $upcaster;

        return new self($merged, includeDefaults: false);
    }

    public function currentVersion(): int
    {
        return self::CURRENT_SCHEMA_VERSION;
    }

    /**
     * Migrate a single template payload from its current `schema_version` to `$targetVersion`.
     *
     * @param  array<string, mixed>  $templateData
     * @return array<string, mixed>
     */
    public function upcast(array $templateData, ?int $targetVersion = null): array
    {
        $target = $targetVersion ?? self::CURRENT_SCHEMA_VERSION;
        $rawVersion = $templateData['schema_version'] ?? 0;

        if (! is_int($rawVersion)) {
            throw new InvalidArgumentException('Template schema_version must be an integer.');
        }

        if ($rawVersion < 0) {
            throw new InvalidArgumentException("Unsupported negative template schema_version [{$rawVersion}].");
        }

        if ($rawVersion > $target) {
            throw new InvalidArgumentException(
                "Template schema_version [{$rawVersion}] is newer than supported version [{$target}].",
            );
        }

        $current = $rawVersion;
        $data = $templateData;

        while ($current < $target) {
            if (! isset($this->upcasters[$current])) {
                throw new InvalidArgumentException(
                    "No template upcaster registered to migrate from schema_version [{$current}] to [".($current + 1).'].',
                );
            }

            $upcaster = $this->upcasters[$current];
            $nextData = $upcaster($data);
            $nextVersionRaw = $nextData['schema_version'] ?? ($current + 1);
            $nextVersion = is_int($nextVersionRaw) && $nextVersionRaw > $current
                ? $nextVersionRaw
                : $current + 1;

            $nextData['schema_version'] = $nextVersion;
            $data = $nextData;
            $current = $nextVersion;
        }

        $data['schema_version'] = $current;

        return $data;
    }

    /**
     * Migrate a portable Template Pack envelope and every template entry inside it.
     *
     * @param  array<string, mixed>  $packData
     * @return array<string, mixed>
     */
    public function upcastPack(array $packData, ?int $targetVersion = null): array
    {
        $target = $targetVersion ?? self::CURRENT_SCHEMA_VERSION;
        $rawPackVersion = $packData['schema_version'] ?? 0;

        if (! is_int($rawPackVersion)) {
            throw new InvalidArgumentException('Template pack schema_version must be an integer.');
        }

        if ($rawPackVersion < 0 || $rawPackVersion > $target) {
            throw new InvalidArgumentException(
                "Template pack schema_version [{$rawPackVersion}] is outside supported range [0..{$target}].",
            );
        }

        $rawTemplates = $packData['templates'] ?? [];
        if (! is_array($rawTemplates)) {
            throw new InvalidArgumentException('Template pack templates must be a list.');
        }

        $templates = [];
        foreach ($rawTemplates as $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException('Each template pack entry must be an object.');
            }

            $templates[] = $this->upcast(self::stringKeyedArray($entry), $target);
        }

        $packData['schema_version'] = $target;
        $packData['templates'] = $templates;

        return $packData;
    }

    /**
     * Default v0 -> v1 migration converting legacy template keys and split zone lists.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function upcastV0ToV1(array $data): array
    {
        if (! isset($data['ocr_profile']) && is_string($data['profile'] ?? null)) {
            $data['ocr_profile'] = self::toSnakeCase($data['profile']);
        } elseif (is_string($data['ocr_profile'] ?? null)) {
            $data['ocr_profile'] = self::toSnakeCase($data['ocr_profile']);
        }
        unset($data['profile']);

        if (! isset($data['ocr_profile'])) {
            $data['ocr_profile'] = 'balanced';
        }

        if (is_string($data['mode'] ?? null)) {
            $data['mode'] = self::toSnakeCase($data['mode']);
        } else {
            $data['mode'] = 'standard';
        }

        if (! is_int($data['version'] ?? null) || $data['version'] < 1) {
            $data['version'] = 1;
        }

        if (! is_array($data['auto_tags'] ?? null)) {
            $data['auto_tags'] = [];
        }

        $definition = is_array($data['definition'] ?? null)
            ? self::stringKeyedArray($data['definition'])
            : [];

        $zones = [];
        if (is_array($definition['zones'] ?? null)) {
            foreach ($definition['zones'] as $rawZone) {
                if (is_array($rawZone)) {
                    $zones[] = self::normalizeZone(self::stringKeyedArray($rawZone));
                }
            }
        } else {
            $legacyGroups = [
                'anchors' => 'anchor',
                'negative_anchors' => 'negative_anchor',
                'fields' => 'field',
                'redactions' => 'redaction',
            ];

            foreach ($legacyGroups as $legacyKey => $defaultType) {
                $group = $definition[$legacyKey] ?? ($data[$legacyKey] ?? null);
                if (! is_array($group)) {
                    continue;
                }

                foreach ($group as $index => $rawZone) {
                    if (! is_array($rawZone)) {
                        continue;
                    }

                    $zone = self::stringKeyedArray($rawZone);
                    if (! isset($zone['type'])) {
                        $zone['type'] = $defaultType;
                    }
                    if (! isset($zone['id'])) {
                        $zone['id'] = 'z_'.$defaultType.'_'.($index + 1);
                    }
                    $zones[] = self::normalizeZone($zone);
                }

                unset($definition[$legacyKey], $data[$legacyKey]);
            }
        }

        $definition['zones'] = $zones;
        $data['definition'] = $definition;
        $data['schema_version'] = 1;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $zone
     * @return array<string, mixed>
     */
    private static function normalizeZone(array $zone): array
    {
        if (is_string($zone['type'] ?? null)) {
            $zone['type'] = self::toSnakeCase($zone['type']);
        }

        if (is_string($zone['strategy'] ?? null)) {
            $zone['strategy'] = self::toSnakeCase($zone['strategy']);
        }

        if (is_string($zone['direction'] ?? null)) {
            $zone['direction'] = self::toSnakeCase($zone['direction']);
        }

        if (isset($zone['page']) && ! isset($zone['page_target'])) {
            $zone['page_target'] = $zone['page'];
            unset($zone['page']);
        }

        if (is_array($zone['bbox'] ?? null)) {
            $zone['bbox'] = self::normalizeBbox(self::stringKeyedArray($zone['bbox']));
        } elseif (isset($zone['left'], $zone['top'], $zone['width'], $zone['height'])) {
            $zone['bbox'] = self::normalizeBbox([
                'left' => $zone['left'],
                'top' => $zone['top'],
                'width' => $zone['width'],
                'height' => $zone['height'],
            ]);
            unset($zone['left'], $zone['top'], $zone['width'], $zone['height']);
        }

        return $zone;
    }

    /**
     * @param  array<string, mixed>  $bbox
     * @return array<string, mixed>
     */
    private static function normalizeBbox(array $bbox): array
    {
        if (isset($bbox['left']) && ! isset($bbox['x'])) {
            $bbox['x'] = $bbox['left'];
            unset($bbox['left']);
        }
        if (isset($bbox['top']) && ! isset($bbox['y'])) {
            $bbox['y'] = $bbox['top'];
            unset($bbox['top']);
        }
        if (isset($bbox['width']) && ! isset($bbox['w'])) {
            $bbox['w'] = $bbox['width'];
            unset($bbox['width']);
        }
        if (isset($bbox['height']) && ! isset($bbox['h'])) {
            $bbox['h'] = $bbox['height'];
            unset($bbox['height']);
        }

        return $bbox;
    }

    private static function toSnakeCase(string $value): string
    {
        $converted = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', trim($value));
        $normalized = str_replace('-', '_', $converted ?? $value);

        return strtolower($normalized);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $input): array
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
