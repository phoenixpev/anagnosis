<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3'
import { isAbortError, ocrFetchJson } from '@phoenixpev/anagnosis'
import type { TemplateMatchResult } from '@phoenixpev/anagnosis'
import { computed, onBeforeUnmount, shallowRef, useId } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import {
  LOCALITY_META,
  getDriverLabel,
  getDriverLocality,
  type DemoPageProps,
} from '@/types/demo'

defineOptions({ layout: DemoLayout })

type MatchDecision = TemplateMatchResult['decision']

interface ScoreMetric {
  key: 'text_score' | 'layout_score' | 'visual_score' | 'structure_score'
  label: string
  barClass: string
}

const SCORE_METRICS: readonly ScoreMetric[] = [
  { key: 'text_score', label: 'Text score', barClass: 'bg-teal-700 dark:bg-teal-400' },
  { key: 'layout_score', label: 'Layout score', barClass: 'bg-blue-700 dark:bg-blue-400' },
  { key: 'visual_score', label: 'Visual score', barClass: 'bg-violet-700 dark:bg-violet-400' },
  { key: 'structure_score', label: 'Structure score', barClass: 'bg-emerald-700 dark:bg-emerald-400' },
]

const page = usePage<DemoPageProps>()
const demoState = computed(() => page.props.demoState)
const capabilities = computed(() => page.props.capabilities)

const sampleSelectId = useId()

function pickDefaultSampleId(): string {
  const list = demoState.value.samples
  const tilted = list.find((s) => s.id === '10-acme-invoice-2-tilted')
  if (tilted !== undefined) return tilted.id
  const invoice = list.find((s) => s.id === '03-acme-invoice-1')
  if (invoice !== undefined) return invoice.id
  return list[0]?.id ?? ''
}

const selectedSampleId = shallowRef<string>(pickDefaultSampleId())
const isAnalyzing = shallowRef(false)
const matchError = shallowRef<string | null>(null)
const matchStatus = shallowRef<string | null>(null)
const matchResult = shallowRef<TemplateMatchResult | null>(null)

let debugAbortController: AbortController | null = null

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isTemplateMatchResult(value: unknown): value is TemplateMatchResult {
  if (!isPlainRecord(value)) {
    return false
  }
  const decision = value['decision']
  return (
    (decision === 'auto_applied' ||
      decision === 'suggested' ||
      decision === 'none' ||
      decision === 'manual') &&
    typeof value['score'] === 'number' &&
    Array.isArray(value['candidates'])
  )
}

function extractMatchResult(payload: unknown): TemplateMatchResult | null {
  if (isTemplateMatchResult(payload)) {
    return payload
  }
  if (!isPlainRecord(payload)) {
    return null
  }
  if (isTemplateMatchResult(payload['match'])) {
    return payload['match']
  }
  if (isTemplateMatchResult(payload['template_match'])) {
    return payload['template_match']
  }
  if (isTemplateMatchResult(payload['result'])) {
    return payload['result']
  }
  return null
}

function decisionBadgeLabel(decision: MatchDecision): string {
  if (decision === 'auto_applied') return 'Auto-applied'
  if (decision === 'suggested') return 'Suggested'
  if (decision === 'manual') return 'Manual override'
  return 'No match'
}

function decisionBadgeClass(decision: MatchDecision): string {
  if (decision === 'auto_applied') return 'ocr-confidence-high'
  if (decision === 'suggested') return 'ocr-confidence-medium'
  if (decision === 'manual') return 'ocr-locality-local-server'
  return 'ocr-severity-warning'
}

function formatScorePct(value: number): string {
  const clamped = Math.max(0, Math.min(1, Number.isFinite(value) ? value : 0))
  return `${(clamped * 100).toFixed(1)}%`
}

function scoreBarPct(value: number): number {
  const clamped = Math.max(0, Math.min(1, Number.isFinite(value) ? value : 0))
  return Math.round(clamped * 100)
}

function formatSignedDelta(value: number): string {
  const safe = Number.isFinite(value) ? value : 0
  const prefix = safe >= 0 ? '+' : ''
  return `${prefix}${safe.toFixed(3)}`
}

async function handleAnalyzeMatch(): Promise<void> {
  const sampleId = selectedSampleId.value
  if (!sampleId || isAnalyzing.value) {
    return
  }

  debugAbortController?.abort()
  const controller = new AbortController()
  debugAbortController = controller

  isAnalyzing.value = true
  matchError.value = null
  matchStatus.value = 'Analyzing template match...'

  try {
    const { data } = await ocrFetchJson<unknown>('/demo/playground/debug-match', {
      method: 'POST',
      signal: controller.signal,
      body: JSON.stringify({
        sample_id: sampleId,
        driver: demoState.value.ocrDriver,
      }),
    })

    if (controller.signal.aborted) {
      return
    }

    const parsed = extractMatchResult(data)
    if (parsed === null) {
      throw new Error('Unexpected response format from template match debugger.')
    }

    matchResult.value = parsed
    matchStatus.value = `Match decision: ${decisionBadgeLabel(parsed.decision)} (${formatScorePct(parsed.score)}).`
  } catch (cause) {
    if (isAbortError(cause)) {
      return
    }
    matchResult.value = null
    matchError.value =
      cause instanceof Error ? cause.message : 'Unable to analyze template match. Try again.'
    matchStatus.value = null
  } finally {
    if (debugAbortController === controller) {
      debugAbortController = null
      isAnalyzing.value = false
    }
  }
}

onBeforeUnmount(() => {
  debugAbortController?.abort()
  debugAbortController = null
})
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
          Workspace D · v1.1
        </span>
      </div>
      <p class="mt-1.5 max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-300">
        Inspect offline Template Match Debugger scoring, shift alignment, negative anchors, live runtime capabilities, and privacy profiles.
      </p>
    </header>

    <!-- Template Match Debugger -->
    <section aria-labelledby="match-debugger-heading" class="demo-workspace-surface flex flex-col gap-4 p-5">
      <div class="flex flex-wrap items-end justify-between gap-4 border-b border-(--demo-border) pb-4">
        <div class="max-w-xl">
          <h2
            id="match-debugger-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Template Match Debugger
          </h2>
          <p class="mt-0.5 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
            Select a synthetic sample document to inspect decision status, shift alignment, and per-candidate anchor and geometry scores offline.
          </p>
        </div>

        <form
          class="flex flex-wrap items-end gap-2.5"
          @submit.prevent="handleAnalyzeMatch"
        >
          <div class="flex flex-col gap-1">
            <label
              :for="sampleSelectId"
              class="text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              Sample document
            </label>
            <select
              :id="sampleSelectId"
              v-model="selectedSampleId"
              :disabled="isAnalyzing || demoState.samples.length === 0"
              class="demo-control-input min-w-56 px-2.5 py-1.5 text-xs font-medium"
            >
              <option v-if="demoState.samples.length === 0" value="">
                No samples available
              </option>
              <option
                v-for="sample in demoState.samples"
                :key="sample.id"
                :value="sample.id"
              >
                {{ sample.title }}
              </option>
            </select>
          </div>

          <button
            type="submit"
            :disabled="!selectedSampleId || isAnalyzing"
            :aria-busy="isAnalyzing"
            class="ocr-focus-ring inline-flex h-8 items-center rounded-lg bg-teal-700 px-3.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
          >
            {{ isAnalyzing ? 'Analyzing...' : 'Analyze match' }}
          </button>
        </form>
      </div>

      <!-- Status / Error Live Region -->
      <div aria-live="polite" class="flex flex-col gap-2">
        <div
          v-if="matchError"
          role="alert"
          class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-sm text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
        >
          <span>{{ matchError }}</span>
          <div class="flex items-center gap-2">
            <button
              type="button"
              class="ocr-focus-ring rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="handleAnalyzeMatch"
            >
              Retry
            </button>
            <button
              type="button"
              class="ocr-focus-ring rounded px-2 py-0.5 text-xs font-medium underline underline-offset-2"
              @click="matchError = null"
            >
              Dismiss
            </button>
          </div>
        </div>

        <p
          v-if="matchStatus"
          role="status"
          class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-4 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
        >
          {{ matchStatus }}
        </p>
      </div>

      <!-- Loading Skeleton -->
      <div v-if="isAnalyzing" class="flex flex-col gap-3" role="status">
        <div class="h-12 w-full animate-pulse rounded-lg bg-slate-200 dark:bg-slate-800" aria-hidden="true" />
        <div class="h-28 w-full animate-pulse rounded-lg bg-slate-200 dark:bg-slate-800" aria-hidden="true" />
        <span class="sr-only">Analyzing candidate templates</span>
      </div>

      <!-- Empty State -->
      <div
        v-else-if="demoState.samples.length === 0"
        class="rounded-lg border border-dashed border-(--demo-border) bg-(--demo-surface-inset) px-6 py-8 text-center text-xs text-slate-600 dark:text-slate-300"
      >
        No sample files available. Run <code class="font-mono">php demo/artisan demo:generate-samples</code>.
      </div>

      <div
        v-else-if="!matchResult"
        class="rounded-lg border border-dashed border-(--demo-border) bg-(--demo-surface-inset) px-6 py-8 text-center"
      >
        <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
          No match analysis run yet
        </p>
        <p class="mx-auto mt-1 max-w-md text-xs leading-relaxed text-slate-600 dark:text-slate-300">
          Choose a sample document above and select <strong>Analyze match</strong> to inspect text, layout, visual, and structural score bars for each candidate template.
        </p>
      </div>

      <!-- Results -->
      <div v-else class="flex flex-col gap-4">
        <dl class="grid grid-cols-1 gap-3 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-4 sm:grid-cols-2 lg:grid-cols-4">
          <div class="flex flex-col gap-1">
            <dt class="text-xs font-medium text-slate-600 dark:text-slate-400">Decision</dt>
            <dd>
              <span
                class="inline-flex items-center gap-1.5 rounded-md px-2 py-0.5 text-xs font-semibold"
                :class="decisionBadgeClass(matchResult.decision)"
              >
                {{ decisionBadgeLabel(matchResult.decision) }}
              </span>
            </dd>
          </div>
          <div class="flex flex-col gap-1">
            <dt class="text-xs font-medium text-slate-600 dark:text-slate-400">Top score</dt>
            <dd class="font-mono text-sm font-semibold tabular-nums text-slate-900 dark:text-slate-50">
              {{ formatScorePct(matchResult.score) }}
            </dd>
          </div>
          <div class="flex flex-col gap-1">
            <dt class="text-xs font-medium text-slate-600 dark:text-slate-400">Applied template</dt>
            <dd class="text-sm font-semibold text-slate-900 dark:text-slate-50">
              {{ matchResult.applied_template_name ?? 'None' }}
            </dd>
          </div>
          <div class="flex flex-col gap-1">
            <dt class="text-xs font-medium text-slate-600 dark:text-slate-400">Shift (dx, dy)</dt>
            <dd class="font-mono text-xs font-semibold tabular-nums text-slate-900 dark:text-slate-50">
              <template v-if="matchResult.shift">
                dx {{ formatSignedDelta(matchResult.shift.dx) }}, dy {{ formatSignedDelta(matchResult.shift.dy) }}
                <span class="block text-[11px] font-normal text-slate-600 dark:text-slate-400">
                  scale sx {{ matchResult.shift.sx.toFixed(3) }}, sy {{ matchResult.shift.sy.toFixed(3) }}
                </span>
              </template>
              <template v-else>
                No shift vector
              </template>
            </dd>
          </div>
        </dl>

        <div
          v-if="matchResult.candidates.length === 0"
          class="rounded-lg border border-dashed border-(--demo-border) bg-(--demo-surface-inset) px-6 py-6 text-center text-xs text-slate-600 dark:text-slate-300"
        >
          No candidate templates were scored for this sample.
        </div>

        <ul v-else class="flex flex-col gap-3.5" aria-label="Candidate template scores">
          <li
            v-for="candidate in matchResult.candidates"
            :key="candidate.template_id"
            class="rounded-lg border p-4"
            :class="
              candidate.template_id === matchResult.applied_template_id
                ? 'border-teal-700 bg-teal-50/40 dark:border-teal-400 dark:bg-teal-950/30'
                : 'border-(--demo-border) bg-(--demo-surface-inset)'
            "
          >
            <div class="flex flex-wrap items-start justify-between gap-2 border-b border-(--demo-border) pb-3">
              <div>
                <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-50">
                  {{ candidate.name }}
                </h3>
                <p class="font-mono text-[11px] text-slate-600 dark:text-slate-400">
                  {{ candidate.template_id }}
                </p>
              </div>
              <div class="flex flex-wrap items-center gap-2">
                <span
                  class="rounded px-2 py-0.5 text-xs font-semibold tabular-nums"
                  :class="
                    candidate.template_id === matchResult.applied_template_id
                      ? 'ocr-confidence-high'
                      : 'bg-slate-200 text-slate-800 dark:bg-slate-800 dark:text-slate-200'
                  "
                >
                  Total {{ formatScorePct(candidate.score) }}
                </span>
                <span
                  class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-xs font-semibold"
                  :class="candidate.negative_anchor_triggered ? 'ocr-severity-error' : 'ocr-confidence-high'"
                >
                  <span aria-hidden="true">{{ candidate.negative_anchor_triggered ? '!' : '✓' }}</span>
                  <span>
                    {{ candidate.negative_anchor_triggered ? 'Negative anchor triggered' : 'Negative anchor clear' }}
                  </span>
                </span>
              </div>
            </div>

            <!-- Score Breakdown Bars -->
            <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <div v-for="metric in SCORE_METRICS" :key="metric.key" class="flex flex-col gap-1">
                <div class="flex items-center justify-between gap-2 text-xs">
                  <span class="font-medium text-slate-700 dark:text-slate-300">
                    {{ metric.label }}
                  </span>
                  <span class="font-mono font-semibold tabular-nums text-slate-900 dark:text-slate-100">
                    {{ formatScorePct(candidate[metric.key]) }}
                  </span>
                </div>
                <div
                  role="progressbar"
                  :aria-label="`${candidate.name} ${metric.label}`"
                  aria-valuemin="0"
                  aria-valuemax="100"
                  :aria-valuenow="scoreBarPct(candidate[metric.key])"
                  class="h-2.5 w-full overflow-hidden rounded-full border border-(--demo-control-border)/40 bg-slate-200 dark:bg-slate-800"
                >
                  <div
                    class="h-full rounded-full transition-[width] duration-200"
                    :class="metric.barClass"
                    :style="{ width: `${scoreBarPct(candidate[metric.key])}%` }"
                  />
                </div>
              </div>
            </div>

            <!-- Anchor Status -->
            <div class="mt-3 grid grid-cols-1 gap-3 border-t border-(--demo-border) pt-3 text-xs md:grid-cols-2">
              <div>
                <p class="font-semibold text-slate-800 dark:text-slate-200">
                  Matched anchors
                  <span class="tabular-nums font-normal text-slate-600 dark:text-slate-400">
                    ({{ candidate.matched_anchors.length }})
                  </span>
                </p>
                <p v-if="candidate.matched_anchors.length === 0" class="mt-1 text-slate-600 dark:text-slate-400">
                  None
                </p>
                <ul v-else class="mt-1.5 flex flex-wrap gap-1.5">
                  <li
                    v-for="(anchor, idx) in candidate.matched_anchors"
                    :key="`matched-${idx}-${anchor}`"
                    class="ocr-confidence-high inline-flex items-center gap-1 rounded px-2 py-0.5 text-[11px] font-medium"
                  >
                    <span aria-hidden="true">✓</span>
                    <span>{{ anchor }}</span>
                  </li>
                </ul>
              </div>

              <div>
                <p class="font-semibold text-slate-800 dark:text-slate-200">
                  Failed anchors
                  <span class="tabular-nums font-normal text-slate-600 dark:text-slate-400">
                    ({{ candidate.failed_anchors.length }})
                  </span>
                </p>
                <p v-if="candidate.failed_anchors.length === 0" class="mt-1 text-slate-600 dark:text-slate-400">
                  None
                </p>
                <ul v-else class="mt-1.5 flex flex-wrap gap-1.5">
                  <li
                    v-for="(anchor, idx) in candidate.failed_anchors"
                    :key="`failed-${idx}-${anchor}`"
                    class="ocr-severity-error inline-flex items-center gap-1 rounded px-2 py-0.5 text-[11px] font-medium"
                  >
                    <span aria-hidden="true">✕</span>
                    <span>{{ anchor }}</span>
                  </li>
                </ul>
              </div>
            </div>
          </li>
        </ul>
      </div>
    </section>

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
