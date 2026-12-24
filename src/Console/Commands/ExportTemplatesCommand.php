<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Templates\TemplatePackValidator;

/**
 * Exports active OCR templates into a portable JSON Template Pack (`schema_version: 1`).
 */
final class ExportTemplatesCommand extends Command
{
    protected $signature = 'ocr:templates:export
        {--slug= : Export only the specified template slug or ID}
        {--output= : Destination JSON file path (writes to stdout when omitted)}';

    protected $description = 'Export OCR templates as a portable JSON Template Pack.';

    public function handle(
        TemplateStore $templateStore,
        TemplatePackValidator $packValidator,
        Filesystem $files,
    ): int {
        $slugOption = $this->option('slug');
        $templates = [];

        if (is_string($slugOption) && trim($slugOption) !== '') {
            $found = $templateStore->find(trim($slugOption));
            if ($found === null) {
                $this->components->error("Template '{$slugOption}' was not found.");

                return self::FAILURE;
            }
            $templates[] = $found;
        } else {
            $templates = $templateStore->activeFor()->all();
        }

        $pack = [
            'format' => TemplatePackValidator::FORMAT_IDENTIFIER,
            'schema_version' => TemplatePackValidator::CURRENT_SCHEMA_VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'templates' => array_values(array_map(
                static fn (OcrTemplateData $template): array => $template->toPackTemplateArray(),
                $templates,
            )),
        ];

        $packValidator->assertValidPack($pack);

        $json = json_encode($pack, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $outputPath = $this->option('output');

        if (is_string($outputPath) && trim($outputPath) !== '') {
            $normalized = str_replace('\\', '/', trim($outputPath));
            $files->ensureDirectoryExists(dirname($normalized));
            $files->put($normalized, $json."\n");
            $this->components->info('Exported '.count($templates)." template(s) to {$normalized}.");

            return self::SUCCESS;
        }

        $this->line($json);

        return self::SUCCESS;
    }
}
