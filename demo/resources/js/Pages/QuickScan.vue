<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import {
  DEFAULT_OCR_PREFIX,
  isAbortError,
  joinOcrUrl,
  ocrFetch,
  ocrFetchJson,
  useOcr,
} from '@phoenixpev/anagnosis'
import type {
  BoundingBox,
  CapabilitiesPayload,
  DiffHunk,
  ExportFormat,
  OcrProfile,
  ProvenanceEntry,
  SavedPrompt,
  ScanResponse,
} from '@phoenixpev/anagnosis'
import {
  OcrAiAssistPanel,
  OcrDropzone,
  OcrPreprocessCanvas,
  OcrPrivacyBadge,
  OcrQuickFillButton,
  OcrResultSplitView,
} from '@phoenixpev/anagnosis/components'
import {
  computed,
  nextTick,
  onBeforeUnmount,
  ref,
  shallowRef,
  useId,
  useTemplateRef,
  watch,
} from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import {
  getDriverLabel,
  getDriverLocality,
  type DemoPageProps,
  type DemoSampleItem,
} from '@/types/demo'

defineOptions({ layout: DemoLayout })

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)
const inertiaCapabilities = computed(() => page.props.capabilities)

const ocr = useOcr({
  prefix: DEFAULT_OCR_PREFIX,
  driver: demoState.value.ocrDriver,
  profile: (inertiaCapabilities.value.defaultProfile || 'balanced') as OcrProfile,
})

const ocrCapabilities = shallowRef<CapabilitiesPayload | null>(null)
const selectedFiles = ref<File[]>([])
const activeScan = shallowRef<ScanResponse | null>(null)
const activePage = shallowRef(1)
const selectedProfile = shallowRef<OcrProfile>(
  (inertiaCapabilities.value.defaultProfile || 'balanced') as OcrProfile,
)
const activeSampleId = shallowRef<string | null>(null)
const loadingSampleId = shallowRef<string | null>(null)
const showPreprocess = shallowRef(true)
const localError = shallowRef<string | null>(null)
const statusMessage = shallowRef<string | null>(null)
const exportingFormat = shallowRef<ExportFormat | null>(null)
const localPreviewUrl = shallowRef<string | null>(null)
const isReocringRegion = shallowRef(false)
const reocrResultSummary = shallowRef<{
  page: number
  text: string
  confidence: number
  durationMs: number
  driver: string
} | null>(null)

const QUICK_FILL_LABELS: Readonly<Record<string, string>> = {
  name: 'Name',
  email: 'Email',
  tax_ref: 'Tax reference',
  country_code: 'Country code',
}

function createEmptyQuickFillValues(): Record<string, string> {
  return {
    name: '',
    email: '',
    tax_ref: '',
    country_code: '',
  }
}

const quickFillValues = ref<Record<string, string>>(createEmptyQuickFillValues())
const quickFillProvenance = ref<Record<string, ProvenanceEntry>>({})
const quickFillNotice = shallowRef<string | null>(null)
const pdfPassword = shallowRef('')
const samplePasswordError = shallowRef<string | null>(null)
const savedPrompts = ref<SavedPrompt[]>([])
const aiDiffHunks = shallowRef<readonly DiffHunk[]>([])

const samplePasswordInputId = useId()
const samplePasswordErrorId = useId()
const samplePasswordInputRef = useTemplateRef<HTMLInputElement>('samplePasswordInputEl')
const preprocessSectionRef = useTemplateRef<HTMLElement>('preprocessSectionEl')
const sampleButtonRefs = new Map<string, HTMLButtonElement>()

let sampleAbortController: AbortController | null = null
let reocrAbortController: AbortController | null = null
let revokeDownloadTimer: ReturnType<typeof setTimeout> | null = null
let pendingDownloadUrl: string | null = null
let lastFailedSample: DemoSampleItem | null = null
let passwordTriggerSampleId: string | null = null

const driverLocality = computed(() => getDriverLocality(demoState.value.ocrDriver))
const driverLabel = computed(() => getDriverLabel(demoState.value.ocrDriver))

const activeAiProvider = computed(() => {
  const key = demoState.value.aiProvider
  if (key === null) {
    return null
  }
  return demoState.value.availableAiProviders.find((item) => item.key === key) ?? null
})

const isAiPanelVisible = computed(
  () => inertiaCapabilities.value.aiEnabled && ocrCapabilities.value?.ai.enabled === true,
)

const activePreviewUrl = computed<string | null>(() => {
  const scan = activeScan.value
  if (scan !== null) {
    const serverUrl = scan.preview_urls[String(activePage.value)]
    if (typeof serverUrl === 'string' && serverUrl.length > 0) {
      return serverUrl
    }
    const firstKey = Object.keys(scan.preview_urls)[0]
    if (firstKey !== undefined) {
      const fallbackUrl = scan.preview_urls[firstKey]
      if (typeof fallbackUrl === 'string' && fallbackUrl.length > 0) {
        return fallbackUrl
      }
    }
  }
  return localPreviewUrl.value
})

const quickFillEntries = computed(() =>
  Object.entries(quickFillValues.value).map(([key, value]) => ({
    key,
    label: formatFieldLabel(key),
    value,
    confidence: quickFillProvenance.value[key]?.confidence ?? null,
  })),
)

const quickFillProvenanceCount = computed(() => Object.keys(quickFillProvenance.value).length)

const hasSamples = computed(() => demoState.value.samples.length > 0)

function setSampleButtonRef(id: string, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    sampleButtonRefs.set(id, el)
  } else {
    sampleButtonRefs.delete(id)
  }
}

function formatFieldLabel(key: string): string {
  const known = QUICK_FILL_LABELS[key]
  if (known !== undefined) {
    return known
  }
  return key
    .replace(/[_-]+/g, ' ')
    .replace(/^\w/, (ch) => ch.toUpperCase())
}

function preferredScrollBehavior(): ScrollBehavior {
  if (
    typeof window !== 'undefined' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches
  ) {
    return 'auto'
  }
  return 'smooth'
}

function revokeDownloadUrl(): void {
  if (revokeDownloadTimer !== null) {
    clearTimeout(revokeDownloadTimer)
    revokeDownloadTimer = null
  }
  if (pendingDownloadUrl !== null) {
    URL.revokeObjectURL(pendingDownloadUrl)
    pendingDownloadUrl = null
  }
}

function revokeLocalPreview(): void {
  if (localPreviewUrl.value !== null) {
    URL.revokeObjectURL(localPreviewUrl.value)
    localPreviewUrl.value = null
  }
}

function updateLocalPreviewFromFile(file: File | undefined): void {
  revokeLocalPreview()
  if (file !== undefined && file.type.startsWith('image/')) {
    localPreviewUrl.value = URL.createObjectURL(file)
  }
}

async function syncCapabilities(): Promise<void> {
  const loaded = await ocr.refreshCapabilities()
  if (loaded !== null) {
    ocrCapabilities.value = loaded
  }
}

watch(
  () => [demoState.value.ocrDriver, demoState.value.aiProvider] as const,
  () => {
    void syncCapabilities()
  },
  { immediate: true },
)

watch(
  () => selectedFiles.value[0],
  (file) => {
    if (activeScan.value === null || Object.keys(activeScan.value.preview_urls).length === 0) {
      updateLocalPreviewFromFile(file)
    }
  },
)

function resetReocrState(): void {
  reocrAbortController?.abort()
  reocrAbortController = null
  isReocringRegion.value = false
  reocrResultSummary.value = null
}

async function handleReocrRegion(payload: { page: number; bbox: BoundingBox }): Promise<void> {
  const scan = activeScan.value
  if (scan === null) {
    return
  }

  reocrAbortController?.abort()
  const controller = new AbortController()
  reocrAbortController = controller
  const requestScanId = scan.scan_id

  isReocringRegion.value = true
  reocrResultSummary.value = null
  localError.value = null
  statusMessage.value = `Re-running OCR on selected region (page ${payload.page})...`

  try {
    const { data } = await ocrFetchJson<{
      page: number
      text: string
      confidence: number
      duration_ms: number
      driver: string
    }>(joinOcrUrl(DEFAULT_OCR_PREFIX, `/scans/${encodeURIComponent(requestScanId)}/reocr-region`), {
      method: 'POST',
      signal: controller.signal,
      body: JSON.stringify({
        page: payload.page,
        bbox: payload.bbox,
        driver: demoState.value.ocrDriver,
        fixture_key: activeSampleId.value ?? undefined,
      }),
    })

    if (controller.signal.aborted || activeScan.value?.scan_id !== requestScanId) {
      return
    }

    reocrResultSummary.value = {
      page: data.page,
      text: data.text,
      confidence: data.confidence,
      durationMs: data.duration_ms,
      driver: data.driver,
    }
    const snippet = data.text.trim()
    statusMessage.value = snippet.length > 0
      ? `Region re-OCR (${Math.round(data.confidence * 100)}%, ${Math.round(data.duration_ms)} ms): "${snippet.slice(0, 80)}"`
      : `Region re-OCR returned empty text (${Math.round(data.duration_ms)} ms).`
  } catch (cause) {
    if (isAbortError(cause) || activeScan.value?.scan_id !== requestScanId) {
      return
    }
    localError.value =
      cause instanceof Error ? cause.message : 'Region re-OCR failed.'
    statusMessage.value = null
  } finally {
    if (reocrAbortController === controller) {
      reocrAbortController = null
      isReocringRegion.value = false
    }
  }
}

watch(
  () => activeScan.value?.scan_id,
  (nextId) => {
    resetReocrState()
    if (nextId !== undefined) {
      activePage.value = 1
    }
    aiDiffHunks.value = []
  },
)

watch(
  isAiPanelVisible,
  (visible, _prev, onCleanup) => {
    if (!visible) {
      savedPrompts.value = []
      return
    }

    const controller = new AbortController()
    let active = true
    onCleanup(() => {
      active = false
      controller.abort()
    })

    void ocrFetchJson<{ data?: SavedPrompt[] }>(
      joinOcrUrl(DEFAULT_OCR_PREFIX, '/ai/prompts'),
      { method: 'GET', signal: controller.signal },
    )
      .then(({ data }) => {
        if (active && Array.isArray(data.data)) {
          savedPrompts.value = data.data
        }
      })
      .catch(() => {
        // Tier 1 zero-DB mode may not have ocr_saved_prompts migrated.
      })
  },
  { immediate: true },
)

watch(
  () => ocr.requiresPassword.value,
  (needed) => {
    if (needed) {
      void nextTick(() => {
        samplePasswordInputRef.value?.focus()
      })
    } else {
      pdfPassword.value = ''
    }
  },
)

function cloneScanWithText(scan: ScanResponse, nextText: string): ScanResponse {
  if (scan.result === null) {
    return scan
  }
  return {
    ...scan,
    result: {
      ...scan.result,
      text: nextText,
    },
  }
}

async function loadSample(sample: DemoSampleItem): Promise<void> {
  if (sampleAbortController !== null) {
    sampleAbortController.abort()
  }
  ocr.cancel()
  pdfPassword.value = ''
  samplePasswordError.value = null
  passwordTriggerSampleId = sample.id

  const controller = new AbortController()
  sampleAbortController = controller

  lastFailedSample = sample
  loadingSampleId.value = sample.id
  activeSampleId.value = sample.id
  localError.value = null
  statusMessage.value = `Loading "${sample.title}"...`

  try {
    const response = await fetch(`/demo/samples/${encodeURIComponent(sample.id)}`, {
      method: 'GET',
      credentials: 'same-origin',
      signal: controller.signal,
    })

    if (!response.ok) {
      throw new Error(`Could not load sample "${sample.title}" (HTTP ${response.status}).`)
    }

    const blob = await response.blob()
    if (controller.signal.aborted) {
      return
    }

    const mimeType = blob.type || sample.mimeType
    const file = new File([blob], sample.filename, { type: mimeType })
    selectedFiles.value = [file]
    updateLocalPreviewFromFile(file)

    statusMessage.value = `Scanning "${sample.title}" with ${driverLabel.value}...`
    const result = await ocr.upload(file, {
      driver: demoState.value.ocrDriver,
      profile: selectedProfile.value,
      fixtureKey: sample.id,
      syncToServer: demoState.value.ocrDriver === 'browser_wasm' ? false : undefined,
    })

    if (controller.signal.aborted) {
      return
    }

    if (result !== null) {
      activeScan.value = result
      activePage.value = 1
      lastFailedSample = null
      passwordTriggerSampleId = null
      samplePasswordError.value = null
      statusMessage.value = `Scanned "${sample.title}" (${result.result?.pages.length ?? 1} page${(result.result?.pages.length ?? 1) === 1 ? '' : 's'}).`
    } else if (ocr.requiresPassword.value) {
      statusMessage.value = 'This PDF is password protected. Enter the password below to continue.'
    } else if (ocr.error.value !== null) {
      localError.value = ocr.error.value
      statusMessage.value = null
    } else {
      statusMessage.value = null
    }
  } catch (cause) {
    if (isAbortError(cause)) {
      return
    }
    localError.value =
      cause instanceof Error ? cause.message : `Failed to load sample "${sample.title}".`
    statusMessage.value = null
  } finally {
    if (sampleAbortController === controller) {
      sampleAbortController = null
    }
    if (loadingSampleId.value === sample.id) {
      loadingSampleId.value = null
    }
  }
}

async function handleSamplePasswordSubmit(): Promise<void> {
  const secret = pdfPassword.value
  // Clear transient password immediately from reactive state before awaiting network IO.
  pdfPassword.value = ''

  if (secret.length === 0) {
    return
  }

  localError.value = null
  samplePasswordError.value = null
  statusMessage.value = 'Unlocking password-protected PDF...'

  const result = await ocr.submitPassword(secret)
  if (result !== null && result.status === 'completed' && !result.requires_password) {
    activeScan.value = result
    activePage.value = 1
    lastFailedSample = null
    passwordTriggerSampleId = null
    samplePasswordError.value = null
    statusMessage.value = `Unlocked and scanned "${result.original_filename}".`
  } else if (ocr.requiresPassword.value) {
    samplePasswordError.value =
      ocr.error.value ?? 'Incorrect or missing PDF password. Try again.'
    statusMessage.value = null
    void nextTick(() => {
      samplePasswordInputRef.value?.focus()
    })
  } else if (ocr.error.value !== null) {
    samplePasswordError.value = null
    localError.value = ocr.error.value
    statusMessage.value = null
  }
}

function handleCancelSamplePassword(): void {
  const triggerId = passwordTriggerSampleId
  passwordTriggerSampleId = null
  pdfPassword.value = ''
  samplePasswordError.value = null
  ocr.cancel()
  statusMessage.value = 'Cancelled PDF unlock.'
  if (triggerId !== null) {
    void nextTick(() => {
      sampleButtonRefs.get(triggerId)?.focus()
    })
  }
}

function handleRetrySample(): void {
  if (lastFailedSample !== null) {
    void loadSample(lastFailedSample)
  }
}

function handleScanned(scan: ScanResponse): void {
  sampleAbortController?.abort()
  sampleAbortController = null
  loadingSampleId.value = null
  pdfPassword.value = ''
  samplePasswordError.value = null
  passwordTriggerSampleId = null
  ocr.cancel()
  activeScan.value = scan
  activePage.value = 1
  localError.value = null
  lastFailedSample = null
  statusMessage.value = `Scanned "${scan.original_filename}".`
}

function handleScanError(message: string): void {
  localError.value = message
  statusMessage.value = null
}

function handlePreprocessApply(payload: {
  profile: OcrProfile
  previewUrl: string
  confidenceDelta: number | null
}): void {
  selectedProfile.value = payload.profile
  const deltaText =
    payload.confidenceDelta !== null
      ? ` (${payload.confidenceDelta >= 0 ? '+' : ''}${Math.round(payload.confidenceDelta * (Math.abs(payload.confidenceDelta) <= 1 ? 100 : 1))}%)`
      : ''
  statusMessage.value = `Applied ${payload.profile.replace(/_/g, ' ')} preview${deltaText}.`
}

function handleRedacted(payload: {
  blob: Blob | null
  serverResult: { redacted_preview_url?: string | null; box_count?: number } | null
  boxes: readonly unknown[]
}): void {
  const count = payload.serverResult?.box_count ?? payload.boxes.length
  if (payload.serverResult?.redacted_preview_url) {
    const scan = activeScan.value
    if (scan !== null) {
      activeScan.value = {
        ...scan,
        redacted_preview_urls: {
          ...scan.redacted_preview_urls,
          document: payload.serverResult.redacted_preview_url,
        },
      }
    }
  }
  statusMessage.value = `Applied ${count} redaction mask${count === 1 ? '' : 's'}.`
}

function handleTextUpdate(nextText: string): void {
  const scan = activeScan.value
  if (scan === null) {
    return
  }
  activeScan.value = cloneScanWithText(scan, nextText)
}

function handleSaveAsTemplate(): void {
  router.visit('/vault')
}

function handleOpenRedaction(): void {
  showPreprocess.value = true
  void nextTick(() => {
    preprocessSectionRef.value?.scrollIntoView({
      behavior: preferredScrollBehavior(),
      block: 'start',
    })
  })
}

async function handleExport(format: ExportFormat): Promise<void> {
  const scan = activeScan.value
  if (scan === null) {
    return
  }

  localError.value = null
  exportingFormat.value = format

  if (scan.result?.trace.driver === 'browser_wasm' && Object.keys(scan.preview_urls).length === 0) {
    localError.value =
      'Server export requires a server-side scan. Switch OCR driver to Fixture or PDF native to export all formats.'
    exportingFormat.value = null
    return
  }

  try {
    const url = joinOcrUrl(
      DEFAULT_OCR_PREFIX,
      `/scans/${encodeURIComponent(scan.scan_id)}/export/${encodeURIComponent(format)}`,
    )
    const response = await ocrFetch(url, { method: 'GET' })
    const blob = await response.blob()
    revokeDownloadUrl()
    const downloadUrl = URL.createObjectURL(blob)
    pendingDownloadUrl = downloadUrl
    const safeBase = scan.original_filename.replace(/\.[^.]+$/, '') || 'scan-export'

    const anchor = document.createElement('a')
    anchor.href = downloadUrl
    anchor.download = `${safeBase}.${format}`
    anchor.rel = 'noopener'
    document.body.appendChild(anchor)
    anchor.click()
    document.body.removeChild(anchor)

    revokeDownloadTimer = setTimeout(() => {
      revokeDownloadUrl()
    }, 1500)

    statusMessage.value = `Exported ${format.toUpperCase()} artifact.`
  } catch (cause) {
    localError.value =
      cause instanceof Error ? cause.message : `Export to ${format.toUpperCase()} failed.`
  } finally {
    exportingFormat.value = null
  }
}

function handleQuickFill(
  values: Record<string, unknown>,
  provenance: Record<string, ProvenanceEntry>,
): void {
  const next: Record<string, string> = { ...quickFillValues.value }
  for (const [key, val] of Object.entries(values)) {
    next[key] = val === null || val === undefined ? '' : String(val)
  }
  quickFillValues.value = next
  quickFillProvenance.value = { ...provenance }
  const count = Object.keys(values).length
  quickFillNotice.value = `Filled ${count} contact field${count === 1 ? '' : 's'} via Quick Fill.`
}

function updateQuickFillField(key: string, event: Event): void {
  const target = event.target
  if (!(target instanceof HTMLInputElement)) {
    return
  }
  quickFillValues.value = {
    ...quickFillValues.value,
    [key]: target.value,
  }
}

function clearQuickFill(): void {
  quickFillValues.value = createEmptyQuickFillValues()
  quickFillProvenance.value = {}
  quickFillNotice.value = null
}

onBeforeUnmount(() => {
  pdfPassword.value = ''
  samplePasswordError.value = null
  sampleButtonRefs.clear()
  sampleAbortController?.abort()
  sampleAbortController = null
  resetReocrState()
  revokeDownloadUrl()
  revokeLocalPreview()
  ocr.cancel()
})
</script>

<template>
  <Head title="Quick scan" />

  <div class="flex flex-col gap-6">
    <!-- Page Header -->
    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-(--demo-border) pb-5">
      <div class="max-w-2xl">
        <div class="flex flex-wrap items-center gap-2.5">
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            Quick scan
          </h1>
          <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
            Workspace A · Tier 1
          </span>
          <OcrPrivacyBadge :driver-locality="driverLocality" :compact="true" />
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Ephemeral scanning with zero database tables required. Load a synthetic sample or upload a file,
          pre-process and redact on canvas, inspect word confidence boxes, and export in six formats.
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <Link
          href="/vault"
          class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
        >
          Save templates in Vault
        </Link>
        <Link
          href="/importer"
          class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
        >
          Open Importer
        </Link>
      </div>
    </header>

    <!-- Status / Error live region -->
    <div aria-live="polite" class="flex flex-col gap-2">
      <div
        v-if="localError"
        role="alert"
        class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-sm text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
      >
        <span>{{ localError }}</span>
        <div class="flex items-center gap-2">
          <button
            v-if="lastFailedSample"
            type="button"
            class="ocr-focus-ring rounded border border-red-400 bg-white/80 px-2.5 py-1 text-xs font-medium text-red-900 hover:bg-white dark:border-red-700 dark:bg-red-950 dark:text-red-100"
            @click="handleRetrySample"
          >
            Retry sample
          </button>
          <button
            type="button"
            class="ocr-focus-ring rounded px-2 py-0.5 text-xs font-medium underline underline-offset-2"
            @click="localError = null"
          >
            Dismiss
          </button>
        </div>
      </div>

      <p
        v-if="statusMessage"
        role="status"
        class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-4 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
      >
        {{ statusMessage }}
        <span v-if="exportingFormat" class="ml-1 opacity-75">
          Downloading {{ exportingFormat.toUpperCase() }}...
        </span>
      </p>
    </div>

    <!-- 1-Click Synthetic Sample Loader -->
    <section aria-labelledby="quick-scan-samples-heading" class="demo-workspace-surface p-5">
      <div class="flex flex-wrap items-end justify-between gap-2 pb-4 border-b border-(--demo-border)">
        <div>
          <h2
            id="quick-scan-samples-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Load a sample document
          </h2>
          <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
            Fetches from <code class="font-mono">/demo/samples/{id}</code> and runs <span class="font-medium">{{ driverLabel }}</span> locally.
          </p>
        </div>
        <span class="text-xs font-medium tabular-nums text-slate-600 dark:text-slate-400">
          {{ demoState.sampleCount }} synthetic samples
        </span>
      </div>

      <div
        v-if="!hasSamples"
        class="py-8 text-center"
      >
        <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
          No synthetic samples generated yet
        </p>
        <p class="mt-1 text-xs text-slate-600 dark:text-slate-300">
          Run the local generator to populate sample PNG and PDF files.
        </p>
        <code class="mt-3 inline-block rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-3 py-1.5 font-mono text-xs text-slate-800 dark:text-slate-200">
          php demo/artisan demo:generate-samples
        </code>
      </div>

      <ul
        v-else
        class="mt-4 grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5"
      >
        <li
          v-for="sample in demoState.samples"
          :key="sample.id"
          class="flex"
        >
          <button
            :ref="(el) => setSampleButtonRef(sample.id, el)"
            type="button"
            :disabled="loadingSampleId !== null"
            :aria-busy="loadingSampleId === sample.id"
            class="ocr-focus-ring flex w-full flex-col justify-between gap-2 rounded-lg border p-3 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-60"
            :class="
              activeSampleId === sample.id
                ? 'border-teal-700 bg-teal-50/70 dark:border-teal-400 dark:bg-teal-950/50'
                : 'border-(--demo-control-border) bg-(--demo-surface-inset) hover:border-(--demo-accent) hover:bg-(--demo-surface)'
            "
            @click="loadSample(sample)"
          >
            <div>
              <div class="flex items-center justify-between gap-1.5">
                <span class="rounded bg-slate-200/80 px-1.5 py-0.5 text-[11px] font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                  {{ sample.category }}
                </span>
                <span
                  v-if="loadingSampleId === sample.id"
                  class="text-[11px] font-semibold text-teal-800 dark:text-teal-300"
                >
                  Scanning...
                </span>
              </div>
              <p class="mt-2 text-xs font-semibold leading-snug text-slate-900 dark:text-slate-100">
                {{ sample.title }}
              </p>
            </div>
            <span class="truncate font-mono text-[10px] text-slate-600 dark:text-slate-400">
              {{ sample.filename }}
            </span>
          </button>
        </li>
      </ul>

      <form
        v-if="ocr.requiresPassword.value"
        class="ocr-severity-warning mt-4 flex flex-col gap-2.5 rounded-lg p-4 text-xs"
        @submit.prevent="handleSamplePasswordSubmit"
      >
        <label :for="samplePasswordInputId" class="font-semibold">
          This PDF sample is password protected. Enter the password to continue.
        </label>
        <div class="flex flex-wrap items-center gap-2">
          <input
            :id="samplePasswordInputId"
            ref="samplePasswordInputEl"
            v-model="pdfPassword"
            type="password"
            autocomplete="off"
            placeholder="PDF password"
            :aria-invalid="samplePasswordError ? 'true' : undefined"
            :aria-describedby="samplePasswordError ? samplePasswordErrorId : undefined"
            class="demo-control-input min-w-52 flex-1 px-3 py-1.5 text-xs"
          />
          <button
            type="submit"
            :disabled="pdfPassword.length === 0 || ocr.isScanning.value"
            class="ocr-focus-ring rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
          >
            Unlock PDF
          </button>
          <button
            type="button"
            class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
            @click="handleCancelSamplePassword"
          >
            Cancel
          </button>
        </div>
        <p
          v-if="samplePasswordError"
          :id="samplePasswordErrorId"
          role="alert"
          class="font-medium text-red-900 dark:text-red-200"
        >
          {{ samplePasswordError }}
        </p>
      </form>
    </section>

    <!-- Upload Dropzone + Quick Fill Contact Demo -->
    <div class="grid grid-cols-1 gap-5 lg:grid-cols-12">
      <div class="lg:col-span-8">
        <OcrDropzone
          v-model="selectedFiles"
          :driver="demoState.ocrDriver"
          :profile="selectedProfile"
          :capabilities="ocrCapabilities"
          @scanned="handleScanned"
          @error="handleScanError"
        />
      </div>

      <!-- Contact Quick Fill Demo Card -->
      <section
        aria-labelledby="quick-fill-heading"
        class="demo-workspace-surface flex flex-col justify-between gap-4 p-5 lg:col-span-4"
      >
        <div>
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
              <h2
                id="quick-fill-heading"
                class="text-sm font-semibold text-slate-900 dark:text-slate-50"
              >
                Quick fill contact card
              </h2>
              <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
                Scan a document into the <code class="font-mono">contact</code> target and hydrate these form inputs.
              </p>
            </div>
            <span
              v-if="quickFillProvenanceCount > 0"
              class="ocr-confidence-high rounded px-1.5 py-0.5 text-[11px] font-medium tabular-nums"
            >
              {{ quickFillProvenanceCount }} mapped
            </span>
          </div>

          <div class="mt-3 flex flex-wrap items-center gap-2">
            <OcrQuickFillButton
              target="contact"
              label="Scan to fill contact"
              :driver="demoState.ocrDriver"
              :profile="selectedProfile"
              :capabilities="ocrCapabilities"
              @filled="handleQuickFill"
            />
            <button
              v-if="quickFillNotice || quickFillProvenanceCount > 0"
              type="button"
              class="ocr-focus-ring rounded-lg border border-(--demo-control-border) px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
              @click="clearQuickFill"
            >
              Clear
            </button>
          </div>

          <p
            v-if="quickFillNotice"
            role="status"
            class="mt-2.5 rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1.5 text-xs text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-200"
          >
            {{ quickFillNotice }}
          </p>

          <div class="mt-4 flex flex-col gap-2.5">
            <div v-for="entry in quickFillEntries" :key="entry.key">
              <div class="flex items-center justify-between gap-2">
                <label
                  :for="`qf-${entry.key}`"
                  class="text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  {{ entry.label }}
                </label>
                <span
                  v-if="entry.confidence !== null"
                  class="font-mono text-[10px] tabular-nums text-slate-600 dark:text-slate-400"
                >
                  {{ Math.round(entry.confidence * 100) }}%
                </span>
              </div>
              <input
                :id="`qf-${entry.key}`"
                type="text"
                class="demo-control-input mt-1 w-full px-2.5 py-1.5 text-xs"
                :value="entry.value"
                :placeholder="`Not scanned yet`"
                @input="updateQuickFillField(entry.key, $event)"
              />
            </div>
          </div>
        </div>
      </section>
    </div>

    <!-- Pre-process & Redaction Canvas -->
    <section
      v-if="activePreviewUrl"
      ref="preprocessSectionEl"
      aria-labelledby="preprocess-heading"
      class="flex flex-col gap-3"
    >
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h2
            id="preprocess-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Pre-process &amp; redact
          </h2>
          <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
            Adjust dewarp handles, rotate, compare before/after profiles, or brush opaque redaction boxes.
          </p>
        </div>
        <button
          type="button"
          class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
          :aria-expanded="showPreprocess"
          @click="showPreprocess = !showPreprocess"
        >
          {{ showPreprocess ? 'Collapse canvas' : 'Expand canvas' }}
        </button>
      </div>

      <OcrPreprocessCanvas
        v-show="showPreprocess"
        :image-url="activePreviewUrl"
        :scan-id="activeScan?.scan_id ?? null"
        :page-number="activePage"
        :initial-profile="selectedProfile"
        :redaction-enabled="true"
        :baseline-confidence="activeScan?.result?.average_confidence ?? null"
        @apply="handlePreprocessApply"
        @redacted="handleRedacted"
      />
    </section>

    <!-- OCR Result Split View (Export TXT/MD/JSON/CSV/TSV/PDF + Save as Template) -->
    <section aria-labelledby="split-view-heading" class="flex flex-col gap-3">
      <div class="flex flex-wrap items-end justify-between gap-2">
        <div>
          <h2
            id="split-view-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Proofread &amp; export
          </h2>
          <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
            Review bounding-box confidence heatmaps, edit text inline, export to TXT, MD, JSON, CSV, TSV, or searchable PDF.
          </p>
        </div>
        <Link
          v-if="activeScan"
          href="/vault"
          class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-teal-800 hover:bg-teal-50 dark:text-teal-200 dark:hover:bg-teal-950/60"
        >
          Open Vault to save as template
        </Link>
      </div>

      <div
        v-if="reocrResultSummary"
        role="status"
        class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-teal-300 bg-teal-50 px-3.5 py-2 text-xs text-teal-950 dark:border-teal-700 dark:bg-teal-950/60 dark:text-teal-100"
      >
        <span class="min-w-0 truncate">
          <strong>Region re-OCR (p{{ reocrResultSummary.page }}):</strong>
          {{ reocrResultSummary.text.trim() || '(no text detected)' }}
          <span class="ml-1 font-mono tabular-nums opacity-85">
            {{ Math.round(reocrResultSummary.confidence * 100) }}% · {{ Math.round(reocrResultSummary.durationMs) }} ms · {{ reocrResultSummary.driver }}
          </span>
        </span>
        <button
          type="button"
          class="ocr-focus-ring rounded border border-(--demo-control-border) bg-(--demo-surface) px-2 py-0.5 font-medium text-slate-800 dark:text-slate-100"
          @click="reocrResultSummary = null"
        >
          Dismiss
        </button>
      </div>

      <p
        v-else-if="isReocringRegion"
        role="status"
        class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-3.5 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
      >
        Running region re-OCR...
      </p>

      <OcrResultSplitView
        :scan="activeScan"
        :editable="true"
        :show-heatmap="true"
        :active-page="activePage"
        @update:active-page="activePage = $event"
        @update:text="handleTextUpdate"
        @reocr-region="handleReocrRegion"
        @save-as-template="handleSaveAsTemplate"
        @export="handleExport"
      />
    </section>

    <!-- Opt-In AI Assist Panel — Strictly mounted ONLY when AI is enabled via capabilities -->
    <section
      v-if="isAiPanelVisible"
      aria-labelledby="ai-assist-heading"
      class="flex flex-col gap-3"
    >
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h2
            id="ai-assist-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Optional AI assist
          </h2>
          <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
            Active provider: <span class="font-medium">{{ activeAiProvider?.label ?? demoState.aiProvider }}</span>.
            Outbound calls require explicit consent and are recorded in Audit logs.
          </p>
        </div>
        <Link
          href="/audit-logs"
          class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
        >
          Inspect audit logs
        </Link>
      </div>

      <OcrAiAssistPanel
        :scan-id="activeScan?.scan_id ?? null"
        :ocr-text="activeScan?.result?.text ?? ''"
        :pii-findings="activeScan?.pii_findings ?? []"
        :capabilities="ocrCapabilities?.ai ?? null"
        :saved-prompts="savedPrompts"
        :diff-hunks="aiDiffHunks"
        :active-page="activePage"
        @apply-text="handleTextUpdate"
        @open-redaction="handleOpenRedaction"
      />
    </section>
  </div>
</template>
