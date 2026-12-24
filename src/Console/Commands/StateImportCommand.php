<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Models\OcrDossier;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Phoenixpev\Anagnosis\Models\OcrSavedPrompt;
use Phoenixpev\Anagnosis\Models\OcrTemplate;
use Phoenixpev\Anagnosis\Support\OcrSchema;
use Phoenixpev\Anagnosis\Templates\TemplatePackValidator;

/**
 * Validates and imports a portable OCR state snapshot produced by `ocr:state:export`.
 */
final class StateImportCommand extends Command
{
    protected $signature = 'ocr:state:import
        {path : Path to the state snapshot JSON file}
        {--force : Overwrite existing records that match by ID}';

    protected $description = 'Import a portable Anagnosis OCR state JSON snapshot.';

    public function handle(TemplatePackValidator $packValidator): int
    {
        $pathArg = $this->argument('path');
        $path = is_string($pathArg) ? trim($pathArg) : '';
        $force = (bool) $this->option('force');

        if ($path === '' || str_contains($path, "\0") || ! is_file($path)) {
            $this->components->error("State snapshot file not found: {$path}");

            return self::FAILURE;
        }

        $raw = @file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            $this->components->error("State snapshot file is empty or unreadable: {$path}");

            return self::FAILURE;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->components->error('Invalid JSON state snapshot: '.$e->getMessage());

            return self::FAILURE;
        }

        if (
            ! is_array($decoded)
            || ($decoded['format'] ?? null) !== StateExportCommand::FORMAT_IDENTIFIER
            || ($decoded['schema_version'] ?? null) !== StateExportCommand::SCHEMA_VERSION
        ) {
            $this->components->error('Unsupported or invalid Anagnosis state snapshot format.');

            return self::FAILURE;
        }

        $templates = $this->normalizeRecordList($decoded['templates'] ?? null);
        foreach ($templates as $index => $template) {
            $packCandidate = $this->pickKeys($template, [
                'slug', 'name', 'description', 'target_key', 'ocr_profile',
                'mode', 'schema_version', 'version', 'filename_pattern',
                'auto_tags', 'definition',
            ]);
            if (array_key_exists('auto_tags', $packCandidate) && $packCandidate['auto_tags'] === null) {
                $packCandidate['auto_tags'] = [];
            }

            $errors = $packValidator->validateTemplate($packCandidate);
            if ($errors !== []) {
                $this->components->error("Invalid template at index {$index}: ".implode('; ', $errors));

                return self::FAILURE;
            }
        }

        $connection = OcrSchema::connection();
        $schema = Schema::connection($connection);
        $imported = 0;
        $skipped = 0;
        $extractionsSkipped = 0;

        DB::connection($connection)->transaction(function () use (
            $schema,
            $decoded,
            $templates,
            $force,
            &$imported,
            &$skipped,
            &$extractionsSkipped,
        ): void {
            if ($schema->hasTable('ocr_templates')) {
                /** @var list<array{id: string, parent_template_id: string}> $pendingParents */
                $pendingParents = [];

                foreach ($templates as $row) {
                    $id = is_string($row['id'] ?? null) && Str::isUuid($row['id']) ? $row['id'] : null;
                    $existing = $id !== null ? OcrTemplate::withTrashed()->find($id) : null;
                    if ($existing !== null && ! $force) {
                        $skipped++;

                        continue;
                    }

                    $model = $existing ?? new OcrTemplate;
                    $attributes = $this->pickKeys($row, [
                        'id', 'owner_type', 'owner_id', 'owner_scope_key', 'slug', 'name',
                        'description', 'target_key', 'ocr_profile',
                        'mode', 'schema_version', 'version', 'definition', 'filename_pattern',
                        'auto_tags', 'auto_approve_config', 'is_active', 'match_count',
                        'manual_override_rate',
                    ]);
                    $attributes['parent_template_id'] = null;
                    $model->fill($attributes);
                    if ($force && $existing !== null && $existing->trashed()) {
                        $model->deleted_at = null;
                    }
                    $model->save();
                    $imported++;

                    $parentId = is_string($row['parent_template_id'] ?? null) && Str::isUuid($row['parent_template_id'])
                        ? $row['parent_template_id']
                        : null;
                    if ($parentId !== null && $parentId !== $model->id) {
                        $pendingParents[] = [
                            'id' => $model->id,
                            'parent_template_id' => $parentId,
                        ];
                    }
                }

                foreach ($pendingParents as $link) {
                    if (OcrTemplate::query()->whereKey($link['parent_template_id'])->exists()) {
                        OcrTemplate::query()
                            ->whereKey($link['id'])
                            ->update(['parent_template_id' => $link['parent_template_id']]);
                    }
                }
            }

            if ($schema->hasTable('ocr_dossiers')) {
                foreach ($this->normalizeRecordList($decoded['dossiers'] ?? null) as $row) {
                    $id = is_string($row['id'] ?? null) && Str::isUuid($row['id']) ? $row['id'] : null;
                    $existing = $id !== null ? OcrDossier::query()->find($id) : null;
                    if ($existing !== null && ! $force) {
                        $skipped++;

                        continue;
                    }

                    $model = $existing ?? new OcrDossier;
                    $model->fill($this->pickKeys($row, ['id', 'owner_type', 'owner_id', 'title', 'metadata']));
                    $model->save();
                    $imported++;
                }
            }

            if ($schema->hasTable('ocr_saved_prompts')) {
                foreach ($this->normalizeRecordList($decoded['saved_prompts'] ?? null) as $row) {
                    $id = is_string($row['id'] ?? null) && Str::isUuid($row['id']) ? $row['id'] : null;
                    $existing = $id !== null ? OcrSavedPrompt::query()->find($id) : null;
                    if ($existing !== null && ! $force) {
                        $skipped++;

                        continue;
                    }

                    $model = $existing ?? new OcrSavedPrompt;
                    $model->fill($this->pickKeys($row, ['id', 'user_id', 'label', 'prompt', 'default_scope']));
                    $model->save();
                    $imported++;
                }
            }

            if ($schema->hasTable('ocr_batches')) {
                foreach ($this->normalizeRecordList($decoded['batches'] ?? null) as $row) {
                    $id = is_string($row['id'] ?? null) && Str::isUuid($row['id']) ? $row['id'] : null;
                    $existing = $id !== null ? OcrBatch::query()->find($id) : null;
                    if ($existing !== null && ! $force) {
                        $skipped++;

                        continue;
                    }

                    $model = $existing ?? new OcrBatch;
                    $model->fill($this->pickKeys($row, [
                        'id', 'owner_type', 'owner_id', 'status', 'total_files',
                        'processed_files', 'failed_files', 'target_key', 'metadata',
                    ]));
                    $model->save();
                    $imported++;
                }
            }

            if ($schema->hasTable('ocr_extractions')) {
                $hasDocumentsTable = $schema->hasTable('ocr_documents');
                $hasBatchesTable = $schema->hasTable('ocr_batches');
                $hasTemplatesTable = $schema->hasTable('ocr_templates');

                foreach ($this->normalizeRecordList($decoded['extractions'] ?? null) as $row) {
                    $documentId = is_string($row['document_id'] ?? null) && Str::isUuid($row['document_id'])
                        ? $row['document_id']
                        : null;
                    if (
                        ! $hasDocumentsTable
                        || $documentId === null
                        || ! OcrDocument::query()->whereKey($documentId)->exists()
                    ) {
                        $skipped++;
                        $extractionsSkipped++;

                        continue;
                    }

                    $id = is_string($row['id'] ?? null) && Str::isUuid($row['id']) ? $row['id'] : null;
                    $existing = $id !== null ? OcrExtraction::query()->find($id) : null;
                    if ($existing !== null && ! $force) {
                        $skipped++;
                        $extractionsSkipped++;

                        continue;
                    }

                    $attributes = $this->pickKeys($row, [
                        'id', 'batch_id', 'document_id', 'template_id', 'target_key',
                        'status', 'mapped_payload', 'validation_errors', 'soft_warnings',
                        'reviewer_notes', 'locked_by_user_id', 'locked_at', 'version_lock',
                        'committed_by_user_id', 'approved_by_user_id', 'approved_at',
                        'committed_model_type', 'committed_model_id',
                    ]);

                    if (
                        isset($attributes['batch_id'])
                        && is_string($attributes['batch_id'])
                        && (! $hasBatchesTable || ! Str::isUuid($attributes['batch_id']) || ! OcrBatch::query()->whereKey($attributes['batch_id'])->exists())
                    ) {
                        $attributes['batch_id'] = null;
                    }

                    if (
                        isset($attributes['template_id'])
                        && is_string($attributes['template_id'])
                        && (! $hasTemplatesTable || ! Str::isUuid($attributes['template_id']) || ! OcrTemplate::query()->whereKey($attributes['template_id'])->exists())
                    ) {
                        $attributes['template_id'] = null;
                    }

                    $model = $existing ?? new OcrExtraction;
                    $model->fill($attributes);
                    $model->save();
                    $imported++;
                }
            }
        });

        $summary = "State import completed: {$imported} imported, {$skipped} skipped";
        if ($extractionsSkipped > 0) {
            $summary .= " ({$extractionsSkipped} extraction(s) skipped)";
        }
        $summary .= '.';

        $this->components->info($summary);

        return self::SUCCESS;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeRecordList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $records = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $record = [];
            foreach ($entry as $k => $v) {
                if (is_string($k)) {
                    $record[$k] = $v;
                }
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $allowedKeys
     * @return array<string, mixed>
     */
    private function pickKeys(array $row, array $allowedKeys): array
    {
        $filtered = [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $row)) {
                $filtered[$key] = $row[$key];
            }
        }

        return $filtered;
    }
}
