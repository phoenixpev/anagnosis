<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoPageProps } from '@/types/demo'

defineOptions({ layout: DemoLayout })

interface PipelineStage {
  step: number
  title: string
  description: string
}

const MAPPING_STAGES: readonly PipelineStage[] = [
  {
    step: 1,
    title: 'Allowlisted field parse',
    description: 'Unknown keys are stripped before typed field parsers convert raw OCR spans into normalized values.',
  },
  {
    step: 2,
    title: 'Scoped relation resolution',
    description: 'Foreign-key lookups run identically during autocomplete search and server validation rules.',
  },
  {
    step: 3,
    title: 'Hard errors vs soft warnings',
    description: 'Unparseable dates or duplicates block saving; math mismatches surface as amber warnings requiring acknowledgement.',
  },
  {
    step: 4,
    title: 'Transactional commit & undo',
    description: 'Saves execute inside a database transaction with provenance coordinates and a time-limited undo token.',
  },
]

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)
</script>

<template>
  <Head title="Importer" />

  <div class="flex flex-col gap-6">
    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-(--demo-border) pb-5">
      <div class="max-w-2xl">
        <div class="flex flex-wrap items-center gap-2.5">
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            Structured model importer
          </h1>
          <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
            Wave 0 shell
          </span>
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Workspace C demonstrates Tier 3 model mapping with two-phase backend validation, Precognition dry-runs,
          and provenance tracking. Interactive mapping wires in Phase 1.
        </p>
      </div>

      <Link
        href="/records"
        class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
      >
        Open records view
      </Link>
    </header>

    <section aria-labelledby="mapping-flow-heading" class="flex flex-col gap-3">
      <h2
        id="mapping-flow-heading"
        class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
      >
        Validation &amp; commit sequence
      </h2>
      <ol class="grid grid-cols-1 gap-3.5 md:grid-cols-2">
        <li
          v-for="stage in MAPPING_STAGES"
          :key="stage.step"
          class="demo-workspace-surface p-4"
        >
          <p class="text-xs font-semibold tabular-nums text-teal-800 dark:text-teal-300">
            Stage {{ stage.step }}
          </p>
          <h3 class="mt-1 text-sm font-semibold text-slate-900 dark:text-slate-50">
            {{ stage.title }}
          </h3>
          <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
            {{ stage.description }}
          </p>
        </li>
      </ol>
    </section>

    <section aria-label="Severity cues" class="demo-workspace-surface flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
      <div class="flex flex-wrap items-center gap-2.5 text-xs">
        <span class="ocr-severity-error rounded-md px-2.5 py-1 font-semibold">
          Hard error — blocks commit
        </span>
        <span class="ocr-severity-warning rounded-md px-2.5 py-1 font-semibold">
          Soft warning — acknowledge to save
        </span>
      </div>
      <p class="text-xs text-slate-600 dark:text-slate-400 tabular-nums">
        {{ demoState.sampleCount }} synthetic samples available for Phase 1 testing.
      </p>
    </section>
  </div>
</template>
