<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3'
import {
  DEFAULT_OCR_PREFIX,
  OcrApiError,
  isAbortError,
  joinOcrUrl,
  ocrFetch,
  ocrFetchJson,
  renderPdfToPreviewUrls,
  revokePreviewUrls,
  useOcr,
} from '@phoenixpev/anagnosis'
import type {
  BoundingBox,
  CapabilitiesPayload,
  DriftSuggestedPatch,
  OcrProfile,
  OcrTemplateData,
  OcrTemplateVariantData,
  OcrWarning,
  ScanResponse,
  TemplateDriftReport,
  TemplateMatchResult,
  TemplateSimulationReport,
} from '@phoenixpev/anagnosis'
import {
  OcrAiConsentModal,
  OcrDropzone,
  OcrPrivacyBadge,
  OcrTemplateBuilder,
  OcrTemplateMatchBanner,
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
  type DemoTemplateItem,
} from '@/types/demo'

defineOptions({ layout: DemoLayout })

const { templates = [] } = defineProps<{
  templates?: DemoTemplateItem[]
}>()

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
const activeSampleId = shallowRef<string | null>(null)
const loadingSampleId = shallowRef<string | null>(null)
const showAllSamples = shallowRef(false)

const templateList = ref<DemoTemplateItem[]>([...templates])
const editingTemplate = shallowRef<OcrTemplateData | null>(null)
const matchCleared = shallowRef(false)
const deletingTemplateKey = shallowRef<string | null>(null)
const busyTemplateKey = shallowRef<string | null>(null)

const importDrawerOpen = shallowRef(false)
const importPackText = shallowRef('')
const isImporting = shallowRef(false)
const importErrors = ref<string[]>([])
const importWarnings = ref<OcrWarning[]>([])

interface PdfRedactionResponse {
  scan_id: string
  redacted_preview_url: string | null
  verified: boolean
  redacted_box_count: number
  stripped_operator_count: number
  removed_annotation_count: number
  remaining_glyph_count: number
}

const isRedacting = shallowRef(false)
const redactedPreviewUrl = shallowRef<string | null>(null)
const redactedVerified = shallowRef(false)
const redactedBoxCount = shallowRef(0)

const isPdfRedacting = shallowRef(false)
const pdfRedactResult = shallowRef<PdfRedactionResponse | null>(null)
const existingRedactedPdfUrl = shallowRef<string | null>(null)
const pdfRedactError = shallowRef<string | null>(null)

const templateVariants = ref<OcrTemplateVariantData[]>([])
const templateDriftReport = shallowRef<TemplateDriftReport | null>(null)
const isDraftingTemplate = shallowRef(false)
const draftConsentOpen = shallowRef(false)
const draftPseudonymizePii = shallowRef(false)

const statusMessage = shallowRef<string | null>(null)
const localError = shallowRef<string | null>(null)

const packInputId = useId()
const builderSectionRef = useTemplateRef<HTMLElement>('builderSectionEl')
const redactionSectionRef = useTemplateRef<HTMLElement>('redactionSectionEl')
const packFileInputRef = useTemplateRef<HTMLInputElement>('packFileInputEl')
const deleteTriggerRefs = new Map<string, HTMLButtonElement>()
const deleteConfirmRefs = new Map<string, HTMLButtonElement>()

let sampleAbortController: AbortController | null = null
let pdfPreviewAbortController: AbortController | null = null
let pdfPreviewRequestSeq = 0
let revokeManagedPdfPreviews: (() => void) | null = null
let redactAbortController: AbortController | null = null
let pdfRedactAbortController: AbortController | null = null
let draftAbortController: AbortController | null = null
let variantCreateAbortController: AbortController | null = null
const variantDeleteAbortControllers = new Map<string, AbortController>()
let revokeDownloadTimer: ReturnType<typeof setTimeout> | null = null
let pendingDownloadUrl: string | null = null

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

const driverLocality = computed(() => getDriverLocality(demoState.value.ocrDriver))
const driverLabel = computed(() => getDriverLabel(demoState.value.ocrDriver))

const featuredSamples = computed<DemoSampleItem[]>(() => {
  const all = demoState.value.samples
  const prioritized = all.filter(
    (s) =>
      s.id.includes('utility') ||
      s.id.includes('pii') ||
      s.mimeType === 'application/pdf',
  )
  return prioritized.length > 0 ? prioritized : all.slice(0, 4)
})

const visibleSamples = computed<DemoSampleItem[]>(() =>
  showAllSamples.value ? demoState.value.samples : featuredSamples.value,
)

const effectiveMatch = computed<TemplateMatchResult | null>(() => {
  if (matchCleared.value) {
    return null
  }
  return activeScan.value?.result?.template_match ?? null
})

const activePiiFindings = computed(() => activeScan.value?.pii_findings ?? [])

const isAiDraftEnabled = computed<boolean>(
  () => inertiaCapabilities.value.aiEnabled && ocrCapabilities.value?.ai.enabled === true,
)

function isPdfScan(scan: ScanResponse, source?: Blob | string): boolean {
  const candidate = source ?? selectedFiles.value[0]
  if (candidate instanceof Blob) {
    const mime = candidate.type.toLowerCase()
    if (mime === 'application/pdf' || mime.startsWith('application/pdf;')) {
      return true
    }
  } else if (typeof candidate === 'string' && candidate.toLowerCase().endsWith('.pdf')) {
    return true
  }
  return scan.original_filename.toLowerCase().endsWith('.pdf')
}

function clearManagedPdfPreviews(): void {
  pdfPreviewRequestSeq += 1
  pdfPreviewAbortController?.abort()
  pdfPreviewAbortController = null
  if (revokeManagedPdfPreviews !== null) {
    revokeManagedPdfPreviews()
    revokeManagedPdfPreviews = null
  }
}

function collectNonEmptyPreviewUrls(
  previewUrls: Readonly<Record<string, string>>,
): Record<string, string> {
  const nonEmpty: Record<string, string> = {}
  for (const [key, url] of Object.entries(previewUrls)) {
    if (typeof url === 'string' && url.trim().length > 0) {
      nonEmpty[key] = url
    }
  }
  return nonEmpty
}

function hasMissingPagePreview(scan: ScanResponse): boolean {
  const pages = scan.result?.pages ?? []
  const pageNumbers = pages.length > 0 ? pages.map((pg) => pg.page_number) : [1]
  return pageNumbers.some((pageNumber) => {
    const url = scan.preview_urls[String(pageNumber)]
    return typeof url !== 'string' || url.trim().length === 0
  })
}

async function ensurePdfPreviews(
  scan: ScanResponse,
  pdfSource: Blob | ArrayBuffer | string,
  requestSeq: number,
  password?: string,
): Promise<void> {
  if (!hasMissingPagePreview(scan)) {
    return
  }

  pdfPreviewAbortController?.abort()
  const controller = new AbortController()
  pdfPreviewAbortController = controller
  const signal = controller.signal

  try {
    let sourceBytes: Blob | ArrayBuffer
    if (typeof pdfSource === 'string') {
      const response = await fetch(pdfSource, {
        credentials: 'same-origin',
        signal,
      })
      if (!response.ok) {
        return
      }
      sourceBytes = await response.arrayBuffer()
    } else {
      sourceBytes = pdfSource
    }

    if (
      signal.aborted ||
      requestSeq !== pdfPreviewRequestSeq ||
      activeScan.value?.scan_id !== scan.scan_id
    ) {
      return
    }

    const rendered = await renderPdfToPreviewUrls(sourceBytes, {
      scale: 1.5,
      maxPages: 50,
      signal,
      ...(password !== undefined ? { password } : {}),
    })

    if (
      signal.aborted ||
      requestSeq !== pdfPreviewRequestSeq ||
      activeScan.value?.scan_id !== scan.scan_id
    ) {
      rendered.revoke()
      return
    }

    const currentScan = activeScan.value
    if (currentScan === null) {
      rendered.revoke()
      return
    }

    const existingNonEmptyServerUrls = collectNonEmptyPreviewUrls(currentScan.preview_urls)
    const mergedPreviewUrls: Record<string, string> = {
      ...rendered.previewUrls,
      ...existingNonEmptyServerUrls,
    }

    const unusedRenderedUrls: string[] = []
    for (const [pageKey, renderedUrl] of Object.entries(rendered.previewUrls)) {
      if (existingNonEmptyServerUrls[pageKey] !== undefined) {
        unusedRenderedUrls.push(renderedUrl)
      }
    }

    if (unusedRenderedUrls.length === Object.keys(rendered.previewUrls).length) {
      rendered.revoke()
      return
    }

    if (unusedRenderedUrls.length > 0) {
      revokePreviewUrls(unusedRenderedUrls)
    }

    if (revokeManagedPdfPreviews !== null) {
      revokeManagedPdfPreviews()
    }
    revokeManagedPdfPreviews = rendered.revoke

    activeScan.value = {
      ...currentScan,
      preview_urls: mergedPreviewUrls,
    }
  } catch (cause) {
    if (isAbortError(cause) || signal.aborted) {
      return
    }
    // Keep OCR scan text usable even if optional client-side PDF rendering fails.
  } finally {
    if (pdfPreviewAbortController === controller) {
      pdfPreviewAbortController = null
    }
  }
}

function applyExistingRedactedUrls(scan: ScanResponse): void {
  const pageEntry = Object.entries(scan.redacted_preview_urls).find(
    ([key, url]) => key !== 'document' && url.length > 0,
  )
  const documentUrl = scan.redacted_preview_urls['document'] ?? null
  if (isPdfScan(scan)) {
    redactedPreviewUrl.value = pageEntry?.[1] ?? null
    existingRedactedPdfUrl.value = pageEntry === undefined ? documentUrl : null
    return
  }
  redactedPreviewUrl.value = pageEntry?.[1] ?? documentUrl
  existingRedactedPdfUrl.value = null
}

function abortVariantMutations(): void {
  variantCreateAbortController?.abort()
  variantCreateAbortController = null
  for (const controller of variantDeleteAbortControllers.values()) {
    controller.abort()
  }
  variantDeleteAbortControllers.clear()
}

const isActiveScanPdf = computed<boolean>(() => {
  const scan = activeScan.value
  return scan !== null && isPdfScan(scan)
})

const verifiedPdfResult = computed<PdfRedactionResponse | null>(() => {
  const result = pdfRedactResult.value
  if (result === null || !result.verified || result.remaining_glyph_count !== 0) {
    return null
  }
  return result
})

const activeRedactedPdfUrl = computed<string | null>(
  () => verifiedPdfResult.value?.redacted_preview_url ?? existingRedactedPdfUrl.value,
)

const redactedPdfDownloadName = computed<string>(() => {
  const baseName =
    activeScan.value?.original_filename.replace(/\.pdf$/i, '').trim() || 'document'
  return `${baseName}-redacted.pdf`
})

const draftPayloadPreview = computed<string>(() => activeScan.value?.result?.text ?? '')

const draftPayloadBytes = computed<number>(() => {
  const text = draftPayloadPreview.value
  if (text.length === 0) {
    return 0
  }
  return new TextEncoder().encode(text).length
})

const draftEstimatedTokens = computed<number>(() => Math.ceil(draftPayloadBytes.value / 4))

const redactionCandidateBoxes = computed<
  Array<{ page: number; bbox: BoundingBox; label: string; fill_color: string }>
>(() => {
  const boxes: Array<{ page: number; bbox: BoundingBox; label: string; fill_color: string }> = []
  const scan = activeScan.value

  const sourceTemplate =
    editingTemplate.value ??
    templateList.value.find((tpl) => tpl.id === effectiveMatch.value?.applied_template_id) ??
    null

  if (sourceTemplate !== null) {
    for (const zone of sourceTemplate.definition.zones) {
      if (zone.type === 'redaction' && zone.bbox.w >= 0.001 && zone.bbox.h >= 0.001) {
        const pageNumber = typeof zone.page_target === 'number' ? zone.page_target : 1
        boxes.push({
          page: pageNumber,
          bbox: zone.bbox,
          label: zone.label || 'Template redaction',
          fill_color: '#000000',
        })
      }
    }
  }

  if (scan !== null) {
    for (const finding of scan.pii_findings) {
      if (finding.bbox !== null && finding.bbox.w >= 0.001 && finding.bbox.h >= 0.001) {
        boxes.push({
          page: finding.page || 1,
          bbox: finding.bbox,
          label: `PII: ${finding.type}`,
          fill_color: '#000000',
        })
      }
    }
  }

  return boxes
})

watch(
  () => templates,
  (next) => {
    templateList.value = [...next]
  },
)

watch(
  () => [demoState.value.ocrDriver, demoState.value.aiProvider] as const,
  ([reqDriver, reqProvider]) => {
    void ocr.refreshCapabilities().then((loaded) => {
      if (
        loaded !== null &&
        demoState.value.ocrDriver === reqDriver &&
        demoState.value.aiProvider === reqProvider
      ) {
        ocrCapabilities.value = loaded
        draftPseudonymizePii.value = loaded.ai.pseudonymize_pii_default
      }
    })
  },
  { immediate: true },
)

watch(
  () => editingTemplate.value?.id ?? null,
  (templateId, _prevId, onCleanup) => {
    templateVariants.value = []
    templateDriftReport.value = null
    if (!templateId) {
      return
    }

    const controller = new AbortController()
    let active = true
    onCleanup(() => {
      active = false
      controller.abort()
      abortVariantMutations()
    })

    const encodedId = encodeURIComponent(templateId)

    void ocrFetchJson<{ data?: OcrTemplateVariantData[] }>(
      joinOcrUrl(DEFAULT_OCR_PREFIX, `/templates/${encodedId}/variants`),
      { method: 'GET', signal: controller.signal },
    )
      .then(({ data }) => {
        if (active && Array.isArray(data.data)) {
          templateVariants.value = data.data
        }
      })
      .catch(() => {
        // Optional v1.1 variants table may not be migrated in Tier 2 json-file mode.
      })

    void ocrFetchJson<TemplateDriftReport>(
      joinOcrUrl(DEFAULT_OCR_PREFIX, `/templates/${encodedId}/drift`),
      { method: 'GET', signal: controller.signal },
    )
      .then(({ data }) => {
        if (active && data !== null && typeof data === 'object' && Array.isArray(data.zones)) {
          templateDriftReport.value = data
        }
      })
      .catch(() => {
        // Optional drift telemetry may be unavailable before records accumulate.
      })
  },
)

function templateKey(tpl: DemoTemplateItem): string {
  return tpl.id ?? tpl.slug
}

function setDeleteTriggerRef(key: string, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    deleteTriggerRefs.set(key, el)
  } else {
    deleteTriggerRefs.delete(key)
  }
}

function setDeleteConfirmRef(key: string, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    deleteConfirmRefs.set(key, el)
  } else {
    deleteConfirmRefs.delete(key)
  }
}

function requestDeleteTemplate(tpl: DemoTemplateItem): void {
  const key = templateKey(tpl)
  deletingTemplateKey.value = key
  void nextTick(() => {
    deleteConfirmRefs.get(key)?.focus()
  })
}

function cancelDeleteTemplate(tpl: DemoTemplateItem): void {
  const key = templateKey(tpl)
  deletingTemplateKey.value = null
  void nextTick(() => {
    deleteTriggerRefs.get(key)?.focus()
  })
}

async function loadSample(sample: DemoSampleItem, templateId?: string): Promise<void> {
  if (sampleAbortController !== null) {
    sampleAbortController.abort()
  }
  redactAbortController?.abort()
  redactAbortController = null
  isRedacting.value = false
  pdfRedactAbortController?.abort()
  pdfRedactAbortController = null
  isPdfRedacting.value = false
  draftAbortController?.abort()
  draftAbortController = null
  isDraftingTemplate.value = false
  draftConsentOpen.value = false
  ocr.cancel()

  const controller = new AbortController()
  sampleAbortController = controller

  loadingSampleId.value = sample.id
  activeSampleId.value = sample.id
  localError.value = null
  matchCleared.value = false
  redactedPreviewUrl.value = null
  redactedVerified.value = false
  redactedBoxCount.value = 0
  pdfRedactResult.value = null
  existingRedactedPdfUrl.value = null
  pdfRedactError.value = null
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
      fixtureKey: sample.id,
      templateId,
      syncToServer: demoState.value.ocrDriver === 'browser_wasm' ? false : undefined,
    })

    if (controller.signal.aborted) {
      return
    }

    if (result !== null) {
      clearManagedPdfPreviews()
      activeScan.value = result
      applyExistingRedactedUrls(result)
      const matchName = result.result?.template_match?.applied_template_name
      statusMessage.value = matchName
        ? `Matched template "${matchName}" on "${sample.title}".`
        : `Scanned "${sample.title}". Draw zones below or select a template.`
      if (isPdfScan(result, file)) {
        void ensurePdfPreviews(result, file, pdfPreviewRequestSeq)
      }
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
  sampleAbortController?.abort()
  sampleAbortController = null
  loadingSampleId.value = null
  ocr.cancel()
  redactAbortController?.abort()
  redactAbortController = null
  isRedacting.value = false
  pdfRedactAbortController?.abort()
  pdfRedactAbortController = null
  isPdfRedacting.value = false
  draftAbortController?.abort()
  draftAbortController = null
  isDraftingTemplate.value = false
  draftConsentOpen.value = false
  clearManagedPdfPreviews()
  activeScan.value = scan
  matchCleared.value = false
  localError.value = null
  redactedVerified.value = false
  redactedBoxCount.value = 0
  pdfRedactResult.value = null
  existingRedactedPdfUrl.value = null
  pdfRedactError.value = null
  applyExistingRedactedUrls(scan)
  statusMessage.value = `Scanned "${scan.original_filename}".`
  const uploadedFile = selectedFiles.value[0]
  if (uploadedFile !== undefined && isPdfScan(scan, uploadedFile)) {
    void ensurePdfPreviews(scan, uploadedFile, pdfPreviewRequestSeq)
  }
}

function handleScanError(message: string): void {
  localError.value = message
  statusMessage.value = null
}

async function handleChangeTemplate(templateId: string): Promise<void> {
  matchCleared.value = false
  const found = templateList.value.find(
    (tpl) => tpl.id === templateId || tpl.slug === templateId,
  )
  if (found !== undefined) {
    editingTemplate.value = found
  }

  const file = selectedFiles.value[0]
  if (file === undefined) {
    statusMessage.value = `Loaded template "${found?.name ?? templateId}" into the builder. Load a document to apply it.`
    return
  }

  localError.value = null
  statusMessage.value = `Re-running scan with template "${found?.name ?? templateId}"...`
  const result = await ocr.upload(file, {
    driver: demoState.value.ocrDriver,
    profile: found?.ocr_profile ?? ((inertiaCapabilities.value.defaultProfile || 'balanced') as OcrProfile),
    fixtureKey: activeSampleId.value ?? undefined,
    templateId,
    syncToServer: demoState.value.ocrDriver === 'browser_wasm' ? false : undefined,
  })
  if (result !== null) {
    clearManagedPdfPreviews()
    activeScan.value = result
    statusMessage.value = `Applied template "${found?.name ?? templateId}".`
    if (isPdfScan(result, file)) {
      void ensurePdfPreviews(result, file, pdfPreviewRequestSeq)
    }
  } else if (ocr.error.value !== null) {
    localError.value = ocr.error.value
    statusMessage.value = null
  }
}

function handleClearTemplate(): void {
  matchCleared.value = true
  statusMessage.value = 'Cleared active template match for this view.'
}

function handleScrollToBuilder(): void {
  void nextTick(() => {
    builderSectionRef.value?.scrollIntoView({
      behavior: preferredScrollBehavior(),
      block: 'start',
    })
  })
}

function loadTemplateIntoBuilder(tpl: DemoTemplateItem): void {
  editingTemplate.value = tpl
  statusMessage.value = `Loaded "${tpl.name}" (v${tpl.version}) into the builder.`
  handleScrollToBuilder()
}

function handleTemplateSaved(saved: OcrTemplateData): void {
  const key = templateKey(saved)
  const existingIndex = templateList.value.findIndex(
    (tpl) => templateKey(tpl) === key || tpl.slug === saved.slug,
  )
  if (existingIndex >= 0) {
    const next = [...templateList.value]
    next[existingIndex] = saved
    templateList.value = next
  } else {
    templateList.value = [saved, ...templateList.value]
  }
  editingTemplate.value = saved
  localError.value = null
  statusMessage.value = `Saved template "${saved.name}" (v${saved.version}).`
}

function handleTemplateSimulated(report: TemplateSimulationReport): void {
  const tested = report.snapshot_count ?? report.tested_count
  statusMessage.value = `Simulation completed across ${tested} snapshot${tested === 1 ? '' : 's'}.`
}

function handleApplyDriftPatch(patch: DriftSuggestedPatch): void {
  statusMessage.value = `Applied suggested drift bounds to zone "${patch.zone_id}". Save the template to persist.`
}

async function handleCreateVariant(label: string): Promise<void> {
  const tplId = editingTemplate.value?.id
  if (!tplId) {
    localError.value = 'Save the template before creating a variant.'
    return
  }

  variantCreateAbortController?.abort()
  const controller = new AbortController()
  variantCreateAbortController = controller
  localError.value = null

  try {
    const { data } = await ocrFetchJson<OcrTemplateVariantData>(
      joinOcrUrl(DEFAULT_OCR_PREFIX, `/templates/${encodeURIComponent(tplId)}/variants`),
      {
        method: 'POST',
        signal: controller.signal,
        body: JSON.stringify({
          label,
          definition: editingTemplate.value?.definition ?? { zones: [] },
        }),
      },
    )
    if (controller.signal.aborted || editingTemplate.value?.id !== tplId) {
      return
    }
    templateVariants.value = [...templateVariants.value, data]
    statusMessage.value = `Created template variant "${data.label}".`
  } catch (cause) {
    if (isAbortError(cause) || controller.signal.aborted || editingTemplate.value?.id !== tplId) {
      return
    }
    localError.value =
      cause instanceof Error ? cause.message : 'Unable to create template variant.'
  } finally {
    if (variantCreateAbortController === controller) {
      variantCreateAbortController = null
    }
  }
}

async function handleDeleteVariant(variantId: string): Promise<void> {
  const tplId = editingTemplate.value?.id
  if (!tplId || variantDeleteAbortControllers.has(variantId)) {
    return
  }

  const controller = new AbortController()
  variantDeleteAbortControllers.set(variantId, controller)
  localError.value = null

  try {
    await ocrFetch(
      joinOcrUrl(
        DEFAULT_OCR_PREFIX,
        `/templates/${encodeURIComponent(tplId)}/variants/${encodeURIComponent(variantId)}`,
      ),
      { method: 'DELETE', signal: controller.signal },
    )
    if (controller.signal.aborted || editingTemplate.value?.id !== tplId) {
      return
    }
    templateVariants.value = templateVariants.value.filter((item) => item.id !== variantId)
    statusMessage.value = 'Deleted template variant.'
  } catch (cause) {
    if (isAbortError(cause) || controller.signal.aborted || editingTemplate.value?.id !== tplId) {
      return
    }
    localError.value =
      cause instanceof Error ? cause.message : 'Unable to delete template variant.'
  } finally {
    if (variantDeleteAbortControllers.get(variantId) === controller) {
      variantDeleteAbortControllers.delete(variantId)
    }
  }
}

async function executeTemplateDraft(
  consentConfirmed: boolean,
  pseudonymizePii = draftPseudonymizePii.value,
): Promise<void> {
  const scan = activeScan.value
  const aiCaps = ocrCapabilities.value?.ai
  if (scan === null || !aiCaps?.enabled) {
    return
  }

  draftAbortController?.abort()
  const controller = new AbortController()
  draftAbortController = controller
  const requestScanId = scan.scan_id

  isDraftingTemplate.value = true
  localError.value = null
  statusMessage.value = 'Drafting template zones with AI...'

  try {
    const body: Record<string, unknown> = {
      scan_id: requestScanId,
      target_key: editingTemplate.value?.target_key ?? undefined,
      provider: aiCaps.active_provider ?? undefined,
      redaction_zones: redactionCandidateBoxes.value,
      pseudonymize_pii: pseudonymizePii,
    }
    if (consentConfirmed && aiCaps.active_provider && aiCaps.consent_policy_hash) {
      body['ai_consent_confirmed'] = true
      body['ai_consent_provider'] = aiCaps.active_provider
      body['ai_consent_policy_hash'] = aiCaps.consent_policy_hash
    }

    const { data } = await ocrFetchJson<{ template: OcrTemplateData }>(
      joinOcrUrl(DEFAULT_OCR_PREFIX, '/templates/draft'),
      {
        method: 'POST',
        signal: controller.signal,
        body: JSON.stringify(body),
      },
    )

    if (controller.signal.aborted || activeScan.value?.scan_id !== requestScanId) {
      return
    }

    editingTemplate.value = data.template
    statusMessage.value = `Drafted template "${data.template.name}". Review zones before saving.`
  } catch (cause) {
    if (isAbortError(cause) || activeScan.value?.scan_id !== requestScanId) {
      return
    }
    if (cause instanceof OcrApiError && cause.status === 428) {
      const freshProvider =
        typeof cause.payload?.required_provider === 'string' &&
        cause.payload.required_provider.length > 0
          ? cause.payload.required_provider
          : null
      const freshHash =
        typeof cause.payload?.consent_policy_hash === 'string' &&
        cause.payload.consent_policy_hash.length > 0
          ? cause.payload.consent_policy_hash
          : null

      if (ocrCapabilities.value !== null && (freshHash !== null || freshProvider !== null)) {
        ocrCapabilities.value = {
          ...ocrCapabilities.value,
          ai: {
            ...ocrCapabilities.value.ai,
            active_provider: freshProvider ?? ocrCapabilities.value.ai.active_provider,
            consent_policy_hash: freshHash ?? ocrCapabilities.value.ai.consent_policy_hash,
          },
        }
      }

      if (freshHash === null) {
        const reqDriver = demoState.value.ocrDriver
        const reqProvider = demoState.value.aiProvider
        const loaded = await ocr.refreshCapabilities()
        if (
          controller.signal.aborted ||
          activeScan.value?.scan_id !== requestScanId ||
          demoState.value.ocrDriver !== reqDriver ||
          demoState.value.aiProvider !== reqProvider
        ) {
          return
        }
        if (loaded !== null) {
          ocrCapabilities.value = loaded
        }
      }

      localError.value = cause.message
      statusMessage.value = null
      draftConsentOpen.value = true
      return
    }
    localError.value =
      cause instanceof Error ? cause.message : 'AI template drafting failed.'
    statusMessage.value = null
  } finally {
    if (draftAbortController === controller) {
      draftAbortController = null
      isDraftingTemplate.value = false
    }
  }
}

function handleAiDraft(): void {
  if (!isAiDraftEnabled.value) {
    return
  }
  if (activeScan.value === null) {
    localError.value = 'Load or upload a document scan before drafting a template with AI.'
    return
  }
  if (ocrCapabilities.value?.ai.privacy_profile?.requires_consent) {
    draftConsentOpen.value = true
    return
  }
  void executeTemplateDraft(false, draftPseudonymizePii.value)
}

function handleDraftConsentConfirm(payload: { pseudonymizePii: boolean }): void {
  draftPseudonymizePii.value = payload.pseudonymizePii
  draftConsentOpen.value = false
  void executeTemplateDraft(true, payload.pseudonymizePii)
}

function handleDraftConsentCancel(): void {
  draftConsentOpen.value = false
}

function handleOpenRedactionFromConsent(): void {
  draftConsentOpen.value = false
  void nextTick(() => {
    const heading = document.getElementById('redaction-preview-heading')
    const target = redactionSectionRef.value ?? heading
    target?.scrollIntoView({
      behavior: preferredScrollBehavior(),
      block: 'start',
    })
    if (heading instanceof HTMLElement) {
      heading.focus({ preventScroll: true })
    }
  })
}

async function handleBurnedInPdfRedact(): Promise<void> {
  const scan = activeScan.value
  if (scan === null || !isActiveScanPdf.value) {
    return
  }

  const boxes = redactionCandidateBoxes.value
  if (boxes.length === 0) {
    pdfRedactError.value = 'Add a redaction zone before running burned-in PDF redaction.'
    return
  }

  pdfRedactAbortController?.abort()
  const controller = new AbortController()
  pdfRedactAbortController = controller
  const requestScanId = scan.scan_id

  isPdfRedacting.value = true
  pdfRedactError.value = null
  pdfRedactResult.value = null
  localError.value = null
  statusMessage.value = 'Stripping PDF content streams and verifying zero surviving glyphs...'

  try {
    const { data } = await ocrFetchJson<PdfRedactionResponse>(
      joinOcrUrl(DEFAULT_OCR_PREFIX, `/scans/${encodeURIComponent(requestScanId)}/redact-pdf`),
      {
        method: 'POST',
        signal: controller.signal,
        body: JSON.stringify({ boxes }),
      },
    )

    if (controller.signal.aborted || activeScan.value?.scan_id !== requestScanId) {
      return
    }

    pdfRedactResult.value = data

    if (data.verified && data.remaining_glyph_count === 0) {
      existingRedactedPdfUrl.value = null
      statusMessage.value = `Burned-in PDF redaction verified: 0 surviving glyphs across ${data.redacted_box_count} masked zone${data.redacted_box_count === 1 ? '' : 's'}.`
    } else {
      pdfRedactError.value = `Verification failed: ${data.remaining_glyph_count} glyph${data.remaining_glyph_count === 1 ? '' : 's'} may still remain in the PDF stream.`
      statusMessage.value = null
    }
  } catch (cause) {
    if (isAbortError(cause) || activeScan.value?.scan_id !== requestScanId) {
      return
    }
    pdfRedactError.value =
      cause instanceof Error ? cause.message : 'Burned-in PDF redaction failed.'
    statusMessage.value = null
  } finally {
    if (pdfRedactAbortController === controller) {
      pdfRedactAbortController = null
      isPdfRedacting.value = false
    }
  }
}

async function handleExportTemplatePack(tpl: DemoTemplateItem): Promise<void> {
  const key = templateKey(tpl)
  busyTemplateKey.value = key
  localError.value = null

  try {
    const url = joinOcrUrl(DEFAULT_OCR_PREFIX, `/templates/${encodeURIComponent(key)}/export`)
    const response = await ocrFetch(url, { method: 'GET' })
    const blob = await response.blob()
    revokeDownloadUrl()
    const downloadUrl = URL.createObjectURL(blob)
    pendingDownloadUrl = downloadUrl

    const anchor = document.createElement('a')
    anchor.href = downloadUrl
    anchor.download = `${tpl.slug}-template-pack.json`
    anchor.rel = 'noopener'
    document.body.appendChild(anchor)
    anchor.click()
    document.body.removeChild(anchor)

    revokeDownloadTimer = setTimeout(() => {
      revokeDownloadUrl()
    }, 1500)

    statusMessage.value = `Exported Template Pack for "${tpl.name}".`
  } catch (cause) {
    localError.value =
      cause instanceof Error ? cause.message : `Could not export "${tpl.name}".`
  } finally {
    busyTemplateKey.value = null
  }
}

async function handleDeleteTemplate(tpl: DemoTemplateItem): Promise<void> {
  const key = templateKey(tpl)
  busyTemplateKey.value = key
  localError.value = null

  try {
    await ocrFetch(
      joinOcrUrl(DEFAULT_OCR_PREFIX, `/templates/${encodeURIComponent(key)}`),
      { method: 'DELETE' },
    )
    templateList.value = templateList.value.filter((item) => templateKey(item) !== key)
    if (editingTemplate.value !== null && templateKey(editingTemplate.value) === key) {
      editingTemplate.value = null
    }
    deletingTemplateKey.value = null
    statusMessage.value = `Deleted template "${tpl.name}".`
  } catch (cause) {
    localError.value =
      cause instanceof Error ? cause.message : `Could not delete "${tpl.name}".`
  } finally {
    busyTemplateKey.value = null
  }
}

function handlePackFileSelected(event: Event): void {
  const input = event.target
  if (!(input instanceof HTMLInputElement)) {
    return
  }
  const file = input.files?.[0]
  input.value = ''
  if (file === undefined) {
    return
  }
  const reader = new FileReader()
  reader.onload = () => {
    importPackText.value = typeof reader.result === 'string' ? reader.result : ''
  }
  reader.readAsText(file)
}

async function handleImportPackSubmit(): Promise<void> {
  const raw = importPackText.value.trim()
  importErrors.value = []
  importWarnings.value = []
  localError.value = null

  if (raw.length === 0) {
    importErrors.value = ['Paste a portable Template Pack JSON document or choose a .json file first.']
    return
  }

  isImporting.value = true
  try {
    const { data } = await ocrFetchJson<{
      imported: OcrTemplateData[]
      warnings: OcrWarning[]
    }>(joinOcrUrl(DEFAULT_OCR_PREFIX, '/templates/import'), {
      method: 'POST',
      body: JSON.stringify({ pack_json: raw }),
    })

    for (const tpl of data.imported) {
      const idx = templateList.value.findIndex((item) => item.slug === tpl.slug)
      if (idx >= 0) {
        const next = [...templateList.value]
        next[idx] = tpl
        templateList.value = next
      } else {
        templateList.value = [tpl, ...templateList.value]
      }
    }

    importWarnings.value = data.warnings
    importPackText.value = ''
    importDrawerOpen.value = false
    statusMessage.value = `Imported ${data.imported.length} template${data.imported.length === 1 ? '' : 's'}.`
  } catch (cause) {
    importErrors.value = [
      cause instanceof Error ? cause.message : 'Template pack import failed validation.',
    ]
  } finally {
    isImporting.value = false
  }
}

async function handleGenerateRedactedPreview(): Promise<void> {
  const scan = activeScan.value
  if (scan === null) {
    return
  }

  const boxes = redactionCandidateBoxes.value
  if (boxes.length === 0) {
    localError.value =
      'Add a redaction zone in the template builder (or load a sample with detected PII coordinates) before generating a redacted preview.'
    return
  }

  redactAbortController?.abort()
  const controller = new AbortController()
  redactAbortController = controller
  const requestScanId = scan.scan_id

  isRedacting.value = true
  localError.value = null
  statusMessage.value = 'Burning redaction masks into private preview...'

  try {
    const { data } = await ocrFetchJson<{
      scan_id: string
      redacted_preview_url: string | null
      redacted_preview_urls: Record<string, string>
      verified: boolean
      box_count: number
    }>(joinOcrUrl(DEFAULT_OCR_PREFIX, `/scans/${encodeURIComponent(requestScanId)}/redact`), {
      method: 'POST',
      signal: controller.signal,
      body: JSON.stringify({ boxes }),
    })

    if (controller.signal.aborted || activeScan.value?.scan_id !== requestScanId) {
      return
    }

    const pageRasterUrl = Object.entries(data.redacted_preview_urls).find(
      ([key, url]) => key !== 'document' && url.length > 0,
    )?.[1]
    redactedPreviewUrl.value =
      pageRasterUrl ??
      data.redacted_preview_url ??
      null
    redactedVerified.value = data.verified
    redactedBoxCount.value = data.box_count
    statusMessage.value = `Generated redacted preview with ${data.box_count} masked zone${data.box_count === 1 ? '' : 's'}.`
  } catch (cause) {
    if (isAbortError(cause) || activeScan.value?.scan_id !== requestScanId) {
      return
    }
    localError.value =
      cause instanceof Error ? cause.message : 'Failed to generate redacted preview.'
    statusMessage.value = null
  } finally {
    if (redactAbortController === controller) {
      redactAbortController = null
      isRedacting.value = false
    }
  }
}

onBeforeUnmount(() => {
  sampleAbortController?.abort()
  sampleAbortController = null
  clearManagedPdfPreviews()
  redactAbortController?.abort()
  redactAbortController = null
  pdfRedactAbortController?.abort()
  pdfRedactAbortController = null
  draftAbortController?.abort()
  draftAbortController = null
  abortVariantMutations()
  deleteTriggerRefs.clear()
  deleteConfirmRefs.clear()
  revokeDownloadUrl()
  ocr.cancel()
})
</script>

<template>
  <Head title="Vault & templates" />

  <div class="flex flex-col gap-6">
    <!-- Header -->
    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-(--demo-border) pb-5">
      <div class="max-w-2xl">
        <div class="flex flex-wrap items-center gap-2.5">
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            Vault &amp; templates
          </h1>
          <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
            Workspace B · Tier 2
          </span>
          <OcrPrivacyBadge :driver-locality="driverLocality" :compact="true" />
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Author deterministic layout templates with normalized [0.0–1.0] zones, match incoming documents offline,
          exchange portable JSON Template Packs, and preview burned-in redactions.
        </p>
      </div>

      <Link
        href="/importer"
        class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
      >
        Open Importer
      </Link>
    </header>

    <!-- Live Status & Error Banners -->
    <div aria-live="polite" class="flex flex-col gap-2">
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

      <div
        v-if="importWarnings.length > 0"
        role="status"
        class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-2.5 text-xs text-amber-950 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200"
      >
        <p class="font-semibold">Import warnings</p>
        <ul class="mt-1 list-disc pl-4">
          <li v-for="(warn, idx) in importWarnings" :key="`${warn.code}-${idx}`">
            {{ warn.message }}
          </li>
        </ul>
      </div>

      <p
        v-if="statusMessage"
        role="status"
        class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-4 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
      >
        {{ statusMessage }}
      </p>
    </div>

    <!-- 1-Click Utility Bill & Sample Loader -->
    <section aria-labelledby="vault-samples-heading" class="demo-workspace-surface p-5">
      <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-(--demo-border)">
        <div>
          <h2
            id="vault-samples-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Load a Utility Bill or sample document
          </h2>
          <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
            Test template auto-matching and PII redaction zones against synthetic samples.
          </p>
        </div>

        <button
          v-if="demoState.samples.length > featuredSamples.length"
          type="button"
          class="ocr-focus-ring rounded-lg border border-(--demo-control-border) px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
          @click="showAllSamples = !showAllSamples"
        >
          {{ showAllSamples ? 'Show featured' : `Show all ${demoState.sampleCount}` }}
        </button>
      </div>

      <div v-if="visibleSamples.length === 0" class="py-6 text-center text-xs text-slate-600 dark:text-slate-300">
        No sample files available. Run <code class="font-mono">php demo/artisan demo:generate-samples</code>.
      </div>

      <ul v-else class="mt-4 grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
        <li v-for="sample in visibleSamples" :key="sample.id" class="flex">
          <button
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
              <p class="mt-1.5 text-xs font-semibold text-slate-900 dark:text-slate-100">
                {{ sample.title }}
              </p>
              <p class="mt-0.5 line-clamp-2 text-[11px] text-slate-600 dark:text-slate-400">
                {{ sample.description }}
              </p>
            </div>
            <span class="truncate font-mono text-[10px] text-slate-600 dark:text-slate-400">
              {{ sample.filename }}
            </span>
          </button>
        </li>
      </ul>
    </section>

    <!-- Upload Dropzone -->
    <OcrDropzone
      v-model="selectedFiles"
      :driver="demoState.ocrDriver"
      :capabilities="ocrCapabilities"
      @scanned="handleScanned"
      @error="handleScanError"
    />

    <!-- Template Match Banner -->
    <OcrTemplateMatchBanner
      v-if="activeScan"
      :match="effectiveMatch"
      :templates="templateList"
      :driver-locality="driverLocality"
      @change-template="handleChangeTemplate"
      @clear-template="handleClearTemplate"
      @update-zone="handleScrollToBuilder"
    />

    <!-- Active Templates Gallery + Server JSON Pack Import/Export -->
    <section aria-labelledby="active-templates-heading" class="demo-workspace-surface p-5">
      <div class="flex flex-wrap items-start justify-between gap-3 border-b border-(--demo-border) pb-4">
        <div>
          <h2
            id="active-templates-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Active templates
          </h2>
          <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
            <span class="tabular-nums font-medium">{{ templateList.length }}</span> stored template{{ templateList.length === 1 ? '' : 's' }} available for offline auto-matching.
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button
            type="button"
            class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
            :aria-expanded="importDrawerOpen"
            @click="importDrawerOpen = !importDrawerOpen"
          >
            {{ importDrawerOpen ? 'Close import panel' : 'Import JSON pack' }}
          </button>
          <button
            type="button"
            class="ocr-focus-ring rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
            @click="editingTemplate = null; handleScrollToBuilder()"
          >
            New template
          </button>
        </div>
      </div>

      <!-- Import JSON Pack Panel -->
      <div
        v-if="importDrawerOpen"
        class="mt-4 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-4"
      >
        <div class="flex flex-wrap items-center justify-between gap-2">
          <label :for="packInputId" class="text-xs font-semibold text-slate-900 dark:text-slate-100">
            Import portable Template Pack (schema version 1)
          </label>
          <input
            ref="packFileInputEl"
            type="file"
            accept="application/json,.json"
            tabindex="-1"
            aria-hidden="true"
            aria-label="Import Template Pack JSON file"
            class="sr-only"
            @change="handlePackFileSelected"
          />
          <button
            type="button"
            class="ocr-focus-ring rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
            @click="packFileInputRef?.click()"
          >
            Choose .json file
          </button>
        </div>

        <textarea
          :id="packInputId"
          v-model="importPackText"
          rows="5"
          class="demo-control-input mt-2 w-full px-3 py-2 font-mono text-xs"
          placeholder='{"format":"phoenixpev.anagnosis.template_pack","schema_version":1,"templates":[...]}'
        />

        <ul
          v-if="importErrors.length > 0"
          role="alert"
          class="mt-2 list-disc rounded-md border border-red-300 bg-red-50 px-6 py-2 text-xs text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
        >
          <li v-for="(err, idx) in importErrors" :key="`err-${idx}`">
            {{ err }}
          </li>
        </ul>

        <div class="mt-3 flex items-center justify-end gap-2">
          <button
            type="button"
            class="ocr-focus-ring rounded-lg border border-(--demo-control-border) px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
            @click="importDrawerOpen = false"
          >
            Cancel
          </button>
          <button
            type="button"
            :disabled="isImporting"
            class="ocr-focus-ring rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-60 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
            @click="handleImportPackSubmit"
          >
            {{ isImporting ? 'Importing...' : 'Validate & import' }}
          </button>
        </div>
      </div>

      <!-- Empty State -->
      <div
        v-if="templateList.length === 0"
        class="mt-4 rounded-lg border border-dashed border-(--demo-border) bg-(--demo-surface-inset) px-6 py-8 text-center"
      >
        <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
          No saved templates yet
        </p>
        <p class="mx-auto mt-1 max-w-md text-xs leading-relaxed text-slate-600 dark:text-slate-300">
          Load a Utility Bill or invoice sample above, draw anchor and field zones in the Template Builder, or import a JSON Template Pack.
        </p>
      </div>

      <!-- Gallery Grid -->
      <ul
        v-else
        class="mt-4 grid grid-cols-1 gap-3.5 md:grid-cols-2"
      >
        <li
          v-for="tpl in templateList"
          :key="templateKey(tpl)"
          class="flex flex-col justify-between gap-3 rounded-lg border p-4"
          :class="
            editingTemplate !== null && templateKey(editingTemplate) === templateKey(tpl)
              ? 'border-teal-700 bg-teal-50/40 dark:border-teal-400 dark:bg-teal-950/35'
              : 'border-(--demo-border) bg-(--demo-surface-inset)'
          "
        >
          <div>
            <div class="flex flex-wrap items-start justify-between gap-2">
              <div class="min-w-0">
                <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-50">
                  {{ tpl.name }}
                </h3>
                <p class="mt-0.5 truncate font-mono text-[11px] text-slate-600 dark:text-slate-400">
                  {{ tpl.slug }}
                </p>
              </div>
              <span
                class="shrink-0 rounded px-2 py-0.5 text-[11px] font-medium tabular-nums"
                :class="tpl.is_active ? 'ocr-confidence-high' : 'bg-slate-200 text-slate-700 dark:bg-slate-800 dark:text-slate-300'"
              >
                v{{ tpl.version }} · {{ tpl.is_active ? 'Active' : 'Inactive' }}
              </span>
            </div>

            <p v-if="tpl.description" class="mt-2 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
              {{ tpl.description }}
            </p>

            <dl class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-slate-600 dark:text-slate-400">
              <div>
                <dt class="inline font-medium">Zones:</dt>
                <dd class="ml-1 inline tabular-nums text-slate-900 dark:text-slate-200">
                  {{ tpl.definition.zones.length }}
                </dd>
              </div>
              <div>
                <dt class="inline font-medium">Profile:</dt>
                <dd class="ml-1 inline font-mono text-slate-900 dark:text-slate-200">
                  {{ tpl.ocr_profile }}
                </dd>
              </div>
              <div v-if="tpl.target_key">
                <dt class="inline font-medium">Target:</dt>
                <dd class="ml-1 inline font-mono text-slate-900 dark:text-slate-200">
                  {{ tpl.target_key }}
                </dd>
              </div>
              <div>
                <dt class="inline font-medium">Matches:</dt>
                <dd class="ml-1 inline tabular-nums text-slate-900 dark:text-slate-200">
                  {{ tpl.match_count }}
                </dd>
              </div>
            </dl>
          </div>

          <div class="flex flex-wrap items-center gap-2 border-t border-(--demo-border) pt-3">
            <button
              type="button"
              :aria-label="`Edit in builder: ${tpl.name}`"
              class="ocr-focus-ring rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="loadTemplateIntoBuilder(tpl)"
            >
              Edit in builder
            </button>
            <button
              type="button"
              :disabled="busyTemplateKey === templateKey(tpl)"
              :aria-label="`Export JSON: ${tpl.name}`"
              class="ocr-focus-ring rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="handleExportTemplatePack(tpl)"
            >
              Export JSON
            </button>

            <template v-if="deletingTemplateKey === templateKey(tpl)">
              <button
                :ref="(el) => setDeleteConfirmRef(templateKey(tpl), el)"
                type="button"
                :disabled="busyTemplateKey === templateKey(tpl)"
                :aria-label="`Confirm delete: ${tpl.name}`"
                class="ocr-focus-ring rounded-md bg-red-700 px-2.5 py-1 text-xs font-semibold text-white hover:bg-red-800 disabled:opacity-60"
                @click="handleDeleteTemplate(tpl)"
              >
                Confirm delete
              </button>
              <button
                type="button"
                :aria-label="`Cancel delete: ${tpl.name}`"
                class="ocr-focus-ring rounded-md px-2 py-1 text-xs font-medium text-slate-600 hover:underline dark:text-slate-300"
                @click="cancelDeleteTemplate(tpl)"
              >
                Cancel
              </button>
            </template>
            <button
              v-else
              :ref="(el) => setDeleteTriggerRef(templateKey(tpl), el)"
              type="button"
              :aria-label="`Delete: ${tpl.name}`"
              class="ocr-focus-ring ml-auto rounded-md px-2 py-1 text-xs font-medium text-red-700 hover:bg-red-50 dark:text-red-300 dark:hover:bg-red-950/50"
              @click="requestDeleteTemplate(tpl)"
            >
              Delete
            </button>
          </div>
        </li>
      </ul>
    </section>

    <!-- Auto-Redaction Preview -->
    <section
      ref="redactionSectionEl"
      aria-labelledby="redaction-preview-heading"
      class="demo-workspace-surface p-5"
    >
      <div class="flex flex-wrap items-start justify-between gap-3 border-b border-(--demo-border) pb-4">
        <div>
          <h2
            id="redaction-preview-heading"
            tabindex="-1"
            class="text-base font-semibold tracking-tight text-slate-900 outline-none dark:text-slate-50"
          >
            Auto-redaction preview
          </h2>
          <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
            Flattens template redaction zones and detected PII coordinates into a private masked copy via <code class="font-mono">POST /ocr/scans/{scan}/redact</code>.
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button
            v-if="isActiveScanPdf && redactionCandidateBoxes.length > 0"
            type="button"
            :disabled="isPdfRedacting || isRedacting"
            :aria-busy="isPdfRedacting"
            class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-semibold text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-100 dark:hover:bg-slate-800"
            @click="handleBurnedInPdfRedact"
          >
            {{ isPdfRedacting ? 'Redacting PDF...' : 'Burned-in PDF Redact' }}
          </button>
          <button
            type="button"
            :disabled="!activeScan || redactionCandidateBoxes.length === 0 || isRedacting"
            class="ocr-focus-ring rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
            @click="handleGenerateRedactedPreview"
          >
            {{ isRedacting ? 'Generating...' : 'Generate redacted preview' }}
          </button>
        </div>
      </div>

      <div
        v-if="pdfRedactError"
        role="alert"
        class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-red-300 bg-red-50 px-3.5 py-2.5 text-xs text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
      >
        <span>{{ pdfRedactError }}</span>
        <button
          type="button"
          class="ocr-focus-ring rounded px-2 py-0.5 font-medium underline underline-offset-2"
          @click="pdfRedactError = null"
        >
          Dismiss
        </button>
      </div>

      <div
        v-else-if="verifiedPdfResult"
        role="status"
        class="ocr-confidence-high mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg px-3.5 py-2.5 text-xs"
      >
        <div class="flex flex-wrap items-center gap-2">
          <span class="font-semibold">PDF redaction verified — 0 surviving glyphs</span>
          <span class="tabular-nums opacity-90">
            {{ verifiedPdfResult.redacted_box_count }} box{{ verifiedPdfResult.redacted_box_count === 1 ? '' : 'es' }} ·
            {{ verifiedPdfResult.stripped_operator_count }} operator{{ verifiedPdfResult.stripped_operator_count === 1 ? '' : 's' }} stripped ·
            {{ verifiedPdfResult.removed_annotation_count }} annotation{{ verifiedPdfResult.removed_annotation_count === 1 ? '' : 's' }} removed
          </span>
        </div>
        <a
          v-if="verifiedPdfResult.redacted_preview_url"
          :href="verifiedPdfResult.redacted_preview_url"
          target="_blank"
          rel="noopener noreferrer"
          class="ocr-focus-ring rounded border border-current/50 px-2.5 py-1 font-medium underline underline-offset-2"
        >
          Open redacted PDF<span class="sr-only"> (opens in a new tab)</span>
        </a>
      </div>

      <div class="mt-4 grid grid-cols-1 gap-5 lg:grid-cols-12">
        <div class="flex flex-col gap-3 lg:col-span-5">
          <div class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-3.5 text-xs">
            <p class="font-semibold text-slate-900 dark:text-slate-100">
              Queued redaction zones
              <span class="ml-1 tabular-nums text-slate-600 dark:text-slate-400">
                ({{ redactionCandidateBoxes.length }})
              </span>
            </p>
            <p
              v-if="redactionCandidateBoxes.length === 0"
              class="mt-1.5 text-slate-600 dark:text-slate-300"
            >
              No redaction rectangles queued yet. Load a sample with PII coordinates or draw a Redaction zone in the builder below.
            </p>
            <ul v-else class="mt-2 flex flex-col gap-1.5">
              <li
                v-for="(box, idx) in redactionCandidateBoxes"
                :key="`${box.label}-${idx}`"
                class="flex items-center justify-between gap-2 rounded border border-(--demo-border) bg-(--demo-surface) px-2.5 py-1.5"
              >
                <span class="font-medium text-slate-800 dark:text-slate-100">{{ box.label }}</span>
                <span class="font-mono text-[10px] tabular-nums text-slate-600 dark:text-slate-400">
                  p{{ box.page }} · x{{ box.bbox.x.toFixed(2) }} y{{ box.bbox.y.toFixed(2) }}
                </span>
              </li>
            </ul>
          </div>

          <div
            v-if="activePiiFindings.length > 0"
            class="ocr-severity-warning rounded-lg p-3.5 text-xs"
          >
            <p class="font-semibold">
              {{ activePiiFindings.length }} PII item{{ activePiiFindings.length === 1 ? '' : 's' }} detected in scan
            </p>
            <ul class="mt-1.5 flex flex-col gap-1">
              <li
                v-for="(finding, idx) in activePiiFindings"
                :key="`${finding.type}-${idx}`"
                class="flex items-center justify-between gap-2"
              >
                <span class="font-medium">{{ finding.type }}</span>
                <span class="font-mono text-[11px]">{{ finding.match_preview }}</span>
              </li>
            </ul>
          </div>
        </div>

        <div class="flex flex-col gap-3 lg:col-span-7">
          <div
            v-if="activeRedactedPdfUrl"
            class="flex flex-col gap-3 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-4"
          >
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div class="flex items-start gap-3">
                <span
                  class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-(--demo-border) bg-(--demo-surface) text-teal-800 dark:text-teal-300"
                  aria-hidden="true"
                >
                  <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                    <path d="M14 2v6h6" />
                    <path d="m9 15 2 2 4-4" />
                  </svg>
                </span>
                <div>
                  <span
                    class="inline-flex rounded px-2 py-0.5 text-xs font-semibold tabular-nums"
                    :class="verifiedPdfResult ? 'ocr-confidence-high' : 'ocr-severity-warning'"
                  >
                    {{ verifiedPdfResult ? 'Verified redacted PDF ready' : 'Redacted PDF ready' }}
                  </span>
                  <p class="mt-1.5 font-mono text-xs text-slate-800 dark:text-slate-100">
                    {{ redactedPdfDownloadName }}
                  </p>
                  <p
                    v-if="verifiedPdfResult"
                    class="mt-1 text-xs tabular-nums text-slate-600 dark:text-slate-300"
                  >
                    0 surviving glyphs ·
                    {{ verifiedPdfResult.redacted_box_count }} box{{ verifiedPdfResult.redacted_box_count === 1 ? '' : 'es' }} ·
                    {{ verifiedPdfResult.stripped_operator_count }} operator{{ verifiedPdfResult.stripped_operator_count === 1 ? '' : 's' }} stripped ·
                    {{ verifiedPdfResult.removed_annotation_count }} annotation{{ verifiedPdfResult.removed_annotation_count === 1 ? '' : 's' }} removed
                  </p>
                  <p v-else class="mt-1 text-xs text-slate-600 dark:text-slate-300">
                    PDF artifacts open or download via the signed link instead of rendering inline as an image.
                  </p>
                </div>
              </div>

              <div class="flex flex-wrap items-center gap-2">
                <a
                  :href="activeRedactedPdfUrl"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-teal-800 hover:bg-teal-50 dark:text-teal-200 dark:hover:bg-teal-950/60"
                >
                  Open redacted PDF<span class="sr-only"> (opens in a new tab)</span>
                </a>
                <a
                  :href="activeRedactedPdfUrl"
                  :download="redactedPdfDownloadName"
                  class="ocr-focus-ring inline-flex items-center rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
                >
                  Download redacted PDF
                </a>
              </div>
            </div>
          </div>

          <div
            v-if="redactedPreviewUrl"
            class="flex flex-col gap-2.5 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-3.5"
          >
            <div class="flex flex-wrap items-center justify-between gap-2">
              <span
                class="rounded px-2 py-0.5 text-xs font-semibold tabular-nums"
                :class="redactedVerified ? 'ocr-confidence-high' : 'ocr-severity-warning'"
              >
                {{ redactedVerified ? 'Redacted copy verified' : 'Preview ready' }}
                <template v-if="redactedBoxCount > 0"> · {{ redactedBoxCount }} masked</template>
              </span>
              <a
                :href="redactedPreviewUrl"
                target="_blank"
                rel="noopener noreferrer"
                class="ocr-focus-ring rounded border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-teal-800 hover:bg-teal-50 dark:text-teal-200 dark:hover:bg-teal-950/60"
              >
                Open signed preview<span class="sr-only"> (opens in a new tab)</span>
              </a>
            </div>
            <div class="overflow-hidden rounded-md border border-(--demo-border) bg-white dark:bg-slate-900">
              <img
                :src="redactedPreviewUrl"
                alt="Redacted document preview with sensitive regions covered"
                class="mx-auto max-h-96 w-auto object-contain"
              />
            </div>
          </div>

          <div
            v-if="!activeRedactedPdfUrl && !redactedPreviewUrl"
            class="flex h-full min-h-40 flex-col items-center justify-center rounded-lg border border-dashed border-(--demo-border) bg-(--demo-surface-inset) px-6 py-8 text-center"
          >
            <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
              No redacted preview generated yet
            </p>
            <p class="mt-1 max-w-sm text-xs leading-relaxed text-slate-600 dark:text-slate-300">
              After scanning a document with redaction zones, generate a private masked image preview here before exporting or sharing.
            </p>
          </div>
        </div>
      </div>
    </section>

    <!-- Template Builder -->
    <section
      ref="builderSectionEl"
      aria-labelledby="template-builder-heading"
      class="flex flex-col gap-3"
    >
      <div>
        <h2
          id="template-builder-heading"
          class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
        >
          Template builder
        </h2>
        <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
          Draw anchor, negative anchor, field, repeating group, redaction, and margin mask zones directly on the active scan.
        </p>
      </div>

      <OcrTemplateBuilder
        :scan="activeScan"
        :template="editingTemplate"
        :variants="templateVariants"
        :drift-report="templateDriftReport"
        :ai-enabled="isAiDraftEnabled"
        :is-drafting-ai="isDraftingTemplate"
        @saved="handleTemplateSaved"
        @simulated="handleTemplateSimulated"
        @create-variant="handleCreateVariant"
        @delete-variant="handleDeleteVariant"
        @apply-drift-patch="handleApplyDriftPatch"
        @ai-draft="handleAiDraft"
      />
    </section>

    <OcrAiConsentModal
      v-if="isAiDraftEnabled"
      :open="draftConsentOpen"
      :privacy-profile="ocrCapabilities?.ai.privacy_profile ?? null"
      :consent-policy-hash="ocrCapabilities?.ai.consent_policy_hash ?? null"
      :pii-findings="activePiiFindings"
      :payload-preview="draftPayloadPreview"
      :payload-bytes="draftPayloadBytes"
      :estimated-tokens="draftEstimatedTokens"
      :pseudonymize-pii="draftPseudonymizePii"
      @confirm="handleDraftConsentConfirm"
      @cancel="handleDraftConsentCancel"
      @open-redaction="handleOpenRedactionFromConsent"
    />
  </div>
</template>
