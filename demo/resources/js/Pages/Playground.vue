<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3'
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
</script>

<template>
  <Head title="Playground" />

  <div class="flex flex-col gap-6">
    <header class="border-b border-(--demo-border) pb-5">
      <div class="flex flex-wrap items-center gap-2.5">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
          Playground &amp; pipeline inspector
        </h1>
        <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
          Wave 0 shell
        </span>
      </div>
      <p class="mt-1.5 max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-300">
        Workspace D exposes live runtime capabilities and privacy metadata now, and will host the Template Match Debugger (Phase 2),
        interactive target builder, and pipeline stage snapshots (Phase 3).
      </p>
    </header>

    <!-- Runtime Capabilities Summary -->
    <section aria-labelledby="runtime-caps-heading" class="flex flex-col gap-3">
      <h2
        id="runtime-caps-heading"
        class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
      >
        Runtime capabilities
      </h2>
      <dl class="demo-workspace-surface grid grid-cols-1 divide-y divide-(--demo-border) sm:grid-cols-2 lg:grid-cols-4 lg:divide-x lg:divide-y-0">
        <div class="px-5 py-4">
          <dt class="text-xs font-medium text-slate-600 dark:text-slate-400">Default driver</dt>
          <dd class="mt-1 font-mono text-sm font-semibold text-slate-900 dark:text-slate-50">
            {{ capabilities.defaultDriver }}
          </dd>
        </div>
        <div class="px-5 py-4">
          <dt class="text-xs font-medium text-slate-600 dark:text-slate-400">Default profile</dt>
          <dd class="mt-1 font-mono text-sm font-semibold text-slate-900 dark:text-slate-50">
            {{ capabilities.defaultProfile }}
          </dd>
        </div>
        <div class="px-5 py-4">
          <dt class="text-xs font-medium text-slate-600 dark:text-slate-400">AI routes enabled</dt>
          <dd class="mt-1 text-sm font-semibold text-slate-900 dark:text-slate-50">
            {{ capabilities.aiEnabled ? 'Yes (policy-gated)' : 'No' }}
          </dd>
        </div>
        <div class="px-5 py-4">
          <dt class="text-xs font-medium text-slate-600 dark:text-slate-400">AI config default</dt>
          <dd class="mt-1 font-mono text-sm font-semibold text-slate-900 dark:text-slate-50">
            {{ capabilities.aiDefault ?? 'null (zero egress)' }}
          </dd>
        </div>
      </dl>
    </section>

    <!-- Registered Drivers -->
    <section aria-labelledby="drivers-heading" class="flex flex-col gap-3">
      <h2
        id="drivers-heading"
        class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
      >
        Registered OCR drivers
      </h2>
      <ul class="demo-workspace-surface divide-y divide-(--demo-border)">
        <li
          v-for="driver in demoState.availableOcrDrivers"
          :key="driver"
          class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5 text-sm"
        >
          <div class="flex flex-wrap items-center gap-2.5">
            <span class="font-medium text-slate-900 dark:text-slate-50">
              {{ getDriverLabel(driver) }}
            </span>
            <code class="font-mono text-xs text-slate-600 dark:text-slate-400">
              {{ driver }}
            </code>
            <span
              v-if="driver === demoState.ocrDriver"
              class="rounded bg-teal-100 px-1.5 py-0.5 text-[11px] font-medium text-teal-900 dark:bg-teal-900/70 dark:text-teal-200"
            >
              Active
            </span>
          </div>
          <span
            class="rounded-md px-2 py-0.5 text-xs font-medium"
            :class="LOCALITY_META[getDriverLocality(driver)].badgeClass"
          >
            {{ LOCALITY_META[getDriverLocality(driver)].label }}
          </span>
        </li>
      </ul>
    </section>

    <!-- Available AI Providers -->
    <section aria-labelledby="ai-providers-heading" class="flex flex-col gap-3">
      <h2
        id="ai-providers-heading"
        class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
      >
        AI provider privacy profiles
      </h2>
      <div class="demo-workspace-surface overflow-hidden">
        <div class="overflow-x-auto">
          <table class="w-full min-w-[600px] border-collapse text-left text-sm">
            <thead class="border-b border-(--demo-border) bg-(--demo-surface-inset) text-xs font-semibold text-slate-700 dark:text-slate-300">
              <tr>
                <th scope="col" class="px-5 py-3">Provider</th>
                <th scope="col" class="px-5 py-3">Key</th>
                <th scope="col" class="px-5 py-3">Locality</th>
                <th scope="col" class="px-5 py-3">Consent gate</th>
                <th scope="col" class="px-5 py-3">Status</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-(--demo-border)">
              <tr v-if="demoState.availableAiProviders.length === 0">
                <td colspan="5" class="px-5 py-8 text-center text-xs text-slate-600 dark:text-slate-400">
                  No optional AI providers are configured in this environment.
                </td>
              </tr>
              <tr
                v-for="provider in demoState.availableAiProviders"
                :key="provider.key"
              >
                <td class="px-5 py-3 font-medium text-slate-900 dark:text-slate-50">
                  {{ provider.label }}
                </td>
                <td class="px-5 py-3 font-mono text-xs text-slate-600 dark:text-slate-400">
                  {{ provider.key }}
                </td>
                <td class="px-5 py-3">
                  <span
                    class="inline-flex rounded-md px-2 py-0.5 text-xs font-medium"
                    :class="LOCALITY_META[provider.locality].badgeClass"
                  >
                    {{ LOCALITY_META[provider.locality].label }}
                  </span>
                </td>
                <td class="px-5 py-3 text-xs">
                  <span
                    v-if="provider.requiresConsent"
                    class="ocr-severity-warning inline-flex rounded px-1.5 py-0.5 font-semibold"
                  >
                    Required
                  </span>
                  <span v-else class="text-slate-600 dark:text-slate-300">
                    Not required
                  </span>
                </td>
                <td class="px-5 py-3 text-xs text-slate-700 dark:text-slate-300">
                  <template v-if="provider.key === demoState.aiProvider">
                    Active
                  </template>
                  <template v-else-if="demoState.sandboxMode && provider.key !== 'fake'">
                    Blocked in sandbox
                  </template>
                  <template v-else-if="!provider.available">
                    Unavailable
                  </template>
                  <template v-else>
                    Ready
                  </template>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>
  </div>
</template>
