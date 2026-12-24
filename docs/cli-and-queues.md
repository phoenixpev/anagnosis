# CLI and Queues

Anagnosis registers 17 Artisan commands, 5 queue jobs, 17 domain events, and 4 notification classes.

## Artisan commands (17)

### Setup, diagnostics, and maintenance

| Command | Options / Arguments | Description |
| :--- | :--- | :--- |
| `ocr:install` | `--migrations=` (`templates,documents,audit`), `--components`, `--components-path=`, `--force` | Publishes `config/ocr.php`, opt-in migration tiers (auto-including `templates` when `documents` is requested), and optional Vue SFCs. |
| `ocr:doctor` | — | Checks PHP `>=8.3`, extensions, optional binaries, drivers, scratch path writability, AI status, circuit breakers, and optional database tables. |
| `ocr:prune` | `--hours=24`, `--dry-run` | Deletes expired scratch workspaces, orphaned Tier 1 scan directories (safely preserving Tier 3 `ocr_documents`), and retention-expired documents. |
| `ocr:lang:install` | `{lang}`, `--dir=`, `--sha256=` (required), `--source=` | Downloads or copies a Tesseract `.traineddata` pack and verifies its 64-char hex SHA-256 digest before atomically installing it. Only `https://` URLs or local paths are accepted. |
| `ocr:benchmark` | `--driver=fixture`, `--profile=balanced`, `--iterations=5` (`1–100`) | Benchmarks OCR driver throughput, latency percentiles, and memory delta. |

### Scanning, ingestion, and automation

| Command | Options / Arguments | Description |
| :--- | :--- | :--- |
| `ocr:scan` | `{path}`, `--driver=`, `--profile=`, `--format=txt`, `--output=`, `--template=` | Runs a local scan, optionally applies a template, and writes output to stdout or `--output`. Accepts all 14 `ExportFormat` cases (`txt`, `md`, `json`, `csv`, `tsv`, `pdf`, `xlsx`, `pdfa`, `hocr`, `alto`, `page_xml`, `vcf`, `ics`, `audit_pdf`). |
| `ocr:ingest` | `{directory}`, `--target=`, `--batch` | Bulk-ingests documents from a local directory; with `--batch`, creates an `OcrBatch` and dispatches queued processing. |
| `ocr:watch` | `{directory}`, `--once`, `--interval=5`, `--driver=`, `--processed-dir=`, `--failed-dir=`, `--delete-source` | Polls a directory for supported images/PDFs and dispatches `ProcessWatchedFolderFile` jobs (supports `SIGINT`/`SIGTERM` when `ext-pcntl` is loaded). |
| `ocr:triggers:check` | `--date=`, `--dry-run` | Evaluates due `ocr_date_triggers` rows idempotently (`WHERE fired_at IS NULL`), dispatches `OcrDateTriggerFired`, and notifies owners via `OcrDateTriggerDueNotification`. |

### Templates and state portability

| Command | Options / Arguments | Description |
| :--- | :--- | :--- |
| `ocr:templates:export` | `--slug=`, `--output=` | Exports templates as a portable JSON Template Pack (`phoenixpev.anagnosis.template_pack`). |
| `ocr:templates:import` | `{path}`, `--dry-run` | Validates (via `TemplatePackValidator`) and imports a Template Pack JSON file. |
| `ocr:state:export` | `{path}` | Exports `ocr_templates`, `ocr_dossiers`, `ocr_saved_prompts`, `ocr_batches`, and `ocr_extractions` to JSON (`anagnosis-state`) without secrets or raw files. |
| `ocr:state:import` | `{path}`, `--force` | Imports a portable `anagnosis-state` JSON snapshot. |

### Code generators

| Command | Default namespace | Generates |
| :--- | :--- | :--- |
| `make:ocr-target {name} [--force]` | `App\Ocr\Targets` | `OcrTarget` subclass |
| `make:ocr-driver {name} [--force]` | `App\Ocr\Drivers` | `OcrDriver` implementation |
| `make:ocr-ai-provider {name} [--force]` | `App\Ocr\Ai` | `AiProvider` implementation |
| `make:ocr-field-type {name} [--force]` | `App\Ocr\FieldTypes` | `OcrFieldType` implementation |

### Example CLI usage

```bash
# Scan a PDF and export Markdown to disk
php artisan ocr:scan storage/app/sample.pdf --driver=pdf_native --format=md --output=storage/app/sample.md

# Install German Tesseract language data with mandatory SHA-256 verification
php artisan ocr:lang:install deu --dir=/usr/share/tesseract-ocr/5/tessdata --sha256=<64-hex-sha256>

# Run one pass of folder watching and move processed files
php artisan ocr:watch /var/spool/incoming --once --processed-dir=/var/spool/done --failed-dir=/var/spool/failed
```

## Queue jobs (5)

All five jobs run on `config('ocr.queues.queue', 'ocr')` and optional `config('ocr.queues.connection')`, use the `ocr` rate limiter registered in `OcrServiceProvider`, and emit Laravel Horizon tags.

| Job | Timeout | Max exceptions | Middleware | Horizon tags | Purpose |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `ProcessOcrDocument` | 180 s | 3 (`backoff: 30`, `retryUntil: +15m`) | `WithoutOverlapping("anagnosis:scan:{scanId}")`, `RateLimited('ocr')` | `ocr`, `driver:{driver}`, `target:{target}` | Executes deferred/async scans, decrypts transient PDF passwords via `Crypt`, updates `WorkspaceStore` progress, and reports batch outcomes. |
| `ProcessOcrBatch` | 120 s | 3 (`backoff: 30`, `retryUntil: +15m`) | `WithoutOverlapping("anagnosis:batch:{batchId}")`, `RateLimited('ocr')` | `ocr`, `ocr-batch`, `driver:{driver}`, `batch:{batchId}`, `target:{target}` | Fans out `ProcessOcrDocument` jobs for each scan in a batch, tracks `processed_files` / `failed_files` atomically, and dispatches `OcrBatchCompletedNotification`. |
| `GenerateSearchablePdf` | 180 s | 3 (`backoff: 30`, `retryUntil: +15m`) | `WithoutOverlapping("anagnosis:searchable-pdf:{scanId}")`, `RateLimited('ocr')` | `ocr`, `searchable-pdf`, `scan:{scanId}` | Builds a pure-PHP searchable PDF 1.4 (`PurePhpSearchablePdfBuilder`) from stored raster page previews and syncs `ocr_documents.searchable_pdf_path`. |
| `ProcessWatchedFolderFile` | 180 s | 3 (`backoff: 30`, `retryUntil: +15m`) | `WithoutOverlapping("anagnosis:watch:{sha256(path)}")`, `RateLimited('ocr')` | `ocr`, `watch-ingest`, `driver:{driver}` | Validates path containment, magic-byte MIME, limits, and AV hook before ingesting a watched file and moving/deleting the source. |
| `DispatchOcrWebhook` | 30 s | `ocr.webhooks.max_retries` (default 3; jittered backoff `[10, 60, 300]`, `retryUntil: +30m`) | `RateLimited('ocr')` (`ocr.webhooks.rate_limit_per_minute`, default 60) | `ocr`, `webhook`, `event:{event}`, `delivery:{deliveryId}` | Signs and delivers outbound webhooks with encrypted per-endpoint secrets (`forEndpoint()`), DNS-pinned `CURLOPT_RESOLVE`, SSRF IP checks, and redirect blocking. |

Run a dedicated worker for OCR jobs so CPU-heavy Tesseract or PDF tasks do not starve your default application queue:

```bash
php artisan queue:work --queue=ocr --tries=3 --timeout=180
```

## Scheduling recommendations

Add pruning and date-trigger evaluation to `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('ocr:prune --hours=24')->hourly()->withoutOverlapping();
Schedule::command('ocr:triggers:check')->dailyAt('08:00')->withoutOverlapping();
```

## Events and notifications

### Domain events (17)

Located under `Phoenixpev\Anagnosis\Events`:

- **Scan lifecycle:** `OcrStarted`, `OcrPageProcessed`, `OcrPagesProcessed`, `OcrCompleted`, `OcrFailed`, `OcrLowConfidenceDetected`
- **Templates:** `OcrTemplateMatched`, `OcrTemplateApplied`, `OcrTemplateSaved`, `OcrTemplateDriftDetected`
- **Targets & commits:** `OcrValidationFailed`, `OcrRecordCommitted`, `OcrRecordPendingApproval`, `OcrCommitUndone`
- **AI privacy & billing:** `AiOcrConsentGranted`, `AiUsageRecorded`
- **Triggers:** `OcrDateTriggerFired`

Enable optional Laravel Echo broadcasting for scan progress events via `OCR_BROADCAST_EVENTS=true` (`ocr.queues.broadcast_events`).

### Notifications (4)

Located under `Phoenixpev\Anagnosis\Notifications` (all `ShouldQueue` and PII-redacted via `LogRedactor`):

| Notification | Channel override key | Fallback |
| :--- | :--- | :--- |
| `OcrTemplateDriftDetectedNotification` | `ocr.notifications.template_drift_channels` | `ocr.notifications.channels` (`['database']`) |
| `OcrBatchCompletedNotification` | `ocr.notifications.batch_completed_channels` | `ocr.notifications.channels` (`['database']`) |
| `OcrReviewRequiredNotification` | `ocr.notifications.review_required_channels` | `ocr.notifications.channels` (`['database']`) |
| `OcrDateTriggerDueNotification` | `ocr.notifications.date_trigger_channels` | `ocr.notifications.channels` (`['database']`) |

Configure `ocr.notifications.notifiable_resolver` (for template drift) and `ocr.notifications.batch_notifiable_resolver` (for batch completion) in `config/ocr.php` to route notifications to your admin users or teams.
