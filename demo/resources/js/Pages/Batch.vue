<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import DemoLayout from '@/Layouts/DemoLayout.vue'

defineOptions({ layout: DemoLayout })

interface QueueLane {
  id: string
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
            Wave 0 shell
          </span>
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Multi-file batch ingestion, reviewer heartbeats, optimistic version-lock conflict recovery, and keyboard triage wire in Phase 2 (v1.1).
        </p>
      </div>

      <Link
        href="/quick-scan"
        class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
      >
        Back to quick scan
      </Link>
    </header>

    <section aria-labelledby="batch-lanes-heading" class="flex flex-col gap-3">
      <h2
        id="batch-lanes-heading"
        class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
      >
        Queue states
      </h2>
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
                0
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

    <section class="demo-workspace-surface px-6 py-8 text-center">
      <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
        No active batches queued
      </h2>
      <p class="mx-auto mt-1.5 max-w-md text-xs leading-relaxed text-slate-600 dark:text-slate-300">
        Phase 2 activates the interactive batch inbox with reviewer notes, duplex collation, and Approve &amp; Next shortcuts.
      </p>
    </section>
  </div>
</template>
