<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3'
import {
  DEFAULT_OCR_PREFIX,
  isAbortError,
  joinOcrUrl,
  ocrFetchJson,
} from '@phoenixpev/anagnosis'
import type {
  CameraCaptureQualityMeta,
  ExecutionTrace,
  OcrTargetSchema,
  PipelineStageSnapshot,
  TemplateMatchResult,
} from '@phoenixpev/anagnosis'
import {
  OcrMobileCameraCapture,
  OcrPipelineInspector,
} from '@phoenixpev/anagnosis/components'
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useId, useTemplateRef, watch } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import {
  LOCALITY_META,
  getDriverLabel,
  getDriverLocality,
  type DemoPageProps,
} from '@/types/demo'

defineOptions({ layout: DemoLayout })

interface PlaygroundTargetSchema extends OcrTargetSchema {
  field_rules?: Readonly<Record<string, readonly string[]>>
}

const {
  targets = [],
  pipelineTrace = null,
  stageSnapshots,
  pipelineSnapshots = [],
  debugEnabled = false,
} = defineProps<{
  targets?: readonly PlaygroundTargetSchema[]
  pipelineTrace?: ExecutionTrace | null
  stageSnapshots?: readonly PipelineStageSnapshot[]
  pipelineSnapshots?: readonly PipelineStageSnapshot[]
  debugEnabled?: boolean
}>()

const resolvedStageSnapshots = computed<readonly PipelineStageSnapshot[]>(() =>
  stageSnapshots !== undefined ? stageSnapshots : pipelineSnapshots,
)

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
const pipelineDebugToggleId = useId()
const shareTargetSelectId = useId()
const shareExpiryId = useId()
const shareMaxUploadsId = useId()
const shareUrlInputId = useId()
const cameraPanelId = useId()

interface ShareLinkSummary {
  kind: 'handoff' | 'drop_link'
  id: string
  url: string | null
  uploadUrl: string | null
  expiresAt: string | null
  maxUploads: number | null
  uploadCount: number | null
  remainingUploads: number | null
  targetKey: string | null
}

interface CapturedCameraSummary {
  sizeBytes: number
  mimeType: string
  source: CameraCaptureQualityMeta['source']
  sharpness: number
  glarePercent: number
  burstEvaluated: number
  selectedFrameIndex: number
}

const DEFAULT_TARGET_KEYS: readonly string[] = ['invoice', 'contact']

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
let targetAbortController: AbortController | null = null
let shareLinkAbortController: AbortController | null = null
let copyTimer: ReturnType<typeof setTimeout> | null = null

// Live OcrTarget Playground state
const fetchedTargets = ref<PlaygroundTargetSchema[]>([])
const isLoadingTarget = shallowRef(false)
const targetError = shallowRef<string | null>(null)
const targetStatus = shallowRef<string | null>(null)

const availableTargets = computed<readonly PlaygroundTargetSchema[]>(() => {
  const byKey = new Map<string, PlaygroundTargetSchema>()
  for (const item of targets) {
    byKey.set(item.key, item)
  }
  for (const item of fetchedTargets.value) {
    if (!byKey.has(item.key)) {
      byKey.set(item.key, item)
    }
  }
  return Array.from(byKey.values())
})

const selectedTargetKey = shallowRef<string>(
  targets[0]?.key ?? DEFAULT_TARGET_KEYS[0] ?? 'invoice',
)

const activeTargetSchema = computed<PlaygroundTargetSchema | null>(
  () => availableTargets.value.find((item) => item.key === selectedTargetKey.value) ?? null,
)

const targetButtonKeys = computed<readonly string[]>(() => {
  if (availableTargets.value.length === 0) {
    return DEFAULT_TARGET_KEYS
  }
  return availableTargets.value.map((item) => item.key)
})

function resolveFieldRules(
  schema: PlaygroundTargetSchema,
  field: PlaygroundTargetSchema['fields'][number],
): readonly string[] {
  if (field.rules && field.rules.length > 0) {
    return field.rules
  }
  const fromSchema = schema.field_rules?.[field.key]
  if (Array.isArray(fromSchema) && fromSchema.length > 0) {
    return fromSchema
  }
  return []
}

watch(
  () => targets,
  (next) => {
    if (next.length > 0 && !next.some((item) => item.key === selectedTargetKey.value)) {
      const first = next[0]
      if (first !== undefined) {
        selectedTargetKey.value = first.key
      }
    }
  },
)

// Pipeline Debug Inspector gating state
const showPipelineInspector = shallowRef<boolean>(debugEnabled)
const activePipelineTrace = shallowRef<ExecutionTrace | null>(pipelineTrace)
const activeStageSnapshots = shallowRef<readonly PipelineStageSnapshot[]>(resolvedStageSnapshots.value)

watch(
  () => debugEnabled,
  (next) => {
    showPipelineInspector.value = next
  },
)

watch(
  () => pipelineTrace,
  (next) => {
    activePipelineTrace.value = next
  },
)

watch(
  resolvedStageSnapshots,
  (next) => {
    activeStageSnapshots.value = next
  },
)

// QR Handoff & Guest Drop-Link state
const shareTargetKey = shallowRef<string>(targetButtonKeys.value[0] ?? 'invoice')
const shareExpiryMinutes = shallowRef<number>(15)
const shareMaxUploads = shallowRef<number>(5)
const isCreatingShareLink = shallowRef<'handoff' | 'drop_link' | null>(null)
const shareLinkError = shallowRef<string | null>(null)
const shareLinkStatus = shallowRef<string | null>(null)
const copyAnnouncement = shallowRef<string>('')
const copyFailed = shallowRef(false)
const activeShareLink = shallowRef<ShareLinkSummary | null>(null)

const urlInputRef = useTemplateRef<HTMLInputElement>('shareUrlInputEl')
const cameraToggleRef = useTemplateRef<HTMLButtonElement>('cameraToggleEl')

watch(
  targetButtonKeys,
  (keys) => {
    if (shareTargetKey.value !== '' && !keys.includes(shareTargetKey.value)) {
      shareTargetKey.value = keys[0] ?? ''
    }
  },
)

// Collapsible camera capture preview (closed by default so permissions are never requested on mount)
const cameraPanelOpen = shallowRef(false)
const lastCaptureSummary = shallowRef<CapturedCameraSummary | null>(null)
const cameraStatus = shallowRef<string | null>(null)

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isDataLocality(value: unknown): value is ExecutionTrace['data_locality'] {
  return (
    value === 'browser' ||
    value === 'local_server' ||
    value === 'self_hosted' ||
    value === 'external'
  )
}

function isExecutionTrace(value: unknown): value is ExecutionTrace {
  if (!isPlainRecord(value)) {
    return false
  }
  const timings = value['stage_timings_ms']
  const isEmptyTimingsArray = Array.isArray(timings) && timings.length === 0
  const validTimings =
    isEmptyTimingsArray ||
    (isPlainRecord(timings) &&
      Object.values(timings).every((entry) => typeof entry === 'number' && Number.isFinite(entry)))
  const valid =
    typeof value['engine'] === 'string' &&
    typeof value['driver'] === 'string' &&
    isDataLocality(value['data_locality']) &&
    validTimings &&
    typeof value['cache_hit'] === 'boolean' &&
    typeof value['retry_count'] === 'number'
  if (valid && isEmptyTimingsArray) {
    value['stage_timings_ms'] = {}
  }
  return valid
}

function isPipelineStageSnapshotList(value: unknown): value is PipelineStageSnapshot[] {
  return (
    Array.isArray(value) &&
    value.every(
      (entry) =>
        isPlainRecord(entry) &&
        typeof entry['stage'] === 'string' &&
        typeof entry['duration_ms'] === 'number',
    )
  )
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

    if (isPlainRecord(data) && data['debug_enabled'] === true) {
      if (isExecutionTrace(data['trace'])) {
        activePipelineTrace.value = data['trace']
      }
      if (isPipelineStageSnapshotList(data['stage_snapshots'])) {
        activeStageSnapshots.value = data['stage_snapshots']
      }
    }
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

function isSafeShareUrl(raw: string | null): string | null {
  if (raw === null) {
    return null
  }
  const trimmed = raw.trim()
  if (trimmed.length === 0) {
    return null
  }
  if (
    trimmed.startsWith('https://') ||
    trimmed.startsWith('http://') ||
    (trimmed.startsWith('/') && !trimmed.startsWith('//'))
  ) {
    return trimmed
  }
  return null
}

function readOptionalNumber(record: Record<string, unknown>, key: string): number | null {
  const raw = record[key]
  return typeof raw === 'number' && Number.isFinite(raw) ? raw : null
}

function readOptionalString(record: Record<string, unknown>, key: string): string | null {
  const raw = record[key]
  return typeof raw === 'string' && raw.trim().length > 0 ? raw.trim() : null
}

function parseShareLinkResponse(
  kind: 'handoff' | 'drop_link',
  payload: unknown,
): ShareLinkSummary | null {
  if (!isPlainRecord(payload)) {
    return null
  }
  const id =
    readOptionalString(payload, 'id') ??
    readOptionalString(payload, kind === 'handoff' ? 'handoff_id' : 'drop_link_id') ??
    ''
  if (id.length === 0) {
    return null
  }

  const rawUrl =
    readOptionalString(payload, 'url') ??
    readOptionalString(payload, 'qr_url') ??
    readOptionalString(payload, 'upload_url')
  const rawUploadUrl = readOptionalString(payload, 'upload_url')
  const maxUploads =
    readOptionalNumber(payload, 'max_uploads') ??
    readOptionalNumber(payload, 'max_uses')
  const uploadCount = readOptionalNumber(payload, 'upload_count')
  const remainingUploads =
    readOptionalNumber(payload, 'remaining_uploads') ??
    (maxUploads !== null && uploadCount !== null ? Math.max(0, maxUploads - uploadCount) : maxUploads)

  return {
    kind,
    id,
    url: isSafeShareUrl(rawUrl),
    uploadUrl: isSafeShareUrl(rawUploadUrl),
    expiresAt: readOptionalString(payload, 'expires_at'),
    maxUploads,
    uploadCount,
    remainingUploads,
    targetKey: readOptionalString(payload, 'target_key'),
  }
}

function formatExpiry(iso: string | null): string {
  if (iso === null) {
    return 'No expiry'
  }
  const parsed = new Date(iso)
  if (Number.isNaN(parsed.getTime())) {
    return iso
  }
  return parsed.toLocaleString(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
  })
}

function formatBytes(bytes: number): string {
  if (bytes < 1024) {
    return `${bytes} B`
  }
  if (bytes < 1024 * 1024) {
    return `${(bytes / 1024).toFixed(1)} KB`
  }
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`
}

async function selectTarget(key: string): Promise<void> {
  selectedTargetKey.value = key
  targetError.value = null

  if (availableTargets.value.some((item) => item.key === key)) {
    targetAbortController?.abort()
    targetAbortController = null
    isLoadingTarget.value = false
    targetStatus.value = `Inspecting ${key} target schema.`
    return
  }

  targetAbortController?.abort()
  const controller = new AbortController()
  targetAbortController = controller

  isLoadingTarget.value = true
  targetStatus.value = `Loading schema for "${key}"...`

  try {
    const { data } = await ocrFetchJson<unknown>(
      joinOcrUrl(DEFAULT_OCR_PREFIX, `/targets/${encodeURIComponent(key)}/schema`),
      { method: 'GET', signal: controller.signal },
    )

    if (controller.signal.aborted) {
      return
    }

    if (!isPlainRecord(data) || typeof data['key'] !== 'string' || !Array.isArray(data['fields'])) {
      throw new Error(`Unexpected schema payload returned for target "${key}".`)
    }

    const rawRelations = Array.isArray(data['relations']) ? data['relations'] : []
    const schema = {
      ...data,
      relations: rawRelations,
    } as unknown as PlaygroundTargetSchema
    const withoutPrev = fetchedTargets.value.filter((item) => item.key !== schema.key)
    fetchedTargets.value = [...withoutPrev, schema]
    selectedTargetKey.value = schema.key
    targetStatus.value = `Loaded "${schema.label}" schema (${schema.fields.length} fields, ${schema.relations.length} relations).`
  } catch (cause) {
    if (isAbortError(cause)) {
      return
    }
    targetError.value =
      cause instanceof Error ? cause.message : `Unable to load schema for "${key}".`
    targetStatus.value = null
  } finally {
    if (targetAbortController === controller) {
      targetAbortController = null
      isLoadingTarget.value = false
    }
  }
}

async function handleCreateShareLink(kind: 'handoff' | 'drop_link'): Promise<void> {
  if (isCreatingShareLink.value !== null) {
    return
  }

  shareLinkAbortController?.abort()
  const controller = new AbortController()
  shareLinkAbortController = controller

  isCreatingShareLink.value = kind
  shareLinkError.value = null
  copyAnnouncement.value = ''
  copyFailed.value = false
  shareLinkStatus.value =
    kind === 'handoff'
      ? 'Creating mobile QR handoff link...'
      : 'Creating guest drop link...'

  const endpoint = kind === 'handoff' ? '/handoff' : '/drop-links'
  const clampedExpiry = Math.max(
    1,
    Math.min(kind === 'handoff' ? 60 : 10080, Math.round(Number(shareExpiryMinutes.value) || 15)),
  )
  const clampedMaxUploads =
    kind === 'handoff'
      ? 1
      : Math.max(1, Math.min(100, Math.round(Number(shareMaxUploads.value) || 5)))

  const payload: Record<string, unknown> = {
    expires_in_minutes: clampedExpiry,
    max_uploads: clampedMaxUploads,
  }
  if (shareTargetKey.value.length > 0) {
    payload['target_key'] = shareTargetKey.value
  }

  try {
    const { data } = await ocrFetchJson<unknown>(
      joinOcrUrl(DEFAULT_OCR_PREFIX, endpoint),
      {
        method: 'POST',
        signal: controller.signal,
        body: JSON.stringify(payload),
      },
    )

    if (controller.signal.aborted) {
      return
    }

    const parsed = parseShareLinkResponse(kind, data)
    if (parsed === null) {
      throw new Error(`Unexpected response from ${DEFAULT_OCR_PREFIX}${endpoint}.`)
    }

    activeShareLink.value = parsed
    shareLinkStatus.value =
      kind === 'handoff'
        ? `Created handoff link (${parsed.remainingUploads ?? 1} upload remaining).`
        : `Created guest drop link (${parsed.remainingUploads ?? clampedMaxUploads} uploads remaining).`
  } catch (cause) {
    if (isAbortError(cause)) {
      return
    }
    shareLinkError.value =
      cause instanceof Error
        ? cause.message
        : `Unable to create ${kind === 'handoff' ? 'handoff' : 'drop'} link.`
    shareLinkStatus.value = null
  } finally {
    if (shareLinkAbortController === controller) {
      shareLinkAbortController = null
      isCreatingShareLink.value = null
    }
  }
}

async function handleCopyShareUrl(): Promise<void> {
  const url = activeShareLink.value?.url
  if (!url) {
    return
  }

  if (copyTimer !== null) {
    clearTimeout(copyTimer)
    copyTimer = null
  }

  try {
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(url)
      copyFailed.value = false
      copyAnnouncement.value = 'Signed link copied to clipboard.'
    } else {
      throw new Error('Clipboard API unavailable.')
    }
  } catch {
    copyFailed.value = true
    copyAnnouncement.value = 'Clipboard unavailable. Select and copy the signed URL from the input field.'
    urlInputRef.value?.focus()
    urlInputRef.value?.select()
  }

  copyTimer = setTimeout(() => {
    copyAnnouncement.value = ''
    copyFailed.value = false
    copyTimer = null
  }, 4000)
}

async function handleCameraCaptured(blob: Blob, qualityMeta: CameraCaptureQualityMeta): Promise<void> {
  lastCaptureSummary.value = {
    sizeBytes: blob.size,
    mimeType: blob.type || 'image/jpeg',
    source: qualityMeta.source,
    sharpness: Math.round(qualityMeta.laplacian_variance),
    glarePercent: Math.round(qualityMeta.glare_ratio * 100),
    burstEvaluated: qualityMeta.burst_frames_evaluated,
    selectedFrameIndex: qualityMeta.selected_frame_index + 1,
  }
  cameraStatus.value = `Captured ${formatBytes(blob.size)} (${qualityMeta.source}, frame ${qualityMeta.selected_frame_index + 1} of ${qualityMeta.burst_frames_evaluated}).`
  cameraPanelOpen.value = false
  await nextTick()
  cameraToggleRef.value?.focus()
}

async function handleCameraCancel(): Promise<void> {
  cameraPanelOpen.value = false
  cameraStatus.value = 'Camera capture preview closed.'
  await nextTick()
  cameraToggleRef.value?.focus()
}

onBeforeUnmount(() => {
  debugAbortController?.abort()
  debugAbortController = null
  targetAbortController?.abort()
  targetAbortController = null
  shareLinkAbortController?.abort()
  shareLinkAbortController = null
  if (copyTimer !== null) {
    clearTimeout(copyTimer)
    copyTimer = null
  }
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
          Workspace D · v2.0
        </span>
      </div>
      <p class="mt-1.5 max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-300">
        Inspect offline Template Match Debugger scoring, live <code class="font-mono text-xs">OcrTarget</code> schemas, debug-gated pipeline traces, mobile handoff &amp; guest drop links, and runtime privacy profiles.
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
                  class="h-2.5 w-full overflow-hidden rounded-full border border-(--demo-control-border) bg-slate-200 dark:bg-slate-800"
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

    <!-- Live OcrTarget Playground (read-only schema visualizer, zero eval) -->
    <section aria-labelledby="target-playground-heading" class="demo-workspace-surface flex flex-col gap-4 p-5">
      <div class="flex flex-wrap items-end justify-between gap-4 border-b border-(--demo-border) pb-4">
        <div class="max-w-xl">
          <h2
            id="target-playground-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Live OcrTarget Playground
          </h2>
          <p class="mt-0.5 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
            Toggle registered targets to inspect declared fields, validation rules, sensitivity/PII flags, and relations (read-only schema metadata, zero eval).
          </p>
        </div>

        <div role="group" aria-label="Select OcrTarget schema" class="flex flex-wrap items-center gap-2">
          <button
            v-for="key in targetButtonKeys"
            :key="key"
            type="button"
            :aria-pressed="selectedTargetKey === key"
            class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg border px-3 py-1.5 text-xs font-semibold transition-colors"
            :class="
              selectedTargetKey === key
                ? 'border-teal-700 bg-teal-50 text-teal-950 dark:border-teal-400 dark:bg-teal-950/60 dark:text-teal-100'
                : 'border-(--demo-control-border) bg-(--demo-surface) text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800'
            "
            @click="selectTarget(key)"
          >
            {{ key }}
          </button>
        </div>
      </div>

      <div aria-live="polite" class="flex flex-col gap-2">
        <div
          v-if="targetError"
          role="alert"
          class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-xs text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
        >
          <span>{{ targetError }}</span>
          <div class="flex items-center gap-2">
            <button
              type="button"
              class="ocr-focus-ring min-h-7 rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="selectTarget(selectedTargetKey)"
            >
              Retry
            </button>
            <button
              type="button"
              class="ocr-focus-ring min-h-7 rounded px-2 py-0.5 text-xs font-medium underline underline-offset-2"
              @click="targetError = null"
            >
              Dismiss
            </button>
          </div>
        </div>
        <p
          v-if="targetStatus"
          role="status"
          class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-4 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
        >
          {{ targetStatus }}
        </p>
      </div>

      <div v-if="isLoadingTarget" role="status" class="flex flex-col gap-2.5">
        <div class="h-10 w-full animate-pulse rounded-lg bg-slate-200 dark:bg-slate-800" aria-hidden="true" />
        <div class="h-24 w-full animate-pulse rounded-lg bg-slate-200 dark:bg-slate-800" aria-hidden="true" />
        <span class="sr-only">Loading target schema</span>
      </div>

      <div
        v-else-if="!activeTargetSchema"
        class="rounded-lg border border-dashed border-(--demo-border) bg-(--demo-surface-inset) px-6 py-8 text-center"
      >
        <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
          No target schema loaded for <code class="font-mono">{{ selectedTargetKey }}</code>
        </p>
        <p class="mx-auto mt-1 max-w-md text-xs leading-relaxed text-slate-600 dark:text-slate-300">
          Select a target button above or click <strong>Load schema</strong> to inspect live field definitions and sensitivity flags from <code class="font-mono">/ocr/targets/{{ selectedTargetKey }}/schema</code>.
        </p>
        <button
          type="button"
          class="ocr-focus-ring mt-3 inline-flex min-h-8 items-center rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
          @click="selectTarget(selectedTargetKey)"
        >
          Load {{ selectedTargetKey }} schema
        </button>
      </div>

      <div v-else class="flex flex-col gap-4">
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-4 py-3">
          <div>
            <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-50">
              {{ activeTargetSchema.label }}
              <code class="ml-1.5 font-mono text-xs font-normal text-slate-600 dark:text-slate-400">
                {{ activeTargetSchema.key }}
              </code>
            </h3>
            <p v-if="activeTargetSchema.description" class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
              {{ activeTargetSchema.description }}
            </p>
          </div>
          <div class="flex flex-wrap items-center gap-1.5 text-[11px] font-semibold">
            <span
              class="rounded px-2 py-0.5"
              :class="activeTargetSchema.can_create ? 'ocr-confidence-high' : 'bg-slate-200 text-slate-800 dark:bg-slate-800 dark:text-slate-200'"
            >
              {{ activeTargetSchema.can_create ? 'Create enabled' : 'Create disabled' }}
            </span>
            <span
              v-if="activeTargetSchema.provenance_enabled"
              class="ocr-locality-local-server rounded px-2 py-0.5"
            >
              Provenance tracked
            </span>
            <span
              v-if="activeTargetSchema.requires_approval"
              class="ocr-severity-warning rounded px-2 py-0.5"
            >
              Four-eyes approval
            </span>
          </div>
        </div>

        <div class="overflow-x-auto rounded-lg border border-(--demo-border)">
          <table class="w-full min-w-[640px] border-collapse text-left text-xs">
            <caption class="sr-only">
              Target schema fields, types, attributes, and validation rules for {{ activeTargetSchema.label }}
            </caption>
            <thead class="border-b border-(--demo-border) bg-(--demo-surface-inset) font-semibold text-slate-700 dark:text-slate-300">
              <tr>
                <th scope="col" class="px-4 py-2.5">Field</th>
                <th scope="col" class="px-4 py-2.5">Type</th>
                <th scope="col" class="px-4 py-2.5">Attribute badges</th>
                <th scope="col" class="px-4 py-2.5">Validation rules</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-(--demo-border)">
              <tr v-if="activeTargetSchema.fields.length === 0">
                <td colspan="4" class="px-4 py-6 text-center text-slate-600 dark:text-slate-400">
                  No fields declared for this target.
                </td>
              </tr>
              <tr
                v-for="field in activeTargetSchema.fields"
                :key="field.key"
              >
                <th scope="row" class="px-4 py-2.5 align-top font-normal text-left">
                  <div class="font-semibold text-slate-900 dark:text-slate-50">
                    {{ field.label }}
                  </div>
                  <code class="font-mono text-[11px] text-slate-600 dark:text-slate-400">
                    {{ field.path ?? field.key }}
                  </code>
                </th>
                <td class="px-4 py-2.5 align-top font-mono text-slate-700 dark:text-slate-300">
                  {{ field.type }}
                </td>
                <td class="px-4 py-2.5 align-top">
                  <div class="flex flex-wrap gap-1">
                    <span
                      v-if="field.required"
                      class="ocr-severity-error rounded px-1.5 py-0.5 text-[11px] font-semibold"
                    >
                      Required
                    </span>
                    <span
                      v-if="field.sensitive"
                      class="ocr-severity-warning rounded px-1.5 py-0.5 text-[11px] font-semibold"
                    >
                      Sensitive
                    </span>
                    <span
                      v-if="field.pii"
                      class="ocr-locality-external rounded px-1.5 py-0.5 text-[11px] font-semibold"
                    >
                      PII
                    </span>
                    <span
                      v-if="field.computed"
                      class="ocr-locality-self-hosted rounded px-1.5 py-0.5 text-[11px] font-semibold"
                    >
                      Computed
                    </span>
                    <span
                      v-if="field.nullable"
                      class="rounded bg-slate-200 px-1.5 py-0.5 text-[11px] font-medium text-slate-800 dark:bg-slate-800 dark:text-slate-200"
                    >
                      Nullable
                    </span>
                    <span
                      v-if="!field.required && !field.sensitive && !field.pii && !field.computed && !field.nullable"
                      class="text-slate-600 dark:text-slate-400"
                    >
                      Standard
                    </span>
                  </div>
                </td>
                <td class="px-4 py-2.5 align-top">
                  <div v-if="resolveFieldRules(activeTargetSchema, field).length > 0" class="flex flex-wrap gap-1">
                    <code
                      v-for="(rule, ruleIdx) in resolveFieldRules(activeTargetSchema, field)"
                      :key="`${field.key}-rule-${ruleIdx}`"
                      class="rounded border border-(--demo-border) bg-(--demo-surface-inset) px-1.5 py-0.5 font-mono text-[10px] text-slate-800 dark:text-slate-200"
                    >
                      {{ rule }}
                    </code>
                  </div>
                  <span v-else class="text-slate-600 dark:text-slate-400">None</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="activeTargetSchema.relations.length > 0" class="flex flex-col gap-2">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-700 dark:text-slate-300">
            Relations ({{ activeTargetSchema.relations.length }})
          </h3>
          <ul class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
            <li
              v-for="relation in activeTargetSchema.relations"
              :key="relation.key"
              class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-3 text-xs"
            >
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-semibold text-slate-900 dark:text-slate-50">
                  {{ relation.label }}
                  <code class="ml-1 font-mono text-[11px] font-normal text-slate-600 dark:text-slate-400">
                    {{ relation.key }}
                  </code>
                </span>
                <span class="ocr-locality-local-server rounded px-1.5 py-0.5 font-mono text-[11px] font-semibold">
                  {{ relation.kind }}
                </span>
              </div>
              <div class="mt-2 flex flex-wrap gap-1.5 text-[11px]">
                <span
                  v-if="relation.required"
                  class="ocr-severity-error rounded px-1.5 py-0.5 font-semibold"
                >
                  Required
                </span>
                <span
                  v-if="relation.allow_create"
                  class="ocr-confidence-high rounded px-1.5 py-0.5 font-semibold"
                >
                  Allow create
                </span>
                <span
                  v-if="relation.fields && relation.fields.length > 0"
                  class="rounded bg-slate-200 px-1.5 py-0.5 text-slate-800 dark:bg-slate-800 dark:text-slate-200 tabular-nums"
                >
                  {{ relation.fields.length }} nested fields
                </span>
              </div>
            </li>
          </ul>
        </div>
      </div>
    </section>

    <!-- Pipeline Debug Inspector (explicit debug-only gating) -->
    <section aria-labelledby="pipeline-inspector-heading" class="demo-workspace-surface flex flex-col gap-4 p-5">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-(--demo-border) pb-3">
        <div>
          <h2
            id="pipeline-inspector-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Pipeline Debug Inspector
          </h2>
          <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300">
            Execution trace waterfall and stage snapshots are strictly hidden unless debug mode is enabled.
          </p>
        </div>

        <label
          :for="pipelineDebugToggleId"
          class="inline-flex min-h-8 cursor-pointer items-center gap-2 rounded-lg border border-(--demo-control-border) bg-(--demo-surface-inset) px-3 py-1.5 text-xs font-semibold text-slate-800 dark:text-slate-100"
        >
          <input
            :id="pipelineDebugToggleId"
            v-model="showPipelineInspector"
            type="checkbox"
            class="ocr-focus-ring h-4 w-4 accent-teal-700 dark:accent-teal-400"
          />
          <span>Show Pipeline Debug Inspector</span>
        </label>
      </div>

      <p
        v-if="!showPipelineInspector"
        role="status"
        class="rounded-lg border border-dashed border-(--demo-border) bg-(--demo-surface-inset) px-4 py-5 text-xs text-slate-600 dark:text-slate-300"
      >
        Debug inspector is hidden by default (<code class="font-mono">debugEnabled={{ debugEnabled }}</code>). Toggle <strong>Show Pipeline Debug Inspector</strong> to inspect stage timings and cache metadata.
      </p>

      <OcrPipelineInspector
        v-else-if="activePipelineTrace"
        :trace="activePipelineTrace"
        :stage-snapshots="activeStageSnapshots"
        :debug-enabled="showPipelineInspector"
      />

      <div
        v-else
        class="rounded-lg border border-dashed border-(--demo-border) bg-(--demo-surface-inset) px-6 py-6 text-center text-xs text-slate-600 dark:text-slate-300"
      >
        Debug inspector is enabled, but no <code class="font-mono">pipelineTrace</code> prop was provided by this route yet.
      </div>
    </section>

    <!-- QR Mobile Handoff & Guest Drop-Link Demo -->
    <section aria-labelledby="share-links-heading" class="demo-workspace-surface flex flex-col gap-4 p-5">
      <div class="border-b border-(--demo-border) pb-3">
        <h2
          id="share-links-heading"
          class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
        >
          QR Mobile Handoff &amp; Guest Drop Links
        </h2>
        <p class="mt-0.5 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
          Generate short-lived signed URLs via <code class="font-mono">POST /ocr/handoff</code> or <code class="font-mono">POST /ocr/drop-links</code> for mobile camera capture or external guest uploads.
        </p>
      </div>

      <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="flex flex-col gap-1">
          <label
            :for="shareTargetSelectId"
            class="text-xs font-medium text-slate-700 dark:text-slate-300"
          >
            Target key
          </label>
          <select
            :id="shareTargetSelectId"
            v-model="shareTargetKey"
            class="demo-control-input min-h-8 px-2.5 py-1.5 text-xs font-medium"
          >
            <option
              v-for="key in targetButtonKeys"
              :key="key"
              :value="key"
            >
              {{ key }}
            </option>
            <option value="">None (raw scan)</option>
          </select>
        </div>

        <div class="flex flex-col gap-1">
          <label
            :for="shareExpiryId"
            class="text-xs font-medium text-slate-700 dark:text-slate-300"
          >
            Expiry (minutes)
          </label>
          <input
            :id="shareExpiryId"
            v-model.number="shareExpiryMinutes"
            type="number"
            min="1"
            max="10080"
            class="demo-control-input min-h-8 px-2.5 py-1.5 text-xs tabular-nums"
          />
        </div>

        <div class="flex flex-col gap-1">
          <label
            :for="shareMaxUploadsId"
            class="text-xs font-medium text-slate-700 dark:text-slate-300"
          >
            Drop-link max uploads
          </label>
          <input
            :id="shareMaxUploadsId"
            v-model.number="shareMaxUploads"
            type="number"
            min="1"
            max="100"
            class="demo-control-input min-h-8 px-2.5 py-1.5 text-xs tabular-nums"
          />
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-2.5">
        <button
          type="button"
          :disabled="isCreatingShareLink !== null"
          :aria-busy="isCreatingShareLink === 'handoff'"
          class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
          @click="handleCreateShareLink('handoff')"
        >
          {{ isCreatingShareLink === 'handoff' ? 'Creating handoff...' : 'Create mobile handoff link' }}
        </button>

        <button
          type="button"
          :disabled="isCreatingShareLink !== null"
          :aria-busy="isCreatingShareLink === 'drop_link'"
          class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3.5 py-1.5 text-xs font-semibold text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
          @click="handleCreateShareLink('drop_link')"
        >
          {{ isCreatingShareLink === 'drop_link' ? 'Creating drop link...' : 'Create guest drop link' }}
        </button>

        <button
          ref="cameraToggleEl"
          type="button"
          :aria-expanded="cameraPanelOpen"
          :aria-controls="cameraPanelOpen ? cameraPanelId : undefined"
          class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface-inset) px-3.5 py-1.5 text-xs font-semibold text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
          @click="cameraPanelOpen = !cameraPanelOpen"
        >
          {{ cameraPanelOpen ? 'Hide Live Camera Capture' : 'Try Live Camera Capture' }}
        </button>
      </div>

      <!-- Share Link Live Feedback -->
      <div aria-live="polite" class="flex flex-col gap-2">
        <div
          v-if="shareLinkError"
          role="alert"
          class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-xs text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
        >
          <span>{{ shareLinkError }}</span>
          <button
            type="button"
            class="ocr-focus-ring min-h-7 rounded px-2 py-0.5 text-xs font-medium underline underline-offset-2"
            @click="shareLinkError = null"
          >
            Dismiss
          </button>
        </div>
        <p
          v-if="shareLinkStatus"
          role="status"
          class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-4 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
        >
          {{ shareLinkStatus }}
        </p>
        <p
          v-if="cameraStatus"
          role="status"
          class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-4 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
        >
          {{ cameraStatus }}
        </p>
      </div>

      <!-- Copyable Signed URL Card (no external QR lib) -->
      <div
        v-if="activeShareLink"
        class="flex flex-col gap-4 rounded-lg border border-(--demo-control-border) bg-(--demo-surface-inset) p-4 sm:flex-row sm:items-start"
      >
        <div class="flex shrink-0 flex-col items-center gap-1.5 rounded-lg border border-(--demo-border) bg-(--demo-surface) p-3 text-slate-800 dark:text-slate-100">
          <svg
            class="h-16 w-16"
            viewBox="0 0 64 64"
            fill="none"
            stroke="currentColor"
            stroke-width="2.5"
            aria-hidden="true"
          >
            <rect x="6" y="6" width="18" height="18" rx="2" />
            <rect x="12" y="12" width="6" height="6" fill="currentColor" />
            <rect x="40" y="6" width="18" height="18" rx="2" />
            <rect x="46" y="12" width="6" height="6" fill="currentColor" />
            <rect x="6" y="40" width="18" height="18" rx="2" />
            <rect x="12" y="46" width="6" height="6" fill="currentColor" />
            <rect x="30" y="30" width="6" height="6" fill="currentColor" />
            <rect x="40" y="30" width="6" height="6" fill="currentColor" />
            <rect x="50" y="30" width="6" height="6" fill="currentColor" />
            <rect x="30" y="40" width="6" height="6" fill="currentColor" />
            <rect x="42" y="42" width="14" height="6" fill="currentColor" />
            <rect x="30" y="50" width="10" height="6" fill="currentColor" />
            <rect x="46" y="52" width="10" height="4" fill="currentColor" />
          </svg>
          <span class="text-[11px] font-medium text-slate-700 dark:text-slate-300">
            Share link
          </span>
        </div>

        <div class="flex min-w-0 flex-1 flex-col gap-3">
          <div class="flex flex-wrap items-center gap-2">
            <span class="ocr-locality-local-server rounded px-2 py-0.5 text-xs font-semibold">
              {{ activeShareLink.kind === 'handoff' ? 'Mobile Handoff' : 'Guest Drop Link' }}
            </span>
            <code class="font-mono text-[11px] text-slate-600 dark:text-slate-400">
              {{ activeShareLink.id }}
            </code>
          </div>

          <div v-if="activeShareLink.url" class="flex flex-col gap-1">
            <label
              :for="shareUrlInputId"
              class="text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              Signed URL (copy to open on mobile)
            </label>
            <div class="flex flex-wrap items-center gap-2">
              <input
                :id="shareUrlInputId"
                ref="shareUrlInputEl"
                type="text"
                readonly
                :value="activeShareLink.url"
                class="demo-control-input min-h-8 min-w-0 flex-1 px-2.5 py-1.5 font-mono text-xs"
              />
              <button
                type="button"
                class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
                @click="handleCopyShareUrl"
              >
                Copy signed URL
              </button>
              <span
                v-if="copyAnnouncement"
                role="status"
                class="text-xs font-medium"
                :class="copyFailed ? 'text-amber-900 dark:text-amber-200' : 'text-emerald-800 dark:text-emerald-300'"
              >
                {{ copyAnnouncement }}
              </span>
            </div>
          </div>

          <p v-else class="text-xs text-slate-700 dark:text-slate-300">
            Link record created, though no signed URL was returned by the server route resolver.
          </p>

          <dl class="grid grid-cols-1 gap-2 text-xs sm:grid-cols-3">
            <div>
              <dt class="font-medium text-slate-600 dark:text-slate-400">Expires</dt>
              <dd class="mt-0.5 font-semibold text-slate-900 dark:text-slate-100">
                {{ formatExpiry(activeShareLink.expiresAt) }}
              </dd>
            </div>
            <div>
              <dt class="font-medium text-slate-600 dark:text-slate-400">Remaining quota</dt>
              <dd class="mt-0.5 font-semibold tabular-nums text-slate-900 dark:text-slate-100">
                {{ activeShareLink.remainingUploads ?? '—' }} / {{ activeShareLink.maxUploads ?? '—' }}
              </dd>
            </div>
            <div>
              <dt class="font-medium text-slate-600 dark:text-slate-400">Target</dt>
              <dd class="mt-0.5 font-mono font-semibold text-slate-900 dark:text-slate-100">
                {{ activeShareLink.targetKey ?? 'Raw scan' }}
              </dd>
            </div>
          </dl>
        </div>
      </div>

      <!-- Last Camera Capture Metadata -->
      <dl
        v-if="lastCaptureSummary"
        class="grid grid-cols-2 gap-3 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-3 text-xs sm:grid-cols-4"
      >
        <div>
          <dt class="text-slate-600 dark:text-slate-400">Capture source</dt>
          <dd class="font-mono font-semibold text-slate-900 dark:text-slate-50">
            {{ lastCaptureSummary.source }}
          </dd>
        </div>
        <div>
          <dt class="text-slate-600 dark:text-slate-400">Size / type</dt>
          <dd class="font-semibold tabular-nums text-slate-900 dark:text-slate-50">
            {{ formatBytes(lastCaptureSummary.sizeBytes) }} · {{ lastCaptureSummary.mimeType }}
          </dd>
        </div>
        <div>
          <dt class="text-slate-600 dark:text-slate-400">Sharpness / glare</dt>
          <dd class="font-semibold tabular-nums text-slate-900 dark:text-slate-50">
            {{ lastCaptureSummary.sharpness }} / {{ lastCaptureSummary.glarePercent }}%
          </dd>
        </div>
        <div>
          <dt class="text-slate-600 dark:text-slate-400">Selected frame</dt>
          <dd class="font-semibold tabular-nums text-slate-900 dark:text-slate-50">
            {{ lastCaptureSummary.selectedFrameIndex }} of {{ lastCaptureSummary.burstEvaluated }}
          </dd>
        </div>
      </dl>

      <!-- Collapsible Camera Capture Panel (v-if prevents permission request on mount) -->
      <div v-if="cameraPanelOpen" :id="cameraPanelId" class="pt-1">
        <OcrMobileCameraCapture
          @captured="handleCameraCaptured"
          @cancel="handleCameraCancel"
        />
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
            <caption class="sr-only">
              AI provider privacy profiles, data locality, consent requirements, and runtime status
            </caption>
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
                <th scope="row" class="px-5 py-3 text-left font-medium text-slate-900 dark:text-slate-50">
                  {{ provider.label }}
                </th>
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
