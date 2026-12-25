<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import {
  DEFAULT_OCR_PREFIX,
  OcrApiError,
  defaultQuadForRect,
  dewarpImageFromUrl,
  isAbortError,
  joinOcrUrl,
  ocrFetch,
  ocrFetchJson,
  renderPdfToPreviewUrls,
  revokePreviewUrls,
  useOcr,
} from '@phoenixpev/anagnosis'
import type {
  AiCapabilities,
  BoundingBox,
  CapabilitiesPayload,
  DiffHunk,
  ExportFormat,
  OcrPageResult,
  OcrProfile,
  OcrResult,
  ProvenanceEntry,
  QuadPoints,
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

interface ExportFormatOption {
  format: ExportFormat
  label: string
  extension: string
  tier: 'v1.0' | 'v2.0'
  category: string
}

const ALL_EXPORT_FORMAT_OPTIONS: readonly ExportFormatOption[] = [
  { format: 'txt', label: 'Plain Text', extension: 'txt', tier: 'v1.0', category: 'Text' },
  { format: 'md', label: 'Markdown', extension: 'md', tier: 'v1.0', category: 'Text' },
  { format: 'json', label: 'JSON', extension: 'json', tier: 'v1.0', category: 'Data' },
  { format: 'csv', label: 'CSV', extension: 'csv', tier: 'v1.0', category: 'Table' },
  { format: 'tsv', label: 'TSV', extension: 'tsv', tier: 'v1.0', category: 'Table' },
  { format: 'pdf', label: 'Searchable PDF', extension: 'pdf', tier: 'v1.0', category: 'Document' },
  { format: 'xlsx', label: 'Excel Workbook', extension: 'xlsx', tier: 'v2.0', category: 'Spreadsheet' },
  { format: 'vcf', label: 'vCard Contact', extension: 'vcf', tier: 'v2.0', category: 'Contact' },
  { format: 'ics', label: 'iCalendar Event', extension: 'ics', tier: 'v2.0', category: 'Calendar' },
  { format: 'pdfa', label: 'Archival PDF/A', extension: 'pdf', tier: 'v2.0', category: 'Archival' },
  { format: 'hocr', label: 'hOCR HTML', extension: 'hocr', tier: 'v2.0', category: 'Layout' },
  { format: 'alto', label: 'ALTO XML', extension: 'alto.xml', tier: 'v2.0', category: 'XML' },
  { format: 'page_xml', label: 'PAGE XML', extension: 'page.xml', tier: 'v2.0', category: 'XML' },
  { format: 'audit_pdf', label: 'Audit Trail PDF', extension: 'audit.pdf', tier: 'v2.0', category: 'Compliance' },
]

interface HandoffLinkSummary {
  id: string
  url: string | null
  expiresAt: string | null
  remainingUploads: number | null
  maxUploads: number | null
}

interface ExportFormatDescriptor {
  format: ExportFormat
  label?: string
  mime_type?: string
  extension?: string
  version?: 'v1.0' | 'v2.0'
  available?: boolean
}

interface AiCompareProviderDescriptor {
  key: string
  label?: string
  locality?: string
  requires_consent?: boolean
  endpoint_region?: string | null
  privacy_policy_url?: string | null
  pricing_hint?: string | null
  consent_policy_hash?: string | null
}

function extractExportFormatKeys(
  entries: readonly (ExportFormat | ExportFormatDescriptor)[],
): Set<string> {
  const allowed = new Set<string>()
  for (const entry of entries) {
    if (typeof entry === 'string') {
      const format = entry.trim()
      if (format.length > 0) {
        allowed.add(format)
      }
      continue
    }
    if (
      entry !== null &&
      typeof entry === 'object' &&
      entry.available !== false &&
      typeof entry.format === 'string'
    ) {
      const format = entry.format.trim()
      if (format.length > 0) {
        allowed.add(format)
      }
    }
  }
  return allowed
}

function extractAiCompareProviderKeys(
  entries: readonly (string | AiCompareProviderDescriptor)[],
): string[] {
  const seen = new Set<string>()
  const keys: string[] = []
  for (const entry of entries) {
    const raw =
      typeof entry === 'string'
        ? entry
        : entry !== null && typeof entry === 'object' && typeof entry.key === 'string'
          ? entry.key
          : ''
    const key = raw.trim()
    if (key.length > 0 && !seen.has(key)) {
      seen.add(key)
      keys.push(key)
    }
  }
  return keys
}

const {
  availableExportFormats = undefined,
  zeroServerImageDefault = false,
  aiCompareProviders = undefined,
} = defineProps<{
  availableExportFormats?: readonly (ExportFormat | ExportFormatDescriptor)[]
  zeroServerImageDefault?: boolean
  aiCompareProviders?: readonly (string | AiCompareProviderDescriptor)[]
}>()

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)
const inertiaCapabilities = computed(() => page.props.capabilities)

const ocr = useOcr({
  prefix: DEFAULT_OCR_PREFIX,
  driver: demoState.value.ocrDriver,
  profile: (inertiaCapabilities.value.defaultProfile || 'balanced') as OcrProfile,
})

const regionBrowserOcr = useOcr({
  prefix: DEFAULT_OCR_PREFIX,
  driver: 'browser_wasm',
})

const dewarpBrowserOcr = useOcr({
  prefix: DEFAULT_OCR_PREFIX,
  driver: 'browser_wasm',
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
interface ReocrResultSummary {
  page: number
  text: string
  confidence: number
  durationMs: number
  driver: string
  note: string | null
}

interface PreprocessPreviewApiResponse {
  after_preview_url?: string | null
  before_score?: number | null
  after_score?: number | null
  confidence_delta?: number | null
  applied_stages?: readonly string[]
}

const isReocringRegion = shallowRef(false)
const reocrResultSummary = shallowRef<ReocrResultSummary | null>(null)
const reocrCopyState = shallowRef<'idle' | 'copied' | 'failed'>('idle')
const reocrActionFeedback = shallowRef<string | null>(null)
const originalPreviewUrlsByPage = ref<Record<string, string>>({})
const dewarpedPreviewUrlsByPage = ref<Record<string, string>>({})
const originalResultBeforeDewarp = shallowRef<OcrResult | null>(null)
const isDewarping = shallowRef(false)
const isAutoOcringAfterDewarp = shallowRef(false)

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
const exportFormatSelectId = useId()
const handoffUrlInputId = useId()
const samplePasswordInputRef = useTemplateRef<HTMLInputElement>('samplePasswordInputEl')
const preprocessSectionRef = useTemplateRef<HTMLElement>('preprocessSectionEl')
const dropzoneContainerRef = useTemplateRef<HTMLElement>('dropzoneContainerEl')
const handoffUrlInputRef = useTemplateRef<HTMLInputElement>('handoffUrlInputEl')
const sampleButtonRefs = new Map<string, HTMLButtonElement>()

const selectedExportFormat = shallowRef<ExportFormat>('xlsx')
const isCreatingHandoff = shallowRef(false)
const handoffError = shallowRef<string | null>(null)
const handoffNotice = shallowRef<string | null>(null)
const handoffLink = shallowRef<HandoffLinkSummary | null>(null)
const handoffCopyAnnouncement = shallowRef<string>('')
const handoffCopyFailed = shallowRef(false)

let sampleAbortController: AbortController | null = null
let pdfPreviewAbortController: AbortController | null = null
let pdfPreviewRequestSeq = 0
let revokeManagedPdfPreviews: (() => void) | null = null
let reocrAbortController: AbortController | null = null
let reocrRequestSeq = 0
let reocrCopyTimer: ReturnType<typeof setTimeout> | null = null
let dewarpAbortController: AbortController | null = null
let dewarpRequestSeq = 0
let dewarpOcrAbortController: AbortController | null = null
let dewarpOcrSeq = 0
const managedDewarpBlobUrls = new Set<string>()
let handoffAbortController: AbortController | null = null
let exportAbortController: AbortController | null = null
let revokeDownloadTimer: ReturnType<typeof setTimeout> | null = null
let handoffCopyTimer: ReturnType<typeof setTimeout> | null = null
let pendingDownloadUrl: string | null = null
let lastFailedSample: DemoSampleItem | null = null
let passwordTriggerSampleId: string | null = null
let lastHandoffTrigger: HTMLElement | null = null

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

const effectiveAiCapabilities = computed<AiCapabilities | null>(() => {
  const base = ocrCapabilities.value?.ai ?? null
  if (base === null) {
    return null
  }
  if (aiCompareProviders !== undefined && aiCompareProviders.length > 0) {
    const mergedProviders = extractAiCompareProviderKeys([
      ...base.providers,
      ...aiCompareProviders,
    ])
    return {
      ...base,
      providers: mergedProviders,
    }
  }
  return base
})

const exportFormatOptions = computed<readonly ExportFormatOption[]>(() => {
  if (availableExportFormats === undefined || availableExportFormats.length === 0) {
    return ALL_EXPORT_FORMAT_OPTIONS
  }
  const allowed = extractExportFormatKeys(availableExportFormats)
  const filtered = ALL_EXPORT_FORMAT_OPTIONS.filter((opt) => allowed.has(opt.format))
  return filtered.length > 0 ? filtered : ALL_EXPORT_FORMAT_OPTIONS
})

const standardExportOptions = computed<readonly ExportFormatOption[]>(() =>
  exportFormatOptions.value.filter((opt) => opt.tier === 'v1.0'),
)

const extendedExportOptions = computed<readonly ExportFormatOption[]>(() =>
  exportFormatOptions.value.filter((opt) => opt.tier === 'v2.0'),
)

const selectedExportOption = computed<ExportFormatOption | null>(
  () =>
    exportFormatOptions.value.find((opt) => opt.format === selectedExportFormat.value) ??
    exportFormatOptions.value[0] ??
    null,
)

watch(
  exportFormatOptions,
  (options) => {
    if (
      options.length > 0 &&
      !options.some((opt) => opt.format === selectedExportFormat.value)
    ) {
      const first = options[0]
      if (first !== undefined) {
        selectedExportFormat.value = first.format
      }
    }
  },
  { immediate: true },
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

const reocrHasText = computed(() => (reocrResultSummary.value?.text.trim().length ?? 0) > 0)

const isActivePageDewarped = computed(() =>
  Boolean(dewarpedPreviewUrlsByPage.value[String(activePage.value)]),
)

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

function clearManagedPdfPreviews(): void {
  pdfPreviewRequestSeq += 1
  pdfPreviewAbortController?.abort()
  pdfPreviewAbortController = null
  if (revokeManagedPdfPreviews !== null) {
    revokeManagedPdfPreviews()
    revokeManagedPdfPreviews = null
  }
}

function isPdfSource(scan: ScanResponse, source?: Blob | string): boolean {
  if (source instanceof Blob) {
    const mime = source.type.toLowerCase()
    if (mime === 'application/pdf' || mime.startsWith('application/pdf;')) {
      return true
    }
  } else if (typeof source === 'string' && source.toLowerCase().endsWith('.pdf')) {
    return true
  }
  return scan.original_filename.toLowerCase().endsWith('.pdf')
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

function clearReocrCopyFeedback(): void {
  if (reocrCopyTimer !== null) {
    clearTimeout(reocrCopyTimer)
    reocrCopyTimer = null
  }
  reocrCopyState.value = 'idle'
  reocrActionFeedback.value = null
}

function resetReocrState(): void {
  reocrRequestSeq += 1
  reocrAbortController?.abort()
  reocrAbortController = null
  regionBrowserOcr.cancel()
  clearReocrCopyFeedback()
  isReocringRegion.value = false
  reocrResultSummary.value = null
}

function revokeManagedDewarpBlobUrl(url: string | undefined): void {
  if (url !== undefined && managedDewarpBlobUrls.has(url)) {
    URL.revokeObjectURL(url)
    managedDewarpBlobUrls.delete(url)
  }
}

function cloneOcrPageResult(pageResult: OcrPageResult): OcrPageResult {
  return {
    ...pageResult,
    blocks: pageResult.blocks.map((block) => ({
      ...block,
      bbox: { ...block.bbox },
      lines: block.lines.map((line) => ({
        ...line,
        bbox: { ...line.bbox },
        words: line.words.map((word) => ({
          ...word,
          bbox: { ...word.bbox },
        })),
      })),
    })),
    lines: pageResult.lines.map((line) => ({
      ...line,
      bbox: { ...line.bbox },
      words: line.words.map((word) => ({
        ...word,
        bbox: { ...word.bbox },
      })),
    })),
    words: pageResult.words.map((word) => ({
      ...word,
      bbox: { ...word.bbox },
    })),
  }
}

function cloneOcrResult(result: OcrResult): OcrResult {
  return {
    ...result,
    pages: result.pages.map(cloneOcrPageResult),
    warnings: [...result.warnings],
    barcodes: [...result.barcodes],
    figures: [...result.figures],
    extracted_fields: { ...result.extracted_fields },
  }
}

function extractPageText(pageResult: OcrPageResult): string {
  if (pageResult.lines.length > 0) {
    return pageResult.lines.map((line) => line.text).join('\n').trim()
  }
  return pageResult.words.map((word) => word.text).join(' ').trim()
}

function computeAverageConfidence(pages: readonly OcrPageResult[]): number {
  let weightedSum = 0
  let totalWeight = 0
  let simpleSum = 0
  let simpleCount = 0

  for (const pg of pages) {
    const conf = Number.isFinite(pg.average_confidence) ? pg.average_confidence : 0
    const weight = pg.words.length
    if (weight > 0) {
      weightedSum += conf * weight
      totalWeight += weight
    }
    simpleSum += conf
    simpleCount += 1
  }

  if (totalWeight > 0) {
    return weightedSum / totalWeight
  }
  return simpleCount > 0 ? simpleSum / simpleCount : 0
}

function splicePageOcrResult(
  existing: OcrResult,
  pageNumber: number,
  freshPage: OcrPageResult,
  freshFullText?: string,
): OcrResult {
  const normalizedFreshPage: OcrPageResult = {
    ...cloneOcrPageResult(freshPage),
    page_number: pageNumber,
  }

  if (existing.pages.length <= 1) {
    const nextText =
      freshFullText !== undefined ? freshFullText : extractPageText(normalizedFreshPage)
    return {
      ...existing,
      text: nextText,
      average_confidence: Number.isFinite(normalizedFreshPage.average_confidence)
        ? normalizedFreshPage.average_confidence
        : existing.average_confidence,
      pages: [normalizedFreshPage],
    }
  }

  const replacedIndex = existing.pages.findIndex((p) => p.page_number === pageNumber)
  const nextPages =
    replacedIndex >= 0
      ? existing.pages.map((p, idx) =>
          idx === replacedIndex ? normalizedFreshPage : cloneOcrPageResult(p),
        )
      : [...existing.pages.map(cloneOcrPageResult), normalizedFreshPage]

  nextPages.sort((a, b) => a.page_number - b.page_number)

  const pageTexts = nextPages
    .map((p) => {
      if (p.page_number === pageNumber && freshFullText !== undefined) {
        return freshFullText.trim()
      }
      return extractPageText(p)
    })
    .filter((segment) => segment.length > 0)

  return {
    ...existing,
    text: pageTexts.join('\n\n'),
    average_confidence: computeAverageConfidence(nextPages),
    pages: nextPages,
  }
}

function saveOriginalResultBeforeDewarpIfNeeded(): void {
  const currentResult = activeScan.value?.result
  if (
    originalResultBeforeDewarp.value === null &&
    currentResult !== null &&
    currentResult !== undefined
  ) {
    originalResultBeforeDewarp.value = cloneOcrResult(currentResult)
  }
}

function cancelPendingDewarpOcr(): void {
  dewarpOcrSeq += 1
  dewarpOcrAbortController?.abort()
  dewarpOcrAbortController = null
  dewarpBrowserOcr.cancel()
  isAutoOcringAfterDewarp.value = false
}

function cancelPendingDewarp(): void {
  dewarpRequestSeq += 1
  dewarpAbortController?.abort()
  dewarpAbortController = null
  isDewarping.value = false
  cancelPendingDewarpOcr()
}

function resetDewarpState(): void {
  cancelPendingDewarp()
  for (const url of managedDewarpBlobUrls) {
    URL.revokeObjectURL(url)
  }
  managedDewarpBlobUrls.clear()
  originalPreviewUrlsByPage.value = {}
  dewarpedPreviewUrlsByPage.value = {}
  originalResultBeforeDewarp.value = null
}

async function executeAutoOcrWithBlob(
  blob: Blob,
  pageNumber: number,
  requestScanId: string,
  profile: OcrProfile,
  methodSummary: string,
  seq: number,
  controller: AbortController,
): Promise<void> {
  const scanForName = activeScan.value
  const baseName =
    (scanForName?.original_filename || 'page').replace(/\.[^.]+$/, '') || 'page'
  const file = new File([blob], `${baseName}-p${pageNumber}-dewarped.jpg`, {
    type: blob.type || 'image/jpeg',
  })

  const freshResult = await dewarpBrowserOcr.scanWithBrowserWasm(file, {
    profile,
    syncToServer: false,
    zeroServerImage: true,
  })

  if (
    seq !== dewarpOcrSeq ||
    controller.signal.aborted ||
    activeScan.value?.scan_id !== requestScanId
  ) {
    return
  }

  if (freshResult === null) {
    if (dewarpBrowserOcr.status.value === 'cancelled') {
      return
    }
    throw new Error(
      dewarpBrowserOcr.error.value ?? 'Could not run OCR on dewarped image.',
    )
  }

  const freshPage = freshResult.pages[0]
  if (freshPage === undefined) {
    throw new Error('OCR completed without returning page data.')
  }

  const currentScan = activeScan.value
  if (currentScan === null || currentScan.scan_id !== requestScanId) {
    return
  }

  const nextResult =
    currentScan.result !== null
      ? splicePageOcrResult(currentScan.result, pageNumber, freshPage, freshResult.text)
      : {
          ...cloneOcrResult(freshResult),
          pages: [{ ...cloneOcrPageResult(freshPage), page_number: pageNumber }],
        }

  // Keep currentScan.preview_urls intact so the dewarped image stays visible.
  activeScan.value = {
    ...currentScan,
    result: nextResult,
  }

  const trimmedText = freshResult.text.trim()
  const wordCount =
    trimmedText.length > 0 ? trimmedText.split(/\s+/).length : freshPage.words.length
  const rawConf = freshResult.average_confidence
  const pct = Math.round(
    Number.isFinite(rawConf) ? (rawConf <= 1 ? rawConf * 100 : rawConf) : 0,
  )
  localError.value = null
  statusMessage.value = `${methodSummary} OCR updated (${pct}% confidence, ${wordCount} word${wordCount === 1 ? '' : 's'}).`
}

async function runAutoOcrAfterDewarp(
  blob: Blob,
  pageNumber: number,
  requestScanId: string,
  profile: OcrProfile,
  methodSummary: string,
): Promise<void> {
  const initialScan = activeScan.value
  if (initialScan === null || initialScan.scan_id !== requestScanId) {
    return
  }

  saveOriginalResultBeforeDewarpIfNeeded()

  dewarpOcrSeq += 1
  const seq = dewarpOcrSeq
  dewarpOcrAbortController?.abort()
  const controller = new AbortController()
  dewarpOcrAbortController = controller

  isAutoOcringAfterDewarp.value = true
  localError.value = null
  statusMessage.value = `${methodSummary} Running OCR on dewarped page ${pageNumber}…`

  try {
    await executeAutoOcrWithBlob(
      blob,
      pageNumber,
      requestScanId,
      profile,
      methodSummary,
      seq,
      controller,
    )
  } catch (cause) {
    if (
      isAbortError(cause) ||
      seq !== dewarpOcrSeq ||
      controller.signal.aborted ||
      activeScan.value?.scan_id !== requestScanId
    ) {
      return
    }
    const msg =
      cause instanceof Error ? cause.message : 'Unexpected client-side OCR error.'
    localError.value = `Image dewarped, but automatic OCR failed: ${msg}`
    statusMessage.value = `${methodSummary} Automatic OCR did not complete.`
  } finally {
    if (seq === dewarpOcrSeq) {
      dewarpOcrAbortController = null
      isAutoOcringAfterDewarp.value = false
    }
  }
}

interface ClientDewarpOutcome {
  blob: Blob
  shouldAutoOcr: boolean
  methodSummary: string
}

async function applyClientDewarpForPage(
  sourceUrl: string,
  pageKey: string,
  requestScanId: string,
  mode: 'auto_flatten' | 'auto_book' | 'perspective',
  quad: QuadPoints | null,
  seq: number,
  signal: AbortSignal,
): Promise<ClientDewarpOutcome | null> {
  const result = await dewarpImageFromUrl(
    sourceUrl,
    mode === 'auto_flatten'
      ? { mode: 'auto_flatten', maxSide: 1800 }
      : mode === 'auto_book'
        ? { mode: 'auto_book', maxSide: 1800 }
        : { mode: 'perspective', quad: quad ?? defaultQuadForRect(1, 1), maxSide: 1800 },
  )

  if (
    seq !== dewarpRequestSeq ||
    signal.aborted ||
    activeScan.value?.scan_id !== requestScanId
  ) {
    URL.revokeObjectURL(result.previewUrl)
    return null
  }

  let shouldAutoOcr = true
  let methodSummary = 'Perspective dewarp applied.'

  if (mode === 'auto_flatten' && 'method' in result) {
    if (result.method === 'coons_patch') {
      methodSummary = 'Auto-flattened sheet boundaries (desk cropped & edges straightened).'
    } else if (result.method === 'both') {
      methodSummary = 'Auto-flattened sheet boundaries and curved text lines.'
    } else if (result.method === 'book_curve') {
      methodSummary = `Book-curve dewarp applied (max shift ${Math.round(result.maxShiftPx)} px).`
    } else {
      shouldAutoOcr = false
      methodSummary = 'Page appears flat — no flatten needed.'
    }
  } else if (mode === 'auto_book' && 'applied' in result) {
    if (result.applied) {
      methodSummary = `Applied book-curve dewarp (max shift ${Math.round(result.maxShiftPx)} px).`
    } else {
      shouldAutoOcr = false
      methodSummary = 'Page appears flat — no curve shift needed.'
    }
  }

  if (shouldAutoOcr) {
    saveOriginalResultBeforeDewarpIfNeeded()
  }

  const prevDewarpedUrl = dewarpedPreviewUrlsByPage.value[pageKey]
  if (prevDewarpedUrl !== undefined && prevDewarpedUrl !== result.previewUrl) {
    revokeManagedDewarpBlobUrl(prevDewarpedUrl)
  }
  managedDewarpBlobUrls.add(result.previewUrl)
  dewarpedPreviewUrlsByPage.value = {
    ...dewarpedPreviewUrlsByPage.value,
    [pageKey]: result.previewUrl,
  }

  const currentScan = activeScan.value
  if (currentScan !== null) {
    activeScan.value = {
      ...currentScan,
      preview_urls: {
        ...currentScan.preview_urls,
        [pageKey]: result.previewUrl,
      },
    }
  }
  resetReocrState()

  statusMessage.value = shouldAutoOcr
    ? `${methodSummary} Running OCR on dewarped page ${pageKey}…`
    : methodSummary

  return {
    blob: result.blob,
    shouldAutoOcr,
    methodSummary,
  }
}

async function handleSplitViewDewarpApply(payload: {
  page: number
  mode: 'auto_flatten' | 'auto_book' | 'perspective'
  quad: QuadPoints | null
  profile: OcrProfile
}): Promise<void> {
  const scan = activeScan.value
  if (scan === null) {
    return
  }

  const pageNumber = payload.page
  const pageKey = String(pageNumber)
  const requestScanId = scan.scan_id
  const existingOriginal = originalPreviewUrlsByPage.value[pageKey]
  const currentUrl =
    scan.preview_urls[pageKey] ?? (pageNumber === 1 ? localPreviewUrl.value : null)
  const sourceUrl = existingOriginal ?? currentUrl

  if (sourceUrl === null || sourceUrl.length === 0) {
    localError.value = `No preview image available to dewarp page ${pageNumber}.`
    statusMessage.value = null
    return
  }

  if (existingOriginal === undefined) {
    originalPreviewUrlsByPage.value = {
      ...originalPreviewUrlsByPage.value,
      [pageKey]: sourceUrl,
    }
  }

  cancelPendingDewarpOcr()
  dewarpRequestSeq += 1
  const seq = dewarpRequestSeq
  dewarpAbortController?.abort()
  const controller = new AbortController()
  dewarpAbortController = controller

  isDewarping.value = true
  localError.value = null
  statusMessage.value =
    payload.mode === 'auto_flatten'
      ? `Auto-flattening page ${pageNumber}...`
      : payload.mode === 'auto_book'
        ? `Applying book-curve dewarp on page ${pageNumber}...`
        : `Applying perspective dewarp on page ${pageNumber}...`

  const canUseServer =
    requestScanId.length > 0 &&
    scan.result?.trace.driver !== 'browser_wasm' &&
    !sourceUrl.startsWith('blob:')

  let pendingAutoOcr: { blob: Blob; methodSummary: string } | null = null

  try {
    if (canUseServer) {
      const bodyPayload: Record<string, unknown> = {
        page: pageNumber,
        profile: payload.profile,
        ...(payload.quad !== null ? { quad: payload.quad } : {}),
      }
      const { data } = await ocrFetchJson<PreprocessPreviewApiResponse>(
        joinOcrUrl(
          DEFAULT_OCR_PREFIX,
          `/scans/${encodeURIComponent(requestScanId)}/preprocess-preview`,
        ),
        {
          method: 'POST',
          signal: controller.signal,
          body: JSON.stringify(bodyPayload),
        },
      )

      if (
        seq !== dewarpRequestSeq ||
        controller.signal.aborted ||
        activeScan.value?.scan_id !== requestScanId
      ) {
        return
      }

      if (typeof data.after_preview_url === 'string' && data.after_preview_url.length > 0) {
        const afterPreviewUrl = data.after_preview_url
        const appliedStages = Array.isArray(data.applied_stages) ? data.applied_stages : []
        const hasAutoFlatten = appliedStages.includes('auto_flatten')
        const hasBookCurve = appliedStages.includes('book_spine_curvature')
        let methodSummary = 'Perspective dewarp applied.'
        if (payload.mode === 'auto_flatten') {
          methodSummary =
            hasAutoFlatten && hasBookCurve
              ? 'Auto-flattened sheet boundaries and book-curve stages via server.'
              : hasAutoFlatten
                ? 'Auto-flattened sheet boundaries via server.'
                : hasBookCurve
                  ? 'Applied book-curve dewarp via server.'
                  : 'Auto-flatten completed via server.'
        } else if (payload.mode === 'auto_book') {
          methodSummary = hasAutoFlatten
            ? 'Auto-flattened sheet boundaries and applied book-curve dewarp.'
            : 'Applied book-curve dewarp.'
        }

        // Fetch dewarped bytes once before assigning reactive preview URLs so <img>
        // and fetch() never issue concurrent GETs for the same signed URL.
        let fetchedBlob: Blob | null = null
        let fetchErrorMessage: string | null = null
        try {
          const response = await fetch(afterPreviewUrl, {
            method: 'GET',
            credentials: 'same-origin',
            signal: controller.signal,
          })
          if (!response.ok) {
            throw new Error(`Could not fetch dewarped preview image (HTTP ${response.status}).`)
          }
          fetchedBlob = await response.blob()
        } catch (fetchCause) {
          if (
            isAbortError(fetchCause) ||
            seq !== dewarpRequestSeq ||
            controller.signal.aborted ||
            activeScan.value?.scan_id !== requestScanId
          ) {
            return
          }
          fetchErrorMessage =
            fetchCause instanceof Error
              ? fetchCause.message
              : 'Could not download dewarped preview image.'
        }

        if (
          seq !== dewarpRequestSeq ||
          controller.signal.aborted ||
          activeScan.value?.scan_id !== requestScanId
        ) {
          return
        }

        saveOriginalResultBeforeDewarpIfNeeded()
        const prevDewarpedUrl = dewarpedPreviewUrlsByPage.value[pageKey]

        if (fetchedBlob !== null) {
          const blobUrl = URL.createObjectURL(fetchedBlob)
          managedDewarpBlobUrls.add(blobUrl)
          if (prevDewarpedUrl !== undefined && prevDewarpedUrl !== blobUrl) {
            revokeManagedDewarpBlobUrl(prevDewarpedUrl)
          }
          dewarpedPreviewUrlsByPage.value = {
            ...dewarpedPreviewUrlsByPage.value,
            [pageKey]: blobUrl,
          }
          const currentScan = activeScan.value
          if (currentScan !== null) {
            activeScan.value = {
              ...currentScan,
              preview_urls: {
                ...currentScan.preview_urls,
                [pageKey]: blobUrl,
              },
            }
          }
          resetReocrState()
          statusMessage.value = `${methodSummary} Running OCR on dewarped page ${pageNumber}…`
          pendingAutoOcr = { blob: fetchedBlob, methodSummary }
        } else {
          if (prevDewarpedUrl !== undefined && prevDewarpedUrl !== afterPreviewUrl) {
            revokeManagedDewarpBlobUrl(prevDewarpedUrl)
          }
          dewarpedPreviewUrlsByPage.value = {
            ...dewarpedPreviewUrlsByPage.value,
            [pageKey]: afterPreviewUrl,
          }
          const currentScan = activeScan.value
          if (currentScan !== null) {
            activeScan.value = {
              ...currentScan,
              preview_urls: {
                ...currentScan.preview_urls,
                [pageKey]: afterPreviewUrl,
              },
            }
          }
          resetReocrState()
          const detail = fetchErrorMessage ?? 'Unknown network error.'
          localError.value = `Image dewarped, but could not fetch bytes for automatic OCR: ${detail}`
          statusMessage.value = `${methodSummary} Automatic OCR did not complete.`
        }
      } else {
        const outcome = await applyClientDewarpForPage(
          sourceUrl,
          pageKey,
          requestScanId,
          payload.mode,
          payload.quad,
          seq,
          controller.signal,
        )
        if (outcome !== null && outcome.shouldAutoOcr) {
          pendingAutoOcr = {
            blob: outcome.blob,
            methodSummary: outcome.methodSummary,
          }
        }
      }
    } else {
      const outcome = await applyClientDewarpForPage(
        sourceUrl,
        pageKey,
        requestScanId,
        payload.mode,
        payload.quad,
        seq,
        controller.signal,
      )
      if (outcome !== null && outcome.shouldAutoOcr) {
        pendingAutoOcr = {
          blob: outcome.blob,
          methodSummary: outcome.methodSummary,
        }
      }
    }
  } catch (cause) {
    if (
      isAbortError(cause) ||
      seq !== dewarpRequestSeq ||
      controller.signal.aborted ||
      activeScan.value?.scan_id !== requestScanId
    ) {
      return
    }

    const isPreviewNotFound =
      cause instanceof OcrApiError &&
      (cause.status === 404 || cause.code === 'preview_not_found')

    if (isPreviewNotFound) {
      try {
        const outcome = await applyClientDewarpForPage(
          sourceUrl,
          pageKey,
          requestScanId,
          payload.mode,
          payload.quad,
          seq,
          controller.signal,
        )
        if (outcome !== null && outcome.shouldAutoOcr) {
          pendingAutoOcr = {
            blob: outcome.blob,
            methodSummary: outcome.methodSummary,
          }
        }
      } catch (fallbackCause) {
        if (
          isAbortError(fallbackCause) ||
          seq !== dewarpRequestSeq ||
          controller.signal.aborted ||
          activeScan.value?.scan_id !== requestScanId
        ) {
          return
        }
        localError.value =
          fallbackCause instanceof Error ? fallbackCause.message : 'Client-side dewarp failed.'
        statusMessage.value = null
        return
      }
    } else {
      localError.value = cause instanceof Error ? cause.message : 'Failed to dewarp page preview.'
      statusMessage.value = null
      return
    }
  } finally {
    if (seq === dewarpRequestSeq) {
      dewarpAbortController = null
      isDewarping.value = false
    }
  }

  if (
    seq !== dewarpRequestSeq ||
    controller.signal.aborted ||
    activeScan.value?.scan_id !== requestScanId ||
    activePage.value !== pageNumber
  ) {
    return
  }

  if (pendingAutoOcr !== null) {
    void runAutoOcrAfterDewarp(
      pendingAutoOcr.blob,
      pageNumber,
      requestScanId,
      payload.profile,
      pendingAutoOcr.methodSummary,
    )
  }
}

function handleSplitViewDewarpRevert(payload: { page: number }): void {
  const pageKey = String(payload.page)
  cancelPendingDewarp()
  resetReocrState()

  const originalUrl = originalPreviewUrlsByPage.value[pageKey]
  const dewarpedUrl = dewarpedPreviewUrlsByPage.value[pageKey]
  if (dewarpedUrl !== undefined) {
    revokeManagedDewarpBlobUrl(dewarpedUrl)
  }

  const nextDewarped = { ...dewarpedPreviewUrlsByPage.value }
  delete nextDewarped[pageKey]
  dewarpedPreviewUrlsByPage.value = nextDewarped

  const nextOriginals = { ...originalPreviewUrlsByPage.value }
  delete nextOriginals[pageKey]
  originalPreviewUrlsByPage.value = nextOriginals

  const remainingDewarpedCount = Object.keys(nextDewarped).length
  const scan = activeScan.value
  let restoredOcr = false

  if (scan !== null) {
    const nextPreviewUrls =
      originalUrl !== undefined
        ? {
            ...scan.preview_urls,
            [pageKey]: originalUrl,
          }
        : scan.preview_urls

    let nextResult = scan.result
    if (remainingDewarpedCount === 0 && originalResultBeforeDewarp.value !== null) {
      nextResult = cloneOcrResult(originalResultBeforeDewarp.value)
      originalResultBeforeDewarp.value = null
      restoredOcr = true
    } else if (originalResultBeforeDewarp.value !== null && scan.result !== null) {
      const origPage = originalResultBeforeDewarp.value.pages.find(
        (p) => p.page_number === payload.page,
      )
      if (origPage !== undefined) {
        nextResult = splicePageOcrResult(scan.result, payload.page, origPage)
        restoredOcr = true
      }
    }

    activeScan.value = {
      ...scan,
      preview_urls: nextPreviewUrls,
      result: nextResult,
    }
  } else if (remainingDewarpedCount === 0) {
    originalResultBeforeDewarp.value = null
  }

  if (localError.value?.startsWith('Image dewarped, but automatic OCR failed:')) {
    localError.value = null
  }

  statusMessage.value = restoredOcr
    ? `Reverted page ${payload.page} to original image and OCR result.`
    : `Reverted page ${payload.page} to original preview.`
}

function resolveRegionPreviewUrl(scan: ScanResponse, pageNumber: number): string | null {
  const pageKey = String(pageNumber)
  const dewarpedUrl = dewarpedPreviewUrlsByPage.value[pageKey]
  if (typeof dewarpedUrl === 'string' && dewarpedUrl.length > 0) {
    return dewarpedUrl
  }
  const serverUrl = scan.preview_urls[pageKey]
  if (typeof serverUrl === 'string' && serverUrl.length > 0) {
    return serverUrl
  }
  if (pageNumber === 1) {
    return localPreviewUrl.value
  }
  return null
}

function cropPreviewRegionToFile(
  previewUrl: string,
  bbox: BoundingBox,
  pageNumber: number,
  signal?: AbortSignal,
): Promise<File> {
  return new Promise<File>((resolve, reject) => {
    if (signal?.aborted) {
      reject(new DOMException('Region crop aborted.', 'AbortError'))
      return
    }

    const img = new Image()
    img.crossOrigin = 'anonymous'
    let settled = false

    const cleanup = (): void => {
      signal?.removeEventListener('abort', onAbort)
      img.onload = null
      img.onerror = null
    }

    const onAbort = (): void => {
      if (settled) {
        return
      }
      settled = true
      cleanup()
      img.src = ''
      reject(new DOMException('Region crop aborted.', 'AbortError'))
    }

    img.onload = () => {
      if (settled) {
        return
      }
      if (signal?.aborted) {
        onAbort()
        return
      }
      settled = true
      cleanup()

      const naturalWidth = img.naturalWidth
      const naturalHeight = img.naturalHeight
      if (naturalWidth <= 0 || naturalHeight <= 0) {
        reject(new Error('Preview image has invalid dimensions for region crop.'))
        return
      }

      const clampedX = Math.min(1, Math.max(0, Number.isFinite(bbox.x) ? bbox.x : 0))
      const clampedY = Math.min(1, Math.max(0, Number.isFinite(bbox.y) ? bbox.y : 0))
      const clampedW = Math.min(1 - clampedX, Math.max(0, Number.isFinite(bbox.w) ? bbox.w : 0))
      const clampedH = Math.min(1 - clampedY, Math.max(0, Number.isFinite(bbox.h) ? bbox.h : 0))

      const sx = Math.min(naturalWidth - 1, Math.max(0, Math.round(clampedX * naturalWidth)))
      const sy = Math.min(naturalHeight - 1, Math.max(0, Math.round(clampedY * naturalHeight)))
      const sw = Math.max(1, Math.min(naturalWidth - sx, Math.round(clampedW * naturalWidth)))
      const sh = Math.max(1, Math.min(naturalHeight - sy, Math.round(clampedH * naturalHeight)))

      let scale = sw < 150 ? 3 : sw < 300 ? 2 : 1
      if (sh * scale > 4096) {
        scale = Math.max(1, 4096 / sh)
      }
      const targetWidth = Math.max(1, Math.round(sw * scale))
      const targetHeight = Math.max(1, Math.round(sh * scale))

      const canvas = document.createElement('canvas')
      const releaseCanvas = (): void => {
        canvas.width = 0
        canvas.height = 0
      }

      try {
        canvas.width = targetWidth
        canvas.height = targetHeight
        const ctx = canvas.getContext('2d')
        if (ctx === null) {
          releaseCanvas()
          reject(new Error('Could not initialize 2D canvas for region crop.'))
          return
        }

        ctx.fillStyle = '#ffffff'
        ctx.fillRect(0, 0, targetWidth, targetHeight)
        ctx.imageSmoothingEnabled = true
        ctx.imageSmoothingQuality = 'high'
        ctx.drawImage(img, sx, sy, sw, sh, 0, 0, targetWidth, targetHeight)

        canvas.toBlob((blob) => {
          releaseCanvas()
          if (signal?.aborted) {
            reject(new DOMException('Region crop aborted.', 'AbortError'))
            return
          }
          if (blob === null) {
            reject(new Error('Could not encode cropped region as PNG.'))
            return
          }
          resolve(new File([blob], `region-p${pageNumber}.png`, { type: 'image/png' }))
        }, 'image/png')
      } catch (cause) {
        releaseCanvas()
        reject(cause instanceof Error ? cause : new Error('Region crop failed.'))
      }
    }

    img.onerror = () => {
      if (settled) {
        return
      }
      settled = true
      cleanup()
      reject(new Error('Could not load document preview image for region crop.'))
    }

    signal?.addEventListener('abort', onAbort, { once: true })
    img.src = previewUrl
  })
}

async function runBrowserRegionOcr(
  previewUrl: string,
  pageNumber: number,
  bbox: BoundingBox,
  seq: number,
  controller: AbortController,
  requestScanId: string,
  note: string | null,
): Promise<void> {
  const startedAt = performance.now()
  const croppedFile = await cropPreviewRegionToFile(
    previewUrl,
    bbox,
    pageNumber,
    controller.signal,
  )
  if (
    seq !== reocrRequestSeq ||
    controller.signal.aborted ||
    activeScan.value?.scan_id !== requestScanId
  ) {
    return
  }

  const result = await regionBrowserOcr.scanWithBrowserWasm(croppedFile, {
    profile: 'balanced',
    syncToServer: false,
    zeroServerImage: true,
  })
  if (
    seq !== reocrRequestSeq ||
    controller.signal.aborted ||
    activeScan.value?.scan_id !== requestScanId
  ) {
    return
  }

  if (result === null) {
    if (regionBrowserOcr.status.value === 'cancelled') {
      return
    }
    throw new Error(
      regionBrowserOcr.error.value ?? 'Client-side browser_wasm region OCR failed.',
    )
  }

  const durationMs = Math.max(0, Math.round(performance.now() - startedAt))
  const text = result.text
  const confidence = result.average_confidence
  reocrResultSummary.value = {
    page: pageNumber,
    text,
    confidence,
    durationMs,
    driver: result.trace.driver || 'browser_wasm',
    note,
  }

  const snippet = text.trim()
  const notePrefix = note !== null ? `${note} — ` : ''
  statusMessage.value =
    snippet.length > 0
      ? `${notePrefix}Region re-OCR (${Math.round(confidence * 100)}%, ${durationMs} ms): "${snippet.slice(0, 80)}"`
      : `${notePrefix}Region re-OCR returned empty text (${durationMs} ms).`
}

async function handleReocrRegion(payload: { page: number; bbox: BoundingBox }): Promise<void> {
  const scan = activeScan.value
  if (scan === null) {
    return
  }

  reocrRequestSeq += 1
  const seq = reocrRequestSeq
  reocrAbortController?.abort()
  regionBrowserOcr.cancel()
  const controller = new AbortController()
  reocrAbortController = controller
  const requestScanId = scan.scan_id

  clearReocrCopyFeedback()
  isReocringRegion.value = true
  reocrResultSummary.value = null
  localError.value = null

  const driver = demoState.value.ocrDriver
  const dewarpedPageUrl = dewarpedPreviewUrlsByPage.value[String(payload.page)] ?? null
  const isPageDewarped = dewarpedPageUrl !== null && dewarpedPageUrl.length > 0
  const serverPreviewUrl = scan.preview_urls[String(payload.page)]
  const hasServerPreview = typeof serverPreviewUrl === 'string' && serverPreviewUrl.length > 0
  const previewUrl = isPageDewarped
    ? dewarpedPageUrl
    : resolveRegionPreviewUrl(scan, payload.page)
  const isCustomFixtureUpload = driver === 'fixture' && activeSampleId.value === null
  const isBrowserWasmScan =
    driver === 'browser_wasm' || scan.result?.trace.driver === 'browser_wasm'
  const shouldUseBrowserWasm =
    isPageDewarped || isBrowserWasmScan || isCustomFixtureUpload || !hasServerPreview

  try {
    if (shouldUseBrowserWasm) {
      if (previewUrl === null) {
        throw new Error(
          `No image preview available for client-side region OCR on page ${payload.page}.`,
        )
      }
      const note = isPageDewarped
        ? 'Dewarped page — read from dewarped image'
        : isCustomFixtureUpload && !isBrowserWasmScan
          ? 'Custom upload in fixture mode — ran client-side browser_wasm OCR'
          : null
      statusMessage.value =
        note !== null
          ? `${note} (page ${payload.page})...`
          : `Running client-side browser_wasm OCR on selected region (page ${payload.page})...`
      await runBrowserRegionOcr(
        previewUrl,
        payload.page,
        payload.bbox,
        seq,
        controller,
        requestScanId,
        note,
      )
      return
    }

    statusMessage.value = `Re-running OCR on selected region (page ${payload.page})...`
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
        driver,
        fixture_key: activeSampleId.value ?? undefined,
      }),
    })

    if (
      seq !== reocrRequestSeq ||
      controller.signal.aborted ||
      activeScan.value?.scan_id !== requestScanId
    ) {
      return
    }

    reocrResultSummary.value = {
      page: data.page,
      text: data.text,
      confidence: data.confidence,
      durationMs: data.duration_ms,
      driver: data.driver,
      note: null,
    }
    const snippet = data.text.trim()
    statusMessage.value = snippet.length > 0
      ? `Region re-OCR (${Math.round(data.confidence * 100)}%, ${Math.round(data.duration_ms)} ms): "${snippet.slice(0, 80)}"`
      : `Region re-OCR returned empty text (${Math.round(data.duration_ms)} ms).`
  } catch (cause) {
    if (
      isAbortError(cause) ||
      seq !== reocrRequestSeq ||
      activeScan.value?.scan_id !== requestScanId
    ) {
      return
    }

    const isReocrUnavailable =
      cause instanceof OcrApiError &&
      (cause.status === 503 || cause.code === 'reocr_unavailable')
    if (isReocrUnavailable && previewUrl !== null) {
      statusMessage.value = 'tesseract unavailable — running client-side browser_wasm OCR...'
      try {
        await runBrowserRegionOcr(
          previewUrl,
          payload.page,
          payload.bbox,
          seq,
          controller,
          requestScanId,
          'tesseract unavailable — ran client-side browser_wasm OCR',
        )
        return
      } catch (fallbackCause) {
        if (
          isAbortError(fallbackCause) ||
          seq !== reocrRequestSeq ||
          activeScan.value?.scan_id !== requestScanId
        ) {
          return
        }
        localError.value =
          fallbackCause instanceof Error
            ? fallbackCause.message
            : 'Client-side browser_wasm region OCR fallback failed.'
        statusMessage.value = null
        return
      }
    }

    localError.value =
      cause instanceof Error ? cause.message : 'Region re-OCR failed.'
    statusMessage.value = null
  } finally {
    if (seq === reocrRequestSeq) {
      reocrAbortController = null
      isReocringRegion.value = false
    }
  }
}

function appendReocrText(): void {
  const summary = reocrResultSummary.value
  const scan = activeScan.value
  if (summary === null || scan === null || scan.result === null) {
    return
  }
  const snippet = summary.text.trim()
  if (snippet.length === 0) {
    return
  }
  const existing = scan.result.text
  const separator = existing.trim().length > 0 ? (existing.endsWith('\n') ? '' : '\n') : ''
  handleTextUpdate(`${existing}${separator}${snippet}`)
  if (reocrCopyState.value === 'failed') {
    reocrCopyState.value = 'idle'
  }
  reocrActionFeedback.value = `Appended region text from page ${summary.page} to extracted text.`
  statusMessage.value = reocrActionFeedback.value
}

async function copyReocrText(): Promise<void> {
  const summary = reocrResultSummary.value
  if (summary === null) {
    return
  }
  const snippet = summary.text.trim()
  if (snippet.length === 0) {
    return
  }

  if (reocrCopyTimer !== null) {
    clearTimeout(reocrCopyTimer)
    reocrCopyTimer = null
  }

  const copySeq = reocrRequestSeq
  try {
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(snippet)
      if (copySeq !== reocrRequestSeq || reocrResultSummary.value === null) {
        return
      }
      reocrCopyState.value = 'copied'
      reocrActionFeedback.value = 'Copied region text to clipboard.'
    } else {
      throw new Error('Clipboard API unavailable.')
    }
  } catch {
    if (copySeq !== reocrRequestSeq || reocrResultSummary.value === null) {
      return
    }
    reocrCopyState.value = 'failed'
    reocrActionFeedback.value = 'Clipboard unavailable. Select and copy the snippet text manually.'
  }

  reocrCopyTimer = setTimeout(() => {
    reocrCopyState.value = 'idle'
    reocrCopyTimer = null
  }, 3000)
}

watch(
  () => activeScan.value?.scan_id,
  (nextId) => {
    resetReocrState()
    resetDewarpState()
    if (nextId !== undefined) {
      activePage.value = 1
    }
    aiDiffHunks.value = []
  },
)

watch(activePage, () => {
  cancelPendingDewarp()
})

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
  resetReocrState()
  resetDewarpState()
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
      clearManagedPdfPreviews()
      activeScan.value = result
      activePage.value = 1
      lastFailedSample = null
      passwordTriggerSampleId = null
      samplePasswordError.value = null
      statusMessage.value = `Scanned "${sample.title}" (${result.result?.pages.length ?? 1} page${(result.result?.pages.length ?? 1) === 1 ? '' : 's'}).`
      if (isPdfSource(result, file)) {
        void ensurePdfPreviews(result, file, pdfPreviewRequestSeq)
      }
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
    clearManagedPdfPreviews()
    activeScan.value = result
    activePage.value = 1
    lastFailedSample = null
    passwordTriggerSampleId = null
    samplePasswordError.value = null
    statusMessage.value = `Unlocked and scanned "${result.original_filename}".`
    const sourceFile = selectedFiles.value[0]
    if (sourceFile !== undefined && isPdfSource(result, sourceFile)) {
      void ensurePdfPreviews(result, sourceFile, pdfPreviewRequestSeq, secret)
    } else if (activeSampleId.value !== null && isPdfSource(result)) {
      void ensurePdfPreviews(
        result,
        `/demo/samples/${encodeURIComponent(activeSampleId.value)}`,
        pdfPreviewRequestSeq,
        secret,
      )
    }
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
  activeSampleId.value = null
  pdfPassword.value = ''
  samplePasswordError.value = null
  passwordTriggerSampleId = null
  resetReocrState()
  resetDewarpState()
  ocr.cancel()
  clearManagedPdfPreviews()
  if (Object.keys(scan.preview_urls).length === 0) {
    updateLocalPreviewFromFile(selectedFiles.value[0])
  } else {
    revokeLocalPreview()
  }
  activeScan.value = scan
  activePage.value = 1
  localError.value = null
  lastFailedSample = null
  statusMessage.value = `Scanned "${scan.original_filename}".`
  const uploadedFile = selectedFiles.value[0]
  if (uploadedFile !== undefined && isPdfSource(scan, uploadedFile)) {
    void ensurePdfPreviews(scan, uploadedFile, pdfPreviewRequestSeq)
  }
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

  if (scan.result?.trace.driver === 'browser_wasm') {
    localError.value =
      'Server export requires a server-side scan. Switch OCR driver to Fixture or PDF native to export all formats.'
    exportingFormat.value = null
    return
  }

  exportAbortController?.abort()
  const controller = new AbortController()
  exportAbortController = controller

  try {
    const url = joinOcrUrl(
      DEFAULT_OCR_PREFIX,
      `/scans/${encodeURIComponent(scan.scan_id)}/export/${encodeURIComponent(format)}`,
    )
    const response = await ocrFetch(url, { method: 'GET', signal: controller.signal })
    const blob = await response.blob()
    if (controller.signal.aborted) {
      return
    }
    revokeDownloadUrl()
    const downloadUrl = URL.createObjectURL(blob)
    pendingDownloadUrl = downloadUrl
    const safeBase = scan.original_filename.replace(/\.[^.]+$/, '') || 'scan-export'
    const matchedOpt = ALL_EXPORT_FORMAT_OPTIONS.find((item) => item.format === format)
    const extension = matchedOpt?.extension ?? format

    const anchor = document.createElement('a')
    anchor.href = downloadUrl
    anchor.download = `${safeBase}.${extension}`
    anchor.rel = 'noopener'
    document.body.appendChild(anchor)
    anchor.click()
    document.body.removeChild(anchor)

    revokeDownloadTimer = setTimeout(() => {
      revokeDownloadUrl()
    }, 1500)

    statusMessage.value = `Exported ${format.toUpperCase()} artifact.`
  } catch (cause) {
    if (isAbortError(cause)) {
      return
    }
    localError.value =
      cause instanceof Error ? cause.message : `Export to ${format.toUpperCase()} failed.`
  } finally {
    if (exportAbortController === controller) {
      exportAbortController = null
      exportingFormat.value = null
    }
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

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isSafeHttpUrl(raw: string | null): string | null {
  if (raw === null) {
    return null
  }
  const trimmed = raw.trim()
  if (
    trimmed.startsWith('https://') ||
    trimmed.startsWith('http://') ||
    (trimmed.startsWith('/') && !trimmed.startsWith('//'))
  ) {
    return trimmed
  }
  return null
}

function formatHandoffExpiry(iso: string | null): string {
  if (!iso) {
    return '15 minutes'
  }
  const parsed = new Date(iso)
  if (Number.isNaN(parsed.getTime())) {
    return iso
  }
  return parsed.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
}

async function handleCreateHandoff(): Promise<void> {
  if (isCreatingHandoff.value) {
    return
  }

  if (typeof document !== 'undefined' && document.activeElement instanceof HTMLElement) {
    lastHandoffTrigger = document.activeElement
  }

  handoffAbortController?.abort()
  const controller = new AbortController()
  handoffAbortController = controller

  isCreatingHandoff.value = true
  handoffError.value = null
  handoffNotice.value = 'Creating mobile handoff link...'
  handoffCopyAnnouncement.value = ''
  handoffCopyFailed.value = false

  try {
    const { data } = await ocrFetchJson<unknown>(
      joinOcrUrl(DEFAULT_OCR_PREFIX, '/handoff'),
      {
        method: 'POST',
        signal: controller.signal,
        body: JSON.stringify({
          target_key: 'contact',
          max_uploads: 1,
          expires_in_minutes: 15,
        }),
      },
    )

    if (controller.signal.aborted) {
      return
    }

    if (!isPlainRecord(data)) {
      throw new Error('Unexpected response returned from /ocr/handoff.')
    }

    const id =
      typeof data['id'] === 'string' && data['id'].length > 0
        ? data['id']
        : typeof data['handoff_id'] === 'string' && data['handoff_id'].length > 0
          ? data['handoff_id']
          : ''
    if (id.length === 0) {
      throw new Error('Handoff response did not include an identifier.')
    }

    const rawUrl =
      typeof data['url'] === 'string'
        ? data['url']
        : typeof data['qr_url'] === 'string'
          ? data['qr_url']
          : typeof data['upload_url'] === 'string'
            ? data['upload_url']
            : null
    const maxUploads =
      typeof data['max_uploads'] === 'number'
        ? data['max_uploads']
        : typeof data['max_uses'] === 'number'
          ? data['max_uses']
          : null
    const remainingUploads =
      typeof data['remaining_uploads'] === 'number'
        ? data['remaining_uploads']
        : maxUploads

    handoffLink.value = {
      id,
      url: isSafeHttpUrl(rawUrl),
      expiresAt: typeof data['expires_at'] === 'string' ? data['expires_at'] : null,
      remainingUploads,
      maxUploads,
    }
    handoffNotice.value = `Mobile handoff link ready (${remainingUploads ?? 1} upload remaining).`
  } catch (cause) {
    if (isAbortError(cause)) {
      return
    }
    handoffError.value =
      cause instanceof Error ? cause.message : 'Unable to create mobile handoff link.'
    handoffNotice.value = null
  } finally {
    if (handoffAbortController === controller) {
      handoffAbortController = null
      isCreatingHandoff.value = false
    }
  }
}

async function handleCopyHandoffUrl(): Promise<void> {
  const url = handoffLink.value?.url
  if (!url) {
    return
  }

  if (handoffCopyTimer !== null) {
    clearTimeout(handoffCopyTimer)
    handoffCopyTimer = null
  }

  try {
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(url)
      handoffCopyFailed.value = false
      handoffCopyAnnouncement.value = 'Mobile handoff URL copied to clipboard.'
    } else {
      throw new Error('Clipboard API unavailable.')
    }
  } catch {
    handoffCopyFailed.value = true
    handoffCopyAnnouncement.value = 'Clipboard unavailable. Copy the signed URL from the input field.'
    handoffUrlInputRef.value?.focus()
    handoffUrlInputRef.value?.select()
  }

  handoffCopyTimer = setTimeout(() => {
    handoffCopyAnnouncement.value = ''
    handoffCopyFailed.value = false
    handoffCopyTimer = null
  }, 4000)
}

async function handleCloseHandoff(): Promise<void> {
  handoffLink.value = null
  handoffCopyAnnouncement.value = ''
  handoffCopyFailed.value = false
  if (handoffCopyTimer !== null) {
    clearTimeout(handoffCopyTimer)
    handoffCopyTimer = null
  }
  await nextTick()
  if (lastHandoffTrigger !== null && lastHandoffTrigger.isConnected) {
    lastHandoffTrigger.focus()
  } else {
    dropzoneContainerRef.value?.querySelector<HTMLButtonElement>('button')?.focus()
  }
  lastHandoffTrigger = null
}

function handleSelectedExportSubmit(): void {
  const option = selectedExportOption.value
  if (option === null || activeScan.value === null || exportingFormat.value !== null) {
    return
  }
  void handleExport(option.format)
}

onBeforeUnmount(() => {
  pdfPassword.value = ''
  samplePasswordError.value = null
  sampleButtonRefs.clear()
  sampleAbortController?.abort()
  sampleAbortController = null
  handoffAbortController?.abort()
  handoffAbortController = null
  exportAbortController?.abort()
  exportAbortController = null
  lastHandoffTrigger = null
  if (handoffCopyTimer !== null) {
    clearTimeout(handoffCopyTimer)
    handoffCopyTimer = null
  }
  resetReocrState()
  resetDewarpState()
  clearManagedPdfPreviews()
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
          pre-process and redact on canvas, inspect word confidence boxes, and export in fourteen formats.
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
      <div ref="dropzoneContainerEl" class="flex flex-col gap-3 lg:col-span-8">
        <OcrDropzone
          v-model="selectedFiles"
          :driver="demoState.ocrDriver"
          :profile="selectedProfile"
          :capabilities="ocrCapabilities"
          :show-qr-handoff="true"
          :zero-server-image-default="zeroServerImageDefault"
          @scanned="handleScanned"
          @error="handleScanError"
          @create-handoff="handleCreateHandoff"
        />

        <!-- Mobile Handoff Link Result Card -->
        <div aria-live="polite" class="flex flex-col gap-2">
          <div
            v-if="handoffError"
            role="alert"
            class="ocr-severity-error flex flex-wrap items-center justify-between gap-2 rounded-lg px-4 py-2.5 text-xs"
          >
            <span>{{ handoffError }}</span>
            <button
              type="button"
              class="ocr-focus-ring min-h-7 rounded px-2 py-0.5 font-semibold underline underline-offset-2"
              @click="handoffError = null"
            >
              Dismiss
            </button>
          </div>

          <div
            v-if="handoffLink"
            class="demo-workspace-surface flex flex-col gap-3 p-4 sm:flex-row sm:items-start"
          >
            <div class="flex shrink-0 flex-col items-center gap-1 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-2.5 text-slate-800 dark:text-slate-100">
              <svg
                class="h-12 w-12"
                viewBox="0 0 64 64"
                fill="none"
                stroke="currentColor"
                stroke-width="2.5"
                aria-hidden="true"
              >
                <rect x="6" y="6" width="18" height="18" rx="2" />
                <rect x="12" y="12" width="6" height="6" fill="currentColor" />
                <rect x="40" y="6" width="18" height="18" rx="2" />
                <rect x="46" y="12" width="6" height="6" fill="currentColor" />
                <rect x="6" y="40" width="18" height="18" rx="2" />
                <rect x="12" y="46" width="6" height="6" fill="currentColor" />
                <rect x="30" y="30" width="6" height="6" fill="currentColor" />
                <rect x="42" y="42" width="14" height="6" fill="currentColor" />
                <rect x="30" y="50" width="10" height="6" fill="currentColor" />
              </svg>
              <span class="text-[10px] font-medium text-slate-700 dark:text-slate-300">
                Mobile handoff
              </span>
            </div>

            <div class="flex min-w-0 flex-1 flex-col gap-2">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="text-xs font-semibold text-slate-900 dark:text-slate-50">
                  Mobile handoff link ready
                </span>
                <button
                  type="button"
                  class="ocr-focus-ring min-h-7 rounded px-2 py-0.5 text-xs font-medium text-slate-700 underline underline-offset-2 dark:text-slate-200"
                  @click="handleCloseHandoff"
                >
                  Close
                </button>
              </div>
              <div v-if="handoffLink.url" class="flex flex-wrap items-center gap-2">
                <label :for="handoffUrlInputId" class="sr-only">Signed mobile handoff URL</label>
                <input
                  :id="handoffUrlInputId"
                  ref="handoffUrlInputEl"
                  type="text"
                  readonly
                  :value="handoffLink.url"
                  class="demo-control-input min-h-8 min-w-0 flex-1 px-2.5 py-1 font-mono text-xs"
                />
                <button
                  type="button"
                  class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg bg-teal-700 px-3 py-1 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
                  @click="handleCopyHandoffUrl"
                >
                  Copy handoff URL
                </button>
                <span
                  v-if="handoffCopyAnnouncement"
                  role="status"
                  class="text-xs font-medium"
                  :class="handoffCopyFailed ? 'text-amber-900 dark:text-amber-200' : 'text-emerald-800 dark:text-emerald-300'"
                >
                  {{ handoffCopyAnnouncement }}
                </span>
              </div>
              <p class="text-[11px] text-slate-600 dark:text-slate-300">
                Expires: <strong class="font-medium">{{ formatHandoffExpiry(handoffLink.expiresAt) }}</strong>
                · Remaining quota: <strong class="font-medium tabular-nums">{{ handoffLink.remainingUploads ?? '—' }} / {{ handoffLink.maxUploads ?? '—' }}</strong>
              </p>
            </div>
          </div>

          <p
            v-if="handoffNotice && !handoffLink"
            role="status"
            class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-3.5 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
          >
            {{ handoffNotice }}
          </p>
        </div>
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
            Review bounding-box confidence heatmaps, edit text inline, and export across all 14 standard and v2.0 formats.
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

      <div aria-live="polite" class="flex flex-col gap-2">
        <div
          v-if="reocrResultSummary"
          role="status"
          class="flex flex-col gap-2 rounded-lg border border-teal-300 bg-teal-50 px-3.5 py-2.5 text-xs text-teal-950 dark:border-teal-700 dark:bg-teal-950/60 dark:text-teal-100"
        >
          <div class="flex flex-wrap items-start justify-between gap-2.5">
            <div class="min-w-0 flex-1">
              <p class="leading-relaxed break-words">
                <strong>Region re-OCR (p{{ reocrResultSummary.page }}):</strong>
                <span class="ml-1 select-text">{{ reocrResultSummary.text.trim() || '(no text detected)' }}</span>
                <span class="ml-1.5 font-mono tabular-nums text-teal-900 dark:text-teal-200">
                  {{ Math.round(reocrResultSummary.confidence * 100) }}% · {{ Math.round(reocrResultSummary.durationMs) }} ms · {{ reocrResultSummary.driver }}
                </span>
              </p>
              <p
                v-if="reocrResultSummary.note"
                class="mt-1 text-[11px] font-medium text-teal-900 dark:text-teal-200"
              >
                {{ reocrResultSummary.note }}
              </p>
            </div>

            <div class="flex shrink-0 flex-wrap items-center gap-1.5">
              <button
                type="button"
                :disabled="!reocrHasText || !activeScan?.result"
                class="ocr-focus-ring inline-flex min-h-7 items-center rounded border border-teal-800 bg-teal-700 px-2.5 py-1 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-60 dark:border-teal-300 dark:bg-teal-400 dark:text-slate-950 dark:hover:bg-teal-300"
                @click="appendReocrText"
              >
                Append to text
              </button>
              <button
                type="button"
                :disabled="!reocrHasText"
                class="ocr-focus-ring inline-flex min-h-7 items-center rounded border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-900 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-slate-900 dark:text-slate-100 dark:hover:bg-slate-800"
                @click="copyReocrText"
              >
                {{ reocrCopyState === 'copied' ? 'Copied' : 'Copy text' }}
              </button>
              <button
                type="button"
                class="ocr-focus-ring inline-flex min-h-7 items-center rounded border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-900 hover:bg-slate-100 dark:bg-slate-900 dark:text-slate-100 dark:hover:bg-slate-800"
                @click="resetReocrState"
              >
                Dismiss
              </button>
            </div>
          </div>

          <p
            v-if="reocrActionFeedback"
            class="text-[11px] font-medium"
            :class="reocrCopyState === 'failed' ? 'text-amber-950 dark:text-amber-200' : 'text-teal-900 dark:text-teal-200'"
          >
            {{ reocrActionFeedback }}
          </p>
        </div>

        <p
          v-else-if="isReocringRegion"
          role="status"
          class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-3.5 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
        >
          Running region re-OCR...
        </p>

        <p
          v-if="isAutoOcringAfterDewarp"
          role="status"
          class="flex items-center gap-2 rounded-lg border border-teal-300 bg-teal-50 px-3.5 py-2 text-xs font-medium text-teal-950 dark:border-teal-700 dark:bg-teal-950/60 dark:text-teal-100"
        >
          <span
            class="h-3.5 w-3.5 shrink-0 animate-spin rounded-full border-2 border-teal-700 border-t-transparent dark:border-teal-400"
            aria-hidden="true"
          />
          <span>Running OCR on dewarped page {{ activePage }}…</span>
        </p>
      </div>

      <OcrResultSplitView
        :scan="activeScan"
        :editable="true"
        :show-heatmap="true"
        :active-page="activePage"
        :dewarp-enabled="true"
        :is-dewarping="isDewarping"
        :is-dewarped="isActivePageDewarped"
        @update:active-page="activePage = $event"
        @update:text="handleTextUpdate"
        @reocr-region="handleReocrRegion"
        @dewarp-apply="handleSplitViewDewarpApply"
        @dewarp-revert="handleSplitViewDewarpRevert"
        @save-as-template="handleSaveAsTemplate"
        @export="handleExport"
      />

      <!-- Extended Exports (all 14 ExportFormat options) -->
      <section
        aria-labelledby="quick-scan-extended-exports-heading"
        class="demo-workspace-surface flex flex-col gap-3 p-4"
      >
        <div class="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h3
              id="quick-scan-extended-exports-heading"
              class="text-sm font-semibold text-slate-900 dark:text-slate-50"
            >
              All export formats ({{ exportFormatOptions.length }})
            </h3>
            <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
              Includes v1.0 document outputs plus v2.0 spreadsheet, contact, calendar, archival PDF/A, XML, and audit trail exports.
            </p>
          </div>

          <form
            class="flex flex-wrap items-end gap-2"
            @submit.prevent="handleSelectedExportSubmit"
          >
            <div class="flex flex-col gap-1">
              <label
                :for="exportFormatSelectId"
                class="text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                Export format
              </label>
              <select
                :id="exportFormatSelectId"
                v-model="selectedExportFormat"
                class="demo-control-input min-h-8 min-w-52 px-2.5 py-1 text-xs font-medium"
              >
                <optgroup v-if="standardExportOptions.length > 0" label="Standard (v1.0)">
                  <option
                    v-for="opt in standardExportOptions"
                    :key="opt.format"
                    :value="opt.format"
                  >
                    {{ opt.label }} (.{{ opt.extension }}) — {{ opt.category }}
                  </option>
                </optgroup>
                <optgroup v-if="extendedExportOptions.length > 0" label="Extended (v2.0)">
                  <option
                    v-for="opt in extendedExportOptions"
                    :key="opt.format"
                    :value="opt.format"
                  >
                    {{ opt.label }} (.{{ opt.extension }}) — {{ opt.category }}
                  </option>
                </optgroup>
              </select>
            </div>

            <button
              type="submit"
              :disabled="!activeScan || exportingFormat !== null"
              :aria-busy="exportingFormat !== null"
              class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
            >
              {{ exportingFormat ? `Exporting ${exportingFormat.toUpperCase()}...` : 'Download export' }}
            </button>
          </form>
        </div>

        <ul class="flex flex-wrap gap-1.5" aria-label="Available export formats">
          <li v-for="opt in exportFormatOptions" :key="`chip-${opt.format}`">
            <button
              type="button"
              :disabled="!activeScan || exportingFormat !== null"
              class="ocr-focus-ring inline-flex min-h-7 items-center gap-1.5 rounded-md border px-2 py-1 text-[11px] font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-60"
              :class="
                opt.tier === 'v2.0'
                  ? 'border-teal-700 bg-teal-50 text-teal-950 hover:bg-teal-100 dark:border-teal-400 dark:bg-teal-950/50 dark:text-teal-100 dark:hover:bg-teal-900/60'
                  : 'border-(--demo-control-border) bg-(--demo-surface-inset) text-slate-800 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800'
              "
              @click="handleExport(opt.format)"
            >
              <span class="font-mono font-semibold">{{ opt.format }}</span><span aria-hidden="true" class="opacity-85">{{ opt.tier }}</span><span class="sr-only"> — {{ opt.label }}</span>
            </button>
          </li>
        </ul>
      </section>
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
        :capabilities="effectiveAiCapabilities"
        :saved-prompts="savedPrompts"
        :diff-hunks="aiDiffHunks"
        :active-page="activePage"
        @apply-text="handleTextUpdate"
        @open-redaction="handleOpenRedaction"
      />
    </section>
  </div>
</template>
