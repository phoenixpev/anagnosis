/**
 * Headless redaction boxes state, undo/redo stack, client-side Canvas EXIF-stripping
 * flatten helper, and server-side redaction commit composable.
 */

import { computed, getCurrentScope, onScopeDispose, readonly, ref, shallowRef } from 'vue';
import type { ComputedRef, DeepReadonly, Ref } from 'vue';
import type { BoundingBox, RedactionBox } from '../types';
import { flattenCanvasWithoutExif } from '../utils/canvasRedactor';
import type { FlattenRedactionOptions, RedactionImageSource } from '../utils/canvasRedactor';
import { clampBbox } from '../utils/geometry';
import { DEFAULT_OCR_PREFIX, isAbortError, joinOcrUrl, ocrFetchJson } from '../utils/http';

export type RedactionBoxesByPage = Record<number, RedactionBox[]>;

export interface ServerRedactionResponse {
  scan_id: string;
  redacted_preview_url?: string | null;
  redacted_preview_urls?: Record<string, string>;
  verified?: boolean;
  box_count?: number;
}

export interface UseOcrRedactionOptions {
  prefix?: string;
  maxHistory?: number;
}

export interface AddRedactionBoxOptions {
  id?: string;
  label?: string | null;
  fill_color?: string;
}

export interface UseOcrRedactionReturn {
  boxesByPage: DeepReadonly<Ref<RedactionBoxesByPage>>;
  canUndo: ComputedRef<boolean>;
  canRedo: ComputedRef<boolean>;
  isCommitting: Readonly<Ref<boolean>>;
  error: Readonly<Ref<string | null>>;
  addBox: (page: number, bbox: BoundingBox, opts?: AddRedactionBoxOptions) => RedactionBox;
  updateBox: (page: number, id: string, bbox: BoundingBox) => boolean;
  removeBox: (page: number, id: string) => void;
  clearPage: (page: number) => void;
  clearAll: () => void;
  undo: () => boolean;
  redo: () => boolean;
  flattenCanvasWithoutExif: (
    imageEl: RedactionImageSource,
    boxes: readonly RedactionBox[],
    options?: FlattenRedactionOptions,
  ) => Promise<Blob>;
  commitServerRedaction: (scanId: string) => Promise<ServerRedactionResponse | null>;
}

function createRedactionId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return `red_${crypto.randomUUID()}`;
  }

  return `red_${Date.now()}_${Math.random().toString(36).slice(2, 9)}`;
}

function cloneBoxesByPage(source: RedactionBoxesByPage): RedactionBoxesByPage {
  const cloned: RedactionBoxesByPage = {};

  for (const [pageKey, list] of Object.entries(source)) {
    const pageNumber = Number.parseInt(pageKey, 10);
    if (!Number.isFinite(pageNumber) || list === undefined) {
      continue;
    }

    cloned[pageNumber] = list.map((box) => ({
      ...box,
      bbox: { ...box.bbox },
    }));
  }

  return cloned;
}

export function useOcrRedaction(options: UseOcrRedactionOptions = {}): UseOcrRedactionReturn {
  const prefix = options.prefix ?? DEFAULT_OCR_PREFIX;
  const maxHistory = Math.max(1, options.maxHistory ?? 50);

  const boxesByPage = ref<RedactionBoxesByPage>({});
  const undoStack = ref<RedactionBoxesByPage[]>([]);
  const redoStack = ref<RedactionBoxesByPage[]>([]);
  const isCommitting = shallowRef<boolean>(false);
  const error = shallowRef<string | null>(null);

  const canUndo = computed(() => undoStack.value.length > 0);
  const canRedo = computed(() => redoStack.value.length > 0);

  let activeController: AbortController | null = null;

  const pushHistory = (): void => {
    const snapshot = cloneBoxesByPage(boxesByPage.value);
    const next = [...undoStack.value, snapshot];
    undoStack.value = next.length > maxHistory ? next.slice(next.length - maxHistory) : next;
    redoStack.value = [];
  };

  const addBox = (
    page: number,
    bbox: BoundingBox,
    opts: AddRedactionBoxOptions = {},
  ): RedactionBox => {
    const pageNumber = Math.max(1, Math.round(page));
    pushHistory();

    const newBox: RedactionBox = {
      id: opts.id ?? createRedactionId(),
      page: pageNumber,
      bbox: clampBbox(bbox),
      label: opts.label ?? null,
      fill_color: opts.fill_color ?? '#000000',
    };

    const existing = boxesByPage.value[pageNumber] ?? [];
    boxesByPage.value = {
      ...boxesByPage.value,
      [pageNumber]: [...existing, newBox],
    };

    return newBox;
  };

  const updateBox = (page: number, id: string, bbox: BoundingBox): boolean => {
    const pageNumber = Math.max(1, Math.round(page));
    const existing = boxesByPage.value[pageNumber];
    if (existing === undefined || !existing.some((box) => box.id === id)) {
      return false;
    }

    pushHistory();
    boxesByPage.value = {
      ...boxesByPage.value,
      [pageNumber]: existing.map((box) =>
        box.id === id ? { ...box, bbox: clampBbox(bbox) } : box,
      ),
    };
    return true;
  };

  const removeBox = (page: number, id: string): void => {
    const pageNumber = Math.max(1, Math.round(page));
    const existing = boxesByPage.value[pageNumber];
    if (existing === undefined || !existing.some((box) => box.id === id)) {
      return;
    }

    pushHistory();
    const filtered = existing.filter((box) => box.id !== id);
    const next = { ...boxesByPage.value };

    if (filtered.length === 0) {
      delete next[pageNumber];
    } else {
      next[pageNumber] = filtered;
    }

    boxesByPage.value = next;
  };

  const clearPage = (page: number): void => {
    const pageNumber = Math.max(1, Math.round(page));
    const existing = boxesByPage.value[pageNumber];
    if (existing === undefined || existing.length === 0) {
      return;
    }

    pushHistory();
    const next = { ...boxesByPage.value };
    delete next[pageNumber];
    boxesByPage.value = next;
  };

  const clearAll = (): void => {
    if (Object.keys(boxesByPage.value).length === 0) {
      return;
    }

    pushHistory();
    boxesByPage.value = {};
  };

  const undo = (): boolean => {
    const previous = undoStack.value[undoStack.value.length - 1];
    if (previous === undefined) {
      return false;
    }

    redoStack.value = [...redoStack.value, cloneBoxesByPage(boxesByPage.value)];
    undoStack.value = undoStack.value.slice(0, -1);
    boxesByPage.value = cloneBoxesByPage(previous);
    return true;
  };

  const redo = (): boolean => {
    const nextEntry = redoStack.value[redoStack.value.length - 1];
    if (nextEntry === undefined) {
      return false;
    }

    undoStack.value = [...undoStack.value, cloneBoxesByPage(boxesByPage.value)];
    redoStack.value = redoStack.value.slice(0, -1);
    boxesByPage.value = cloneBoxesByPage(nextEntry);
    return true;
  };

  const commitServerRedaction = async (
    scanId: string,
  ): Promise<ServerRedactionResponse | null> => {
    if (!scanId) {
      error.value = 'No scan ID provided for redaction commit.';
      return null;
    }

    activeController?.abort();
    const controller = new AbortController();
    activeController = controller;
    isCommitting.value = true;
    error.value = null;

    const allBoxes: RedactionBox[] = [];
    for (const list of Object.values(boxesByPage.value)) {
      if (list !== undefined) {
        for (const box of list) {
          allBoxes.push({
            ...box,
            bbox: clampBbox(box.bbox),
          });
        }
      }
    }

    try {
      const { data } = await ocrFetchJson<ServerRedactionResponse>(
        joinOcrUrl(prefix, `/scans/${encodeURIComponent(scanId)}/redact`),
        {
          method: 'POST',
          signal: controller.signal,
          body: JSON.stringify({
            boxes: allBoxes,
          }),
        },
      );
      return data;
    } catch (cause) {
      if (isAbortError(cause)) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to apply server redaction.';
      return null;
    } finally {
      if (activeController === controller) {
        activeController = null;
        isCommitting.value = false;
      }
    }
  };

  if (getCurrentScope()) {
    onScopeDispose(() => {
      activeController?.abort();
      activeController = null;
    });
  }

  return {
    boxesByPage: readonly(boxesByPage),
    canUndo,
    canRedo,
    isCommitting: readonly(isCommitting),
    error: readonly(error),
    addBox,
    updateBox,
    removeBox,
    clearPage,
    clearAll,
    undo,
    redo,
    flattenCanvasWithoutExif,
    commitServerRedaction,
  };
}
