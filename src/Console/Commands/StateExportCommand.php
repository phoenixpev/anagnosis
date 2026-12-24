<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Models\OcrDossier;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Phoenixpev\Anagnosis\Models\OcrSavedPrompt;
use Phoenixpev\Anagnosis\Models\OcrTemplate;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Exports portable OCR configuration/workflow state (templates, dossiers, saved prompts,
 * batches, extractions) as JSON without secrets or raw document binaries.
 */
final class StateExportCommand extends Command
{
    public const string FORMAT_IDENTIFIER = 'anagnosis-state';

    public const int SCHEMA_VERSION = 1;

    protected $signature = 'ocr:state:export
        {path : Destination JSON file path}';

    protected $description = 'Export portable Anagnosis OCR state to a JSON snapshot file.';

    public function handle(): int
    {
        $pathArg = $this->argument('path');
        $outputPath = is_string($pathArg) ? trim($pathArg) : '';

        if ($outputPath === '' || str_contains($outputPath, "\0")) {
            $this->components->error('A valid destination file path is required.');

            return self::FAILURE;
        }

        $connection = OcrSchema::connection();
        $schema = Schema::connection($connection);

        $state = [
            'format' => self::FORMAT_IDENTIFIER,
            'schema_version' => self::SCHEMA_VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'templates' => $schema->hasTable('ocr_templates')
                ? OcrTemplate::query()->get()->map(static fn (OcrTemplate $m): array => $m->toArray())->values()->all()
                : [],
            'dossiers' => $schema->hasTable('ocr_dossiers')
                ? OcrDossier::query()->get()->map(static fn (OcrDossier $m): array => $m->toArray())->values()->all()
                : [],
            'saved_prompts' => $schema->hasTable('ocr_saved_prompts')
                ? OcrSavedPrompt::query()->get()->map(static fn (OcrSavedPrompt $m): array => $m->toArray())->values()->all()
                : [],
            'batches' => $schema->hasTable('ocr_batches')
                ? OcrBatch::query()->get()->map(static fn (OcrBatch $m): array => $m->toArray())->values()->all()
                : [],
            'extractions' => $schema->hasTable('ocr_extractions')
                ? OcrExtraction::query()->get()->map(static fn (OcrExtraction $m): array => $m->toArray())->values()->all()
                : [],
        ];

        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $dir = dirname($outputPath);

        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            $this->components->error("Unable to create output directory: {$dir}");

            return self::FAILURE;
        }

        $tempPath = $outputPath.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tempPath, $json."\n", LOCK_EX) === false || ! @rename($tempPath, $outputPath)) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
            $this->components->error("Failed to write state export file: {$outputPath}");

            return self::FAILURE;
        }

        $this->components->info("Exported Anagnosis OCR state to {$outputPath}.");

        return self::SUCCESS;
    }
}
