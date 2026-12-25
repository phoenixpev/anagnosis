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
  useOcrVoiceProofread,
} from '@phoenixpev/anagnosis'
import type {
  BoundingBox,
  CapabilitiesPayload,
  ExportFormat,
  OcrFontFamily,
  OcrPageResult,
  OcrProfile,
  OcrResult,
  OcrTemplateZone,
  OcrWord,
  ProvenanceEntry,
  QuadPoints,
  ScanResponse,
  TargetCommitResponse,
  TemplateMatchResult,
  TriagePageItem,
} from '@phoenixpev/anagnosis'
import {
  OcrDropzone,
  OcrModelMapper,
  OcrPageTriageBar,
  OcrPrivacyBadge,
  OcrResultSplitView,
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

const VOICE_RATE_OPTIONS: readonly number[] = [0.75, 1, 1.25, 1.5, 2]

interface ExportFormatDescriptor {
  format: ExportFormat
  label?: string
  mime_type?: string
  extension?: string
  version?: 'v1.0' | 'v2.0'
  available?: boolean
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

const {
  targetKey = 'invoice',
  templates = [],
  availableExportFormats = undefined,
  zeroServerImageDefault = false,
} = defineProps<{
  targetKey?: string
  templates?: DemoTemplateItem[]
  availableExportFormats?: readonly (ExportFormat | ExportFormatDescriptor)[]
  zeroServerImageDefault?: boolean
}>()

const voice = useOcrVoiceProofread()

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)
const inertiaCapabilities = computed(() => page.props.capabilities)

const ocr = useOcr({
  prefix: DEFAULT_OCR_PREFIX,
  driver: demoState.value.ocrDriver,
  profile: (inertiaCapabilities.value.defaultProfile || 'balanced') as OcrProfile,
  targetKey,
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
const activeSampleId = shallowRef<string | null>(null)
const loadingSampleId = shallowRef<string | null>(null)
const showAllSamples = shallowRef(false)
const matchCleared = shallowRef(false)

const activeFieldPath = shallowRef<string | null>(null)
const activeFieldBbox = shallowRef<BoundingBox | null>(null)

const lineStripMode = shallowRef(false)
const readingFont = shallowRef<OcrFontFamily>('default')
const showMinimap = shallowRef(false)
const triageOrder = ref<number[]>([])
const skippedPages = ref<number[]>([])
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
const localPreviewUrl = shallowRef<string | null>(null)

const commitToast = shallowRef<TargetCommitResponse | null>(null)
const isUndoing = shallowRef(false)

const saveTemplateDrawerOpen = shallowRef(false)
const saveTemplateName = shallowRef('')
const isSavingTemplate = shallowRef(false)
const pendingTemplateProvenance = ref<Record<string, ProvenanceEntry>>({})
const savedTemplateNotice = shallowRef<string | null>(null)

const localError = shallowRef<string | null>(null)
const statusMessage = shallowRef<string | null>(null)
const voiceAnnouncement = shallowRef('')
const copiedHint = shallowRef(false)
const copyAnnouncement = shallowRef('')
const exportingFormat = shallowRef<ExportFormat | null>(null)
const selectedExportFormat = shallowRef<ExportFormat>('xlsx')

const templateNameId = useId()
const readingFontSelectId = useId()
const voiceRateSelectId = useId()
const exportFormatSelectId = useId()
const templateNameInputRef = useTemplateRef<HTMLInputElement>('templateNameInputEl')
const mapperRef = useTemplateRef<InstanceType<typeof OcrModelMapper>>('mapperEl')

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
let exportAbortController: AbortController | null = null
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

const currentPageTokens = computed<readonly (string | OcrWord)[]>(() => {
  const scan = activeScan.value
  if (scan === null) {
    return []
  }
  const pageObj = scan.result?.pages.find((pg) => pg.page_number === activePage.value)
    ?? scan.result?.pages[0]
    ?? null
  if (pageObj !== null && pageObj.words.length > 0) {
    return pageObj.words
  }
  const rawText = scan.result?.text.trim() ?? ''
  return rawText.length > 0 ? rawText.split(/\s+/) : []
})

const activeSpokenWordText = computed<string | null>(() => {
  const idx = voice.activeWordIndex.value
  if (idx === null) {
    return null
  }
  const entry = currentPageTokens.value[idx]
  if (entry === undefined) {
    return null
  }
  return typeof entry === 'string' ? entry : entry.text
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

watch(
  () => [activeScan.value?.scan_id, activePage.value] as const,
  ([nextScanId, nextPage], [prevScanId, prevPage]) => {
    if (nextScanId !== prevScanId) {
      resetDewarpState()
    } else if (nextPage !== prevPage) {
      cancelPendingDewarp()
    }
    if ((nextScanId !== prevScanId || nextPage !== prevPage) && voice.isSpeaking.value) {
      voice.stop()
      voiceAnnouncement.value = 'Stopped'
    }
  },
)

function handleVoicePlay(): void {
  if (voice.isPaused.value) {
    voice.resume()
    voiceAnnouncement.value = 'Resumed'
    return
  }
  if (currentPageTokens.value.length === 0) {
    statusMessage.value = 'Load or scan a document before using read-aloud.'
    return
  }
  const started = voice.play(currentPageTokens.value, 0)
  if (started) {
    voiceAnnouncement.value = 'Started reading aloud'
  }
}

function handleVoicePauseResume(): void {
  if (voice.isPaused.value) {
    voice.resume()
    voiceAnnouncement.value = 'Resumed'
  } else {
    voice.pause()
    voiceAnnouncement.value = 'Paused'
  }
}

function handleVoiceStop(): void {
  const wasSpeaking = voice.isSpeaking.value
  voice.stop()
  if (wasSpeaking) {
    voiceAnnouncement.value = 'Stopped'
  }
}

function onVoiceRateChange(event: Event): void {
  const target = event.target
  if (!(target instanceof HTMLSelectElement)) {
    return
  }
  const parsed = Number(target.value)
  if (Number.isFinite(parsed)) {
    voice.setRate(parsed)
    voiceAnnouncement.value = `Rate changed to ${parsed}×`
  }
}

const triagePages = computed<TriagePageItem[]>(() => {
  const scan = activeScan.value
  const rawPages = scan?.result?.pages ?? []
  if (scan === null || rawPages.length === 0) {
    return []
  }

  const byNumber = new Map(rawPages.map((pg) => [pg.page_number, pg]))
  const skippedSet = new Set(skippedPages.value)
  const orderedNumbers =
    triageOrder.value.length === rawPages.length
      ? triageOrder.value
      : rawPages.map((pg) => pg.page_number)

  const items: TriagePageItem[] = []
  for (const pageNum of orderedNumbers) {
    const pg = byNumber.get(pageNum)
    if (pg === undefined) {
      continue
    }
    items.push({
      page_number: pg.page_number,
      label: `Page ${pg.page_number}`,
      preview_url: scan.preview_urls[String(pg.page_number)] ?? null,
      is_blank_candidate: pg.is_blank_candidate,
      skipped: skippedSet.has(pg.page_number),
      average_confidence: pg.average_confidence,
      ink_coverage_ratio: pg.ink_coverage_ratio,
      orientation_degrees: pg.orientation_degrees,
    })
  }
  return items
})

const reocrHasText = computed(() => (reocrResultSummary.value?.text.trim().length ?? 0) > 0)

const isActivePageDewarped = computed(() =>
  Boolean(dewarpedPreviewUrlsByPage.value[String(activePage.value)]),
)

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

function handleTextUpdate(nextText: string): void {
  const scan = activeScan.value
  if (scan === null) {
    return
  }
  activeScan.value = cloneScanWithText(scan, nextText)
}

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

const INVOICE_PREFERRED_FIELD_KEYS: readonly string[] = [
  'invoice_number',
  'issued_at',
  'due_at',
  'subtotal',
  'tax_amount',
  'total_amount',
  'currency',
]

function parseInvoiceMoneyValue(raw: string): string | null {
  const cleaned = raw.replace(/[^0-9.,-]/g, '').trim()
  if (cleaned.length === 0 || cleaned === '-' || cleaned === '.') {
    return null
  }
  let normalized = cleaned
  const lastComma = cleaned.lastIndexOf(',')
  const lastDot = cleaned.lastIndexOf('.')
  if (lastComma !== -1 && lastDot !== -1) {
    normalized =
      lastComma > lastDot
        ? cleaned.replace(/\./g, '').replace(',', '.')
        : cleaned.replace(/,/g, '')
  } else if (lastComma !== -1) {
    const decimals = cleaned.length - lastComma - 1
    normalized = decimals === 2 ? cleaned.replace(',', '.') : cleaned.replace(/,/g, '')
  }
  const value = Number.parseFloat(normalized)
  if (!Number.isFinite(value) || value < 0) {
    return null
  }
  return value.toFixed(2)
}

function parseIsoDateValue(raw: string): string | null {
  const match = /\b(\d{4})-(\d{2})-(\d{2})\b/.exec(raw.trim())
  if (match === null) {
    return null
  }
  const month = Number.parseInt(match[2] ?? '0', 10)
  const day = Number.parseInt(match[3] ?? '0', 10)
  if (month < 1 || month > 12 || day < 1 || day > 31) {
    return null
  }
  return match[0]
}

function detectInvoiceCurrency(text: string): string | null {
  const isoMatch = /\b(USD|GBP|EUR|CAD|AUD|CHF|JPY|NZD)\b/i.exec(text)
  if (isoMatch?.[1] !== undefined) {
    return isoMatch[1].toUpperCase()
  }
  if (text.includes('£')) return 'GBP'
  if (text.includes('€')) return 'EUR'
  if (text.includes('¥')) return 'JPY'
  if (text.includes('$')) return 'USD'
  return null
}

function extractTargetValuesFromOcr(result: OcrResult): Record<string, unknown> {
  if (Object.keys(result.extracted_fields).length > 0) {
    return { ...result.extracted_fields }
  }

  const values: Record<string, unknown> = {}
  const pageLines = result.pages.flatMap((pg) => pg.lines.map((line) => line.text.trim()))
  const lines = (pageLines.length > 0 ? pageLines : result.text.split(/\r?\n/))
    .map((line) => line.trim())
    .filter((line) => line.length > 0)

  const fullText = result.text || lines.join('\n')
  const currency = detectInvoiceCurrency(fullText)
  if (currency !== null) {
    values['currency'] = currency
  }

  for (const line of lines) {
    if (values['invoice_number'] === undefined) {
      const refMatch = /^(?:invoice|receipt|bill|ref(?:erence)?)\s*(?:no\.?|number|#)?\s*[:#]?\s*([A-Z0-9][A-Z0-9\-/]{2,})$/i.exec(
        line,
      )
      const candidate = refMatch?.[1]?.trim()
      if (candidate !== undefined && candidate.length <= 120 && /\d/.test(candidate)) {
        values['invoice_number'] = candidate
        continue
      }
    }

    if (values['issued_at'] === undefined) {
      const issuedMatch = /^(?:issued(?:\s+date)?|invoice\s+date|date)\s*:\s*(.+)$/i.exec(line)
      const dateValue = issuedMatch?.[1] !== undefined ? parseIsoDateValue(issuedMatch[1]) : null
      if (dateValue !== null) {
        values['issued_at'] = dateValue
        continue
      }
    }

    if (values['due_at'] === undefined) {
      const dueMatch = /^(?:due(?:\s+date)?|payment\s+due)\s*:\s*(.+)$/i.exec(line)
      const dateValue = dueMatch?.[1] !== undefined ? parseIsoDateValue(dueMatch[1]) : null
      if (dateValue !== null) {
        values['due_at'] = dateValue
        continue
      }
    }

    if (values['subtotal'] === undefined) {
      const subtotalMatch = /^sub[\s-]?total\b[^0-9]*([\d,]+[.,]\d{2})/i.exec(line)
      const money = subtotalMatch?.[1] !== undefined ? parseInvoiceMoneyValue(subtotalMatch[1]) : null
      if (money !== null) {
        values['subtotal'] = money
        continue
      }
    }

    if (values['tax_amount'] === undefined && !/\b(?:invoice|ref|id)\b/i.test(line)) {
      const taxMatch = /^(?:sales\s+)?(?:tax|vat|gst|hst|pst)\b(?:\s*\([^)]*\))?\s*:?\s*(?:[$£€¥]|USD|GBP|EUR|CAD|AUD|CHF|JPY|NZD)?\s*([\d,]+[.,]\d{2})/i.exec(
        line,
      )
      const money = taxMatch?.[1] !== undefined ? parseInvoiceMoneyValue(taxMatch[1]) : null
      if (money !== null) {
        values['tax_amount'] = money
        continue
      }
    }

    const totalMatch = /^(?:grand\s+|net\s+)?(?:total(?:\s+due)?|amount\s+due|balance\s+due)\b\s*:?\s*(?:[$£€¥]|USD|GBP|EUR|CAD|AUD|CHF|JPY|NZD)?\s*([\d,]+[.,]\d{2})/i.exec(
      line,
    )
    const totalMoney = totalMatch?.[1] !== undefined ? parseInvoiceMoneyValue(totalMatch[1]) : null
    if (totalMoney !== null) {
      values['total_amount'] = totalMoney
    }
  }

  return values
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

  const extracted = extractTargetValuesFromOcr(nextResult)
  mapperRef.value?.applyValuesFromScan(extracted, {
    selectFirst: true,
    preferredKeys: INVOICE_PREFERRED_FIELD_KEYS,
  })
  const selectedKey = activeFieldPath.value

  const trimmedText = freshResult.text.trim()
  const wordCount =
    trimmedText.length > 0 ? trimmedText.split(/\s+/).length : freshPage.words.length
  const rawConf = freshResult.average_confidence
  const pct = Math.round(
    Number.isFinite(rawConf) ? (rawConf <= 1 ? rawConf * 100 : rawConf) : 0,
  )
  localError.value = null
  const mappedCount = Object.keys(extracted).length
  if (selectedKey !== null && mappedCount > 0) {
    statusMessage.value = `${methodSummary} OCR updated (${pct}% confidence, ${wordCount} word${wordCount === 1 ? '' : 's'}) — mapped fields & selected ${selectedKey}.`
  } else if (selectedKey !== null) {
    statusMessage.value = `${methodSummary} OCR updated (${pct}% confidence, ${wordCount} word${wordCount === 1 ? '' : 's'}) — selected ${selectedKey} for review.`
  } else {
    statusMessage.value = `${methodSummary} OCR updated (${pct}% confidence, ${wordCount} word${wordCount === 1 ? '' : 's'}).`
  }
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
  const prevOriginalResult = originalResultBeforeDewarp.value
  let restoredOcr = false
  let shouldRestoreExtractedFields = false

  if (scan !== null) {
    const nextPreviewUrls =
      originalUrl !== undefined
        ? {
            ...scan.preview_urls,
            [pageKey]: originalUrl,
          }
        : scan.preview_urls

    let nextResult = scan.result
    if (remainingDewarpedCount === 0 && prevOriginalResult !== null) {
      nextResult = cloneOcrResult(prevOriginalResult)
      originalResultBeforeDewarp.value = null
      restoredOcr = true
      shouldRestoreExtractedFields = true
    } else if (prevOriginalResult !== null && scan.result !== null) {
      const origPage = prevOriginalResult.pages.find(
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

    if (
      shouldRestoreExtractedFields &&
      prevOriginalResult !== null &&
      Object.keys(prevOriginalResult.extracted_fields).length > 0
    ) {
      mapperRef.value?.applyValuesFromScan(prevOriginalResult.extracted_fields, {
        selectFirst: false,
      })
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

function resetTriageForScan(scan: ScanResponse | null): void {
  resetReocrState()
  resetDewarpState()
  exportAbortController?.abort()
  exportAbortController = null
  exportingFormat.value = null
  skippedPages.value = []
  triageOrder.value = scan?.result?.pages.map((pg) => pg.page_number) ?? []
}

function handleTriageReorder(order: number[]): void {
  triageOrder.value = [...order]
  statusMessage.value = `Reordered pages: ${order.join(', ')}.`
}

function handleTriageSplit(afterPage: number): void {
  statusMessage.value = `Marked split boundary after page ${afterPage}.`
}

function handleCollateDuplex(): void {
  const current =
    triageOrder.value.length > 0
      ? [...triageOrder.value]
      : (activeScan.value?.result?.pages.map((pg) => pg.page_number) ?? [])
  if (current.length < 2) {
    return
  }
  const mid = Math.ceil(current.length / 2)
  const fronts = current.slice(0, mid)
  const backs = current.slice(mid).reverse()
  const collated: number[] = []
  for (let i = 0; i < fronts.length; i += 1) {
    const front = fronts[i]
    if (front !== undefined) {
      collated.push(front)
    }
    const back = backs[i]
    if (back !== undefined) {
      collated.push(back)
    }
  }
  triageOrder.value = collated
  statusMessage.value = `Collated duplex order: ${collated.join(', ')}.`
}

function handleToggleBlank(pageNumber: number): void {
  if (skippedPages.value.includes(pageNumber)) {
    skippedPages.value = skippedPages.value.filter((n) => n !== pageNumber)
    statusMessage.value = `Included page ${pageNumber} in triage set.`
  } else {
    skippedPages.value = [...skippedPages.value, pageNumber]
    statusMessage.value = `Marked page ${pageNumber} as skipped.`
  }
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

function onReadingFontChange(event: Event): void {
  const target = event.target
  if (!(target instanceof HTMLSelectElement)) {
    return
  }
  const value = target.value
  if (value === 'default' || value === 'mono' || value === 'dyslexic') {
    readingFont.value = value
  }
}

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
  resetReocrState()
  resetDewarpState()
  ocr.cancel()

  const controller = new AbortController()
  sampleAbortController = controller

  loadingSampleId.value = sample.id
  activeSampleId.value = sample.id
  localError.value = null
  matchCleared.value = false
  activeFieldBbox.value = null
  commitToast.value = null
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
    updateLocalPreviewFromFile(file)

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
      clearManagedPdfPreviews()
      activeScan.value = result
      activePage.value = 1
      resetTriageForScan(result)
      const matchName = result.result?.template_match?.applied_template_name
      statusMessage.value = matchName
        ? `Loaded "${sample.title}" and auto-applied template "${matchName}".`
        : `Loaded "${sample.title}". Click any field's Map button, then click OCR words to bind them.`
      if (isPdfSource(result, file)) {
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
  activeSampleId.value = null
  ocr.cancel()
  clearManagedPdfPreviews()
  if (Object.keys(scan.preview_urls).length === 0) {
    updateLocalPreviewFromFile(selectedFiles.value[0])
  } else {
    revokeLocalPreview()
  }
  activeScan.value = scan
  activePage.value = 1
  resetTriageForScan(scan)
  matchCleared.value = false
  activeFieldBbox.value = null
  commitToast.value = null
  localError.value = null
  statusMessage.value = `Scanned "${scan.original_filename}". Select a field to bind words from the document.`
  const uploadedFile = selectedFiles.value[0]
  if (uploadedFile !== undefined && isPdfSource(scan, uploadedFile)) {
    void ensurePdfPreviews(scan, uploadedFile, pdfPreviewRequestSeq)
  }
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
    clearManagedPdfPreviews()
    activeScan.value = result
    resetTriageForScan(result)
    statusMessage.value = 'Template applied to invoice scan.'
    if (isPdfSource(result, file)) {
      void ensurePdfPreviews(result, file, pdfPreviewRequestSeq)
    }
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
  if (isUndoing.value || !commitToast.value?.undo_token) {
    return
  }

  isUndoing.value = true
  localError.value = null
  try {
    const data = await mapperRef.value?.undoCommit()
    if (data?.undone) {
      commitToast.value = null
      statusMessage.value = data.message ?? 'Invoice commit undone.'
    } else if (data) {
      commitToast.value = null
      localError.value = data.message ?? 'Could not undo this commit.'
    } else {
      localError.value = 'Could not undo this commit.'
    }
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
  void nextTick(() => {
    const input = templateNameInputRef.value
    if (input !== null) {
      input.scrollIntoView({ block: 'nearest' })
      input.focus()
    }
  })
}

function handleSaveAsTemplateFromSplit(): void {
  openSaveTemplateDrawer(mapperRef.value?.getProvenance() ?? {})
}

function handleSaveAsTemplateFromMapper(payload: {
  targetKey: string
  values: Record<string, unknown>
  provenance: Record<string, ProvenanceEntry>
}): void {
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
    const safeBase = scan.original_filename.replace(/\.[^.]+$/, '') || 'invoice-scan'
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

function handleSelectedExportSubmit(): void {
  const option = selectedExportOption.value
  if (option === null || activeScan.value === null || exportingFormat.value !== null) {
    return
  }
  void handleExport(option.format)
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
  voice.stop()
  sampleAbortController?.abort()
  sampleAbortController = null
  resetReocrState()
  resetDewarpState()
  clearManagedPdfPreviews()
  exportAbortController?.abort()
  exportAbortController = null
  revokeDownloadUrl()
  revokeLocalPreview()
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
          class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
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
          class="ocr-focus-ring rounded-lg border border-(--demo-control-border) px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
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
      :zero-server-image-default="zeroServerImageDefault"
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
          class="ocr-focus-ring w-fit rounded-md border border-current/70 bg-white/75 px-2.5 py-1 font-medium text-red-900 hover:bg-white dark:bg-red-950/60 dark:text-red-100"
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
          ref="templateNameInputEl"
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
          class="ocr-focus-ring rounded-lg border border-(--demo-control-border) px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
          @click="saveTemplateDrawerOpen = false"
        >
          Cancel
        </button>
      </div>
    </section>

    <!-- Page Triage Bar (active for single or multi-page scans) -->
    <OcrPageTriageBar
      v-if="activeScan && triagePages.length > 0"
      :pages="triagePages"
      :active-page="activePage"
      @select="activePage = $event"
      @reorder="handleTriageReorder"
      @split="handleTriageSplit"
      @collate-duplex="handleCollateDuplex"
      @toggle-blank="handleToggleBlank"
    />

    <!-- Split Workspace: OCR Result Split View + Model Mapper -->
    <section aria-label="Invoice mapping split workspace" class="grid grid-cols-1 gap-5 xl:grid-cols-12">
      <h2 class="sr-only">Document proofreading and field mapping</h2>
      <div class="flex min-w-0 flex-col gap-3 xl:col-span-7">
        <!-- Viewer Display Controls -->
        <div
          role="group"
          aria-label="Viewer display controls"
          class="demo-workspace-surface flex flex-wrap items-center justify-between gap-2.5 px-3.5 py-2.5"
        >
          <div class="flex flex-wrap items-center gap-2">
            <button
              type="button"
              :aria-pressed="lineStripMode"
              class="ocr-focus-ring rounded-lg border px-2.5 py-1 text-xs font-medium transition-colors"
              :class="
                lineStripMode
                  ? 'border-teal-700 bg-teal-50 text-teal-950 dark:border-teal-400 dark:bg-teal-950/60 dark:text-teal-100'
                  : 'border-(--demo-control-border) bg-(--demo-surface) text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800'
              "
              @click="lineStripMode = !lineStripMode"
            >
              Line strip
            </button>

            <button
              type="button"
              :aria-pressed="showMinimap"
              class="ocr-focus-ring rounded-lg border px-2.5 py-1 text-xs font-medium transition-colors"
              :class="
                showMinimap
                  ? 'border-teal-700 bg-teal-50 text-teal-950 dark:border-teal-400 dark:bg-teal-950/60 dark:text-teal-100'
                  : 'border-(--demo-control-border) bg-(--demo-surface) text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800'
              "
              @click="showMinimap = !showMinimap"
            >
              Minimap
            </button>
          </div>

          <div class="flex items-center gap-1.5">
            <label
              :for="readingFontSelectId"
              class="text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              Font
            </label>
            <select
              :id="readingFontSelectId"
              :value="readingFont"
              class="demo-control-input px-2 py-1 text-xs font-medium"
              @change="onReadingFontChange"
            >
              <option value="default">Default</option>
              <option value="mono">Mono</option>
              <option value="dyslexic">Dyslexic</option>
            </select>
          </div>
        </div>

        <!-- Voice Read-Aloud Proofreading Controls -->
        <div
          role="region"
          aria-label="Voice read-aloud proofreading"
          class="demo-workspace-surface flex flex-col gap-2 px-3.5 py-2.5"
        >
          <p
            v-if="!voice.isSupported.value"
            role="status"
            class="text-xs font-medium text-slate-700 dark:text-slate-300"
          >
            Voice read-aloud is unavailable in this browser.
          </p>

          <template v-else>
            <div class="flex flex-wrap items-center justify-between gap-2.5">
              <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-semibold text-slate-900 dark:text-slate-50">
                  Read aloud
                </span>

                <button
                  type="button"
                  :disabled="currentPageTokens.length === 0 || (voice.isSpeaking.value && !voice.isPaused.value)"
                  class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg bg-teal-700 px-3 py-1 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
                  @click="handleVoicePlay"
                >
                  Play
                </button>

                <button
                  type="button"
                  :disabled="!voice.isSpeaking.value"
                  class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
                  @click="handleVoicePauseResume"
                >
                  {{ voice.isPaused.value ? 'Resume' : 'Pause' }}
                </button>

                <button
                  type="button"
                  :disabled="!voice.isSpeaking.value"
                  class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
                  @click="handleVoiceStop"
                >
                  Stop
                </button>
              </div>

              <div class="flex items-center gap-1.5">
                <label
                  :for="voiceRateSelectId"
                  class="text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Rate
                </label>
                <select
                  :id="voiceRateSelectId"
                  :value="voice.rate.value"
                  class="demo-control-input min-h-8 px-2 py-1 text-xs font-medium tabular-nums"
                  @change="onVoiceRateChange"
                >
                  <option
                    v-for="rateOption in VOICE_RATE_OPTIONS"
                    :key="rateOption"
                    :value="rateOption"
                  >
                    {{ rateOption }}×
                  </option>
                </select>
              </div>
            </div>

            <div class="flex flex-wrap items-center gap-2 text-xs">
              <span
                v-if="voice.isSpeaking.value && activeSpokenWordText !== null"
                class="inline-flex items-center gap-1.5 rounded border px-2 py-0.5 font-semibold"
                :style="{
                  backgroundColor: 'var(--ocr-voice-active-bg)',
                  color: 'var(--ocr-voice-active-fg)',
                  borderColor: 'var(--ocr-voice-active-border)',
                }"
              >
                <span>{{ voice.isPaused.value ? 'Paused on:' : 'Now reading:' }}</span>
                <span class="font-mono">{{ activeSpokenWordText }}</span>
                <span class="tabular-nums opacity-85">
                  ({{ (voice.activeWordIndex.value ?? 0) + 1 }} / {{ currentPageTokens.length }})
                </span>
              </span>
              <span v-else class="text-slate-600 dark:text-slate-400">
                {{
                  currentPageTokens.length > 0
                    ? `Ready to proofread ${currentPageTokens.length} words on page ${activePage}.`
                    : 'Scan a document to enable word-by-word read-aloud.'
                }}
              </span>
            </div>

            <p class="sr-only" aria-live="polite" aria-atomic="true">
              {{ voiceAnnouncement }}
            </p>

            <p v-if="voice.error.value" role="alert" class="ocr-severity-error rounded px-2.5 py-1.5 text-xs">
              {{ voice.error.value }}
            </p>
          </template>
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
          :active-field-bbox="activeFieldBbox"
          :line-strip-mode="lineStripMode"
          :font-family="readingFont"
          :show-minimap="showMinimap"
          :dewarp-enabled="true"
          :is-dewarping="isDewarping"
          :is-dewarped="isActivePageDewarped"
          @update:active-page="activePage = $event"
          @update:text="handleTextUpdate"
          @update:line-strip-mode="lineStripMode = $event"
          @update:font-family="readingFont = $event"
          @update:show-minimap="showMinimap = $event"
          @word-click="handleWordClick"
          @reocr-region="handleReocrRegion"
          @dewarp-apply="handleSplitViewDewarpApply"
          @dewarp-revert="handleSplitViewDewarpRevert"
          @save-as-template="handleSaveAsTemplateFromSplit"
          @export="handleExport"
        />

        <!-- Extended Exports (all 14 ExportFormat options) -->
        <section
          aria-labelledby="importer-extended-exports-heading"
          class="demo-workspace-surface flex flex-col gap-3 p-4"
        >
          <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
              <h3
                id="importer-extended-exports-heading"
                class="text-sm font-semibold text-slate-900 dark:text-slate-50"
              >
                All export formats ({{ exportFormatOptions.length }})
              </h3>
              <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
                Download standard v1.0 outputs or v2.0 archival, XML, spreadsheet, contact, calendar, and audit PDF exports.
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
        </section>
      </div>

      <div class="importer-mapper-shell min-w-0 xl:col-span-5">
        <OcrModelMapper
          ref="mapperEl"
          :scan="activeScan"
          :target-key="targetKey"
          :autosave="true"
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
