# Adoption Tiers

Anagnosis does not force database tables on your application. Start completely stateless in Tier 1 and publish only the migrations you need as your workflow grows.

## Tier summary

| Tier | Workspace & templates | Migration tag | Tables created | Best for |
| :--- | :--- | :--- | :--- | :--- |
| **Tier 1: Stateless** | `workspace.store = cache`, `templates.store = json_files` | None | 0 | Quick scans, form autofill, ephemeral exports, zero-DB utilities |
| **Tier 2: Templates** | Cache workspace + DB templates | `ocr-migrations-templates` | 2 (`ocr_templates`, `ocr_template_variants`) | Reusable extraction templates, inheritance, variants, drift metrics |
| **Tier 3: Documents & Review** | `workspace.store = database` + DB templates | `ocr-migrations-documents` (auto-includes `templates`) | 6 (`ocr_dossiers`, `ocr_documents`, `ocr_batches`, `ocr_extractions`, `ocr_drop_links`, `ocr_date_triggers`) | Persistent scans, batch inbox, dossiers, four-eyes review, drop links, date triggers |
| **Tier 4: Audit & Governance** | Tier 3 + compliance tables | `ocr-migrations-audit` | 2 (`ocr_audit_logs`, `ocr_saved_prompts`) | Append-only AI/OCR compliance audit trail, GDPR export/erasure, saved prompts |

## Publishing migrations by tier

Use `ocr:install` with a comma-separated `--migrations` list, or publish individual tags via `vendor:publish`:

```bash
# Tier 1: config only (0 tables)
php artisan ocr:install

# Tier 2: templates only (2 tables)
php artisan ocr:install --migrations=templates

# Tier 3: documents, batches, extractions, dossiers, drop links, date triggers
# Automatically includes "templates" because Tier 3 foreign keys reference ocr_templates (8 tables total)
php artisan ocr:install --migrations=documents

# Tier 4: full stack including audit logs and saved prompts (all 10 tables)
php artisan ocr:install --migrations=templates,documents,audit
```

Equivalent `vendor:publish` tags registered in `OcrServiceProvider`:

- `ocr-config` -> `config/ocr.php`
- `ocr-migrations-templates` -> `ocr_templates`, `ocr_template_variants`
- `ocr-migrations-documents` -> `ocr_dossiers`, `ocr_documents`, `ocr_batches`, `ocr_extractions`, `ocr_drop_links`, `ocr_date_triggers`
- `ocr-migrations-audit` -> `ocr_audit_logs`, `ocr_saved_prompts`

Then run `php artisan migrate`.

## All 10 opt-in tables

| Migration | Table | Model | Tier |
| :--- | :--- | :--- | :--- |
| `2026_01_01_000001_create_ocr_templates_table` | `ocr_templates` | `OcrTemplate` | 2 |
| `2026_01_01_000002_create_ocr_template_variants_table` | `ocr_template_variants` | `OcrTemplateVariant` | 2 |
| `2026_01_01_000003_create_ocr_dossiers_table` | `ocr_dossiers` | `OcrDossier` | 3 |
| `2026_01_01_000004_create_ocr_documents_table` | `ocr_documents` | `OcrDocument` | 3 |
| `2026_01_01_000005_create_ocr_batches_table` | `ocr_batches` | `OcrBatch` | 3 |
| `2026_01_01_000006_create_ocr_extractions_table` | `ocr_extractions` | `OcrExtraction` | 3 |
| `2026_01_01_000007_create_ocr_drop_links_table` | `ocr_drop_links` | `OcrDropLink` | 3 |
| `2026_01_01_000008_create_ocr_date_triggers_table` | `ocr_date_triggers` | `OcrDateTrigger` | 3 |
| `2026_01_01_000009_create_ocr_audit_logs_table` | `ocr_audit_logs` | `OcrAuditLog` | 4 |
| `2026_01_01_000010_create_ocr_saved_prompts_table` | `ocr_saved_prompts` | `OcrSavedPrompt` | 4 |

## Configuring database connection and morph key type

Before running migrations, configure `ocr.database` in `config/ocr.php` (or `.env`):

```dotenv
OCR_DB_CONNECTION=          # Optional dedicated DB connection (null = default connection)
OCR_MORPH_KEY_TYPE=string   # 'string' (default, 64 chars) | 'id' | 'uuid' | 'ulid'
```

`OcrSchema` applies `morph_key_type` across every polymorphic `owner` / `ocrable` relationship and `user_id` column in all 10 migrations:

- `string` (default): `varchar(64)` — works with integer, UUID, ULID, and string keys without schema changes.
- `id`: `unsignedBigInteger` (`nullableNumericMorphs`).
- `uuid`: native UUID columns (`nullableUuidMorphs`).
- `ulid`: native ULID columns (`nullableUlidMorphs`).

All package Eloquent models resolve `config('ocr.database.connection')` automatically via `getConnectionName()`.

## Switching stores between tiers

### Tier 1 (Zero-DB)

```dotenv
OCR_WORKSPACE_STORE=cache
OCR_WORKSPACE_TTL_MINUTES=60
OCR_TEMPLATE_STORE=json_files
OCR_TEMPLATES_PATH=resources/ocr-templates
```

Scan metadata and results expire automatically from cache after `OCR_WORKSPACE_TTL_MINUTES`. Schedule `php artisan ocr:prune` to clean up expired scratch and temporary Tier 1 scan directories.

### Tier 3 & Tier 4 (Database-backed)

```dotenv
OCR_WORKSPACE_STORE=database
OCR_TEMPLATE_STORE=database
OCR_RETENTION_POLICY=retain_days   # ephemeral | redacted_only | retain_days | permanent
OCR_RETENTION_DAYS=30
```

`DatabaseWorkspaceStore` persists scan records to `ocr_documents` while using `CacheWorkspaceStore` for transient preview state. If Tier 4's `ocr_audit_logs` table is absent in a Tier 1–3 installation, `AuditLogger` degrades cleanly to redacted summary entries on `ocr.security.log_channel` instead of throwing SQL errors.

## Attaching OCR documents to host models

Add the `HasOcrDocuments` trait (`Phoenixpev\Anagnosis\Models\Concerns\HasOcrDocuments`) to any Eloquent model in Tier 3+:

```php
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Models\Concerns\HasOcrDocuments;

class CaseFile extends Model
{
    use HasOcrDocuments;
}

$documents = $caseFile->ocrDocuments()->get();
$latest = $caseFile->latestOcrDocument;
```

## Portable state snapshots

Export or migrate workflow state (`ocr_templates`, `ocr_dossiers`, `ocr_saved_prompts`, `ocr_batches`, `ocr_extractions`) between environments without secrets or document binaries:

```bash
php artisan ocr:state:export storage/app/anagnosis-state.json
php artisan ocr:state:import storage/app/anagnosis-state.json --force
```
