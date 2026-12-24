<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Models\OcrAuditLog;
use Phoenixpev\Anagnosis\Models\OcrTemplate;
use Phoenixpev\Anagnosis\Storage\CacheWorkspaceStore;
use Phoenixpev\Anagnosis\Storage\DatabaseWorkspaceStore;
use Phoenixpev\Anagnosis\Support\OcrSchema;
use Phoenixpev\Anagnosis\Templates\DatabaseTemplateStore;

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

it('round-trips full metadata and OcrResult parity in DatabaseWorkspaceStore', function (): void {
    $dossiersMigration = require dirname(__DIR__, 2).'/database/migrations/2026_01_01_000003_create_ocr_dossiers_table.php';
    $documentsMigration = require dirname(__DIR__, 2).'/database/migrations/2026_01_01_000004_create_ocr_documents_table.php';
    $dossiersMigration->up();
    $documentsMigration->up();

    $store = new DatabaseWorkspaceStore(app(CacheWorkspaceStore::class));
    $store->flush();

    $scanId = (string) Str::uuid();
    $result = OcrResult::mock(text: 'Database workspace payload', id: $scanId, driver: 'fixture');
    $createdAt = '2026-12-24T12:00:00+00:00';
    $meta = [
        'scanId' => $scanId,
        'status' => 'completed',
        'progress' => ['processed_pages' => 2, 'total_pages' => 2, 'percent' => 100],
        'ownerType' => 'user',
        'ownerId' => '42',
        'sessionId' => 'sess-abc',
        'originalFilename' => 'parity-check.pdf',
        'mimeType' => 'application/pdf',
        'fileHash' => $result->fileHash,
        'disk' => 'local',
        'originalPath' => 'ocr/original/parity-check.pdf',
        'redactedPath' => 'ocr/redacted/parity-check.png',
        'searchablePdfPath' => 'ocr/pdf/parity-check.pdf',
        'extraPaths' => ['ocr/extra/page-1.png'],
        'pageCount' => 2,
        'driver' => 'fixture',
        'profile' => 'archival_high_accuracy',
        'targetKey' => 'record',
        'retentionPolicy' => 'retain_days',
        'passwordRequired' => true,
        'zeroServerImage' => false,
        'piiFindings' => [['type' => 'email', 'match_preview' => 'a***@example.test']],
        'templateProvenance' => ['reference_code' => ['source' => 'template']],
        'redactionZones' => [['page' => 1, 'bbox' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.05]]],
        'redactedPreviews' => ['1' => ['disk' => 'local', 'path' => 'ocr/redacted/p1.png', 'mimeType' => 'image/png', 'widthPx' => 100, 'heightPx' => 100]],
        'preprocessedPreviews' => ['1' => ['disk' => 'local', 'path' => 'ocr/pre/p1.png', 'mimeType' => 'image/png', 'widthPx' => 100, 'heightPx' => 100]],
        'createdAt' => $createdAt,
        'customMetaFlag' => 'preserved-value',
    ];

    $store->putScan($scanId, $meta, $result);

    $rehydrated = $store->getMeta($scanId);
    expect($rehydrated)->not->toBeNull();
    foreach ($meta as $key => $expectedValue) {
        expect($rehydrated[$key] ?? null)->toBe($expectedValue, "Expected metadata key [{$key}] to round-trip identically.");
    }

    expect($store->getResult($scanId)?->toArray())->toBe($result->toArray());

    $updatedResult = OcrResult::mock(text: 'Updated payload text', id: $scanId, driver: 'fixture');
    $store->updateResult($scanId, $updatedResult);
    expect($store->getResult($scanId)?->text)->toBe('Updated payload text');

    $store->deleteScan($scanId);
    expect($store->getMeta($scanId))->toBeNull();
    expect($store->getResult($scanId))->toBeNull();

    // Non-UUID scan IDs fall back transparently to CacheWorkspaceStore.
    $legacyId = 'legacy-cache-scan-1';
    $store->putScan($legacyId, ['scanId' => $legacyId, 'status' => 'completed', 'ownerId' => '99'], $result);
    expect($store->getMeta($legacyId)['ownerId'] ?? null)->toBe('99');
    $store->deleteScan($legacyId);
    expect($store->getMeta($legacyId))->toBeNull();
});

it('restores soft-deleted templates via withTrashed() when re-saved in DatabaseTemplateStore', function (): void {
    $templatesMigration = require dirname(__DIR__, 2).'/database/migrations/2026_01_01_000001_create_ocr_templates_table.php';
    $templatesMigration->up();

    $store = new DatabaseTemplateStore;

    $v1 = $store->save(new OcrTemplateData(
        id: null,
        slug: 'restorable-layout',
        name: 'Restorable Layout V1',
        definition: ['zones' => []],
    ), null);

    expect($v1->id)->not->toBeNull();
    expect($v1->version)->toBe(1);

    $store->delete('restorable-layout', null);
    expect($store->find('restorable-layout', null))->toBeNull();
    expect($store->activeFor(null))->toHaveCount(0);

    $trashed = OcrTemplate::withTrashed()->find($v1->id);
    expect($trashed?->trashed())->toBeTrue();

    // Re-saving by slug must restore the soft-deleted row instead of colliding on UNIQUE(owner_scope_key, slug).
    $restoredBySlug = $store->save(new OcrTemplateData(
        id: null,
        slug: 'restorable-layout',
        name: 'Restorable Layout V2',
        definition: ['zones' => []],
    ), null);

    expect($restoredBySlug->id)->toBe($v1->id);
    expect($restoredBySlug->name)->toBe('Restorable Layout V2');
    expect($restoredBySlug->version)->toBe(2);
    expect($store->find('restorable-layout', null)?->id)->toBe($v1->id);
    expect(OcrTemplate::query()->find($v1->id)?->deleted_at)->toBeNull();

    // Soft-delete again and confirm restore by explicit UUID id also succeeds.
    $store->delete($v1->id, null);
    expect($store->find($v1->id, null))->toBeNull();

    $restoredById = $store->save(new OcrTemplateData(
        id: $v1->id,
        slug: 'restorable-layout',
        name: 'Restorable Layout V3',
        definition: ['zones' => []],
    ), null);

    expect($restoredById->id)->toBe($v1->id);
    expect($restoredById->version)->toBe(3);
    expect($store->find('restorable-layout', null)?->name)->toBe('Restorable Layout V3');
});
