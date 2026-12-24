<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Phoenixpev\Anagnosis\Actions\TemplateCrudActions;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Templates\TemplatePackValidator;

/**
 * Validates and imports a portable JSON Template Pack (`schema_version: 1`).
 */
final class ImportTemplatesCommand extends Command
{
    protected $signature = 'ocr:templates:import
        {path : Path to the Template Pack JSON file}
        {--dry-run : Validate without saving templates}';

    protected $description = 'Validate and import a portable OCR Template Pack JSON file.';

    public function handle(
        Filesystem $files,
        TemplateCrudActions $actions,
        TemplatePackValidator $packValidator,
    ): int {
        $pathArg = $this->argument('path');
        $path = is_string($pathArg) ? str_replace('\\', '/', $pathArg) : '';

        if ($path === '' || ! $files->exists($path)) {
            $this->components->error("Template pack file not found: {$path}");

            return self::FAILURE;
        }

        $contents = $files->get($path);

        if ((bool) $this->option('dry-run')) {
            try {
                $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                $this->components->error('Invalid JSON: '.$e->getMessage());

                return self::FAILURE;
            }

            if (! is_array($decoded)) {
                $this->components->error('Template pack must decode to a JSON object.');

                return self::FAILURE;
            }

            $errors = $packValidator->validatePack($decoded);
            if ($errors !== []) {
                foreach ($errors as $error) {
                    $this->components->error($error);
                }

                return self::FAILURE;
            }

            $count = is_array($decoded['templates'] ?? null) ? count($decoded['templates']) : 0;
            $this->components->info("[DRY RUN] Template pack is valid ({$count} template(s)).");

            return self::SUCCESS;
        }

        try {
            $outcome = $actions->importPack($contents);
        } catch (OcrException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($outcome['warnings'] as $warning) {
            $this->components->warn($warning->message);
        }

        $slugs = array_map(static fn (OcrTemplateData $t): string => $t->slug, $outcome['imported']);
        $this->components->info('Imported '.count($slugs).' template(s): '.implode(', ', $slugs));

        return self::SUCCESS;
    }
}
