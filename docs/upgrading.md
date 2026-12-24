# Upgrading Guide

Follow the sections below when upgrading `phoenixpev/anagnosis` and `@phoenixpev/anagnosis` across `v1.0.x`, `v1.1.x`, and `v2.0.0`.

## Upgrading from `v1.1.x` to `v2.0.0`

### 1. Define the `reviewOcrExtractions` gate for production four-eyes review (breaking)

In `v2.0.0`, `OcrServiceProvider` registers a fail-closed default `reviewOcrExtractions` gate matching `viewOcrAuditLogs`. Outside `local` and `testing` environments (and whenever `ocr.templates.multi_tenant` is `true`), `POST /ocr/extractions/{extraction}/four-eyes/approve` and `.../reject` return `HTTP 403 forbidden` unless your host application defines the gate explicitly.

Register `reviewOcrExtractions` (and `viewOcrAuditLogs` if using Tier 4) in `App\Providers\AppServiceProvider::boot()`:

```php
use Illuminate\Support\Facades\Gate;
use Phoenixpev\Anagnosis\Models\OcrExtraction;

Gate::define('reviewOcrExtractions', function ($user, OcrExtraction $extraction): bool {
    return $user->hasRole('ocr_reviewer');
});
```

### 2. Send `version_lock` on four-eyes approve and reject requests (breaking)

`FourEyesAction::approve()` and `FourEyesAction::reject()` now require a positive integer `version_lock` (`>= 1`) matching the extraction row's current `version_lock`. Requests omitting `version_lock` or sending a stale version receive `HTTP 409 optimistic_lock_conflict`.

Update custom HTTP clients to send `{ "version_lock": extraction.version_lock, "note": "..." }` (the built-in `useOcrBatchInbox` composable and `<OcrBatchInbox>` component already include `version_lock`).

### 3. Stop bypassing `pending_approval` via generic extraction endpoints (behavioral)

`ExtractionCrudActions` enforces dual-control state integrity:

- `PATCH /ocr/extractions/{extraction}` and `POST /ocr/extractions/{extraction}/approve` reject modifications or direct approvals of extractions in `pending_approval` status with `HTTP 409 four_eyes_approval_required`.
- `PATCH /ocr/extractions/{extraction}` rejects direct transitions *to* `pending_approval` or `committed` (`HTTP 409 four_eyes_approval_required`), and rejects payload/status edits on already `committed` extractions (`HTTP 409 invalid_extraction_state`).

Use `POST /ocr/extractions/{extraction}/request-approval`, `.../four-eyes/approve`, and `.../four-eyes/reject` for dual-control workflows.

### 4. Remove `document_text` and `system_prompt` from HTTP `/ai/compare` payloads (breaking)

`CompareAiProvidersRequest` no longer accepts caller-supplied `document_text` or `system_prompt` over HTTP (`POST /ocr/scans/{scan}/ai/compare`). The server always derives document text from the owned `{scan}` (respecting `scope: selected_excerpt` and `page_numbers`) and derives any system prompt from the registered `action_key`.

If server-side PHP code needs to compare custom text directly via `CompareAiProvidersAction::execute()`, pass `trustCallerPayload: true` explicitly.

### 5. Update `config/ocr.php` with new `v2.0` keys

Merge or re-publish `config/ocr.php` (`php artisan vendor:publish --tag=ocr-config`) to pick up new v2.0 defaults:

- `ocr.notifications.date_trigger_channels => null` (inherits `ocr.notifications.channels`, matching `template_drift_channels`, `batch_completed_channels`, and `review_required_channels`)
- `ocr.storage.encrypt_files => (bool) env('OCR_ENCRYPT_FILES', false)`
- `ocr.limits.max_container_files => 25`, `max_container_nesting_depth => 2`, `max_container_uncompressed_kb => 51200`
- `ocr.drivers.apple_vision => ['binary' => env('OCR_APPLE_VISION_BINARY')]`
- `ocr.drivers.barcode => ['zbarimg_binary' => env('ZBARIMG_BINARY') ?: null]`
- `ocr.targets.qa_sampling_rate => 0.0`
- `ocr.webhooks` (`enabled`, `signing_secret`, `endpoints`, `max_retries`, `rate_limit_per_minute`)
- `ocr.security.allow_container_uploads => false`

### 6. Publish optional `v2.0` Tier 3 migrations (if using dossiers, drop links, or date triggers)

If you use Tier 3 or Tier 4, publish the updated `ocr-migrations-documents` tag and run `php artisan migrate` to add:

- `2026_01_01_000003_create_ocr_dossiers_table.php` (`ocr_dossiers`)
- `2026_01_01_000007_create_ocr_drop_links_table.php` (`ocr_drop_links`)
- `2026_01_01_000008_create_ocr_date_triggers_table.php` (`ocr_date_triggers`)

Tier 1 (stateless) and Tier 2 (templates-only) installations require no migrations.

### 7. Update frontend peer dependencies and CSS tokens

Update `@phoenixpev/anagnosis` and ensure your frontend workspace meets the peer requirements in `package.json`:

- `vue` `^3.5`
- `@inertiajs/vue3` `^2.3` (optional peer; native Precognition headers only — remove `laravel-precognition-vue-inertia` if installed)
- `tailwindcss` `^4.2.2` (optional peer)
- `vite` `^8.0`, `typescript` `~6.0.2`

If you previously published editable Vue SFCs via `php artisan ocr:install --components`, re-run with `--force` (or diff changes manually) to pull in `<OcrMobileCameraCapture>` and `<OcrPipelineInspector>`.

## Upgrading from `v1.0.x` to `v1.1.0`

1. **Publish Tier 3/4 migrations added in v1.1** (optional, only if adopting batch review or saved prompts):
   - `ocr-migrations-templates` adds `ocr_template_variants`.
   - `ocr-migrations-documents` adds `ocr_batches` and `ocr_extractions`.
   - `ocr-migrations-audit` adds `ocr_saved_prompts`.
2. **External vision redaction preview requirement:** when `ocr.ai.allow_image_context` is `true` and a page has redaction zones, external AI vision calls require a matching flattened redacted preview generated by `POST /ocr/scans/{scan}/redact` (`HTTP 422 redaction_preview_required` otherwise).
3. **Notification resolvers:** configure `ocr.notifications.notifiable_resolver` and `ocr.notifications.batch_notifiable_resolver` if you want automated template drift or batch completion notifications.
4. **Clear route and config caches** after upgrading:

```bash
php artisan config:clear
php artisan route:clear
php artisan ocr:doctor
```

## Direct upgrade from `v1.0.x` to `v2.0.0`

Apply the `v1.0.x -> v1.1.0` migration and config steps, then complete all seven steps in `v1.1.x -> v2.0.0` above. Finally run `php artisan ocr:doctor` and your test suite (`composer test` and `pnpm run test`).
