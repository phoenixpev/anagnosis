<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Templates;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Support\OcrSchema;
use Phoenixpev\Anagnosis\Templates\Upcasters\TemplateUpcasterPipeline;
use RuntimeException;

/**
 * Filesystem-backed `TemplateStore` saving portable Template Packs (`schema_version: 1`)
 * under `config('ocr.templates.json_path')` with path-traversal-safe slugs, Windows `/`
 * normalization, symlink rejection, and atomic temp-file + rename writes.
 *
 * @api
 */
final class JsonFileTemplateStore implements TemplateStore
{
    private readonly ?string $basePathOverride;

    public function __construct(
        ?string $basePath = null,
        private readonly TemplatePackValidator $validator = new TemplatePackValidator,
        private readonly TemplateUpcasterPipeline $upcaster = new TemplateUpcasterPipeline,
    ) {
        $this->basePathOverride = $basePath !== null ? $this->normalizeBasePath($basePath) : null;
    }

    /**
     * @return Collection<int, OcrTemplateData>
     */
    public function activeFor(?Model $owner = null): Collection
    {
        $ownerScopeKey = $this->resolveOwnerScopeKey($owner);
        $templates = $this->loadAllVisible($ownerScopeKey);

        $active = array_values(array_filter(
            $templates,
            static fn (OcrTemplateData $template): bool => $template->isActive,
        ));

        usort(
            $active,
            static fn (OcrTemplateData $a, OcrTemplateData $b): int => strcmp(
                ($a->ownerScopeKey === $ownerScopeKey ? '0' : '1').'|'.$a->name.'|'.$a->slug,
                ($b->ownerScopeKey === $ownerScopeKey ? '0' : '1').'|'.$b->name.'|'.$b->slug,
            ),
        );

        return new Collection($active);
    }

    public function find(string $idOrSlug, ?Model $owner = null): ?OcrTemplateData
    {
        $ownerScopeKey = $this->resolveOwnerScopeKey($owner);

        if (TemplatePackValidator::isValidSlug($idOrSlug)) {
            $direct = $this->findBySlugDirect($idOrSlug, $ownerScopeKey);
            if ($direct !== null) {
                return $direct;
            }
        }

        $candidates = $this->loadAllVisible($ownerScopeKey);

        // Prefer owner-scoped records over global fallback when both match.
        $fallbackMatch = null;
        foreach ($candidates as $template) {
            if ($template->id !== $idOrSlug && $template->slug !== $idOrSlug) {
                continue;
            }

            if ($template->ownerScopeKey === $ownerScopeKey) {
                return $template;
            }

            $fallbackMatch ??= $template;
        }

        return $fallbackMatch;
    }

    public function save(OcrTemplateData $template, ?Model $owner = null): OcrTemplateData
    {
        if (! TemplatePackValidator::isValidSlug($template->slug)) {
            throw new InvalidArgumentException(
                "Invalid template slug [{$template->slug}]: must be lowercase alphanumeric/hyphen/underscore without path traversal.",
            );
        }

        [$ownerType, $ownerId, $ownerScopeKey] = $this->resolveOwnerAttributes($template, $owner);
        $directory = $this->scopeDirectory($ownerScopeKey);
        $targetPath = $this->safeTargetPath($directory, $template->slug);

        $existing = $this->readTemplateAtPath($targetPath, $ownerScopeKey);
        $maxExistingVersion = $existing->version ?? 0;
        $oldPathsToDelete = [];

        if ($template->id !== null && $template->id !== '') {
            $searchDirs = [$directory];
            if ($ownerScopeKey === OcrSchema::GLOBAL_OWNER_SCOPE_KEY) {
                $searchDirs[] = $this->basePath();
            }

            foreach ($searchDirs as $searchDir) {
                foreach ($this->listJsonFiles($searchDir) as $filePath) {
                    if ($filePath === $targetPath) {
                        continue;
                    }

                    $fileTemplates = $this->readPackTemplatesAtPath($filePath, $ownerScopeKey);
                    if (count($fileTemplates) !== 1) {
                        continue;
                    }

                    $candidate = $fileTemplates[0];
                    if ($candidate->id === $template->id && $candidate->slug !== $template->slug) {
                        $existing ??= $candidate;
                        $maxExistingVersion = max($maxExistingVersion, $candidate->version);
                        $oldPathsToDelete[] = $filePath;
                    }
                }
            }
        }

        $nextVersion = $maxExistingVersion > 0
            ? max($maxExistingVersion + 1, $template->version)
            : max(1, $template->version);
        $resolvedId = $template->id !== null && $template->id !== ''
            ? $template->id
            : ($existing->id ?? self::generateUuid());

        $persisted = new OcrTemplateData(
            id: $resolvedId,
            slug: $template->slug,
            name: $template->name,
            description: $template->description,
            parentTemplateId: $template->parentTemplateId,
            targetKey: $template->targetKey,
            ocrProfile: $template->ocrProfile,
            mode: $template->mode,
            schemaVersion: $this->upcaster->currentVersion(),
            version: $nextVersion,
            definition: $template->definition,
            filenamePattern: $template->filenamePattern,
            autoTags: $template->autoTags,
            autoApproveConfig: $template->autoApproveConfig,
            isActive: $template->isActive,
            matchCount: $template->matchCount,
            manualOverrideRate: $template->manualOverrideRate,
            ownerScopeKey: $ownerScopeKey,
            ownerType: $ownerType,
            ownerId: $ownerId,
        );

        $pack = [
            'format' => TemplatePackValidator::FORMAT_IDENTIFIER,
            'schema_version' => TemplatePackValidator::CURRENT_SCHEMA_VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'templates' => [$persisted->toPackTemplateArray()],
        ];

        $this->validator->assertValidPack($pack);

        $payload = $pack;
        $payload['store_meta'] = [
            'id' => $persisted->id,
            'parent_template_id' => $persisted->parentTemplateId,
            'auto_approve_config' => $persisted->autoApproveConfig,
            'is_active' => $persisted->isActive,
            'match_count' => $persisted->matchCount,
            'manual_override_rate' => $persisted->manualOverrideRate,
            'owner_scope_key' => $persisted->ownerScopeKey,
            'owner_type' => $persisted->ownerType,
            'owner_id' => $persisted->ownerId,
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->writeAtomic($targetPath, $json."\n");

        foreach ($oldPathsToDelete as $oldPath) {
            $this->unlinkIfSafe($oldPath);
        }

        return $persisted;
    }

    public function delete(string $idOrSlug, ?Model $owner = null): void
    {
        $ownerScopeKey = $this->resolveOwnerScopeKey($owner);
        $directory = $this->scopeDirectory($ownerScopeKey);

        if (TemplatePackValidator::isValidSlug($idOrSlug)) {
            $deleted = $this->unlinkIfSafe($this->safeTargetPath($directory, $idOrSlug));

            // Clean up legacy flat global file only when deleting from global scope.
            if ($ownerScopeKey === OcrSchema::GLOBAL_OWNER_SCOPE_KEY) {
                $deleted = $this->unlinkIfSafe($this->safeTargetPath($this->basePath(), $idOrSlug)) || $deleted;
            }

            if ($deleted) {
                return;
            }
        }

        // Fall back to ID lookup within the caller's own scope only.
        $directories = [$directory];
        if ($ownerScopeKey === OcrSchema::GLOBAL_OWNER_SCOPE_KEY) {
            $directories[] = $this->basePath();
        }

        foreach ($directories as $dir) {
            foreach ($this->listJsonFiles($dir) as $filePath) {
                $template = $this->readTemplateAtPath($filePath, $ownerScopeKey);
                if ($template !== null && $template->id === $idOrSlug) {
                    $this->unlinkIfSafe($filePath);
                }
            }
        }
    }

    private function findBySlugDirect(string $slug, string $ownerScopeKey): ?OcrTemplateData
    {
        $sources = $this->visibleSources($ownerScopeKey);

        foreach ($sources as $source) {
            $candidatePath = $this->safeTargetPath($source['dir'], $slug);
            if (! $this->isPathWithinBase($candidatePath) || is_link($candidatePath) || ! is_file($candidatePath)) {
                continue;
            }

            foreach ($this->readPackTemplatesAtPath($candidatePath, $source['scope']) as $template) {
                if ($template->slug === $slug) {
                    return $template;
                }
            }
        }

        return null;
    }

    /**
     * @return list<array{dir: string, scope: string}>
     */
    private function visibleSources(string $ownerScopeKey): array
    {
        $sources = [];

        if ($ownerScopeKey !== OcrSchema::GLOBAL_OWNER_SCOPE_KEY) {
            $sources[] = ['dir' => $this->scopeDirectory($ownerScopeKey), 'scope' => $ownerScopeKey];
        }

        $sources[] = ['dir' => $this->scopeDirectory(OcrSchema::GLOBAL_OWNER_SCOPE_KEY), 'scope' => OcrSchema::GLOBAL_OWNER_SCOPE_KEY];
        // Support flat legacy/seeded pack files placed directly under `json_path/*.json`.
        $sources[] = ['dir' => $this->basePath(), 'scope' => OcrSchema::GLOBAL_OWNER_SCOPE_KEY];

        return $sources;
    }

    /**
     * @return list<OcrTemplateData>
     */
    private function loadAllVisible(string $ownerScopeKey): array
    {
        /** @var list<OcrTemplateData> $results */
        $results = [];
        $sources = $this->visibleSources($ownerScopeKey);

        $seen = [];
        foreach ($sources as $source) {
            foreach ($this->listJsonFiles($source['dir']) as $filePath) {
                foreach ($this->readPackTemplatesAtPath($filePath, $source['scope']) as $template) {
                    $dedupeKey = $template->ownerScopeKey.'|'.$template->slug;
                    if (isset($seen[$dedupeKey])) {
                        continue;
                    }

                    $seen[$dedupeKey] = true;
                    $results[] = $template;
                }
            }
        }

        return $results;
    }

    /**
     * @return list<string>
     */
    private function listJsonFiles(string $directory): array
    {
        if (! is_dir($directory) || is_link($directory)) {
            return [];
        }

        $entries = @scandir($directory);
        if (! is_array($entries)) {
            return [];
        }

        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || ! str_ends_with(strtolower($entry), '.json')) {
                continue;
            }

            $candidate = $this->normalizePath($directory.'/'.$entry);
            if (! $this->isPathWithinBase($candidate) || is_link($candidate) || ! is_file($candidate)) {
                continue;
            }

            $files[] = $candidate;
        }

        sort($files, SORT_STRING);

        return $files;
    }

    private function readTemplateAtPath(string $path, string $scopeKey): ?OcrTemplateData
    {
        $templates = $this->readPackTemplatesAtPath($path, $scopeKey);

        return $templates[0] ?? null;
    }

    /**
     * @return list<OcrTemplateData>
     */
    private function readPackTemplatesAtPath(string $path, string $scopeKey): array
    {
        if (! $this->isPathWithinBase($path) || is_link($path) || ! is_file($path)) {
            return [];
        }

        $contents = @file_get_contents($path);
        if (! is_string($contents) || trim($contents) === '') {
            return [];
        }

        $decoded = json_decode($contents, true);
        if (! is_array($decoded)) {
            return [];
        }

        $data = self::stringKeyedArray($decoded);
        $storeMeta = is_array($data['store_meta'] ?? null)
            ? self::stringKeyedArray($data['store_meta'])
            : [];

        $rawTemplates = [];
        if (isset($data['templates']) && is_array($data['templates']) && array_is_list($data['templates'])) {
            foreach ($data['templates'] as $entry) {
                if (is_array($entry)) {
                    $rawTemplates[] = self::stringKeyedArray($entry);
                }
            }
        } else {
            $rawTemplates[] = $data;
        }

        $results = [];
        foreach ($rawTemplates as $entry) {
            try {
                $upcasted = $this->upcaster->upcast($entry);
            } catch (InvalidArgumentException) {
                continue;
            }

            if (count($rawTemplates) === 1 && $storeMeta !== []) {
                foreach (['id', 'parent_template_id', 'auto_approve_config', 'is_active', 'match_count', 'manual_override_rate', 'owner_scope_key', 'owner_type', 'owner_id'] as $metaKey) {
                    if (array_key_exists($metaKey, $storeMeta)) {
                        $upcasted[$metaKey] = $storeMeta[$metaKey];
                    }
                }
            }

            $upcasted['owner_scope_key'] = $scopeKey;
            if (! is_string($upcasted['id'] ?? null) || $upcasted['id'] === '') {
                $slug = is_string($upcasted['slug'] ?? null) ? $upcasted['slug'] : pathinfo($path, PATHINFO_FILENAME);
                $upcasted['id'] = $slug;
            }

            try {
                $results[] = OcrTemplateData::fromArray($upcasted);
            } catch (\ValueError) {
                continue;
            }
        }

        return $results;
    }

    private function writeAtomic(string $targetPath, string $content): void
    {
        if (! $this->isPathWithinBase($targetPath)) {
            throw new InvalidArgumentException('Resolved template path escapes the configured storage directory.');
        }

        $directory = dirname($targetPath);
        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create template storage directory.');
        }

        $tempPath = $this->normalizePath($directory.'/.'.bin2hex(random_bytes(8)).'.tmp');
        $written = @file_put_contents($tempPath, $content, LOCK_EX);

        if ($written === false) {
            @unlink($tempPath);

            throw new RuntimeException('Unable to write temporary template file.');
        }

        if (! @rename($tempPath, $targetPath)) {
            @unlink($tempPath);

            throw new RuntimeException('Unable to atomically move temporary template file into place.');
        }
    }

    private function unlinkIfSafe(string $path): bool
    {
        if (! $this->isPathWithinBase($path) || is_link($path) || ! is_file($path)) {
            return false;
        }

        return @unlink($path);
    }

    private function scopeDirectory(string $ownerScopeKey): string
    {
        $basePath = $this->basePath();

        if ($ownerScopeKey === OcrSchema::GLOBAL_OWNER_SCOPE_KEY) {
            return $basePath.'/global';
        }

        $scopeHash = hash('sha256', $ownerScopeKey);

        return $basePath.'/owners/'.$scopeHash;
    }

    private function safeTargetPath(string $directory, string $slug): string
    {
        if (! TemplatePackValidator::isValidSlug($slug)) {
            throw new InvalidArgumentException("Invalid template slug [{$slug}].");
        }

        $path = $this->normalizePath($directory.'/'.$slug.'.json');
        if (! $this->isPathWithinBase($path)) {
            throw new InvalidArgumentException('Template path escapes the configured storage directory.');
        }

        return $path;
    }

    private function isPathWithinBase(string $candidatePath): bool
    {
        $normalizedBase = $this->normalizePath($this->basePath());
        $normalizedCandidate = $this->normalizePath($candidatePath);

        if ($normalizedBase === '' || str_contains($normalizedCandidate, "\0")) {
            return false;
        }

        $prefix = $normalizedBase.'/';
        if (! str_starts_with($normalizedCandidate, $prefix)) {
            return false;
        }

        $relative = substr($normalizedCandidate, strlen($prefix));

        return $relative !== '' && ! str_contains($relative, '..');
    }

    private function basePath(): string
    {
        if ($this->basePathOverride !== null) {
            return $this->basePathOverride;
        }

        return $this->normalizeBasePath(self::resolveDefaultBasePath());
    }

    private function normalizeBasePath(string $path): string
    {
        $normalized = $this->normalizePath($path);
        $real = @realpath($normalized);

        return rtrim($real !== false ? $this->normalizePath($real) : $normalized, '/');
    }

    private function normalizePath(string $path): string
    {
        $replaced = str_replace('\\', '/', $path);

        return (string) preg_replace('#/+#', '/', $replaced);
    }

    private function resolveOwnerScopeKey(?Model $owner): string
    {
        if ($owner === null) {
            return OcrSchema::GLOBAL_OWNER_SCOPE_KEY;
        }

        return OcrSchema::ownerScopeKey($owner->getMorphClass(), self::normalizeOwnerId($owner->getKey()));
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: string}
     */
    private function resolveOwnerAttributes(OcrTemplateData $template, ?Model $owner): array
    {
        if ($owner !== null) {
            $ownerType = $owner->getMorphClass();
            $ownerId = self::normalizeOwnerId($owner->getKey());

            return [
                $ownerType,
                $ownerId !== null ? (string) $ownerId : null,
                OcrSchema::ownerScopeKey($ownerType, $ownerId),
            ];
        }

        if ($template->ownerType !== null && $template->ownerType !== '' && $template->ownerId !== null && $template->ownerId !== '') {
            return [
                $template->ownerType,
                $template->ownerId,
                OcrSchema::ownerScopeKey($template->ownerType, $template->ownerId),
            ];
        }

        return [null, null, OcrSchema::GLOBAL_OWNER_SCOPE_KEY];
    }

    private static function normalizeOwnerId(mixed $key): string|int|null
    {
        if (is_int($key) || is_string($key)) {
            return $key;
        }

        return null;
    }

    private static function resolveDefaultBasePath(): string
    {
        if (function_exists('app') && app()->bound('config')) {
            $configured = config('ocr.templates.json_path');
            if (is_string($configured) && trim($configured) !== '') {
                return $configured;
            }
        }

        if (function_exists('resource_path')) {
            return resource_path('ocr-templates');
        }

        throw new InvalidArgumentException('JsonFileTemplateStore requires a base path when Laravel is not booted.');
    }

    private static function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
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
