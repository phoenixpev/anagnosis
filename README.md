# Anagnosis (`phoenixpev/anagnosis`)

Domain-agnostic OCR, document templating, Eloquent model mapping, validation, and opt-in AI toolkit for Laravel, Vue 3, Inertia v2, and Tailwind CSS v4.

Anagnosis processes images and PDFs locally by default with zero silent outbound network calls. You can adopt it without any database migrations (Tier 1) and add templates, document tracking, batch queues, dual-control review, and append-only audit logs only when your application needs them.

## Requirements

| Layer | Package / Runtime | Version |
| :--- | :--- | :--- |
| PHP | `php` (`ext-fileinfo` required) | `^8.3` |
| Laravel | `illuminate/*` | `^12.0 \|\| ^13.0` |
| Frontend package | `@phoenixpev/anagnosis` | Node `>=22.13.0` |
| Vue | `vue` | `^3.5` |
| Inertia (optional peer) | `@inertiajs/vue3` | `^2.3` |
| Styling (optional peer) | `tailwindcss` | `^4.2.2` |
| Build & Types | `vite`, `typescript` | Vite `^8.0`, TypeScript `~6.0.2` |

Optional PHP extensions (`ext-gd`, `ext-imagick`, `ext-exif`, `ext-intl`, `ext-zip`, `ext-pcntl`) and system binaries (`tesseract`, `pdftotext`, `pdftoppm`, `pdfdetach`, `gs`, `zbarimg`) unlock local raster preprocessing, PDF rendering, container extraction, OpenXML `.xlsx` export, and barcode decoding. The `fixture` and `browser_wasm` drivers work without server-side OCR binaries.

## What is included

- **6 OCR drivers:** `tesseract`, `pdf_native`, `apple_vision` (macOS), `browser_wasm` (on-device `tesseract.js` + `pdfjs-dist`), `remote_http`, and `fixture`.
- **7 preprocessing profiles:** `fast_draft`, `balanced`, `mobile_photo`, `thermal_receipt`, `book_page`, `screenshot`, and `archival_high_accuracy`.
- **14 export formats:** `txt`, `md`, `json`, `csv`, `tsv`, `pdf`, `xlsx`, `vcf`, `ics`, `pdfa`, `hocr`, `alto`, `page_xml`, and `audit_pdf`.
- **4 opt-in adoption tiers:** start stateless with cache storage and zero tables, or publish up to 10 optional tables across three migration tags (`ocr-migrations-templates`, `ocr-migrations-documents`, `ocr-migrations-audit`).
- **Template engine:** 4-signal scoring, negative anchors, shift alignment, 11 zone types, 11 transforms, inheritance, variants, drift analysis, impact simulation, pattern learning with PII anchor guards, and portable Template Packs.
- **Declarative Eloquent model mapping:** allowlisted `OcrTarget` schemas, 12 built-in field types, relation resolvers (`belongsTo`, `hasOne`, `hasMany`, `belongsToMany`), PHP 8 attributes (`#[OcrTargetAttribute]`, `#[OcrFieldAttribute]`), checksum & confidence rules, transactional commits, duplicate checks, single-use undo tokens, and four-eyes dual control.
- **Privacy-first opt-in AI:** disabled by default (`ocr.ai.default === null`), `HTTP 428` SHA-256 consent verification, locality fallback wall, pre-egress stripping of `->sensitive()` / `->pii()` fields and redaction zones, reversible PII pseudonymization, and native `fetch()` SSE streaming across 8 provider drivers.
- **74 web routes + 74 Sanctum API routes:** 1:1 HTTP parity with `VerifyScanOwnership`, `EnsureAiProviderActive`, and signed guest `handoff` / `drop` upload endpoints.
- **Vue 3 & Tailwind v4 frontend (`@phoenixpev/anagnosis`):** 16 styled SFCs backed by semantic `--ocr-*` light/dark tokens, 8 headless composables, Inertia v2 native Precognition headers, and zero-server-image browser WASM mode.
- **17 Artisan CLI commands & 5 queue jobs:** scanning, folder watching, batch ingestion, SHA-256-verified language pack installation, pruning, benchmarking, date trigger checks, and SSRF-hardened signed webhooks.

## Installation

Install the PHP package and optional frontend package:

```bash
composer require phoenixpev/anagnosis
pnpm add @phoenixpev/anagnosis
```

Publish the configuration (no database migrations required for Tier 1) and verify your environment:

```bash
php artisan ocr:install
php artisan ocr:doctor
```

Run your first stateless OCR scan in PHP:

```php
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Facades\Ocr;

$result = Ocr::driver('tesseract')
    ->usingProfile(OcrProfile::Balanced)
    ->languages(['eng'])
    ->scan(storage_path('app/document.pdf'));

$text = $result->text;
$confidence = $result->averageConfidence;
```

For local development or CI without installing Tesseract, switch to the deterministic `fixture` driver (`OCR_DRIVER=fixture`) or run `browser_wasm` directly in the user's browser.

See [docs/quickstart.md](docs/quickstart.md) for full PHP, Vue 3, and testing walkthroughs.

## Documentation

| Guide | Covers |
| :--- | :--- |
| [Quickstart](docs/quickstart.md) | Zero-DB first scan, CLI verification, Vue 3 integration, AI opt-in, and test fakes |
| [Architecture](docs/architecture.md) | Drivers, profiles, pipeline stages, 14 export formats, AI providers, and bridges |
| [Adoption Tiers](docs/adoption-tiers.md) | Tier 1 through Tier 4 progression, 10 opt-in tables, morph keys, and state export |
| [Security & Privacy](docs/security-and-privacy.md) | Zero silent egress, `HTTP 428` consent, PDF redaction, encryption, SSRF, and four-eyes |
| [Templates](docs/templates.md) | Matching, zones, transforms, inheritance, drift detection, simulation, and packs |
| [Model Mapping](docs/model-mapping.md) | `OcrTarget`, field types, relations, validation, commits, undo, and custody helpers |
| [Frontend (Vue 3)](docs/frontend-vue.md) | 16 Vue SFCs, 8 composables, Tailwind v4 tokens, WASM workers, and SSE streaming |
| [CLI & Queues](docs/cli-and-queues.md) | All 17 Artisan commands, 5 queue jobs, Horizon tags, events, and notifications |
| [API Reference](docs/api-reference.md) | All 74 web + 74 Sanctum API routes, error codes, SSE framing, and Precognition |
| [Upgrading](docs/upgrading.md) | Migration notes for `v1.0` -> `v1.1` -> `v2.0` |

## Interactive sandbox

An isolated Laravel + Inertia v2 + Vue 3 demo application lives in `demo/`. Bootstrap it from the repository root with:

```bash
composer demo:setup
```

## Project policies

- [Changelog](CHANGELOG.md)
- [Contributing](CONTRIBUTING.md)
- [Security Policy](SECURITY.md)
- [License](LICENSE) (MIT)
