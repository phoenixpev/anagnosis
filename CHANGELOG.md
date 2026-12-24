# Changelog

All notable changes to `phoenixpev/anagnosis` and `@phoenixpev/anagnosis` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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
