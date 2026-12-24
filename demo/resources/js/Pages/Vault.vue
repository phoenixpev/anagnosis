<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import { getDriverLabel, type DemoPageProps } from '@/types/demo'

defineOptions({ layout: DemoLayout })

interface VaultCapability {
  id: string
  title: string
  detail: string
  phase: string
}

const VAULT_CAPABILITIES: readonly VaultCapability[] = [
  {
    id: 'normalized-zones',
    title: 'Normalized zone definitions',
    detail: 'Resolution-independent coordinates [0.0–1.0] for anchors, negative anchors, fields, repeating groups, and margin masks.',
    phase: 'Phase 1',
  },
  {
    id: 'offline-matching',
    title: 'Deterministic offline matcher',
    detail: 'Scores text anchors, layout geometry, and visual dHash with 0.85 auto-apply and 0.60 suggestion thresholds.',
    phase: 'Phase 1',
  },
  {
    id: 'auto-redaction',
    title: 'Auto-redaction & PII guard',
    detail: 'Flags PII used inside anchor zones and strips marked redaction rectangles before exports or optional AI calls.',
    phase: 'Phase 1',
  },
  {
    id: 'variants-simulator',
    title: 'Variants & dry-run impact simulator',
    detail: 'Tests layout edits against stored anonymized regression snapshots before activating updated templates.',
    phase: 'Phase 2',
  },
]

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)
const pdfSamples = computed(() =>
  demoState.value.samples.filter((item) => item.mimeType === 'application/pdf'),
)
</script>

<template>
  <Head title="Vault" />

  <div class="flex flex-col gap-6">
    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-(--demo-border) pb-5">
      <div class="max-w-2xl">
        <div class="flex flex-wrap items-center gap-2.5">
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            Vault &amp; templates
          </h1>
          <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
            Wave 0 shell
          </span>
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Workspace B showcases Tier 2 reusable document templates, shift-aligned extraction, and local redaction masks.
          Interactive template authoring wires in Phase 1 using <code class="font-mono text-xs">{{ getDriverLabel(demoState.ocrDriver) }}</code>.
        </p>
      </div>

      <Link
        href="/quick-scan"
        class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
      >
        View sample catalog
      </Link>
    </header>

    <section aria-labelledby="vault-empty-heading" class="demo-workspace-surface px-6 py-8">
      <h2
        id="vault-empty-heading"
        class="text-base font-semibold text-slate-900 dark:text-slate-50"
      >
        No saved templates in this workspace yet
      </h2>
      <p class="mt-1.5 max-w-xl text-sm text-slate-600 dark:text-slate-300">
        Template creation, JSON pack import/export, and the match confidence banner connect in Phase 1.
        Currently <span class="font-medium tabular-nums">{{ pdfSamples.length }}</span> PDF sample
        {{ pdfSamples.length === 1 ? 'file is' : 'files are' }} staged for layout template verification.
      </p>
    </section>

    <section aria-labelledby="vault-roadmap-heading" class="flex flex-col gap-3">
      <h2
        id="vault-roadmap-heading"
        class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
      >
        Planned Tier 2 capabilities
      </h2>
      <ul class="demo-workspace-surface divide-y divide-(--demo-border)">
        <li
          v-for="item in VAULT_CAPABILITIES"
          :key="item.id"
          class="flex flex-col justify-between gap-2 px-5 py-4 sm:flex-row sm:items-start"
        >
          <div class="max-w-2xl">
            <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-50">
              {{ item.title }}
            </h3>
            <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
              {{ item.detail }}
            </p>
          </div>
          <span class="w-fit shrink-0 rounded bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
            {{ item.phase }}
          </span>
        </li>
      </ul>
    </section>
  </div>
</template>
