<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3'
import {
  DEFAULT_OCR_PREFIX,
  OcrApiError,
  clamp,
  clampBbox,
  defaultQuadForRect,
  dewarpImageFromUrl,
  isAbortError,
  joinOcrUrl,
  ocrFetchJson,
  renderPdfToPreviewUrls,
  useOcr,
} from '@phoenixpev/anagnosis'
import type {
  AutoFlattenMethod,
  BoundingBox,
  OcrLine,
  OcrPageResult,
  OcrProfile,
  OcrResult,
  OcrTemplateData,
  OcrTemplateZone,
  OcrWord,
  Point2D,
  QuadPoints,
  ScanResponse,
} from '@phoenixpev/anagnosis'
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onMounted,
  ref,
  shallowRef,
  useId,
  useTemplateRef,
} from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoPageProps, DemoSampleItem } from '@/types/demo'

defineOptions({ layout: DemoLayout })

type WorkflowStep = 'upload' | 'edit' | 'preview'
type DocKind = 'invoice' | 'receipt'
type DewarpMethod = AutoFlattenMethod | 'perspective'

interface LineItemDraft {
  id: string
  description: string
  qty: string
  unitPrice: string
  amount: string
  bbox: BoundingBox | null
  page: number
}

interface FieldBboxEntry {
  page: number
  bbox: BoundingBox
  label: string
}

interface ActiveFieldTarget {
  kind: 'header' | 'line'
  key: string
  label: string
  lineId?: string
  column?: 'description' | 'qty' | 'unitPrice' | 'amount'
}

interface ReocrResultData {
  page: number
  bbox: BoundingBox
  text: string
  confidence: number | null
  durationMs: number | null
  driver: string
  note: string | null
}

interface MappedDocumentDraft {
  docKind: DocKind
  vendorName: string
  invoiceNumber: string
  issuedAt: string
  dueAt: string
  currency: string
  taxAmount: string
  totalAmount: string
  detectedSubtotal: string
  lineItems: LineItemDraft[]
  fieldBboxes: Record<string, FieldBboxEntry>
}

interface MappedSnapshot extends MappedDocumentDraft {
  result: OcrResult
  originalRawText: string
  rawText: string
  templateName: string
  hasRescannedDewarped: boolean
  isRawTextOpen: boolean
}

interface ClientDewarpOutcome {
  applied: boolean
  methodSummary: string
}

interface ReocrApiResponse {
  page: number
  text: string
  confidence?: number
  average_confidence?: number
  duration_ms?: number
  driver?: string
}

interface PreprocessPreviewApiResponse {
  after_preview_url?: string | null
  before_preview_url?: string | null
  before_score?: number | null
  after_score?: number | null
  confidence_delta?: number | null
  width_px?: number | null
  height_px?: number | null
  applied_stages?: readonly string[]
}

const DEWARP_CORNER_LABELS: readonly [string, string, string, string] = [
  'Top-left corner',
  'Top-right corner',
  'Bottom-right corner',
  'Bottom-left corner',
]

const DEFAULT_INVOICE_SAMPLE: DemoSampleItem = {
  id: '03-acme-invoice-1',
  filename: '03-acme-invoice-1.pdf',
  title: 'Acme Supplies Invoice #INV-2026-001',
  category: 'invoice',
  mimeType: 'application/pdf',
  description: 'Structured single-page invoice PDF with vendor header, line-items table, and totals.',
}

const DEFAULT_RECEIPT_SAMPLE: DemoSampleItem = {
  id: '01-clean-receipt',
  filename: '01-clean-receipt.png',
  title: 'Clean Retail Receipt',
  category: 'receipt',
  mimeType: 'image/png',
  description: 'High-contrast retail receipt with itemized lines, subtotal, tax, and total.',
}

const DEFAULT_BOOK_SAMPLE: DemoSampleItem = {
  id: '11-warped-book-page',
  filename: '11-warped-book-page.jpg',
  title: 'Warped Book Page (Curved)',
  category: 'book',
  mimeType: 'image/jpeg',
  description:
    'Real-world severely curved book page photo (MIT sample from mzucker/page_dewarp) for testing perspective and book-curve dewarping.',
}

const DEFAULT_SEVERE_BOOK_SAMPLE: DemoSampleItem = {
  id: '12-severely-warped-book',
  filename: '12-severely-warped-book.jpg',
  title: 'Severely Warped Book Page (S-Curve)',
  category: 'book',
  mimeType: 'image/jpeg',
  description:
    'Real-world heavily warped book page photo (MIT sample boston_cooking_b.jpg from mzucker/page_dewarp) with strong spine hook and diverging fan curvature.',
}

const DEFAULT_EXTREME_RECEIPT_SAMPLE: DemoSampleItem = {
  id: '13-extreme-warped-receipt',
  filename: '13-extreme-warped-receipt.jpg',
  title: 'Extreme Warped Receipt (Skew + Wave)',
  category: 'receipt',
  mimeType: 'image/jpeg',
  description:
    'Severely distorted receipt on a dark desk combining steep 4-corner perspective skew, deep wave curvature, and diagonal shadow.',
}

function isBookSampleId(id: string | null): boolean {
  return id === DEFAULT_BOOK_SAMPLE.id || id === DEFAULT_SEVERE_BOOK_SAMPLE.id
}

const SUMMARY_LINE_PATTERN =
  /^(?:sub[\s-]?t[0o]tal|tax|vat|gst|hst|pst|sales\s+tax|[ti][0o]tal|grand\s+[ti][0o]tal|amount\s+due|balance\s+due|net\s+[ti][0o]tal|discount|shipping|delivery|tip|gratuity|payment|paid|change|tendered|card|cash|auth\s+code|thank\s+you)\b/i

const TABLE_HEADER_PATTERN = /\b(?:description|item)\b.*\b(?:amount|price|total)\b/i

const SUBTOTAL_LINE_PATTERN =
  /^sub[\s-]?t[0o]tal\b(?:\s*\([^)]*\))?[^0-9]*([\d.,]+[.,]\d{2})/i

const TAX_LINE_PATTERN =
  /^(?:sales\s+)?(?:tax|vat|gst|hst|pst)\b(?:\s*(?:\([^)]*\)|\d+(?:[.,]\d+)?%))?[\s.:,|_/-]*(?:[$£€¥]|USD|GBP|EUR|[Ss](?=\s*\d))?\s*([\d.,]+[.,]\d{2})/i

const TOTAL_LINE_PATTERN =
  /^(?:grand\s+|net\s+)?(?:[ti][0o]tal(?:\s+due)?|amount\s+due|balance\s+due)\b[\s.:,|_/-]*(?:[$£€¥]|USD|GBP|EUR|[Ss](?=\s*\d))?\s*([\d.,]+[.,]\d{2})/i

const CURRENCY_CODE_PATTERN = /\b(USD|GBP|EUR|CAD|AUD|CHF|JPY|NZD)\b/i

const MIN_DRAWN_BOX_RATIO = 0.015

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)

const fixtureOcr = useOcr({
  prefix: DEFAULT_OCR_PREFIX,
  driver: 'fixture',
  profile: 'balanced',
})

const browserOcr = useOcr({
  prefix: DEFAULT_OCR_PREFIX,
  driver: 'browser_wasm',
  profile: 'balanced',
})

const regionBrowserOcr = useOcr({
  prefix: DEFAULT_OCR_PREFIX,
  driver: 'browser_wasm',
  profile: 'balanced',
})

const idPrefix = useId()
const fileInputId = `${idPrefix}-file`
const vendorId = `${idPrefix}-vendor`
const referenceId = `${idPrefix}-reference`
const issuedId = `${idPrefix}-issued`
const dueId = `${idPrefix}-due`
const currencyId = `${idPrefix}-currency`
const taxId = `${idPrefix}-tax`
const totalId = `${idPrefix}-total`
const rawTextId = `${idPrefix}-raw-text`
const templateNameId = `${idPrefix}-template-name`
const dewarpCompareSliderId = `${idPrefix}-dewarp-compare`
const dewarpCornerHintId = `${idPrefix}-dewarp-corner-hint`

const fileInputRef = useTemplateRef<HTMLInputElement>('fileInput')
const previewFrameRef = useTemplateRef<HTMLDivElement>('previewFrame')
const dewarpToggleRef = useTemplateRef<HTMLButtonElement>('dewarpToggleBtn')

const step = shallowRef<WorkflowStep>('edit')
const isInitializing = shallowRef(true)
const isScanning = shallowRef(false)
const scanningMessage = shallowRef('Loading example invoice...')
const isDraggingFile = shallowRef(false)
const scanError = shallowRef<string | null>(null)
const lastFailedSampleId = shallowRef<string | null>(DEFAULT_INVOICE_SAMPLE.id)
const statusAnnouncement = shallowRef('')

const activeScan = shallowRef<ScanResponse | null>(null)
const activeSourceKind = shallowRef<'sample' | 'upload'>('sample')
const activeSampleId = shallowRef<string | null>(DEFAULT_INVOICE_SAMPLE.id)
const activeFilename = shallowRef<string>(DEFAULT_INVOICE_SAMPLE.filename)
const activePage = shallowRef(1)
const pdfPreviewUrls = shallowRef<Record<string, string>>({})
const localImagePreviewUrl = shallowRef<string | null>(null)
const naturalImageSize = shallowRef<{ width: number; height: number } | null>(null)

const docKind = shallowRef<DocKind>('invoice')
const vendorName = shallowRef('')
const invoiceNumber = shallowRef('')
const issuedAt = shallowRef('')
const dueAt = shallowRef('')
const currency = shallowRef('USD')
const taxAmount = shallowRef('')
const totalAmount = shallowRef('')
const detectedSubtotal = shallowRef('')
const lineItems = ref<LineItemDraft[]>([])
const fieldBboxes = shallowRef<Record<string, FieldBboxEntry>>({})

const originalRawText = shallowRef('')
const rawText = shallowRef('')
const isRawTextOpen = shallowRef(false)
const templateName = shallowRef('')
const savedTemplate = shallowRef<OcrTemplateData | null>(null)
const isSavingTemplate = shallowRef(false)
const saveError = shallowRef<string | null>(null)

const activeFieldTarget = shallowRef<ActiveFieldTarget | null>(null)
const hoveredFieldKey = shallowRef<string | null>(null)

const isDrawMode = shallowRef(false)
const isDewarpMode = shallowRef(false)
const isDewarping = shallowRef(false)
const isPerspectiveMode = shallowRef(false)
const isRescanningDewarped = shallowRef(false)
const dewarpQuad = shallowRef<QuadPoints>(defaultQuadForRect(1, 1))
const comparePercent = shallowRef(50)
const dewarpMethodByPage = shallowRef<Record<string, DewarpMethod>>({})
const dewarpedImageSizeByPage = shallowRef<Record<string, { width: number; height: number }>>({})
const dewarpMethod = computed<DewarpMethod | null>(
  () => dewarpMethodByPage.value[String(activePage.value)] ?? null,
)
const dewarpedImageSize = computed<{ width: number; height: number } | null>(
  () => dewarpedImageSizeByPage.value[String(activePage.value)] ?? null,
)
const hasRescannedDewarped = shallowRef(false)
const dewarpNotice = shallowRef<string | null>(null)
const dewarpError = shallowRef<string | null>(null)
const dewarpedPreviewUrlsByPage = shallowRef<Record<string, string>>({})
const dewarpBlobVersion = shallowRef(0)
const isPointerDragging = shallowRef(false)
const dragStartPoint = shallowRef<{ x: number; y: number } | null>(null)
const dragBox = shallowRef<BoundingBox | null>(null)
const drawnBox = shallowRef<BoundingBox | null>(null)
const drawnBoxPage = shallowRef<number | null>(null)
const isReocringRegion = shallowRef(false)
const reocrResult = shallowRef<ReocrResultData | null>(null)
const reocrError = shallowRef<string | null>(null)
const copyState = shallowRef<'idle' | 'copied' | 'failed'>('idle')

let nextLineSeq = 1
let scanSeq = 0
let reocrSeq = 0
let saveSeq = 0
let dewarpSeq = 0
let rescanSeq = 0
let scanAbortController: AbortController | null = null
let reocrAbortController: AbortController | null = null
let saveAbortController: AbortController | null = null
let dewarpAbortController: AbortController | null = null
let rescanAbortController: AbortController | null = null
let activePdfRevoke: (() => void) | null = null
let copyResetTimer: ReturnType<typeof setTimeout> | null = null
let activePointerId: number | null = null
let activeCornerIndex: 0 | 1 | 2 | 3 | null = null
let activeCornerPointerId: number | null = null
let activeCornerButton: HTMLButtonElement | null = null
const managedDewarpBlobUrls = new Set<string>()
const dewarpedBlobsByPage = new Map<string, Blob>()
let originalMappedSnapshot: MappedSnapshot | null = null

const isBusy = computed(() => isInitializing.value || isScanning.value)

const invoiceSample = computed<DemoSampleItem>(
  () =>
    demoState.value.samples.find((s) => s.id === DEFAULT_INVOICE_SAMPLE.id) ??
    DEFAULT_INVOICE_SAMPLE,
)

const receiptSample = computed<DemoSampleItem>(
  () =>
    demoState.value.samples.find((s) => s.id === DEFAULT_RECEIPT_SAMPLE.id) ??
    DEFAULT_RECEIPT_SAMPLE,
)

const bookSample = computed<DemoSampleItem>(
  () =>
    demoState.value.samples.find((s) => s.id === DEFAULT_BOOK_SAMPLE.id) ??
    DEFAULT_BOOK_SAMPLE,
)

const severeBookSample = computed<DemoSampleItem>(
  () =>
    demoState.value.samples.find((s) => s.id === DEFAULT_SEVERE_BOOK_SAMPLE.id) ??
    DEFAULT_SEVERE_BOOK_SAMPLE,
)

const extremeReceiptSample = computed<DemoSampleItem>(
  () =>
    demoState.value.samples.find((s) => s.id === DEFAULT_EXTREME_RECEIPT_SAMPLE.id) ??
    DEFAULT_EXTREME_RECEIPT_SAMPLE,
)

const isBookSampleActive = computed(() => isBookSampleId(activeSampleId.value))

const isExtremeReceiptSampleActive = computed(
  () => activeSampleId.value === DEFAULT_EXTREME_RECEIPT_SAMPLE.id,
)

const pageCount = computed(() => {
  const resultPages = activeScan.value?.result?.pages.length ?? 0
  const pdfKeys = Object.keys(pdfPreviewUrls.value).length
  const serverKeys = Object.keys(activeScan.value?.preview_urls ?? {}).length
  return Math.max(1, resultPages, pdfKeys, serverKeys)
})

const currentPageResult = computed<OcrPageResult | null>(() => {
  const pages = activeScan.value?.result?.pages ?? []
  return (
    pages.find((p) => p.page_number === activePage.value) ??
    pages[activePage.value - 1] ??
    null
  )
})

const basePreviewUrl = computed<string | null>(() => {
  const pageKey = String(activePage.value)
  const pdfUrl = pdfPreviewUrls.value[pageKey]
  if (typeof pdfUrl === 'string' && pdfUrl.length > 0) {
    return pdfUrl
  }
  const serverUrl = activeScan.value?.preview_urls[pageKey]
  if (typeof serverUrl === 'string' && serverUrl.length > 0) {
    return serverUrl
  }
  if (activePage.value === 1 && localImagePreviewUrl.value !== null) {
    return localImagePreviewUrl.value
  }
  return null
})

const activeDewarpedUrl = computed<string | null>(() => {
  const url = dewarpedPreviewUrlsByPage.value[String(activePage.value)]
  return typeof url === 'string' && url.length > 0 ? url : null
})

const activePageIsDewarped = computed(() => activeDewarpedUrl.value !== null)

const activePageHasDewarpedBlob = computed(() => {
  void dewarpBlobVersion.value
  return dewarpedBlobsByPage.has(String(activePage.value))
})

const activePreviewUrl = computed<string | null>(
  () => activeDewarpedUrl.value ?? basePreviewUrl.value,
)

const isCroppedFlatbedDewarp = computed(
  () => dewarpMethod.value === 'coons_patch' || dewarpMethod.value === 'both',
)

const shouldHidePreFlattenOverlays = computed(() => {
  if (
    !activePageIsDewarped.value ||
    !isCroppedFlatbedDewarp.value ||
    hasRescannedDewarped.value
  ) {
    return false
  }
  if (step.value === 'preview') {
    return true
  }
  return comparePercent.value >= 95
})

const showDewarpCompare = computed(
  () =>
    step.value === 'edit' &&
    activePageIsDewarped.value &&
    !isPerspectiveMode.value &&
    basePreviewUrl.value !== null &&
    activeDewarpedUrl.value !== null &&
    activeDewarpedUrl.value !== basePreviewUrl.value,
)

const dewarpPolygonSvg = computed(() =>
  dewarpQuad.value
    .map((pt) => `${(pt.x * 100).toFixed(2)},${(pt.y * 100).toFixed(2)}`)
    .join(' '),
)

const useNeutralFlatbedCanvas = computed(
  () => activePageIsDewarped.value && isCroppedFlatbedDewarp.value && !isPerspectiveMode.value,
)

const dewarpAfterClipStyle = computed<Record<string, string>>(() => ({
  objectFit: isCroppedFlatbedDewarp.value ? 'contain' : 'fill',
  clipPath: `inset(0 ${100 - clamp(comparePercent.value, 0, 100)}% 0 0)`,
}))

const frameAspectRatio = computed(() => {
  const dewarpedNat = dewarpedImageSize.value
  const showFlatbedAspect =
    activePageIsDewarped.value &&
    isCroppedFlatbedDewarp.value &&
    !isPerspectiveMode.value &&
    (step.value === 'preview' || comparePercent.value >= 95)
  if (showFlatbedAspect && dewarpedNat !== null && dewarpedNat.width > 0 && dewarpedNat.height > 0) {
    return `${dewarpedNat.width} / ${dewarpedNat.height}`
  }
  const nat = naturalImageSize.value
  if (nat !== null && nat.width > 0 && nat.height > 0) {
    return `${nat.width} / ${nat.height}`
  }
  const pageRes = currentPageResult.value
  if (pageRes !== null && pageRes.width_px > 0 && pageRes.height_px > 0) {
    return `${pageRes.width_px} / ${pageRes.height_px}`
  }
  return '1240 / 1754'
})

const confidencePercent = computed<number | null>(() => {
  const conf = activeScan.value?.result?.average_confidence
  if (typeof conf !== 'number' || !Number.isFinite(conf)) {
    return null
  }
  const normalized = conf <= 1 ? conf * 100 : conf
  return Math.round(Math.max(0, Math.min(100, normalized)))
})

const computedSubtotalNumber = computed<number>(() => {
  let sum = 0
  for (const item of lineItems.value) {
    const parsed = parseLooseAmount(item.amount)
    if (parsed !== null) {
      sum += parsed
    }
  }
  return roundMoney(sum)
})

const formattedSubtotal = computed(() => formatMoney(computedSubtotalNumber.value, currency.value))

const formattedTax = computed(() => {
  const parsed = parseLooseAmount(taxAmount.value)
  return parsed !== null ? formatMoney(parsed, currency.value) : (taxAmount.value.trim() || '—')
})

const formattedTotal = computed(() => {
  const parsed = parseLooseAmount(totalAmount.value)
  return parsed !== null ? formatMoney(parsed, currency.value) : (totalAmount.value.trim() || '—')
})

const hasSubtotalMismatch = computed(() => {
  const detected = parseLooseAmount(detectedSubtotal.value)
  if (detected === null || lineItems.value.length === 0) {
    return false
  }
  return Math.abs(detected - computedSubtotalNumber.value) > 0.01
})

const hasExpectedTotalMismatch = computed(() => {
  const total = parseLooseAmount(totalAmount.value)
  const tax = parseLooseAmount(taxAmount.value) ?? 0
  if (total === null) {
    return false
  }
  const expected = roundMoney(computedSubtotalNumber.value + tax)
  return Math.abs(total - expected) > 0.01
})

const highlightedFieldKey = computed<string | null>(
  () => hoveredFieldKey.value ?? activeFieldTarget.value?.key ?? null,
)

const visibleFieldOverlays = computed(() => {
  const entries: Array<{
    key: string
    label: string
    bbox: BoundingBox
    isActive: boolean
  }> = []
  const currentPage = activePage.value
  const activeKey = highlightedFieldKey.value

  for (const [key, entry] of Object.entries(fieldBboxes.value)) {
    if (entry.page !== currentPage) {
      continue
    }
    const safe = clampNormalizedBbox(entry.bbox)
    if (safe.w <= 0 || safe.h <= 0) {
      continue
    }
    entries.push({
      key,
      label: entry.label,
      bbox: safe,
      isActive: key === activeKey,
    })
  }
  return entries
})

const displayedFieldOverlays = computed(() =>
  shouldHidePreFlattenOverlays.value ? [] : visibleFieldOverlays.value,
)

const activeSelectionBox = computed<BoundingBox | null>(() => {
  if (isPointerDragging.value && dragBox.value !== null) {
    return dragBox.value
  }
  if (drawnBox.value !== null && drawnBoxPage.value === activePage.value) {
    return drawnBox.value
  }
  return null
})

const sourceBadgeLabel = computed(() => {
  if (activeSourceKind.value === 'upload') {
    return 'Your upload · Browser OCR'
  }
  if (activeSampleId.value === DEFAULT_RECEIPT_SAMPLE.id) {
    return 'Sample receipt (PNG)'
  }
  if (activeSampleId.value === DEFAULT_SEVERE_BOOK_SAMPLE.id) {
    return 'Sample severe book (JPG)'
  }
  if (activeSampleId.value === DEFAULT_EXTREME_RECEIPT_SAMPLE.id) {
    return 'Sample extreme warp (JPG)'
  }
  if (isBookSampleId(activeSampleId.value)) {
    return 'Sample book page (JPG)'
  }
  return 'Example invoice (PDF)'
})

const hasRawTextChanged = computed(() => rawText.value !== originalRawText.value)

const canSaveTemplate = computed(
  () => !isSavingTemplate.value && !isBusy.value && templateName.value.trim().length > 0,
)

const showPickedTextBar = computed(
  () => isReocringRegion.value || reocrResult.value !== null || reocrError.value !== null,
)

const activeFieldPutLabel = computed(() => {
  if (activeFieldTarget.value === null) {
    return 'Focus a field to fill'
  }
  return `Put in ${activeFieldTarget.value.label}`
})

const canPutInActiveField = computed(
  () =>
    activeFieldTarget.value !== null &&
    reocrResult.value !== null &&
    reocrResult.value.text.trim().length > 0,
)

function createLineId(): string {
  const id = `item_${nextLineSeq}`
  nextLineSeq += 1
  return id
}

function roundMoney(value: number): number {
  return Math.round((value + Number.EPSILON) * 100) / 100
}

function roundCoord(value: number): number {
  return Math.round(value * 10000) / 10000
}

function clampNormalizedBbox(bbox: BoundingBox): BoundingBox {
  const clamped = clampBbox(bbox)
  const x = roundCoord(Math.min(1, Math.max(0, Number.isFinite(clamped.x) ? clamped.x : 0)))
  const y = roundCoord(Math.min(1, Math.max(0, Number.isFinite(clamped.y) ? clamped.y : 0)))
  const w = roundCoord(Math.min(Math.max(0, 1 - x), Math.max(0, Number.isFinite(clamped.w) ? clamped.w : 0)))
  const h = roundCoord(Math.min(Math.max(0, 1 - y), Math.max(0, Number.isFinite(clamped.h) ? clamped.h : 0)))
  return { x, y, w, h }
}

function unionBboxes(boxes: readonly BoundingBox[]): BoundingBox | null {
  if (boxes.length === 0) {
    return null
  }
  let minX = Number.POSITIVE_INFINITY
  let minY = Number.POSITIVE_INFINITY
  let maxX = Number.NEGATIVE_INFINITY
  let maxY = Number.NEGATIVE_INFINITY
  for (const b of boxes) {
    const c = clampBbox(b)
    minX = Math.min(minX, c.x)
    minY = Math.min(minY, c.y)
    maxX = Math.max(maxX, c.x + c.w)
    maxY = Math.max(maxY, c.y + c.h)
  }
  if (!Number.isFinite(minX) || !Number.isFinite(minY) || maxX <= minX || maxY <= minY) {
    return null
  }
  return clampNormalizedBbox({
    x: minX,
    y: minY,
    w: maxX - minX,
    h: maxY - minY,
  })
}

function bboxStyle(bbox: BoundingBox): Record<string, string> {
  return {
    left: `${bbox.x * 100}%`,
    top: `${bbox.y * 100}%`,
    width: `${bbox.w * 100}%`,
    height: `${bbox.h * 100}%`,
  }
}

function parseLooseAmount(raw: string | number | null | undefined): number | null {
  if (typeof raw === 'number') {
    return Number.isFinite(raw) ? raw : null
  }
  if (typeof raw !== 'string') {
    return null
  }
  const cleaned = raw.replace(/[^0-9.,-]/g, '').trim()
  if (cleaned.length === 0 || cleaned === '-' || cleaned === '.') {
    return null
  }
  let normalized = cleaned
  const lastComma = cleaned.lastIndexOf(',')
  const lastDot = cleaned.lastIndexOf('.')
  if (lastComma !== -1 && lastDot !== -1) {
    if (lastComma > lastDot) {
      normalized = cleaned.replace(/\./g, '').replace(',', '.')
    } else {
      normalized = cleaned.replace(/,/g, '')
    }
  } else if (lastComma !== -1) {
    const decimals = cleaned.length - lastComma - 1
    normalized = decimals === 2 ? cleaned.replace(',', '.') : cleaned.replace(/,/g, '')
  }
  const value = Number.parseFloat(normalized)
  return Number.isFinite(value) ? value : null
}

function normalizeMoneyString(raw: string | number | null | undefined): string {
  const parsed = parseLooseAmount(raw)
  return parsed === null ? '' : roundMoney(parsed).toFixed(2)
}

function formatMoney(value: number, currencyCode: string): string {
  const safeCode = currencyCode.trim().toUpperCase() || 'USD'
  try {
    return new Intl.NumberFormat(undefined, {
      style: 'currency',
      currency: safeCode,
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(value)
  } catch {
    return `${safeCode} ${value.toFixed(2)}`
  }
}

function formatLineAmount(raw: string): string {
  const parsed = parseLooseAmount(raw)
  if (parsed === null) {
    return raw.trim() || '—'
  }
  return formatMoney(parsed, currency.value)
}

function detectCurrency(text: string): string {
  if (text.includes('£')) return 'GBP'
  if (text.includes('€')) return 'EUR'
  if (text.includes('¥')) return 'JPY'
  const isoMatch = CURRENCY_CODE_PATTERN.exec(text)
  if (isoMatch?.[1] !== undefined) {
    return isoMatch[1].toUpperCase()
  }
  return 'USD'
}

function normalizeDateToken(raw: string): string {
  const trimmed = raw.trim()
  const isoMatch = /\b(\d{4})-(\d{2})-(\d{2})\b/.exec(trimmed)
  if (isoMatch !== null) {
    return isoMatch[0]
  }
  return trimmed
}

function findValueBbox(line: OcrLine, valueText: string): BoundingBox {
  const targetTokens = valueText
    .toLowerCase()
    .split(/\s+/)
    .map((t) => t.replace(/^[^a-z0-9]+|[^a-z0-9]+$/gi, ''))
    .filter((t) => t.length > 0)

  if (targetTokens.length === 0 || line.words.length === 0) {
    return clampNormalizedBbox(line.bbox)
  }

  const matched: BoundingBox[] = []
  for (const word of line.words) {
    const cleanWord = word.text
      .toLowerCase()
      .replace(/^[^a-z0-9]+|[^a-z0-9]+$/gi, '')
    if (cleanWord.length === 0) {
      continue
    }
    if (targetTokens.includes(cleanWord)) {
      matched.push(word.bbox)
    }
  }

  if (matched.length > 0) {
    return unionBboxes(matched) ?? clampNormalizedBbox(line.bbox)
  }
  return clampNormalizedBbox(line.bbox)
}

function findLastCurrencyWordBbox(line: OcrLine): BoundingBox {
  const words: readonly OcrWord[] = line.words
  for (let i = words.length - 1; i >= 0; i -= 1) {
    const word = words[i]
    if (word !== undefined && /\d/.test(word.text)) {
      return clampNormalizedBbox(word.bbox)
    }
  }
  return clampNormalizedBbox(line.bbox)
}

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function readStringField(obj: Record<string, unknown>, keys: readonly string[]): string {
  for (const key of keys) {
    const val = obj[key]
    if (typeof val === 'string' && val.trim().length > 0) {
      return val.trim()
    }
    if (typeof val === 'number' && Number.isFinite(val)) {
      return String(val)
    }
  }
  return ''
}

function titleCaseVendor(raw: string): string {
  const trimmed = raw.trim()
  if (trimmed.length === 0) {
    return ''
  }
  if (trimmed !== trimmed.toUpperCase()) {
    return trimmed
  }
  return trimmed
    .toLowerCase()
    .split(/\s+/)
    .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
    .join(' ')
}

function buildDefaultTemplateName(vendor: string, kind: DocKind): string {
  const cleanVendor = titleCaseVendor(vendor)
  const suffix = kind === 'receipt' ? 'Receipt' : 'Invoice'
  if (cleanVendor.length === 0) {
    return `Sample ${suffix}`
  }
  return `${cleanVendor} ${suffix}`.slice(0, 120)
}

function cleanOcrLine(raw: string): string {
  return raw
    .replace(/^[\s|]+/, '')
    .replace(/[\s|\]_]+$/, '')
    .replace(/(\d[.,]\d{2})\s*[.|\]_]+$/, '$1')
    .trim()
}

function normalizeOcrMoneyToken(raw: string): string {
  const deCurrencied = raw.trim().replace(/^[Ss](?=\s*\d)/, '')
  const normalizedDecimal = deCurrencied.includes('.')
    ? deCurrencied
    : deCurrencied.replace(/,(\d{2})$/, '.$1')
  return normalizeMoneyString(normalizedDecimal)
}

function extractReferenceToken(text: string): string | null {
  const refMatch =
    /\b(?:invoice|receipt|bill|ref(?:erence)?)\s*(?:no\.?|number|#)?\s*[:#]\s*([A-Z0-9][A-Z0-9\-/]{2,})/i.exec(
      text,
    )
  const isTaxRefMatch =
    refMatch !== null && /\btax\s+$/i.test(text.slice(0, refMatch.index))
  const refFallbackMatch =
    refMatch === null || isTaxRefMatch
      ? /^(?:invoice|receipt|bill|ref(?:erence)?)\s*(?:no\.?|number|#)?\s+([A-Z0-9][A-Z0-9\-/]{2,})$/i.exec(
          text,
        )
      : null
  const candidate = (!isTaxRefMatch ? refMatch?.[1] : undefined) ?? refFallbackMatch?.[1]
  return candidate !== undefined && /\d/.test(candidate) ? candidate.trim() : null
}

function parseLineItemText(text: string): {
  description: string
  qty: string
  unitPrice: string
  amount: string
} | null {
  const trimmed = cleanOcrLine(text)
  if (trimmed.length < 4 || SUMMARY_LINE_PATTERN.test(trimmed) || TABLE_HEADER_PATTERN.test(trimmed)) {
    return null
  }
  if (/^(?:date|issued|due|receipt|invoice|bill\s+to|tax\s+ref|tel|phone|email|http)/i.test(trimmed)) {
    return null
  }

  // Pattern 1: "Cloud Archival Storage (12 mo) 1 $600.00 $600.00" (allowing OCR'd 1 -> i/l/I/| and $ -> S)
  const threeCol =
    /^(.+?)\s+(\d+(?:\.\d+)?|[ilI|])\s+(?:[$£€¥]|USD|GBP|EUR|[Ss](?=\s*\d))?\s*([\d.,]+[.,]\d{2})\s+(?:[$£€¥]|USD|GBP|EUR|[Ss](?=\s*\d))?\s*([\d.,]+[.,]\d{2})$/i.exec(
      trimmed,
    )
  if (threeCol !== null) {
    const desc = (threeCol[1] ?? '').trim()
    const rawQty = (threeCol[2] ?? '1').trim()
    const qty = /^[ilI|]$/.test(rawQty) ? '1' : rawQty
    const unit = normalizeOcrMoneyToken(threeCol[3] ?? '')
    const amt = normalizeOcrMoneyToken(threeCol[4] ?? '')
    if (desc.length >= 2 && amt.length > 0) {
      return {
        description: desc,
        qty: qty.length > 0 ? qty : '1',
        unitPrice: unit.length > 0 ? unit : amt,
        amount: amt,
      }
    }
  }

  // Pattern 2: "Sourdough Loaf $5.50" or "Arabica Coffee Beans 250g $12.80" (allowing OCR'd $ -> S and comma decimals)
  const twoCol =
    /^(.+?)\s+(?:[$£€¥]|USD|GBP|EUR|[Ss](?=\s*\d))?\s*([\d.,]+[.,]\d{2})$/i.exec(trimmed)
  if (twoCol !== null) {
    const desc = (twoCol[1] ?? '').trim()
    const amt = normalizeOcrMoneyToken(twoCol[2] ?? '')
    if (desc.length >= 2 && amt.length > 0 && /[a-z]/i.test(desc)) {
      return {
        description: desc,
        qty: '1',
        unitPrice: amt,
        amount: amt,
      }
    }
  }

  return null
}

interface VisualRow {
  text: string
  bbox: BoundingBox
}

function groupLinesIntoVisualRows(lines: readonly OcrLine[]): VisualRow[] {
  const candidates: Array<{ line: OcrLine; cy: number; h: number }> = []
  for (const line of lines) {
    if (line.text.trim().length === 0) {
      continue
    }
    const { x, y, w, h } = line.bbox
    if (
      !Number.isFinite(x) ||
      !Number.isFinite(y) ||
      !Number.isFinite(w) ||
      !Number.isFinite(h) ||
      h <= 0 ||
      h > 0.12
    ) {
      continue
    }
    candidates.push({ line, cy: y + h / 2, h })
  }

  candidates.sort((a, b) => a.cy - b.cy || a.line.bbox.x - b.line.bbox.x)

  const bands: Array<{
    entries: Array<{ line: OcrLine; cy: number; h: number }>
    sumCy: number
    sumH: number
  }> = []

  for (const entry of candidates) {
    const lastBand = bands[bands.length - 1]
    if (lastBand !== undefined) {
      const count = lastBand.entries.length
      const rowMeanCy = lastBand.sumCy / count
      const rowAvgH = lastBand.sumH / count
      const tolerance = Math.max(0.008, 0.55 * Math.min(entry.h, rowAvgH))
      if (Math.abs(entry.cy - rowMeanCy) <= tolerance) {
        lastBand.entries.push(entry)
        lastBand.sumCy += entry.cy
        lastBand.sumH += entry.h
        continue
      }
    }
    bands.push({
      entries: [entry],
      sumCy: entry.cy,
      sumH: entry.h,
    })
  }

  const rows: VisualRow[] = []
  for (const band of bands) {
    const cleanedEntries = band.entries
      .map((entry) => ({
        line: entry.line,
        text: cleanOcrLine(entry.line.text),
      }))
      .filter((entry) => entry.text.length > 0)
      .sort((a, b) => a.line.bbox.x - b.line.bbox.x)

    if (cleanedEntries.length === 0) {
      continue
    }

    const text = cleanedEntries.map((entry) => entry.text).join(' ')
    const bbox = unionBboxes(cleanedEntries.map((entry) => entry.line.bbox))
    if (bbox !== null) {
      rows.push({ text, bbox })
    }
  }

  return rows
}

function autoMapOcrResult(
  result: OcrResult,
  options?: { allowTextFallback?: boolean },
): MappedDocumentDraft {
  const allowTextFallback = options?.allowTextFallback !== false
  const fullText = result.text || ''
  const lowerText = fullText.toLowerCase()
  const detectedKind: DocKind =
    lowerText.includes('receipt') && !lowerText.includes('tax invoice') ? 'receipt' : 'invoice'

  let vendor = ''
  let reference = ''
  let issued = ''
  let due = ''
  let detectedCurrency = detectCurrency(fullText)
  let subtotal = ''
  let tax = ''
  let total = ''
  const items: LineItemDraft[] = []
  const bboxes: Record<string, FieldBboxEntry> = {}

  // 1. Seed from structured_payload when available.
  if (isPlainRecord(result.structured_payload)) {
    const sp = result.structured_payload
    vendor = readStringField(sp, ['vendor_name', 'vendor', 'supplier', 'merchant'])
    reference = readStringField(sp, ['invoice_number', 'receipt_number', 'reference', 'number'])
    issued = normalizeDateToken(readStringField(sp, ['issued_at', 'issued', 'date', 'invoice_date']))
    due = normalizeDateToken(readStringField(sp, ['due_at', 'due_date', 'due']))
    const spCurrency = readStringField(sp, ['currency'])
    if (spCurrency.length > 0) {
      detectedCurrency = spCurrency.toUpperCase()
    }
    subtotal = normalizeMoneyString(readStringField(sp, ['subtotal', 'sub_total']))
    tax = normalizeMoneyString(readStringField(sp, ['tax_amount', 'tax', 'vat']))
    total = normalizeMoneyString(readStringField(sp, ['total_amount', 'total', 'amount_due']))

    const rawItems = sp['items'] ?? sp['line_items'] ?? sp['lines']
    if (Array.isArray(rawItems)) {
      for (const entry of rawItems) {
        if (!isPlainRecord(entry)) continue
        const desc = readStringField(entry, ['description', 'name', 'title', 'label'])
        const qty = readStringField(entry, ['quantity', 'qty']) || '1'
        const unit = normalizeMoneyString(readStringField(entry, ['unit_price', 'unitPrice', 'price']))
        const amt = normalizeMoneyString(
          readStringField(entry, ['line_total', 'amount', 'total']) || unit,
        )
        if (desc.length > 0 || amt.length > 0) {
          items.push({
            id: createLineId(),
            description: desc,
            qty,
            unitPrice: unit || amt,
            amount: amt,
            bbox: null,
            page: 1,
          })
        }
      }
    }
  }

  const hasStructuredItems = items.length > 0 && isPlainRecord(result.structured_payload)

  // 2. Heuristic parse over OCR lines (fills missing fields and attaches exact bboxes).
  const candidateVendorLines: Array<{ line: OcrLine; page: number }> = []
  let inItemsSection = false
  let hasPageTotal = false

  const processLine = (rawLine: string, line: OcrLine | null, pNum: number): void => {
    const text = cleanOcrLine(rawLine)
    if (text.length === 0) return

    if (line !== null && candidateVendorLines.length < 3 && pNum === 1) {
      candidateVendorLines.push({ line, page: pNum })
    }

    if (TABLE_HEADER_PATTERN.test(text)) {
      inItemsSection = true
      return
    }

    if (
      line !== null &&
      vendor.length > 0 &&
      bboxes['vendorName'] === undefined &&
      text.toLowerCase().includes(vendor.toLowerCase())
    ) {
      bboxes['vendorName'] = { page: pNum, bbox: clampNormalizedBbox(line.bbox), label: 'Vendor' }
    }

    const refToken = extractReferenceToken(text)
    if (refToken !== null) {
      if (reference.length === 0) {
        reference = refToken
      }
      if (line !== null && bboxes['invoiceNumber'] === undefined) {
        bboxes['invoiceNumber'] = {
          page: pNum,
          bbox: findValueBbox(line, refToken),
          label: 'Reference #',
        }
      }
      return
    }

    const issuedMatch =
      /^(?:issued(?:\s+date)?|invoice\s+date|date)\s*:\s*(\d{4}-\d{2}-\d{2}|\d{1,2}[/-]\d{1,2}[/-]\d{2,4})/i.exec(
        text,
      )
    if (issuedMatch?.[1] !== undefined) {
      if (issued.length === 0) {
        issued = normalizeDateToken(issuedMatch[1])
      }
      if (line !== null && bboxes['issuedAt'] === undefined) {
        bboxes['issuedAt'] = {
          page: pNum,
          bbox: findValueBbox(line, issuedMatch[1]),
          label: 'Issued date',
        }
      }
      return
    }

    const dueMatch =
      /^(?:due(?:\s+date)?|payment\s+due)\s*:\s*(\d{4}-\d{2}-\d{2}|\d{1,2}[/-]\d{1,2}[/-]\d{2,4})/i.exec(
        text,
      )
    if (dueMatch?.[1] !== undefined) {
      if (due.length === 0) {
        due = normalizeDateToken(dueMatch[1])
      }
      if (line !== null && bboxes['dueAt'] === undefined) {
        bboxes['dueAt'] = {
          page: pNum,
          bbox: findValueBbox(line, dueMatch[1]),
          label: 'Due date',
        }
      }
      return
    }

    const subtotalMatch = SUBTOTAL_LINE_PATTERN.exec(text)
    if (subtotalMatch?.[1] !== undefined) {
      inItemsSection = false
      if (subtotal.length === 0) {
        subtotal = normalizeOcrMoneyToken(subtotalMatch[1])
      }
      if (line !== null && bboxes['subtotal'] === undefined) {
        bboxes['subtotal'] = {
          page: pNum,
          bbox: findLastCurrencyWordBbox(line),
          label: 'Subtotal',
        }
      }
      return
    }

    const taxMatch = TAX_LINE_PATTERN.exec(text)
    if (taxMatch?.[1] !== undefined && !/\b(?:invoice|ref|id)\b/i.test(text)) {
      inItemsSection = false
      if (tax.length === 0) {
        tax = normalizeOcrMoneyToken(taxMatch[1])
      }
      if (line !== null && bboxes['taxAmount'] === undefined) {
        bboxes['taxAmount'] = {
          page: pNum,
          bbox: findLastCurrencyWordBbox(line),
          label: 'Tax',
        }
      }
      return
    }

    const totalMatch = TOTAL_LINE_PATTERN.exec(text)
    if (totalMatch?.[1] !== undefined) {
      inItemsSection = false
      if (line !== null || !hasPageTotal) {
        total = normalizeOcrMoneyToken(totalMatch[1])
        if (line !== null) {
          hasPageTotal = true
        }
      }
      if (line !== null) {
        bboxes['totalAmount'] = {
          page: pNum,
          bbox: findLastCurrencyWordBbox(line),
          label: 'Total',
        }
      }
      return
    }

    const parsedItem = parseLineItemText(text)
    if (parsedItem !== null && (inItemsSection || parsedItem.amount.length > 0)) {
      if (!hasStructuredItems) {
        const itemId = createLineId()
        const itemBbox = line !== null ? clampNormalizedBbox(line.bbox) : null
        items.push({
          id: itemId,
          description: parsedItem.description,
          qty: parsedItem.qty,
          unitPrice: parsedItem.unitPrice,
          amount: parsedItem.amount,
          bbox: itemBbox,
          page: pNum,
        })
        if (itemBbox !== null) {
          bboxes[`item:${itemId}`] = {
            page: pNum,
            bbox: itemBbox,
            label: `Item ${items.length}`,
          }
        }
      }
    }
  }

  for (const pageResult of result.pages) {
    const pNum = pageResult.page_number
    for (const line of pageResult.lines) {
      processLine(line.text, line, pNum)
    }
  }

  // Fallback 1: rebuild visual horizontal rows per page when columns were split across lines.
  if (items.length === 0 && allowTextFallback) {
    for (const pageResult of result.pages) {
      const pNum = pageResult.page_number
      const visualRows = groupLinesIntoVisualRows(pageResult.lines)
      for (const row of visualRows) {
        const rowText = cleanOcrLine(row.text)
        if (rowText.length === 0) continue

        const subtotalMatch = SUBTOTAL_LINE_PATTERN.exec(rowText)
        if (subtotalMatch?.[1] !== undefined) {
          if (subtotal.length === 0) {
            subtotal = normalizeOcrMoneyToken(subtotalMatch[1])
          }
          if (bboxes['subtotal'] === undefined) {
            bboxes['subtotal'] = { page: pNum, bbox: row.bbox, label: 'Subtotal' }
          }
          continue
        }

        const taxMatch = TAX_LINE_PATTERN.exec(rowText)
        if (taxMatch?.[1] !== undefined && !/\b(?:invoice|ref|id)\b/i.test(rowText)) {
          if (tax.length === 0) {
            tax = normalizeOcrMoneyToken(taxMatch[1])
          }
          if (bboxes['taxAmount'] === undefined) {
            bboxes['taxAmount'] = { page: pNum, bbox: row.bbox, label: 'Tax' }
          }
          continue
        }

        const totalMatch = TOTAL_LINE_PATTERN.exec(rowText)
        if (totalMatch?.[1] !== undefined) {
          if (total.length === 0) {
            total = normalizeOcrMoneyToken(totalMatch[1])
            hasPageTotal = true
          }
          if (bboxes['totalAmount'] === undefined) {
            bboxes['totalAmount'] = { page: pNum, bbox: row.bbox, label: 'Total' }
          }
          continue
        }

        const parsedItem = parseLineItemText(rowText)
        if (parsedItem !== null && parsedItem.amount.length > 0 && !hasStructuredItems) {
          const itemId = createLineId()
          items.push({
            id: itemId,
            description: parsedItem.description,
            qty: parsedItem.qty,
            unitPrice: parsedItem.unitPrice,
            amount: parsedItem.amount,
            bbox: row.bbox,
            page: pNum,
          })
          bboxes[`item:${itemId}`] = {
            page: pNum,
            bbox: row.bbox,
            label: `Item ${items.length}`,
          }
        }
      }
    }
  }

  // Fallback 2: when page.lines grouping yields no items (non-book documents only).
  if (items.length === 0 && allowTextFallback && fullText.trim().length > 0) {
    inItemsSection = false
    for (const rawLine of fullText.split(/\r?\n/)) {
      processLine(rawLine, null, 1)
    }
  }

  // Fallback vendor detection from first prominent non-metadata line.
  if (vendor.length === 0) {
    for (const candidate of candidateVendorLines) {
      const text = candidate.line.text.trim()
      if (
        text.length >= 2 &&
        !/^(?:tax\s+invoice|invoice|receipt|date|tel|phone|www\.|http)/i.test(text) &&
        parseLineItemText(text) === null
      ) {
        vendor = text
        bboxes['vendorName'] = {
          page: candidate.page,
          bbox: clampNormalizedBbox(candidate.line.bbox),
          label: 'Vendor',
        }
        break
      }
    }
  }

  if (total.length === 0 && items.length > 0) {
    const itemsSum = items.reduce((acc, item) => acc + (parseLooseAmount(item.amount) ?? 0), 0)
    const parsedTax = parseLooseAmount(tax) ?? 0
    total = roundMoney(itemsSum + parsedTax).toFixed(2)
  }

  return {
    docKind: detectedKind,
    vendorName: vendor,
    invoiceNumber: reference,
    issuedAt: issued,
    dueAt: due,
    currency: detectedCurrency,
    taxAmount: tax,
    totalAmount: total,
    detectedSubtotal: subtotal,
    lineItems: items,
    fieldBboxes: bboxes,
  }
}

function isPdfFile(file: File): boolean {
  return file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf')
}

function hasUsablePreviewUrls(scan: ScanResponse): boolean {
  const expectedPages = Math.max(1, scan.result?.pages.length ?? 1)
  for (let i = 1; i <= expectedPages; i += 1) {
    const url = scan.preview_urls[String(i)]
    if (typeof url !== 'string' || url.trim().length === 0) {
      return false
    }
  }
  return true
}

function revokePdfPreviews(): void {
  if (activePdfRevoke !== null) {
    activePdfRevoke()
    activePdfRevoke = null
  }
  pdfPreviewUrls.value = {}
}

function revokeLocalImagePreview(): void {
  if (localImagePreviewUrl.value !== null) {
    URL.revokeObjectURL(localImagePreviewUrl.value)
    localImagePreviewUrl.value = null
  }
}

function revokeDewarpBlobUrl(url: string | undefined): void {
  if (url !== undefined && managedDewarpBlobUrls.has(url)) {
    URL.revokeObjectURL(url)
    managedDewarpBlobUrls.delete(url)
  }
}

function revokeAllDewarpUrls(): void {
  for (const url of managedDewarpBlobUrls) {
    URL.revokeObjectURL(url)
  }
  managedDewarpBlobUrls.clear()
  dewarpedBlobsByPage.clear()
  dewarpedPreviewUrlsByPage.value = {}
  dewarpBlobVersion.value += 1
}

function revokeAllLocalPreviews(): void {
  revokePdfPreviews()
  revokeLocalImagePreview()
  revokeAllDewarpUrls()
}

function stopCornerPointerTracking(): void {
  if (
    activeCornerButton !== null &&
    activeCornerPointerId !== null &&
    typeof activeCornerButton.releasePointerCapture === 'function'
  ) {
    try {
      if (
        typeof activeCornerButton.hasPointerCapture !== 'function' ||
        activeCornerButton.hasPointerCapture(activeCornerPointerId)
      ) {
        activeCornerButton.releasePointerCapture(activeCornerPointerId)
      }
    } catch {
      // Ignore synthetic pointer capture release errors.
    }
  }
  if (typeof window !== 'undefined') {
    window.removeEventListener('pointermove', onDewarpCornerPointerMove)
    window.removeEventListener('pointerup', onDewarpCornerPointerUp)
    window.removeEventListener('pointercancel', onDewarpCornerPointerUp)
  }
  activeCornerIndex = null
  activeCornerPointerId = null
  activeCornerButton = null
}

function cloneBbox(bbox: BoundingBox): BoundingBox {
  return { x: bbox.x, y: bbox.y, w: bbox.w, h: bbox.h }
}

function cloneLineItems(items: readonly LineItemDraft[]): LineItemDraft[] {
  return items.map((item) => ({
    ...item,
    bbox: item.bbox !== null ? cloneBbox(item.bbox) : null,
  }))
}

function cloneFieldBboxes(
  entries: Readonly<Record<string, FieldBboxEntry>>,
): Record<string, FieldBboxEntry> {
  const cloned: Record<string, FieldBboxEntry> = {}
  for (const [key, entry] of Object.entries(entries)) {
    cloned[key] = {
      page: entry.page,
      label: entry.label,
      bbox: cloneBbox(entry.bbox),
    }
  }
  return cloned
}

function cloneOcrPageResult(pageResult: OcrPageResult): OcrPageResult {
  return {
    ...pageResult,
    blocks: pageResult.blocks.map((block) => ({
      ...block,
      bbox: cloneBbox(block.bbox),
      lines: block.lines.map((line) => ({
        ...line,
        bbox: cloneBbox(line.bbox),
        words: line.words.map((word) => ({
          ...word,
          bbox: cloneBbox(word.bbox),
        })),
      })),
    })),
    lines: pageResult.lines.map((line) => ({
      ...line,
      bbox: cloneBbox(line.bbox),
      words: line.words.map((word) => ({
        ...word,
        bbox: cloneBbox(word.bbox),
      })),
    })),
    words: pageResult.words.map((word) => ({
      ...word,
      bbox: cloneBbox(word.bbox),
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

function saveOriginalMappedSnapshotIfNeeded(): void {
  const currentResult = activeScan.value?.result
  if (originalMappedSnapshot !== null || currentResult === null || currentResult === undefined) {
    return
  }
  originalMappedSnapshot = {
    result: cloneOcrResult(currentResult),
    originalRawText: originalRawText.value,
    rawText: rawText.value,
    docKind: docKind.value,
    vendorName: vendorName.value,
    invoiceNumber: invoiceNumber.value,
    issuedAt: issuedAt.value,
    dueAt: dueAt.value,
    currency: currency.value,
    taxAmount: taxAmount.value,
    totalAmount: totalAmount.value,
    detectedSubtotal: detectedSubtotal.value,
    lineItems: cloneLineItems(lineItems.value),
    fieldBboxes: cloneFieldBboxes(fieldBboxes.value),
    templateName: templateName.value,
    hasRescannedDewarped: hasRescannedDewarped.value,
    isRawTextOpen: isRawTextOpen.value,
  }
}

function applyMappedFieldsFromResult(result: OcrResult): void {
  originalRawText.value = result.text
  rawText.value = result.text
  const mapped = autoMapOcrResult(result, { allowTextFallback: !isBookSampleActive.value })
  docKind.value = mapped.docKind
  vendorName.value = mapped.vendorName
  invoiceNumber.value = mapped.invoiceNumber
  issuedAt.value = mapped.issuedAt
  dueAt.value = mapped.dueAt
  currency.value = mapped.currency
  taxAmount.value = mapped.taxAmount
  totalAmount.value = mapped.totalAmount
  detectedSubtotal.value = mapped.detectedSubtotal
  lineItems.value = mapped.lineItems
  fieldBboxes.value = mapped.fieldBboxes
  templateName.value = buildDefaultTemplateName(mapped.vendorName, mapped.docKind)
}

function restoreOriginalMappedSnapshot(snapshot: MappedSnapshot): void {
  const currentScan = activeScan.value
  if (currentScan !== null) {
    activeScan.value = {
      ...currentScan,
      result: cloneOcrResult(snapshot.result),
    }
  }
  originalRawText.value = snapshot.originalRawText
  rawText.value = snapshot.rawText
  docKind.value = snapshot.docKind
  vendorName.value = snapshot.vendorName
  invoiceNumber.value = snapshot.invoiceNumber
  issuedAt.value = snapshot.issuedAt
  dueAt.value = snapshot.dueAt
  currency.value = snapshot.currency
  taxAmount.value = snapshot.taxAmount
  totalAmount.value = snapshot.totalAmount
  detectedSubtotal.value = snapshot.detectedSubtotal
  lineItems.value = cloneLineItems(snapshot.lineItems)
  fieldBboxes.value = cloneFieldBboxes(snapshot.fieldBboxes)
  templateName.value = snapshot.templateName
  hasRescannedDewarped.value = snapshot.hasRescannedDewarped
  isRawTextOpen.value = snapshot.isRawTextOpen
}

function cancelPendingRescan(): void {
  const shouldCancelBrowserOcr =
    rescanAbortController !== null || isRescanningDewarped.value
  rescanSeq += 1
  rescanAbortController?.abort()
  rescanAbortController = null
  isRescanningDewarped.value = false
  if (shouldCancelBrowserOcr) {
    browserOcr.cancel()
  }
}

function cancelPendingDewarpOperations(): void {
  dewarpSeq += 1
  dewarpAbortController?.abort()
  dewarpAbortController = null
  stopCornerPointerTracking()
  isDewarping.value = false
  cancelPendingRescan()
}

function setDewarpMethodForPage(pageKey: string, method: DewarpMethod | null): void {
  const next = { ...dewarpMethodByPage.value }
  if (method === null) {
    delete next[pageKey]
  } else {
    next[pageKey] = method
  }
  dewarpMethodByPage.value = next
}

function setDewarpedImageSizeForPage(
  pageKey: string,
  size: { width: number; height: number } | null,
): void {
  const next = { ...dewarpedImageSizeByPage.value }
  if (size === null) {
    delete next[pageKey]
  } else {
    next[pageKey] = size
  }
  dewarpedImageSizeByPage.value = next
}

function resetDewarpState(clearPreviews = true): void {
  cancelPendingDewarpOperations()
  isDewarpMode.value = false
  isPerspectiveMode.value = false
  dewarpQuad.value = defaultQuadForRect(1, 1)
  comparePercent.value = 50
  dewarpMethodByPage.value = {}
  dewarpedImageSizeByPage.value = {}
  hasRescannedDewarped.value = false
  dewarpNotice.value = null
  dewarpError.value = null
  if (clearPreviews) {
    originalMappedSnapshot = null
    revokeAllDewarpUrls()
  }
}

function cloneQuad(quad: QuadPoints): QuadPoints {
  return [
    { x: quad[0].x, y: quad[0].y },
    { x: quad[1].x, y: quad[1].y },
    { x: quad[2].x, y: quad[2].y },
    { x: quad[3].x, y: quad[3].y },
  ]
}

function clearCopyTimer(): void {
  if (copyResetTimer !== null) {
    clearTimeout(copyResetTimer)
    copyResetTimer = null
  }
}

function resetRegionOcrState(): void {
  reocrSeq += 1
  reocrAbortController?.abort()
  reocrAbortController = null
  regionBrowserOcr.cancel()
  clearCopyTimer()
  isPointerDragging.value = false
  activePointerId = null
  dragStartPoint.value = null
  dragBox.value = null
  drawnBox.value = null
  drawnBoxPage.value = null
  isReocringRegion.value = false
  reocrResult.value = null
  reocrError.value = null
  copyState.value = 'idle'
}

function abortAllOperations(): void {
  scanSeq += 1
  saveSeq += 1
  scanAbortController?.abort()
  scanAbortController = null
  saveAbortController?.abort()
  saveAbortController = null
  resetDewarpState(true)
  fixtureOcr.cancel()
  browserOcr.cancel()
  resetRegionOcrState()
}

function applyMappedScan(
  scan: ScanResponse,
  sourceKind: 'sample' | 'upload',
  sampleId: string | null,
  filename: string,
): void {
  activeScan.value = scan
  activeSourceKind.value = sourceKind
  activeSampleId.value = sampleId
  activeFilename.value = filename
  activePage.value = 1
  naturalImageSize.value = null

  const result = scan.result
  const text = result?.text ?? ''
  originalRawText.value = text
  rawText.value = text
  isRawTextOpen.value = isBookSampleId(sampleId)

  if (result !== null) {
    const mapped = autoMapOcrResult(result, { allowTextFallback: !isBookSampleId(sampleId) })
    docKind.value = mapped.docKind
    vendorName.value = mapped.vendorName
    invoiceNumber.value = mapped.invoiceNumber
    issuedAt.value = mapped.issuedAt
    dueAt.value = mapped.dueAt
    currency.value = mapped.currency
    taxAmount.value = mapped.taxAmount
    totalAmount.value = mapped.totalAmount
    detectedSubtotal.value = mapped.detectedSubtotal
    lineItems.value = mapped.lineItems
    fieldBboxes.value = mapped.fieldBboxes
    templateName.value = buildDefaultTemplateName(mapped.vendorName, mapped.docKind)
  } else {
    docKind.value = 'invoice'
    vendorName.value = ''
    invoiceNumber.value = ''
    issuedAt.value = ''
    dueAt.value = ''
    currency.value = 'USD'
    taxAmount.value = ''
    totalAmount.value = ''
    detectedSubtotal.value = ''
    lineItems.value = []
    fieldBboxes.value = {}
    templateName.value = buildDefaultTemplateName('', 'invoice')
  }

  savedTemplate.value = null
  saveError.value = null
  activeFieldTarget.value = null
  hoveredFieldKey.value = null
  isDrawMode.value = false
  step.value = 'edit'
}

async function ensurePreviewsForFile(
  file: File,
  scan: ScanResponse,
  seq: number,
  signal: AbortSignal,
): Promise<boolean> {
  if (hasUsablePreviewUrls(scan)) {
    return true
  }

  if (isPdfFile(file)) {
    try {
      const rendered = await renderPdfToPreviewUrls(file, {
        scale: 1.5,
        signal,
      })
      if (seq !== scanSeq || signal.aborted) {
        rendered.revoke()
        return false
      }
      revokePdfPreviews()
      activePdfRevoke = rendered.revoke
      pdfPreviewUrls.value = rendered.previewUrls
      return true
    } catch (cause) {
      if (isAbortError(cause) || seq !== scanSeq || signal.aborted) {
        return false
      }
      statusAnnouncement.value = 'Scanned document, but PDF preview could not be rendered.'
      return true
    }
  }

  if (file.type.startsWith('image/') && typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
    revokeLocalImagePreview()
    localImagePreviewUrl.value = URL.createObjectURL(file)
  }
  return true
}

async function loadAndScanSample(sample: DemoSampleItem, isInitial = false): Promise<void> {
  abortAllOperations()
  revokeAllLocalPreviews()

  const seq = ++scanSeq
  const controller = new AbortController()
  scanAbortController = controller

  scanError.value = null
  lastFailedSampleId.value = sample.id
  if (isInitial) {
    isInitializing.value = true
  }
  isScanning.value = true
  scanningMessage.value = `Scanning ${sample.title}...`
  statusAnnouncement.value = `Loading and scanning ${sample.title}.`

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
    if (seq !== scanSeq || controller.signal.aborted) {
      return
    }

    const file = new File([blob], sample.filename, {
      type: blob.type || sample.mimeType,
    })

    const scanResponse = await fixtureOcr.upload(file, {
      driver: 'fixture',
      profile: 'balanced',
      fixtureKey: sample.id,
    })

    if (seq !== scanSeq || controller.signal.aborted) {
      return
    }

    if (scanResponse === null) {
      throw new Error(fixtureOcr.error.value ?? `Could not scan sample "${sample.title}".`)
    }

    const previewReady = await ensurePreviewsForFile(file, scanResponse, seq, controller.signal)
    if (!previewReady || seq !== scanSeq || controller.signal.aborted) {
      return
    }

    lastFailedSampleId.value = null
    applyMappedScan(scanResponse, 'sample', sample.id, sample.filename)
    const count = lineItems.value.length
    statusAnnouncement.value = `Ready to review ${sample.title}. Mapped ${count} line item${count === 1 ? '' : 's'}.`
  } catch (cause) {
    if (isAbortError(cause) || seq !== scanSeq) {
      return
    }
    const message =
      cause instanceof Error ? cause.message : `Failed to load sample "${sample.title}".`
    scanError.value = message
    statusAnnouncement.value = `Error: ${message}`
  } finally {
    if (seq === scanSeq) {
      scanAbortController = null
      isScanning.value = false
      isInitializing.value = false
    }
  }
}

async function scanCustomFile(file: File): Promise<void> {
  const isImage = file.type.startsWith('image/')
  const isPdf = isPdfFile(file)
  if (!isImage && !isPdf) {
    scanError.value = 'Please choose an image (PNG, JPG, WebP) or PDF file.'
    statusAnnouncement.value = scanError.value
    return
  }

  abortAllOperations()
  revokeAllLocalPreviews()

  const seq = ++scanSeq
  const controller = new AbortController()
  scanAbortController = controller

  scanError.value = null
  lastFailedSampleId.value = null
  isInitializing.value = false
  isScanning.value = true
  scanningMessage.value = `Reading ${file.name} in your browser...`
  statusAnnouncement.value = `Scanning ${file.name} with in-browser OCR.`

  try {
    // Capture a direct object URL for custom images right away so previews are owner-managed.
    if (isImage && typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
      localImagePreviewUrl.value = URL.createObjectURL(file)
    }

    const ocrResult = await browserOcr.scanWithBrowserWasm(file, {
      profile: 'balanced',
      syncToServer: false,
      zeroServerImage: true,
    })

    if (seq !== scanSeq || controller.signal.aborted) {
      return
    }

    if (ocrResult === null) {
      throw new Error(
        browserOcr.error.value ??
          'In-browser OCR could not read this file. Try a sharper image or a text-based PDF.',
      )
    }

    const rawScan = browserOcr.scan.value
    const scanResponse: ScanResponse =
      rawScan !== null
        ? {
            ...rawScan,
            // Use component-owned localImagePreviewUrl / pdfPreviewUrls so previews never depend on worker lifecycle.
            preview_urls: {},
            redacted_preview_urls: { ...rawScan.redacted_preview_urls },
            pii_findings: [...rawScan.pii_findings],
            result: ocrResult,
          }
        : {
            scan_id: ocrResult.id,
            status: 'completed',
            progress: {
              processed_pages: ocrResult.pages.length,
              total_pages: ocrResult.pages.length,
              percent: 100,
            },
            requires_password: false,
            original_filename: file.name,
            preview_urls: {},
            redacted_preview_urls: {},
            pii_findings: [],
            result: ocrResult,
          }

    if (isPdf) {
      // Render crisp PDF.js preview URLs owned by this component so they stay valid after worker teardown.
      const rendered = await renderPdfToPreviewUrls(file, {
        scale: 1.5,
        signal: controller.signal,
      })
      if (seq !== scanSeq || controller.signal.aborted) {
        rendered.revoke()
        return
      }
      revokePdfPreviews()
      activePdfRevoke = rendered.revoke
      pdfPreviewUrls.value = rendered.previewUrls
    }

    applyMappedScan(scanResponse, 'upload', null, file.name)
    const count = lineItems.value.length
    statusAnnouncement.value = `Scanned ${file.name}. Found ${count} line item${count === 1 ? '' : 's'}.`
  } catch (cause) {
    if (isAbortError(cause) || seq !== scanSeq) {
      return
    }
    const message =
      cause instanceof Error ? cause.message : `Could not scan "${file.name}".`
    scanError.value = message
    statusAnnouncement.value = `Error: ${message}`
  } finally {
    if (seq === scanSeq) {
      scanAbortController = null
      isScanning.value = false
    }
  }
}

function openFilePicker(): void {
  fileInputRef.value?.click()
}

function handleFileInputChange(event: Event): void {
  const input = event.currentTarget
  if (!(input instanceof HTMLInputElement)) {
    return
  }
  const file = input.files?.[0]
  input.value = ''
  if (file !== undefined) {
    void scanCustomFile(file)
  }
}

function handleDragEnter(): void {
  isDraggingFile.value = true
}

function handleDragOver(event: DragEvent): void {
  event.preventDefault()
  isDraggingFile.value = true
}

function handleDragLeave(event: DragEvent): void {
  const current = event.currentTarget
  const related = event.relatedTarget
  if (current instanceof HTMLElement && related instanceof Node && current.contains(related)) {
    return
  }
  isDraggingFile.value = false
}

function handleDrop(event: DragEvent): void {
  event.preventDefault()
  isDraggingFile.value = false
  const file = event.dataTransfer?.files[0]
  if (file !== undefined) {
    void scanCustomFile(file)
  }
}

function handleRetryLastSample(): void {
  const targetId = lastFailedSampleId.value ?? DEFAULT_INVOICE_SAMPLE.id
  const sample =
    demoState.value.samples.find((s) => s.id === targetId) ??
    (targetId === DEFAULT_SEVERE_BOOK_SAMPLE.id
      ? severeBookSample.value
      : targetId === DEFAULT_EXTREME_RECEIPT_SAMPLE.id
        ? extremeReceiptSample.value
        : targetId === DEFAULT_BOOK_SAMPLE.id
          ? bookSample.value
          : targetId === DEFAULT_RECEIPT_SAMPLE.id
            ? receiptSample.value
            : invoiceSample.value)
  void loadAndScanSample(sample, activeScan.value === null)
}

function handlePreviewImageLoad(event: Event): void {
  const img = event.currentTarget
  if (!(img instanceof HTMLImageElement)) {
    return
  }
  if (img.naturalWidth > 0 && img.naturalHeight > 0) {
    const size = {
      width: img.naturalWidth,
      height: img.naturalHeight,
    }
    if (activePageIsDewarped.value && !showDewarpCompare.value && !isPerspectiveMode.value) {
      setDewarpedImageSizeForPage(String(activePage.value), size)
    } else {
      naturalImageSize.value = size
    }
  }
}

function handleDewarpedImageLoad(event: Event): void {
  const img = event.currentTarget
  if (!(img instanceof HTMLImageElement)) {
    return
  }
  if (img.naturalWidth > 0 && img.naturalHeight > 0) {
    setDewarpedImageSizeForPage(String(activePage.value), {
      width: img.naturalWidth,
      height: img.naturalHeight,
    })
  }
}

function changePage(delta: number): void {
  const next = Math.max(1, Math.min(pageCount.value, activePage.value + delta))
  if (next !== activePage.value) {
    cancelPendingDewarpOperations()
    isPerspectiveMode.value = false
    dewarpQuad.value = defaultQuadForRect(1, 1)
    dewarpNotice.value = null
    dewarpError.value = null
    activePage.value = next
    naturalImageSize.value = null
  }
}

function goToStep(nextStep: WorkflowStep): void {
  if (nextStep === 'upload') {
    step.value = 'upload'
    statusAnnouncement.value = 'Step 1: Upload a document or pick a sample.'
    return
  }
  if (activeScan.value === null) {
    return
  }
  step.value = nextStep
  if (nextStep === 'edit') {
    statusAnnouncement.value = 'Step 2: Review and edit mapped fields.'
  } else {
    isDrawMode.value = false
    isDewarpMode.value = false
    isPerspectiveMode.value = false
    stopCornerPointerTracking()
    statusAnnouncement.value = 'Step 3: Read-only preview.'
  }
}

function startNewUpload(): void {
  abortAllOperations()
  revokeAllLocalPreviews()
  activeScan.value = null
  activeSampleId.value = null
  activeFilename.value = ''
  activePage.value = 1
  naturalImageSize.value = null
  vendorName.value = ''
  invoiceNumber.value = ''
  issuedAt.value = ''
  dueAt.value = ''
  currency.value = 'USD'
  taxAmount.value = ''
  totalAmount.value = ''
  detectedSubtotal.value = ''
  lineItems.value = []
  fieldBboxes.value = {}
  originalRawText.value = ''
  rawText.value = ''
  templateName.value = ''
  savedTemplate.value = null
  saveError.value = null
  scanError.value = null
  activeFieldTarget.value = null
  hoveredFieldKey.value = null
  isDrawMode.value = false
  isInitializing.value = false
  isScanning.value = false
  step.value = 'upload'
  statusAnnouncement.value = 'Ready for a new upload.'
}

function focusHeaderField(key: string, label: string): void {
  activeFieldTarget.value = { kind: 'header', key, label }
  const entry = fieldBboxes.value[key]
  if (entry !== undefined && entry.page !== activePage.value) {
    activePage.value = entry.page
  }
}

function focusLineField(
  item: LineItemDraft,
  column: 'description' | 'qty' | 'unitPrice' | 'amount',
  index: number,
): void {
  const labelMap: Record<'description' | 'qty' | 'unitPrice' | 'amount', string> = {
    description: `item ${index + 1} description`,
    qty: `item ${index + 1} qty`,
    unitPrice: `item ${index + 1} unit price`,
    amount: `item ${index + 1} amount`,
  }
  const key = `item:${item.id}`
  activeFieldTarget.value = {
    kind: 'line',
    key,
    label: labelMap[column],
    lineId: item.id,
    column,
  }
  const entry = fieldBboxes.value[key]
  if (entry !== undefined && entry.page !== activePage.value) {
    activePage.value = entry.page
  }
}

function highlightPreviewField(key: string | null): void {
  hoveredFieldKey.value = key
  if (key === null) {
    return
  }
  const entry = fieldBboxes.value[key]
  if (entry !== undefined && entry.page !== activePage.value) {
    activePage.value = entry.page
  }
}

function addLineItem(): void {
  const newItem: LineItemDraft = {
    id: createLineId(),
    description: '',
    qty: '1',
    unitPrice: '',
    amount: '',
    bbox: null,
    page: activePage.value,
  }
  lineItems.value = [...lineItems.value, newItem]
  statusAnnouncement.value = `Added line item ${lineItems.value.length}.`
}

function removeLineItem(itemId: string): void {
  lineItems.value = lineItems.value.filter((item) => item.id !== itemId)
  const nextBboxes = { ...fieldBboxes.value }
  delete nextBboxes[`item:${itemId}`]
  fieldBboxes.value = nextBboxes
  if (activeFieldTarget.value?.lineId === itemId) {
    activeFieldTarget.value = null
  }
  statusAnnouncement.value = 'Removed line item.'
}

function syncLineItemAmount(item: LineItemDraft): void {
  const qty = parseLooseAmount(item.qty)
  const unit = parseLooseAmount(item.unitPrice)
  if (qty !== null && unit !== null && qty >= 0 && unit >= 0) {
    item.amount = roundMoney(qty * unit).toFixed(2)
  }
}

function recalculateTotal(): void {
  const tax = parseLooseAmount(taxAmount.value) ?? 0
  totalAmount.value = roundMoney(computedSubtotalNumber.value + tax).toFixed(2)
  statusAnnouncement.value = `Recalculated total to ${formattedTotal.value}.`
}

function resetRawText(): void {
  rawText.value = originalRawText.value
  statusAnnouncement.value = 'Restored original extracted text.'
}

function onRawTextDetailsToggle(event: Event): void {
  const details = event.currentTarget
  if (details instanceof HTMLDetailsElement) {
    isRawTextOpen.value = details.open
  }
}

function clearDrawDragState(): void {
  isPointerDragging.value = false
  dragStartPoint.value = null
  dragBox.value = null
  activePointerId = null
}

function toggleDrawMode(): void {
  isDrawMode.value = !isDrawMode.value
  if (!isDrawMode.value) {
    clearDrawDragState()
    statusAnnouncement.value = 'Draw box to OCR turned off.'
  } else {
    if (isDewarpMode.value) {
      stopCornerPointerTracking()
      isDewarpMode.value = false
      isPerspectiveMode.value = false
    }
    if (activePageIsDewarped.value && isCroppedFlatbedDewarp.value && comparePercent.value < 100) {
      comparePercent.value = 100
    }
    statusAnnouncement.value = 'Draw box to OCR active. Drag over any text on the document, or press Escape to cancel.'
  }
}

function toggleDewarpMode(): void {
  if (isDewarping.value || activePreviewUrl.value === null) {
    return
  }
  if (isDewarpMode.value) {
    closeDewarpMode(false)
    return
  }
  isDrawMode.value = false
  clearDrawDragState()
  dewarpError.value = null
  isDewarpMode.value = true
  statusAnnouncement.value =
    'Dewarp tools opened. Auto-flatten sheet boundaries and curved lines, or adjust 4-corner perspective handles. Press Escape to close.'
}

function closeDewarpMode(restoreFocus: boolean): void {
  stopCornerPointerTracking()
  isDewarpMode.value = false
  isPerspectiveMode.value = false
  statusAnnouncement.value = 'Exited Dewarp mode.'
  if (restoreFocus && !isDewarping.value) {
    void nextTick(() => {
      dewarpToggleRef.value?.focus()
    })
  }
}

function togglePerspectiveMode(): void {
  const next = !isPerspectiveMode.value
  isPerspectiveMode.value = next
  if (!next) {
    stopCornerPointerTracking()
    statusAnnouncement.value = '4-corner perspective handles hidden.'
  } else {
    statusAnnouncement.value =
      '4-corner perspective handles shown. Drag a corner or use arrow keys (Shift for 5%).'
  }
}

function resetDewarpCorners(): void {
  dewarpQuad.value = defaultQuadForRect(1, 1)
  statusAnnouncement.value = 'Perspective corners reset to full page.'
}

function pointerEventToNormalizedPoint(event: PointerEvent): Point2D | null {
  const frame = previewFrameRef.value
  if (frame === null) {
    return null
  }
  const rect = frame.getBoundingClientRect()
  if (rect.width <= 0 || rect.height <= 0) {
    return null
  }
  return {
    x: clamp((event.clientX - rect.left) / rect.width, 0, 1),
    y: clamp((event.clientY - rect.top) / rect.height, 0, 1),
  }
}

function onDewarpCornerPointerDown(index: 0 | 1 | 2 | 3, event: PointerEvent): void {
  if (isDewarping.value || activeCornerIndex !== null) {
    return
  }
  if (event.pointerType === 'mouse' && event.button !== 0) {
    return
  }
  event.preventDefault()
  activeCornerIndex = index
  activeCornerPointerId = typeof event.pointerId === 'number' ? event.pointerId : null
  activeCornerButton =
    event.currentTarget instanceof HTMLButtonElement ? event.currentTarget : null

  if (
    activeCornerButton !== null &&
    activeCornerPointerId !== null &&
    typeof activeCornerButton.setPointerCapture === 'function'
  ) {
    try {
      activeCornerButton.setPointerCapture(activeCornerPointerId)
    } catch {
      // Ignore synthetic pointer capture errors.
    }
  }

  if (typeof window !== 'undefined') {
    window.addEventListener('pointermove', onDewarpCornerPointerMove)
    window.addEventListener('pointerup', onDewarpCornerPointerUp)
    window.addEventListener('pointercancel', onDewarpCornerPointerUp)
  }
}

function onDewarpCornerPointerMove(event: PointerEvent): void {
  if (activeCornerIndex === null) {
    return
  }
  if (
    activeCornerPointerId !== null &&
    typeof event.pointerId === 'number' &&
    event.pointerId !== activeCornerPointerId
  ) {
    return
  }
  const pt = pointerEventToNormalizedPoint(event)
  if (pt === null) {
    return
  }
  const updated = cloneQuad(dewarpQuad.value)
  updated[activeCornerIndex] = pt
  dewarpQuad.value = updated
}

function onDewarpCornerPointerUp(event: PointerEvent): void {
  if (
    activeCornerPointerId !== null &&
    typeof event.pointerId === 'number' &&
    event.pointerId !== activeCornerPointerId
  ) {
    return
  }
  stopCornerPointerTracking()
}

function onDewarpCornerKeydown(index: 0 | 1 | 2 | 3, event: KeyboardEvent): void {
  if (isDewarping.value) {
    return
  }
  const delta = event.shiftKey ? 0.05 : 0.01
  let dx = 0
  let dy = 0

  if (event.key === 'ArrowLeft') dx = -delta
  else if (event.key === 'ArrowRight') dx = delta
  else if (event.key === 'ArrowUp') dy = -delta
  else if (event.key === 'ArrowDown') dy = delta
  else return

  event.preventDefault()
  const updated = cloneQuad(dewarpQuad.value)
  const current = updated[index]
  const nextPoint: Point2D = {
    x: Math.round(clamp(current.x + dx, 0, 1) * 1000) / 1000,
    y: Math.round(clamp(current.y + dy, 0, 1) * 1000) / 1000,
  }
  updated[index] = nextPoint
  dewarpQuad.value = updated
  statusAnnouncement.value = `${DEWARP_CORNER_LABELS[index]} moved to x ${Math.round(nextPoint.x * 100)}%, y ${Math.round(nextPoint.y * 100)}%.`
}

function setDewarpedPageUrl(pageKey: string, nextUrl: string, blob: Blob | null): void {
  const prevUrl = dewarpedPreviewUrlsByPage.value[pageKey]
  if (prevUrl !== undefined && prevUrl !== nextUrl) {
    revokeDewarpBlobUrl(prevUrl)
  }
  if (blob !== null) {
    managedDewarpBlobUrls.add(nextUrl)
    dewarpedBlobsByPage.set(pageKey, blob)
  } else {
    dewarpedBlobsByPage.delete(pageKey)
  }
  dewarpedPreviewUrlsByPage.value = {
    ...dewarpedPreviewUrlsByPage.value,
    [pageKey]: nextUrl,
  }
  dewarpBlobVersion.value += 1
}

async function applyClientDewarp(
  sourceUrl: string,
  pageKey: string,
  mode: 'auto_flatten' | 'perspective',
  quad: QuadPoints,
  seq: number,
  signal: AbortSignal,
): Promise<ClientDewarpOutcome | null> {
  const result = await dewarpImageFromUrl(
    sourceUrl,
    mode === 'auto_flatten'
      ? { mode: 'auto_flatten', maxSide: 1600, mimeType: 'image/png' }
      : { mode: 'perspective', quad, maxSide: 1600, mimeType: 'image/png' },
  )

  if (seq !== dewarpSeq || signal.aborted) {
    URL.revokeObjectURL(result.previewUrl)
    return null
  }

  let applied = true
  let methodSummary = '4-corner perspective dewarp applied.'

  if (mode === 'auto_flatten' && 'method' in result) {
    setDewarpMethodForPage(pageKey, result.method)
    if (result.method === 'coons_patch') {
      comparePercent.value = 100
      methodSummary = 'Auto-flattened sheet boundaries (Coons patch).'
    } else if (result.method === 'both') {
      comparePercent.value = 100
      methodSummary = 'Auto-flattened sheet boundaries + curve refinement.'
    } else if (result.method === 'book_curve') {
      comparePercent.value = 50
      methodSummary = `Book-curve dewarp applied (max shift ${Math.round(result.maxShiftPx)} px).`
    } else {
      applied = false
      comparePercent.value = 50
      methodSummary = 'Page appears flat — no flatten needed.'
    }
  } else {
    setDewarpMethodForPage(pageKey, 'perspective')
    comparePercent.value = 50
  }

  if (applied) {
    saveOriginalMappedSnapshotIfNeeded()
  }

  setDewarpedPageUrl(pageKey, result.previewUrl, result.blob)
  resetRegionOcrState()
  setDewarpedImageSizeForPage(
    pageKey,
    result.width > 0 && result.height > 0 ? { width: result.width, height: result.height } : null,
  )
  hasRescannedDewarped.value = false
  isPerspectiveMode.value = false
  stopCornerPointerTracking()

  dewarpNotice.value = applied
    ? `${methodSummary} Running OCR on flattened image…`
    : methodSummary
  statusAnnouncement.value = dewarpNotice.value

  return { applied, methodSummary }
}

async function runDewarp(mode: 'auto_flatten' | 'perspective'): Promise<void> {
  const scan = activeScan.value
  const sourceUrl = basePreviewUrl.value
  if (scan === null || sourceUrl === null || isDewarping.value) {
    return
  }

  const pageNumber = activePage.value
  const pageKey = String(pageNumber)
  const requestScanId = scan.scan_id
  const profile: OcrProfile = mode === 'auto_flatten' ? 'book_page' : 'mobile_photo'
  const quadSnapshot = cloneQuad(dewarpQuad.value)

  cancelPendingRescan()
  dewarpSeq += 1
  const seq = dewarpSeq
  dewarpAbortController?.abort()
  const controller = new AbortController()
  dewarpAbortController = controller

  isDewarping.value = true
  dewarpError.value = null
  dewarpNotice.value =
    mode === 'auto_flatten' ? 'Auto-flattening document...' : 'Applying perspective warp...'
  statusAnnouncement.value = dewarpNotice.value

  const isClientDewarpSample =
    activeSourceKind.value === 'sample' &&
    (isBookSampleId(activeSampleId.value) ||
      activeSampleId.value === DEFAULT_EXTREME_RECEIPT_SAMPLE.id)
  const useClientDirectly =
    isClientDewarpSample ||
    activeSourceKind.value === 'upload' ||
    scan.result?.trace.driver === 'browser_wasm' ||
    sourceUrl.startsWith('blob:')

  let pendingAutoOcr: { blob?: Blob; methodSummary: string } | null = null

  try {
    if (useClientDirectly) {
      const outcome = await applyClientDewarp(
        sourceUrl,
        pageKey,
        mode,
        quadSnapshot,
        seq,
        controller.signal,
      )
      if (outcome !== null && outcome.applied) {
        pendingAutoOcr = { methodSummary: outcome.methodSummary }
      }
    } else {
      const bodyPayload: Record<string, unknown> = {
        page: pageNumber,
        profile,
        ...(mode === 'perspective' ? { quad: quadSnapshot } : {}),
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
        seq !== dewarpSeq ||
        controller.signal.aborted ||
        activeScan.value?.scan_id !== requestScanId
      ) {
        return
      }

      if (typeof data.after_preview_url === 'string' && data.after_preview_url.length > 0) {
        const afterPreviewUrl = data.after_preview_url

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
            throw new Error(`Could not fetch dewarped image (HTTP ${response.status}).`)
          }
          fetchedBlob = await response.blob()
        } catch (fetchCause) {
          if (
            isAbortError(fetchCause) ||
            seq !== dewarpSeq ||
            controller.signal.aborted ||
            activeScan.value?.scan_id !== requestScanId ||
            activePage.value !== pageNumber
          ) {
            return
          }
          fetchErrorMessage =
            fetchCause instanceof Error
              ? fetchCause.message
              : 'Could not download dewarped image.'
        }

        if (
          seq !== dewarpSeq ||
          controller.signal.aborted ||
          activeScan.value?.scan_id !== requestScanId ||
          activePage.value !== pageNumber
        ) {
          return
        }

        saveOriginalMappedSnapshotIfNeeded()
        resetRegionOcrState()
        const nextWidth = typeof data.width_px === 'number' && data.width_px > 0 ? data.width_px : null
        const nextHeight =
          typeof data.height_px === 'number' && data.height_px > 0 ? data.height_px : null
        setDewarpedImageSizeForPage(
          pageKey,
          nextWidth !== null && nextHeight !== null ? { width: nextWidth, height: nextHeight } : null,
        )
        hasRescannedDewarped.value = false
        isPerspectiveMode.value = false
        stopCornerPointerTracking()

        let methodSummary = '4-corner perspective dewarp applied via server pipeline.'
        if (mode === 'auto_flatten') {
          const appliedStages = Array.isArray(data.applied_stages) ? data.applied_stages : []
          const hasAutoFlatten = appliedStages.includes('auto_flatten')
          const orig = naturalImageSize.value
          const aspectChanged =
            orig !== null &&
            nextWidth !== null &&
            nextHeight !== null &&
            orig.width > 0 &&
            orig.height > 0 &&
            Math.abs(nextWidth / nextHeight / (orig.width / orig.height) - 1) > 0.03
          if (hasAutoFlatten && aspectChanged) {
            setDewarpMethodForPage(pageKey, 'coons_patch')
            comparePercent.value = 100
            methodSummary = 'Auto-flattened sheet boundaries (Coons patch).'
          } else {
            setDewarpMethodForPage(pageKey, 'book_curve')
            comparePercent.value = 50
            methodSummary = hasAutoFlatten
              ? 'Auto-flatten pipeline applied via server.'
              : 'Book-curve dewarp applied via server pipeline.'
          }
        } else {
          setDewarpMethodForPage(pageKey, 'perspective')
          comparePercent.value = 50
        }

        if (fetchedBlob !== null) {
          const blobUrl = URL.createObjectURL(fetchedBlob)
          setDewarpedPageUrl(pageKey, blobUrl, fetchedBlob)
          dewarpNotice.value = `${methodSummary} Running OCR on flattened image…`
          statusAnnouncement.value = dewarpNotice.value
          pendingAutoOcr = { blob: fetchedBlob, methodSummary }
        } else {
          setDewarpedPageUrl(pageKey, afterPreviewUrl, null)
          const detail = fetchErrorMessage ?? 'Unknown network error.'
          dewarpError.value = `Image dewarped, but could not fetch bytes for automatic OCR: ${detail}`
          dewarpNotice.value = null
          statusAnnouncement.value = dewarpError.value
        }
      } else {
        const outcome = await applyClientDewarp(
          sourceUrl,
          pageKey,
          mode,
          quadSnapshot,
          seq,
          controller.signal,
        )
        if (outcome !== null && outcome.applied) {
          pendingAutoOcr = { methodSummary: outcome.methodSummary }
        }
      }
    }
  } catch (cause) {
    if (
      isAbortError(cause) ||
      seq !== dewarpSeq ||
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
        const outcome = await applyClientDewarp(
          sourceUrl,
          pageKey,
          mode,
          quadSnapshot,
          seq,
          controller.signal,
        )
        if (outcome !== null && outcome.applied) {
          pendingAutoOcr = { methodSummary: outcome.methodSummary }
        }
      } catch (fallbackCause) {
        if (isAbortError(fallbackCause) || seq !== dewarpSeq || controller.signal.aborted) {
          return
        }
        dewarpError.value =
          fallbackCause instanceof Error
            ? fallbackCause.message
            : 'Client-side dewarping failed.'
        dewarpNotice.value = null
        statusAnnouncement.value = `Error: ${dewarpError.value}`
        return
      }
    } else {
      dewarpError.value =
        cause instanceof Error ? cause.message : 'Could not dewarp document preview.'
      dewarpNotice.value = null
      statusAnnouncement.value = `Error: ${dewarpError.value}`
      return
    }
  } finally {
    if (seq === dewarpSeq) {
      dewarpAbortController = null
      isDewarping.value = false
    }
  }

  if (
    seq !== dewarpSeq ||
    controller.signal.aborted ||
    activeScan.value?.scan_id !== requestScanId ||
    activePage.value !== pageNumber
  ) {
    return
  }

  if (pendingAutoOcr !== null) {
    void rescanDewarped({
      ...(pendingAutoOcr.blob !== undefined ? { blob: pendingAutoOcr.blob } : {}),
      methodSummary: pendingAutoOcr.methodSummary,
      isAuto: true,
    })
  }
}

function revertDewarp(): void {
  const pageNumber = activePage.value
  const pageKey = String(pageNumber)
  cancelPendingDewarpOperations()
  resetRegionOcrState()

  const prevUrl = dewarpedPreviewUrlsByPage.value[pageKey]
  if (prevUrl !== undefined) {
    revokeDewarpBlobUrl(prevUrl)
  }
  dewarpedBlobsByPage.delete(pageKey)

  const nextUrls = { ...dewarpedPreviewUrlsByPage.value }
  delete nextUrls[pageKey]
  dewarpedPreviewUrlsByPage.value = nextUrls
  dewarpBlobVersion.value += 1

  const remainingDewarpedCount = Object.keys(nextUrls).length
  let restoredOcr = false

  if (originalMappedSnapshot !== null) {
    if (remainingDewarpedCount === 0) {
      restoreOriginalMappedSnapshot(originalMappedSnapshot)
      originalMappedSnapshot = null
      restoredOcr = true
    } else {
      const currentScan = activeScan.value
      const origPage = originalMappedSnapshot.result.pages.find(
        (p) => p.page_number === pageNumber,
      )
      if (currentScan !== null && currentScan.result !== null && origPage !== undefined) {
        const restoredResult = splicePageOcrResult(currentScan.result, pageNumber, origPage)
        activeScan.value = {
          ...currentScan,
          result: restoredResult,
        }
        applyMappedFieldsFromResult(restoredResult)
        hasRescannedDewarped.value = false
        restoredOcr = true
      }
    }
  } else {
    hasRescannedDewarped.value = false
  }

  if (
    activeFieldTarget.value?.kind === 'line' &&
    !lineItems.value.some((item) => item.id === activeFieldTarget.value?.lineId)
  ) {
    activeFieldTarget.value = null
  }

  isPerspectiveMode.value = false
  comparePercent.value = 50
  setDewarpMethodForPage(pageKey, null)
  setDewarpedImageSizeForPage(pageKey, null)
  dewarpError.value = null
  dewarpNotice.value = restoredOcr
    ? 'Reverted to original page image and OCR result.'
    : 'Reverted to original page image.'
  statusAnnouncement.value = dewarpNotice.value
}

function selectFirstMappedField(): ActiveFieldTarget | null {
  const bboxes = fieldBboxes.value
  let target: ActiveFieldTarget | null = null

  if (vendorName.value.trim().length > 0 || bboxes['vendorName'] !== undefined) {
    target = { kind: 'header', key: 'vendorName', label: 'Vendor' }
  } else if (invoiceNumber.value.trim().length > 0 || bboxes['invoiceNumber'] !== undefined) {
    target = { kind: 'header', key: 'invoiceNumber', label: 'Reference #' }
  } else {
    const firstItem = lineItems.value[0]
    if (firstItem !== undefined) {
      target = {
        kind: 'line',
        key: `item:${firstItem.id}`,
        label: 'item 1 description',
        lineId: firstItem.id,
        column: 'description',
      }
    } else if (totalAmount.value.trim().length > 0 || bboxes['totalAmount'] !== undefined) {
      target = { kind: 'header', key: 'totalAmount', label: 'Total' }
    }
  }

  activeFieldTarget.value = target
  return target
}

function prepareDewarpedBlobForOcr(blob: Blob, signal: AbortSignal): Promise<Blob> {
  if (
    !blob.type.startsWith('image/') ||
    typeof document === 'undefined' ||
    typeof Image === 'undefined' ||
    typeof URL === 'undefined' ||
    typeof URL.createObjectURL !== 'function'
  ) {
    return Promise.resolve(blob)
  }

  return new Promise<Blob>((resolve, reject) => {
    if (signal.aborted) {
      reject(new DOMException('OCR image preparation aborted.', 'AbortError'))
      return
    }

    const objectUrl = URL.createObjectURL(blob)
    const img = new Image()
    let settled = false

    const cleanup = (): void => {
      signal.removeEventListener('abort', onAbort)
      img.onload = null
      img.onerror = null
      URL.revokeObjectURL(objectUrl)
    }

    const onAbort = (): void => {
      if (settled) return
      settled = true
      cleanup()
      img.src = ''
      reject(new DOMException('OCR image preparation aborted.', 'AbortError'))
    }

    img.onload = () => {
      if (settled) return
      if (signal.aborted) {
        onAbort()
        return
      }
      settled = true
      cleanup()

      const naturalWidth = img.naturalWidth
      const naturalHeight = img.naturalHeight
      const targetMinWidth = 1200
      const maxScale = 1.8
      const maxOutputSide = 2400

      if (naturalWidth <= 0 || naturalHeight <= 0 || naturalWidth >= targetMinWidth) {
        resolve(blob)
        return
      }

      const maxNaturalSide = Math.max(naturalWidth, naturalHeight)
      const desiredScale = Math.min(maxScale, targetMinWidth / naturalWidth)
      const scale =
        maxNaturalSide * desiredScale > maxOutputSide
          ? Math.max(1, maxOutputSide / maxNaturalSide)
          : desiredScale
      const targetWidth = Math.max(1, Math.round(naturalWidth * scale))
      const targetHeight = Math.max(1, Math.round(naturalHeight * scale))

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
          resolve(blob)
          return
        }

        ctx.fillStyle = '#ffffff'
        ctx.fillRect(0, 0, targetWidth, targetHeight)
        ctx.imageSmoothingEnabled = true
        ctx.imageSmoothingQuality = 'high'
        ctx.drawImage(img, 0, 0, targetWidth, targetHeight)

        const imageData = ctx.getImageData(0, 0, targetWidth, targetHeight)
        const data = imageData.data
        const hist = new Uint32Array(256)
        let sampled = 0
        const marginX = Math.floor(targetWidth * 0.05)
        const marginY = Math.floor(targetHeight * 0.05)

        for (let y = marginY; y < targetHeight - marginY; y += 2) {
          for (let x = marginX; x < targetWidth - marginX; x += 2) {
            const idx = (y * targetWidth + x) * 4
            const lum = Math.min(
              255,
              Math.max(
                0,
                Math.round(
                  0.299 * (data[idx] ?? 255) +
                    0.587 * (data[idx + 1] ?? 255) +
                    0.114 * (data[idx + 2] ?? 255),
                ),
              ),
            )
            hist[lum] = (hist[lum] ?? 0) + 1
            sampled += 1
          }
        }

        let pLow = 0
        let pHigh = 255
        if (sampled > 0) {
          const lowTarget = Math.max(1, Math.floor(sampled * 0.005))
          const highTarget = Math.max(1, Math.floor(sampled * 0.9))
          let cumulative = 0
          let foundLow = false
          for (let bin = 0; bin < 256; bin += 1) {
            cumulative += hist[bin] ?? 0
            if (!foundLow && cumulative >= lowTarget) {
              pLow = bin
              foundLow = true
            }
            if (cumulative >= highTarget) {
              pHigh = bin
              break
            }
          }
        }

        if (pHigh - pLow < 40) {
          releaseCanvas()
          resolve(blob)
          return
        }

        const blackPoint = pLow <= 110 ? pLow : 0
        const whitePoint = pHigh >= 140 ? pHigh : 255
        const span = Math.max(1, whitePoint - blackPoint)

        for (let i = 0; i < data.length; i += 4) {
          const lum =
            0.299 * (data[i] ?? 255) +
            0.587 * (data[i + 1] ?? 255) +
            0.114 * (data[i + 2] ?? 255)
          const stretched = ((lum - blackPoint) * 255) / span
          const adjusted = Math.min(255, Math.max(0, Math.round((stretched - 128) * 1.15 + 128)))
          data[i] = adjusted
          data[i + 1] = adjusted
          data[i + 2] = adjusted
          data[i + 3] = 255
        }
        ctx.putImageData(imageData, 0, 0)

        canvas.toBlob((outBlob) => {
          releaseCanvas()
          if (signal.aborted) {
            reject(new DOMException('OCR image preparation aborted.', 'AbortError'))
            return
          }
          resolve(outBlob ?? blob)
        }, 'image/png')
      } catch {
        releaseCanvas()
        resolve(blob)
      }
    }

    img.onerror = () => {
      if (settled) return
      settled = true
      cleanup()
      resolve(blob)
    }

    signal.addEventListener('abort', onAbort, { once: true })
    img.src = objectUrl
  })
}

async function executeDewarpRescanWithBlob(
  blob: Blob,
  pageNumber: number,
  requestScanId: string,
  seq: number,
  controller: AbortController,
  options?: { methodSummary?: string; isAuto?: boolean },
): Promise<void> {
  const ocrBlob = await prepareDewarpedBlobForOcr(blob, controller.signal)
  if (
    seq !== rescanSeq ||
    controller.signal.aborted ||
    activeScan.value?.scan_id !== requestScanId
  ) {
    return
  }

  const mimeType = ocrBlob.type || blob.type || 'image/jpeg'
  const ext = mimeType === 'image/png' ? 'png' : 'jpg'
  const baseName = (activeFilename.value || 'page').replace(/\.[^.]+$/, '') || 'page'
  const file = new File([ocrBlob], `${baseName}-dewarped.${ext}`, {
    type: mimeType,
  })

  const profile: OcrProfile = isBookSampleActive.value ? 'book_page' : 'balanced'
  const result = await browserOcr.scanWithBrowserWasm(file, {
    profile,
    syncToServer: false,
    zeroServerImage: true,
  })

  if (
    seq !== rescanSeq ||
    controller.signal.aborted ||
    activeScan.value?.scan_id !== requestScanId
  ) {
    return
  }

  if (result === null) {
    if (browserOcr.status.value === 'cancelled') {
      return
    }
    throw new Error(browserOcr.error.value ?? 'Could not re-scan dewarped image.')
  }

  const currentScan = activeScan.value
  if (currentScan === null || currentScan.scan_id !== requestScanId) {
    return
  }

  const freshPage = result.pages[0]
  const nextResult =
    currentScan.result !== null && currentScan.result.pages.length > 1 && freshPage !== undefined
      ? splicePageOcrResult(currentScan.result, pageNumber, freshPage, result.text)
      : result

  activeScan.value = {
    ...currentScan,
    result: nextResult,
  }

  applyMappedFieldsFromResult(nextResult)
  const selectedTarget = selectFirstMappedField()
  if (isBookSampleActive.value) {
    isRawTextOpen.value = true
  }
  hasRescannedDewarped.value = true

  const trimmed = result.text.trim()
  const wordCount =
    trimmed.length > 0 ? trimmed.split(/\s+/).length : (freshPage?.words.length ?? 0)
  const rawConf = result.average_confidence
  const pct = Math.round(
    Number.isFinite(rawConf) ? (rawConf <= 1 ? rawConf * 100 : rawConf) : 0,
  )
  const summaryPrefix = options?.methodSummary ? `${options.methodSummary} ` : ''
  const selectedSuffix = selectedTarget !== null ? ` Selected ${selectedTarget.label}.` : ''
  dewarpError.value = null
  dewarpNotice.value =
    options?.isAuto === true
      ? `${summaryPrefix}OCR updated (${wordCount} word${wordCount === 1 ? '' : 's'}, ${pct}% confidence).${selectedSuffix}`
      : `Re-scanned dewarped image (${wordCount} word${wordCount === 1 ? '' : 's'}, ${pct}% confidence).${selectedSuffix}`
  statusAnnouncement.value = dewarpNotice.value
}

async function rescanDewarped(options?: {
  blob?: Blob
  methodSummary?: string
  isAuto?: boolean
}): Promise<void> {
  const scan = activeScan.value
  const pageNumber = activePage.value
  const pageKey = String(pageNumber)
  const blob = options?.blob ?? dewarpedBlobsByPage.get(pageKey)
  if (scan === null || blob === undefined || isDewarping.value) {
    return
  }
  if (options?.isAuto !== true && isRescanningDewarped.value) {
    return
  }

  saveOriginalMappedSnapshotIfNeeded()

  const shouldCancelPrior = rescanAbortController !== null || isRescanningDewarped.value
  rescanSeq += 1
  const seq = rescanSeq
  rescanAbortController?.abort()
  if (shouldCancelPrior) {
    browserOcr.cancel()
  }
  const controller = new AbortController()
  rescanAbortController = controller
  const requestScanId = scan.scan_id

  isRescanningDewarped.value = true
  dewarpError.value = null
  dewarpNotice.value =
    options?.isAuto === true && options.methodSummary
      ? `${options.methodSummary} Running OCR on flattened image…`
      : 'Re-scanning dewarped image in your browser…'
  statusAnnouncement.value = dewarpNotice.value

  try {
    await executeDewarpRescanWithBlob(blob, pageNumber, requestScanId, seq, controller, options)
  } catch (cause) {
    if (
      isAbortError(cause) ||
      seq !== rescanSeq ||
      controller.signal.aborted ||
      activeScan.value?.scan_id !== requestScanId
    ) {
      return
    }
    const msg =
      cause instanceof Error ? cause.message : 'Failed to re-scan dewarped image.'
    dewarpError.value =
      options?.isAuto === true ? `Image dewarped, but automatic OCR failed: ${msg}` : msg
    dewarpNotice.value = null
    statusAnnouncement.value = dewarpError.value
  } finally {
    if (seq === rescanSeq) {
      rescanAbortController = null
      isRescanningDewarped.value = false
    }
  }
}

function getNormalizedPointerPoint(event: PointerEvent): { x: number; y: number } | null {
  const frame = previewFrameRef.value
  if (frame === null) {
    return null
  }
  const rect = frame.getBoundingClientRect()
  if (rect.width <= 0 || rect.height <= 0) {
    return null
  }
  const x = Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width))
  const y = Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height))
  return { x, y }
}

function handlePreviewPointerDown(event: PointerEvent): void {
  if (!isDrawMode.value || isDewarpMode.value || step.value !== 'edit') {
    return
  }
  if (event.pointerType === 'mouse' && event.button !== 0) {
    return
  }
  const point = getNormalizedPointerPoint(event)
  const frame = previewFrameRef.value
  if (point === null || frame === null) {
    return
  }

  event.preventDefault()
  try {
    frame.setPointerCapture(event.pointerId)
  } catch {
    // Ignore pointer capture errors on synthetic events.
  }

  activePointerId = event.pointerId
  isPointerDragging.value = true
  dragStartPoint.value = point
  dragBox.value = { x: point.x, y: point.y, w: 0, h: 0 }
}

function handlePreviewPointerMove(event: PointerEvent): void {
  if (!isPointerDragging.value || activePointerId !== event.pointerId) {
    return
  }
  const start = dragStartPoint.value
  const current = getNormalizedPointerPoint(event)
  if (start === null || current === null) {
    return
  }

  event.preventDefault()
  dragBox.value = clampNormalizedBbox({
    x: Math.min(start.x, current.x),
    y: Math.min(start.y, current.y),
    w: Math.abs(current.x - start.x),
    h: Math.abs(current.y - start.y),
  })
}

function handlePreviewPointerUp(event: PointerEvent): void {
  if (!isPointerDragging.value || activePointerId !== event.pointerId) {
    return
  }
  const frame = previewFrameRef.value
  if (frame !== null) {
    try {
      if (frame.hasPointerCapture(event.pointerId)) {
        frame.releasePointerCapture(event.pointerId)
      }
    } catch {
      // Ignore release errors.
    }
  }

  const finalBox = dragBox.value
  isPointerDragging.value = false
  activePointerId = null
  dragStartPoint.value = null
  dragBox.value = null

  if (
    finalBox !== null &&
    finalBox.w >= MIN_DRAWN_BOX_RATIO &&
    finalBox.h >= MIN_DRAWN_BOX_RATIO
  ) {
    drawnBox.value = finalBox
    drawnBoxPage.value = activePage.value
    void runRegionOcr(activePage.value, finalBox)
  }
}

function handlePreviewPointerCancel(event: PointerEvent): void {
  if (activePointerId !== event.pointerId) {
    return
  }
  isPointerDragging.value = false
  activePointerId = null
  dragStartPoint.value = null
  dragBox.value = null
}

function handleGlobalKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Escape' || step.value !== 'edit') {
    return
  }
  if (activeCornerIndex !== null) {
    event.preventDefault()
    stopCornerPointerTracking()
    statusAnnouncement.value = 'Cancelled corner adjustment.'
    return
  }
  if (isDewarpMode.value) {
    event.preventDefault()
    closeDewarpMode(true)
    return
  }
  if (isPointerDragging.value) {
    event.preventDefault()
    clearDrawDragState()
    statusAnnouncement.value = 'Cancelled selection box.'
    return
  }
  if (isDrawMode.value) {
    event.preventDefault()
    isDrawMode.value = false
    statusAnnouncement.value = 'Exited Draw box to OCR mode.'
  }
}

function cropPreviewRegionToFile(
  previewUrl: string,
  bbox: BoundingBox,
  pageNumber: number,
  signal: AbortSignal,
): Promise<File> {
  return new Promise<File>((resolve, reject) => {
    if (signal.aborted) {
      reject(new DOMException('Region crop aborted.', 'AbortError'))
      return
    }

    const img = new Image()
    img.crossOrigin = 'anonymous'
    let settled = false

    const cleanup = (): void => {
      signal.removeEventListener('abort', onAbort)
      img.onload = null
      img.onerror = null
    }

    const onAbort = (): void => {
      if (settled) return
      settled = true
      cleanup()
      img.src = ''
      reject(new DOMException('Region crop aborted.', 'AbortError'))
    }

    img.onload = () => {
      if (settled) return
      if (signal.aborted) {
        onAbort()
        return
      }
      settled = true
      cleanup()

      const naturalWidth = img.naturalWidth
      const naturalHeight = img.naturalHeight
      if (naturalWidth <= 0 || naturalHeight <= 0) {
        reject(new Error('Preview image dimensions are invalid for cropping.'))
        return
      }

      const clamped = clampNormalizedBbox(bbox)
      const sx = Math.min(naturalWidth - 1, Math.max(0, Math.round(clamped.x * naturalWidth)))
      const sy = Math.min(naturalHeight - 1, Math.max(0, Math.round(clamped.y * naturalHeight)))
      const sw = Math.max(1, Math.min(naturalWidth - sx, Math.round(clamped.w * naturalWidth)))
      const sh = Math.max(1, Math.min(naturalHeight - sy, Math.round(clamped.h * naturalHeight)))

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
          reject(new Error('Could not initialize canvas for region crop.'))
          return
        }

        ctx.fillStyle = '#ffffff'
        ctx.fillRect(0, 0, targetWidth, targetHeight)
        ctx.imageSmoothingEnabled = true
        ctx.imageSmoothingQuality = 'high'
        ctx.drawImage(img, sx, sy, sw, sh, 0, 0, targetWidth, targetHeight)

        canvas.toBlob((blob) => {
          releaseCanvas()
          if (signal.aborted) {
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
        reject(cause instanceof Error ? cause : new Error('Failed to crop region.'))
      }
    }

    img.onerror = () => {
      if (settled) return
      settled = true
      cleanup()
      reject(new Error('Could not load document preview image for region OCR.'))
    }

    signal.addEventListener('abort', onAbort, { once: true })
    img.src = previewUrl
  })
}

async function runBrowserWasmRegionOcr(
  previewUrl: string,
  pageNumber: number,
  bbox: BoundingBox,
  seq: number,
  signal: AbortSignal,
  note: string | null,
): Promise<void> {
  const startedAt = performance.now()
  const croppedFile = await cropPreviewRegionToFile(previewUrl, bbox, pageNumber, signal)
  if (seq !== reocrSeq || signal.aborted) {
    return
  }

  const result = await regionBrowserOcr.scanWithBrowserWasm(croppedFile, {
    profile: 'balanced',
    syncToServer: false,
    zeroServerImage: true,
  })
  if (seq !== reocrSeq || signal.aborted) {
    return
  }

  if (result === null) {
    if (regionBrowserOcr.status.value === 'cancelled') {
      return
    }
    throw new Error(regionBrowserOcr.error.value ?? 'In-browser region OCR failed.')
  }

  const durationMs = Math.max(0, Math.round(performance.now() - startedAt))
  reocrResult.value = {
    page: pageNumber,
    bbox,
    text: result.text,
    confidence: result.average_confidence,
    durationMs,
    driver: 'browser_wasm',
    note,
  }
  const snippet = result.text.trim()
  statusAnnouncement.value =
    snippet.length > 0
      ? `Extracted region text: "${snippet.slice(0, 80)}".`
      : 'No text detected inside the selected box.'
}

async function runRegionOcr(pageNumber: number, bbox: BoundingBox): Promise<void> {
  const scan = activeScan.value
  if (scan === null) {
    return
  }

  reocrSeq += 1
  const seq = reocrSeq
  reocrAbortController?.abort()
  regionBrowserOcr.cancel()
  clearCopyTimer()
  copyState.value = 'idle'

  const controller = new AbortController()
  reocrAbortController = controller
  isReocringRegion.value = true
  reocrResult.value = null
  reocrError.value = null

  const serverPreview = scan.preview_urls[String(pageNumber)]
  const hasServerPreview = typeof serverPreview === 'string' && serverPreview.length > 0
  const dewarpedUrl = activeDewarpedUrl.value
  const isPageDewarped = activePageIsDewarped.value && dewarpedUrl !== null
  const previewUrl = isPageDewarped ? dewarpedUrl : activePreviewUrl.value
  const isFixtureSample = activeSourceKind.value === 'sample' && activeSampleId.value !== null

  try {
    if (!activePageIsDewarped.value && isFixtureSample && hasServerPreview) {
      statusAnnouncement.value = 'Reading selected box...'
      const { data } = await ocrFetchJson<ReocrApiResponse>(
        joinOcrUrl(DEFAULT_OCR_PREFIX, `/scans/${encodeURIComponent(scan.scan_id)}/reocr-region`),
        {
          method: 'POST',
          signal: controller.signal,
          body: JSON.stringify({
            page: pageNumber,
            bbox,
            driver: 'fixture',
            fixture_key: activeSampleId.value ?? undefined,
          }),
        },
      )

      if (seq !== reocrSeq || controller.signal.aborted) {
        return
      }

      const conf =
        typeof data.confidence === 'number'
          ? data.confidence
          : typeof data.average_confidence === 'number'
            ? data.average_confidence
            : null
      reocrResult.value = {
        page: data.page,
        bbox,
        text: data.text,
        confidence: conf,
        durationMs: typeof data.duration_ms === 'number' ? Math.round(data.duration_ms) : null,
        driver: data.driver ?? 'fixture',
        note: null,
      }
      const snippet = data.text.trim()
      statusAnnouncement.value =
        snippet.length > 0
          ? `Extracted region text: "${snippet.slice(0, 80)}".`
          : 'No text detected inside the selected box.'
      return
    }

    if (previewUrl === null) {
      throw new Error(`No preview image available for page ${pageNumber}.`)
    }
    statusAnnouncement.value = isPageDewarped
      ? 'Reading selected box from dewarped image...'
      : 'Reading selected box in your browser...'
    await runBrowserWasmRegionOcr(
      previewUrl,
      pageNumber,
      bbox,
      seq,
      controller.signal,
      isPageDewarped ? 'Read from dewarped image' : null,
    )
  } catch (cause) {
    if (isAbortError(cause) || seq !== reocrSeq) {
      return
    }

    const canFallback =
      !activePageIsDewarped.value &&
      cause instanceof OcrApiError &&
      (cause.status === 503 || cause.status === 404 || cause.code === 'reocr_unavailable' || cause.code === 'preview_not_found') &&
      previewUrl !== null

    if (canFallback) {
      try {
        await runBrowserWasmRegionOcr(
          previewUrl,
          pageNumber,
          bbox,
          seq,
          controller.signal,
          'Read in-browser',
        )
        return
      } catch (fallbackCause) {
        if (isAbortError(fallbackCause) || seq !== reocrSeq) {
          return
        }
        reocrError.value =
          fallbackCause instanceof Error
            ? fallbackCause.message
            : 'In-browser region OCR failed.'
        statusAnnouncement.value = reocrError.value
        return
      }
    }

    reocrError.value = cause instanceof Error ? cause.message : 'Could not read selected region.'
    statusAnnouncement.value = reocrError.value
  } finally {
    if (seq === reocrSeq) {
      reocrAbortController = null
      isReocringRegion.value = false
    }
  }
}

function putPickedTextInActiveField(): void {
  const target = activeFieldTarget.value
  const picked = reocrResult.value
  if (target === null || picked === null) {
    return
  }
  const value = picked.text.trim()
  if (value.length === 0) {
    return
  }

  const nextBboxes = { ...fieldBboxes.value }
  nextBboxes[target.key] = {
    page: picked.page,
    bbox: clampNormalizedBbox(picked.bbox),
    label: target.label,
  }
  fieldBboxes.value = nextBboxes

  if (target.kind === 'header') {
    if (target.key === 'vendorName') vendorName.value = value
    else if (target.key === 'invoiceNumber') invoiceNumber.value = value
    else if (target.key === 'issuedAt') issuedAt.value = normalizeDateToken(value)
    else if (target.key === 'dueAt') dueAt.value = normalizeDateToken(value)
    else if (target.key === 'currency') currency.value = value.toUpperCase().slice(0, 6)
    else if (target.key === 'taxAmount') taxAmount.value = normalizeMoneyString(value) || value
    else if (target.key === 'totalAmount') totalAmount.value = normalizeMoneyString(value) || value
  } else if (target.kind === 'line' && target.lineId !== undefined && target.column !== undefined) {
    const row = lineItems.value.find((item) => item.id === target.lineId)
    if (row !== undefined) {
      row.bbox = clampNormalizedBbox(picked.bbox)
      row.page = picked.page
      if (target.column === 'description') {
        row.description = value
      } else if (target.column === 'qty') {
        row.qty = value
        syncLineItemAmount(row)
      } else if (target.column === 'unitPrice') {
        row.unitPrice = normalizeMoneyString(value) || value
        syncLineItemAmount(row)
      } else if (target.column === 'amount') {
        row.amount = normalizeMoneyString(value) || value
      }
    }
  }

  statusAnnouncement.value = `Placed "${value.slice(0, 60)}" into ${target.label}.`
}

async function copyPickedText(): Promise<void> {
  const snippet = reocrResult.value?.text.trim() ?? ''
  if (snippet.length === 0) {
    return
  }
  clearCopyTimer()
  const activeSeq = reocrSeq

  try {
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(snippet)
      if (activeSeq !== reocrSeq) return
      copyState.value = 'copied'
      statusAnnouncement.value = 'Copied extracted text to clipboard.'
    } else {
      throw new Error('Clipboard API unavailable.')
    }
  } catch {
    if (activeSeq !== reocrSeq) return
    copyState.value = 'failed'
    statusAnnouncement.value = 'Clipboard unavailable. Copy the text manually.'
  }

  copyResetTimer = setTimeout(() => {
    copyState.value = 'idle'
    copyResetTimer = null
  }, 2500)
}

function clearPickedRegion(): void {
  resetRegionOcrState()
  statusAnnouncement.value = 'Cleared selected region box.'
}

function slugifyTemplateName(name: string): string {
  const base = name
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 96)
  return base.length > 0 && /^[a-z0-9]/.test(base) ? base : 'simple-template'
}

function buildTemplateZones(): OcrTemplateZone[] {
  const zones: OcrTemplateZone[] = []

  const vendorBox = fieldBboxes.value['vendorName']
  if (vendorBox !== undefined) {
    zones.push({
      id: 'z_anchor_vendor',
      type: 'anchor',
      label: 'Vendor Header',
      page_target: vendorBox.page,
      bbox: clampNormalizedBbox(vendorBox.bbox),
      text: vendorName.value.trim().slice(0, 120) || 'Vendor',
      weight: 1.5,
      required: false,
      fuzzy_tolerance: 0.75,
    })
  }

  const fieldDefs: ReadonlyArray<{
    stateKey: string
    id: string
    key: string
    label: string
    path: string
  }> = [
    { stateKey: 'invoiceNumber', id: 'z_field_invoice_number', key: 'invoice_number', label: 'Reference #', path: 'invoice_number' },
    { stateKey: 'issuedAt', id: 'z_field_issued_at', key: 'issued_at', label: 'Issued Date', path: 'issued_at' },
    { stateKey: 'dueAt', id: 'z_field_due_at', key: 'due_at', label: 'Due Date', path: 'due_at' },
    { stateKey: 'subtotal', id: 'z_field_subtotal', key: 'subtotal', label: 'Subtotal', path: 'subtotal' },
    { stateKey: 'taxAmount', id: 'z_field_tax_amount', key: 'tax_amount', label: 'Tax Amount', path: 'tax_amount' },
    { stateKey: 'totalAmount', id: 'z_field_total_amount', key: 'total_amount', label: 'Total Amount', path: 'total_amount' },
  ]

  for (const def of fieldDefs) {
    const entry = fieldBboxes.value[def.stateKey]
    if (entry === undefined) continue
    zones.push({
      id: def.id,
      type: 'field',
      key: def.key,
      label: def.label,
      page_target: entry.page,
      strategy: 'zone',
      bbox: clampNormalizedBbox(entry.bbox),
      target_field_path: def.path,
      transforms: [{ type: 'trim' }],
    })
  }

  const itemBoxes: BoundingBox[] = []
  let itemsPage = 1
  for (const item of lineItems.value) {
    const entry = fieldBboxes.value[`item:${item.id}`]
    if (entry !== undefined) {
      if (itemBoxes.length === 0) {
        itemsPage = entry.page
      }
      if (entry.page === itemsPage) {
        itemBoxes.push(entry.bbox)
      }
    }
  }
  const itemsUnion = unionBboxes(itemBoxes)
  if (itemsUnion !== null) {
    zones.push({
      id: 'z_group_items',
      type: 'repeating_group',
      key: 'items',
      label: 'Line Items',
      page_target: itemsPage,
      strategy: 'table',
      bbox: itemsUnion,
      target_field_path: 'items',
      skip_header_rows: 0,
    })
  }

  return zones
}

function buildTemplatePayload(slug: string): Record<string, unknown> {
  const nat = naturalImageSize.value
  const pageRes = currentPageResult.value
  const width = nat?.width ?? pageRes?.width_px ?? 1240
  const height = nat?.height ?? pageRes?.height_px ?? 1754
  const aspectRatio = Number(Math.min(10, Math.max(0.1, width / Math.max(1, height))).toFixed(4))

  return {
    slug,
    name: templateName.value.trim().slice(0, 191),
    description: `Mapped via Simple flow from ${activeFilename.value || 'uploaded document'}.`,
    target_key: 'invoice',
    ocr_profile: 'balanced',
    mode: 'standard',
    schema_version: 1,
    definition: {
      page_aspect_ratio: aspectRatio,
      expected_page_count: Math.min(1000, Math.max(1, pageCount.value)),
      zones: buildTemplateZones(),
    },
  }
}

async function saveTemplate(): Promise<void> {
  const cleanName = templateName.value.trim()
  if (cleanName.length === 0) {
    saveError.value = 'Enter a template name before saving.'
    return
  }

  saveSeq += 1
  const seq = saveSeq
  saveAbortController?.abort()
  const controller = new AbortController()
  saveAbortController = controller

  isSavingTemplate.value = true
  saveError.value = null
  statusAnnouncement.value = `Saving template "${cleanName}"...`

  const existingId = savedTemplate.value?.id ?? null
  const baseSlug = slugifyTemplateName(cleanName)
  const uniqueSuffix = Date.now().toString(36).slice(-6)

  try {
    let responseData: OcrTemplateData

    if (existingId !== null) {
      const { data } = await ocrFetchJson<OcrTemplateData>(
        joinOcrUrl(DEFAULT_OCR_PREFIX, `/templates/${encodeURIComponent(existingId)}`),
        {
          method: 'PUT',
          signal: controller.signal,
          body: JSON.stringify(buildTemplatePayload(savedTemplate.value?.slug ?? baseSlug)),
        },
      )
      responseData = data
    } else {
      try {
        const { data } = await ocrFetchJson<OcrTemplateData>(
          joinOcrUrl(DEFAULT_OCR_PREFIX, '/templates'),
          {
            method: 'POST',
            signal: controller.signal,
            body: JSON.stringify(buildTemplatePayload(`${baseSlug}-${uniqueSuffix}`)),
          },
        )
        responseData = data
      } catch (firstCause) {
        if (isAbortError(firstCause) || !(firstCause instanceof OcrApiError)) {
          throw firstCause
        }
        const isSlugConflict =
          firstCause.status === 422 &&
          (firstCause.message.toLowerCase().includes('slug') ||
            firstCause.payload?.errors?.['slug'] !== undefined)
        if (!isSlugConflict) {
          throw firstCause
        }
        const retrySuffix = `${uniqueSuffix}${Math.floor(Math.random() * 90 + 10)}`
        const { data } = await ocrFetchJson<OcrTemplateData>(
          joinOcrUrl(DEFAULT_OCR_PREFIX, '/templates'),
          {
            method: 'POST',
            signal: controller.signal,
            body: JSON.stringify(buildTemplatePayload(`${baseSlug}-${retrySuffix}`)),
          },
        )
        responseData = data
      }
    }

    if (seq !== saveSeq || controller.signal.aborted) {
      return
    }

    savedTemplate.value = responseData
    isDrawMode.value = false
    isDewarpMode.value = false
    isPerspectiveMode.value = false
    stopCornerPointerTracking()
    step.value = 'preview'
    statusAnnouncement.value = `Saved template "${responseData.name}". Showing read-only preview.`
  } catch (cause) {
    if (isAbortError(cause) || seq !== saveSeq) {
      return
    }
    const message =
      cause instanceof Error ? cause.message : 'Could not save template. Please try again.'
    saveError.value = message
    statusAnnouncement.value = `Error saving template: ${message}`
  } finally {
    if (seq === saveSeq) {
      saveAbortController = null
      isSavingTemplate.value = false
    }
  }
}

onMounted(() => {
  window.addEventListener('keydown', handleGlobalKeydown)
  void loadAndScanSample(invoiceSample.value, true)
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleGlobalKeydown)
  abortAllOperations()
  revokeAllLocalPreviews()
})
</script>

<template>
  <Head title="Simple flow" />

  <div class="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6 lg:px-8">
    <!-- Persistent polite status region for screen readers -->
    <p role="status" aria-live="polite" class="sr-only">
      {{ statusAnnouncement }}
    </p>

    <!-- Hidden file input used by Upload / Upload to replace (excluded in read-only Step 3) -->
    <input
      v-if="step !== 'preview'"
      :id="fileInputId"
      ref="fileInput"
      type="file"
      accept="image/*,application/pdf"
      class="sr-only"
      @change="handleFileInputChange"
    />

    <!-- Header & 3-Step Stepper -->
    <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
      <div class="flex flex-col gap-1">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
          Simple flow
        </h1>
        <p class="max-w-2xl text-sm text-slate-600 dark:text-slate-300">
          Upload an invoice or receipt, adjust the mapped fields, save a reusable template, and preview the result.
        </p>
      </div>

      <nav aria-label="Workflow steps" class="shrink-0">
        <ol class="flex flex-wrap items-center gap-1.5 rounded-xl border border-(--demo-border) bg-(--demo-surface) p-1.5">
          <li>
            <button
              type="button"
              :aria-current="step === 'upload' ? 'step' : undefined"
              class="ocr-focus-ring inline-flex min-h-[34px] items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium transition-colors"
              :class="
                step === 'upload'
                  ? 'bg-teal-700 text-white dark:bg-teal-400 dark:text-slate-950'
                  : 'text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800'
              "
              @click="goToStep('upload')"
            >
              <span class="tabular-nums font-semibold">1.</span>
              <span>Upload</span>
            </button>
          </li>

          <li aria-hidden="true" class="text-slate-400 dark:text-slate-500">
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="m9 18 6-6-6-6" />
            </svg>
          </li>

          <li>
            <button
              type="button"
              :disabled="activeScan === null"
              :aria-current="step === 'edit' ? 'step' : undefined"
              class="ocr-focus-ring inline-flex min-h-[34px] items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-45"
              :class="
                step === 'edit'
                  ? 'bg-teal-700 text-white dark:bg-teal-400 dark:text-slate-950'
                  : 'text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800'
              "
              @click="goToStep('edit')"
            >
              <span class="tabular-nums font-semibold">2.</span>
              <span>Review &amp; map</span>
            </button>
          </li>

          <li aria-hidden="true" class="text-slate-400 dark:text-slate-500">
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="m9 18 6-6-6-6" />
            </svg>
          </li>

          <li>
            <button
              type="button"
              :disabled="activeScan === null"
              :aria-current="step === 'preview' ? 'step' : undefined"
              class="ocr-focus-ring inline-flex min-h-[34px] items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-45"
              :class="
                step === 'preview'
                  ? 'bg-teal-700 text-white dark:bg-teal-400 dark:text-slate-950'
                  : 'text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800'
              "
              @click="goToStep('preview')"
            >
              <span class="tabular-nums font-semibold">3.</span>
              <span>Preview</span>
            </button>
          </li>
        </ol>
      </nav>
    </header>

    <!-- Global Scan Error Banner -->
    <div
      v-if="scanError !== null"
      role="alert"
      class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900 dark:border-red-500/50 dark:bg-red-950/50 dark:text-red-100"
    >
      <p class="min-w-0 flex-1">{{ scanError }}</p>
      <div class="flex shrink-0 items-center gap-2">
        <button
          v-if="lastFailedSampleId !== null"
          type="button"
          class="ocr-focus-ring inline-flex min-h-[32px] items-center rounded-lg border border-red-400 bg-white px-3 py-1 text-xs font-medium text-red-900 hover:bg-red-100 dark:border-red-400/60 dark:bg-red-950 dark:text-red-100 dark:hover:bg-red-900"
          @click="handleRetryLastSample"
        >
          Retry sample
        </button>
        <button
          type="button"
          class="ocr-focus-ring inline-flex min-h-[32px] items-center rounded-lg px-2.5 py-1 text-xs font-medium text-red-900 hover:bg-red-100 dark:text-red-100 dark:hover:bg-red-900"
          @click="scanError = null"
        >
          Dismiss
        </button>
      </div>
    </div>

    <!-- Step 1: Upload -->
    <section
      v-if="step === 'upload'"
      aria-labelledby="simple-upload-heading"
      class="mx-auto flex w-full max-w-4xl flex-col gap-5 py-2"
    >
      <div class="demo-workspace-surface flex flex-col gap-5 p-6 sm:p-8">
        <div class="flex flex-col gap-1 text-center">
          <h2
            id="simple-upload-heading"
            class="text-lg font-semibold text-slate-900 dark:text-slate-50"
          >
            Choose a document
          </h2>
          <p class="text-sm text-slate-600 dark:text-slate-300">
            Scanning starts right away. Uploaded files run in your browser with no server image upload.
          </p>
        </div>

        <div
          class="flex flex-col items-center justify-center gap-4 rounded-xl border-2 border-dashed px-6 py-10 text-center transition-colors"
          :class="
            isDraggingFile
              ? 'border-teal-600 bg-teal-50 dark:border-teal-400 dark:bg-teal-950/40'
              : 'border-(--demo-border-strong) bg-(--demo-surface-inset)'
          "
          @dragenter.prevent="handleDragEnter"
          @dragover="handleDragOver"
          @dragleave="handleDragLeave"
          @drop="handleDrop"
        >
          <span
            class="flex h-12 w-12 items-center justify-center rounded-full bg-teal-50 text-teal-800 dark:bg-teal-950/80 dark:text-teal-300"
            aria-hidden="true"
          >
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
              <polyline points="17 8 12 3 7 8" />
              <line x1="12" x2="12" y1="3" y2="15" />
            </svg>
          </span>

          <div class="flex flex-col gap-1">
            <p class="text-sm font-medium text-slate-900 dark:text-slate-100">
              Drop an invoice or receipt here
            </p>
            <p class="text-xs text-slate-600 dark:text-slate-400">
              Supports PDF, PNG, JPG, and WebP
            </p>
          </div>

          <button
            type="button"
            :disabled="isBusy"
            class="ocr-focus-ring inline-flex min-h-[38px] items-center gap-2 rounded-lg bg-teal-700 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-teal-400 dark:text-slate-950 dark:hover:bg-teal-300"
            @click="openFilePicker"
          >
            <span>{{ isScanning ? 'Scanning...' : 'Browse files' }}</span>
          </button>
        </div>

        <div class="flex flex-col gap-3 border-t border-(--demo-border) pt-5">
          <p class="text-center text-xs font-medium text-slate-600 dark:text-slate-400">
            Or try a sample document
          </p>
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <button
              type="button"
              :disabled="isBusy"
              class="ocr-focus-ring flex min-h-[44px] flex-col items-start gap-0.5 rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-4 py-2.5 text-left transition-colors hover:border-teal-700 hover:bg-teal-50/60 disabled:cursor-not-allowed disabled:opacity-60 dark:hover:border-teal-400 dark:hover:bg-teal-950/40"
              @click="loadAndScanSample(invoiceSample)"
            >
              <span class="text-sm font-medium text-slate-900 dark:text-slate-100">
                Try sample invoice (PDF)
              </span>
              <span class="text-xs text-slate-600 dark:text-slate-400">
                Acme Supplies Ltd · 3 line items
              </span>
            </button>

            <button
              type="button"
              :disabled="isBusy"
              class="ocr-focus-ring flex min-h-[44px] flex-col items-start gap-0.5 rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-4 py-2.5 text-left transition-colors hover:border-teal-700 hover:bg-teal-50/60 disabled:cursor-not-allowed disabled:opacity-60 dark:hover:border-teal-400 dark:hover:bg-teal-950/40"
              @click="loadAndScanSample(receiptSample)"
            >
              <span class="text-sm font-medium text-slate-900 dark:text-slate-100">
                Try sample receipt (PNG)
              </span>
              <span class="text-xs text-slate-600 dark:text-slate-400">
                Harbor Market · 5 line items
              </span>
            </button>

            <button
              type="button"
              :disabled="isBusy"
              class="ocr-focus-ring flex min-h-[44px] flex-col items-start gap-0.5 rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-4 py-2.5 text-left transition-colors hover:border-teal-700 hover:bg-teal-50/60 disabled:cursor-not-allowed disabled:opacity-60 dark:hover:border-teal-400 dark:hover:bg-teal-950/40"
              @click="loadAndScanSample(bookSample)"
            >
              <span class="text-sm font-medium text-slate-900 dark:text-slate-100">
                Try warped book page (JPG)
              </span>
              <span class="text-xs text-slate-600 dark:text-slate-400">
                MIT curved book photo · Dewarp demo
              </span>
            </button>

            <button
              type="button"
              :disabled="isBusy"
              class="ocr-focus-ring flex min-h-[44px] flex-col items-start gap-0.5 rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-4 py-2.5 text-left transition-colors hover:border-teal-700 hover:bg-teal-50/60 disabled:cursor-not-allowed disabled:opacity-60 dark:hover:border-teal-400 dark:hover:bg-teal-950/40"
              @click="loadAndScanSample(severeBookSample)"
            >
              <span class="text-sm font-medium text-slate-900 dark:text-slate-100">
                Try severe S-curve book (JPG)
              </span>
              <span class="text-xs text-slate-600 dark:text-slate-400">
                MIT spine-hook photo · Heavy dewarp
              </span>
            </button>

            <button
              type="button"
              :disabled="isBusy"
              class="ocr-focus-ring flex min-h-[44px] flex-col items-start gap-0.5 rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-4 py-2.5 text-left transition-colors hover:border-teal-700 hover:bg-teal-50/60 disabled:cursor-not-allowed disabled:opacity-60 dark:hover:border-teal-400 dark:hover:bg-teal-950/40"
              @click="loadAndScanSample(extremeReceiptSample)"
            >
              <span class="text-sm font-medium text-slate-900 dark:text-slate-100">
                Try extreme warped receipt (JPG)
              </span>
              <span class="text-xs text-slate-600 dark:text-slate-400">
                Steep skew + wave + shadow · Dewarp
              </span>
            </button>
          </div>
        </div>

        <div
          v-if="isScanning"
          class="flex items-center justify-center gap-2.5 rounded-lg bg-(--demo-surface-inset) px-4 py-3 text-sm text-slate-700 dark:text-slate-200"
        >
          <span
            class="h-4 w-4 shrink-0 animate-spin rounded-full border-2 border-teal-700 border-t-transparent dark:border-teal-400"
            aria-hidden="true"
          />
          <span>{{ scanningMessage }}</span>
        </div>
      </div>

      <div v-if="activeScan !== null && !isBusy" class="text-center">
        <button
          type="button"
          class="ocr-focus-ring inline-flex min-h-[34px] items-center rounded-lg px-3 py-1.5 text-xs font-medium text-teal-800 hover:underline dark:text-teal-300"
          @click="goToStep('edit')"
        >
          Return to {{ activeFilename }}
        </button>
      </div>
    </section>

    <!-- Step 2: Review & Map (also displays calm loading shell on initial mount) -->
    <section
      v-else-if="step === 'edit'"
      aria-label="Review and map document"
      class="flex flex-col gap-5"
    >
      <!-- Top Action Bar -->
      <div class="demo-workspace-surface flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5">
        <div class="flex min-w-0 flex-wrap items-center gap-2.5">
          <span class="truncate text-sm font-semibold text-slate-900 dark:text-slate-100">
            {{ activeFilename || 'Example invoice' }}
          </span>
          <span class="rounded-md bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300 border border-(--demo-border)">
            {{ sourceBadgeLabel }}
          </span>
          <span
            v-if="confidencePercent !== null"
            class="rounded-md bg-teal-50 px-2 py-0.5 text-xs font-medium tabular-nums text-teal-900 border border-teal-200 dark:bg-teal-950/60 dark:text-teal-200 dark:border-teal-700/60"
          >
            {{ confidencePercent }}% confidence
          </span>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button
            v-if="activeSampleId !== DEFAULT_INVOICE_SAMPLE.id"
            type="button"
            :disabled="isBusy"
            class="ocr-focus-ring inline-flex min-h-[34px] items-center rounded-lg border border-(--demo-border-strong) bg-(--demo-surface) px-2.5 py-1.5 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-200 dark:hover:bg-slate-800"
            @click="loadAndScanSample(invoiceSample)"
          >
            Try invoice
          </button>
          <button
            v-if="activeSampleId !== DEFAULT_RECEIPT_SAMPLE.id"
            type="button"
            :disabled="isBusy"
            class="ocr-focus-ring inline-flex min-h-[34px] items-center rounded-lg border border-(--demo-border-strong) bg-(--demo-surface) px-2.5 py-1.5 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-200 dark:hover:bg-slate-800"
            @click="loadAndScanSample(receiptSample)"
          >
            Try receipt
          </button>
          <button
            v-if="activeSampleId !== DEFAULT_BOOK_SAMPLE.id"
            type="button"
            :disabled="isBusy"
            class="ocr-focus-ring inline-flex min-h-[34px] items-center rounded-lg border border-(--demo-border-strong) bg-(--demo-surface) px-2.5 py-1.5 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-200 dark:hover:bg-slate-800"
            @click="loadAndScanSample(bookSample)"
          >
            Try warped book
          </button>
          <button
            v-if="activeSampleId !== DEFAULT_SEVERE_BOOK_SAMPLE.id"
            type="button"
            :disabled="isBusy"
            class="ocr-focus-ring inline-flex min-h-[34px] items-center rounded-lg border border-(--demo-border-strong) bg-(--demo-surface) px-2.5 py-1.5 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-200 dark:hover:bg-slate-800"
            @click="loadAndScanSample(severeBookSample)"
          >
            Try S-curve book
          </button>
          <button
            v-if="activeSampleId !== DEFAULT_EXTREME_RECEIPT_SAMPLE.id"
            type="button"
            :disabled="isBusy"
            class="ocr-focus-ring inline-flex min-h-[34px] items-center rounded-lg border border-(--demo-border-strong) bg-(--demo-surface) px-2.5 py-1.5 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-200 dark:hover:bg-slate-800"
            @click="loadAndScanSample(extremeReceiptSample)"
          >
            Try extreme warp
          </button>

          <button
            type="button"
            :disabled="isBusy"
            class="ocr-focus-ring inline-flex min-h-[34px] items-center gap-1.5 rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3.5 py-1.5 text-xs font-medium text-slate-800 transition-colors hover:border-teal-700 hover:bg-teal-50/70 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-100 dark:hover:border-teal-400 dark:hover:bg-teal-950/50"
            @click="openFilePicker"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
              <polyline points="17 8 12 3 7 8" />
              <line x1="12" x2="12" y1="3" y2="15" />
            </svg>
            <span>Upload to replace</span>
          </button>
        </div>
      </div>

      <!-- Loading State -->
      <div
        v-if="isBusy"
        class="demo-workspace-surface flex flex-col items-center justify-center gap-3 px-6 py-20 text-center"
      >
        <span
          class="h-7 w-7 animate-spin rounded-full border-2 border-teal-700 border-t-transparent dark:border-teal-400"
          aria-hidden="true"
        />
        <p class="text-sm font-medium text-slate-800 dark:text-slate-100">
          {{ scanningMessage }}
        </p>
        <p class="text-xs text-slate-600 dark:text-slate-400">
          Extracting fields, line items, and page preview...
        </p>
      </div>

      <!-- Empty Recovery State (if initial load failed) -->
      <div
        v-else-if="activeScan === null"
        class="demo-workspace-surface flex flex-col items-center justify-center gap-4 px-6 py-16 text-center"
      >
        <p class="text-sm text-slate-700 dark:text-slate-200">
          No document is loaded yet. Upload your own file or retry the example invoice.
        </p>
        <div class="flex flex-wrap justify-center gap-2.5">
          <button
            type="button"
            class="ocr-focus-ring inline-flex min-h-[38px] items-center rounded-lg bg-teal-700 px-4 py-2 text-sm font-medium text-white hover:bg-teal-800 dark:bg-teal-400 dark:text-slate-950 dark:hover:bg-teal-300"
            @click="openFilePicker"
          >
            Upload a file
          </button>
          <button
            type="button"
            class="ocr-focus-ring inline-flex min-h-[38px] items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-4 py-2 text-sm font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
            @click="loadAndScanSample(invoiceSample)"
          >
            Load example invoice
          </button>
        </div>
      </div>

      <!-- Active 2-Column Workspace -->
      <template v-else>
        <!-- Book Page Dewarp Helper Note -->
        <div
          v-if="isBookSampleActive"
          role="note"
          class="rounded-xl border border-teal-300 bg-teal-50/90 px-4 py-3 text-xs font-medium text-teal-950 dark:border-teal-600/60 dark:bg-teal-950/50 dark:text-teal-100"
        >
          Book page sample loaded — click <strong>Dewarp</strong> next to Document preview to flatten curved lines, then compare Before / After.
        </div>

        <!-- Extreme Warped Receipt Dewarp Helper Note -->
        <div
          v-else-if="isExtremeReceiptSampleActive"
          role="note"
          class="rounded-xl border border-teal-300 bg-teal-50/90 px-4 py-3 text-xs font-medium text-teal-950 dark:border-teal-600/60 dark:bg-teal-950/50 dark:text-teal-100"
        >
          Extreme perspective + wave sample loaded — click <strong>Dewarp</strong> → <strong>Auto-flatten</strong> to remove the desk, skew, and wave curl automatically.
        </div>

        <div class="grid grid-cols-1 items-start gap-6 xl:grid-cols-12">
        <!-- Left: Document Preview -->
        <div class="demo-workspace-surface flex flex-col gap-3 p-4 xl:sticky xl:top-24 xl:col-span-5">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
              <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                Document preview
              </h2>
              <span
                v-if="activePageIsDewarped"
                class="rounded-full border border-teal-300 bg-teal-50 px-2 py-0.5 text-[11px] font-semibold text-teal-900 dark:border-teal-500/60 dark:bg-teal-950/60 dark:text-teal-200"
              >
                Dewarped
              </span>
            </div>

            <div class="flex flex-wrap items-center gap-1.5">
              <button
                type="button"
                :aria-pressed="isDrawMode"
                class="ocr-focus-ring inline-flex min-h-[32px] items-center gap-1.5 rounded-lg border px-2.5 py-1 text-xs font-medium transition-colors"
                :class="
                  isDrawMode
                    ? 'border-teal-700 bg-teal-700 text-white dark:border-teal-400 dark:bg-teal-400 dark:text-slate-950'
                    : 'border-(--demo-control-border) bg-(--demo-surface) text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800'
                "
                @click="toggleDrawMode"
              >
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="M5 3H3v2" />
                  <path d="M19 3h2v2" />
                  <path d="M21 19v2h-2" />
                  <path d="M5 21H3v-2" />
                  <path d="M9 3h1" />
                  <path d="M14 3h1" />
                  <path d="M9 21h1" />
                  <path d="M14 21h1" />
                  <path d="M3 9v1" />
                  <path d="M3 14v1" />
                  <path d="M21 9v1" />
                  <path d="M21 14v1" />
                </svg>
                <span>{{ isDrawMode ? 'Drawing active' : 'Draw box to OCR' }}</span>
              </button>

              <button
                ref="dewarpToggleBtn"
                type="button"
                :aria-pressed="isDewarpMode"
                :disabled="isDewarping || activePreviewUrl === null"
                class="ocr-focus-ring inline-flex min-h-[32px] items-center gap-1.5 rounded-lg border px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                :class="
                  isDewarpMode
                    ? 'border-teal-700 bg-teal-700 text-white dark:border-teal-400 dark:bg-teal-400 dark:text-slate-950'
                    : 'border-(--demo-control-border) bg-(--demo-surface) text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800'
                "
                @click="toggleDewarpMode"
              >
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="M4 7c4-2 12-2 16 0" />
                  <path d="M4 17c4-2 12-2 16 0" />
                  <path d="M4 7v10" />
                  <path d="M20 7v10" />
                </svg>
                <span>Dewarp</span>
              </button>
            </div>
          </div>

          <p class="text-xs text-slate-600 dark:text-slate-400">
            <template v-if="isDewarpMode && isPerspectiveMode">
              Drag corner handles 1–4 or use arrow keys (Shift for 5%), then apply perspective. Press Escape to exit.
            </template>
            <template v-else-if="isDewarpMode">
              Auto-flatten sheet boundaries and curved lines, or adjust 4-corner perspective handles. Press Escape to close.
            </template>
            <template v-else-if="isDrawMode">
              Drag on the document to read text inside a box. Press Escape to exit drawing mode.
            </template>
            <template v-else>
              Focus any field on the right to highlight its source region.
            </template>
          </p>

          <!-- Inline Dewarp Controls Panel -->
          <div
            v-if="isDewarpMode || activePageIsDewarped"
            role="region"
            aria-label="Dewarp controls"
            class="flex flex-col gap-2.5 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-3"
          >
            <div class="flex flex-wrap items-center gap-1.5">
              <button
                type="button"
                :disabled="isDewarping || isRescanningDewarped || basePreviewUrl === null"
                class="ocr-focus-ring inline-flex min-h-[30px] items-center rounded-md bg-teal-700 px-2.5 py-1 text-xs font-semibold text-white transition-colors hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-55 dark:bg-teal-400 dark:text-slate-950 dark:hover:bg-teal-300"
                @click="runDewarp('auto_flatten')"
              >
                {{ isDewarping ? 'Dewarping...' : 'Auto-flatten' }}
              </button>

              <button
                v-if="isDewarpMode"
                type="button"
                :aria-pressed="isPerspectiveMode"
                :disabled="isDewarping || basePreviewUrl === null"
                class="ocr-focus-ring inline-flex min-h-[30px] items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-55"
                :class="
                  isPerspectiveMode
                    ? 'border-teal-700 bg-teal-50 text-teal-950 dark:border-teal-400 dark:bg-teal-950/60 dark:text-teal-100'
                    : 'border-(--demo-control-border) bg-(--demo-surface) text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800'
                "
                @click="togglePerspectiveMode"
              >
                4-corner perspective
              </button>

              <template v-if="isDewarpMode && isPerspectiveMode">
                <button
                  type="button"
                  :disabled="isDewarping"
                  class="ocr-focus-ring inline-flex min-h-[30px] items-center rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-55 dark:text-slate-100 dark:hover:bg-slate-800"
                  @click="resetDewarpCorners"
                >
                  Reset corners
                </button>
                <button
                  type="button"
                  :disabled="isDewarping || basePreviewUrl === null"
                  class="ocr-focus-ring inline-flex min-h-[30px] items-center rounded-md bg-teal-700 px-2.5 py-1 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-55 dark:bg-teal-400 dark:text-slate-950 dark:hover:bg-teal-300"
                  @click="runDewarp('perspective')"
                >
                  Apply perspective
                </button>
              </template>

              <button
                v-if="activePageIsDewarped"
                type="button"
                :disabled="isDewarping"
                class="ocr-focus-ring inline-flex min-h-[30px] items-center rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-55 dark:text-slate-100 dark:hover:bg-slate-800"
                @click="revertDewarp"
              >
                Revert original
              </button>

              <button
                v-if="activePageIsDewarped && activePageHasDewarpedBlob"
                type="button"
                :disabled="isDewarping || isRescanningDewarped"
                class="ocr-focus-ring inline-flex min-h-[30px] items-center rounded-md border border-teal-700 bg-teal-50 px-2.5 py-1 text-xs font-semibold text-teal-950 hover:bg-teal-100 disabled:cursor-not-allowed disabled:opacity-55 dark:border-teal-400 dark:bg-teal-950/60 dark:text-teal-100 dark:hover:bg-teal-900/60"
                @click="rescanDewarped()"
              >
                {{ isRescanningDewarped ? 'Re-scanning...' : 'Re-scan dewarped' }}
              </button>

              <button
                v-if="isDewarpMode"
                type="button"
                class="ocr-focus-ring ml-auto inline-flex min-h-[30px] items-center rounded-md px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-200/70 dark:text-slate-300 dark:hover:bg-slate-800"
                @click="closeDewarpMode(true)"
              >
                Close
              </button>
            </div>

            <div
              v-if="showDewarpCompare"
              class="flex flex-col gap-1 border-t border-(--demo-border) pt-2"
            >
              <div class="flex items-center justify-between gap-2 text-[11px] font-medium text-slate-700 dark:text-slate-300">
                <label :for="dewarpCompareSliderId">Before / After split</label>
                <span class="tabular-nums">
                  {{ comparePercent }}%
                  ({{ comparePercent === 0 ? 'Before' : comparePercent === 100 ? 'After' : 'Split' }})
                </span>
              </div>
              <div class="flex items-center gap-2 text-[10px] font-medium text-slate-600 dark:text-slate-400">
                <span>Before</span>
                <input
                  :id="dewarpCompareSliderId"
                  v-model.number="comparePercent"
                  type="range"
                  min="0"
                  max="100"
                  step="1"
                  class="ocr-focus-ring h-2 flex-1 cursor-pointer accent-teal-700 dark:accent-teal-400"
                />
                <span>After</span>
              </div>
            </div>

            <p :id="dewarpCornerHintId" class="sr-only">
              Use arrow keys to nudge corner by 1%, hold Shift for 5%, or drag with pointer.
            </p>

            <p
              v-if="dewarpError !== null"
              role="alert"
              class="text-xs font-medium text-red-800 dark:text-red-200"
            >
              {{ dewarpError }}
            </p>
            <p
              v-else-if="dewarpNotice !== null"
              role="status"
              class="flex items-center gap-2 text-xs font-medium text-teal-900 dark:text-teal-200"
            >
              <span
                v-if="isRescanningDewarped"
                class="h-3 w-3 shrink-0 animate-spin rounded-full border-2 border-teal-700 border-t-transparent dark:border-teal-400"
                aria-hidden="true"
              />
              <span>{{ dewarpNotice }}</span>
            </p>
          </div>

          <div class="max-h-[72vh] overflow-auto rounded-lg border border-(--demo-border) bg-slate-100 p-2 dark:bg-slate-900">
            <div
              v-if="activePreviewUrl !== null"
              ref="previewFrame"
              class="relative mx-auto w-full select-none overflow-hidden rounded shadow-sm"
              :class="[
                isDrawMode && !isDewarpMode ? 'cursor-crosshair touch-none' : '',
                useNeutralFlatbedCanvas ? 'bg-slate-200/70 dark:bg-slate-800/80' : 'bg-white',
              ]"
              :style="{ aspectRatio: frameAspectRatio }"
              @pointerdown="handlePreviewPointerDown"
              @pointermove="handlePreviewPointerMove"
              @pointerup="handlePreviewPointerUp"
              @pointercancel="handlePreviewPointerCancel"
            >
              <img
                :src="isPerspectiveMode && basePreviewUrl !== null ? basePreviewUrl : showDewarpCompare && basePreviewUrl !== null ? basePreviewUrl : activePreviewUrl"
                :alt="`Page ${activePage} preview of ${activeFilename || 'document'}`"
                draggable="false"
                class="block h-full w-full select-none"
                :style="{ objectFit: useNeutralFlatbedCanvas ? 'contain' : 'fill' }"
                @load="handlePreviewImageLoad"
              />

              <!-- Dewarped Before/After Split Overlay -->
              <template v-if="showDewarpCompare && activeDewarpedUrl !== null">
                <img
                  :src="activeDewarpedUrl"
                  :alt="`Dewarped page ${activePage} of ${activeFilename || 'document'}`"
                  draggable="false"
                  class="pointer-events-none absolute inset-0 block h-full w-full select-none"
                  :style="dewarpAfterClipStyle"
                  aria-hidden="true"
                  @load="handleDewarpedImageLoad"
                />
                <div
                  v-if="comparePercent > 0 && comparePercent < 100"
                  class="pointer-events-none absolute inset-y-0 z-20 w-0.5 bg-teal-600 shadow"
                  :style="{ left: `${comparePercent}%` }"
                  aria-hidden="true"
                />
                <span
                  v-if="comparePercent > 8"
                  class="pointer-events-none absolute left-2 top-2 z-20 rounded bg-teal-900/90 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-white shadow"
                  aria-hidden="true"
                >
                  After
                </span>
                <span
                  v-if="comparePercent < 92"
                  class="pointer-events-none absolute right-2 top-2 z-20 rounded bg-slate-900/85 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-white shadow"
                  aria-hidden="true"
                >
                  Before
                </span>
              </template>

              <!-- Non-interactive highlight overlay -->
              <div
                v-if="!(isDewarpMode && isPerspectiveMode)"
                class="pointer-events-none absolute inset-0"
                aria-hidden="true"
              >
                <div
                  v-for="overlay in displayedFieldOverlays"
                  :key="overlay.key"
                  class="absolute rounded-[2px] border transition-colors"
                  :class="
                    overlay.isActive
                      ? 'z-10 border-2 border-teal-700 bg-teal-500/20 shadow-sm'
                      : 'border-teal-600/35 bg-teal-500/5'
                  "
                  :style="bboxStyle(overlay.bbox)"
                >
                  <span
                    v-if="overlay.isActive"
                    class="absolute -top-5 left-0 whitespace-nowrap rounded bg-teal-800 px-1.5 py-0.5 text-[10px] font-semibold leading-none text-white shadow"
                  >
                    {{ overlay.label }}
                  </span>
                </div>

                <!-- Drawn region box -->
                <div
                  v-if="activeSelectionBox !== null"
                  class="absolute z-20 rounded-[2px] border-2 border-dashed border-amber-600 bg-amber-400/20"
                  :style="bboxStyle(activeSelectionBox)"
                />
              </div>

              <!-- 4-corner perspective dewarp polygon & keyboard/pointer handles -->
              <template v-if="isDewarpMode && isPerspectiveMode">
                <svg
                  class="pointer-events-none absolute inset-0 z-20 h-full w-full"
                  viewBox="0 0 100 100"
                  preserveAspectRatio="none"
                  aria-hidden="true"
                >
                  <polygon
                    :points="dewarpPolygonSvg"
                    fill="rgba(13, 148, 136, 0.14)"
                    stroke="#0f766e"
                    stroke-width="2"
                    vector-effect="non-scaling-stroke"
                  />
                </svg>

                <button
                  v-for="(pt, idx) in dewarpQuad"
                  :key="`simple-dewarp-corner-${idx}`"
                  type="button"
                  :aria-label="`${idx + 1}: ${DEWARP_CORNER_LABELS[idx] ?? 'Corner'}: x ${Math.round(pt.x * 100)}%, y ${Math.round(pt.y * 100)}%`"
                  :aria-describedby="dewarpCornerHintId"
                  :disabled="isDewarping"
                  class="ocr-focus-ring absolute z-30 flex h-7 w-7 -translate-x-1/2 -translate-y-1/2 cursor-grab touch-none items-center justify-center rounded-full border-2 border-white bg-teal-700 text-xs font-bold text-white shadow-md active:cursor-grabbing disabled:cursor-not-allowed disabled:opacity-60 dark:border-slate-900 dark:bg-teal-400 dark:text-slate-950"
                  :style="{ left: `${pt.x * 100}%`, top: `${pt.y * 100}%` }"
                  @pointerdown.stop="onDewarpCornerPointerDown(idx as 0 | 1 | 2 | 3, $event)"
                  @keydown="onDewarpCornerKeydown(idx as 0 | 1 | 2 | 3, $event)"
                >
                  {{ idx + 1 }}
                </button>
              </template>
            </div>

            <div
              v-else
              class="flex min-h-[280px] items-center justify-center p-6 text-center text-sm text-slate-600 dark:text-slate-300"
            >
              Preview image is not available for page {{ activePage }}. You can still review and edit the extracted fields.
            </div>
          </div>

          <!-- Compact Picked Text Bar -->
          <div
            v-if="showPickedTextBar"
            class="flex flex-col gap-2.5 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-3"
          >
            <div v-if="isReocringRegion" class="flex items-center gap-2 text-xs text-slate-700 dark:text-slate-200">
              <span
                class="h-3.5 w-3.5 shrink-0 animate-spin rounded-full border-2 border-teal-700 border-t-transparent dark:border-teal-400"
                aria-hidden="true"
              />
              <span>Reading text inside your box...</span>
            </div>

            <template v-else-if="reocrError !== null">
              <p class="text-xs text-red-800 dark:text-red-200">{{ reocrError }}</p>
              <div class="flex items-center gap-2">
                <button
                  type="button"
                  class="ocr-focus-ring inline-flex min-h-[30px] items-center rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
                  @click="clearPickedRegion"
                >
                  Clear
                </button>
              </div>
            </template>

            <template v-else-if="reocrResult !== null">
              <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-600 dark:text-slate-400">
                <span class="font-medium text-slate-800 dark:text-slate-100">
                  Selected region (page {{ reocrResult.page }})
                </span>
                <span class="tabular-nums">
                  <template v-if="reocrResult.confidence !== null">
                    {{ Math.round((reocrResult.confidence <= 1 ? reocrResult.confidence * 100 : reocrResult.confidence)) }}%
                  </template>
                  <template v-if="reocrResult.note !== null"> · {{ reocrResult.note }}</template>
                </span>
              </div>

              <p class="max-h-24 overflow-auto whitespace-pre-wrap rounded border border-(--demo-border) bg-(--demo-surface) px-2.5 py-2 font-mono text-xs text-slate-900 dark:text-slate-100">
                {{ reocrResult.text.trim() || '(No text found in selection)' }}
              </p>

              <div class="flex flex-wrap items-center gap-2">
                <button
                  type="button"
                  :disabled="!canPutInActiveField"
                  class="ocr-focus-ring inline-flex min-h-[32px] items-center rounded-md bg-teal-700 px-3 py-1 text-xs font-medium text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-teal-400 dark:text-slate-950 dark:hover:bg-teal-300"
                  @click="putPickedTextInActiveField"
                >
                  {{ activeFieldPutLabel }}
                </button>
                <button
                  type="button"
                  :disabled="reocrResult.text.trim().length === 0"
                  class="ocr-focus-ring inline-flex min-h-[32px] items-center rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-100 dark:hover:bg-slate-800"
                  @click="copyPickedText"
                >
                  {{ copyState === 'copied' ? 'Copied' : copyState === 'failed' ? 'Copy failed' : 'Copy' }}
                </button>
                <button
                  type="button"
                  class="ocr-focus-ring inline-flex min-h-[32px] items-center rounded-md px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-200/70 dark:text-slate-300 dark:hover:bg-slate-800"
                  @click="clearPickedRegion"
                >
                  Clear
                </button>
              </div>
            </template>
          </div>

          <!-- Multi-page controls -->
          <div
            v-if="pageCount > 1"
            class="flex items-center justify-between border-t border-(--demo-border) pt-2.5 text-xs"
          >
            <button
              type="button"
              :disabled="activePage <= 1"
              class="ocr-focus-ring inline-flex min-h-[32px] items-center rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1 font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-45 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="changePage(-1)"
            >
              Prev page
            </button>
            <span class="tabular-nums text-slate-600 dark:text-slate-400">
              Page {{ activePage }} of {{ pageCount }}
            </span>
            <button
              type="button"
              :disabled="activePage >= pageCount"
              class="ocr-focus-ring inline-flex min-h-[32px] items-center rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1 font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-45 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="changePage(1)"
            >
              Next page
            </button>
          </div>
        </div>

        <!-- Right: Editable Mapped Model -->
        <div class="demo-workspace-surface flex flex-col gap-6 p-5 sm:p-6 xl:col-span-7">
          <div class="flex flex-wrap items-center justify-between gap-2 border-b border-(--demo-border) pb-3">
            <h2
              id="simple-edit-heading"
              class="text-base font-semibold text-slate-900 dark:text-slate-50"
            >
              Mapped {{ docKind }}
            </h2>
            <span class="text-xs text-slate-600 dark:text-slate-400">
              Review values before saving
            </span>
          </div>

          <!-- Header Fields -->
          <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="flex flex-col gap-1.5 sm:col-span-2">
              <label :for="vendorId" class="text-xs font-medium text-slate-700 dark:text-slate-200">
                Vendor
              </label>
              <input
                :id="vendorId"
                v-model="vendorName"
                type="text"
                placeholder="Vendor name"
                class="demo-control-input min-h-[38px] px-3 py-2 text-sm"
                @focus="focusHeaderField('vendorName', 'Vendor')"
                @mouseenter="highlightPreviewField('vendorName')"
                @mouseleave="highlightPreviewField(null)"
              />
            </div>

            <div class="flex flex-col gap-1.5">
              <label :for="referenceId" class="text-xs font-medium text-slate-700 dark:text-slate-200">
                Reference #
              </label>
              <input
                :id="referenceId"
                v-model="invoiceNumber"
                type="text"
                placeholder="INV-2026-001"
                class="demo-control-input min-h-[38px] px-3 py-2 text-sm font-mono"
                @focus="focusHeaderField('invoiceNumber', 'Reference #')"
                @mouseenter="highlightPreviewField('invoiceNumber')"
                @mouseleave="highlightPreviewField(null)"
              />
            </div>

            <div class="flex flex-col gap-1.5">
              <label :for="currencyId" class="text-xs font-medium text-slate-700 dark:text-slate-200">
                Currency
              </label>
              <input
                :id="currencyId"
                v-model="currency"
                type="text"
                maxlength="6"
                placeholder="USD"
                class="demo-control-input min-h-[38px] px-3 py-2 text-sm uppercase font-mono"
                @focus="focusHeaderField('currency', 'Currency')"
              />
            </div>

            <div class="flex flex-col gap-1.5">
              <label :for="issuedId" class="text-xs font-medium text-slate-700 dark:text-slate-200">
                Issued date
              </label>
              <input
                :id="issuedId"
                v-model="issuedAt"
                type="text"
                placeholder="YYYY-MM-DD"
                class="demo-control-input min-h-[38px] px-3 py-2 text-sm tabular-nums"
                @focus="focusHeaderField('issuedAt', 'Issued date')"
                @mouseenter="highlightPreviewField('issuedAt')"
                @mouseleave="highlightPreviewField(null)"
              />
            </div>

            <div class="flex flex-col gap-1.5">
              <label :for="dueId" class="text-xs font-medium text-slate-700 dark:text-slate-200">
                Due date
              </label>
              <input
                :id="dueId"
                v-model="dueAt"
                type="text"
                placeholder="YYYY-MM-DD"
                class="demo-control-input min-h-[38px] px-3 py-2 text-sm tabular-nums"
                @focus="focusHeaderField('dueAt', 'Due date')"
                @mouseenter="highlightPreviewField('dueAt')"
                @mouseleave="highlightPreviewField(null)"
              />
            </div>
          </div>

          <!-- Line Items & Costs Table -->
          <div class="flex flex-col gap-3">
            <div class="flex items-center justify-between gap-2">
              <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                Line items
              </h3>
              <button
                type="button"
                class="ocr-focus-ring inline-flex min-h-[32px] items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1 text-xs font-medium text-slate-800 hover:border-teal-700 hover:bg-teal-50/70 dark:text-slate-100 dark:hover:border-teal-400 dark:hover:bg-teal-950/50"
                @click="addLineItem"
              >
                + Add line item
              </button>
            </div>

            <div class="overflow-x-auto rounded-lg border border-(--demo-border)">
              <table class="w-full min-w-[600px] border-collapse text-sm">
                <caption class="sr-only">Editable line items and costs</caption>
                <thead class="bg-(--demo-surface-inset) text-xs font-medium text-slate-700 dark:text-slate-300">
                  <tr>
                    <th scope="col" class="min-w-[200px] px-3 py-2.5 text-left">Description</th>
                    <th scope="col" class="w-16 px-2 py-2.5 text-right">Qty</th>
                    <th scope="col" class="w-24 px-2 py-2.5 text-right">Unit price</th>
                    <th scope="col" class="w-24 px-2 py-2.5 text-right">Amount</th>
                    <th scope="col" class="w-11 px-2 py-2.5 text-center">
                      <span class="sr-only">Remove</span>
                    </th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-(--demo-border)">
                  <tr v-if="lineItems.length === 0">
                    <td colspan="5" class="px-3 py-6 text-center text-xs text-slate-600 dark:text-slate-400">
                      No line items yet. Click "+ Add line item" to add a cost row.
                    </td>
                  </tr>
                  <tr
                    v-for="(item, index) in lineItems"
                    :key="item.id"
                    class="bg-(--demo-surface) transition-colors"
                    :class="highlightedFieldKey === `item:${item.id}` ? 'bg-teal-50/40 dark:bg-teal-950/20' : ''"
                    @mouseenter="highlightPreviewField(`item:${item.id}`)"
                    @mouseleave="highlightPreviewField(null)"
                  >
                    <td class="px-2 py-2">
                      <input
                        v-model="item.description"
                        type="text"
                        :aria-label="`Line item ${index + 1} description`"
                        placeholder="Item description"
                        class="demo-control-input min-h-[34px] w-full px-2.5 py-1.5 text-sm"
                        @focus="focusLineField(item, 'description', index)"
                      />
                    </td>
                    <td class="px-2 py-2">
                      <input
                        v-model="item.qty"
                        type="text"
                        inputmode="decimal"
                        :aria-label="`Line item ${index + 1} quantity`"
                        placeholder="1"
                        class="demo-control-input min-h-[34px] w-full px-2 py-1.5 text-right text-sm tabular-nums"
                        @focus="focusLineField(item, 'qty', index)"
                        @blur="syncLineItemAmount(item)"
                      />
                    </td>
                    <td class="px-2 py-2">
                      <input
                        v-model="item.unitPrice"
                        type="text"
                        inputmode="decimal"
                        :aria-label="`Line item ${index + 1} unit price`"
                        placeholder="0.00"
                        class="demo-control-input min-h-[34px] w-full px-2 py-1.5 text-right text-sm tabular-nums"
                        @focus="focusLineField(item, 'unitPrice', index)"
                        @blur="syncLineItemAmount(item)"
                      />
                    </td>
                    <td class="px-2 py-2">
                      <input
                        v-model="item.amount"
                        type="text"
                        inputmode="decimal"
                        :aria-label="`Line item ${index + 1} amount`"
                        placeholder="0.00"
                        class="demo-control-input min-h-[34px] w-full px-2 py-1.5 text-right text-sm font-medium tabular-nums"
                        @focus="focusLineField(item, 'amount', index)"
                      />
                    </td>
                    <td class="px-1.5 py-2 text-center">
                      <button
                        type="button"
                        :aria-label="`Remove line item ${index + 1}`"
                        class="ocr-focus-ring inline-flex h-8 w-8 items-center justify-center rounded-md text-slate-600 transition-colors hover:bg-red-50 hover:text-red-700 dark:text-slate-300 dark:hover:bg-red-950/60 dark:hover:text-red-300"
                        @click="removeLineItem(item.id)"
                      >
                        <span aria-hidden="true" class="text-base leading-none">&times;</span>
                      </button>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Totals Summary -->
          <div class="ml-auto flex w-full max-w-sm flex-col gap-3 rounded-xl border border-(--demo-border) bg-(--demo-surface-inset) p-4">
            <div class="flex items-center justify-between gap-3 text-sm">
              <span class="text-slate-700 dark:text-slate-300">Subtotal (items sum)</span>
              <span class="font-medium tabular-nums text-slate-900 dark:text-slate-50">
                {{ formattedSubtotal }}
              </span>
            </div>
            <p
              v-if="hasSubtotalMismatch"
              class="text-xs text-amber-800 dark:text-amber-200"
            >
              Document printed subtotal: {{ detectedSubtotal }}
            </p>

            <div class="flex items-center justify-between gap-3">
              <label :for="taxId" class="text-sm text-slate-700 dark:text-slate-300">
                Tax
              </label>
              <input
                :id="taxId"
                v-model="taxAmount"
                type="text"
                inputmode="decimal"
                placeholder="0.00"
                class="demo-control-input min-h-[34px] w-32 px-2.5 py-1.5 text-right text-sm tabular-nums"
                @focus="focusHeaderField('taxAmount', 'Tax')"
                @mouseenter="highlightPreviewField('taxAmount')"
                @mouseleave="highlightPreviewField(null)"
              />
            </div>

            <div class="flex flex-col gap-1.5 border-t border-(--demo-border) pt-3">
              <div class="flex items-center justify-between gap-3">
                <label :for="totalId" class="text-sm font-semibold text-slate-900 dark:text-slate-50">
                  Total
                </label>
                <input
                  :id="totalId"
                  v-model="totalAmount"
                  type="text"
                  inputmode="decimal"
                  placeholder="0.00"
                  class="demo-control-input min-h-[36px] w-32 px-2.5 py-1.5 text-right text-sm font-semibold tabular-nums"
                  @focus="focusHeaderField('totalAmount', 'Total')"
                  @mouseenter="highlightPreviewField('totalAmount')"
                  @mouseleave="highlightPreviewField(null)"
                />
              </div>
              <div class="flex items-center justify-end gap-2">
                <button
                  type="button"
                  class="ocr-focus-ring inline-flex min-h-[28px] items-center rounded px-2 py-0.5 text-xs font-medium text-teal-800 hover:bg-teal-100/70 dark:text-teal-300 dark:hover:bg-teal-950/60"
                  @click="recalculateTotal"
                >
                  {{ hasExpectedTotalMismatch ? 'Recalculate from items + tax' : 'Recalculate' }}
                </button>
              </div>
            </div>
          </div>

          <!-- Collapsible Raw OCR Text -->
          <details
            :open="isRawTextOpen"
            class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset)"
            @toggle="onRawTextDetailsToggle"
          >
            <summary class="ocr-focus-ring cursor-pointer select-none rounded-lg px-4 py-2.5 text-xs font-medium text-slate-700 hover:bg-slate-200/50 dark:text-slate-200 dark:hover:bg-slate-800/60">
              Edit extracted text
            </summary>
            <div class="flex flex-col gap-2 border-t border-(--demo-border) p-4">
              <div class="flex items-center justify-between gap-2">
                <label :for="rawTextId" class="text-xs font-medium text-slate-700 dark:text-slate-300">
                  Raw OCR text
                </label>
                <button
                  v-if="hasRawTextChanged"
                  type="button"
                  class="ocr-focus-ring inline-flex min-h-[28px] items-center rounded px-2 py-0.5 text-xs font-medium text-teal-800 hover:underline dark:text-teal-300"
                  @click="resetRawText"
                >
                  Reset to original
                </button>
              </div>
              <textarea
                :id="rawTextId"
                v-model="rawText"
                rows="7"
                class="demo-control-input w-full px-3 py-2 font-mono text-xs leading-relaxed"
              />
            </div>
          </details>

          <!-- Primary Save Bar -->
          <div class="flex flex-col gap-3 border-t border-(--demo-border) pt-5">
            <div
              v-if="saveError !== null"
              role="alert"
              class="rounded-lg border border-red-300 bg-red-50 px-3.5 py-2.5 text-xs text-red-900 dark:border-red-500/50 dark:bg-red-950/50 dark:text-red-100"
            >
              {{ saveError }}
            </div>

            <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
              <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                <label
                  :for="templateNameId"
                  class="text-xs font-medium text-slate-700 dark:text-slate-200"
                >
                  Template name
                </label>
                <input
                  :id="templateNameId"
                  v-model="templateName"
                  type="text"
                  maxlength="191"
                  placeholder="Acme Supplies Ltd Invoice"
                  class="demo-control-input min-h-[40px] w-full px-3 py-2 text-sm"
                />
              </div>

              <div class="flex shrink-0 flex-wrap items-center gap-2">
                <button
                  type="button"
                  :disabled="!canSaveTemplate"
                  class="ocr-focus-ring inline-flex min-h-[40px] items-center justify-center gap-2 rounded-lg bg-teal-700 px-5 py-2 text-sm font-medium text-white transition-colors hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-55 dark:bg-teal-400 dark:text-slate-950 dark:hover:bg-teal-300"
                  @click="saveTemplate"
                >
                  <span
                    v-if="isSavingTemplate"
                    class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-current border-t-transparent"
                    aria-hidden="true"
                  />
                  <span>{{ isSavingTemplate ? 'Saving...' : 'Save template' }}</span>
                </button>

                <button
                  type="button"
                  class="ocr-focus-ring inline-flex min-h-[40px] items-center justify-center rounded-lg px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800"
                  @click="goToStep('preview')"
                >
                  Skip to preview
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>
      </template>
    </section>

    <!-- Step 3: Read-Only Preview (ZERO input, textarea, or select elements) -->
    <section
      v-else
      aria-labelledby="simple-preview-heading"
      class="flex flex-col gap-5"
    >
      <!-- Header Bar -->
      <div class="demo-workspace-surface flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5">
        <div class="flex min-w-0 flex-wrap items-center gap-2.5">
          <span
            v-if="savedTemplate !== null"
            class="inline-flex items-center gap-1.5 rounded-full border border-teal-300 bg-teal-50 px-3 py-1 text-xs font-medium text-teal-950 dark:border-teal-500/60 dark:bg-teal-950/60 dark:text-teal-100"
          >
            <svg class="h-3.5 w-3.5 shrink-0 text-teal-700 dark:text-teal-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <polyline points="20 6 9 17 4 12" />
            </svg>
            <span class="truncate">Saved template: {{ savedTemplate.name }}</span>
            <span class="tabular-nums text-teal-800 dark:text-teal-300">v{{ savedTemplate.version }}</span>
          </span>
          <span
            v-else
            class="inline-flex items-center rounded-full border border-(--demo-border) bg-(--demo-surface-inset) px-3 py-1 text-xs font-medium text-slate-700 dark:text-slate-300"
          >
            Read-only preview (unsaved)
          </span>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button
            type="button"
            class="ocr-focus-ring inline-flex min-h-[36px] items-center rounded-lg bg-teal-700 px-4 py-1.5 text-sm font-medium text-white transition-colors hover:bg-teal-800 dark:bg-teal-400 dark:text-slate-950 dark:hover:bg-teal-300"
            @click="goToStep('edit')"
          >
            Edit
          </button>
          <button
            type="button"
            class="ocr-focus-ring inline-flex min-h-[36px] items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-4 py-1.5 text-sm font-medium text-slate-800 transition-colors hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
            @click="startNewUpload"
          >
            New upload
          </button>
        </div>
      </div>

      <div class="grid grid-cols-1 items-start gap-6 xl:grid-cols-12">
        <!-- Left: Read-Only Document Preview -->
        <div class="demo-workspace-surface flex flex-col gap-3 p-4 xl:sticky xl:top-24 xl:col-span-5">
          <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2">
              <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                Source document
              </h2>
              <span
                v-if="activePageIsDewarped"
                class="rounded-full border border-teal-300 bg-teal-50 px-2 py-0.5 text-[11px] font-semibold text-teal-900 dark:border-teal-500/60 dark:bg-teal-950/60 dark:text-teal-200"
              >
                Dewarped
              </span>
            </div>
            <span class="truncate text-xs text-slate-600 dark:text-slate-400">
              {{ activeFilename }}
            </span>
          </div>

          <div class="max-h-[72vh] overflow-auto rounded-lg border border-(--demo-border) bg-slate-100 p-2 dark:bg-slate-900">
            <div
              v-if="activePreviewUrl !== null"
              class="relative mx-auto w-full overflow-hidden rounded shadow-sm"
              :class="useNeutralFlatbedCanvas ? 'bg-slate-200/70 dark:bg-slate-800/80' : 'bg-white'"
              :style="{ aspectRatio: frameAspectRatio }"
            >
              <img
                :src="activePreviewUrl"
                :alt="`Source page ${activePage} of ${activeFilename || 'document'}`"
                draggable="false"
                class="block h-full w-full select-none"
                :style="{ objectFit: useNeutralFlatbedCanvas ? 'contain' : 'fill' }"
                @load="handlePreviewImageLoad"
              />
              <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                <div
                  v-for="overlay in displayedFieldOverlays"
                  :key="overlay.key"
                  class="absolute rounded-[2px] border transition-colors"
                  :class="
                    overlay.isActive
                      ? 'z-10 border-2 border-teal-700 bg-teal-500/20 shadow-sm'
                      : 'border-teal-600/25 bg-teal-500/5'
                  "
                  :style="bboxStyle(overlay.bbox)"
                >
                  <span
                    v-if="overlay.isActive"
                    class="absolute -top-5 left-0 whitespace-nowrap rounded bg-teal-800 px-1.5 py-0.5 text-[10px] font-semibold leading-none text-white shadow"
                  >
                    {{ overlay.label }}
                  </span>
                </div>
              </div>
            </div>
            <div
              v-else
              class="flex min-h-[260px] items-center justify-center p-6 text-center text-sm text-slate-600 dark:text-slate-300"
            >
              No image preview available for page {{ activePage }}.
            </div>
          </div>

          <div
            v-if="pageCount > 1"
            class="flex items-center justify-between border-t border-(--demo-border) pt-2.5 text-xs"
          >
            <button
              type="button"
              :disabled="activePage <= 1"
              class="ocr-focus-ring inline-flex min-h-[32px] items-center rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1 font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-45 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="changePage(-1)"
            >
              Prev page
            </button>
            <span class="tabular-nums text-slate-600 dark:text-slate-400">
              Page {{ activePage }} of {{ pageCount }}
            </span>
            <button
              type="button"
              :disabled="activePage >= pageCount"
              class="ocr-focus-ring inline-flex min-h-[32px] items-center rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1 font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-45 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="changePage(1)"
            >
              Next page
            </button>
          </div>
        </div>

        <!-- Right: Read-Only Summary Card -->
        <article class="demo-workspace-surface flex flex-col gap-6 p-6 xl:col-span-7">
          <div class="flex flex-wrap items-start justify-between gap-4 border-b border-(--demo-border) pb-5">
            <div class="flex flex-col gap-1">
              <p class="text-xs font-medium uppercase tracking-wide text-slate-600 dark:text-slate-400">
                {{ docKind === 'receipt' ? 'Receipt summary' : 'Invoice summary' }}
              </p>
              <h2 id="simple-preview-heading" class="text-xl font-semibold text-slate-900 dark:text-slate-50">
                <button
                  type="button"
                  class="ocr-focus-ring rounded text-left hover:text-teal-800 dark:hover:text-teal-300"
                  @mouseenter="highlightPreviewField('vendorName')"
                  @mouseleave="highlightPreviewField(null)"
                  @focus="highlightPreviewField('vendorName')"
                  @blur="highlightPreviewField(null)"
                >
                  {{ vendorName.trim() || 'Unnamed vendor' }}
                </button>
              </h2>
            </div>
            <span class="rounded-lg bg-(--demo-surface-inset) px-3 py-1 font-mono text-xs font-semibold text-slate-800 border border-(--demo-border) dark:text-slate-100">
              {{ currency.trim().toUpperCase() || 'USD' }}
            </span>
          </div>

          <dl class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div
              class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-3 transition-colors"
              :class="highlightedFieldKey === 'invoiceNumber' ? 'border-teal-600 bg-teal-50/50 dark:border-teal-400 dark:bg-teal-950/30' : ''"
              @mouseenter="highlightPreviewField('invoiceNumber')"
              @mouseleave="highlightPreviewField(null)"
            >
              <dt class="text-xs text-slate-600 dark:text-slate-400">Reference #</dt>
              <dd class="mt-1 font-mono text-sm font-medium text-slate-900 dark:text-slate-100">
                <button
                  type="button"
                  class="ocr-focus-ring rounded text-left"
                  @focus="highlightPreviewField('invoiceNumber')"
                  @blur="highlightPreviewField(null)"
                >
                  {{ invoiceNumber.trim() || '—' }}
                </button>
              </dd>
            </div>

            <div
              class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-3 transition-colors"
              :class="highlightedFieldKey === 'issuedAt' ? 'border-teal-600 bg-teal-50/50 dark:border-teal-400 dark:bg-teal-950/30' : ''"
              @mouseenter="highlightPreviewField('issuedAt')"
              @mouseleave="highlightPreviewField(null)"
            >
              <dt class="text-xs text-slate-600 dark:text-slate-400">Issued date</dt>
              <dd class="mt-1 text-sm font-medium tabular-nums text-slate-900 dark:text-slate-100">
                <button
                  type="button"
                  class="ocr-focus-ring rounded text-left"
                  @focus="highlightPreviewField('issuedAt')"
                  @blur="highlightPreviewField(null)"
                >
                  {{ issuedAt.trim() || '—' }}
                </button>
              </dd>
            </div>

            <div
              class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-3 transition-colors"
              :class="highlightedFieldKey === 'dueAt' ? 'border-teal-600 bg-teal-50/50 dark:border-teal-400 dark:bg-teal-950/30' : ''"
              @mouseenter="highlightPreviewField('dueAt')"
              @mouseleave="highlightPreviewField(null)"
            >
              <dt class="text-xs text-slate-600 dark:text-slate-400">Due date</dt>
              <dd class="mt-1 text-sm font-medium tabular-nums text-slate-900 dark:text-slate-100">
                <button
                  type="button"
                  class="ocr-focus-ring rounded text-left"
                  @focus="highlightPreviewField('dueAt')"
                  @blur="highlightPreviewField(null)"
                >
                  {{ dueAt.trim() || '—' }}
                </button>
              </dd>
            </div>
          </dl>

          <div class="overflow-x-auto rounded-lg border border-(--demo-border)">
            <table class="w-full min-w-[460px] border-collapse text-sm">
              <caption class="sr-only">Mapped line items summary</caption>
              <thead class="bg-(--demo-surface-inset) text-xs font-medium text-slate-700 dark:text-slate-300">
                <tr>
                  <th scope="col" class="px-4 py-2.5 text-left">Description</th>
                  <th scope="col" class="w-20 px-3 py-2.5 text-right">Qty</th>
                  <th scope="col" class="w-28 px-3 py-2.5 text-right">Unit price</th>
                  <th scope="col" class="w-28 px-4 py-2.5 text-right">Amount</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-(--demo-border)">
                <tr v-if="lineItems.length === 0">
                  <td colspan="4" class="px-4 py-6 text-center text-xs text-slate-600 dark:text-slate-400">
                    No line items recorded.
                  </td>
                </tr>
                <tr
                  v-for="item in lineItems"
                  :key="item.id"
                  class="transition-colors"
                  :class="highlightedFieldKey === `item:${item.id}` ? 'bg-teal-50/50 dark:bg-teal-950/30' : ''"
                  @mouseenter="highlightPreviewField(`item:${item.id}`)"
                  @mouseleave="highlightPreviewField(null)"
                >
                  <td class="px-4 py-3 text-slate-900 dark:text-slate-100">
                    <button
                      type="button"
                      class="ocr-focus-ring rounded text-left"
                      @focus="highlightPreviewField(`item:${item.id}`)"
                      @blur="highlightPreviewField(null)"
                    >
                      {{ item.description.trim() || '—' }}
                    </button>
                  </td>
                  <td class="px-3 py-3 text-right tabular-nums text-slate-700 dark:text-slate-300">
                    {{ item.qty.trim() || '1' }}
                  </td>
                  <td class="px-3 py-3 text-right tabular-nums text-slate-700 dark:text-slate-300">
                    {{ formatLineAmount(item.unitPrice) }}
                  </td>
                  <td class="px-4 py-3 text-right font-medium tabular-nums text-slate-900 dark:text-slate-50">
                    {{ formatLineAmount(item.amount) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <dl class="ml-auto flex w-full max-w-xs flex-col gap-2.5 text-sm">
            <div
              class="flex items-center justify-between gap-4 rounded px-2 py-1 transition-colors"
              :class="highlightedFieldKey === 'subtotal' ? 'bg-teal-50 dark:bg-teal-950/30' : ''"
              @mouseenter="highlightPreviewField('subtotal')"
              @mouseleave="highlightPreviewField(null)"
            >
              <dt class="text-slate-600 dark:text-slate-400">Subtotal</dt>
              <dd class="tabular-nums font-medium text-slate-900 dark:text-slate-100">
                {{ formattedSubtotal }}
              </dd>
            </div>

            <div
              class="flex items-center justify-between gap-4 rounded px-2 py-1 transition-colors"
              :class="highlightedFieldKey === 'taxAmount' ? 'bg-teal-50 dark:bg-teal-950/30' : ''"
              @mouseenter="highlightPreviewField('taxAmount')"
              @mouseleave="highlightPreviewField(null)"
            >
              <dt class="text-slate-600 dark:text-slate-400">Tax</dt>
              <dd class="tabular-nums font-medium text-slate-900 dark:text-slate-100">
                {{ formattedTax }}
              </dd>
            </div>

            <div
              class="flex items-center justify-between gap-4 rounded border-t border-(--demo-border) px-2 pt-3 transition-colors"
              :class="highlightedFieldKey === 'totalAmount' ? 'bg-teal-50 dark:bg-teal-950/30' : ''"
              @mouseenter="highlightPreviewField('totalAmount')"
              @mouseleave="highlightPreviewField(null)"
            >
              <dt class="text-base font-semibold text-slate-900 dark:text-slate-50">Total</dt>
              <dd class="text-base font-semibold tabular-nums text-slate-900 dark:text-slate-50">
                {{ formattedTotal }}
              </dd>
            </div>
          </dl>

          <details
            v-if="rawText.trim().length > 0"
            class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset)"
          >
            <summary class="ocr-focus-ring cursor-pointer select-none rounded-lg px-4 py-2.5 text-xs font-medium text-slate-700 hover:bg-slate-200/50 dark:text-slate-200 dark:hover:bg-slate-800/60">
              View extracted text
            </summary>
            <pre class="max-h-64 overflow-auto whitespace-pre-wrap border-t border-(--demo-border) p-4 font-mono text-xs leading-relaxed text-slate-800 dark:text-slate-200">{{ rawText }}</pre>
          </details>
        </article>
      </div>
    </section>
  </div>
</template>
