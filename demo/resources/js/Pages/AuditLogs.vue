<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import type { PrivacyProfile } from '@phoenixpev/anagnosis'
import { OcrPrivacyBadge } from '@phoenixpev/anagnosis/components'
import { computed, onBeforeUnmount, shallowRef, useId, watch } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import {
  getDriverLabel,
  getDriverLocality,
  type DataLocality,
  type DemoAuditLogRow,
  type DemoPageProps,
} from '@/types/demo'

defineOptions({ layout: DemoLayout })

interface AuditLogsMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
}

interface AuditLogsFilters {
  action: string | null
  data_locality: string | null
  ai_provider: string | null
}

const KNOWN_AUDIT_ACTIONS: readonly string[] = [
  'scan',
  'ai_assist',
  'template_draft',
  'redaction',
  'commit',
  'undo',
  'gdpr_erase',
  'gdpr_export',
]

const {
  auditLogs = [],
  auditLogsMeta = { current_page: 1, last_page: 1, per_page: 25, total: 0 },
  filters = { action: null, data_locality: null, ai_provider: null },
  tableAvailable = true,
} = defineProps<{
  auditLogs?: DemoAuditLogRow[]
  auditLogsMeta?: AuditLogsMeta
  filters?: AuditLogsFilters
  tableAvailable?: boolean
}>()

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)

const actionFilter = shallowRef<string>(filters.action ?? 'all')
const localityFilter = shallowRef<string>(filters.data_locality ?? 'all')
const aiProviderFilter = shallowRef<string>(filters.ai_provider ?? 'all')
const isRefreshing = shallowRef(false)
const copiedHashId = shallowRef<string | number | null>(null)
const copyAnnouncement = shallowRef('')

const actionFilterId = useId()
const localityFilterId = useId()
const aiProviderFilterId = useId()

let copyTimer: ReturnType<typeof setTimeout> | null = null

watch(
  () => filters,
  (next) => {
    actionFilter.value = next.action ?? 'all'
    localityFilter.value = next.data_locality ?? 'all'
    aiProviderFilter.value = next.ai_provider ?? 'all'
  },
)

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
  const set = new Set<string>(KNOWN_AUDIT_ACTIONS)
  if (filters.action) {
    set.add(filters.action)
  }
  for (const row of auditLogs) {
    set.add(row.action)
  }
  return Array.from(set).sort()
})

const availableAiProviderOptions = computed<Array<{ key: string; label: string }>>(() => {
  const map = new Map<string, string>()
  for (const provider of demoState.value.availableAiProviders) {
    map.set(provider.key, provider.label)
  }
  if (filters.ai_provider && !map.has(filters.ai_provider)) {
    map.set(filters.ai_provider, filters.ai_provider)
  }
  for (const row of auditLogs) {
    if (row.ai_provider && !map.has(row.ai_provider)) {
      map.set(row.ai_provider, row.ai_provider)
    }
  }
  return Array.from(map.entries()).map(([key, label]) => ({ key, label }))
})

const hasActiveFilters = computed(
  () =>
    actionFilter.value !== 'all' ||
    localityFilter.value !== 'all' ||
    aiProviderFilter.value !== 'all',
)

const pageRangeStart = computed(() => {
  if (auditLogs.length === 0) {
    return 0
  }
  return (auditLogsMeta.current_page - 1) * auditLogsMeta.per_page + 1
})

const pageRangeEnd = computed(() => {
  if (auditLogs.length === 0) {
    return 0
  }
  return pageRangeStart.value + auditLogs.length - 1
})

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

function metadataKeyCount(metadata: Record<string, unknown> | null | undefined): number {
  if (!metadata || typeof metadata !== 'object' || Array.isArray(metadata)) {
    return 0
  }
  return Object.keys(metadata).length
}

function formatMetadata(metadata: Record<string, unknown> | null | undefined): string {
  try {
    return JSON.stringify(metadata ?? {}, null, 2)
  } catch {
    return '{}'
  }
}

function navigateWithFilters(targetPage = 1): void {
  const query: Record<string, string | number> = {}
  if (actionFilter.value !== 'all') {
    query['action'] = actionFilter.value
  }
  if (localityFilter.value !== 'all') {
    query['data_locality'] = localityFilter.value
  }
  if (aiProviderFilter.value !== 'all') {
    query['ai_provider'] = aiProviderFilter.value
  }
  if (targetPage > 1) {
    query['page'] = targetPage
  }

  isRefreshing.value = true
  router.get('/audit-logs', query, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
    only: ['auditLogs', 'auditLogsMeta', 'filters', 'tableAvailable'],
    onFinish: () => {
      isRefreshing.value = false
    },
  })
}

function handleActionFilterChange(event: Event): void {
  const target = event.target
  if (target instanceof HTMLSelectElement) {
    actionFilter.value = target.value
    navigateWithFilters(1)
  }
}

function handleLocalityFilterChange(event: Event): void {
  const target = event.target
  if (target instanceof HTMLSelectElement) {
    localityFilter.value = target.value
    navigateWithFilters(1)
  }
}

function handleAiProviderFilterChange(event: Event): void {
  const target = event.target
  if (target instanceof HTMLSelectElement) {
    aiProviderFilter.value = target.value
    navigateWithFilters(1)
  }
}

function clearFilters(): void {
  actionFilter.value = 'all'
  localityFilter.value = 'all'
  aiProviderFilter.value = 'all'
  navigateWithFilters(1)
}

function goToPage(pageNumber: number): void {
  if (pageNumber < 1 || pageNumber > auditLogsMeta.last_page || isRefreshing.value) {
    return
  }
  navigateWithFilters(pageNumber)
}

function handleRefresh(): void {
  isRefreshing.value = true
  router.reload({
    only: ['auditLogs', 'auditLogsMeta', 'filters', 'tableAvailable'],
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
    copyAnnouncement.value = `Copied file hash for audit entry ${row.id}.`
    if (copyTimer !== null) {
      clearTimeout(copyTimer)
    }
    copyTimer = setTimeout(() => {
      copiedHashId.value = null
      copyAnnouncement.value = ''
      copyTimer = null
    }, 2000)
  } catch {
    copiedHashId.value = null
    copyAnnouncement.value = `Could not copy file hash for audit entry ${row.id}.`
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
        class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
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
          {{ auditLogsMeta.total }} total · {{ externalAiCallCount }} external AI on page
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

    <p class="sr-only" aria-live="polite" aria-atomic="true">
      {{ copyAnnouncement }}
    </p>

    <!-- Server-Side Filter Controls -->
    <div
      v-if="tableAvailable && (auditLogsMeta.total > 0 || hasActiveFilters)"
      class="flex flex-wrap items-center gap-3"
    >
      <div class="flex items-center gap-1.5">
        <label :for="actionFilterId" class="text-xs font-medium text-slate-700 dark:text-slate-300">
          Action
        </label>
        <select
          :id="actionFilterId"
          :value="actionFilter"
          :disabled="isRefreshing"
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
          :disabled="isRefreshing"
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

      <div class="flex items-center gap-1.5">
        <label :for="aiProviderFilterId" class="text-xs font-medium text-slate-700 dark:text-slate-300">
          AI provider
        </label>
        <select
          :id="aiProviderFilterId"
          :value="aiProviderFilter"
          :disabled="isRefreshing"
          class="demo-control-input px-2.5 py-1 text-xs"
          @change="handleAiProviderFilterChange"
        >
          <option value="all">All providers</option>
          <option
            v-for="provider in availableAiProviderOptions"
            :key="provider.key"
            :value="provider.key"
          >
            {{ provider.label }}
          </option>
        </select>
      </div>

      <button
        v-if="hasActiveFilters"
        type="button"
        :disabled="isRefreshing"
        class="ocr-focus-ring rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 disabled:opacity-60 dark:text-slate-200 dark:hover:bg-slate-800"
        @click="clearFilters"
      >
        Clear filters
      </button>

      <span
        aria-live="polite"
        aria-atomic="true"
        class="ml-auto text-xs tabular-nums text-slate-600 dark:text-slate-400"
      >
        <template v-if="auditLogs.length > 0">
          Showing {{ pageRangeStart }}–{{ pageRangeEnd }} of {{ auditLogsMeta.total }}
        </template>
        <template v-else>
          Showing 0 of {{ auditLogsMeta.total }}
        </template>
      </span>
    </div>

    <!-- Live Audit Table -->
    <section aria-label="Audit log entries" class="demo-workspace-surface overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full min-w-[1160px] border-collapse text-left text-sm">
          <thead class="border-b border-(--demo-border) bg-(--demo-surface-inset) text-xs font-semibold text-slate-700 dark:text-slate-300">
            <tr>
              <th scope="col" class="px-4 py-3">Timestamp</th>
              <th scope="col" class="px-4 py-3">Action</th>
              <th scope="col" class="px-4 py-3">Driver</th>
              <th scope="col" class="px-4 py-3">AI provider</th>
              <th scope="col" class="px-4 py-3">Data locality</th>
              <th scope="col" class="px-4 py-3">Actor</th>
              <th scope="col" class="px-4 py-3">Consent</th>
              <th scope="col" class="px-4 py-3">Payload scope</th>
              <th scope="col" class="px-4 py-3 text-right">Est. tokens</th>
              <th scope="col" class="px-4 py-3">File hash</th>
              <th scope="col" class="px-4 py-3">Metadata</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-(--demo-border)">
            <tr v-if="auditLogs.length === 0">
              <td colspan="11" class="px-5 py-12 text-center">
                <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                  {{
                    !tableAvailable
                      ? 'Audit table not migrated'
                      : hasActiveFilters
                        ? 'No audit entries match your filters'
                        : 'No audit log entries recorded yet'
                  }}
                </p>
                <p class="mx-auto mt-1.5 max-w-lg text-xs leading-relaxed text-slate-600 dark:text-slate-300">
                  <template v-if="!tableAvailable">
                    The optional Tier 4 <code class="font-mono">ocr_audit_logs</code> table is not present in this database.
                    Local-first scanning continues cleanly with zero audit database dependency.
                  </template>
                  <template v-else-if="hasActiveFilters">
                    Clear one of the action, locality, or AI provider filters above to view all recorded events.
                  </template>
                  <template v-else>
                    No external AI calls or audited scan events have occurred yet. Run a scan in Quick scan,
                    or switch AI provider to Mock External AI (Sandbox) in the header to test the consent modal and audit recording.
                  </template>
                </p>
                <div class="mt-4 flex flex-wrap items-center justify-center gap-2">
                  <button
                    v-if="hasActiveFilters"
                    type="button"
                    class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
                    @click="clearFilters"
                  >
                    Clear filters
                  </button>
                  <Link
                    v-else
                    href="/quick-scan"
                    class="ocr-focus-ring inline-flex items-center rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
                  >
                    Go to Quick scan
                  </Link>
                </div>
              </td>
            </tr>

            <tr
              v-for="row in auditLogs"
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
              <td class="whitespace-nowrap px-4 py-3 font-mono text-[11px] text-slate-700 dark:text-slate-300">
                <span v-if="row.driver">{{ row.driver }}</span>
                <span v-else class="text-slate-600 dark:text-slate-400">—</span>
              </td>
              <td class="px-4 py-3 text-xs text-slate-800 dark:text-slate-200">
                <span v-if="row.ai_provider">{{ row.ai_provider }}</span>
                <span v-else class="text-slate-600 dark:text-slate-400">—</span>
              </td>
              <td class="px-4 py-3">
                <OcrPrivacyBadge :driver-locality="badgeLocality(row.data_locality)" :compact="true" />
              </td>
              <td class="whitespace-nowrap px-4 py-3 font-mono text-[11px] text-slate-700 dark:text-slate-300">
                <span v-if="row.user_id !== null && row.user_id !== undefined">
                  User #{{ row.user_id }}
                </span>
                <span v-else class="text-slate-600 dark:text-slate-400">—</span>
              </td>
              <td class="whitespace-nowrap px-4 py-3 text-xs tabular-nums text-slate-700 dark:text-slate-300">
                <div v-if="row.consent_accepted_at || row.consent_policy_hash" class="flex flex-col gap-0.5">
                  <span v-if="row.consent_accepted_at">{{ formatTimestamp(row.consent_accepted_at) }}</span>
                  <code
                    v-if="row.consent_policy_hash"
                    :title="row.consent_policy_hash"
                    class="font-mono text-[10px] text-slate-600 dark:text-slate-400"
                  >
                    policy {{ truncateHash(row.consent_policy_hash) }}
                  </code>
                </div>
                <span v-else class="text-slate-600 dark:text-slate-400">—</span>
              </td>
              <td class="px-4 py-3 font-mono text-[11px] text-slate-700 dark:text-slate-300">
                <span v-if="row.payload_scope">{{ row.payload_scope }}</span>
                <span v-else class="text-slate-600 dark:text-slate-400">—</span>
              </td>
              <td class="px-4 py-3 text-right font-mono text-xs tabular-nums text-slate-800 dark:text-slate-200">
                <span v-if="row.estimated_tokens !== null">{{ row.estimated_tokens.toLocaleString() }}</span>
                <span v-else class="text-slate-600 dark:text-slate-400">—</span>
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
                    :aria-label="
                      copiedHashId === row.id
                        ? `Copied file hash for audit entry ${row.id}`
                        : `Copy file hash for audit entry ${row.id}`
                    "
                    class="ocr-focus-ring inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-(--demo-control-border) px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
                    @click="copyFileHash(row)"
                  >
                    {{ copiedHashId === row.id ? 'Copied' : 'Copy' }}
                  </button>
                </div>
                <span v-else class="text-xs text-slate-600 dark:text-slate-400">—</span>
              </td>
              <td class="px-4 py-3 text-xs">
                <details v-if="metadataKeyCount(row.metadata) > 0" class="group">
                  <summary
                    class="ocr-focus-ring min-h-6 w-fit cursor-pointer rounded border border-(--demo-control-border) px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
                  >
                    {{ metadataKeyCount(row.metadata) }} key{{ metadataKeyCount(row.metadata) === 1 ? '' : 's' }}
                  </summary>
                  <pre class="mt-1.5 max-w-xs overflow-x-auto rounded border border-(--demo-border) bg-(--demo-surface-inset) p-2 font-mono text-[10px] leading-relaxed text-slate-800 dark:text-slate-200">{{ formatMetadata(row.metadata) }}</pre>
                </details>
                <span v-else class="text-slate-600 dark:text-slate-400">—</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Pagination -->
      <nav
        v-if="auditLogsMeta.last_page > 1"
        aria-label="Audit logs pagination"
        class="flex flex-wrap items-center justify-between gap-2 border-t border-(--demo-border) bg-(--demo-surface-inset) px-4 py-3 text-xs"
      >
        <span class="tabular-nums text-slate-600 dark:text-slate-400">
          Page {{ auditLogsMeta.current_page }} of {{ auditLogsMeta.last_page }} · {{ auditLogsMeta.total }} total
        </span>
        <div class="flex items-center gap-2">
          <button
            type="button"
            :disabled="auditLogsMeta.current_page <= 1 || isRefreshing"
            class="ocr-focus-ring rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1 font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-100 dark:hover:bg-slate-800"
            @click="goToPage(auditLogsMeta.current_page - 1)"
          >
            Previous
          </button>
          <button
            type="button"
            :disabled="auditLogsMeta.current_page >= auditLogsMeta.last_page || isRefreshing"
            class="ocr-focus-ring rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1 font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-100 dark:hover:bg-slate-800"
            @click="goToPage(auditLogsMeta.current_page + 1)"
          >
            Next
          </button>
        </div>
      </nav>
    </section>
  </div>
</template>
