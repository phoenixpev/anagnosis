<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { isAbortError, ocrFetch, useOcrBatchInbox } from '@phoenixpev/anagnosis'
import type { OcrBatchSummary, OcrExtractionItem } from '@phoenixpev/anagnosis'
import { OcrBatchInbox } from '@phoenixpev/anagnosis/components'
import { computed, effectScope, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue'
import type { EffectScope } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'

defineOptions({ layout: DemoLayout })

interface DemoReviewerOption {
  id: string | number
  name: string
  email?: string
  role?: string
  is_current?: boolean
}

interface CurrentDemoUser {
  id: number
  name: string
  email: string
}

interface QueueLane {
  id: OcrBatchSummary['status']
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

interface DemoExtractionItem extends OcrExtractionItem {
  committed_by_name?: string | null
  approved_by_name?: string | null
}

const {
  batches = [],
  activeBatchId = null,
  extractions = [],
  targetKey = null,
  currentUser = null,
  fourEyesDemoUsers = [],
  canSwitchReviewer = false,
  fourEyesEnabled = true,
  demoReviewers = [],
  currentReviewerId = null,
  reviewerSwitchUrl = null,
} = defineProps<{
  batches?: OcrBatchSummary[]
  activeBatchId?: string | null
  extractions?: DemoExtractionItem[]
  targetKey?: string | null
  currentUser?: CurrentDemoUser | null
  fourEyesDemoUsers?: readonly DemoReviewerOption[]
  canSwitchReviewer?: boolean
  fourEyesEnabled?: boolean
  demoReviewers?: readonly DemoReviewerOption[]
  currentReviewerId?: string | number | null
  reviewerSwitchUrl?: string | null
}>()

const reviewerSelectId = useId()
const approvalNoteId = useId()

function resolveSelectedBatchId(
  list: readonly OcrBatchSummary[],
  preferredId: string | null,
): string | null {
  if (preferredId !== null && list.some((batch) => batch.id === preferredId)) {
    return preferredId
  }
  return list[0]?.id ?? null
}

const localBatches = ref<OcrBatchSummary[]>([...batches])
const localExtractions = ref<DemoExtractionItem[]>([...extractions])
const selectedBatchId = shallowRef<string | null>(
  resolveSelectedBatchId(batches, activeBatchId),
)
const isSeeding = shallowRef(false)
const seedError = shallowRef<string | null>(null)
const statusMessage = shallowRef<string | null>(null)
const activeExtraction = shallowRef<DemoExtractionItem | null>(
  extractions[0] ?? null,
)
const inboxSyncKey = shallowRef(0)

const effectiveReviewers = computed<readonly DemoReviewerOption[]>(() =>
  fourEyesDemoUsers.length > 0 ? fourEyesDemoUsers : demoReviewers,
)

const effectiveCurrentReviewerId = computed<string | number | null>(() => {
  if (currentUser !== null && currentUser !== undefined) {
    return currentUser.id
  }
  const flagged = fourEyesDemoUsers.find((user) => user.is_current)
  if (flagged !== undefined) {
    return flagged.id
  }
  return currentReviewerId
})

const effectiveReviewerSwitchUrl = computed<string | null>(() => {
  if (reviewerSwitchUrl) {
    return reviewerSwitchUrl
  }
  return canSwitchReviewer ? '/batch/switch-reviewer' : null
})

const showReviewerSwitcher = computed<boolean>(() => (
  effectiveReviewers.value.length > 0 &&
  (canSwitchReviewer || Boolean(reviewerSwitchUrl) || demoReviewers.length > 0)
))

function resolveInitialReviewerId(): string {
  if (effectiveCurrentReviewerId.value !== null && effectiveCurrentReviewerId.value !== undefined) {
    return String(effectiveCurrentReviewerId.value)
  }
  const first = effectiveReviewers.value[0]
  return first !== undefined ? String(first.id) : ''
}

// Four-eyes dual approval state (headless composable with heartbeat disabled so OcrBatchInbox owns polling)
const approvalNoteInput = shallowRef<string>('')
const fourEyesNotice = shallowRef<string | null>(null)
const dismissedFourEyesError = shallowRef<string | null>(null)
const isSwitchingReviewer = shallowRef(false)
const selectedReviewerId = shallowRef<string>(resolveInitialReviewerId())

const activeBatch = computed<OcrBatchSummary | null>(() => {
  const id = selectedBatchId.value
  if (id === null) {
    return null
  }
  return localBatches.value.find((batch) => batch.id === id) ?? null
})

let isUnmounted = false
let fourEyesScope: EffectScope | null = null

function createFourEyesInbox(
  initialBatch: OcrBatchSummary | null,
  initialExtractions: readonly DemoExtractionItem[],
): ReturnType<typeof useOcrBatchInbox> {
  fourEyesScope?.stop()
  const scope = effectScope()
  fourEyesScope = scope
  const inbox = scope.run(() =>
    useOcrBatchInbox(selectedBatchId, {
      targetKey: computed(() => activeBatch.value?.target_key ?? targetKey),
      autoStartHeartbeat: false,
      initialBatch,
      initialExtractions,
    }),
  )
  if (inbox === undefined) {
    throw new Error('Failed to initialize four-eyes inbox scope.')
  }
  return inbox
}

const fourEyesInbox = shallowRef(
  createFourEyesInbox(
    batches.find((batch) => batch.id === resolveSelectedBatchId(batches, activeBatchId)) ?? null,
    extractions,
  ),
)

let seedAbortController: AbortController | null = null

watch(
  [effectiveCurrentReviewerId, effectiveReviewers],
  ([nextId, list]) => {
    if (nextId !== null && nextId !== undefined) {
      selectedReviewerId.value = String(nextId)
    } else if (
      selectedReviewerId.value === '' ||
      !list.some((item) => String(item.id) === selectedReviewerId.value)
    ) {
      selectedReviewerId.value = list[0] !== undefined ? String(list[0].id) : ''
    }
  },
)

watch(
  () => batches,
  (next) => {
    localBatches.value = [...next]
    if (
      selectedBatchId.value === null ||
      !next.some((batch) => batch.id === selectedBatchId.value)
    ) {
      selectedBatchId.value = resolveSelectedBatchId(next, activeBatchId)
    }
  },
)

watch(
  () => activeBatchId,
  (nextId) => {
    if (nextId !== null && localBatches.value.some((batch) => batch.id === nextId)) {
      selectedBatchId.value = nextId
    }
  },
)

watch(
  () => extractions,
  (next) => {
    localExtractions.value = [...next]
    const currentId = activeExtraction.value?.id
    if (currentId !== undefined) {
      const fresh = next.find((item) => item.id === currentId)
      if (fresh !== undefined) {
        activeExtraction.value = fresh
      }
    }
  },
)

const laneCounts = computed<Record<QueueLane['id'], number>>(() => {
  const counts: Record<QueueLane['id'], number> = {
    pending: 0,
    processing: 0,
    ready_for_review: 0,
    completed: 0,
    failed: 0,
  }
  for (const batch of localBatches.value) {
    if (batch.status === 'pending') counts.pending += 1
    else if (batch.status === 'processing') counts.processing += 1
    else if (batch.status === 'ready_for_review') counts.ready_for_review += 1
    else if (batch.status === 'completed') counts.completed += 1
    else if (batch.status === 'failed') counts.failed += 1
  }
  return counts
})

const activeBatchExtractions = computed<DemoExtractionItem[] | undefined>(() => {
  const id = selectedBatchId.value
  if (id === null) {
    return undefined
  }
  const matches = localExtractions.value.filter((item) => item.batch_id === id)
  return matches.length > 0 ? matches : undefined
})

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isBatchSummary(value: unknown): value is OcrBatchSummary {
  if (!isPlainRecord(value)) {
    return false
  }
  return typeof value['id'] === 'string' && typeof value['status'] === 'string'
}

function isBatchList(value: unknown): value is OcrBatchSummary[] {
  return Array.isArray(value) && value.every(isBatchSummary)
}

function isExtractionList(value: unknown): value is OcrExtractionItem[] {
  return Array.isArray(value) && value.every((entry) => isPlainRecord(entry) && typeof entry['id'] === 'string')
}

function batchStatusClass(status: OcrBatchSummary['status']): string {
  if (status === 'completed') return 'ocr-confidence-high'
  if (status === 'failed') return 'ocr-severity-error'
  if (status === 'ready_for_review') return 'ocr-confidence-medium'
  return 'bg-slate-200/80 text-slate-800 dark:bg-slate-800 dark:text-slate-200'
}

function batchStatusLabel(status: OcrBatchSummary['status']): string {
  if (status === 'ready_for_review') return 'Ready for review'
  if (status === 'completed') return 'Completed'
  if (status === 'processing') return 'Processing'
  if (status === 'failed') return 'Failed'
  return 'Pending'
}

function selectBatch(batchId: string): void {
  selectedBatchId.value = batchId
  const firstInBatch = localExtractions.value.find((item) => item.batch_id === batchId) ?? null
  activeExtraction.value = firstInBatch
  fourEyesNotice.value = null
  dismissedFourEyesError.value = null
  fourEyesInbox.value.dismissLockConflict()
  statusMessage.value = `Opened batch ${batchId}.`
}

function handleBatchCompleted(completed: OcrBatchSummary): void {
  const index = localBatches.value.findIndex((item) => item.id === completed.id)
  if (index >= 0) {
    const next = [...localBatches.value]
    next[index] = completed
    localBatches.value = next
  }
  statusMessage.value = `Batch ${completed.id} completed.`
}

function handleExtractionSelected(extraction: OcrExtractionItem): void {
  const previousId = activeExtraction.value?.id ?? null
  mergeExtractions([extraction])
  activeExtraction.value = extraction
  if (previousId !== extraction.id) {
    fourEyesNotice.value = null
    dismissedFourEyesError.value = null
    fourEyesInbox.value.dismissLockConflict()
  }
  const label = extraction.original_filename ?? extraction.id
  statusMessage.value = `Reviewing ${label}.`
}

function mergeExtractions(incoming: readonly DemoExtractionItem[]): void {
  if (incoming.length === 0) {
    return
  }
  const byId = new Map<string, DemoExtractionItem>()
  for (const item of localExtractions.value) {
    byId.set(item.id, item)
  }
  for (const item of incoming) {
    const existing = byId.get(item.id)
    byId.set(
      item.id,
      existing !== undefined
        ? {
            ...existing,
            ...item,
            committed_by_name:
              item.committed_by_name !== undefined
                ? item.committed_by_name
                : existing.committed_by_user_id === item.committed_by_user_id
                  ? existing.committed_by_name
                  : null,
            approved_by_name:
              item.approved_by_name !== undefined
                ? item.approved_by_name
                : existing.approved_by_user_id === item.approved_by_user_id
                  ? existing.approved_by_name
                  : null,
          }
        : item,
    )
  }
  localExtractions.value = Array.from(byId.values())
}

const currentReviewer = computed<DemoReviewerOption | null>(() => {
  const list = effectiveReviewers.value
  if (list.length === 0) {
    return null
  }
  return list.find((item) => String(item.id) === selectedReviewerId.value) ?? null
})

const fourEyesTarget = computed<DemoExtractionItem | null>(() => {
  const current = activeExtraction.value
  if (current === null) {
    return activeBatchExtractions.value?.[0] ?? null
  }
  return localExtractions.value.find((item) => item.id === current.id) ?? current
})

const isFourEyesTerminal = computed<boolean>(() => {
  const status = fourEyesTarget.value?.status
  return status === 'committed' || status === 'rejected'
})

const canRunFourEyesAction = computed<boolean>(() => (
  fourEyesTarget.value !== null &&
  !isFourEyesTerminal.value &&
  !fourEyesInbox.value.isSaving.value &&
  fourEyesInbox.value.lockConflict.value === null
))

const canRequestApproval = computed<boolean>(() => (
  canRunFourEyesAction.value &&
  fourEyesTarget.value?.status !== 'pending_approval'
))

const canDecideFourEyes = computed<boolean>(() => (
  canRunFourEyesAction.value &&
  fourEyesTarget.value?.status === 'pending_approval'
))

const visibleFourEyesError = computed<string | null>(() => {
  const err = fourEyesInbox.value.error.value
  if (err === null || err === dismissedFourEyesError.value) {
    return null
  }
  return err
})

function readInboxErrorCode(inbox: object): string | null {
  if (!('errorCode' in inbox)) {
    return null
  }
  const field = inbox.errorCode
  if (typeof field === 'object' && field !== null && 'value' in field && typeof field.value === 'string') {
    return field.value
  }
  return typeof field === 'string' ? field : null
}

const isSelfApprovalError = computed<boolean>(() => {
  if (visibleFourEyesError.value === null) {
    return false
  }
  const errorCode = readInboxErrorCode(fourEyesInbox.value)
  if (errorCode !== null) {
    return errorCode === 'four_eyes_self_approval_forbidden'
  }
  return /self[- ]?approval/i.test(visibleFourEyesError.value)
})

function formatReviewerName(
  name: string | null | undefined,
  userId: string | number | null,
): string {
  if (typeof name === 'string' && name.trim().length > 0) {
    return name.trim()
  }
  if (userId !== null && userId !== undefined && userId !== '') {
    const match = effectiveReviewers.value.find(
      (reviewer) => String(reviewer.id) === String(userId),
    )
    if (match !== undefined && match.name.trim().length > 0) {
      return match.name.trim()
    }
    return 'Unknown reviewer'
  }
  return '—'
}

function approvalStatusMeta(status: OcrExtractionItem['status']): {
  label: string
  icon: string
  badgeClass: string
} {
  if (status === 'committed') {
    return { label: 'Committed', icon: '✓', badgeClass: 'ocr-confidence-high' }
  }
  if (status === 'pending_approval') {
    return { label: 'Pending approval', icon: '⧗', badgeClass: 'ocr-severity-warning' }
  }
  if (status === 'rejected') {
    return { label: 'Rejected', icon: '✕', badgeClass: 'ocr-severity-error' }
  }
  if (status === 'needs_clarification') {
    return { label: 'Needs clarification', icon: '?', badgeClass: 'ocr-confidence-medium' }
  }
  if (status === 'needs_review') {
    return { label: 'Needs review', icon: '•', badgeClass: 'ocr-confidence-medium' }
  }
  return { label: 'Draft', icon: '•', badgeClass: 'bg-slate-200/80 text-slate-800 dark:bg-slate-800 dark:text-slate-200' }
}

function formatIsoTimestamp(value: string | null): string | null {
  if (!value) {
    return null
  }
  const parsed = new Date(value)
  if (Number.isNaN(parsed.getTime())) {
    return value
  }
  return parsed.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
}

async function ensureExtractionTrackedForFourEyes(target: DemoExtractionItem): Promise<boolean> {
  const tracked = fourEyesInbox.value.extractions.value.find((item) => item.id === target.id)
  if (
    tracked !== undefined &&
    tracked.version_lock === target.version_lock &&
    tracked.status === target.status
  ) {
    return true
  }
  const loaded = await fourEyesInbox.value.reloadLatest(target.id)
  if (loaded === null) {
    return false
  }
  mergeExtractions([loaded])
  activeExtraction.value = localExtractions.value.find((item) => item.id === loaded.id) ?? loaded
  return true
}

function applyFourEyesResult(updated: DemoExtractionItem, verb: string): void {
  mergeExtractions([updated])
  activeExtraction.value = localExtractions.value.find((item) => item.id === updated.id) ?? updated
  approvalNoteInput.value = ''
  const label = updated.original_filename ?? updated.id
  const message = `${verb} ${label} (status: ${approvalStatusMeta(updated.status).label}, v${updated.version_lock}).`
  fourEyesNotice.value = message
  statusMessage.value = message
}

async function handleFourEyesAction(
  action: 'request_approval' | 'approve' | 'reject',
): Promise<void> {
  const target = fourEyesTarget.value
  if (target === null || fourEyesInbox.value.isSaving.value) {
    return
  }

  fourEyesNotice.value = null
  dismissedFourEyesError.value = null

  const ready = await ensureExtractionTrackedForFourEyes(target)
  if (!ready) {
    return
  }

  const note = approvalNoteInput.value.trim() || undefined
  let updated: OcrExtractionItem | null = null
  let verb = 'Updated'

  if (action === 'request_approval') {
    verb = 'Requested approval for'
    updated = await fourEyesInbox.value.requestApproval(target.id, note)
  } else if (action === 'approve') {
    verb = 'Approved (four-eyes)'
    updated = await fourEyesInbox.value.approveFourEyes(target.id, note)
  } else {
    verb = 'Rejected (four-eyes)'
    updated = await fourEyesInbox.value.rejectFourEyes(target.id, note)
  }

  if (updated !== null) {
    applyFourEyesResult(updated, verb)
  }
}

async function handleFourEyesReloadLatest(): Promise<void> {
  const targetId = fourEyesInbox.value.lockConflict.value?.extraction_id ?? fourEyesTarget.value?.id
  if (!targetId) {
    return
  }
  dismissedFourEyesError.value = null
  const reloaded = await fourEyesInbox.value.reloadLatest(targetId)
  if (reloaded !== null) {
    mergeExtractions([reloaded])
    activeExtraction.value = localExtractions.value.find((item) => item.id === reloaded.id) ?? reloaded
    fourEyesNotice.value = `Reloaded latest version (v${reloaded.version_lock}).`
    statusMessage.value = fourEyesNotice.value
  }
}

function handleSwitchReviewer(): void {
  const chosen = currentReviewer.value
  if (chosen === null || isSwitchingReviewer.value) {
    return
  }

  const targetUrl = effectiveReviewerSwitchUrl.value
  if (targetUrl) {
    const isBatchSwitchEndpoint =
      targetUrl === '/batch/switch-reviewer' || targetUrl.endsWith('/batch/switch-reviewer')

    let payload: { email: string; batch_id: string | null } | { reviewer_id: string | number }
    if (isBatchSwitchEndpoint) {
      if (!chosen.email) {
        seedError.value = 'Selected reviewer is missing an email address required for switching.'
        return
      }
      payload = { email: chosen.email, batch_id: selectedBatchId.value }
    } else {
      payload = chosen.email
        ? { email: chosen.email, batch_id: selectedBatchId.value }
        : { reviewer_id: chosen.id }
    }

    isSwitchingReviewer.value = true
    seedError.value = null
    statusMessage.value = `Switching active reviewer to ${chosen.name}...`
    router.post(
      targetUrl,
      payload,
      {
        preserveScroll: true,
        onError: (errors) => {
          const first = Object.values(errors)[0]
          seedError.value = first ?? 'Unable to switch reviewer.'
        },
        onSuccess: (page) => {
          if (isUnmounted) {
            return
          }
          // Hydrate from the fresh Inertia page props returned by GET /batch instead of calling
          // reloadLatest() (GET /ocr/extractions/{id} is owner-scoped and 404s for non-owner reviewers),
          // and keep preserveState: true so OcrBatchInbox does not remount and fire an owner-scoped
          // heartbeat 404 while preserving the in-region reviewer switch status notice.
          const nextProps: Record<string, unknown> = isPlainRecord(page.props) ? page.props : {}
          const rawBatches = nextProps['batches']
          const nextBatches = isBatchList(rawBatches) ? rawBatches : localBatches.value
          const rawActiveBatchId = nextProps['activeBatchId']
          const preferredBatchId =
            typeof rawActiveBatchId === 'string' || rawActiveBatchId === null
              ? rawActiveBatchId
              : selectedBatchId.value
          const nextSelectedBatchId = resolveSelectedBatchId(nextBatches, preferredBatchId)
          const rawExtractions = nextProps['extractions']
          const nextExtractions = isExtractionList(rawExtractions)
            ? rawExtractions
            : localExtractions.value

          localBatches.value = [...nextBatches]
          localExtractions.value = [...nextExtractions]
          selectedBatchId.value = nextSelectedBatchId

          const previousExtractionId = activeExtraction.value?.id
          activeExtraction.value =
            (previousExtractionId !== undefined
              ? nextExtractions.find((item) => item.id === previousExtractionId)
              : undefined) ??
            nextExtractions.find((item) => item.batch_id === nextSelectedBatchId) ??
            nextExtractions[0] ??
            null

          const nextInitialBatch =
            nextBatches.find((batch) => batch.id === nextSelectedBatchId) ?? null
          fourEyesInbox.value = createFourEyesInbox(nextInitialBatch, nextExtractions)
          dismissedFourEyesError.value = null
          fourEyesNotice.value = `Switched active reviewer to ${chosen.name}.`
          statusMessage.value = fourEyesNotice.value
        },
        onFinish: () => {
          isSwitchingReviewer.value = false
        },
      },
    )
    return
  }

  fourEyesNotice.value = `Selected reviewer "${chosen.name}" locally. Server-side session switching activates when backend enables canSwitchReviewer or provides reviewerSwitchUrl.`
  statusMessage.value = fourEyesNotice.value
}

async function handleSeedSampleBatch(): Promise<void> {
  if (isSeeding.value) {
    return
  }

  seedAbortController?.abort()
  const controller = new AbortController()
  seedAbortController = controller

  isSeeding.value = true
  seedError.value = null
  statusMessage.value = 'Creating sample batch (3 docs)...'

  try {
    const response = await ocrFetch('/demo/batches/seed-sample', {
      method: 'POST',
      signal: controller.signal,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({}),
    })

    if (controller.signal.aborted) {
      return
    }

    const contentType = response.headers.get('content-type') ?? ''
    if (contentType.includes('json')) {
      const payload: unknown = await response.json()
      if (isPlainRecord(payload)) {
        const createdBatch = isBatchSummary(payload['batch'])
          ? payload['batch']
          : isBatchSummary(payload)
            ? payload
            : null

        const createdExtractions = isExtractionList(payload['extractions'])
          ? payload['extractions']
          : []

        if (createdExtractions.length > 0) {
          mergeExtractions(createdExtractions)
          activeExtraction.value = createdExtractions[0] ?? null
        }

        if (createdBatch !== null) {
          const withoutDuplicate = localBatches.value.filter((item) => item.id !== createdBatch.id)
          localBatches.value = [createdBatch, ...withoutDuplicate]
          selectedBatchId.value = createdBatch.id
          inboxSyncKey.value += 1
          statusMessage.value = `Created sample batch ${createdBatch.id} (${createdBatch.total_files} docs).`
        } else if (typeof payload['batch_id'] === 'string') {
          selectedBatchId.value = payload['batch_id']
          statusMessage.value = `Created sample batch ${payload['batch_id']}.`
        } else {
          statusMessage.value = 'Sample batch created.'
        }
      }
    } else {
      statusMessage.value = 'Sample batch created.'
    }

    router.reload({ only: ['batches', 'extractions'] })
  } catch (cause) {
    if (isAbortError(cause)) {
      return
    }
    seedError.value =
      cause instanceof Error ? cause.message : 'Unable to create sample batch. Try again.'
    statusMessage.value = null
  } finally {
    if (seedAbortController === controller) {
      seedAbortController = null
      isSeeding.value = false
    }
  }
}

onBeforeUnmount(() => {
  isUnmounted = true
  seedAbortController?.abort()
  seedAbortController = null
  fourEyesScope?.stop()
  fourEyesScope = null
})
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
            Workspace E · v2.0
          </span>
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Multi-file batch ingestion, reviewer heartbeats, optimistic version-lock conflict recovery, four-eyes dual approval, and keyboard triage (J/K/A).
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <button
          type="button"
          :disabled="isSeeding"
          :aria-busy="isSeeding"
          class="ocr-focus-ring inline-flex items-center rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
          @click="handleSeedSampleBatch"
        >
          {{ isSeeding ? 'Creating sample batch...' : 'Create sample batch (3 docs)' }}
        </button>
        <Link
          href="/quick-scan"
          class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
        >
          Back to quick scan
        </Link>
      </div>
    </header>

    <!-- Live Status & Error Region -->
    <div aria-live="polite" class="flex flex-col gap-2">
      <div
        v-if="seedError"
        role="alert"
        class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-sm text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
      >
        <span>{{ seedError }}</span>
        <div class="flex items-center gap-2">
          <button
            type="button"
            class="ocr-focus-ring rounded-md border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
            @click="handleSeedSampleBatch"
          >
            Retry
          </button>
          <button
            type="button"
            class="ocr-focus-ring rounded px-2 py-0.5 text-xs font-medium underline underline-offset-2"
            @click="seedError = null"
          >
            Dismiss
          </button>
        </div>
      </div>

      <p
        v-if="statusMessage"
        role="status"
        class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-4 py-2 text-xs font-medium text-slate-700 dark:text-slate-200"
      >
        {{ statusMessage }}
      </p>
    </div>

    <!-- Queue State Counters -->
    <section aria-labelledby="batch-lanes-heading" class="flex flex-col gap-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2
          id="batch-lanes-heading"
          class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
        >
          Queue states
        </h2>
        <span
          v-if="laneCounts.failed > 0"
          class="ocr-severity-error inline-flex items-center rounded px-2 py-0.5 text-xs font-medium tabular-nums"
        >
          Failed: {{ laneCounts.failed }}
        </span>
      </div>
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
                {{ laneCounts[lane.id] }}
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

    <!-- Empty State -->
    <section
      v-if="localBatches.length === 0"
      class="demo-workspace-surface px-6 py-10 text-center"
    >
      <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
        No active batches queued
      </h2>
      <p class="mx-auto mt-1.5 max-w-md text-xs leading-relaxed text-slate-600 dark:text-slate-300">
        Seed a three-document sample batch to explore multi-file review tabs, reviewer notes, version-lock conflict recovery, and Approve &amp; Next shortcuts.
      </p>
      <div class="mt-4">
        <button
          type="button"
          :disabled="isSeeding"
          :aria-busy="isSeeding"
          class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3.5 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
          @click="handleSeedSampleBatch"
        >
          {{ isSeeding ? 'Creating sample batch...' : 'Create sample batch (3 docs)' }}
        </button>
      </div>
    </section>

    <!-- Batch Selector + Interactive Review Inbox -->
    <div v-else class="grid grid-cols-1 gap-5 lg:grid-cols-12">
      <section aria-labelledby="batch-selector-heading" class="flex flex-col gap-3 lg:col-span-4">
        <div class="flex items-center justify-between gap-2">
          <h2
            id="batch-selector-heading"
            class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
          >
            Batches
          </h2>
          <span class="text-xs font-medium tabular-nums text-slate-600 dark:text-slate-400">
            {{ localBatches.length }} total
          </span>
        </div>

        <ul aria-label="Available batches" class="flex flex-col gap-2.5">
          <li v-for="batch in localBatches" :key="batch.id">
            <button
              type="button"
              :aria-current="batch.id === selectedBatchId ? 'true' : undefined"
              class="ocr-focus-ring flex w-full flex-col gap-2 rounded-lg border p-3.5 text-left transition-colors"
              :class="
                batch.id === selectedBatchId
                  ? 'border-teal-700 bg-teal-50/70 dark:border-teal-400 dark:bg-teal-950/50'
                  : 'border-(--demo-control-border) bg-(--demo-surface) hover:border-(--demo-accent) hover:bg-(--demo-surface-inset)'
              "
              @click="selectBatch(batch.id)"
            >
              <div class="flex w-full flex-wrap items-center justify-between gap-2">
                <span class="truncate font-mono text-xs font-semibold text-slate-900 dark:text-slate-50">
                  {{ batch.id }}
                </span>
                <span
                  class="rounded px-1.5 py-0.5 text-[11px] font-medium"
                  :class="batchStatusClass(batch.status)"
                >
                  {{ batchStatusLabel(batch.status) }}
                </span>
              </div>

              <dl class="flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-slate-600 dark:text-slate-300">
                <div>
                  <dt class="inline font-medium">Files:</dt>
                  <dd class="ml-1 inline tabular-nums text-slate-900 dark:text-slate-100">
                    {{ batch.processed_files }} / {{ batch.total_files }}
                  </dd>
                </div>
                <div v-if="batch.failed_files > 0">
                  <dt class="inline font-medium">Failed:</dt>
                  <dd class="ml-1 inline tabular-nums font-semibold text-red-700 dark:text-red-300">
                    {{ batch.failed_files }}
                  </dd>
                </div>
                <div v-if="batch.target_key">
                  <dt class="inline font-medium">Target:</dt>
                  <dd class="ml-1 inline font-mono text-slate-900 dark:text-slate-100">
                    {{ batch.target_key }}
                  </dd>
                </div>
              </dl>
            </button>
          </li>
        </ul>
      </section>

      <div class="flex min-w-0 flex-col gap-5 lg:col-span-8">
        <OcrBatchInbox
          v-if="activeBatch"
          :key="`${activeBatch.id}-${inboxSyncKey}`"
          :batch-id="activeBatch.id"
          :target-key="activeBatch.target_key"
          :initial-batch="activeBatch"
          :initial-extractions="activeBatchExtractions"
          @batch-completed="handleBatchCompleted"
          @extraction-selected="handleExtractionSelected"
        />

        <!-- Four-Eyes Dual Approval Controls -->
        <section
          v-if="fourEyesEnabled && fourEyesTarget"
          aria-labelledby="four-eyes-heading"
          class="demo-workspace-surface flex flex-col gap-4 p-5"
        >
          <div class="flex flex-wrap items-start justify-between gap-3 border-b border-(--demo-border) pb-3">
            <div>
              <div class="flex flex-wrap items-center gap-2">
                <h2
                  id="four-eyes-heading"
                  class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-50"
                >
                  Four-Eyes Dual Approval
                </h2>
                <span
                  class="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-semibold"
                  :class="approvalStatusMeta(fourEyesTarget.status).badgeClass"
                >
                  <span aria-hidden="true">{{ approvalStatusMeta(fourEyesTarget.status).icon }}</span>
                  <span>{{ approvalStatusMeta(fourEyesTarget.status).label }}</span>
                </span>
                <span class="rounded bg-slate-200/80 px-1.5 py-0.5 font-mono text-[11px] font-medium tabular-nums text-slate-800 dark:bg-slate-800 dark:text-slate-200">
                  v{{ fourEyesTarget.version_lock }}
                </span>
              </div>
              <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
                Active extraction: <strong class="font-medium text-slate-900 dark:text-slate-100">{{ fourEyesTarget.original_filename ?? fourEyesTarget.id }}</strong>.
                Under four-eyes dual control, a second reviewer must approve or reject pending extractions.
              </p>
            </div>

            <!-- Optional Demo Reviewer Switcher -->
            <div
              v-if="showReviewerSwitcher"
              class="flex flex-wrap items-end gap-2 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) p-2.5"
            >
              <div class="flex flex-col gap-1">
                <label
                  :for="reviewerSelectId"
                  class="text-[11px] font-medium text-slate-700 dark:text-slate-300"
                >
                  Demo reviewer
                </label>
                <select
                  :id="reviewerSelectId"
                  v-model="selectedReviewerId"
                  :disabled="isSwitchingReviewer"
                  class="demo-control-input min-h-8 min-w-44 px-2 py-1 text-xs font-medium"
                >
                  <option
                    v-for="reviewer in effectiveReviewers"
                    :key="String(reviewer.id)"
                    :value="String(reviewer.id)"
                  >
                    {{ reviewer.name }}{{ reviewer.role ? ` (${reviewer.role})` : reviewer.email ? ` (${reviewer.email})` : '' }}
                  </option>
                </select>
              </div>
              <button
                type="button"
                :disabled="isSwitchingReviewer || !selectedReviewerId"
                :aria-busy="isSwitchingReviewer"
                class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-2.5 py-1 text-xs font-semibold text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
                @click="handleSwitchReviewer"
              >
                {{ isSwitchingReviewer ? 'Switching...' : 'Switch reviewer' }}
              </button>
            </div>
          </div>

          <!-- Four-Eyes Status / 403 / 409 Alert Live Region -->
          <div aria-live="polite" class="flex flex-col gap-2">
            <div
              v-if="fourEyesInbox.lockConflict.value"
              role="alert"
              class="ocr-severity-error flex flex-wrap items-center justify-between gap-3 rounded-lg px-4 py-3 text-xs"
            >
              <div class="flex flex-col gap-0.5">
                <p class="flex items-center gap-1.5 font-semibold">
                  <span aria-hidden="true">⚠</span>
                  <span>Version conflict detected (HTTP 409)</span>
                </p>
                <p>{{ fourEyesInbox.lockConflict.value.message }}</p>
                <p v-if="fourEyesInbox.lockConflict.value.locked_by" class="opacity-90">
                  Locked by: <strong class="font-semibold">{{ fourEyesInbox.lockConflict.value.locked_by }}</strong>
                </p>
                <p v-if="fourEyesInbox.lockConflict.value.current_version_lock !== null" class="font-mono tabular-nums">
                  Latest version: v{{ fourEyesInbox.lockConflict.value.current_version_lock }}
                </p>
              </div>
              <button
                type="button"
                :disabled="fourEyesInbox.isSaving.value"
                class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-semibold text-slate-900 hover:bg-slate-100 disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
                @click="handleFourEyesReloadLatest"
              >
                Reload latest
              </button>
            </div>

            <div
              v-if="visibleFourEyesError"
              role="alert"
              class="ocr-severity-error flex flex-wrap items-center justify-between gap-3 rounded-lg px-4 py-3 text-xs"
            >
              <div class="flex flex-col gap-0.5">
                <p class="flex items-center gap-1.5 font-semibold">
                  <span aria-hidden="true">⛔</span>
                  <span>
                    {{ isSelfApprovalError ? 'Four-eyes self-approval blocked (HTTP 403)' : 'Dual approval error' }}
                  </span>
                </p>
                <p>{{ visibleFourEyesError }}</p>
                <p v-if="isSelfApprovalError" class="opacity-95">
                  Switch to a second reviewer above.
                </p>
              </div>
              <button
                type="button"
                class="ocr-focus-ring min-h-7 rounded px-2 py-0.5 text-xs font-semibold underline underline-offset-2"
                @click="dismissedFourEyesError = visibleFourEyesError"
              >
                Dismiss
              </button>
            </div>

            <p
              v-if="fourEyesNotice"
              role="status"
              class="rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-4 py-2 text-xs font-medium text-slate-800 dark:text-slate-100"
            >
              {{ fourEyesNotice }}
            </p>
          </div>

          <dl
            v-if="
              fourEyesTarget.committed_by_user_id ||
              fourEyesTarget.committed_by_name ||
              fourEyesTarget.approved_by_user_id ||
              fourEyesTarget.approved_by_name ||
              fourEyesTarget.approved_at
            "
            class="grid grid-cols-1 gap-2 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-3.5 py-2.5 text-xs sm:grid-cols-3"
          >
            <div>
              <dt class="text-slate-600 dark:text-slate-400">Submitted / committed by</dt>
              <dd class="font-semibold text-slate-900 dark:text-slate-100">
                {{ formatReviewerName(fourEyesTarget.committed_by_name, fourEyesTarget.committed_by_user_id) }}
              </dd>
            </div>
            <div>
              <dt class="text-slate-600 dark:text-slate-400">Approved by</dt>
              <dd class="font-semibold text-slate-900 dark:text-slate-100">
                {{ formatReviewerName(fourEyesTarget.approved_by_name, fourEyesTarget.approved_by_user_id) }}
              </dd>
            </div>
            <div>
              <dt class="text-slate-600 dark:text-slate-400">Approved at</dt>
              <dd class="font-semibold text-slate-900 dark:text-slate-100">
                {{ formatIsoTimestamp(fourEyesTarget.approved_at) ?? '—' }}
              </dd>
            </div>
          </dl>

          <div class="flex flex-col gap-1.5">
            <label
              :for="approvalNoteId"
              class="text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              Approval reason or reviewer note (optional)
            </label>
            <textarea
              :id="approvalNoteId"
              v-model="approvalNoteInput"
              rows="2"
              :disabled="fourEyesInbox.isSaving.value"
              placeholder="Document verification reason, exception note, or rejection feedback..."
              class="demo-control-input w-full px-3 py-2 text-xs"
            />
          </div>

          <div class="flex flex-wrap items-center gap-2.5">
            <button
              type="button"
              :disabled="!canRequestApproval"
              :aria-busy="fourEyesInbox.isSaving.value"
              class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3.5 py-1.5 text-xs font-semibold text-slate-900 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-60 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="handleFourEyesAction('request_approval')"
            >
              Request approval
            </button>

            <button
              type="button"
              :disabled="!canDecideFourEyes"
              :aria-busy="fourEyesInbox.isSaving.value"
              class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
              @click="handleFourEyesAction('approve')"
            >
              Approve (four-eyes)
            </button>

            <button
              type="button"
              :disabled="!canDecideFourEyes"
              :aria-busy="fourEyesInbox.isSaving.value"
              class="ocr-focus-ring inline-flex min-h-8 items-center rounded-lg border border-red-700 bg-red-50 px-3.5 py-1.5 text-xs font-semibold text-red-900 hover:bg-red-100 disabled:cursor-not-allowed disabled:opacity-60 dark:border-red-400 dark:bg-red-950/60 dark:text-red-100 dark:hover:bg-red-900/60"
              @click="handleFourEyesAction('reject')"
            >
              Reject (four-eyes)
            </button>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>
