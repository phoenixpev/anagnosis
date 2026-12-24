# Contributing to Anagnosis

Thank you for helping improve `phoenixpev/anagnosis` and `@phoenixpev/anagnosis`.

## Development environment

### Required tools

- PHP `>=8.3` with `ext-fileinfo`, `ext-mbstring`, `ext-dom`, `ext-pdo_sqlite`, `ext-sqlite3`, `ext-sodium`, `ext-curl`, `ext-xml`, `ext-bcmath`, `ext-zlib`
- Composer 2
- Node.js `>=22.13.0` and `pnpm` (`12.x`)

### Recommended local extensions and binaries

For full local preprocessing, container extraction, and real-binary integration tests:

- PHP extensions: `ext-gd`, `ext-exif`, `ext-intl`, `ext-zip`, and optionally `ext-imagick`
- System binaries: `tesseract` (`tesseract-ocr` + `tesseract-ocr-eng`), Poppler (`pdftotext`, `pdftoppm`, `pdfdetach`), Ghostscript (`gs`), ImageMagick, and `zbarimg` (`zbar-tools`)

Install dependencies from the repository root:

```bash
composer install
pnpm install
```

## Running tests and quality checks

### PHP unit and feature tests (binary-less / Windows friendly)

The default Composer test script excludes the `integration` group so contributors on Windows or minimal Linux environments can run the full unit and feature suite without installing Tesseract or Poppler:

```bash
composer test
# runs: pest --exclude-group=integration
```

When running Pest directly, set deterministic defaults if your shell exports custom environment variables:

```bash
OCR_DRIVER=fixture OCR_AI_PROVIDER="" vendor/bin/pest --exclude-group=integration
```

### Real-binary integration tests (Linux / macOS / CI)

The `integration` group exercises live `tesseract`, `pdftotext`, `pdftoppm`, `gs`, `zbarimg`, `imagick`, `gd`, and `intl` behavior (matching the Ubuntu CI `php-integration` job):

```bash
composer test:integration
# runs: pest --group=integration
```

To run both suites together:

```bash
composer test:all
```

### PHP static analysis and formatting

Every pull request must pass PHPStan Level 8 and Laravel Pint without errors:

```bash
composer analyse       # phpstan analyse --memory-limit=1G
composer format:test   # pint --test
composer format        # auto-fix formatting with pint
```

### Frontend typechecking, build, and tests

```bash
pnpm run typecheck     # vue-tsc --noEmit
pnpm run build         # vite build (library bundle + declarations + CSS)
pnpm run test          # vitest run
```

### Interactive demo and Playwright + axe-core E2E tests

The `demo/` workspace is a standalone Laravel + Inertia v2 + Vue 3 sandbox used to test end-to-end workflows and WCAG accessibility:

```bash
composer demo:setup
pnpm run build
pnpm --dir demo run build
pnpm --dir demo run typecheck
cd demo && php artisan test
```

To run the Playwright and `axe-core` suite:

```bash
pnpm --dir demo exec playwright install chromium
pnpm --dir demo exec playwright test
```

## Coding standards

- **Strict PHP types:** declare `declare(strict_types=1);` in every PHP file and satisfy PHPStan Level 8 with accurate generics and array shapes.
- **Octane safety:** never keep mutable per-request state on singletons. Managers (`OcrManager`, `OcrAiManager`) must stay stateless or clear cached runtime state in `flush()`.
- **Domain-agnostic core:** keep all package source code, config, translations, and documentation free of vertical-specific domain assumptions. Put opinionated application examples in `demo/` only.
- **Zero silent egress:** never trigger outbound network requests unless a provider or webhook is explicitly configured and, where required, user consent (`HTTP 428`) is verified server-side.
- **Argument-array subprocess execution:** always invoke external binaries via `Symfony\Component\Process\Process` with argument arrays. Never interpolate paths or options into shell strings.
- **Frontend architecture:** use Vue 3 `<script setup lang="ts">` with TypeScript, Tailwind CSS v4 semantic `--ocr-*` tokens, native `fetch()` + `ReadableStream` for SSE, and Inertia v2 native Precognition headers. Do not introduce `laravel-precognition-vue-inertia` or `useStream`.
- **Accessibility:** maintain WCAG 2.1 AA contrast ratios in light (`:root`) and dark (`.dark`) themes, keyboard navigation, and screen-reader announcements in all Vue components.

## Pull request checklist

1. Add or update Pest tests (and Vitest / Playwright tests for UI changes).
2. Confirm `composer analyse`, `composer format:test`, `composer test`, `pnpm run typecheck`, `pnpm run build`, and `pnpm run test` all pass.
3. Update relevant documentation under `docs/` and add an entry to [CHANGELOG.md](CHANGELOG.md) when changing public APIs, routes, config keys, or CLI commands.
4. Keep commits focused and descriptive.
