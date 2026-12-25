# Changelog

All notable changes to `phoenixpev/anagnosis` and `@phoenixpev/anagnosis` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.1.0] - 2026-12-25

### Added

- **Automatic Coons-patch sheet flattening:** added `AutoFlattenStage` (`src/Pipeline/PreProcessors/AutoFlattenStage.php`) wired into `OcrProfile::MobilePhoto`, `OcrProfile::BookPage`, and `OcrProfile::ArchivalHighAccuracy` in `ProfileRegistry`, alongside client-side `detectDocumentSheet` and `autoFlattenDocument` in `resources/js/utils/dewarp.ts`.
- **Pure-TypeScript client-side dewarp utilities (`resources/js/utils/dewarp.ts`, exported via `resources/js/index.ts`):** `autoDewarpBookPage`, `autoFlattenDocument`, `detectDocumentSheet`, `warpImagePerspective`, `dewarpImageFromUrl`, `estimateBookCurvatureField`, and `isIdentityQuad`.
- **Review-time dewarp & post-dewarp mapping controls:**
  - `OcrResultSplitView.vue`: added **Auto-flatten**, **4-corner perspective** handles, **Reset corners**, **Apply perspective**, **Revert original**, and `viewer.dewarp_*` i18n keys (`resources/js/utils/i18n.ts`).
  - `OcrPreprocessCanvas.vue`: added **Auto-flatten** with local canvas fallback when server previews are unavailable.
  - `OcrModelMapper.vue`: exposed `selectFirstField()` and `applyValuesFromScan()` for programmatic post-dewarp mapping and field selection.
- **Client-side PDF previews & `browser_wasm` preview hydration:** added `renderPdfToPreviewUrls` and `revokePreviewUrls` (`resources/js/utils/pdfPreview.ts`, exported via `resources/js/index.ts`), kept `pdf.worker.min.mjs` external in `vite.config.ts`, and hydrated local `browser_wasm` preview URLs in `useOcr.ts`.
- **Public documentation suite:** added `README.md`, `CONTRIBUTING.md`, `SECURITY.md`, and `docs/*` guides (`adoption-tiers.md`, `api-reference.md`, `architecture.md`, `cli-and-queues.md`, `frontend-vue.md`, `model-mapping.md`, `quickstart.md`, `security-and-privacy.md`, `templates.md`, `upgrading.md`).
- **Demo workflows & warped samples:**
  - Added `/simple` 3-step pre-filled OCR workflow (`DemoSimpleController`, `SimpleDemo.vue`).
  - Added automatic post-dewarp in-browser OCR with full pre-dewarp revert across `/simple`, `/quick-scan`, and `/importer`.
  - Expanded demo samples to 13 total by adding MIT warped book samples (`11-warped-book-page.jpg`, `12-severely-warped-book.jpg`, `ATTRIBUTION.md`) and synthetic `13-extreme-warped-receipt.jpg`.

### Changed

- **Upgraded `BookSpineCurvatureStage` and wired into `OcrProfile::BookPage`:** replaced baseline estimation with 2-pass integral-image adaptive-ink multi-band overlapping-strip Pearson cross-correlation using sub-pixel parabolic interpolation and weighted quadratic fit, applied in a single full-resolution vertical bilinear warp pass, and wired `book_spine_curvature` into `OcrProfile::BookPage` in `ProfileRegistry`.
- **Improved `SimpleDemo.vue` post-dewarp OCR mapping:** switched dewarped exports to lossless PNG with an OCR-only upscale and contrast pass, selected `balanced` (`PSM.AUTO`) for non-book documents, added Y-band visual row merging for split table columns, and strengthened reference, tax, total, and line-item parsing.
- **Demo fixture & template coordinate alignment:** regenerated demo OCR fixtures and template bounding boxes (`acme-invoice.json`, `utility-bill.json`) to match rendered GD/PDF coordinates, and aligned tilted-invoice shift assertions in `DemoV11WorkflowsTest` and `DemoWorkspacesV10Test`.

### Fixed

- **PHP `128M` OOM on `POST /ocr/scans/{scan}/preprocess-preview`:** clamped `DpiNormalizeStage` upscale budget to PHP `memory_limit`, capped preview `max_megapixels` at `4` in `PreprocessPreviewAction`, and freed raw image byte buffers early in `DeskewStage` and `PreprocessPreviewAction`.
- **Overlay aspect-ratio locking & draw-to-OCR UX:** locked preview overlay containers to `naturalWidth`/`naturalHeight` with `object-fit: fill` and improved draw-to-OCR interaction in `OcrResultSplitView.vue` and `OcrTemplateBuilder.vue`; cleared stale drawn region boxes when `currentPreviewUrl` changes.
- **Dewarped region re-OCR & preview race conditions:** ensured region re-OCR on dewarped pages across `/simple`, `/quick-scan`, and `/importer` reads strictly from the dewarped image; eliminated the concurrent `<img>` vs `fetch()` single-GET race on `variant=preprocessed` signed preview URLs; fixed `Importer.vue` watcher aborting post-dewarp OCR during same-scan preview updates.

## [2.0.0]

### Added

- **8 new export formats** (14 total registered in `ExporterRegistry`): OpenXML spreadsheets (`xlsx`), contacts (`vcf`), calendar events (`ics`), PDF/A archival output (`pdfa`), `hocr`, `alto`, `page_xml`, and tamper-evident `audit_pdf`.
- **New OCR drivers:** `apple_vision` (macOS CLI bridge via Symfony Process argument arrays) and `remote_http` (`sync` and `async_poll` with SSRF-safe poll URL checks and circuit breaker).
- **Specialized & layout analyzers:** `BarcodeDecoder` (`zbarimg`), `ColorBadgeDetector`, `FormulaLatexHandoff`, `MicrLineParser`, `MonospaceDetector`, `OcrAMrzParser`, `SevenSegmentDetector`, `StrikethroughDetector`, `FigureCropper`, `SidebarFootnoteSplitter`, and `VerticalBlockRecovery`.
- **True burned-in PDF redaction (`PdfRedactor`):** removes overlapping text operators (`Tj`/`TJ`/`'`/`"`), Form XObject text, intersecting annotations, and `/Info` + XMP metadata, then verifies zero surviving glyphs with pure-PHP stream inspection, `PurePhpPdfInspector`, and Poppler `pdftotext -bbox-layout`.
- **Envelope encryption at rest (`EncryptedDiskWrapper`):** AES-256-GCM encryption for Flysystem disks using per-file 256-bit DEKs, HKDF-SHA256 or Laravel `Encrypter` KEK wrapping, and storage-path AAD binding.
- **Safe container extraction (`ContainerExtractor`):** standalone programmatic extractor for `.zip`, `.eml`, and `.docx` archives enforcing file-count, nesting-depth, streaming uncompressed byte-count, compression-ratio (100x), symlink, path-traversal, and magic-byte MIME guards.
- **Governance, workflows & ingestion:**
  - Four-eyes dual-control approval workflow (`FourEyesApprovalService`, `FourEyesAction`, `POST /extractions/{extraction}/request-approval`, `.../four-eyes/approve`, `.../four-eyes/reject`).
  - Dossiers (`ocr_dossiers`, `DossierController`), guest signed desktop-to-mobile QR handoffs (`HandoffController`), and guest signed upload drop links (`ocr_drop_links`, `DropLinkController`).
  - Scheduled date triggers (`ocr_date_triggers`, `CheckDateTriggersAction`, `ocr:triggers:check`, `OcrDateTriggerFired`, `OcrDateTriggerDueNotification`).
  - Side-by-side multi-provider AI comparison (`MultiProviderComparator`, `CompareAiProvidersAction`, `POST /scans/{scan}/ai/compare`) and on-device `BrowserPromptApiProvider`.
  - Standalone programmatic `ChainOfCustodyHasher` and `QaSampler` services registered in `OcrServiceProvider`.
  - Outbound signed webhooks (`DispatchOcrWebhook`, `WebhookSigner`) with `CURLOPT_RESOLVE` DNS pinning, private/reserved/NAT64 IP blocking, redirect rejection, 4 KB response cap, and `X-Anagnosis-Signature` HMAC-SHA256 replay window.
- **New Artisan commands & queue jobs:** `ocr:watch`, `ocr:ingest`, `ocr:benchmark`, `ocr:state:export`, `ocr:state:import`, `ocr:triggers:check`, `ProcessWatchedFolderFile`, and `DispatchOcrWebhook`.
- **Optional ecosystem bridges (zero hard dependencies):** `PennantFeatures` (`laravel/pennant`), `SpatieHealthCheck` (`spatie/laravel-health`), and `SpatieMediaBridge` (`spatie/laravel-medialibrary`).
- **PHP 8 model attributes & scaffolding:** `#[OcrTargetAttribute]`, `#[OcrFieldAttribute]`, `ModelTargetScaffolder::fromModel()`, `TemplateUpcasterPipeline`, `SchemaDriftDetector`, `OutlierDetector`, `FieldSplitCombine`, and enrichment resolvers (`ChecksumEnrichmentResolver`, `EanEnrichmentResolver`, `IsbnEnrichmentResolver`, `PostcodeEnrichmentResolver`).
- **Vue 3 & Tailwind v4 v2.0 additions:** `<OcrMobileCameraCapture/>`, `<OcrPipelineInspector/>` (strict `debugEnabled` gate), `useOcrVoiceProofread`, `browserPromptAi`, `cameraQuality`, and `pwaOfflineQueue` (total 16 SFCs and 8 composables).
- **1:1 Web & Sanctum API parity:** 74 web routes (`ocr.*`) and 74 Sanctum API routes (`api.ocr.*`), including figure streaming, PDF text-layer patching, duplex batch collation, dossiers, four-eyes, handoff, and drop links.

### Changed

- **Fail-closed review gate:** `reviewOcrExtractions` now defaults to denying access outside `local`/`testing` (and in `multi_tenant` mode), matching `viewOcrAuditLogs`. Define an explicit `Gate::define('reviewOcrExtractions', ...)` in production. See [docs/upgrading.md](docs/upgrading.md).
- **Strict optimistic locking on four-eyes actions:** `POST /extractions/{extraction}/four-eyes/approve` and `.../reject` require `version_lock` (`>= 1`) and return `HTTP 409 optimistic_lock_conflict` when missing or stale.
- **Protected extraction state transitions:** `ExtractionCrudActions` blocks direct edits or approval bypasses on `pending_approval` extractions (`HTTP 409 four_eyes_approval_required`) and blocks direct edits on `committed` extractions (`HTTP 409 invalid_extraction_state`).
- **Hardened AI comparison request:** `CompareAiProvidersRequest` no longer accepts caller-supplied `document_text` or `system_prompt` over HTTP; text is resolved from the owned scan and system prompts from registered actions.
- **Notification channel inheritance:** `ocr.notifications.date_trigger_channels` defaults to `null` and inherits `ocr.notifications.channels` alongside `template_drift_channels`, `batch_completed_channels`, and `review_required_channels`.

## [1.1.0]

### Added

- **Chunked & resumable uploads:** `ChunkedUploadManager`, `ChunkedUploadController` (`POST /scans/chunks`, `POST /scans/chunks/{uploadId}`, `.../complete`, `DELETE`), and client `chunkUploader` with retries.
- **Batch inbox & review workflow:** `ocr_batches`, `ocr_extractions`, `BatchController`, `ExtractionController`, optimistic locking (`version_lock`), soft-lock reviewer heartbeats, reviewer notes, `ProcessOcrBatch`, and `GenerateSearchablePdf`.
- **Advanced template workflows:**
  - Template inheritance (`TemplateInheritanceResolver`, `parent_template_id`) and template variants (`ocr_template_variants`, `TemplateVariantController`).
  - Fallback extraction chains (`FallbackChainExtractor`), per-page splitting (`PerPageSplitter`), and filename formatting (`FilenamePatternFormatter`).
  - Drift analysis (`DriftAnalyzer`, `OcrTemplateDriftDetected`, `OcrTemplateDriftDetectedNotification`), impact simulation (`ImpactSimulator`), pattern learning with `PiiAnchorGuard` (`PatternLearner`, `TemplateLearnController`), and AI template drafting (`TemplateDrafter`, `POST /templates/draft`).
- **AI enhancements:**
  - `OcrSavedPrompt` (`ocr_saved_prompts`, `SavedPromptController`), `DiffHunkBuilder`, `HallucinationGrounder`, `ContextBudgetGuard`, `AiQuotaGuard`, `StructuredOutputNegotiator`, and reversible `PiiPseudonymizer`.
  - External vision image redaction gate (`HTTP 422 redaction_preview_required`) ensuring unredacted images cannot reach external AI providers when redaction zones exist.
  - `GdprManager` & `GdprController` (`GET /gdpr/export`, `POST /gdpr/erase`).
- **CLI & tooling:** `ocr:scan`, `ocr:lang:install` (mandatory SHA-256 verification), `make:ocr-target`, `make:ocr-driver`, `make:ocr-ai-provider`, and `make:ocr-field-type`.
- **Vue 3 v1.1 components & composables:** `<OcrBatchInbox/>`, `<OcrPageTriageBar/>`, `<OcrCommandPalette/>`, `useOcrBatchInbox`, and `indexedDbDrafts`.

## [1.0.0]

### Added

- **Core OCR engine:** stateless, Octane-safe `OcrManager` + immutable `PendingScan`, `TesseractDriver`, `PdfNativeDriver` (`skip`/`redo`/`force`, Factur-X/ZUGFeRD XML and AcroForm extraction), `BrowserWasmDriver`, and deterministic `FixtureDriver`.
- **Preprocessing & layout pipeline:** 7 `OcrProfile` presets (`ProfileRegistry`), pure-PHP/GD/Imagick preprocessing stages (`ExifOrientStage`, `MegapixelLimitStage`, `PerspectiveDewarpStage`, `DeskewStage`, `GrayscaleStage`, `ContrastStage`, `DpiNormalizeStage`), `QualityAdvisor`, `HeaderFooterMask`, `XyCutColumnSegmenter`, `TableInferencer`, and `MarkdownFormatter`.
- **6 initial export formats:** `txt`, `md`, `json`, `csv`, `tsv`, and searchable `pdf` (`PurePhpSearchablePdfBuilder`).
- **Template system:** `TemplateMatcher` (4-signal scoring, negative anchors, `ShiftAligner`, `VisualHasher`), `TemplateExtractor`, 11 `TransformPipeline` transforms, `DatabaseTemplateStore`, `JsonFileTemplateStore`, and `TemplatePackValidator`.
- **Declarative model mapping:** `OcrTarget`, `OcrField`, `OcrRelation`, 12 built-in `OcrFieldType` implementations, `TargetValidator` (`OcrMinConfidence`, `OcrValidChecksum`, `LocaleNumberParser`, `SynonymMapper`, `UnitConverter`), `TargetPersister` (transactional commits, duplicate checks, idempotency keys, provenance column, single-use undo tokens), and `HasOcrDocuments` trait.
- **Privacy-first opt-in AI:** `OcrAiManager` (disabled by default via `ocr.ai.default = null`), providers (`openai`, `anthropic`, `gemini`, `openai_compatible`, `ollama`, `laravel_ai_bridge`, `fake`), 4 built-in actions (`clean_typos`, `summarize`, `translate`, `extract_structured`), `AiConsentValidator` (`HTTP 428`), `PrivacyBoundaryEscalationException` (`HTTP 403`), `SensitivePayloadStripper`, and append-only `AuditLogger` (`ocr_audit_logs`).
- **4 opt-in adoption tiers:** cache-backed stateless Tier 1 through Tier 4 audit logs with configurable `ocr.database.connection` and `ocr.database.morph_key_type`.
- **Initial Artisan CLI & queues:** `ocr:install`, `ocr:doctor`, `ocr:prune`, `ocr:templates:export`, `ocr:templates:import`, and `ProcessOcrDocument`.
- **Frontend package (`@phoenixpev/anagnosis`):** core Vue 3 SFCs (`OcrDropzone`, `OcrQuickFillButton`, `OcrPreprocessCanvas`, `OcrResultSplitView`, `OcrSourceViewer`, `OcrTemplateBuilder`, `OcrTemplateMatchBanner`, `OcrModelMapper`, `OcrPrivacyBadge`, `OcrAiAssistPanel`, `OcrAiConsentModal`), headless composables (`useOcr`, `useOcrAi`, `useOcrMapper`, `useOcrCanvas`, `useOcrRedaction`, `useOcrTemplateBuilder`), Web Workers (`tesseract.worker.ts`, `canvas.worker.ts`), and Tailwind CSS v4 semantic `--ocr-*` tokens.
- **Testing toolkit:** `OcrFake`, `OcrAiFake`, and `OcrTestDocument`.
