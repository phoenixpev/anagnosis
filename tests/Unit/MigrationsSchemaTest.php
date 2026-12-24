<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Models\OcrAuditLog;
use Phoenixpev\Anagnosis\Models\OcrTemplate;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * @return list<object>
 */
function loadOcrMigrations(): array
{
    $migrationDir = dirname(__DIR__, 2).'/database/migrations';
    $files = glob($migrationDir.'/*.php') ?: [];
    sort($files, SORT_STRING);

    $migrations = [];

    foreach ($files as $file) {
        $migration = require $file;
        $migrations[] = $migration;
    }

    return $migrations;
}

/**
 * @param  list<object>  $migrations
 */
function migrateAllUp(array $migrations): void
{
    foreach ($migrations as $migration) {
        $migration->up();
    }
}

/**
 * @param  list<object>  $migrations
 */
function migrateAllDown(array $migrations): void
{
    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }
}

it('migrates all 10 opt-in tables up and down cleanly across every morph_key_type', function (string $morphKeyType): void {
    config()->set('ocr.database.morph_key_type', $morphKeyType);

    $expectedTables = [
        'ocr_templates',
        'ocr_template_variants',
        'ocr_dossiers',
        'ocr_documents',
        'ocr_batches',
        'ocr_extractions',
        'ocr_drop_links',
        'ocr_date_triggers',
        'ocr_audit_logs',
        'ocr_saved_prompts',
    ];

    $migrations = loadOcrMigrations();
    expect($migrations)->toHaveCount(10);

    migrateAllUp($migrations);

    foreach ($expectedTables as $table) {
        expect(Schema::hasTable($table))->toBeTrue("Expected table [{$table}] to exist after migrating up.");
    }

    expect(Schema::hasColumn('ocr_audit_logs', 'updated_at'))->toBeFalse();
    expect(Schema::hasColumn('ocr_templates', 'owner_scope_key'))->toBeTrue();

    // Verify expected SQLite column type matches the configured morph_key_type.
    $auditUserCol = collect(DB::select('PRAGMA table_info(ocr_audit_logs)'))
        ->firstWhere('name', 'user_id');
    expect($auditUserCol)->not->toBeNull();

    $colType = strtolower((string) $auditUserCol->type);
    if ($morphKeyType === 'id') {
        expect($colType)->toContain('int');
    } else {
        expect($colType)->toContain('varchar');
    }

    // Verify down() cleanly removes all 10 tables in reverse dependency order.
    migrateAllDown($migrations);

    foreach ($expectedTables as $table) {
        expect(Schema::hasTable($table))->toBeFalse("Expected table [{$table}] to be dropped after migrating down.");
    }
})->with([
    'string' => ['string'],
    'id' => ['id'],
    'uuid' => ['uuid'],
    'ulid' => ['ulid'],
]);

it('rejects unsupported morph_key_type values', function (): void {
    config()->set('ocr.database.morph_key_type', 'bigint');

    expect(static fn (): string => OcrSchema::morphKeyType())
        ->toThrow(InvalidArgumentException::class);
});

it('computes owner_scope_key and enforces uniqueness for global NULL owners and tenant owners', function (): void {
    expect(OcrSchema::ownerScopeKey(null, null))->toBe('global');
    expect(OcrSchema::ownerScopeKey('', ''))->toBe('global');
    expect(OcrSchema::ownerScopeKey('tenant', '42'))->toBe('tenant:42');

    $migrations = loadOcrMigrations();
    migrateAllUp($migrations);

    $first = OcrTemplate::query()->create([
        'slug' => 'shared-statement',
        'name' => 'Global Statement',
        'owner_type' => null,
        'owner_id' => null,
        'definition' => ['zones' => []],
    ]);

    expect($first->owner_scope_key)->toBe('global');

    // Duplicate global (NULL, NULL) slug must fail via UNIQUE(owner_scope_key, slug).
    expect(static fn () => OcrTemplate::query()->create([
        'slug' => 'shared-statement',
        'name' => 'Duplicate Global Statement',
        'owner_type' => null,
        'owner_id' => null,
        'definition' => ['zones' => []],
    ]))->toThrow(QueryException::class);

    // Distinct tenant owners may share the exact same slug independently.
    $tenantA = OcrTemplate::query()->create([
        'slug' => 'shared-statement',
        'name' => 'Tenant A Statement',
        'owner_type' => 'tenant',
        'owner_id' => 'tenant-a',
        'definition' => ['zones' => []],
    ]);

    $tenantB = OcrTemplate::query()->create([
        'slug' => 'shared-statement',
        'name' => 'Tenant B Statement',
        'owner_type' => 'tenant',
        'owner_id' => 'tenant-b',
        'definition' => ['zones' => []],
    ]);

    expect($tenantA->owner_scope_key)->toBe('tenant:tenant-a');
    expect($tenantB->owner_scope_key)->toBe('tenant:tenant-b');

    // Duplicate slug within the same tenant must also fail.
    expect(static fn () => OcrTemplate::query()->create([
        'slug' => 'shared-statement',
        'name' => 'Duplicate Tenant A Statement',
        'owner_type' => 'tenant',
        'owner_id' => 'tenant-a',
        'definition' => ['zones' => []],
    ]))->toThrow(QueryException::class);
});

it('enforces append-only immutability on OcrAuditLog and permits explicit GDPR helpers only', function (): void {
    $migrations = loadOcrMigrations();
    migrateAllUp($migrations);

    $entry = OcrAuditLog::query()->create([
        'id' => (string) Str::uuid(),
        'user_id' => 'user-123',
        'owner_type' => 'user',
        'owner_id' => 'user-123',
        'action' => AuditAction::AiAssist,
        'driver' => 'fixture',
        'ai_provider' => 'fake',
        'data_locality' => DataLocality::External,
        'consent_policy_hash' => hash('sha256', 'policy'),
        'ip_hash' => hash('sha256', '127.0.0.1'),
        'metadata' => ['action_key' => 'summarize'],
        'created_at' => now(),
    ]);

    expect(static function () use ($entry): void {
        $entry->driver = 'tampered';
        $entry->save();
    })->toThrow(LogicException::class);

    expect(static fn (): ?bool => $entry->delete())
        ->toThrow(LogicException::class);

    $fresh = $entry->fresh();
    expect($fresh)->not->toBeNull();
    expect($fresh?->driver)->toBe('fixture');

    // Explicit GDPR anonymization succeeds and clears subject identifiers.
    expect($fresh?->anonymizeForGdpr())->toBeTrue();

    $anonymized = $entry->fresh();
    expect($anonymized?->user_id)->toBeNull();
    expect($anonymized?->owner_type)->toBeNull();
    expect($anonymized?->owner_id)->toBeNull();
    expect($anonymized?->ip_hash)->toBeNull();
    expect($anonymized?->metadata['gdpr_anonymized'] ?? null)->toBeTrue();

    // Direct delete remains forbidden even after anonymization.
    expect(static fn (): ?bool => $anonymized?->delete())
        ->toThrow(LogicException::class);

    // Explicit GDPR deletion succeeds and removes the row.
    expect($anonymized?->forceDeleteForGdpr())->toBeTrue();
    expect(OcrAuditLog::query()->find($entry->id))->toBeNull();
});
