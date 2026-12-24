/**
 * Headless batch review inbox composable managing extraction queues, multi-tab review,
 * optimistic `version_lock` conflict detection (HTTP 409), heartbeat leases,
 * reviewer notes, and approve/delete-and-next workflows.
 */

import {
  computed,
  getCurrentInstance,
  getCurrentScope,
  onMounted,
  onScopeDispose,
  readonly,
  ref,
  shallowRef,
  toValue,
  watch,
} from 'vue';
import type { ComputedRef, DeepReadonly, MaybeRef, Ref } from 'vue';
import type {
  BatchHeartbeatResponse,
  LockConflictInfo,
  OcrBatchSummary,
  OcrExtractionItem,
  ReviewerNote,
} from '../types';
import {
  DEFAULT_OCR_PREFIX,
  isAbortError,
  joinOcrUrl,
  OcrApiError,
  ocrFetchJson,
} from '../utils/http';

export const DEFAULT_HEARTBEAT_INTERVAL_MS = 30_000 as const;

export interface UseOcrBatchInboxOptions {
  prefix?: string;
  targetKey?: MaybeRef<string | null>;
  heartbeatIntervalMs?: number;
  autoStartHeartbeat?: boolean;
  initialBatch?: OcrBatchSummary | null;
  initialExtractions?: readonly OcrExtractionItem[];
  onBatchCompleted?: (batch: OcrBatchSummary) => void;
}

export interface ApproveExtractionOverrides {
  mapped_payload?: Record<string, unknown>;
  acknowledge_warnings?: boolean;
  target_key?: string | null;
}

export interface UseOcrBatchInboxReturn {
  batch: DeepReadonly<Ref<OcrBatchSummary | null>>;
  extractions: DeepReadonly<Ref<OcrExtractionItem[]>>;
  activeExtractionId: Readonly<Ref<string | null>>;
  activeExtraction: ComputedRef<OcrExtractionItem | null>;
  openTabs: ComputedRef<readonly OcrExtractionItem[]>;
  lockConflict: DeepReadonly<Ref<LockConflictInfo | null>>;
  isLoading: Readonly<Ref<boolean>>;
  isSaving: Readonly<Ref<boolean>>;
  isHeartbeatActive: Readonly<Ref<boolean>>;
  isBatchCompleted: ComputedRef<boolean>;
  pendingCount: ComputedRef<number>;
  approvedCount: ComputedRef<number>;
  rejectedCount: ComputedRef<number>;
  error: Readonly<Ref<string | null>>;
  errorCode: Readonly<Ref<string | null>>;
  announcement: Readonly<Ref<string>>;
  loadBatch: () => Promise<OcrBatchSummary | null>;
  selectExtraction: (id: string) => void;
  selectNext: () => void;
  selectPrevious: () => void;
  openTab: (id: string) => void;
  closeTab: (id: string) => void;
  reloadLatest: (extractionId?: string) => Promise<OcrExtractionItem | null>;
  approveAndNext: (overrides?: ApproveExtractionOverrides) => Promise<OcrExtractionItem | null>;
  deleteAndNext: () => Promise<boolean>;
  addReviewerNote: (
    field: string,
    note: string,
    extractionId?: string,
  ) => Promise<ReviewerNote | null>;
  requestApproval: (
    extractionId?: string,
    reason?: string,
  ) => Promise<OcrExtractionItem | null>;
  approveFourEyes: (
    extractionId?: string,
    note?: string,
  ) => Promise<OcrExtractionItem | null>;
  rejectFourEyes: (
    extractionId?: string,
    reason?: string,
  ) => Promise<OcrExtractionItem | null>;
  startHeartbeat: (extractionId?: string) => void;
  stopHeartbeat: () => void;
  dismissLockConflict: () => void;
}

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isTerminalStatus(status: OcrExtractionItem['status']): boolean {
  return status === 'committed' || status === 'rejected';
}

function mergeExtractionPreservingDisplay(
  existing: OcrExtractionItem | undefined,
  incoming: OcrExtractionItem,
): OcrExtractionItem {
  if (existing === undefined) {
    return incoming;
  }

  return {
    ...incoming,
    original_filename: incoming.original_filename ?? existing.original_filename,
    average_confidence: incoming.average_confidence ?? existing.average_confidence,
  };
}

function parseBatchResponse(
  payload: unknown,
  fallbackBatchId: string,
  fallbackTargetKey: string | null,
): { batch: OcrBatchSummary | null; extractions: OcrExtractionItem[] } {
  if (Array.isArray(payload)) {
    return {
      batch: {
        id: fallbackBatchId,
        status: 'ready_for_review',
        total_files: payload.length,
        processed_files: payload.length,
        failed_files: 0,
        target_key: fallbackTargetKey,
        metadata: null,
      },
      extractions: payload as OcrExtractionItem[],
    };
  }

  if (!isPlainRecord(payload)) {
    return { batch: null, extractions: [] };
  }

  const rawBatch = isPlainRecord(payload['batch']) ? (payload['batch'] as unknown as OcrBatchSummary) : null;
  const rawExtractions = Array.isArray(payload['extractions'])
    ? (payload['extractions'] as OcrExtractionItem[])
    : Array.isArray(payload['data'])
      ? (payload['data'] as OcrExtractionItem[])
      : [];

  if (rawBatch !== null) {
    return { batch: rawBatch, extractions: rawExtractions };
  }

  if (typeof payload['id'] === 'string' && typeof payload['status'] === 'string') {
    return {
      batch: payload as unknown as OcrBatchSummary,
      extractions: rawExtractions,
    };
  }

  return { batch: null, extractions: rawExtractions };
}

function extractConflictFromError(
  extractionId: string,
  cause: OcrApiError,
): LockConflictInfo {
  const payload = cause.payload;
  const lockedBy =
    typeof payload?.locked_by === 'string' && payload.locked_by.length > 0
      ? payload.locked_by
      : null;
  const rawVersion = payload?.['version_lock'];
  const currentVersionLock =
    typeof rawVersion === 'number' && Number.isFinite(rawVersion) ? rawVersion : null;
  const rawLatest = payload?.['extraction'];
  const latest =
    isPlainRecord(rawLatest) && typeof rawLatest['id'] === 'string'
      ? (rawLatest as unknown as OcrExtractionItem)
      : null;

  return {
    extraction_id: extractionId,
    message:
      cause.message ||
      'This item was updated by another reviewer. Reload the latest version before saving.',
    locked_by: lockedBy,
    current_version_lock: currentVersionLock,
    latest,
  };
}

export function useOcrBatchInbox(
  batchId: MaybeRef<string | null>,
  options: UseOcrBatchInboxOptions = {},
): UseOcrBatchInboxReturn {
  const prefix = options.prefix ?? DEFAULT_OCR_PREFIX;
  const heartbeatIntervalMs = Math.max(
    1_000,
    options.heartbeatIntervalMs ?? DEFAULT_HEARTBEAT_INTERVAL_MS,
  );
  const autoStartHeartbeat = options.autoStartHeartbeat ?? true;

  const batch = shallowRef<OcrBatchSummary | null>(options.initialBatch ?? null);
  const extractions = ref<OcrExtractionItem[]>(
    options.initialExtractions !== undefined ? [...options.initialExtractions] : [],
  );
  const activeExtractionId = shallowRef<string | null>(
    extractions.value[0]?.id ?? null,
  );
  const openTabIds = ref<string[]>(
    activeExtractionId.value !== null ? [activeExtractionId.value] : [],
  );
  const lockConflict = shallowRef<LockConflictInfo | null>(null);
  const isLoading = shallowRef<boolean>(false);
  const isSaving = shallowRef<boolean>(false);
  const isHeartbeatActive = shallowRef<boolean>(false);
  const error = shallowRef<string | null>(null);
  const errorCode = shallowRef<string | null>(null);
  const announcement = shallowRef<string>('');

  const activeExtraction = computed<OcrExtractionItem | null>(() => {
    const id = activeExtractionId.value;
    if (id === null) {
      return null;
    }
    return extractions.value.find((item) => item.id === id) ?? null;
  });

  const openTabs = computed<readonly OcrExtractionItem[]>(() => {
    const byId = new Map<string, OcrExtractionItem>();
    for (const item of extractions.value) {
      byId.set(item.id, item);
    }
    const items: OcrExtractionItem[] = [];
    for (const id of openTabIds.value) {
      const found = byId.get(id);
      if (found !== undefined) {
        items.push(found);
      }
    }
    return items;
  });

  const pendingCount = computed(
    () => extractions.value.filter((item) => !isTerminalStatus(item.status)).length,
  );
  const approvedCount = computed(
    () => extractions.value.filter((item) => item.status === 'committed').length,
  );
  const rejectedCount = computed(
    () => extractions.value.filter((item) => item.status === 'rejected').length,
  );
  const isBatchCompleted = computed(() => {
    if (batch.value?.status === 'completed') {
      return true;
    }
    return extractions.value.length > 0 && pendingCount.value === 0;
  });

  let loadController: AbortController | null = null;
  let actionController: AbortController | null = null;
  let heartbeatController: AbortController | null = null;
  let heartbeatTimer: ReturnType<typeof setInterval> | null = null;
  let heartbeatTargetId: string | null = null;
  let loadSeq = 0;
  let actionSeq = 0;
  let heartbeatSeq = 0;
  let notifiedCompletedBatchId: string | null = null;

  const replaceExtraction = (updated: OcrExtractionItem): void => {
    const idx = extractions.value.findIndex((item) => item.id === updated.id);
    if (idx === -1) {
      extractions.value = [...extractions.value, updated];
      return;
    }
    extractions.value = extractions.value.map((item, i) => (i === idx ? updated : item));
  };

  const maybeNotifyCompleted = (): void => {
    const currentBatch = batch.value;
    if (currentBatch === null || !isBatchCompleted.value) {
      return;
    }
    if (notifiedCompletedBatchId === currentBatch.id) {
      return;
    }
    const completedBatch: OcrBatchSummary =
      currentBatch.status === 'completed'
        ? currentBatch
        : { ...currentBatch, status: 'completed' };
    batch.value = completedBatch;
    notifiedCompletedBatchId = completedBatch.id;
    announcement.value = 'Batch review completed.';
    options.onBatchCompleted?.(completedBatch);
  };

  const stopHeartbeat = (): void => {
    heartbeatSeq += 1;
    if (heartbeatTimer !== null) {
      clearInterval(heartbeatTimer);
      heartbeatTimer = null;
    }
    heartbeatController?.abort();
    heartbeatController = null;
    heartbeatTargetId = null;
    isHeartbeatActive.value = false;
  };

  const sendHeartbeatPing = async (extractionId: string): Promise<void> => {
    const item = extractions.value.find((entry) => entry.id === extractionId);
    if (item === undefined || isTerminalStatus(item.status)) {
      stopHeartbeat();
      return;
    }

    if (heartbeatController !== null) {
      return;
    }

    const seq = ++heartbeatSeq;
    const controller = new AbortController();
    heartbeatController = controller;

    try {
      const { data } = await ocrFetchJson<BatchHeartbeatResponse>(
        joinOcrUrl(prefix, `/extractions/${encodeURIComponent(extractionId)}/heartbeat`),
        {
          method: 'POST',
          signal: controller.signal,
          body: JSON.stringify({ version_lock: item.version_lock }),
        },
      );

      if (seq !== heartbeatSeq || heartbeatTargetId !== extractionId) {
        return;
      }

      const currentItem = extractions.value.find((entry) => entry.id === extractionId);
      if (currentItem === undefined || isTerminalStatus(currentItem.status)) {
        stopHeartbeat();
        return;
      }

      replaceExtraction({
        ...currentItem,
        locked_at: data.locked_at,
        locked_by_user_id: data.locked_by_user_id,
        version_lock:
          typeof data.version_lock === 'number' && data.version_lock >= currentItem.version_lock
            ? data.version_lock
            : currentItem.version_lock,
      });
      isHeartbeatActive.value = true;
    } catch (cause) {
      if (isAbortError(cause) || seq !== heartbeatSeq) {
        return;
      }
      if (cause instanceof OcrApiError && cause.status === 409) {
        lockConflict.value = extractConflictFromError(extractionId, cause);
        announcement.value = 'Version conflict detected while refreshing lock.';
        stopHeartbeat();
        return;
      }
      isHeartbeatActive.value = false;
    } finally {
      if (heartbeatController === controller) {
        heartbeatController = null;
      }
    }
  };

  const startHeartbeat = (extractionId?: string): void => {
    const targetId = extractionId ?? activeExtractionId.value;
    if (!targetId) {
      stopHeartbeat();
      return;
    }

    const target = extractions.value.find((entry) => entry.id === targetId);
    if (target === undefined || isTerminalStatus(target.status)) {
      stopHeartbeat();
      return;
    }

    if (heartbeatTimer !== null && heartbeatTargetId === targetId) {
      return;
    }

    stopHeartbeat();
    heartbeatTargetId = targetId;
    heartbeatTimer = setInterval(() => {
      void sendHeartbeatPing(targetId);
    }, heartbeatIntervalMs);
    void sendHeartbeatPing(targetId);
  };

  const openTab = (id: string): void => {
    if (!extractions.value.some((item) => item.id === id)) {
      return;
    }
    if (!openTabIds.value.includes(id)) {
      openTabIds.value = [...openTabIds.value, id];
    }
  };

  const selectExtraction = (id: string): void => {
    const target = extractions.value.find((item) => item.id === id);
    if (target === undefined) {
      return;
    }
    const previousId = activeExtractionId.value;
    activeExtractionId.value = id;
    openTab(id);

    if (previousId !== id) {
      lockConflict.value = null;
      if (autoStartHeartbeat && !isTerminalStatus(target.status)) {
        startHeartbeat(id);
      } else {
        stopHeartbeat();
      }
      announcement.value = `Selected ${target.original_filename ?? target.id}.`;
    }
  };

  const closeTab = (id: string): void => {
    const idx = openTabIds.value.indexOf(id);
    if (idx === -1) {
      return;
    }
    const nextTabs = openTabIds.value.filter((tabId) => tabId !== id);
    openTabIds.value = nextTabs;
    if (activeExtractionId.value === id) {
      const fallbackId = nextTabs[Math.min(idx, nextTabs.length - 1)] ?? null;
      if (fallbackId !== null) {
        selectExtraction(fallbackId);
      } else {
        activeExtractionId.value = null;
        stopHeartbeat();
      }
    }
  };

  const findNextExtractionId = (fromId: string | null, preferPending = false): string | null => {
    const list = extractions.value;
    if (list.length === 0) {
      return null;
    }

    const startIdx = fromId !== null ? list.findIndex((item) => item.id === fromId) : -1;
    if (preferPending) {
      for (let offset = 1; offset <= list.length; offset += 1) {
        const candidate = list[(startIdx + offset + list.length) % list.length];
        if (candidate !== undefined && candidate.id !== fromId && !isTerminalStatus(candidate.status)) {
          return candidate.id;
        }
      }
    }

    const nextIdx = startIdx === -1 ? 0 : (startIdx + 1) % list.length;
    return list[nextIdx]?.id ?? null;
  };

  const selectNext = (): void => {
    const nextId = findNextExtractionId(activeExtractionId.value, false);
    if (nextId !== null) {
      selectExtraction(nextId);
    }
  };

  const selectPrevious = (): void => {
    const list = extractions.value;
    if (list.length === 0) {
      return;
    }
    const currentIdx = activeExtractionId.value !== null
      ? list.findIndex((item) => item.id === activeExtractionId.value)
      : -1;
    const prevIdx = currentIdx <= 0 ? list.length - 1 : currentIdx - 1;
    const prev = list[prevIdx];
    if (prev !== undefined) {
      selectExtraction(prev.id);
    }
  };

  const loadBatch = async (): Promise<OcrBatchSummary | null> => {
    const currentBatchId = toValue(batchId);
    if (!currentBatchId) {
      return null;
    }

    loadController?.abort();
    const seq = ++loadSeq;
    const controller = new AbortController();
    loadController = controller;
    isLoading.value = true;
    error.value = null;
    errorCode.value = null;

    try {
      const { data } = await ocrFetchJson<unknown>(
        joinOcrUrl(prefix, `/batches/${encodeURIComponent(currentBatchId)}`),
        { method: 'GET', signal: controller.signal },
      );

      if (seq !== loadSeq) {
        return null;
      }

      const parsed = parseBatchResponse(
        data,
        currentBatchId,
        toValue(options.targetKey) ?? null,
      );
      batch.value = parsed.batch;
      extractions.value = parsed.extractions;
      lockConflict.value = null;

      const validIds = new Set(parsed.extractions.map((item) => item.id));
      openTabIds.value = openTabIds.value.filter((id) => validIds.has(id));

      if (activeExtractionId.value === null || !validIds.has(activeExtractionId.value)) {
        const firstPending = parsed.extractions.find((item) => !isTerminalStatus(item.status));
        const fallback = firstPending ?? parsed.extractions[0] ?? null;
        activeExtractionId.value = fallback?.id ?? null;
        if (fallback !== null) {
          openTab(fallback.id);
          if (autoStartHeartbeat && !isTerminalStatus(fallback.status)) {
            startHeartbeat(fallback.id);
          }
        } else {
          stopHeartbeat();
        }
      }

      announcement.value = `Loaded ${parsed.extractions.length} item${parsed.extractions.length === 1 ? '' : 's'} in batch.`;
      maybeNotifyCompleted();
      return parsed.batch;
    } catch (cause) {
      if (isAbortError(cause) || seq !== loadSeq) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to load batch queue.';
      errorCode.value = cause instanceof OcrApiError ? cause.code : null;
      return null;
    } finally {
      if (loadController === controller) {
        loadController = null;
        isLoading.value = false;
      }
    }
  };

  const reloadLatest = async (extractionId?: string): Promise<OcrExtractionItem | null> => {
    const targetId = extractionId ?? lockConflict.value?.extraction_id ?? activeExtractionId.value;
    if (!targetId) {
      return null;
    }

    actionController?.abort();
    const seq = ++actionSeq;
    const controller = new AbortController();
    actionController = controller;
    isSaving.value = true;
    error.value = null;
    errorCode.value = null;

    try {
      const { data } = await ocrFetchJson<OcrExtractionItem>(
        joinOcrUrl(prefix, `/extractions/${encodeURIComponent(targetId)}`),
        { method: 'GET', signal: controller.signal },
      );

      if (seq !== actionSeq) {
        return null;
      }

      const existing = extractions.value.find((item) => item.id === targetId);
      const merged = mergeExtractionPreservingDisplay(existing, data);

      replaceExtraction(merged);
      if (lockConflict.value?.extraction_id === targetId) {
        lockConflict.value = null;
      }
      if (autoStartHeartbeat && activeExtractionId.value === targetId && !isTerminalStatus(merged.status)) {
        startHeartbeat(targetId);
      }
      announcement.value = `Reloaded latest version (v${merged.version_lock}).`;
      return merged;
    } catch (cause) {
      if (isAbortError(cause) || seq !== actionSeq) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to reload extraction.';
      errorCode.value = cause instanceof OcrApiError ? cause.code : null;
      return null;
    } finally {
      if (actionController === controller) {
        actionController = null;
        isSaving.value = false;
      }
    }
  };

  const approveAndNext = async (
    overrides: ApproveExtractionOverrides = {},
  ): Promise<OcrExtractionItem | null> => {
    const current = activeExtraction.value;
    if (current === null) {
      return null;
    }

    actionController?.abort();
    const seq = ++actionSeq;
    const controller = new AbortController();
    actionController = controller;
    isSaving.value = true;
    error.value = null;
    errorCode.value = null;

    const targetKey = overrides.target_key ?? toValue(options.targetKey) ?? current.target_key;
    const requestBody: Record<string, unknown> = {
      version_lock: current.version_lock,
    };
    if (targetKey !== null && targetKey !== undefined && targetKey !== '') {
      requestBody['target_key'] = targetKey;
    }
    if (overrides.mapped_payload !== undefined) {
      requestBody['mapped_payload'] = overrides.mapped_payload;
    }
    if (overrides.acknowledge_warnings !== undefined) {
      requestBody['acknowledge_warnings'] = overrides.acknowledge_warnings;
    }

    try {
      const { data } = await ocrFetchJson<Partial<OcrExtractionItem> & { extraction?: OcrExtractionItem }>(
        joinOcrUrl(prefix, `/extractions/${encodeURIComponent(current.id)}/approve`),
        {
          method: 'POST',
          signal: controller.signal,
          body: JSON.stringify(requestBody),
        },
      );

      if (seq !== actionSeq) {
        return null;
      }

      const returned = isPlainRecord(data.extraction) ? data.extraction : data;
      const updated: OcrExtractionItem = {
        ...current,
        ...(returned as Partial<OcrExtractionItem>),
        id: current.id,
        status: (returned as Partial<OcrExtractionItem>).status ?? 'committed',
        version_lock:
          typeof (returned as Partial<OcrExtractionItem>).version_lock === 'number'
            ? ((returned as Partial<OcrExtractionItem>).version_lock as number)
            : current.version_lock + 1,
      };

      replaceExtraction(updated);
      lockConflict.value = null;
      if (batch.value !== null) {
        batch.value = {
          ...batch.value,
          processed_files: Math.min(batch.value.total_files, batch.value.processed_files + 1),
        };
      }

      const nextId = findNextExtractionId(current.id, true);
      if (nextId !== null) {
        selectExtraction(nextId);
      } else {
        stopHeartbeat();
      }
      announcement.value = `Approved ${updated.original_filename ?? updated.id}.`;
      maybeNotifyCompleted();
      return updated;
    } catch (cause) {
      if (isAbortError(cause) || seq !== actionSeq) {
        return null;
      }
      if (cause instanceof OcrApiError && cause.status === 409) {
        errorCode.value = cause.code;
        lockConflict.value = extractConflictFromError(current.id, cause);
        stopHeartbeat();
        announcement.value = 'Optimistic lock conflict. Reload latest before approving.';
        return null;
      }
      errorCode.value = cause instanceof OcrApiError ? cause.code : null;
      error.value = cause instanceof Error ? cause.message : 'Failed to approve extraction.';
      return null;
    } finally {
      if (actionController === controller) {
        actionController = null;
        isSaving.value = false;
      }
    }
  };

  const deleteAndNext = async (): Promise<boolean> => {
    const current = activeExtraction.value;
    if (current === null) {
      return false;
    }

    actionController?.abort();
    const seq = ++actionSeq;
    const controller = new AbortController();
    actionController = controller;
    isSaving.value = true;
    error.value = null;
    errorCode.value = null;

    const nextIdBeforeDelete = findNextExtractionId(current.id, true);

    try {
      await ocrFetchJson<unknown>(
        `${joinOcrUrl(prefix, `/extractions/${encodeURIComponent(current.id)}`)}?version_lock=${encodeURIComponent(String(current.version_lock))}`,
        {
          method: 'DELETE',
          signal: controller.signal,
          body: JSON.stringify({ version_lock: current.version_lock }),
        },
      );

      if (seq !== actionSeq) {
        return false;
      }

      extractions.value = extractions.value.filter((item) => item.id !== current.id);
      openTabIds.value = openTabIds.value.filter((id) => id !== current.id);
      lockConflict.value = null;

      if (nextIdBeforeDelete !== null && extractions.value.some((item) => item.id === nextIdBeforeDelete)) {
        selectExtraction(nextIdBeforeDelete);
      } else {
        const fallback = extractions.value[0]?.id ?? null;
        if (fallback !== null) {
          selectExtraction(fallback);
        } else {
          activeExtractionId.value = null;
          stopHeartbeat();
        }
      }
      announcement.value = `Deleted ${current.original_filename ?? current.id}.`;
      maybeNotifyCompleted();
      return true;
    } catch (cause) {
      if (isAbortError(cause) || seq !== actionSeq) {
        return false;
      }
      if (cause instanceof OcrApiError && cause.status === 409) {
        errorCode.value = cause.code;
        lockConflict.value = extractConflictFromError(current.id, cause);
        stopHeartbeat();
        announcement.value = 'Optimistic lock conflict. Reload latest before deleting.';
        return false;
      }
      errorCode.value = cause instanceof OcrApiError ? cause.code : null;
      error.value = cause instanceof Error ? cause.message : 'Failed to delete extraction.';
      return false;
    } finally {
      if (actionController === controller) {
        actionController = null;
        isSaving.value = false;
      }
    }
  };

  const addReviewerNote = async (
    field: string,
    note: string,
    extractionId?: string,
  ): Promise<ReviewerNote | null> => {
    const trimmedField = field.trim();
    const trimmedNote = note.trim();
    if (trimmedNote.length === 0) {
      return null;
    }

    const targetId = extractionId ?? activeExtractionId.value;
    if (!targetId) {
      return null;
    }

    const current = extractions.value.find((item) => item.id === targetId);
    if (current === undefined) {
      return null;
    }

    actionController?.abort();
    const seq = ++actionSeq;
    const controller = new AbortController();
    actionController = controller;
    isSaving.value = true;
    error.value = null;
    errorCode.value = null;

    try {
      const { data } = await ocrFetchJson<unknown>(
        joinOcrUrl(prefix, `/extractions/${encodeURIComponent(targetId)}/notes`),
        {
          method: 'POST',
          signal: controller.signal,
          body: JSON.stringify({
            field: trimmedField || 'general',
            note: trimmedNote,
            version_lock: current.version_lock,
          }),
        },
      );

      if (seq !== actionSeq) {
        return null;
      }

      const latestCurrent = extractions.value.find((item) => item.id === targetId) ?? current;

      if (isPlainRecord(data) && isPlainRecord(data['extraction'])) {
        const updated = mergeExtractionPreservingDisplay(
          latestCurrent,
          data['extraction'] as unknown as OcrExtractionItem,
        );
        replaceExtraction(updated);
        const lastNote = updated.reviewer_notes?.[updated.reviewer_notes.length - 1] ?? null;
        announcement.value = 'Reviewer note added.';
        return lastNote;
      }

      if (isPlainRecord(data) && Array.isArray(data['reviewer_notes'])) {
        const rawNotes: ReviewerNote[] = [];
        for (const entry of data['reviewer_notes']) {
          if (isPlainRecord(entry) && typeof entry['note'] === 'string') {
            rawNotes.push(entry as unknown as ReviewerNote);
          }
        }
        const updated = mergeExtractionPreservingDisplay(latestCurrent, {
          ...latestCurrent,
          ...(data as unknown as Partial<OcrExtractionItem>),
          id: latestCurrent.id,
          reviewer_notes: rawNotes,
          version_lock:
            typeof data['version_lock'] === 'number'
              ? data['version_lock']
              : latestCurrent.version_lock,
        });
        replaceExtraction(updated);
        const lastNote = rawNotes[rawNotes.length - 1] ?? null;
        announcement.value = 'Reviewer note added.';
        return lastNote;
      }

      const createdNote: ReviewerNote =
        isPlainRecord(data) && isPlainRecord(data['note'])
          ? (data['note'] as unknown as ReviewerNote)
          : isPlainRecord(data) && typeof data['note'] === 'string'
            ? (data as unknown as ReviewerNote)
            : {
                field: trimmedField || 'general',
                note: trimmedNote,
                created_at: new Date().toISOString(),
              };

      const nextVersion =
        isPlainRecord(data) && typeof data['version_lock'] === 'number'
          ? data['version_lock']
          : latestCurrent.version_lock;

      replaceExtraction({
        ...latestCurrent,
        version_lock: nextVersion,
        reviewer_notes: [...(latestCurrent.reviewer_notes ?? []), createdNote],
      });
      announcement.value = 'Reviewer note added.';
      return createdNote;
    } catch (cause) {
      if (isAbortError(cause) || seq !== actionSeq) {
        return null;
      }
      if (cause instanceof OcrApiError && cause.status === 409) {
        errorCode.value = cause.code;
        lockConflict.value = extractConflictFromError(targetId, cause);
        stopHeartbeat();
        announcement.value = 'Optimistic lock conflict while saving note.';
        return null;
      }
      errorCode.value = cause instanceof OcrApiError ? cause.code : null;
      error.value = cause instanceof Error ? cause.message : 'Failed to save reviewer note.';
      return null;
    } finally {
      if (actionController === controller) {
        actionController = null;
        isSaving.value = false;
      }
    }
  };

  const runFourEyesMutation = async (
    endpointSuffix: 'request-approval' | 'four-eyes/approve' | 'four-eyes/reject',
    extractionId: string | undefined,
    defaultStatus: OcrExtractionItem['status'],
    messageKey: 'reason' | 'note',
    messageValue: string | undefined,
    successVerb: string,
  ): Promise<OcrExtractionItem | null> => {
    const targetId = extractionId ?? activeExtractionId.value;
    if (!targetId) {
      return null;
    }

    const current = extractions.value.find((item) => item.id === targetId);
    if (current === undefined) {
      return null;
    }

    actionController?.abort();
    const seq = ++actionSeq;
    const controller = new AbortController();
    actionController = controller;
    isSaving.value = true;
    error.value = null;
    errorCode.value = null;

    const requestBody: Record<string, unknown> = {
      version_lock: current.version_lock,
    };
    const trimmedMessage = messageValue?.trim();
    if (trimmedMessage !== undefined && trimmedMessage.length > 0) {
      requestBody[messageKey] = trimmedMessage;
    }

    try {
      const { data } = await ocrFetchJson<
        Partial<OcrExtractionItem> & { extraction?: OcrExtractionItem }
      >(
        joinOcrUrl(prefix, `/extractions/${encodeURIComponent(targetId)}/${endpointSuffix}`),
        {
          method: 'POST',
          signal: controller.signal,
          body: JSON.stringify(requestBody),
        },
      );

      if (seq !== actionSeq) {
        return null;
      }

      const latestCurrent = extractions.value.find((item) => item.id === targetId) ?? current;
      const returned = isPlainRecord(data.extraction) ? data.extraction : data;
      const incoming = returned as Partial<OcrExtractionItem>;
      const incomingVersion =
        typeof incoming.version_lock === 'number' ? incoming.version_lock : null;
      const nextVersion =
        incomingVersion !== null && incomingVersion >= latestCurrent.version_lock
          ? incomingVersion
          : Math.max(latestCurrent.version_lock, current.version_lock + 1);
      const updated = mergeExtractionPreservingDisplay(latestCurrent, {
        ...latestCurrent,
        ...incoming,
        id: latestCurrent.id,
        status: incoming.status ?? defaultStatus,
        version_lock: nextVersion,
      });

      replaceExtraction(updated);
      lockConflict.value = null;
      if (isTerminalStatus(updated.status) && heartbeatTargetId === current.id) {
        stopHeartbeat();
      }
      announcement.value = `${successVerb} ${updated.original_filename ?? updated.id}.`;
      if (isTerminalStatus(updated.status)) {
        maybeNotifyCompleted();
      }
      return updated;
    } catch (cause) {
      if (isAbortError(cause) || seq !== actionSeq) {
        return null;
      }
      if (
        cause instanceof OcrApiError &&
        cause.status === 409 &&
        cause.code === 'optimistic_lock_conflict'
      ) {
        errorCode.value = cause.code;
        lockConflict.value = extractConflictFromError(current.id, cause);
        stopHeartbeat();
        announcement.value = 'Optimistic lock conflict. Reload latest before continuing.';
        return null;
      }
      if (cause instanceof OcrApiError) {
        errorCode.value = cause.code;
        if (cause.status === 403) {
          error.value =
            cause.message || 'Self-approval is forbidden under four-eyes dual control.';
          announcement.value = error.value;
          return null;
        }
        if (cause.status === 409 && cause.code === 'invalid_extraction_state') {
          error.value =
            cause.message || 'This extraction cannot perform that action in its current state.';
          announcement.value = error.value;
          return null;
        }
        error.value = cause.message || 'Dual-control approval action failed.';
        announcement.value = error.value;
        return null;
      }
      errorCode.value = null;
      error.value = cause instanceof Error ? cause.message : 'Dual-control approval action failed.';
      return null;
    } finally {
      if (actionController === controller) {
        actionController = null;
        isSaving.value = false;
      }
    }
  };

  const requestApproval = async (
    extractionId?: string,
    reason?: string,
  ): Promise<OcrExtractionItem | null> => {
    return await runFourEyesMutation(
      'request-approval',
      extractionId,
      'pending_approval',
      'reason',
      reason,
      'Requested approval for',
    );
  };

  const approveFourEyes = async (
    extractionId?: string,
    note?: string,
  ): Promise<OcrExtractionItem | null> => {
    return await runFourEyesMutation(
      'four-eyes/approve',
      extractionId,
      'committed',
      'note',
      note,
      'Approved',
    );
  };

  const rejectFourEyes = async (
    extractionId?: string,
    reason?: string,
  ): Promise<OcrExtractionItem | null> => {
    return await runFourEyesMutation(
      'four-eyes/reject',
      extractionId,
      'rejected',
      'reason',
      reason,
      'Rejected',
    );
  };

  const dismissLockConflict = (): void => {
    lockConflict.value = null;
  };

  watch(
    () => toValue(batchId),
    (nextId, prevId) => {
      if (prevId !== undefined && nextId !== prevId) {
        loadSeq += 1;
        actionSeq += 1;
        stopHeartbeat();
        loadController?.abort();
        loadController = null;
        actionController?.abort();
        actionController = null;
        isLoading.value = false;
        isSaving.value = false;
        lockConflict.value = null;
        error.value = null;
        errorCode.value = null;
        notifiedCompletedBatchId = null;
      }
    },
  );

  const maybeStartInitialHeartbeat = (): void => {
    if (
      autoStartHeartbeat &&
      activeExtractionId.value !== null &&
      activeExtraction.value !== null &&
      !isTerminalStatus(activeExtraction.value.status)
    ) {
      startHeartbeat(activeExtractionId.value);
    }
  };

  if (getCurrentScope() !== undefined) {
    onScopeDispose(() => {
      stopHeartbeat();
      loadController?.abort();
      loadController = null;
      actionController?.abort();
      actionController = null;
    });
  }

  if (getCurrentInstance() !== null) {
    onMounted(maybeStartInitialHeartbeat);
  } else if (getCurrentScope() !== undefined) {
    maybeStartInitialHeartbeat();
  }

  return {
    batch: readonly(batch),
    extractions: readonly(extractions),
    activeExtractionId: readonly(activeExtractionId),
    activeExtraction,
    openTabs,
    lockConflict: readonly(lockConflict),
    isLoading: readonly(isLoading),
    isSaving: readonly(isSaving),
    isHeartbeatActive: readonly(isHeartbeatActive),
    isBatchCompleted,
    pendingCount,
    approvedCount,
    rejectedCount,
    error: readonly(error),
    errorCode: readonly(errorCode),
    announcement: readonly(announcement),
    loadBatch,
    selectExtraction,
    selectNext,
    selectPrevious,
    openTab,
    closeTab,
    reloadLatest,
    approveAndNext,
    deleteAndNext,
    addReviewerNote,
    requestApproval,
    approveFourEyes,
    rejectFourEyes,
    startHeartbeat,
    stopHeartbeat,
    dismissLockConflict,
  };
}
