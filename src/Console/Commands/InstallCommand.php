<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * Installs Anagnosis config, opt-in tier migrations, and optional Vue SFCs
 * copied directly from `resources/js/components/*.vue` (single source of truth).
 */
final class InstallCommand extends Command
{
    protected $signature = 'ocr:install
        {--migrations= : Comma-separated migration tiers to publish (templates,documents,audit)}
        {--components : Copy Vue 3 SFC components from package resources into resources/js/components/anagnosis}
        {--components-path= : Custom destination directory for published Vue components}
        {--force : Overwrite existing published files}';

    protected $description = 'Install Anagnosis OCR configuration, opt-in migrations, and optional Vue components.';

    public function handle(Filesystem $files): int
    {
        $force = (bool) $this->option('force');

        $this->call('vendor:publish', [
            '--tag' => 'ocr-config',
            '--force' => $force,
        ]);

        $this->publishMigrations($force);

        if ((bool) $this->option('components')) {
            $this->publishComponents($files, $force);
        }

        $this->components->info('Anagnosis OCR installation complete.');

        return self::SUCCESS;
    }

    private function publishMigrations(bool $force): void
    {
        $raw = $this->option('migrations');
        if (! is_string($raw) || trim($raw) === '') {
            return;
        }

        $allowed = ['templates', 'documents', 'audit'];
        $requested = [];

        foreach (explode(',', strtolower($raw)) as $part) {
            $tier = trim($part);
            if ($tier !== '' && in_array($tier, $allowed, true)) {
                $requested[] = $tier;
            }
        }

        // Tier 3 `documents` tables carry foreign keys to Tier 2 `templates`, so always auto-include templates.
        if (in_array('documents', $requested, true) && ! in_array('templates', $requested, true)) {
            array_unshift($requested, 'templates');
            $this->components->info('Auto-included "templates" migrations because "documents" depends on ocr_templates.');
        }

        $ordered = array_values(array_intersect($allowed, array_unique($requested)));

        foreach ($ordered as $tier) {
            $this->call('vendor:publish', [
                '--tag' => "ocr-migrations-{$tier}",
                '--force' => $force,
            ]);
        }
    }

    private function publishComponents(Filesystem $files, bool $force): void
    {
        $sourceDir = $this->normalizePath(dirname(__DIR__, 3).'/resources/js/components');
        $customTarget = $this->option('components-path');
        $targetDir = $this->normalizePath(
            is_string($customTarget) && trim($customTarget) !== ''
                ? trim($customTarget)
                : resource_path('js/components/anagnosis'),
        );

        if (! $files->isDirectory($sourceDir)) {
            $this->components->warn("Component source directory not found: {$sourceDir}");

            return;
        }

        $vueFiles = glob($sourceDir.'/*.vue') ?: [];
        if ($vueFiles === []) {
            $this->components->warn('No Vue SFC components found in resources/js/components/.');

            return;
        }

        $files->ensureDirectoryExists($targetDir);
        $copied = 0;

        foreach ($vueFiles as $sourceFile) {
            $normalizedSource = $this->normalizePath($sourceFile);
            $filename = basename($normalizedSource);
            $destination = $this->normalizePath($targetDir.'/'.$filename);

            if ($files->exists($destination) && ! $force) {
                $this->components->warn("Skipped existing component: {$destination} (pass --force to overwrite)");

                continue;
            }

            $content = $files->get($normalizedSource);
            $rewritten = self::rewritePackageImports($content);
            $files->put($destination, $rewritten);
            $copied++;
        }

        $this->components->info("Published {$copied} Vue component(s) to {$targetDir}.");
    }

    /**
     * Rewrite relative package-internal imports to `@phoenixpev/anagnosis` while preserving sibling `.vue` imports.
     */
    public static function rewritePackageImports(string $source): string
    {
        return (string) preg_replace_callback(
            '/((?:from|import)\s*\(?\s*)([\'"])([^\'"]+)([\'"])/m',
            static function (array $matches): string {
                $prefix = $matches[1];
                $openQuote = $matches[2];
                $specifier = str_replace('\\', '/', $matches[3]);
                $closeQuote = $matches[4];

                // Preserve sibling Vue SFC imports such as './OcrPrivacyBadge.vue'.
                if (str_starts_with($specifier, './') && str_ends_with($specifier, '.vue')) {
                    return $prefix.$openQuote.$specifier.$closeQuote;
                }

                if ($specifier === '..' || str_starts_with($specifier, '../')) {
                    return $prefix.$openQuote.'@phoenixpev/anagnosis'.$closeQuote;
                }

                return $prefix.$openQuote.$specifier.$closeQuote;
            },
            $source,
        );
    }

    private function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
