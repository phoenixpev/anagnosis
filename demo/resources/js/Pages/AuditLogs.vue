<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import { LOCALITY_META, type DemoPageProps } from '@/types/demo'

defineOptions({ layout: DemoLayout })

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)

const activeAiProvider = computed(() => {
  const key = demoState.value.aiProvider
  if (key === null) {
    return null
  }
  return demoState.value.availableAiProviders.find((item) => item.key === key) ?? null
})
</script>

<template>
  <Head title="Audit logs" />

  <div class="flex flex-col gap-6">
    <header class="border-b border-(--demo-border) pb-5">
      <div class="flex flex-wrap items-center gap-2.5">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
          Privacy &amp; AI audit logs
        </h1>
        <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
          Wave 0 shell
        </span>
      </div>
      <p class="mt-1.5 max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-300">
        Tier 4 records an append-only ledger of OCR scans, redactions, AI calls, locality values, and SHA-256 consent policy hashes.
        Live event ingestion connects in Phase 1.
      </p>
    </header>

    <!-- Current Privacy Posture -->
    <section
      aria-label="Current privacy posture"
      class="demo-workspace-surface flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between"
    >
      <div class="flex flex-wrap items-center gap-2.5 text-xs">
        <span class="font-medium text-slate-700 dark:text-slate-300">Current egress posture:</span>
        <span
          v-if="demoState.aiProvider === null"
          class="ocr-locality-browser rounded-md px-2 py-0.5 font-semibold"
        >
          AI Off — Zero Egress
        </span>
        <template v-else>
          <span
            class="rounded-md px-2 py-0.5 font-semibold"
            :class="LOCALITY_META[activeAiProvider?.locality ?? 'external'].badgeClass"
          >
            {{ activeAiProvider?.label ?? demoState.aiProvider }}
          </span>
          <span
            v-if="activeAiProvider?.requiresConsent"
            class="ocr-severity-warning rounded-md px-2 py-0.5 font-semibold"
          >
            Consent required
          </span>
        </template>
      </div>
      <span class="text-xs text-slate-600 dark:text-slate-400">
        Sandbox mode: {{ demoState.sandboxMode ? 'Enabled' : 'Disabled' }}
      </span>
    </section>

    <!-- Append-only Ledger Preview -->
    <section aria-label="Audit ledger preview" class="demo-workspace-surface overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full min-w-[700px] border-collapse text-left text-sm">
          <thead class="border-b border-(--demo-border) bg-(--demo-surface-inset) text-xs font-semibold text-slate-700 dark:text-slate-300">
            <tr>
              <th scope="col" class="px-5 py-3">Timestamp</th>
              <th scope="col" class="px-5 py-3">Action</th>
              <th scope="col" class="px-5 py-3">Driver</th>
              <th scope="col" class="px-5 py-3">AI provider</th>
              <th scope="col" class="px-5 py-3">Locality</th>
              <th scope="col" class="px-5 py-3">Consent hash</th>
              <th scope="col" class="px-5 py-3">Scope</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td colspan="7" class="px-5 py-10 text-center">
                <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                  No audit events recorded yet
                </p>
                <p class="mx-auto mt-1 max-w-md text-xs leading-relaxed text-slate-600 dark:text-slate-300">
                  Events appear here after Phase 1 wires Tier 4 audit logging for scans, redactions, template drafts, and consented AI requests.
                </p>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>
