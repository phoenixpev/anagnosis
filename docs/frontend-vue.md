# Frontend (Vue 3)

The companion npm package `@phoenixpev/anagnosis` ships 16 styled Tailwind CSS v4 Vue 3 SFCs, 8 headless Vue 3 composables, Web Workers for browser-side OCR and canvas preprocessing, and strict snake_case TypeScript contracts matching every PHP DTO.

## Installation and entrypoints

```bash
pnpm add @phoenixpev/anagnosis
```

Optional peer dependencies (install only what your app uses):

- `vue` (`^3.5`, required)
- `@inertiajs/vue3` (`^2.3`)
- `tailwindcss` (`^4.2.2`)
- `tesseract.js` (`^7.0`) and `pdfjs-dist` (`^6.5`) — required only for `browser_wasm` / zero-server-image mode

Package exports defined in `package.json`:

| Import path | Contents |
| :--- | :--- |
| `@phoenixpev/anagnosis` | All 8 headless composables, TypeScript types, and client utilities (`http`, `i18n`, `piiScanner`, `sseClient`, `geometry`, `canvasRedactor`, `indexedDbDrafts`, `chunkUploader`, `browserPromptAi`, `cameraQuality`, `pwaOfflineQueue`) |
| `@phoenixpev/anagnosis/components` | All 16 styled Vue 3 SFCs |
| `@phoenixpev/anagnosis/workers/tesseract` | Dedicated browser WASM Tesseract Web Worker module |
| `@phoenixpev/anagnosis/css` | Pre-built CSS tokens and component utilities (`dist/ocr.css`) |
| `@phoenixpev/anagnosis/css/source` | Source Tailwind v4 stylesheet (`resources/css/ocr.css`) with `@source` directive |

### Publishing editable Vue components

If you prefer owning and modifying the Vue SFC source directly inside your Laravel app:

```bash
php artisan ocr:install --components
# Copies all 16 SFCs into resources/js/components/anagnosis (or --components-path=...)
# Automatically rewrites internal imports to '@phoenixpev/anagnosis'
```

## Architecture notes

- **Inertia v2 native Precognition:** `useOcrMapper` sends native `Precognition` headers (`Precognition: true`, `Precognition-Validate-Only`) compatible with `@inertiajs/vue3 ^2.3` and Laravel's validation endpoints. There is zero dependency on `laravel-precognition-vue-inertia`.
- **Native `fetch()` SSE streaming:** `useOcrAi` streams AI responses through `streamSsePost()` using standard `fetch()` + `ReadableStream` with `AbortController` cancellation. There is zero dependency on `useStream`.
- **Tailwind CSS v4 semantic tokens:** `resources/css/ocr.css` defines WCAG 2.1 AA contrast-checked `--ocr-*` custom properties for light (`:root`) and dark (`.dark`) themes, including color-blind-safe locality badges, confidence tiers, validation severities, redaction overlays, diff hunks, camera guides, and waterfall bars.
- **Build toolchain:** built with Vite 8 and TypeScript `~6.0.2`.

## All 16 Vue 3 components (`@phoenixpev/anagnosis/components`)

| Component | Role |
| :--- | :--- |
| `OcrDropzone` | Drag-and-drop and file picker with upload progress, chunked resume support, password prompt retry, and cancellation. |
| `OcrQuickFillButton` | Compact trigger button for embedding one-click scan-to-form autofill inside existing forms. |
| `OcrPreprocessCanvas` | Interactive crop, rotation, perspective quad dewarp, contrast, and live redaction drawing canvas. |
| `OcrResultSplitView` | Side-by-side source viewer and editable OCR text/Markdown/table output with synchronized word highlights. |
| `OcrSourceViewer` | Zoomable, pannable document image viewer with bounding-box overlays, confidence colors, and click-to-bind word selection. |
| `OcrTemplateBuilder` | Visual template editor for anchors, negative anchors, field zones, repeating groups, redactions, transforms, and Template Pack import/export. |
| `OcrTemplateMatchBanner` | Displays matched or suggested template confidence scores with apply/clear actions. |
| `OcrModelMapper` | Schema-driven form renderer for `OcrTarget` fields, relations, click-to-bind provenance, Precognition validation, soft-warning acknowledgement, commit, and undo. |
| `OcrPrivacyBadge` | Color-blind-safe locality badge (`browser`, `local_server`, `self_hosted`, `external`) with icon and accessible label. |
| `OcrAiAssistPanel` | Opt-in AI action/prompt panel with token & cost estimates, streaming output, diff hunk accept/reject, grounding badges, saved prompts, and multi-provider comparison. |
| `OcrAiConsentModal` | Blocking disclosure modal showing provider, locality, endpoint region, privacy policy link, PII warning count, pseudonymization toggle, and confirmation checkbox tied to `consent_policy_hash`. |
| `OcrPageTriageBar` | Multi-page thumbnail strip for reordering, rotating, excluding blank candidates, and jumping between pages. |
| `OcrBatchInbox` | Review queue UI with soft-lock heartbeat status, optimistic-lock conflict reload, reviewer notes, approve-and-next, and four-eyes approval controls. |
| `OcrCommandPalette` | Keyboard-accessible (`Cmd/Ctrl+K`) action palette for scanning, exporting, redacting, and navigating review items. |
| `OcrMobileCameraCapture` | Live mobile camera viewfinder with real-time blur, glare, and low-light quality hints (`cameraQuality`), sharpest-frame selection, and offline PWA capture queuing (`pwaOfflineQueue`). |
| `OcrPipelineInspector` | Debug-only execution trace waterfall and expandable stage snapshots. **Strict debug gate:** renders nothing unless `:debug-enabled="true"` and a non-null `trace` prop are provided. |

## All 8 headless composables (`@phoenixpev/anagnosis`)

| Composable | Signature | Purpose |
| :--- | :--- | :--- |
| `useOcr` | `useOcr(options?: UseOcrOptions)` | Capabilities loading, standard & chunked uploads, PDF password retries, polling, cancellation, region re-OCR, template application, and `browser_wasm` scanning. |
| `useOcrAi` | `useOcrAi(scanId: MaybeRef<string \| null>, options?: UseOcrAiOptions)` | Consent modal orchestration (`HTTP 428`), native `fetch()` SSE streaming, token/cost estimation, PII scanning, diff hunk management, saved prompts, browser on-device AI, and multi-provider comparison. |
| `useOcrMapper` | `useOcrMapper(targetKey: MaybeRef<string>, options?: UseOcrMapperOptions)` | Target schema loading, click-to-bind provenance (`replace`/`append`/`sum`), native Precognition field/full validation, relation search, IndexedDB draft autosave, commit, and undo. |
| `useOcrBatchInbox` | `useOcrBatchInbox(batchId: MaybeRef<string \| null>, options?: UseOcrBatchInboxOptions)` | Batch/extraction listing, soft-lock heartbeats (`DEFAULT_HEARTBEAT_INTERVAL_MS`), optimistic locking (`version_lock`), notes, approve-and-next, and four-eyes approve/reject. |
| `useOcrCanvas` | `useOcrCanvas(options?: UseOcrCanvasOptions)` | Zoom/pan state, perspective quad handles, stylus pointer sampling, word-snapping (`snapRectToWords`), and undo/redo history. |
| `useOcrRedaction` | `useOcrRedaction(options?: UseOcrRedactionOptions)` | Per-page redaction box management, undo/redo history, client canvas flattening without EXIF (`flattenCanvasWithoutExif`), and server redaction sync. |
| `useOcrTemplateBuilder` | `useOcrTemplateBuilder(initial?: OcrTemplateData \| null, options?: UseOcrTemplateBuilderOptions)` | Template zone editing, regex safety checks (`checkRegexSafety`), PII anchor warnings, simulation, drift lookup, and Template Pack import/export. |
| `useOcrVoiceProofread` | `useOcrVoiceProofread(options?: UseOcrVoiceProofreadOptions)` | Web Speech API read-aloud proofreading with adjustable speech rate (`0.5–2.5`) and active word index tracking. |

## Example: Model mapping + opt-in AI panels

`<OcrModelMapper>` manages `useOcrMapper` internally and `<OcrAiAssistPanel>` manages `useOcrAi` and `<OcrAiConsentModal>` internally:

```vue
<script setup lang="ts">
import { computed, ref, shallowRef } from 'vue';
import type {
  BoundingBox,
  ScanResponse,
  TargetCommitResponse,
} from '@phoenixpev/anagnosis';
import {
  OcrAiAssistPanel,
  OcrDropzone,
  OcrModelMapper,
} from '@phoenixpev/anagnosis/components';

const files = ref<File[]>([]);
const scan = shallowRef<ScanResponse | null>(null);
const ocrText = shallowRef<string>('');
const activeFieldBbox = shallowRef<BoundingBox | null>(null);
const scanId = computed(() => scan.value?.scan_id ?? null);

function onScanned(result: ScanResponse): void {
  scan.value = result;
  ocrText.value = result.result?.text ?? '';
}

function onCommitted(result: TargetCommitResponse): void {
  console.info('Committed record', result.model_type, result.model_id);
}

function onFieldFocus(_fieldPath: string | null, bbox: BoundingBox | null): void {
  activeFieldBbox.value = bbox;
}
</script>

<template>
  <OcrDropzone
    v-model="files"
    prefix="/ocr"
    target-key="document_record"
    @scanned="onScanned"
  />

  <OcrModelMapper
    v-if="scan"
    :scan="scan"
    target-key="document_record"
    prefix="/ocr"
    :autosave="true"
    @committed="onCommitted"
    @field-focus="onFieldFocus"
  />

  <OcrAiAssistPanel
    v-if="scan"
    :scan-id="scanId"
    :ocr-text="ocrText"
    :pii-findings="scan.pii_findings"
    target-key="document_record"
    prefix="/ocr"
    @apply-text="(nextText) => (ocrText = nextText)"
  />
</template>
```

### Headless AI with `<OcrAiConsentModal>`

When building a custom AI UI around `useOcrAi()`, mount `<OcrAiConsentModal>` directly:

```vue
<script setup lang="ts">
import { computed, onMounted } from 'vue';
import { useOcrAi } from '@phoenixpev/anagnosis';
import { OcrAiConsentModal } from '@phoenixpev/anagnosis/components';

const props = defineProps<{
  scanId: string | null;
  ocrText: string;
}>();

const ai = useOcrAi(
  computed(() => props.scanId),
  {
    prefix: '/ocr',
    ocrText: computed(() => props.ocrText),
  },
);

const estimatedCost = computed<string | null>(() =>
  ai.estimatedCostUsd.value > 0 ? `$${ai.estimatedCostUsd.value.toFixed(4)}` : null,
);

onMounted(() => ai.loadCapabilities());
</script>

<template>
  <button
    v-if="ai.isAvailable.value"
    type="button"
    @click="ai.requestAssist({ action_key: 'clean_typos' })"
  >
    Clean OCR typos
  </button>

  <OcrAiConsentModal
    :open="ai.consentModalOpen.value"
    :privacy-profile="ai.privacyProfile.value"
    :consent-policy-hash="ai.consentPolicyHash.value"
    :pii-findings="ai.piiFindings.value"
    :estimated-tokens="ai.tokenEstimate.value"
    :estimated-cost="estimatedCost"
    :pseudonymize-pii="ai.pseudonymizePii.value"
    @confirm="(opts) => ai.confirmConsentAndRun(opts)"
    @cancel="ai.cancelConsent"
  />
</template>
```

## Browser WASM and zero-server-image mode

When `driver: 'browser_wasm'` is selected on `useOcr()`:

1. `upload()` and `scanWithBrowserWasm()` run `tesseract.js` (and `pdfjs-dist` for PDFs) entirely inside a Web Worker (`@phoenixpev/anagnosis/workers/tesseract`).
2. By default (`syncToServer: false`), zero bytes leave the browser; `scan.value` is populated directly on the client alongside local `scanPii()` findings.
3. Passing `syncToServer: true` and `zeroServerImage: true` posts only the extracted `OcrResult` JSON (`{ driver: 'browser_wasm', browser_result, zero_server_image: true }`) to `POST /ocr/scans` so templates, validation, and model commits work server-side without ever uploading raw document images.
