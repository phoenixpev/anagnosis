# Quickstart

Get from package installation to a working OCR scan in PHP, Vue 3, or automated tests without creating any database tables.

## 1. Install the PHP package

```bash
composer require phoenixpev/anagnosis
php artisan ocr:install
php artisan ocr:doctor
```

`ocr:install` publishes `config/ocr.php`. No migrations are published unless you pass `--migrations=templates,documents,audit` (see [Adoption Tiers](./adoption-tiers.md)).

`ocr:doctor` checks your PHP version (`>=8.3`), extensions, optional system binaries (`tesseract`, `pdftotext`, `pdftoppm`, `pdfdetach`, `gs`, `zbarimg`, `clamscan`), driver availability, scratch directory writability, AI status, circuit breakers, and optional database tables.

## 2. Run a zero-database scan in PHP

### With local Tesseract

```php
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Exporters\ExporterRegistry;
use Phoenixpev\Anagnosis\Facades\Ocr;

$result = Ocr::driver('tesseract')
    ->usingProfile(OcrProfile::Balanced)
    ->languages(['eng'])
    ->scan(storage_path('app/sample.pdf'));

$plainText = $result->text;
$confidence = $result->averageConfidence;

$markdown = app(ExporterRegistry::class)
    ->getOrFail(ExportFormat::Md)
    ->export($result)
    ->contents;
```

### Without server OCR binaries (Fixture driver)

On Windows or minimal CI containers without Tesseract, set `OCR_DRIVER=fixture` in `.env` or select the `fixture` driver explicitly:

```php
use Phoenixpev\Anagnosis\Facades\Ocr;

$result = Ocr::driver('fixture')
    ->withFixtureKey('_default')
    ->scan(storage_path('app/sample.png'));
```

### Streaming large documents page by page

Use `scanPages()` to keep memory bounded on multi-page PDFs:

```php
use Phoenixpev\Anagnosis\Facades\Ocr;

foreach (Ocr::driver('pdf_native')->scanPages($pdfPath) as $page) {
    logger()->info('Page processed', [
        'page' => $page->pageNumber,
        'confidence' => $page->averageConfidence,
    ]);
}
```

## 3. Add the Vue 3 frontend

Install the companion frontend package:

```bash
pnpm add @phoenixpev/anagnosis
```

Import the stylesheet in your application CSS (after Tailwind CSS v4):

```css
@import "tailwindcss";
@import "@phoenixpev/anagnosis/css";
```

`<OcrDropzone>` manages `useOcr` uploads internally and emits the completed `ScanResponse` for `<OcrResultSplitView>`:

```vue
<script setup lang="ts">
import { ref, shallowRef } from 'vue';
import type { ExportFormat, ScanResponse } from '@phoenixpev/anagnosis';
import {
  OcrDropzone,
  OcrPrivacyBadge,
  OcrResultSplitView,
} from '@phoenixpev/anagnosis/components';

const files = ref<File[]>([]);
const scan = shallowRef<ScanResponse | null>(null);
const errorMessage = shallowRef<string | null>(null);

function onScanned(result: ScanResponse): void {
  scan.value = result;
  errorMessage.value = null;
}

function onExport(format: ExportFormat): void {
  if (!scan.value) return;
  window.location.assign(`/ocr/scans/${scan.value.scan_id}/export/${format}`);
}
</script>

<template>
  <div class="space-y-4">
    <OcrPrivacyBadge
      :driver-locality="scan?.result?.trace.data_locality ?? 'local_server'"
    />

    <OcrDropzone
      v-model="files"
      prefix="/ocr"
      profile="balanced"
      @scanned="onScanned"
      @error="(message) => (errorMessage = message)"
    />

    <p v-if="errorMessage" role="alert">{{ errorMessage }}</p>

    <OcrResultSplitView
      v-if="scan"
      :scan="scan"
      @export="onExport"
    />
  </div>
</template>
```

For browser-only OCR where images never leave the user's device, install optional peer dependencies (`tesseract.js` and `pdfjs-dist`) and pass `driver="browser_wasm"` to `<OcrDropzone>` (or `driver: 'browser_wasm'` to `useOcr()`). See [Frontend (Vue 3)](./frontend-vue.md) for all 16 components and 8 composables.

## 4. Enable opt-in AI assistance (optional)

AI is disabled by default (`ocr.ai.default === null`), and AI HTTP routes are not registered until configured.

To enable a self-hosted Ollama instance (no external egress, `requires_consent: false`):

```dotenv
OCR_AI_PROVIDER=ollama
OLLAMA_URL=http://127.0.0.1:11434
OCR_OLLAMA_MODEL=llama3.2-vision
```

To enable an external provider such as OpenAI, Anthropic, or Gemini, set `OCR_AI_PROVIDER` and the corresponding API key. External providers automatically enforce server-side `HTTP 428` consent verification before sending any request. See [Security & Privacy](./security-and-privacy.md).

## 5. Test deterministically with fakes

Use `OcrFake` and `OcrAiFake` in Pest or PHPUnit tests without spawning external binaries or making network calls:

```php
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Facades\Ocr;
use Phoenixpev\Anagnosis\Testing\OcrAiFake;
use Phoenixpev\Anagnosis\Testing\OcrFake;

$ocrFake = OcrFake::fake(
    OcrResult::mock(text: 'Reference #1042', driver: 'fake'),
);

$result = Ocr::scan($uploadedFile);

$ocrFake->assertScannedTimes(1);
expect($result->text)->toContain('Reference #1042');

$aiFake = OcrAiFake::fake('Cleaned output.');
$aiFake->assertNothingSent();
```

## 6. Explore the interactive sandbox

This repository includes an isolated Laravel + Inertia v2 + Vue 3 demo under `demo/`:

```bash
composer demo:setup
pnpm run build
pnpm --dir demo run build
php demo/artisan serve
```

## Next steps

- Learn how drivers, profiles, and exporters fit together in [Architecture](./architecture.md).
- Decide which optional tables you need in [Adoption Tiers](./adoption-tiers.md).
- Map extracted text directly to Eloquent models in [Model Mapping](./model-mapping.md).
- Review every HTTP route in [API Reference](./api-reference.md).
