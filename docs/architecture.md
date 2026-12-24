# Architecture

Anagnosis is structured around stateless, Laravel Octane-safe managers, immutable data transfer objects, and opt-in persistence stores.

## Core managers and Octane safety

| Component | Binding / Facade | Purpose |
| :--- | :--- | :--- |
| `OcrManager` | `'ocr'` / `Ocr` | Resolves OCR drivers and returns a fresh, immutable `PendingScan` per `driver()` call. |
| `PendingScan` | Returned by `Ocr::driver()` | Immutable builder for profile, languages, DPI, pages, region, PDF password, template, target, and cache toggle. Redacts `$pdfPassword` in `__debugInfo()`. |
| `OcrAiManager` | `'ocr.ai'` / `OcrAi` | Manages opt-in AI providers, consent validation, fallback locality checks, sensitive payload stripping, circuit breakers, and audit logging. |
| `WorkspaceStore` | `CacheWorkspaceStore` or `DatabaseWorkspaceStore` | Holds scan metadata, results, page previews, and redaction zones (`ocr.workspace.store`: `cache` or `database`). |
| `TemplateStore` | `DatabaseTemplateStore` or `JsonFileTemplateStore` | Stores template definitions (`ocr.templates.store`: `database` or `json_files`). |

`OcrServiceProvider` listens to `Laravel\Octane\Events\RequestTerminated` and `Laravel\Octane\Events\TaskTerminated` (when Octane is installed) and flushes `OcrManager`, `OcrAiManager`, `BinaryLocator`, and `DatabaseWorkspaceStore` between requests.

## Processing pipeline

```text
Input (UploadedFile / path / OcrDocumentInput)
  -> FileSecurityValidator (size, magic-byte MIME, megapixels, PDF page cap, optional AntivirusScanner)
  -> PreProcessPipeline (OcrProfile preset + custom config('ocr.pipeline.pre_processors'))
  -> OcrDriver (tesseract | pdf_native | apple_vision | browser_wasm | remote_http | fixture)
  -> PostProcessPipeline (layout analyzers, dictionaries, custom post_processors)
  -> QualityAdvisor (DPI, skew, contrast, lighting, blur, ink coverage, actionable tips)
  -> OcrResult (pages, blocks, lines, words, barcodes, figures, quality_report, trace, warnings)
  -> Optional: TemplateMatcher + TemplateExtractor -> OcrTarget validation & commit -> ExporterRegistry
```

## OCR drivers

All six built-in drivers implement `Phoenixpev\Anagnosis\Contracts\OcrDriver`. Register custom drivers via `Ocr::extend('custom', fn ($app, array $config) => ...)` or scaffold one with `php artisan make:ocr-driver`.

| Driver | Locality | Consent default | Summary |
| :--- | :--- | :--- | :--- |
| `tesseract` | `local_server` | `false` | Runs `tesseract` via Symfony Process argument arrays with `OMP_THREAD_LIMIT`, timeout, optional `user_words_path`/`user_patterns_path`, page-level caching, and low-confidence auto-retry (`auto_retry_threshold = 0.55`). |
| `pdf_native` | `local_server` | `false` | Extracts native PDF text via Poppler (`pdftotext`/`pdftoppm`/`pdfdetach`) or pure-PHP inspection, extracts embedded Factur-X/ZUGFeRD XML and AcroForm fields, and falls back to `ocr.drivers.pdf_native.fallback_driver` (`tesseract`) according to `text_layer_mode` (`skip`, `redo`, `force`). |
| `apple_vision` | `local_server` | `false` | macOS (`Darwin`) only bridge calling the configured CLI binary (`OCR_APPLE_VISION_BINARY`) via argument arrays. Reports unavailable cleanly on Linux and Windows without spawning a process. |
| `browser_wasm` | `browser` | `false` | Accepts pre-extracted `browser_result` JSON payloads produced on-device by `tesseract.js` + `pdfjs-dist` in a Web Worker. Never runs server-side OCR. |
| `remote_http` | `self_hosted` (configurable to `external`) | `false` (or `true` when `external`) | Calls a configured HTTP OCR service in `sync` or `async_poll` mode with SSRF-safe poll URL checks, redacted logs, and circuit breaker (`failure_threshold = 5`, `cooldown_seconds = 60`). |
| `fixture` | `local_server` | `false` | Deterministic JSON fixture driver matching by `fixtureKey`, slugified filename, file SHA-256, or `_default` (unless `strict_match: true`). Zero binary dependencies. |

## Preprocessing profiles (`OcrProfile`)

`ProfileRegistry` registers all seven presets (`Phoenixpev\Anagnosis\Enums\OcrProfile`):

| Profile | Target DPI | PSM | OEM | Stages |
| :--- | :--- | :--- | :--- | :--- |
| `fast_draft` | 200 | 3 | 3 | `megapixel_limit`, `exif_orient` |
| `balanced` (default) | 300 | 3 | 3 | `megapixel_limit`, `exif_orient`, `dpi_normalize`, `grayscale`, `contrast`, `deskew` |
| `mobile_photo` | 300 | 3 | 3 | `megapixel_limit`, `exif_orient`, `perspective_dewarp`, `deskew`, `grayscale`, `contrast`, `dpi_normalize` |
| `thermal_receipt` | 350 | 6 | 3 | `megapixel_limit`, `exif_orient`, `dpi_normalize`, `grayscale`, `contrast`, `deskew` |
| `book_page` | 300 | 3 | 3 | `megapixel_limit`, `exif_orient`, `perspective_dewarp`, `deskew`, `grayscale`, `contrast`, `dpi_normalize` |
| `screenshot` | 300 | 6 | 3 | `megapixel_limit`, `grayscale`, `contrast` |
| `archival_high_accuracy` | 400 | 3 | 1 | `megapixel_limit`, `exif_orient`, `perspective_dewarp`, `deskew`, `dpi_normalize`, `grayscale`, `contrast` |

Override defaults globally with `OCR_PROFILE`, per scan with `PendingScan::usingProfile()`, or register custom profile settings through `Ocr::profiles()->register(...)`.

## Layout and specialized analyzers

Registered as singletons in `OcrServiceProvider`:

- **Layout:** `HeaderFooterMask`, `XyCutColumnSegmenter`, `TableInferencer`, `SidebarFootnoteSplitter`, `VerticalBlockRecovery`, `FigureCropper`, and `MarkdownFormatter`.
- **Specialized:** `BarcodeDecoder` (uses optional `zbarimg` via `ZBARIMG_BINARY`), `StrikethroughDetector`, `ColorBadgeDetector`, `OcrAMrzParser`, `MicrLineParser`, `SevenSegmentDetector`, `MonospaceDetector`, and `FormulaLatexHandoff`.
- **PDF utilities:** `PurePhpPdfInspector`, `PurePhpSearchablePdfBuilder`, `MetadataStripper`, `PdfUtility`, and `PdfRedactor`.

## Export formats (`ExportFormat`)

`ExporterRegistry` registers all 14 built-in formats (`Phoenixpev\Anagnosis\Enums\ExportFormat`). Custom exporters implement `Phoenixpev\Anagnosis\Contracts\OcrExporter` and register via `ExporterRegistry::register()`.

| Format | MIME Type | Introduced | Description |
| :--- | :--- | :--- | :--- |
| `txt` | `text/plain; charset=UTF-8` | v1.0 | Plain extracted text |
| `md` | `text/markdown; charset=UTF-8` | v1.0 | Layout-aware Markdown via `MarkdownFormatter` |
| `json` | `application/json; charset=UTF-8` | v1.0 | Full `OcrResult` JSON payload |
| `csv` | `text/csv; charset=UTF-8` | v1.0 | Tabular extracted fields / inferred tables (CSV) |
| `tsv` | `text/tab-separated-values; charset=UTF-8` | v1.0 | Tab-separated values |
| `pdf` | `application/pdf` | v1.0 | Pure-PHP searchable PDF 1.4 (`PurePhpSearchablePdfBuilder`) |
| `xlsx` | `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet` | v2.0 | OpenXML workbook (requires `ext-zip`) |
| `pdfa` | `application/pdf` | v2.0 | PDF/A archival document export |
| `hocr` | `text/vnd.hocr+html; charset=UTF-8` | v2.0 | Standard hOCR HTML with word bounding boxes |
| `alto` | `application/xml; charset=UTF-8` | v2.0 | Library of Congress ALTO XML |
| `page_xml` | `application/xml; charset=UTF-8` | v2.0 | PRImA PAGE XML |
| `vcf` | `text/vcard; charset=UTF-8` | v2.0 | vCard contact export |
| `ics` | `text/calendar; charset=UTF-8` | v2.0 | iCalendar event export |
| `audit_pdf` | `application/pdf` | v2.0 | Audit summary PDF including payload SHA-256 hash via `ChainOfCustodyHasher` |

## Opt-in AI providers and data locality

Every driver and AI provider declares a `DataLocality` trust rank (`Phoenixpev\Anagnosis\Enums\DataLocality`):

| Locality | Trust Rank | Default `requires_consent` |
| :--- | :--- | :--- |
| `browser` | `0` | `false` |
| `local_server` | `1` | `false` |
| `self_hosted` | `2` | `false` |
| `external` | `3` | `true` |

`OcrAiManager` starts disabled (`ocr.ai.default = null`). Eight built-in provider entries live in `config/ocr.php`:

| Config key / driver | Default locality | Vision | Structured output | Notes |
| :--- | :--- | :--- | :--- | :--- |
| `openai` | `external` | Yes | Yes | Uses `OPENAI_API_KEY`, default model `gpt-4.1-mini` |
| `anthropic` | `external` | Yes | Yes | Uses `ANTHROPIC_API_KEY`, default model `claude-sonnet-4-6` |
| `gemini` | `external` | Yes | Yes | Uses `GEMINI_API_KEY`, default model `gemini-2.5-flash` |
| `openai_compatible` | `external` (configurable) | Configurable | Configurable | Custom OpenAI-compatible gateway (`OCR_OPENAI_COMPATIBLE_BASE_URL`) |
| `ollama` | `self_hosted` | Yes | No | Local/VPC Ollama (`OLLAMA_URL`, default `http://127.0.0.1:11434`) |
| `browser` | `browser` | No | No | Client-side on-device browser prompt API metadata (`BrowserPromptApiProvider`) |
| `laravel_ai_bridge` | `external` (configurable) | Configurable | Yes | Application-supplied `resolver` (`callable(AiRequest): AiResponse`) and optional `stream_resolver`, with zero third-party SDK dependencies |
| `fake` | `external` | Yes | Yes | Local mock external provider for testing consent flows without network calls |

`AiActionRegistry` registers four built-in actions (`clean_typos`, `summarize`, `translate`, `extract_structured`), all defaulting to `ContextScope::TextOnly`. Register custom providers with `OcrAi::extend(...)` (or `php artisan make:ocr-ai-provider`) and custom actions with `OcrAi::actions()->register(...)`.

## Optional ecosystem bridges

Located under `Phoenixpev\Anagnosis\Bridges` with zero hard package dependencies:

- `PennantFeatures` (`laravel/pennant`): delegates `anagnosis.*` feature checks (`templates`, `template_inheritance`, `template_drift_detection`, `impact_simulator`, `ai_assist`, `webhooks`, `api_routes`, `broadcasting`, `container_uploads`, `browser_wasm`) to `Laravel\Pennant\Feature` when installed and defined, otherwise falls back deterministically to `config('ocr.*')`.
- `SpatieHealthCheck` (`spatie/laravel-health`): checks binaries via `BinaryLocator`, scratch disk writability, and queue driver (`sync` triggers a warning), returning a diagnostic array via `run()` or a Spatie `Result` via `toSpatieResult()`.
- `SpatieMediaBridge` (`spatie/laravel-medialibrary`): copies a Spatie `Media` record into an isolated UUID scratch path and hands an `OcrDocumentInput` to your callback via `withOcrInput()`, guaranteeing scratch cleanup on exit.

## Standalone programmatic APIs

Three v2.0 utilities are registered as container singletons in `OcrServiceProvider` for programmatic use rather than being invoked automatically during HTTP scan creation or target commits:

- **`ContainerExtractor` (`Phoenixpev\Anagnosis\Storage\ContainerExtractor`):** safe `.zip`, `.eml`, and `.docx` extraction. `CreateScanAction` does not auto-extract archives; call `ContainerExtractor::withExtracted()` before passing extracted member files into `Ocr::scan()` or `CreateScanAction`. Check `config('ocr.security.allow_container_uploads')` (or `PennantFeatures::enabled(PennantFeatures::CONTAINER_UPLOADS)`) before enabling container ingestion in your app.
- **`QaSampler` (`Phoenixpev\Anagnosis\Targets\QaSampler`):** reads `ocr.targets.qa_sampling_rate` (`0.0–1.0`) and supports deterministic seed hashing or CSPRNG sampling via `shouldSample()` / `resolveExtractionStatus()`. `TargetPersister` does not invoke `QaSampler` automatically; wire it inside `OcrTarget::requiresApproval(fn (array $data, ?Authenticatable $user) => app(QaSampler::class)->shouldSample())` or your review routing logic.
- **`ChainOfCustodyHasher` (`Phoenixpev\Anagnosis\Targets\ChainOfCustodyHasher`):** provides `hash()`, `verify()`, and `hashPayload()` to link `file_hash`, `scan_id`, `template_version`, `driver`, `extracted_payload_hash`, `previous_hash`, and `committed_at`. `AuditPdfExporter` uses `hashPayload()` directly, while `TargetPersister` computes its own per-commit SHA-256 provenance digest (`target_key`, `source_scan_ids`, `actor_id`, `fields`). Use `ChainOfCustodyHasher` programmatically when maintaining multi-step linked custody chains on `OcrDocument::$chain_of_custody_hash`.
