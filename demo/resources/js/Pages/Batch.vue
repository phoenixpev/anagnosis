<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { isAbortError, ocrFetch } from '@phoenixpev/anagnosis'
import type { OcrBatchSummary, OcrExtractionItem } from '@phoenixpev/anagnosis'
import { OcrBatchInbox } from '@phoenixpev/anagnosis/components'
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'

defineOptions({ layout: DemoLayout })

interface QueueLane {
  id: OcrBatchSummary['status']
  label: string
  description: string
}

const QUEUE_LANES: readonly QueueLane[] = [
  {
    id: 'pending',
    label: 'Pending',
    description: 'Queued uploads awaiting OCR worker execution.',
  },
  {
    id: 'processing',
    label: 'Processing',
    description: 'Active page streaming with per-page progress updates.',
  },
  {
    id: 'ready_for_review',
    label: 'Ready for review',
    description: 'Draft extractions locked per reviewer with optimistic concurrency checks.',
  },
  {
    id: 'completed',
    label: 'Completed',
    description: 'Approved records committed inside database transactions.',
  },
]

const {
  batches = [],
  activeBatchId = null,
  extractions = [],
} = defineProps<{
  batches?: OcrBatchSummary[]
  activeBatchId?: string | null
  extractions?: OcrExtractionItem[]
}>()

function resolveSelectedBatchId(
  list: readonly OcrBatchSummary[],
  preferredId: string | null,
): string | null {
  if (preferredId !== null && list.some((batch) => batch.id === preferredId)) {
    return preferredId
  }
  return list[0]?.id ?? null
}

const localBatches = ref<OcrBatchSummary[]>([...batches])
const localExtractions = ref<OcrExtractionItem[]>([...extractions])
const selectedBatchId = shallowRef<string | null>(
  resolveSelectedBatchId(batches, activeBatchId),
)
const isSeeding = shallowRef(false)
const seedError = shallowRef<string | null>(null)
const statusMessage = shallowRef<string | null>(null)

let seedAbortController: AbortController | null = null

watch(
  () => batches,
  (next) => {
    localBatches.value = [...next]
    if (
      selectedBatchId.value === null ||
      !next.some((batch) => batch.id === selectedBatchId.value)
    ) {
      selectedBatchId.value = resolveSelectedBatchId(next, activeBatchId)
    }
  },
)

watch(
  () => activeBatchId,
  (nextId) => {
    if (nextId !== null && localBatches.value.some((batch) => batch.id === nextId)) {
      selectedBatchId.value = nextId
    }
  },
)

watch(
  () => extractions,
  (next) => {
    localExtractions.value = [...next]
  },
)

const laneCounts = computed<Record<QueueLane['id'], number>>(() => {
  const counts: Record<QueueLane['id'], number> = {
    pending: 0,
    processing: 0,
    ready_for_review: 0,
    completed: 0,
    failed: 0,
  }
  for (const batch of localBatches.value) {
    if (batch.status === 'pending') counts.pending += 1
    else if (batch.status === 'processing') counts.processing += 1
    else if (batch.status === 'ready_for_review') counts.ready_for_review += 1
    else if (batch.status === 'completed') counts.completed += 1
    else if (batch.status === 'failed') counts.failed += 1
  }
  return counts
})

const activeBatch = computed<OcrBatchSummary | null>(() => {
  const id = selectedBatchId.value
  if (id === null) {
    return null
  }
  return localBatches.value.find((batch) => batch.id === id) ?? null
})

const activeBatchExtractions = computed<OcrExtractionItem[] | undefined>(() => {
  const id = selectedBatchId.value
  if (id === null) {
    return undefined
  }
  const matches = localExtractions.value.filter((item) => item.batch_id === id)
  return matches.length > 0 ? matches : undefined
})

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isBatchSummary(value: unknown): value is OcrBatchSummary {
  if (!isPlainRecord(value)) {
    return false
  }
  return typeof value['id'] === 'string' && typeof value['status'] === 'string'
}

function isExtractionList(value: unknown): value is OcrExtractionItem[] {
  return Array.isArray(value) && value.every((entry) => isPlainRecord(entry) && typeof entry['id'] === 'string')
}

function batchStatusClass(status: OcrBatchSummary['status']): string {
  if (status === 'completed') return 'ocr-confidence-high'
  if (status === 'failed') return 'ocr-severity-error'
  if (status === 'ready_for_review') return 'ocr-confidence-medium'
  return 'bg-slate-200/80 text-slate-800 dark:bg-slate-800 dark:text-slate-200'
}

function batchStatusLabel(status: OcrBatchSummary['status']): string {
  if (status === 'ready_for_review') return 'Ready for review'
  if (status === 'completed') return 'Completed'
  if (status === 'processing') return 'Processing'
  if (status === 'failed') return 'Failed'
  return 'Pending'
}

function selectBatch(batchId: string): void {
  selectedBatchId.value = batchId
  statusMessage.value = `Opened batch ${batchId}.`
}

function handleBatchCompleted(completed: OcrBatchSummary): void {
  const index = localBatches.value.findIndex((item) => item.id === completed.id)
  if (index >= 0) {
    const next = [...localBatches.value]
    next[index] = completed
    localBatches.value = next
  }
  statusMessage.value = `Batch ${completed.id} completed.`
}

function handleExtractionSelected(extraction: OcrExtractionItem): void {
  const label = extraction.original_filename ?? extraction.id
  statusMessage.value = `Reviewing ${label}.`
}

function mergeExtractions(incoming: readonly OcrExtractionItem[]): void {
  if (incoming.length === 0) {
    return
  }
  const byId = new Map<string, OcrExtractionItem>()
  for (const item of localExtractions.value) {
    byId.set(item.id, item)
  }
  for (const item of incoming) {
    byId.set(item.id, item)
  }
  localExtractions.value = Array.from(byId.values())
}

async function handleSeedSampleBatch(): Promise<void> {
  if (isSeeding.value) {
    return
  }

  seedAbortController?.abort()
  const controller = new AbortController()
  seedAbortController = controller

  isSeeding.value = true
  seedError.value = null
  statusMessage.value = 'Creating sample batch (3 docs)...'

  try {
    const response = await ocrFetch('/demo/batches/seed-sample', {
      method: 'POST',
      signal: controller.signal,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({}),
    })

    if (controller.signal.aborted) {
      return
    }

    const contentType = response.headers.get('content-type') ?? ''
    if (contentType.includes('json')) {
      const payload: unknown = await response.json()
      if (isPlainRecord(payload)) {
        const createdBatch = isBatchSummary(payload['batch'])
          ? payload['batch']
          : isBatchSummary(payload)
            ? payload
            : null

        const createdExtractions = isExtractionList(payload['extractions'])
          ? payload['extractions']
          : []

        if (createdExtractions.length > 0) {
          mergeExtractions(createdExtractions)
        }

        if (createdBatch !== null) {
          const withoutDuplicate = localBatches.value.filter((item) => item.id !== createdBatch.id)
          localBatches.value = [createdBatch, ...withoutDuplicate]
          selectedBatchId.value = createdBatch.id
          statusMessage.value = `Created sample batch ${createdBatch.id} (${createdBatch.total_files} docs).`
        } else if (typeof payload['batch_id'] === 'string') {
          selectedBatchId.value = payload['batch_id']
          statusMessage.value = `Created sample batch ${payload['batch_id']}.`
        } else {
          statusMessage.value = 'Sample batch created.'
        }
      }
    } else {
      statusMessage.value = 'Sample batch created.'
    }

    router.reload({ only: ['batches', 'extractions'] })
  } catch (cause) {
    if (isAbortError(cause)) {
      return
    }
    seedError.value =
      cause instanceof Error ? cause.message : 'Unable to create sample batch. Try again.'
    statusMessage.value = null
  } finally {
    if (seedAbortController === controller) {
      seedAbortController = null
      isSeeding.value = false
    }
  }
}

onBeforeUnmount(() => {
  seedAbortController?.abort()
  seedAbortController = null
})
</script>

<template>
  <Head title="Batch queue" />

  <div class="flex flex-col gap-6">
    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-(--demo-border) pb-5">
      <div class="max-w-2xl">
        <div class="flex flex-wrap items-center gap-2.5">
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            Batch review queue
          </h1>
          <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
            Workspace E · v1.1
          </span>
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Multi-file batch ingestion, reviewer heartbeats, optimistic version-lock conflict recovery, and keyboard triage (J/K/A).
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <button
          type="button"
          :disabled="isSeeding"
          :aria-busy="isSeeding"
          class="ocr-focus-ring inline-flex items-center rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
          @click="handleSeedSampleBatch"
        >
          {{ isSeeding ? 'Creating sample batch...' : 'Create sample batch (3 docs)' }}
        </button>
        <Link
          href="/quick-scan"
          class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
        >
          Back to quick scan
        </Link>
      </div>
    </header>

    <!-- Live Status & Error Region -->
    <div aria-live="polite" class="flex flex-col gap-2">
      <div
        v-if="seedError"
        role="alert"
        class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-sm text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
      >
        <span>{{ seedError }}</span>
        <div class="flex items-center gap-2">
          <button
            type="button"
            class="ocr-focus-ring rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
            @click="handleSeedSampleBatch"
          >
            Retry
          </button>
          <button
            type="button"
            class="ocr-focus-ring rounded px-2 py-0.5 text-xs font-medium underline underline-offset-2"
            @click="seedError = null"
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
      </p>
    </div>

    <!-- Queue State Counters -->
    <section aria-labelledby="batch-lanes-heading" class="flex flex-col gap-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2
          id="batch-lanes-heading"
          class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
        >
          Queue states
        </h2>
        <span
          v-if="laneCounts.failed > 0"
          class="ocr-severity-error inline-flex items-center rounded px-2 py-0.5 text-xs font-medium tabular-nums"
        >
          Failed: {{ laneCounts.failed }}
        </span>
      </div>
      <ul class="grid grid-cols-1 gap-3.5 sm:grid-cols-2 lg:grid-cols-4">
        <li
          v-for="lane in QUEUE_LANES"
          :key="lane.id"
          class="demo-workspace-surface flex flex-col justify-between gap-3 p-4"
        >
          <div>
            <div class="flex items-center justify-between gap-2">
              <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-50">
                {{ lane.label }}
              </h3>
              <span class="rounded bg-slate-100 px-1.5 py-0.5 text-xs font-medium tabular-nums text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                {{ laneCounts[lane.id] }}
              </span>
            </div>
            <p class="mt-1.5 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
              {{ lane.description }}
            </p>
          </div>
          <p class="font-mono text-[11px] text-slate-600 dark:text-slate-400">
            {{ lane.id }}
          </p>
        </li>
      </ul>
    </section>

    <!-- Empty State -->
    <section
      v-if="localBatches.length === 0"
      class="demo-workspace-surface px-6 py-10 text-center"
    >
      <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
        No active batches queued
      </h2>
      <p class="mx-auto mt-1.5 max-w-md text-xs leading-relaxed text-slate-600 dark:text-slate-300">
        Seed a three-document sample batch to explore multi-file review tabs, reviewer notes, version-lock conflict recovery, and Approve &amp; Next shortcuts.
      </p>
      <div class="mt-4">
        <button
          type="button"
          :disabled="isSeeding"
          :aria-busy="isSeeding"
          class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3.5 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
          @click="handleSeedSampleBatch"
        >
          {{ isSeeding ? 'Creating sample batch...' : 'Create sample batch (3 docs)' }}
        </button>
      </div>
    </section>

    <!-- Batch Selector + Interactive Review Inbox -->
    <div v-else class="grid grid-cols-1 gap-5 lg:grid-cols-12">
      <section aria-labelledby="batch-selector-heading" class="flex flex-col gap-3 lg:col-span-4">
        <div class="flex items-center justify-between gap-2">
          <h2
            id="batch-selector-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Batches
          </h2>
          <span class="text-xs font-medium tabular-nums text-slate-600 dark:text-slate-400">
            {{ localBatches.length }} total
          </span>
        </div>

        <ul aria-label="Available batches" class="flex flex-col gap-2.5">
          <li v-for="batch in localBatches" :key="batch.id">
            <button
              type="button"
              :aria-current="batch.id === selectedBatchId ? 'true' : undefined"
              class="ocr-focus-ring flex w-full flex-col gap-2 rounded-lg border p-3.5 text-left transition-colors"
              :class="
                batch.id === selectedBatchId
                  ? 'border-teal-700 bg-teal-50/70 dark:border-teal-400 dark:bg-teal-950/50'
                  : 'border-(--demo-control-border) bg-(--demo-surface) hover:border-(--demo-accent) hover:bg-(--demo-surface-inset)'
              "
              @click="selectBatch(batch.id)"
            >
              <div class="flex w-full flex-wrap items-center justify-between gap-2">
                <span class="truncate font-mono text-xs font-semibold text-slate-900 dark:text-slate-50">
                  {{ batch.id }}
                </span>
                <span
                  class="rounded px-1.5 py-0.5 text-[11px] font-medium"
                  :class="batchStatusClass(batch.status)"
                >
                  {{ batchStatusLabel(batch.status) }}
                </span>
              </div>

              <dl class="flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-slate-600 dark:text-slate-300">
                <div>
                  <dt class="inline font-medium">Files:</dt>
                  <dd class="ml-1 inline tabular-nums text-slate-900 dark:text-slate-100">
                    {{ batch.processed_files }} / {{ batch.total_files }}
                  </dd>
                </div>
                <div v-if="batch.failed_files > 0">
                  <dt class="inline font-medium">Failed:</dt>
                  <dd class="ml-1 inline tabular-nums font-semibold text-red-700 dark:text-red-300">
                    {{ batch.failed_files }}
                  </dd>
                </div>
                <div v-if="batch.target_key">
                  <dt class="inline font-medium">Target:</dt>
                  <dd class="ml-1 inline font-mono text-slate-900 dark:text-slate-100">
                    {{ batch.target_key }}
                  </dd>
                </div>
              </dl>
            </button>
          </li>
        </ul>
      </section>

      <div class="min-w-0 lg:col-span-8">
        <OcrBatchInbox
          v-if="activeBatch"
          :key="activeBatch.id"
          :batch-id="activeBatch.id"
          :target-key="activeBatch.target_key"
          :initial-batch="activeBatch"
          :initial-extractions="activeBatchExtractions"
          @batch-completed="handleBatchCompleted"
          @extraction-selected="handleExtractionSelected"
        />
      </div>
    </div>
  </div>
</template>
