<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { isAbortError, ocrFetchJson } from '@phoenixpev/anagnosis'
import type { ProvenanceEntry } from '@phoenixpev/anagnosis'
import { OcrSourceViewer } from '@phoenixpev/anagnosis/components'
import {
  computed,
  nextTick,
  onBeforeUnmount,
  shallowRef,
  useTemplateRef,
  watch,
} from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoInvoiceRecord } from '@/types/demo'

defineOptions({ layout: DemoLayout })

const { records = [], selectedRecord = null } = defineProps<{
  records?: DemoInvoiceRecord[]
  selectedRecord?: DemoInvoiceRecord | null
}>()

const selectedInvoice = shallowRef<DemoInvoiceRecord | null>(null)
const drawerOpen = shallowRef(false)
const isLoadingDetail = shallowRef(false)
const detailError = shallowRef<string | null>(null)
const activeProvenanceField = shallowRef<string | null>(null)

const confirmingDeleteId = shallowRef<string | number | null>(null)
const confirmingDrawerDelete = shallowRef(false)
const deletingId = shallowRef<string | number | null>(null)
const pageError = shallowRef<string | null>(null)
const statusMessage = shallowRef<string | null>(null)

const pageHeadingRef = useTemplateRef<HTMLHeadingElement>('pageHeadingEl')
const tableBodyRef = useTemplateRef<HTMLTableSectionElement>('tableBodyEl')
const drawerRef = useTemplateRef<HTMLDivElement>('drawerEl')
const drawerDeleteTriggerRef = useTemplateRef<HTMLButtonElement>('drawerDeleteTrigger')
const drawerDeleteConfirmRef = useTemplateRef<HTMLButtonElement>('drawerDeleteConfirm')

const deleteTriggerRefs = new Map<string | number, HTMLButtonElement>()
const deleteConfirmRefs = new Map<string | number, HTMLButtonElement>()

let lastTriggerEl: HTMLElement | null = null
let detailAbortController: AbortController | null = null
let previousBodyOverflow: string | null = null
let listenersAttached = false

const drawerProvenance = computed<Record<string, ProvenanceEntry>>(
  () => extractProvenanceFields(selectedInvoice.value?.ocr_provenance),
)

const chainOfCustodyHash = computed<string | null>(() =>
  extractChainOfCustodyHash(selectedInvoice.value?.ocr_provenance),
)

const provenanceEntries = computed(() =>
  Object.entries(drawerProvenance.value).map(([field, entry]) => ({
    field,
    label: formatFieldLabel(field),
    entry,
    meta: formatProvenanceMeta(entry),
  })),
)

const activePreviewUrl = computed<string | null>(
  () => selectedInvoice.value?.preview_url ?? null,
)

function formatFieldLabel(key: string): string {
  return key
    .replace(/[_.-]+/g, ' ')
    .replace(/^\w/, (ch) => ch.toUpperCase())
}

function formatMoney(amount: string | number | null | undefined, currency: string): string {
  if (amount === null || amount === undefined || amount === '') {
    return '—'
  }
  const num = typeof amount === 'number' ? amount : Number.parseFloat(amount)
  if (!Number.isFinite(num)) {
    return String(amount)
  }
  try {
    return new Intl.NumberFormat(undefined, {
      style: 'currency',
      currency: currency || 'GBP',
    }).format(num)
  } catch {
    return `${currency || ''} ${num.toFixed(2)}`.trim()
  }
}

function formatDate(value: string | null | undefined): string {
  if (!value) {
    return '—'
  }
  const parsed = new Date(value)
  if (Number.isNaN(parsed.getTime())) {
    return value
  }
  return parsed.toLocaleDateString(undefined, {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
  })
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isBoundingBox(value: unknown): boolean {
  return (
    isRecord(value) &&
    typeof value.x === 'number' &&
    typeof value.y === 'number' &&
    typeof value.w === 'number' &&
    typeof value.h === 'number'
  )
}

function isProvenanceEntry(value: unknown): value is ProvenanceEntry {
  if (!isRecord(value)) {
    return false
  }
  return (
    typeof value.source === 'string' ||
    typeof value.raw_text === 'string' ||
    typeof value.page === 'number' ||
    typeof value.confidence === 'number' ||
    isBoundingBox(value.bbox)
  )
}

function extractProvenanceFields(raw: unknown): Record<string, ProvenanceEntry> {
  if (!isRecord(raw)) {
    return {}
  }

  const fieldsValue = raw.fields
  const hasEnvelopeFields =
    'fields' in raw &&
    (isRecord(fieldsValue) || Array.isArray(fieldsValue) || fieldsValue === null) &&
    !isProvenanceEntry(fieldsValue)
  const candidate = hasEnvelopeFields
    ? (isRecord(fieldsValue) ? fieldsValue : {})
    : raw

  const entries: Record<string, ProvenanceEntry> = {}
  for (const [key, value] of Object.entries(candidate)) {
    if (isProvenanceEntry(value)) {
      entries[key] = value
    }
  }
  return entries
}

function extractChainOfCustodyHash(raw: unknown): string | null {
  if (!isRecord(raw)) {
    return null
  }
  const hash = raw.chain_of_custody_hash
  return typeof hash === 'string' && hash.trim() !== '' ? hash.trim() : null
}

function formatProvenanceMeta(entry: ProvenanceEntry): string {
  const parts: string[] = []
  if (typeof entry.page === 'number' && Number.isFinite(entry.page)) {
    parts.push(`Page ${entry.page}`)
  }
  if (typeof entry.confidence === 'number' && Number.isFinite(entry.confidence)) {
    parts.push(`${Math.round(entry.confidence * 100)}% confidence`)
  }
  return parts.join(' · ')
}

function provenanceCount(invoice: DemoInvoiceRecord): number {
  return Object.keys(extractProvenanceFields(invoice.ocr_provenance)).length
}

function statusPillClass(status: string): string {
  if (status === 'committed' || status === 'paid' || status === 'approved') {
    return 'ocr-confidence-high'
  }
  if (status === 'pending' || status === 'draft' || status === 'needs_review') {
    return 'ocr-severity-warning'
  }
  return 'bg-slate-200 text-slate-800 dark:bg-slate-800 dark:text-slate-200'
}

function getFocusableElements(container: HTMLElement): HTMLElement[] {
  const selector = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
  ].join(',')

  return Array.from(container.querySelectorAll<HTMLElement>(selector)).filter(
    (element) => element.offsetParent !== null,
  )
}

function restoreBodyScroll(): void {
  if (typeof document !== 'undefined' && previousBodyOverflow !== null) {
    document.body.style.overflow = previousBodyOverflow
    previousBodyOverflow = null
  }
}

function detachListeners(): void {
  if (typeof document !== 'undefined' && listenersAttached) {
    document.removeEventListener('keydown', handleKeydown, true)
    listenersAttached = false
  }
  restoreBodyScroll()
}

function restoreFocusAfterDelete(deletedIndex: number): void {
  void nextTick(() => {
    const remaining = tableBodyRef.value?.querySelectorAll<HTMLButtonElement>(
      'button[data-record-inspect]',
    )
    if (remaining && remaining.length > 0) {
      const targetIndex = Math.max(0, Math.min(deletedIndex, remaining.length - 1))
      const targetButton = remaining.item(targetIndex)
      if (targetButton) {
        targetButton.focus()
        return
      }
    }
    pageHeadingRef.value?.focus()
  })
}

function closeDrawer(restoreFocus = true): void {
  detailAbortController?.abort()
  detailAbortController = null
  isLoadingDetail.value = false
  confirmingDrawerDelete.value = false
  drawerOpen.value = false
  detachListeners()
  if (restoreFocus) {
    const trigger = lastTriggerEl
    lastTriggerEl = null
    void nextTick(() => {
      if (trigger !== null && trigger.isConnected) {
        trigger.focus()
      } else {
        pageHeadingRef.value?.focus()
      }
    })
  } else {
    lastTriggerEl = null
  }
}

function handleKeydown(event: KeyboardEvent): void {
  if (!drawerOpen.value) {
    return
  }

  if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation()
    if (confirmingDrawerDelete.value) {
      confirmingDrawerDelete.value = false
      void nextTick(() => {
        drawerDeleteTriggerRef.value?.focus()
      })
      return
    }
    closeDrawer(true)
    return
  }

  if (event.key === 'Tab') {
    const drawer = drawerRef.value
    if (drawer === null) {
      return
    }
    const focusables = getFocusableElements(drawer)
    if (focusables.length === 0) {
      event.preventDefault()
      drawer.focus()
      return
    }
    const first = focusables[0]
    const last = focusables[focusables.length - 1]
    if (!first || !last) {
      return
    }
    const active = document.activeElement
    if (event.shiftKey) {
      if (active === first || active === drawer || !(active instanceof Node) || !drawer.contains(active)) {
        event.preventDefault()
        last.focus()
      }
      return
    }
    if (active === last || !(active instanceof Node) || !drawer.contains(active)) {
      event.preventDefault()
      first.focus()
    }
  }
}

function openRecordFromProp(record: DemoInvoiceRecord): void {
  detailAbortController?.abort()
  detailAbortController = null
  isLoadingDetail.value = false
  lastTriggerEl = null
  selectedInvoice.value = record
  const initialFields = Object.keys(extractProvenanceFields(record.ocr_provenance))
  activeProvenanceField.value = initialFields[0] ?? null
  detailError.value = null
  confirmingDrawerDelete.value = false
  drawerOpen.value = true
}

function setDeleteTriggerRef(id: string | number, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    deleteTriggerRefs.set(id, el)
  } else {
    deleteTriggerRefs.delete(id)
  }
}

function setDeleteConfirmRef(id: string | number, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    deleteConfirmRefs.set(id, el)
  } else {
    deleteConfirmRefs.delete(id)
  }
}

function requestRowDelete(id: string | number): void {
  confirmingDeleteId.value = id
  void nextTick(() => {
    deleteConfirmRefs.get(id)?.focus()
  })
}

function cancelRowDelete(id: string | number): void {
  confirmingDeleteId.value = null
  void nextTick(() => {
    deleteTriggerRefs.get(id)?.focus()
  })
}

function requestDrawerDelete(): void {
  confirmingDrawerDelete.value = true
  void nextTick(() => {
    drawerDeleteConfirmRef.value?.focus()
  })
}

function cancelDrawerDelete(): void {
  confirmingDrawerDelete.value = false
  void nextTick(() => {
    drawerDeleteTriggerRef.value?.focus()
  })
}

async function openInvoiceDrawer(invoice: DemoInvoiceRecord, event: Event): Promise<void> {
  if (event.currentTarget instanceof HTMLElement) {
    lastTriggerEl = event.currentTarget
  }

  detailAbortController?.abort()
  const controller = new AbortController()
  detailAbortController = controller

  selectedInvoice.value = invoice
  const initialFields = Object.keys(extractProvenanceFields(invoice.ocr_provenance))
  activeProvenanceField.value = initialFields[0] ?? null
  detailError.value = null
  confirmingDrawerDelete.value = false
  isLoadingDetail.value = true
  drawerOpen.value = true

  try {
    const { data: payload } = await ocrFetchJson<
      DemoInvoiceRecord | { data: DemoInvoiceRecord } | { invoice: DemoInvoiceRecord }
    >(
      `/records/${encodeURIComponent(String(invoice.id))}`,
      { method: 'GET', signal: controller.signal },
    )

    if (controller.signal.aborted) {
      return
    }

    const hydrated =
      'data' in payload ? payload.data : 'invoice' in payload ? payload.invoice : payload
    selectedInvoice.value = hydrated
    const nextFields = Object.keys(extractProvenanceFields(hydrated.ocr_provenance))
    if (activeProvenanceField.value === null || !nextFields.includes(activeProvenanceField.value)) {
      activeProvenanceField.value = nextFields[0] ?? null
    }
  } catch (cause) {
    if (isAbortError(cause)) {
      return
    }
    detailError.value =
      cause instanceof Error ? cause.message : 'Could not refresh invoice details.'
  } finally {
    if (detailAbortController === controller) {
      detailAbortController = null
      isLoadingDetail.value = false
    }
  }
}

function handleDeleteInvoice(invoice: DemoInvoiceRecord): void {
  const deletedIndex = records.findIndex((row) => row.id === invoice.id)
  pageError.value = null
  deletingId.value = invoice.id

  router.delete(`/records/${encodeURIComponent(String(invoice.id))}`, {
    preserveScroll: true,
    onSuccess: () => {
      confirmingDeleteId.value = null
      confirmingDrawerDelete.value = false
      statusMessage.value = `Deleted invoice ${invoice.invoice_number}.`
      if (selectedInvoice.value !== null && selectedInvoice.value.id === invoice.id) {
        closeDrawer(false)
        selectedInvoice.value = null
      }
      restoreFocusAfterDelete(deletedIndex)
    },
    onError: (errors) => {
      const first = Object.values(errors)[0]
      pageError.value = first ?? `Could not delete invoice ${invoice.invoice_number}.`
    },
    onFinish: () => {
      deletingId.value = null
    },
  })
}

watch(
  drawerOpen,
  (isOpen) => {
    if (typeof document === 'undefined') {
      return
    }

    if (isOpen) {
      if (previousBodyOverflow === null) {
        previousBodyOverflow = document.body.style.overflow
        document.body.style.overflow = 'hidden'
      }
      if (!listenersAttached) {
        document.addEventListener('keydown', handleKeydown, true)
        listenersAttached = true
      }
      void nextTick(() => {
        const drawer = drawerRef.value
        if (drawer === null) {
          return
        }
        const focusables = getFocusableElements(drawer)
        const first = focusables[0]
        if (first) {
          first.focus()
        } else {
          drawer.focus()
        }
      })
    } else {
      detachListeners()
    }
  },
  { immediate: true },
)

watch(
  () => selectedRecord,
  (record) => {
    if (record !== null) {
      openRecordFromProp(record)
    }
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  detailAbortController?.abort()
  detailAbortController = null
  deleteTriggerRefs.clear()
  deleteConfirmRefs.clear()
  detachListeners()
})
</script>

<template>
  <Head title="Records" />

  <div class="flex flex-col gap-6">
    <!-- Header -->
    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-(--demo-border) pb-5">
      <div class="max-w-2xl">
        <div class="flex flex-wrap items-center gap-2.5">
          <h1
            ref="pageHeadingEl"
            tabindex="-1"
            class="text-2xl font-semibold tracking-tight text-slate-900 outline-none dark:text-slate-50"
          >
            Committed records
          </h1>
          <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
            Tier 3 · Provenance
          </span>
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Inspect committed invoices, verify field-level bounding boxes in the source viewer, or delete records cleanly.
        </p>
      </div>

      <Link
        href="/importer"
        class="ocr-focus-ring inline-flex items-center rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
      >
        Import another invoice
      </Link>
    </header>

    <!-- Live Status & Errors -->
    <div aria-live="polite" class="flex flex-col gap-2">
      <div
        v-if="pageError"
        role="alert"
        class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-sm text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
      >
        <span>{{ pageError }}</span>
        <button
          type="button"
          class="ocr-focus-ring rounded px-2 py-0.5 text-xs font-medium underline underline-offset-2"
          @click="pageError = null"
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

    <!-- Invoices Table -->
    <section aria-label="Committed invoices" class="demo-workspace-surface overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full min-w-[760px] border-collapse text-left text-sm">
          <thead class="border-b border-(--demo-border) bg-(--demo-surface-inset) text-xs font-semibold text-slate-700 dark:text-slate-300">
            <tr>
              <th scope="col" class="px-5 py-3">Invoice #</th>
              <th scope="col" class="px-5 py-3">Vendor</th>
              <th scope="col" class="px-5 py-3">Issued</th>
              <th scope="col" class="px-5 py-3">Total</th>
              <th scope="col" class="px-5 py-3">Status</th>
              <th scope="col" class="px-5 py-3">Provenance</th>
              <th scope="col" class="px-5 py-3 text-right">Actions</th>
            </tr>
          </thead>
          <tbody ref="tableBodyEl" class="divide-y divide-(--demo-border)">
            <tr v-if="records.length === 0">
              <td colspan="7" class="px-5 py-12 text-center">
                <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                  No committed invoices yet
                </p>
                <p class="mx-auto mt-1 max-w-md text-xs leading-relaxed text-slate-600 dark:text-slate-300">
                  Open the Importer, map an Acme invoice sample, and commit it to inspect field-level provenance here.
                </p>
                <Link
                  href="/importer"
                  class="ocr-focus-ring mt-4 inline-flex items-center rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
                >
                  Open Importer
                </Link>
              </td>
            </tr>

            <tr
              v-for="invoice in records"
              :key="invoice.id"
              class="hover:bg-(--demo-surface-inset)/70"
            >
              <td class="px-5 py-3.5 font-mono text-xs font-semibold text-slate-900 dark:text-slate-50">
                {{ invoice.invoice_number }}
              </td>
              <td class="px-5 py-3.5 text-xs text-slate-700 dark:text-slate-200">
                {{ invoice.vendor?.name ?? '—' }}
              </td>
              <td class="px-5 py-3.5 text-xs tabular-nums text-slate-600 dark:text-slate-300">
                {{ formatDate(invoice.issued_at) }}
              </td>
              <td class="px-5 py-3.5 text-xs font-semibold tabular-nums text-slate-900 dark:text-slate-50">
                {{ formatMoney(invoice.total_amount, invoice.currency) }}
              </td>
              <td class="px-5 py-3.5">
                <span
                  class="rounded px-2 py-0.5 text-[11px] font-medium capitalize"
                  :class="statusPillClass(invoice.status)"
                >
                  {{ invoice.status }}
                </span>
              </td>
              <td class="px-5 py-3.5 text-xs tabular-nums text-slate-600 dark:text-slate-300">
                {{ provenanceCount(invoice) }} field{{ provenanceCount(invoice) === 1 ? '' : 's' }}
              </td>
              <td class="px-5 py-3.5 text-right">
                <div class="inline-flex items-center justify-end gap-2">
                  <button
                    type="button"
                    data-record-inspect
                    :aria-label="`Inspect invoice ${invoice.invoice_number}`"
                    class="ocr-focus-ring rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-teal-800 hover:bg-teal-50 dark:text-teal-200 dark:hover:bg-teal-950/60"
                    @click="openInvoiceDrawer(invoice, $event)"
                  >
                    Inspect
                  </button>

                  <template v-if="confirmingDeleteId === invoice.id">
                    <button
                      :ref="(el) => setDeleteConfirmRef(invoice.id, el)"
                      type="button"
                      :disabled="deletingId === invoice.id"
                      :aria-label="`Confirm delete invoice ${invoice.invoice_number}`"
                      class="ocr-focus-ring rounded-md bg-red-700 px-2.5 py-1 text-xs font-semibold text-white hover:bg-red-800 disabled:opacity-60"
                      @click="handleDeleteInvoice(invoice)"
                    >
                      {{ deletingId === invoice.id ? 'Deleting...' : 'Confirm' }}
                    </button>
                    <button
                      type="button"
                      :aria-label="`Cancel delete invoice ${invoice.invoice_number}`"
                      class="ocr-focus-ring rounded-md px-1.5 py-1 text-xs text-slate-600 hover:underline dark:text-slate-300"
                      @click="cancelRowDelete(invoice.id)"
                    >
                      Cancel
                    </button>
                  </template>
                  <button
                    v-else
                    :ref="(el) => setDeleteTriggerRef(invoice.id, el)"
                    type="button"
                    :aria-label="`Delete invoice ${invoice.invoice_number}`"
                    class="ocr-focus-ring rounded-md px-2 py-1 text-xs font-medium text-red-700 hover:bg-red-50 dark:text-red-300 dark:hover:bg-red-950/50"
                    @click="requestRowDelete(invoice.id)"
                  >
                    Delete
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- Accessible Detail Drawer with OcrSourceViewer -->
    <Teleport to="body">
      <div
        v-if="drawerOpen && selectedInvoice"
        class="fixed inset-0 z-50 flex justify-end"
      >
        <div
          class="fixed inset-0 bg-slate-950/55"
          aria-hidden="true"
          @click="closeDrawer(true)"
        />

        <div
          ref="drawerEl"
          role="dialog"
          aria-modal="true"
          aria-labelledby="record-drawer-title"
          tabindex="-1"
          class="relative z-10 flex h-full w-full max-w-3xl flex-col overflow-hidden border-l border-(--demo-border) bg-(--demo-surface) shadow-2xl outline-none"
        >
          <header class="flex items-start justify-between gap-4 border-b border-(--demo-border) bg-(--demo-surface-inset) px-6 py-4">
            <div class="min-w-0">
              <p class="text-xs font-medium text-teal-800 dark:text-teal-300">
                Invoice provenance inspector
              </p>
              <h2
                id="record-drawer-title"
                class="mt-0.5 truncate font-mono text-lg font-semibold text-slate-900 dark:text-slate-50"
              >
                {{ selectedInvoice.invoice_number }}
              </h2>
              <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
                {{ selectedInvoice.vendor?.name ?? 'Unassigned vendor' }} ·
                {{ formatMoney(selectedInvoice.total_amount, selectedInvoice.currency) }}
              </p>
            </div>

            <button
              type="button"
              aria-label="Close detail drawer"
              class="ocr-focus-ring inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md border border-(--demo-control-border) bg-(--demo-surface) text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
              @click="closeDrawer(true)"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M18 6 6 18" />
                <path d="m6 6 12 12" />
              </svg>
            </button>
          </header>

          <div class="flex-1 overflow-y-auto overscroll-contain px-6 py-5">
            <div v-if="isLoadingDetail" role="status" class="mb-4 text-xs font-medium text-slate-600 dark:text-slate-300">
              Refreshing invoice provenance details...
            </div>

            <div
              v-if="detailError"
              role="alert"
              class="mb-4 rounded-lg border border-red-300 bg-red-50 px-3.5 py-2.5 text-xs text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
            >
              {{ detailError }}
            </div>

            <!-- Metadata Summary -->
            <dl class="grid grid-cols-2 gap-3 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-4 text-xs sm:grid-cols-4">
              <div>
                <dt class="text-slate-600 dark:text-slate-400">Issued</dt>
                <dd class="mt-0.5 font-medium tabular-nums text-slate-900 dark:text-slate-100">
                  {{ formatDate(selectedInvoice.issued_at) }}
                </dd>
              </div>
              <div>
                <dt class="text-slate-600 dark:text-slate-400">Due</dt>
                <dd class="mt-0.5 font-medium tabular-nums text-slate-900 dark:text-slate-100">
                  {{ formatDate(selectedInvoice.due_at) }}
                </dd>
              </div>
              <div>
                <dt class="text-slate-600 dark:text-slate-400">Subtotal</dt>
                <dd class="mt-0.5 font-medium tabular-nums text-slate-900 dark:text-slate-100">
                  {{ formatMoney(selectedInvoice.subtotal, selectedInvoice.currency) }}
                </dd>
              </div>
              <div>
                <dt class="text-slate-600 dark:text-slate-400">Tax</dt>
                <dd class="mt-0.5 font-medium tabular-nums text-slate-900 dark:text-slate-100">
                  {{ formatMoney(selectedInvoice.tax_amount, selectedInvoice.currency) }}
                </dd>
              </div>
            </dl>

            <p
              v-if="chainOfCustodyHash"
              class="mt-2 flex min-w-0 items-center gap-2 text-[11px] text-slate-600 dark:text-slate-400"
            >
              <span class="shrink-0 font-medium">Chain of custody</span>
              <code
                class="truncate font-mono text-[11px] text-slate-700 dark:text-slate-300"
                :title="chainOfCustodyHash"
              >
                {{ chainOfCustodyHash }}
              </code>
            </p>

            <!-- Click-to-verify Provenance + OcrSourceViewer -->
            <div class="mt-5 grid grid-cols-1 gap-4 lg:grid-cols-12">
              <div class="flex flex-col gap-2 lg:col-span-5">
                <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-50">
                  Click field to verify source
                </h3>

                <div
                  v-if="provenanceEntries.length === 0"
                  class="rounded-lg border border-dashed border-(--demo-border) bg-(--demo-surface-inset) p-4 text-xs text-slate-600 dark:text-slate-300"
                >
                  No OCR provenance coordinates were stored on this seeded record. Commit a mapped invoice in the Importer to capture clickable bounding boxes.
                </div>

                <ul v-else class="flex flex-col gap-1.5">
                  <li v-for="item in provenanceEntries" :key="item.field">
                    <button
                      type="button"
                      :aria-pressed="activeProvenanceField === item.field"
                      class="ocr-focus-ring flex w-full flex-col gap-1 rounded-lg border px-3 py-2 text-left text-xs transition-colors"
                      :class="
                        activeProvenanceField === item.field
                          ? 'border-teal-700 bg-teal-50/70 dark:border-teal-400 dark:bg-teal-950/60'
                          : 'border-(--demo-control-border) bg-(--demo-surface-inset) hover:bg-(--demo-surface)'
                      "
                      @click="activeProvenanceField = item.field"
                    >
                      <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold text-slate-900 dark:text-slate-50">
                          {{ item.label }}
                        </span>
                        <span
                          v-if="item.entry.source"
                          class="rounded bg-slate-200/80 px-1.5 py-0.5 text-[10px] font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300"
                        >
                          {{ item.entry.source }}
                        </span>
                      </div>
                      <p class="truncate font-mono text-[11px] text-slate-700 dark:text-slate-300">
                        {{ item.entry.raw_text || '(empty)' }}
                      </p>
                      <p
                        v-if="item.meta"
                        class="text-[10px] tabular-nums text-slate-600 dark:text-slate-400"
                      >
                        {{ item.meta }}
                      </p>
                    </button>
                  </li>
                </ul>
              </div>

              <div class="min-w-0 lg:col-span-7">
                <OcrSourceViewer
                  :preview-url="activePreviewUrl"
                  :provenance="drawerProvenance"
                  :active-field="activeProvenanceField"
                  :alt-text="`Source scan for invoice ${selectedInvoice.invoice_number}`"
                />
              </div>
            </div>

            <!-- Line Items & Tags -->
            <div v-if="(selectedInvoice.items?.length ?? 0) > 0" class="mt-5">
              <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-50">
                Line items
              </h3>
              <div class="mt-2 overflow-x-auto rounded-lg border border-(--demo-border)">
                <table class="w-full border-collapse text-left text-xs">
                  <thead class="border-b border-(--demo-border) bg-(--demo-surface-inset) font-semibold text-slate-700 dark:text-slate-300">
                    <tr>
                      <th scope="col" class="px-3 py-2">Description</th>
                      <th scope="col" class="px-3 py-2 text-right">Qty</th>
                      <th scope="col" class="px-3 py-2 text-right">Unit price</th>
                      <th scope="col" class="px-3 py-2 text-right">Total</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-(--demo-border)">
                    <tr v-for="(row, idx) in selectedInvoice.items ?? []" :key="row.id ?? idx">
                      <td class="px-3 py-2 text-slate-800 dark:text-slate-100">{{ row.description }}</td>
                      <td class="px-3 py-2 text-right tabular-nums text-slate-700 dark:text-slate-300">{{ row.quantity }}</td>
                      <td class="px-3 py-2 text-right tabular-nums text-slate-700 dark:text-slate-300">
                        {{ formatMoney(row.unit_price, selectedInvoice.currency) }}
                      </td>
                      <td class="px-3 py-2 text-right font-semibold tabular-nums text-slate-900 dark:text-slate-50">
                        {{ formatMoney(row.line_total, selectedInvoice.currency) }}
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>

            <div v-if="(selectedInvoice.tags?.length ?? 0) > 0" class="mt-4 flex flex-wrap items-center gap-1.5">
              <span
                v-for="tag in selectedInvoice.tags ?? []"
                :key="tag.id"
                class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-[11px] font-medium text-slate-700 dark:text-slate-200"
              >
                {{ tag.name }}
              </span>
            </div>
          </div>

          <footer class="flex flex-wrap items-center justify-between gap-2 border-t border-(--demo-border) bg-(--demo-surface-inset) px-6 py-3">
            <div class="flex flex-wrap items-center gap-2">
              <template v-if="confirmingDrawerDelete">
                <button
                  ref="drawerDeleteConfirm"
                  type="button"
                  :disabled="deletingId === selectedInvoice.id"
                  :aria-label="`Confirm delete invoice ${selectedInvoice.invoice_number}`"
                  class="ocr-focus-ring rounded-lg bg-red-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-red-800 disabled:opacity-60"
                  @click="handleDeleteInvoice(selectedInvoice)"
                >
                  {{ deletingId === selectedInvoice.id ? 'Deleting...' : 'Confirm delete' }}
                </button>
                <button
                  type="button"
                  :disabled="deletingId === selectedInvoice.id"
                  class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 disabled:opacity-60 dark:text-slate-200 dark:hover:bg-slate-800"
                  @click="cancelDrawerDelete"
                >
                  Cancel
                </button>
              </template>
              <button
                v-else
                ref="drawerDeleteTrigger"
                type="button"
                :disabled="deletingId === selectedInvoice.id"
                class="ocr-focus-ring rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-medium text-red-800 hover:bg-red-50 disabled:opacity-60 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
                @click="requestDrawerDelete"
              >
                Delete invoice
              </button>
            </div>
            <button
              type="button"
              class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3.5 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="closeDrawer(true)"
            >
              Close
            </button>
          </footer>
        </div>
      </div>
    </Teleport>
  </div>
</template>
