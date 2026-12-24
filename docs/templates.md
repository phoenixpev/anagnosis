# Templates

Templates turn recurring document layouts into deterministic field extraction pipelines without calling an AI model.

## Anatomy of a template

A template (`OcrTemplateData`) contains metadata (`slug`, `name`, `parent_template_id`, `target_key`, `ocr_profile`, `mode`, `schema_version`, `version`, `filename_pattern`, `auto_tags`, `auto_approve_config`) and a `definition` (`OcrTemplateDefinition`) holding normalized `[0.0, 1.0]` zones, optional `margin_mask`, `page_aspect_ratio`, `expected_page_count`, and `visual_hashes`.

### Template modes (`TemplateMode`)

- `standard`: matches the document as a whole and extracts fields across target pages.
- `per_page`: used with `PerPageSplitter` to classify and split multi-document PDFs page by page.
- `classification_only`: scores and tags documents (with `auto_tags` and `filename_pattern`) without extracting target fields.

### Zone types (`ZoneType`)

| Zone type | Purpose |
| :--- | :--- |
| `anchor` | Expected static text/region used to score template similarity and compute page shift (`ShiftAligner`). |
| `negative_anchor` | Disqualifying text marker; if matched above tolerance (`0.85`), the template candidate is rejected. |
| `field` | Extracts a scalar value mapped to `target_field_path`. |
| `repeating_group` | Extracts tabular rows using column definitions (`columns`, `skip_header_rows`, `stop_pattern`). |
| `redaction` | Marks sensitive regions to burn out in previews/PDFs and strip from external AI payloads. |
| `margin_mask` | Masks recurring header/footer or margin areas during matching and extraction. |
| `checkbox` | Detects checked/unchecked box states. |
| `signature` | Detects ink presence in signature regions. |
| `comb_field` | Extracts fixed-cell character grids. |
| `color_badge` | Evaluates color-coded status stamps or badges via `ColorBadgeDetector`. |
| `barcode` | Reads decoded barcodes intersecting the zone via `BarcodeDecoder`. |

### Extraction strategies (`ExtractionStrategy`)

Field zones support four strategies and ordered `fallbacks` (`FallbackChainExtractor`):

- `zone`: reads words intersecting the aligned `bbox`.
- `anchor_relative`: searches `right_of`, `below`, `left_of`, or `above` a local `anchor_text` up to `max_distance`.
- `regex`: extracts a regex `pattern` and `capture_group` from the zone or page text.
- `table`: extracts structured rows using `columns`.

Zones also support conditional execution (`when`: `equals`, `not_equals`, `contains`, `matches`, `exists`), `zonal_reocr` overrides (`psm`, `whitelist`, `blacklist`, `languages`, `profile`), and `dual_profile_check`.

## Four-signal template matching

`TemplateMatcher` scores every active template candidate using four weighted signals:

| Signal | Weight | What it measures |
| :--- | :--- | :--- |
| `text_score` | `0.45` | Weighted fuzzy similarity of `anchor` zones (default tolerance `0.80`). |
| `layout_score` | `0.25` | Relative spatial alignment of matched anchors (`ShiftAligner`). |
| `visual_score` | `0.15` | Perceptual dHash comparison (`VisualHasher`: `header_dhash`, `full_dhash`). |
| `structure_score` | `0.15` | Page aspect ratio and expected page count agreement. |

Decision thresholds are configurable in `config/ocr.php`:

- `ocr.templates.auto_apply_threshold` (`0.85`): applies the top template automatically (`decision: 'auto_applied'`).
- `ocr.templates.suggest_threshold` (`0.60`): surfaces the candidate in `<OcrTemplateMatchBanner>` for user confirmation (`decision: 'suggested'`).
- Below `0.60`: `decision: 'none'`.

When anchors match with page translation or scaling, `ShiftAligner` computes a shift vector (`dx`, `dy`, `sx`, `sy`) and aligns all extraction and redaction zones before `TemplateExtractor` runs.

## Value transforms (`TransformPipeline`)

Attach ordered `transforms` to any field zone, fallback rule, or table column:

| Transform | Options | Behavior |
| :--- | :--- | :--- |
| `trim` | `characters` (optional) | Trims whitespace or specified characters |
| `uppercase` | — | UTF-8 uppercase |
| `lowercase` | — | UTF-8 lowercase |
| `strip_whitespace` | — | Removes all whitespace characters |
| `digits_only` | — | Keeps ASCII digits `0-9` only |
| `collapse_spaces` | — | Collapses whitespace runs to single spaces and trims |
| `replace` | `search` / `from`, `replace` / `to`, `case_insensitive` | String replacement |
| `regex_extract` | `pattern`, `group`, `default` | Extracts a regex capture group |
| `strip_prefix` | `prefix` / `value` | Removes a leading prefix |
| `strip_suffix` | `suffix` / `value` | Removes a trailing suffix |
| `split_take` | `delimiter`, `index` | Splits by delimiter and takes the element at `index` |

## Inheritance, variants, drift, simulation, and learning

- **Template inheritance (`TemplateInheritanceResolver`):** set `parent_template_id` to inherit base zones and override specific zones by `id` or `key` (controlled by `ocr.features.template_inheritance`).
- **Template variants (`ocr_template_variants`):** store layout variants for a single logical template via `/ocr/templates/{template}/variants`.
- **Drift detection (`DriftAnalyzer`):** tracks per-zone manual override rates. When overrides exceed `ocr.templates.drift_override_rate_threshold` (`0.25`), Anagnosis dispatches `OcrTemplateDriftDetected` and notifies recipients resolved by `ocr.notifications.notifiable_resolver` via `OcrTemplateDriftDetectedNotification`. Inspect reports via `GET /ocr/templates/{template}/drift`.
- **Impact simulator (`ImpactSimulator`):** dry-run a proposed template edit against historical extraction snapshots via `POST /ocr/templates/{template}/simulate` to see improved, unchanged, and regressed fields before saving (`ocr.features.impact_simulator`).
- **Correction learning (`PatternLearner` + `PiiAnchorGuard`):** feed reviewer corrections to `POST /ocr/templates/{template}/learn` to propose updated zones/anchors. `PiiAnchorGuard` warns whenever a candidate anchor contains detected PII (emails, IBANs, phone numbers, cards, national IDs) so personal data does not become a layout anchor.
- **AI template drafting (`TemplateDrafter`):** when opt-in AI is enabled, `POST /ocr/templates/draft` proposes a validated `TemplatePack`-compatible draft from an existing scan.
- **Filename formatting (`FilenamePatternFormatter`):** formats standardized filenames from extracted fields using `filename_pattern`.

## Portable Template Packs and schema upcasting

Export and import templates between environments as validated JSON packs (`format: "phoenixpev.anagnosis.template_pack"`, `schema_version: 1`):

```bash
php artisan ocr:templates:export --output=storage/app/templates.json
php artisan ocr:templates:export --slug=standard-statement --output=statement.json
php artisan ocr:templates:import storage/app/templates.json --dry-run
php artisan ocr:templates:import storage/app/templates.json
```

`TemplatePackValidator` enforces strict safety caps before accepting any pack:

- Maximum regex length: `256` characters (plus ReDoS safety checks)
- Maximum templates per pack: `100`
- Maximum zones per template: `500`
- Maximum slug length: `120` (rejects prototype-pollution keys and Windows reserved filenames)

`TemplateUpcasterPipeline` migrates legacy `v0` payloads to `v1` (converting `profile` -> `ocr_profile`, split `anchors`/`fields`/`redactions` arrays -> unified `definition.zones`, `page` -> `page_target`, and `left/top/width/height` -> `x/y/w/h`). Register future custom migrations immutably with `TemplateUpcasterPipeline::withUpcaster()`.

## Storage backends and multi-tenancy

Switch between database and version-controlled JSON files in `config/ocr.php`:

```dotenv
OCR_TEMPLATE_STORE=database     # 'database' (Tier 2+) | 'json_files' (Tier 1)
OCR_TEMPLATES_PATH=resources/ocr-templates
```

For multi-tenant apps, enable `ocr.templates.multi_tenant => true` and configure `ocr.templates.owner_resolver` to return the active tenant `Model` for the authenticated user. Templates are scoped by `owner_scope_key`, `owner_type`, and `owner_id`.
