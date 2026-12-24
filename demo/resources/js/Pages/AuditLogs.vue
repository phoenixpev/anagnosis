<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import type { PrivacyProfile } from '@phoenixpev/anagnosis'
import { OcrPrivacyBadge } from '@phoenixpev/anagnosis/components'
import { computed, onBeforeUnmount, shallowRef, useId } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import {
  getDriverLabel,
  getDriverLocality,
  type DataLocality,
  type DemoAuditLogRow,
  type DemoPageProps,
} from '@/types/demo'

defineOptions({ layout: DemoLayout })

const { auditLogs = [], tableAvailable = true } = defineProps<{
  auditLogs?: DemoAuditLogRow[]
  tableAvailable?: boolean
}>()

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)

const actionFilter = shallowRef<string>('all')
const localityFilter = shallowRef<string>('all')
const isRefreshing = shallowRef(false)
const copiedHashId = shallowRef<string | number | null>(null)

const actionFilterId = useId()
const localityFilterId = useId()

let copyTimer: ReturnType<typeof setTimeout> | null = null

const driverLocality = computed(() => getDriverLocality(demoState.value.ocrDriver))

const activeAiProvider = computed(() => {
  const key = demoState.value.aiProvider
  if (key === null) {
    return null
  }
  return demoState.value.availableAiProviders.find((item) => item.key === key) ?? null
})

const activeAiPrivacyProfile = computed<PrivacyProfile | null>(() => {
  const active = activeAiProvider.value
  if (active === null) {
    return null
  }
  return {
    provider_name: active.label,
    locality: active.locality,
    requires_consent: active.requiresConsent,
    endpoint_region: active.key === 'fake' ? 'Local Mock Sandbox' : null,
    privacy_policy_url: null,
  }
})

const uniqueActions = computed<string[]>(() => {
  const set = new Set<string>()
  for (const row of auditLogs) {
    set.add(row.action)
  }
  return Array.from(set).sort()
})

const filteredLogs = computed<DemoAuditLogRow[]>(() =>
  auditLogs.filter((row) => {
    if (actionFilter.value !== 'all' && row.action !== actionFilter.value) {
      return false
    }
    if (localityFilter.value !== 'all' && row.data_locality !== localityFilter.value) {
      return false
    }
    return true
  }),
)

const externalAiCallCount = computed(
  () => auditLogs.filter((row) => row.data_locality === 'external' && row.ai_provider !== null).length,
)

function formatTimestamp(value: string | null | undefined): string {
  if (!value) {
    return '—'
  }
  const parsed = new Date(value)
  if (Number.isNaN(parsed.getTime())) {
    return value
  }
  return parsed.toLocaleString(undefined, {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  })
}

function truncateHash(hash: string | null): string {
  if (!hash) {
    return '—'
  }
  if (hash.length <= 16) {
    return hash
  }
  return `${hash.slice(0, 8)}…${hash.slice(-6)}`
}

function formatAction(action: string): string {
  return action.replace(/[_-]+/g, ' ')
}

function actionPillClass(action: string): string {
  if (action === 'ai_assist' || action === 'template_draft') {
    return 'ocr-severity-warning'
  }
  if (action === 'redaction' || action === 'gdpr_erase') {
    return 'ocr-locality-self-hosted'
  }
  if (action === 'commit') {
    return 'ocr-confidence-high'
  }
  return 'bg-slate-200/80 text-slate-800 dark:bg-slate-800 dark:text-slate-200'
}

function badgeLocality(locality: DataLocality): DataLocality {
  return locality
}

function handleActionFilterChange(event: Event): void {
  const target = event.target
  if (target instanceof HTMLSelectElement) {
    actionFilter.value = target.value
  }
}

function handleLocalityFilterChange(event: Event): void {
  const target = event.target
  if (target instanceof HTMLSelectElement) {
    localityFilter.value = target.value
  }
}

function handleRefresh(): void {
  isRefreshing.value = true
  router.reload({
    only: ['auditLogs', 'tableAvailable'],
    onFinish: () => {
      isRefreshing.value = false
    },
  })
}

async function copyFileHash(row: DemoAuditLogRow): Promise<void> {
  if (!row.file_hash) {
    return
  }
  try {
    await navigator.clipboard.writeText(row.file_hash)
    copiedHashId.value = row.id
    if (copyTimer !== null) {
      clearTimeout(copyTimer)
    }
    copyTimer = setTimeout(() => {
      copiedHashId.value = null
      copyTimer = null
    }, 2000)
  } catch {
    copiedHashId.value = null
  }
}

onBeforeUnmount(() => {
  if (copyTimer !== null) {
    clearTimeout(copyTimer)
    copyTimer = null
  }
})
</script>

<template>
  <Head title="Audit logs" />

  <div class="flex flex-col gap-6">
    <!-- Header -->
    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-(--demo-border) pb-5">
      <div class="max-w-2xl">
        <div class="flex flex-wrap items-center gap-2.5">
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            Privacy &amp; AI audit logs
          </h1>
          <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
            Tier 4 · Append-only
          </span>
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Inspect live <code class="font-mono text-xs">ocr_audit_logs</code> rows recording each action,
          AI provider, data locality decision, consent timestamp, payload scope, token estimate, and SHA-256 file hash.
        </p>
      </div>

      <button
        type="button"
        :disabled="isRefreshing"
        class="ocr-focus-ring rounded-lg border border-(--demo-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
        @click="handleRefresh"
      >
        {{ isRefreshing ? 'Refreshing...' : 'Refresh logs' }}
      </button>
    </header>

    <!-- Current Privacy Posture Strip -->
    <section
      aria-label="Current privacy posture"
      class="demo-workspace-surface grid grid-cols-1 divide-y divide-(--demo-border) sm:grid-cols-3 sm:divide-x sm:divide-y-0"
    >
      <div class="px-5 py-4">
        <p class="text-xs font-medium text-slate-600 dark:text-slate-400">Active OCR driver</p>
        <div class="mt-1.5 flex flex-wrap items-center gap-2">
          <OcrPrivacyBadge :driver-locality="driverLocality" :compact="true" />
          <span class="text-xs font-semibold text-slate-900 dark:text-slate-50">
            {{ getDriverLabel(demoState.ocrDriver) }}
          </span>
        </div>
      </div>

      <div class="px-5 py-4">
        <p class="text-xs font-medium text-slate-600 dark:text-slate-400">AI egress posture</p>
        <div class="mt-1.5 flex flex-wrap items-center gap-2">
          <span
            v-if="demoState.aiProvider === null"
            class="ocr-locality-browser rounded-md px-2 py-0.5 text-xs font-semibold"
          >
            AI Off — Zero Egress
          </span>
          <template v-else>
            <OcrPrivacyBadge
              :privacy-profile="activeAiPrivacyProfile"
              :driver-locality="activeAiProvider?.locality ?? 'external'"
              :compact="true"
            />
            <span class="text-xs font-semibold text-slate-900 dark:text-slate-50">
              {{ activeAiProvider?.label ?? demoState.aiProvider }}
            </span>
          </template>
        </div>
      </div>

      <div class="px-5 py-4">
        <p class="text-xs font-medium text-slate-600 dark:text-slate-400">Recorded entries</p>
        <p class="mt-1.5 text-sm font-semibold tabular-nums text-slate-900 dark:text-slate-50">
          {{ auditLogs.length }} total · {{ externalAiCallCount }} external AI
        </p>
      </div>
    </section>

    <!-- Tier 4 Not-Migrated Note -->
    <div
      v-if="!tableAvailable"
      role="status"
      class="rounded-lg border border-amber-300 bg-amber-50 px-5 py-4 text-xs text-amber-950 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200"
    >
      <p class="font-semibold">Tier 4 audit log table is not migrated</p>
      <p class="mt-1 leading-relaxed">
        Anagnosis keeps database auditing strictly opt-in. Publish and run the audit migration to enable persistent logging:
      </p>
      <code class="mt-2 inline-block rounded border border-amber-300/80 bg-white/80 px-2.5 py-1 font-mono text-[11px] text-amber-950 dark:border-amber-700 dark:bg-slate-950/60 dark:text-amber-100">
        php artisan vendor:publish --tag=ocr-migrations-audit &amp;&amp; php artisan migrate
      </code>
    </div>

    <!-- Filter Controls -->
    <div
      v-if="auditLogs.length > 0"
      class="flex flex-wrap items-center gap-3"
    >
      <div class="flex items-center gap-1.5">
        <label :for="actionFilterId" class="text-xs font-medium text-slate-700 dark:text-slate-300">
          Action
        </label>
        <select
          :id="actionFilterId"
          :value="actionFilter"
          class="demo-control-input px-2.5 py-1 text-xs"
          @change="handleActionFilterChange"
        >
          <option value="all">All actions</option>
          <option v-for="action in uniqueActions" :key="action" :value="action">
            {{ formatAction(action) }}
          </option>
        </select>
      </div>

      <div class="flex items-center gap-1.5">
        <label :for="localityFilterId" class="text-xs font-medium text-slate-700 dark:text-slate-300">
          Locality
        </label>
        <select
          :id="localityFilterId"
          :value="localityFilter"
          class="demo-control-input px-2.5 py-1 text-xs"
          @change="handleLocalityFilterChange"
        >
          <option value="all">All localities</option>
          <option value="browser">Browser</option>
          <option value="local_server">Local server</option>
          <option value="self_hosted">Self-hosted</option>
          <option value="external">External</option>
        </select>
      </div>

      <span class="ml-auto text-xs tabular-nums text-slate-600 dark:text-slate-400">
        Showing {{ filteredLogs.length }} of {{ auditLogs.length }}
      </span>
    </div>

    <!-- Live Audit Table -->
    <section aria-label="Audit log entries" class="demo-workspace-surface overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full min-w-[920px] border-collapse text-left text-sm">
          <thead class="border-b border-(--demo-border) bg-(--demo-surface-inset) text-xs font-semibold text-slate-700 dark:text-slate-300">
            <tr>
              <th scope="col" class="px-4 py-3">Timestamp</th>
              <th scope="col" class="px-4 py-3">Action</th>
              <th scope="col" class="px-4 py-3">AI provider</th>
              <th scope="col" class="px-4 py-3">Data locality</th>
              <th scope="col" class="px-4 py-3">Consent accepted</th>
              <th scope="col" class="px-4 py-3">Payload scope</th>
              <th scope="col" class="px-4 py-3 text-right">Est. tokens</th>
              <th scope="col" class="px-4 py-3">File hash</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-(--demo-border)">
            <tr v-if="filteredLogs.length === 0">
              <td colspan="8" class="px-5 py-12 text-center">
                <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                  {{
                    auditLogs.length === 0
                      ? tableAvailable
                        ? 'No audit log entries recorded yet'
                        : 'Audit table not migrated'
                      : 'No audit entries match your filters'
                  }}
                </p>
                <p class="mx-auto mt-1.5 max-w-lg text-xs leading-relaxed text-slate-600 dark:text-slate-300">
                  <template v-if="auditLogs.length === 0 && tableAvailable">
                    No external AI calls or audited scan events have occurred yet. Run a scan in Quick scan,
                    or switch AI provider to Mock External AI (Sandbox) in the header to test the consent modal and audit recording.
                  </template>
                  <template v-else-if="auditLogs.length === 0">
                    The optional Tier 4 <code class="font-mono">ocr_audit_logs</code> table is not present in this database.
                    Local-first scanning continues cleanly with zero audit database dependency.
                  </template>
                  <template v-else>
                    Clear one of the action or locality filters above to view all recorded events.
                  </template>
                </p>
                <div class="mt-4 flex flex-wrap items-center justify-center gap-2">
                  <Link
                    v-if="auditLogs.length === 0"
                    href="/quick-scan"
                    class="ocr-focus-ring inline-flex items-center rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
                  >
                    Go to Quick scan
                  </Link>
                  <button
                    v-else
                    type="button"
                    class="ocr-focus-ring rounded-lg border border-(--demo-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
                    @click="actionFilter = 'all'; localityFilter = 'all'"
                  >
                    Clear filters
                  </button>
                </div>
              </td>
            </tr>

            <tr
              v-for="row in filteredLogs"
              :key="row.id"
              class="hover:bg-(--demo-surface-inset)/70"
            >
              <td class="whitespace-nowrap px-4 py-3 text-xs tabular-nums text-slate-700 dark:text-slate-300">
                {{ formatTimestamp(row.created_at) }}
              </td>
              <td class="px-4 py-3">
                <span
                  class="rounded px-2 py-0.5 text-[11px] font-medium capitalize"
                  :class="actionPillClass(row.action)"
                >
                  {{ formatAction(row.action) }}
                </span>
              </td>
              <td class="px-4 py-3 text-xs text-slate-800 dark:text-slate-200">
                {{ row.ai_provider ?? '—' }}
              </td>
              <td class="px-4 py-3">
                <OcrPrivacyBadge :driver-locality="badgeLocality(row.data_locality)" :compact="true" />
              </td>
              <td class="whitespace-nowrap px-4 py-3 text-xs tabular-nums text-slate-700 dark:text-slate-300">
                {{ row.consent_accepted_at ? formatTimestamp(row.consent_accepted_at) : '—' }}
              </td>
              <td class="px-4 py-3 font-mono text-[11px] text-slate-700 dark:text-slate-300">
                {{ row.payload_scope ?? '—' }}
              </td>
              <td class="px-4 py-3 text-right font-mono text-xs tabular-nums text-slate-800 dark:text-slate-200">
                {{ row.estimated_tokens !== null ? row.estimated_tokens.toLocaleString() : '—' }}
              </td>
              <td class="px-4 py-3">
                <div v-if="row.file_hash" class="inline-flex items-center gap-1.5">
                  <code
                    :title="row.file_hash"
                    class="font-mono text-[11px] text-slate-700 dark:text-slate-300"
                  >
                    {{ truncateHash(row.file_hash) }}
                  </code>
                  <button
                    type="button"
                    :aria-label="`Copy file hash for audit entry ${row.id}`"
                    class="ocr-focus-ring rounded border border-(--demo-border) px-1.5 py-0.5 text-[10px] font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
                    @click="copyFileHash(row)"
                  >
                    {{ copiedHashId === row.id ? 'Copied' : 'Copy' }}
                  </button>
                </div>
                <span v-else class="text-xs text-slate-500">—</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>
