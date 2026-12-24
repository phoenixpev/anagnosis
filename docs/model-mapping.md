# Model Mapping

`OcrTarget` defines an explicit allowlist schema that parses, validates, resolves relations for, and transactionally persists OCR output onto Eloquent models without mass-assignment risks.

## Defining an `OcrTarget`

Scaffold a target class in `app/Ocr/Targets/`:

```bash
php artisan make:ocr-target DocumentRecordTarget
```

Override `configure()` to declare allowlisted fields, relations, computed values, validation rules, authorization, duplicate checks, and persistence behavior:

```php
<?php

declare(strict_types=1);

namespace App\Ocr\Targets;

use App\Models\Contact;
use App\Models\DocumentRecord;
use App\Models\LineItem;
use Illuminate\Contracts\Auth\Authenticatable;
use Phoenixpev\Anagnosis\Targets\OcrField;
use Phoenixpev\Anagnosis\Targets\OcrRelation;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\ValidationRules\OcrMinConfidence;
use Phoenixpev\Anagnosis\Targets\ValidationRules\OcrValidChecksum;

final class DocumentRecordTarget extends OcrTarget
{
    protected function configure(): void
    {
        $this
            ->label('Document Record')
            ->model(DocumentRecord::class)
            ->summaryColumn('reference_number')
            ->provenanceColumn('ocr_provenance')
            ->duplicateCheck(['reference_number', 'contact_id'])
            ->authorize('create')
            ->fields([
                OcrField::make('reference_number')
                    ->label('Reference Number')
                    ->type('string')
                    ->required()
                    ->rules(['max:64']),

                OcrField::make('issued_on')
                    ->label('Issue Date')
                    ->type('date')
                    ->required(),

                OcrField::make('total_amount')
                    ->label('Total Amount')
                    ->type('money')
                    ->required(),

                OcrField::make('iban')
                    ->label('Account IBAN')
                    ->type('string')
                    ->sensitive()
                    ->pii()
                    ->rules([new OcrValidChecksum('iban')]),
            ])
            ->relations([
                OcrRelation::belongsTo('contact')
                    ->label('Contact')
                    ->model(Contact::class)
                    ->displayColumn('name')
                    ->searchColumns(['name', 'email'])
                    ->scopeQuery(fn ($query, ?Authenticatable $user) => $query->where('team_id', $user?->team_id))
                    ->allowCreate(),

                OcrRelation::hasMany('items')
                    ->label('Line Items')
                    ->model(LineItem::class)
                    ->minItems(0)
                    ->maxItems(100)
                    ->fields([
                        OcrField::make('description')->type('string')->required(),
                        OcrField::make('quantity')->type('integer')->default(1),
                        OcrField::make('unit_amount')->type('decimal')->required(),
                    ]),
            ])
            ->computed('item_count', fn (array $data): int => count($data['items'] ?? []))
            ->validateAfter(function (array $parsed, array $context): array {
                $warnings = [];
                if (($parsed['total_amount'] ?? 0) > 10000) {
                    $warnings['total_amount'][] = [
                        'code' => 'high_value',
                        'message' => 'Amount exceeds 10,000; double-check before committing.',
                    ];
                }

                return ['errors' => [], 'warnings' => $warnings];
            });
    }
}
```

Register the target in `config/ocr.php`:

```php
'targets' => [
    'registry' => [
        'document_record' => App\Ocr\Targets\DocumentRecordTarget::class,
    ],
    'undo_window_seconds' => 300,
    'qa_sampling_rate' => 0.0,
],
```

You can also define targets inline with `OcrTarget::make('key')` or delegate persistence completely with `->persistUsing(fn (array $payload, array $meta) => ...)`.

## Scaffolding from Eloquent models with PHP 8 attributes

Use `#[OcrTargetAttribute]` and `#[OcrFieldAttribute]` alongside `ModelTargetScaffolder::fromModel()`:

```php
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Targets\Attributes\OcrFieldAttribute as OcrFieldAttr;
use Phoenixpev\Anagnosis\Targets\Attributes\OcrTargetAttribute;
use Phoenixpev\Anagnosis\Targets\ModelTargetScaffolder;

#[OcrTargetAttribute(key: 'contact', label: 'Contact', authorize: 'create')]
class Contact extends Model
{
    protected $fillable = ['full_name', 'email', 'tax_id'];

    #[OcrFieldAttr(type: 'string', label: 'Full Name', required: true)]
    public string $full_name;

    #[OcrFieldAttr(type: 'email', pii: true)]
    public ?string $email = null;

    #[OcrFieldAttr(type: 'string', sensitive: true, pii: true)]
    public ?string $tax_id = null;
}

$target = app(ModelTargetScaffolder::class)->fromModel(Contact::class);
```

When `$only` is passed (`fromModel(Contact::class, only: ['full_name', 'email'])`), it acts as a strict allowlist. When omitted, `ModelTargetScaffolder` inspects `$fillable`, `$casts`, and attributes while automatically excluding `$hidden` attributes and sensitive/admin/tenant/key columns (`id`, `password`, `is_admin`, `role`, `tenant_id`, `owner_id`, `api_token`, timestamps, and matching patterns).

## Built-in field types (`FieldTypeRegistry`)

All 12 built-in types implement `Phoenixpev\Anagnosis\Contracts\OcrFieldType`:

| Type name | Purpose |
| :--- | :--- |
| `string` | Single-line trimmed text |
| `text` | Multi-line text |
| `integer` | Locale-aware integer parsing |
| `decimal` | Locale-aware decimal parsing |
| `money` | Currency + decimal amount parsing |
| `date` | Calendar date parsing (`YYYY-MM-DD`) |
| `datetime` | Date + time parsing |
| `boolean` | Truthy/falsy string normalization |
| `enum` | BackedEnum or explicit `values` allowlist |
| `email` | Normalized email address |
| `phone` | Phone number normalization |
| `url` | Normalized URL |

Create custom field types with `php artisan make:ocr-field-type` and register them via `app(FieldTypeRegistry::class)->register(new MyFieldType)`.

## Relations (`OcrRelation`)

Four Eloquent relation kinds are supported:

- `OcrRelation::belongsTo($key)` — searches existing records via `GET /ocr/targets/{target}/relations/{relation}/search` and optionally creates missing ones when `allowCreate()` is enabled (enforcing the related model's `create` policy if one exists).
- `OcrRelation::hasOne($key)` — maps nested fields to a single related model.
- `OcrRelation::hasMany($key)` — maps repeating rows with `minItems()`, `maxItems()`, and nested `fields()`.
- `OcrRelation::belongsToMany($key)` — resolves and syncs related record IDs.

Always attach `->scopeQuery(...)` on multi-tenant relations. `TargetValidator` and `SearchTargetRelationAction` apply the exact same query scope to both autocomplete search and `Rule::exists()`.

## Validation, checksums, parsers, and enrichment

- **Laravel rules & FormRequests:** pass field rules on `OcrField::rules(...)`, target-level rules on `OcrTarget::rules(...)`, or reuse an existing `FormRequest` with `OcrTarget::formRequest(...)`.
- **`OcrMinConfidence`:** fails validation when a field's OCR confidence is below `$threshold` (`0.0–1.0`) unless the field appears in `manually_verified_fields`.
- **`OcrValidChecksum`:** validates deterministic checksums for `iban` (mod-97), `luhn`, `ean13`, `ean8`, `isbn10`, `isbn13`, and `isbn`.
- **Hard errors vs soft warnings:** `validateAfter()` returns both `errors` (block commit with `HTTP 422 validation_failed`) and `warnings` (block commit with `HTTP 422 warnings_unacknowledged` until the reviewer submits `acknowledge_warnings: true`).
- **Parsers and helpers:** `LocaleNumberParser`, `SynonymMapper`, `UnitConverter`, `FieldSplitCombine`, `OutlierDetector`, `SchemaDriftDetector`, and enrichment resolvers (`ChecksumEnrichmentResolver`, `EanEnrichmentResolver`, `IsbnEnrichmentResolver`, `PostcodeEnrichmentResolver`).

## Commits, duplicates, idempotency, undo, and approval

`TargetPersister::commit()` executes inside a database transaction on the target model's connection:

- **Create and update modes:** `POST /ocr/targets/{target}/commit` creates a record; `POST /ocr/targets/{target}/{modelId}/commit` updates only scalar fields and `belongsTo` foreign keys explicitly present in the request payload and returns a `diff` of changed attributes.
- **Duplicate detection:** if `duplicateCheck()` finds a match, commit throws `HTTP 409 duplicate_conflict` (hiding the conflicting record's ID/summary if the user lacks `view` authorization). Resubmit with `duplicate_resolution: 'update_existing'` or `'skip'`.
- **Idempotency:** passing `idempotency_key` caches the commit response for 24 hours under a distributed cache lock (`HTTP 409 idempotency_conflict` if concurrent). Raw single-use undo tokens are never stored in idempotency cache entries.
- **Provenance column:** when `provenanceColumn()` is configured, `TargetPersister` writes `fields`, `source_scan_ids`, `target_key`, and a per-commit `chain_of_custody_hash` (SHA-256 over `target_key`, `source_scan_ids`, `actor_id`, and normalized `fields`) into that JSON column.
- **Single-use undo tokens:** non-custom commits issue an expiring undo token (`ocr.targets.undo_window_seconds = 300`). `POST /ocr/commits/{undoToken}/undo` rolls back the create or restores `previousAttributes` for the committing actor.
- **Four-eyes dual control:** configure `OcrTarget::requiresApproval(true)` or a closure `fn (array $data, ?Authenticatable $user): bool`. Commits return `status: 'pending_approval'` and dispatch `OcrRecordPendingApproval`. A second authorized reviewer approves or rejects via `FourEyesApprovalService` (`POST /ocr/extractions/{extraction}/four-eyes/approve` or `.../reject`).

## Standalone governance helpers (`QaSampler` and `ChainOfCustodyHasher`)

Both services are registered as singletons in `OcrServiceProvider` and called programmatically when needed:

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Phoenixpev\Anagnosis\Targets\ChainOfCustodyHasher;
use Phoenixpev\Anagnosis\Targets\QaSampler;

// Route a configured fraction (ocr.targets.qa_sampling_rate) of commits to dual-control review
$target->requiresApproval(
    fn (array $data, ?Authenticatable $user): bool => app(QaSampler::class)->shouldSample(
        seed: (string) ($data['reference_number'] ?? ''),
    ),
);

// Build or verify a linked tamper-evident custody hash across scans/documents
$hasher = app(ChainOfCustodyHasher::class);
$payloadHash = $hasher->hashPayload($extractedFields);
$custodyHash = $hasher->hash(
    fileHash: $ocrResult->fileHash,
    scanId: $scanId,
    templateVersion: 1,
    driver: 'tesseract',
    extractedPayloadHash: $payloadHash,
    previousHash: $previousCustodyHash,
    committedAt: now(),
);
```
