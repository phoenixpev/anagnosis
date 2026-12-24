<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import {
  LOCALITY_META,
  getDriverLabel,
  getDriverLocality,
  type DemoPageProps,
} from '@/types/demo'

defineOptions({ layout: DemoLayout })

const page = usePage<DemoPageProps>()

const demoState = computed(() => page.props.demoState)
const capabilities = computed(() => page.props.capabilities)

const driverLabel = computed(() => getDriverLabel(demoState.value.ocrDriver))
const driverLocalityMeta = computed(
  () => LOCALITY_META[getDriverLocality(demoState.value.ocrDriver)],
)

const activeAiProvider = computed(() => {
  const key = demoState.value.aiProvider
  if (key === null) {
    return null
  }
  return demoState.value.availableAiProviders.find((item) => item.key === key) ?? null
})

const aiStatusText = computed(() => {
  if (demoState.value.aiProvider === null) {
    return 'Off — Zero Egress'
  }
  return activeAiProvider.value?.label ?? demoState.value.aiProvider
})

const aiLocalityMeta = computed(() => {
  if (demoState.value.aiProvider === null) {
    return LOCALITY_META.browser
  }
  const locality = activeAiProvider.value?.locality ?? 'external'
  return LOCALITY_META[locality]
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
            Wave 0 shell
          </span>
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Workspace A demonstrates Tier 1 ephemeral scanning with zero database tables required.
          Upload, pre-processing sliders, canvas redaction, and split-view proofreading wire in Phase 1.
        </p>
      </div>

      <Link
        href="/playground"
        class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
      >
        Inspect capabilities
      </Link>
    </header>

    <!-- Live Runtime Summary Strip -->
    <section
      aria-label="Active scan configuration"
      class="demo-workspace-surface grid grid-cols-1 divide-y divide-(--demo-border) sm:grid-cols-3 sm:divide-x sm:divide-y-0"
    >
      <div class="px-5 py-4">
        <p class="text-xs font-medium text-slate-600 dark:text-slate-400">
          Active OCR driver
        </p>
        <div class="mt-1.5 flex flex-wrap items-center gap-2">
          <span class="text-sm font-semibold text-slate-900 dark:text-slate-50">
            {{ driverLabel }}
          </span>
          <span
            class="rounded px-1.5 py-0.5 text-[11px] font-medium"
            :class="driverLocalityMeta.badgeClass"
          >
            {{ driverLocalityMeta.label }}
          </span>
        </div>
        <p class="mt-1 font-mono text-xs text-slate-600 dark:text-slate-400">
          profile: {{ capabilities.defaultProfile }}
        </p>
      </div>

      <div class="px-5 py-4">
        <p class="text-xs font-medium text-slate-600 dark:text-slate-400">
          AI assistance
        </p>
        <div class="mt-1.5 flex flex-wrap items-center gap-2">
          <span class="text-sm font-semibold text-slate-900 dark:text-slate-50">
            {{ aiStatusText }}
          </span>
          <span
            class="rounded px-1.5 py-0.5 text-[11px] font-medium"
            :class="aiLocalityMeta.badgeClass"
          >
            {{ demoState.aiProvider === null ? 'Local only' : aiLocalityMeta.label }}
          </span>
        </div>
        <p
          v-if="activeAiProvider?.requiresConsent"
          class="mt-1 text-xs font-medium text-amber-800 dark:text-amber-300"
        >
          Explicit consent modal gates outbound requests.
        </p>
        <p v-else class="mt-1 text-xs text-slate-600 dark:text-slate-400">
          Zero outbound network requests leave this session.
        </p>
      </div>

      <div class="px-5 py-4">
        <p class="text-xs font-medium text-slate-600 dark:text-slate-400">
          Synthetic sample library
        </p>
        <div class="mt-1.5 flex items-baseline gap-2">
          <span class="text-sm font-semibold tabular-nums text-slate-900 dark:text-slate-50">
            {{ demoState.sampleCount }} documents
          </span>
        </div>
        <p class="mt-1 text-xs text-slate-600 dark:text-slate-400">
          Generated locally with synthetic content only.
        </p>
      </div>
    </section>

    <!-- Sample Catalog -->
    <section aria-labelledby="sample-catalog-heading" class="flex flex-col gap-4">
      <div class="flex flex-wrap items-end justify-between gap-2">
        <div>
          <h2
            id="sample-catalog-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Sample catalog
          </h2>
          <p class="mt-0.5 text-sm text-slate-600 dark:text-slate-300">
            Paired fixtures ready for local OCR verification once Phase 1 connects the scanner UI.
          </p>
        </div>
        <span class="rounded-md border border-dashed border-teal-700/60 bg-teal-50 px-2.5 py-1 text-xs font-medium text-teal-900 dark:border-teal-400/60 dark:bg-teal-950/60 dark:text-teal-200">
          Interactive OCR wires in Phase 1
        </span>
      </div>

      <div
        v-if="demoState.samples.length === 0"
        class="demo-workspace-surface px-6 py-10 text-center"
      >
        <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
          No synthetic samples loaded yet
        </h3>
        <p class="mx-auto mt-1.5 max-w-md text-sm text-slate-600 dark:text-slate-300">
          Generate the local sample library and paired JSON fixtures by running the sample generator command.
        </p>
        <code class="mt-3 inline-block rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-3 py-1.5 font-mono text-xs text-slate-800 dark:text-slate-200">
          php demo/artisan demo:generate-samples
        </code>
      </div>

      <ul
        v-else
        class="grid grid-cols-1 gap-3.5 sm:grid-cols-2 xl:grid-cols-3"
      >
        <li
          v-for="sample in demoState.samples"
          :key="sample.id"
          class="demo-workspace-surface flex flex-col justify-between gap-3 p-4"
        >
          <div>
            <div class="flex items-start justify-between gap-2">
              <span class="rounded bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-200">
                {{ sample.category }}
              </span>
              <span class="font-mono text-[11px] text-slate-600 dark:text-slate-400">
                {{ sample.mimeType }}
              </span>
            </div>

            <h3 class="mt-2.5 text-sm font-semibold text-slate-900 dark:text-slate-50">
              {{ sample.title }}
            </h3>
            <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
              {{ sample.description }}
            </p>
          </div>

          <div class="flex items-center justify-between gap-2 border-t border-(--demo-border) pt-2.5">
            <span class="truncate font-mono text-[11px] text-slate-600 dark:text-slate-400">
              {{ sample.filename }}
            </span>
            <span class="shrink-0 text-[11px] font-medium text-slate-600 dark:text-slate-400">
              Phase 1
            </span>
          </div>
        </li>
      </ul>
    </section>
  </div>
</template>
