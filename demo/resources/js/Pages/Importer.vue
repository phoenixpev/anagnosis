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
  ExportFormat,
  OcrProfile,
  OcrTemplateZone,
  OcrWord,
  ProvenanceEntry,
  ScanResponse,
  TargetCommitResponse,
  TemplateMatchResult,
  UndoCommitResponse,
} from '@phoenixpev/anagnosis'
import {
  OcrDropzone,
  OcrModelMapper,
  OcrPrivacyBadge,
  OcrResultSplitView,
  OcrTemplateMatchBanner,
} from '@phoenixpev/anagnosis/components'
import {
  computed,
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
  type DemoTemplateItem,
} from '@/types/demo'

defineOptions({ layout: DemoLayout })

const { targetKey = 'invoice', templates = [] } = defineProps<{
  targetKey?: string
  templates?: DemoTemplateItem[]
}>()

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)
const inertiaCapabilities = computed(() => page.props.capabilities)

const ocr = useOcr({
  prefix: DEFAULT_OCR_PREFIX,
  driver: demoState.value.ocrDriver,
  profile: (inertiaCapabilities.value.defaultProfile || 'balanced') as OcrProfile,
  targetKey,
})

const ocrCapabilities = shallowRef<CapabilitiesPayload | null>(null)
const selectedFiles = ref<File[]>([])
const activeScan = shallowRef<ScanResponse | null>(null)
const activePage = shallowRef(1)
const activeSampleId = shallowRef<string | null>(null)
const loadingSampleId = shallowRef<string | null>(null)
const showAllSamples = shallowRef(false)
const matchCleared = shallowRef(false)

const activeFieldPath = shallowRef<string | null>(null)
const activeFieldBbox = shallowRef<BoundingBox | null>(null)

const commitToast = shallowRef<TargetCommitResponse | null>(null)
const isUndoing = shallowRef(false)

const saveTemplateDrawerOpen = shallowRef(false)
const saveTemplateName = shallowRef('')
const isSavingTemplate = shallowRef(false)
const liveBoundProvenance = ref<Record<string, ProvenanceEntry>>({})
const pendingTemplateProvenance = ref<Record<string, ProvenanceEntry>>({})
const savedTemplateNotice = shallowRef<string | null>(null)

const localError = shallowRef<string | null>(null)
const statusMessage = shallowRef<string | null>(null)
const copiedHint = shallowRef(false)
const copyAnnouncement = shallowRef('')

const templateNameId = useId()
const mapperRef = useTemplateRef<InstanceType<typeof OcrModelMapper>>('mapperEl')

let sampleAbortController: AbortController | null = null
let revokeDownloadTimer: ReturnType<typeof setTimeout> | null = null
let pendingDownloadUrl: string | null = null
let copyResetTimer: ReturnType<typeof setTimeout> | null = null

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

const driverLocality = computed(() => getDriverLocality(demoState.value.ocrDriver))
const driverLabel = computed(() => getDriverLabel(demoState.value.ocrDriver))

const featuredInvoiceSamples = computed<DemoSampleItem[]>(() => {
  const all = demoState.value.samples
  const invoices = all.filter(
    (item) => item.category === 'invoice' || item.id.includes('acme-invoice'),
  )
  return invoices.length > 0 ? invoices : all.slice(0, 2)
})

const visibleSamples = computed<DemoSampleItem[]>(() =>
  showAllSamples.value ? demoState.value.samples : featuredInvoiceSamples.value,
)

const effectiveMatch = computed<TemplateMatchResult | null>(() => {
  if (matchCleared.value) {
    return null
  }
  return activeScan.value?.result?.template_match ?? null
})

watch(
  () => [demoState.value.ocrDriver, demoState.value.aiProvider] as const,
  () => {
    void ocr.refreshCapabilities().then((loaded) => {
      if (loaded !== null) {
        ocrCapabilities.value = loaded
      }
    })
  },
  { immediate: true },
)

async function loadSample(sample: DemoSampleItem, templateId?: string): Promise<void> {
  if (sampleAbortController !== null) {
    sampleAbortController.abort()
  }
  ocr.cancel()

  const controller = new AbortController()
  sampleAbortController = controller

  loadingSampleId.value = sample.id
  activeSampleId.value = sample.id
  localError.value = null
  matchCleared.value = false
  activeFieldBbox.value = null
  liveBoundProvenance.value = {}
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

    const file = new File([blob], sample.filename, { type: blob.type || sample.mimeType })
    selectedFiles.value = [file]

    statusMessage.value = `Scanning "${sample.title}" with ${driverLabel.value}...`
    const result = await ocr.upload(file, {
      driver: demoState.value.ocrDriver,
      profile: (inertiaCapabilities.value.defaultProfile || 'balanced') as OcrProfile,
      targetKey,
      fixtureKey: sample.id,
      templateId,
      syncToServer: demoState.value.ocrDriver === 'browser_wasm' ? false : undefined,
    })

    if (controller.signal.aborted) {
      return
    }

    if (result !== null) {
      activeScan.value = result
      activePage.value = 1
      const matchName = result.result?.template_match?.applied_template_name
      statusMessage.value = matchName
        ? `Loaded "${sample.title}" and auto-applied template "${matchName}".`
        : `Loaded "${sample.title}". Click any field's Map button, then click OCR words to bind them.`
    } else if (ocr.error.value !== null) {
      localError.value = ocr.error.value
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

function handleScanned(scan: ScanResponse): void {
  activeScan.value = scan
  activePage.value = 1
  matchCleared.value = false
  activeFieldBbox.value = null
  liveBoundProvenance.value = {}
  localError.value = null
  statusMessage.value = `Scanned "${scan.original_filename}". Select a field to bind words from the document.`
}

function handleScanError(message: string): void {
  localError.value = message
  statusMessage.value = null
}

async function handleChangeTemplate(templateId: string): Promise<void> {
  matchCleared.value = false
  const file = selectedFiles.value[0]
  if (file === undefined) {
    statusMessage.value = 'Load a document before switching templates.'
    return
  }

  localError.value = null
  statusMessage.value = 'Re-running scan with selected template...'
  const result = await ocr.upload(file, {
    driver: demoState.value.ocrDriver,
    profile: (inertiaCapabilities.value.defaultProfile || 'balanced') as OcrProfile,
    targetKey,
    fixtureKey: activeSampleId.value ?? undefined,
    templateId,
    syncToServer: demoState.value.ocrDriver === 'browser_wasm' ? false : undefined,
  })
  if (result !== null) {
    activeScan.value = result
    statusMessage.value = 'Template applied to invoice scan.'
  } else if (ocr.error.value !== null) {
    localError.value = ocr.error.value
    statusMessage.value = null
  }
}

function handleClearTemplate(): void {
  matchCleared.value = true
  statusMessage.value = 'Cleared active template match.'
}

function handleWordClick(word: OcrWord): void {
  activeFieldBbox.value = word.bbox
  if (activeFieldPath.value !== null) {
    mapperRef.value?.bindWord(word, 'replace', activePage.value)
    liveBoundProvenance.value = {
      ...liveBoundProvenance.value,
      [activeFieldPath.value]: {
        page: activePage.value,
        bbox: { ...word.bbox },
        raw_text: word.text.trim(),
        confidence: word.confidence ?? null,
        source: 'ocr',
        template_version: null,
      },
    }
    statusMessage.value = `Bound "${word.text}" to ${activeFieldPath.value}.`
  } else {
    statusMessage.value = `Selected "${word.text}". Choose "Map" next to a target field to bind words.`
  }
}

function handleFieldFocus(fieldPath: string | null, bbox: BoundingBox | null): void {
  activeFieldPath.value = fieldPath
  activeFieldBbox.value = bbox
}

function handleCommitted(result: TargetCommitResponse): void {
  commitToast.value = result
  localError.value = null
  statusMessage.value = `Committed ${result.model_summary ?? `invoice #${result.model_id}`}.`
}

function handleUndone(): void {
  commitToast.value = null
  statusMessage.value = 'Last invoice commit was undone.'
}

async function handleUndoFromToast(): Promise<void> {
  const token = commitToast.value?.undo_token
  if (!token) {
    return
  }

  isUndoing.value = true
  localError.value = null
  try {
    const { data } = await ocrFetchJson<UndoCommitResponse>(
      joinOcrUrl(DEFAULT_OCR_PREFIX, `/commits/${encodeURIComponent(token)}/undo`),
      { method: 'POST' },
    )
    if (data.undone) {
      commitToast.value = null
      statusMessage.value = data.message ?? 'Invoice commit undone.'
    } else {
      localError.value = data.message ?? 'Could not undo this commit.'
    }
  } catch (cause) {
    localError.value = cause instanceof Error ? cause.message : 'Undo request failed.'
  } finally {
    isUndoing.value = false
  }
}

function openSaveTemplateDrawer(provenance: Record<string, ProvenanceEntry>): void {
  pendingTemplateProvenance.value = provenance
  const baseName = activeScan.value?.original_filename.replace(/\.[^.]+$/, '') || 'invoice-layout'
  saveTemplateName.value = `Invoice template (${baseName})`
  savedTemplateNotice.value = null
  saveTemplateDrawerOpen.value = true
}

function handleSaveAsTemplateFromSplit(): void {
  openSaveTemplateDrawer({ ...liveBoundProvenance.value })
}

function handleSaveAsTemplateFromMapper(payload: {
  targetKey: string
  values: Record<string, unknown>
  provenance: Record<string, ProvenanceEntry>
}): void {
  liveBoundProvenance.value = { ...payload.provenance }
  openSaveTemplateDrawer({ ...payload.provenance })
}

function slugify(value: string): string {
  return (
    value
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '')
      .slice(0, 80) || 'invoice-template'
  )
}

async function handleConfirmSaveTemplate(): Promise<void> {
  const name = saveTemplateName.value.trim()
  if (name.length === 0) {
    localError.value = 'Enter a name for the template before saving.'
    return
  }

  isSavingTemplate.value = true
  localError.value = null
  savedTemplateNotice.value = null

  const zones: OcrTemplateZone[] = []
  for (const [fieldPath, entry] of Object.entries(pendingTemplateProvenance.value)) {
    if (entry.bbox === null) {
      continue
    }
    zones.push({
      id: `z_field_${fieldPath.replace(/[^a-z0-9_]/gi, '_')}`,
      type: 'field',
      key: fieldPath,
      label: fieldPath,
      page_target: entry.page || 1,
      bbox: entry.bbox,
      strategy: 'zone',
      target_field_path: fieldPath,
      transforms: [{ type: 'trim' }],
    })
  }

  const firstPage = activeScan.value?.result?.pages[0]
  const aspectRatio =
    firstPage && firstPage.height_px > 0
      ? Number((firstPage.width_px / firstPage.height_px).toFixed(4))
      : 0.707

  try {
    await ocrFetchJson(joinOcrUrl(DEFAULT_OCR_PREFIX, '/templates'), {
      method: 'POST',
      body: JSON.stringify({
        slug: slugify(name),
        name,
        description: 'Created from Invoice Importer field bindings.',
        target_key: targetKey,
        ocr_profile: inertiaCapabilities.value.defaultProfile || 'balanced',
        mode: 'standard',
        schema_version: 1,
        is_active: true,
        definition: {
          page_aspect_ratio: aspectRatio,
          expected_page_count: activeScan.value?.result?.pages.length ?? 1,
          zones,
        },
      }),
    })
    saveTemplateDrawerOpen.value = false
    savedTemplateNotice.value = `Saved "${name}" with ${zones.length} field zone${zones.length === 1 ? '' : 's'}.`
    statusMessage.value = savedTemplateNotice.value
    router.reload({ only: ['templates'] })
  } catch (cause) {
    localError.value =
      cause instanceof Error ? cause.message : 'Failed to save template from mapping.'
  } finally {
    isSavingTemplate.value = false
  }
}

async function handleExport(format: ExportFormat): Promise<void> {
  const scan = activeScan.value
  if (scan === null) {
    return
  }
  localError.value = null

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
    const safeBase = scan.original_filename.replace(/\.[^.]+$/, '') || 'invoice-scan'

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
  } catch (cause) {
    localError.value =
      cause instanceof Error ? cause.message : `Export to ${format.toUpperCase()} failed.`
  }
}

async function copyBadDateSample(): Promise<void> {
  try {
    await navigator.clipboard.writeText('O1/12/2026')
    copiedHint.value = true
    copyAnnouncement.value = 'Copied invalid date sample O1/12/2026 to clipboard.'
    if (copyResetTimer !== null) {
      clearTimeout(copyResetTimer)
    }
    copyResetTimer = setTimeout(() => {
      copiedHint.value = false
      copyAnnouncement.value = ''
      copyResetTimer = null
    }, 2000)
  } catch {
    copyAnnouncement.value = 'Clipboard unavailable. Example invalid date: O1/12/2026.'
    statusMessage.value = 'Example invalid date: O1/12/2026 (letter O instead of zero).'
  }
}

onBeforeUnmount(() => {
  sampleAbortController?.abort()
  sampleAbortController = null
  revokeDownloadUrl()
  if (copyResetTimer !== null) {
    clearTimeout(copyResetTimer)
    copyResetTimer = null
  }
  ocr.cancel()
})
</script>

<template>
  <Head title="Structured model importer" />

  <div class="flex flex-col gap-6">
    <!-- Header -->
    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-(--demo-border) pb-5">
      <div class="max-w-2xl">
        <div class="flex flex-wrap items-center gap-2.5">
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            Structured model importer
          </h1>
          <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
            Workspace C · Tier 3
          </span>
          <OcrPrivacyBadge :driver-locality="driverLocality" :compact="true" />
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Bind OCR spans to the <code class="font-mono text-xs">invoice</code> target, resolve scoped relations,
          run two-phase validation, commit transactionally, and undo within the active window.
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <Link
          href="/vault"
          class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
        >
          Manage templates
        </Link>
        <Link
          href="/records"
          class="ocr-focus-ring inline-flex items-center rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
        >
          View Records
        </Link>
      </div>
    </header>

    <!-- Live Commit Toast + Errors + Status -->
    <div aria-live="polite" class="flex flex-col gap-2">
      <div
        v-if="commitToast"
        role="status"
        class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm text-emerald-950 dark:border-emerald-700 dark:bg-emerald-950/70 dark:text-emerald-100"
      >
        <div class="flex flex-wrap items-center gap-2">
          <span class="font-semibold">
            Saved {{ commitToast.model_summary ?? `invoice #${commitToast.model_id}` }}
          </span>
          <span class="font-mono text-xs opacity-80">ID: {{ commitToast.model_id }}</span>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <Link
            href="/records"
            class="ocr-focus-ring rounded-md bg-emerald-800 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-900 dark:bg-emerald-400 dark:text-slate-950 dark:hover:bg-emerald-300"
          >
            Inspect in Records
          </Link>
          <button
            v-if="commitToast.undo_token"
            type="button"
            :disabled="isUndoing"
            class="ocr-focus-ring rounded-md border border-emerald-700 bg-white/80 px-3 py-1.5 text-xs font-semibold text-emerald-900 hover:bg-white disabled:opacity-60 dark:border-emerald-400 dark:bg-emerald-950 dark:text-emerald-100"
            @click="handleUndoFromToast"
          >
            {{ isUndoing ? 'Undoing...' : 'Undo commit' }}
          </button>
          <button
            type="button"
            aria-label="Dismiss commit notification"
            class="ocr-focus-ring rounded px-2 py-1 text-xs underline underline-offset-2"
            @click="commitToast = null"
          >
            Dismiss
          </button>
        </div>
      </div>

      <div
        v-if="savedTemplateNotice"
        role="status"
        class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-teal-300 bg-teal-50 px-4 py-2.5 text-xs text-teal-950 dark:border-teal-700 dark:bg-teal-950/60 dark:text-teal-100"
      >
        <span>{{ savedTemplateNotice }}</span>
        <Link href="/vault" class="ocr-focus-ring font-semibold underline underline-offset-2">
          Open in Vault
        </Link>
      </div>

      <div
        v-if="localError"
        role="alert"
        class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-sm text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
      >
        <span>{{ localError }}</span>
        <button
          type="button"
          class="ocr-focus-ring rounded px-2 py-0.5 text-xs font-medium underline underline-offset-2"
          @click="localError = null"
        >
          Dismiss
        </button>
      </div>

      <p
        v-if="statusMessage"
        role="status"
        class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-4 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
      >
        {{ statusMessage }}
      </p>
    </div>

    <!-- 1-Click Acme Invoice #1 & #2 Sample Loader -->
    <section aria-labelledby="importer-samples-heading" class="demo-workspace-surface p-5">
      <div class="flex flex-wrap items-center justify-between gap-2 border-b border-(--demo-border) pb-3">
        <div>
          <h2
            id="importer-samples-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Load Acme invoice sample
          </h2>
          <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
            Load Invoice #1 to map and commit, save as template, then load tilted Invoice #2 to test offline shift-aligned matching.
          </p>
        </div>

        <button
          v-if="demoState.samples.length > featuredInvoiceSamples.length"
          type="button"
          class="ocr-focus-ring rounded-lg border border-(--demo-border) px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
          @click="showAllSamples = !showAllSamples"
        >
          {{ showAllSamples ? 'Show invoice samples' : `Show all ${demoState.sampleCount}` }}
        </button>
      </div>

      <ul class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
        <li v-for="sample in visibleSamples" :key="sample.id" class="flex">
          <button
            type="button"
            :disabled="loadingSampleId !== null"
            :aria-busy="loadingSampleId === sample.id"
            class="ocr-focus-ring flex w-full flex-col justify-between gap-2 rounded-lg border p-3.5 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-60"
            :class="
              activeSampleId === sample.id
                ? 'border-teal-700 bg-teal-50/70 dark:border-teal-400 dark:bg-teal-950/50'
                : 'border-(--demo-border) bg-(--demo-surface-inset) hover:border-(--demo-border-strong) hover:bg-(--demo-surface)'
            "
            @click="loadSample(sample)"
          >
            <div>
              <div class="flex items-center justify-between gap-2">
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
              <p class="mt-2 text-sm font-semibold text-slate-900 dark:text-slate-50">
                {{ sample.title }}
              </p>
              <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
                {{ sample.description }}
              </p>
            </div>
            <span class="truncate font-mono text-[11px] text-slate-600 dark:text-slate-400">
              {{ sample.filename }}
            </span>
          </button>
        </li>
      </ul>
    </section>

    <!-- Upload Dropzone -->
    <OcrDropzone
      v-model="selectedFiles"
      :target-key="targetKey"
      :driver="demoState.ocrDriver"
      :capabilities="ocrCapabilities"
      @scanned="handleScanned"
      @error="handleScanError"
    />

    <!-- Template Match Banner -->
    <OcrTemplateMatchBanner
      v-if="activeScan"
      :match="effectiveMatch"
      :templates="templates"
      :driver-locality="driverLocality"
      @change-template="handleChangeTemplate"
      @clear-template="handleClearTemplate"
    />

    <!-- Hard Error & Soft Warning Validation Demo Guide -->
    <section
      aria-label="Validation edge-case demos"
      class="demo-workspace-surface grid grid-cols-1 gap-4 p-4 md:grid-cols-2"
    >
      <div class="ocr-severity-error flex flex-col justify-between gap-2 rounded-lg p-3.5 text-xs">
        <div>
          <p class="font-semibold">Hard error demo (blocks commit)</p>
          <p class="mt-1 leading-relaxed">
            Paste <code class="font-mono font-semibold">O1/12/2026</code> (letter O instead of zero) into
            <strong>Issued At</strong> and blur the field to trigger a Phase 1 parse error and
            <kbd class="rounded border border-current/30 px-1 py-0.5 font-mono text-[10px]">Alt+N</kbd> jump bar.
          </p>
        </div>
        <button
          type="button"
          class="ocr-focus-ring w-fit rounded-md border border-current/30 bg-white/75 px-2.5 py-1 font-medium text-red-900 hover:bg-white dark:bg-red-950/60 dark:text-red-100"
          @click="copyBadDateSample"
        >
          {{ copiedHint ? 'Copied O1/12/2026' : 'Copy invalid date sample' }}
        </button>
        <span class="sr-only" aria-live="polite" aria-atomic="true">
          {{ copyAnnouncement }}
        </span>
      </div>

      <div class="ocr-severity-warning flex flex-col justify-between gap-2 rounded-lg p-3.5 text-xs">
        <div>
          <p class="font-semibold">Soft warning demo (acknowledge to commit)</p>
          <p class="mt-1 leading-relaxed">
            Adjust <strong>Total Amount</strong> so it differs from the summed <strong>Line Items</strong>.
            Validation returns an amber <code class="font-mono">math_mismatch</code> warning that disables Commit until acknowledged.
          </p>
        </div>
        <span class="font-medium opacity-90">
          Server authority enforces both rules on validate &amp; commit.
        </span>
      </div>
    </section>

    <!-- Save-as-Template Quick Panel -->
    <section
      v-if="saveTemplateDrawerOpen"
      aria-label="Save mapping as template"
      class="demo-workspace-surface flex flex-col gap-3 p-4"
    >
      <div class="flex flex-wrap items-center justify-between gap-2">
        <label :for="templateNameId" class="text-sm font-semibold text-slate-900 dark:text-slate-50">
          Save current field bindings as template
        </label>
        <span class="text-xs tabular-nums text-slate-600 dark:text-slate-400">
          {{ Object.keys(pendingTemplateProvenance).length }} bound field{{ Object.keys(pendingTemplateProvenance).length === 1 ? '' : 's' }}
        </span>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <input
          :id="templateNameId"
          v-model="saveTemplateName"
          type="text"
          class="demo-control-input min-w-60 flex-1 px-3 py-1.5 text-xs"
          placeholder="Acme Standard Invoice"
        />
        <button
          type="button"
          :disabled="isSavingTemplate"
          class="ocr-focus-ring rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-60 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
          @click="handleConfirmSaveTemplate"
        >
          {{ isSavingTemplate ? 'Saving...' : 'Save template' }}
        </button>
        <button
          type="button"
          class="ocr-focus-ring rounded-lg border border-(--demo-border) px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
          @click="saveTemplateDrawerOpen = false"
        >
          Cancel
        </button>
      </div>
    </section>

    <!-- Split Workspace: OCR Result Split View + Model Mapper -->
    <section aria-label="Invoice mapping split workspace" class="grid grid-cols-1 gap-5 xl:grid-cols-12">
      <div class="min-w-0 xl:col-span-7">
        <OcrResultSplitView
          :scan="activeScan"
          :editable="true"
          :show-heatmap="true"
          :active-page="activePage"
          :active-field-bbox="activeFieldBbox"
          @update:active-page="activePage = $event"
          @word-click="handleWordClick"
          @save-as-template="handleSaveAsTemplateFromSplit"
          @export="handleExport"
        />
      </div>

      <div class="importer-mapper-shell min-w-0 xl:col-span-5">
        <OcrModelMapper
          ref="mapperEl"
          :scan="activeScan"
          :target-key="targetKey"
          @committed="handleCommitted"
          @undone="handleUndone"
          @save-as-template="handleSaveAsTemplateFromMapper"
          @field-focus="handleFieldFocus"
        />
      </div>
    </section>
  </div>
</template>

<style scoped>
/* Hide the mapper's internal undo bar because Importer renders the single top commit/undo banner. */
.importer-mapper-shell :deep(.ocr-mapper-undo-toast) {
  display: none;
}
</style>
