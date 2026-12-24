# API Reference

Anagnosis registers **74 web routes** (`ocr.*`) and **74 Sanctum API routes** (`api.ocr.*`) with 1:1 endpoint parity.

## Route configuration and middleware

Configured under `ocr.routes` in `config/ocr.php`:

| Config key | Default | Purpose |
| :--- | :--- | :--- |
| `ocr.routes.enabled` | `true` | Registers web routes (`routes/web.php`) |
| `ocr.routes.prefix` | `'ocr'` | URL prefix for web routes |
| `ocr.routes.middleware` | `['web', 'auth']` | Group middleware for web routes |
| `ocr.routes.api_enabled` | `false` | Opt-in toggle for Sanctum API routes (`routes/api.php`) |
| `ocr.routes.api_prefix` | `'api/ocr'` | URL prefix for API routes |
| `ocr.routes.api_middleware` | `['api', 'auth:sanctum']` | Group middleware for API routes |
| `ocr.routes.ai_enabled` | `null` | `null` = register AI routes only when `ocr.ai.default !== null`; `true` = always register and gate at runtime; `false` = never register |
| `ocr.routes.signed_preview_ttl_minutes` | `15` | Lifetime of temporary signed preview/figure URLs |
| `ocr.routes.guest_strip_middleware` | `[]` | Optional custom auth middleware names to strip on guest signed `handoff` / `drop` routes (`signed` and `throttle` can never be stripped) |

Package middleware aliases registered by `OcrServiceProvider`:

- `ocr.ai.active` (`EnsureAiProviderActive`): rejects with `HTTP 404 ai_disabled` when no provider is configured, and `HTTP 403 ai_provider_not_allowed` when `provider` is neither `ocr.ai.default` nor in `ocr.ai.allowed_providers`.
- `ocr.scan.owner` (`VerifyScanOwnership`): verifies scan ownership against the authenticated user, `owner_resolver` tenant, or Tier 1 session ID (`HTTP 404 scan_not_found` or `HTTP 403 forbidden`).

In the route tables below, every route exists under both the web prefix (`/ocr`, name prefix `ocr.`) and the API prefix (`/api/ocr`, name prefix `api.ocr.`).

## Capabilities (1)

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/capabilities` | `capabilities` | Group default | Returns default driver/profile, workspace store, upload limits, driver availability/localities, installed languages, AI capabilities (`privacy_profile`, `consent_policy_hash`, `actions`), and registered targets. |

## Chunked uploads (4)

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `POST` | `/scans/chunks` | `scans.chunks.initiate` | `throttle:ocr` | Initiates a resumable chunked upload session (enforces `ocr.limits.max_chunk_total_kb`). |
| `POST` | `/scans/chunks/{uploadId}` | `scans.chunks.append` | Group default | Appends a numbered file chunk. |
| `POST` | `/scans/chunks/{uploadId}/complete` | `scans.chunks.complete` | `throttle:ocr` | Assembles chunks, validates via `FileSecurityValidator`, and creates the scan. |
| `DELETE` | `/scans/chunks/{uploadId}` | `scans.chunks.abort` | Group default | Aborts and deletes an in-progress upload session. |

## Scans, previews, figures, redaction, and export (13)

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `POST` | `/scans` | `scans.store` | `throttle:{rate_limit_per_minute},1` | Uploads one or more files (or a `browser_wasm` `browser_result` JSON payload) and runs synchronous or queued OCR. |
| `GET` | `/scans/{scan}` | `scans.show` | `VerifyScanOwnership` | Fetches scan status, progress, signed `preview_urls`, `redacted_preview_urls`, `pii_findings`, and `result`. |
| `DELETE` | `/scans/{scan}` | `scans.destroy` | `VerifyScanOwnership` | Deletes a scan workspace and associated temporary artifacts. |
| `GET` | `/scans/{scan}/pages/{page}/preview` | `scans.page.preview` | `signed`, `VerifyScanOwnership` | Streams a rendered page preview image (`{page}` numeric). |
| `GET` | `/scans/{scan}/redacted-preview` | `scans.redacted_preview` | `signed`, `VerifyScanOwnership` | Streams the flattened redacted document/preview. |
| `GET` | `/scans/{scan}/figures/{figure}` | `scans.figures.show` | `signed`, `VerifyScanOwnership` | Streams a cropped figure image detected by `FigureCropper`. |
| `POST` | `/scans/{scan}/preprocess-preview` | `scans.preprocess_preview` | `throttle:ocr`, `VerifyScanOwnership` | Generates a preprocessed preview image using submitted overrides. |
| `POST` | `/scans/{scan}/reocr-region` | `scans.reocr_region` | `throttle:ocr`, `VerifyScanOwnership` | Re-runs OCR on a normalized bounding box (`bbox`) on a specific page. |
| `POST` | `/scans/{scan}/apply-template/{template?}` | `scans.apply_template` | `throttle:ocr`, `VerifyScanOwnership` | Matches and/or applies a template to an existing scan. |
| `POST` | `/scans/{scan}/redact` | `scans.redact` | `throttle:ocr`, `VerifyScanOwnership` | Applies raster redaction boxes, stores flattened redacted previews and zone hashes. |
| `POST` | `/scans/{scan}/redact-pdf` | `scans.redact_pdf` | `throttle:ocr`, `VerifyScanOwnership` | Runs true burned-in `PdfRedactor` with zero-surviving-glyph verification. |
| `POST` | `/scans/{scan}/patch-text-layer` | `scans.patch_text_layer` | `throttle:ocr`, `VerifyScanOwnership` | Rebuilds/patches an edited searchable PDF text layer for the scan. |
| `GET` | `/scans/{scan}/export/{format}` | `scans.export` | `throttle:ocr`, `VerifyScanOwnership` | Exports the scan in any of the 14 registered `ExportFormat` cases (`txt`, `md`, `json`, `csv`, `tsv`, `pdf`, `xlsx`, `pdfa`, `hocr`, `alto`, `page_xml`, `vcf`, `ics`, `audit_pdf`). |

## AI assist, comparison, template drafting, and saved prompts (7)

Registered only when `ocr.routes.ai_enabled === true`, or when `ocr.routes.ai_enabled === null` and `ocr.ai.default !== null`.

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `POST` | `/scans/{scan}/ai/assist` | `scans.ai.assist` | `throttle:ocr`, `VerifyScanOwnership`, `EnsureAiProviderActive` | Runs AI action or prompt on the scan (SSE stream when `stream: true`, JSON when `stream: false`). Enforces `HTTP 428` consent, stripping, pseudonymization, budget, and quotas. |
| `POST` | `/templates/draft` | `templates.draft` | `throttle:ocr`, `EnsureAiProviderActive` | Uses `TemplateDrafter` to propose a validated template draft from a scan. |
| `POST` | `/scans/{scan}/ai/compare` | `scans.ai.compare` | `throttle:ocr`, `VerifyScanOwnership`, `EnsureAiProviderActive` | Compares 1–5 allowlisted providers side by side on the owned scan. Rejects caller-supplied `document_text` and `system_prompt` over HTTP. |
| `GET` | `/ai/prompts` | `ai.prompts.index` | `EnsureAiProviderActive` | Lists the user's Tier 4 `ocr_saved_prompts`. |
| `POST` | `/ai/prompts` | `ai.prompts.store` | `EnsureAiProviderActive` | Creates a saved AI prompt. |
| `PUT` | `/ai/prompts/{prompt}` | `ai.prompts.update` | `EnsureAiProviderActive` | Updates an owned saved AI prompt. |
| `DELETE` | `/ai/prompts/{prompt}` | `ai.prompts.destroy` | `EnsureAiProviderActive` | Deletes an owned saved AI prompt. |

## Model targets, validation, commit, and undo (6)

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/targets/{target}/schema` | `targets.schema` | Group default | Returns the allowlisted `OcrTargetSchema` (fields, relations, computed keys, sensitive/PII keys, approval flag). |
| `GET` | `/targets/{target}/relations/{relation}/search` | `targets.relations.search` | Group default | Searches candidates for a `belongs_to` or `belongs_to_many` relation applying `scopeQuery()`. |
| `POST` | `/targets/{target}/validate` | `targets.validate` | Group default | Dry-run parses, computes, resolves relations, and validates fields. Supports Inertia v2 native `Precognition` headers (`Precognition: true`, `Precognition-Validate-Only`). |
| `POST` | `/targets/{target}/commit` | `targets.commit` | `throttle:ocr` | Transactionally validates and creates a model (or creates a `pending_approval` extraction if `requiresApproval()` returns true). |
| `POST` | `/targets/{target}/{modelId}/commit` | `targets.commit.update` | `throttle:ocr` | Transactionally updates explicitly submitted scalar/belongsTo fields on an existing model and returns a `diff`. |
| `POST` | `/commits/{undoToken}/undo` | `commits.undo` | Group default | Consumes a single-use undo token within `ocr.targets.undo_window_seconds` and rolls back the commit. |

## Templates, simulation, learning, drift, and variants (14)

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `POST` | `/templates/import` | `templates.import` | Group default | Validates and imports a portable Template Pack JSON payload. |
| `GET` | `/templates` | `templates.index` | Group default | Lists owner-scoped templates. |
| `POST` | `/templates` | `templates.store` | Group default | Creates a template. |
| `POST` | `/templates/{template}/simulate` | `templates.simulate` | `throttle:ocr` | Dry-runs proposed template changes against historical extraction snapshots (`ImpactSimulator`). |
| `POST` | `/templates/{template}/learn` | `templates.learn` | `throttle:ocr` | Learns zone refinements from reviewer corrections (`PatternLearner` + `PiiAnchorGuard`). |
| `GET` | `/templates/{template}/drift` | `templates.drift` | Group default | Returns per-zone override rate drift diagnostics (`DriftAnalyzer`). |
| `GET` | `/templates/{template}/variants` | `templates.variants.index` | Group default | Lists layout variants for a template. |
| `POST` | `/templates/{template}/variants` | `templates.variants.store` | Group default | Creates a template variant. |
| `PUT` | `/templates/{template}/variants/{variant}` | `templates.variants.update` | Group default | Updates a template variant. |
| `DELETE` | `/templates/{template}/variants/{variant}` | `templates.variants.destroy` | Group default | Deletes a template variant. |
| `GET` | `/templates/{template}/export` | `templates.export` | Group default | Exports a single template as a portable Template Pack JSON response. |
| `GET` | `/templates/{template}` | `templates.show` | Group default | Fetches a single template. |
| `PUT` | `/templates/{template}` | `templates.update` | Group default | Updates a template. |
| `DELETE` | `/templates/{template}` | `templates.destroy` | Group default | Soft-deletes a template. |

## Batches and duplex collation (5)

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/batches` | `batches.index` | Group default | Lists owner-scoped OCR batches. |
| `POST` | `/batches` | `batches.store` | `throttle:ocr` | Creates a batch and dispatches `ProcessOcrBatch`. |
| `GET` | `/batches/{batch}` | `batches.show` | Group default | Shows batch progress and linked extractions. |
| `DELETE` | `/batches/{batch}` | `batches.destroy` | Group default | Deletes an owned batch. |
| `POST` | `/batches/{batch}/collate-duplex` | `batches.collate_duplex` | Group default | Interleaves front-pass and reverse back-pass pages from simplex scanners into collated duplex order. |

## Extractions, review queue, heartbeat, and four-eyes approval (10)

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/extractions` | `extractions.index` | Group default | Lists owner-scoped extractions (filterable by `status` and `batch_id`). |
| `GET` | `/extractions/{extraction}` | `extractions.show` | Group default | Shows a single extraction record. |
| `PATCH` | `/extractions/{extraction}` | `extractions.update` | Group default | Atomically updates `mapped_payload`, errors/warnings, or non-protected status enforcing `version_lock` (`HTTP 409`). Blocks direct edits on `pending_approval` (`four_eyes_approval_required`) and `committed` (`invalid_extraction_state`). |
| `DELETE` | `/extractions/{extraction}` | `extractions.destroy` | Group default | Rejects or deletes an extraction enforcing `version_lock`. |
| `POST` | `/extractions/{extraction}/approve` | `extractions.approve` | Group default | Approves a standard review item and returns `next_extraction_id` / `next_extraction`. Blocked with `HTTP 409 four_eyes_approval_required` when status is `pending_approval`. |
| `POST` | `/extractions/{extraction}/request-approval` | `extractions.request_approval` | Group default | Moves an owned extraction into `pending_approval` and records the submitter (`committed_by_user_id`). |
| `POST` | `/extractions/{extraction}/four-eyes/approve` | `extractions.four_eyes.approve` | Group default | Dual-control approval gated by `reviewOcrExtractions` + target `create` authorization. Requires `version_lock >= 1` (`HTTP 409`) and distinct reviewer (`HTTP 403 four_eyes_self_approval_forbidden`). |
| `POST` | `/extractions/{extraction}/four-eyes/reject` | `extractions.four_eyes.reject` | Group default | Dual-control rejection gated by `reviewOcrExtractions` + target `create` authorization. Requires `version_lock >= 1` (`HTTP 409`) and distinct reviewer (`HTTP 403 four_eyes_self_review_forbidden`). |
| `POST` | `/extractions/{extraction}/notes` | `extractions.notes.store` | Group default | Appends a field-scoped or general reviewer note (optional `version_lock` check). |
| `POST` | `/extractions/{extraction}/heartbeat` | `extractions.heartbeat` | Group default | Acquires or renews a 300-second soft reviewer lock (`HTTP 409` if held by another reviewer or `version_lock` mismatch). |

## Dossiers (5)

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/dossiers` | `dossiers.index` | Group default | Lists owner-scoped multi-document dossiers. |
| `POST` | `/dossiers` | `dossiers.store` | Group default | Creates a dossier. |
| `GET` | `/dossiers/{dossier}` | `dossiers.show` | Group default | Shows a dossier and its attached documents. |
| `POST` | `/dossiers/{dossier}/documents` | `dossiers.documents.attach` | Group default | Attaches an owned OCR document to the dossier. |
| `DELETE` | `/dossiers/{dossier}` | `dossiers.destroy` | Group default | Deletes a dossier. |

## GDPR and audit logs (3)

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/gdpr/export` | `gdpr.export` | `throttle:ocr` | Exports all Tier 2–4 OCR data for the authenticated subject via `GdprManager`. |
| `POST` | `/gdpr/erase` | `gdpr.erase` | `throttle:ocr` | Erases subject records/files and anonymizes append-only audit logs via `GdprManager` (requires explicit confirmation). |
| `GET` | `/audit-logs` | `audit_logs.index` | Group default | Paginated Tier 4 `ocr_audit_logs` gated by `viewOcrAuditLogs`. Filters: `action`, `data_locality`, `ai_provider`, `driver`, `file_hash`, `user_id` (global gate only), `scan_id`, `from`, `to`, `per_page`, `page`. |

## Handoff and drop links (6)

### Authenticated creation (2)

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `POST` | `/handoff` | `handoff.store` | `throttle:ocr` | Creates a short-lived desktop-to-mobile QR handoff link (defaults: `max_uploads = 1`, max `10`; `expires_in_minutes = 15`, max `60`). Returns temporary signed `url`, `qr_url`, and `upload_url`. |
| `POST` | `/drop-links` | `drop_links.store` | `throttle:ocr` | Creates a guest upload drop link (defaults: `max_uploads = 5`, max `100`; `expires_in_minutes = 1440`, max `10080`). Stores only the SHA-256 `token_hash`. |

### Guest signed endpoints (4)

These routes strip authentication middleware (and CSRF verification on `POST` uploads) and are protected strictly by `signed`, `throttle:ocr`, atomic quota reservation (`Cache::lock` + DB transaction), expiration checks (`HTTP 410`), and full `FileSecurityValidator` / AV checks before consuming quota.

| Method | Path | Name suffix | Route middleware | Description |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/handoff/{token}` | `handoff.show` | `signed`, `throttle:ocr` | Returns handoff link status, remaining uploads, and signed `upload_url`. |
| `POST` | `/handoff/{token}` | `handoff.upload` | `signed`, `throttle:ocr` | Validates and queues a mobile upload into `ProcessOcrDocument`. |
| `GET` | `/drop/{token}` | `drop.show` | `signed`, `throttle:ocr` | Returns drop-link status, remaining uploads, and signed `upload_url`. |
| `POST` | `/drop/{token}` | `drop.upload` | `signed`, `throttle:ocr` | Validates and queues a guest document upload into `ProcessOcrDocument`. |

## Error codes and HTTP statuses

Structured JSON error responses return `{ "code": "...", "message": "...", ... }`:

| HTTP Status | Error codes | Meaning |
| :--- | :--- | :--- |
| `403` | `forbidden`, `privacy_boundary_escalation`, `ai_provider_not_allowed`, `ai_freeform_disabled`, `four_eyes_self_approval_forbidden`, `four_eyes_self_review_forbidden`, `four_eyes_approver_required`, `four_eyes_submitter_required`, `four_eyes_reviewer_required` | Ownership/gate denial, locality downgrade attempt, unallowlisted AI provider, disabled freeform prompts, or four-eyes self-review/missing actor. |
| `404` | `ai_disabled`, `ai_provider_not_found`, `scan_not_found`, `target_not_found`, `template_not_found`, `extraction_not_found`, `batch_not_found`, `dossier_not_found`, `handoff_not_found`, `drop_link_not_found` | Disabled AI or unknown/unowned resource. |
| `409` | `optimistic_lock_conflict`, `invalid_extraction_state`, `four_eyes_approval_required`, `duplicate_conflict`, `idempotency_conflict` | Stale/missing `version_lock` or active soft lock (`locked_by`), illegal status transition, attempted bypass of four-eyes review, duplicate model match, or in-flight idempotency key. |
| `410` | `handoff_expired`, `drop_link_expired` | Guest signed link has expired. |
| `415` | `unsupported_format` | File magic-byte MIME type is not in `ocr.security.allowed_mime_types`. |
| `422` | `validation_failed`, `warnings_unacknowledged`, `pdf_password_required`, `redaction_preview_required`, `ai_context_budget_exceeded`, `security_violation`, `webhook_ssrf_blocked` | Field validation errors, unacknowledged soft warnings, encrypted PDF requiring password, external vision image missing flattened redaction preview, token budget exceeded, or security limit violation. |
| `428` | `ai_consent_required` | External AI provider requires explicit user consent. Includes `required_provider` and `consent_policy_hash`. |
| `429` | `ai_quota_exceeded`, `handoff_quota_exceeded`, `drop_link_quota_exceeded`, rate limit throttle | Per-user daily token/request cap, link upload cap, or route rate limit exceeded. |
| `500` | `redaction_verification_failed` | `PdfRedactor` detected surviving glyphs/annotations and withheld output. |
| `503` | `binary_not_found`, `audit_log_unavailable`, circuit breaker open | Missing OCR binary, DB outage, or tripped remote/AI circuit breaker. |

## AI SSE streaming protocol

`POST /ocr/scans/{scan}/ai/assist` with `stream: true` validates consent (`428`), permissions (`403`), context budget (`422`), quotas (`429`), and circuit breaker (`503`) *before* emitting `HTTP 200 text/event-stream`. Once streaming starts, events follow standard SSE framing:

- `event: meta` — `{ provider, locality, model, pseudonymized_count, stripped_sensitive_fields, estimated_input_tokens }`
- `event: delta` — `{ text }` (restored in-flight when `pseudonymize_pii: true`)
- `event: grounding` — `{ fields: { [fieldKey]: { grounded, matched_word_confidence, badge } } }`
- `event: done` — `{ content, structured_data, input_tokens, output_tokens, finish_reason, audit_log_id, diff_hunks }`
- `event: error` — `{ code, message }`
