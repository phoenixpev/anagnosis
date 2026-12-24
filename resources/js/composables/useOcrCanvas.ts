/**
 * Headless canvas viewport, selection, coordinate conversion, snapping,
 * and undo/redo history composable.
 */

import { computed, readonly, ref, shallowRef } from 'vue';
import type { ComputedRef, DeepReadonly, Ref } from 'vue';
import type { BoundingBox, OcrWord, PixelRect, Point2D, StylusPointerSample } from '../types';
import { estimateInkHullRect } from '../utils/canvasRedactor';
import {
  clamp,
  clampBbox,
  normalizedToPx,
  pxToNormalized,
  snapRectToWords,
} from '../utils/geometry';
import type { SnapToWordsResult } from '../utils/geometry';

export interface CanvasHistorySnapshot {
  zoom: number;
  pan: Point2D;
  rotation: number;
  activePage: number;
  selection: BoundingBox | null;
}

export interface UseOcrCanvasOptions {
  initialZoom?: number;
  minZoom?: number;
  maxZoom?: number;
  zoomStep?: number;
  snapThreshold?: number;
  maxHistory?: number;
  initialPage?: number;
}

export type PointerSampleInput = Pick<
  PointerEvent,
  'pressure' | 'pointerType' | 'tiltX' | 'tiltY' | 'clientX' | 'clientY'
> & {
  timeStamp?: number;
};

export interface UseOcrCanvasReturn {
  zoom: Readonly<Ref<number>>;
  pan: DeepReadonly<Ref<Point2D>>;
  rotation: Readonly<Ref<number>>;
  activePage: Readonly<Ref<number>>;
  selection: DeepReadonly<Ref<BoundingBox | null>>;
  pressure: Readonly<Ref<number>>;
  pointerType: Readonly<Ref<string>>;
  tiltX: Readonly<Ref<number>>;
  tiltY: Readonly<Ref<number>>;
  isStylusActive: ComputedRef<boolean>;
  lastPointerSample: DeepReadonly<Ref<StylusPointerSample | null>>;
  canUndo: ComputedRef<boolean>;
  canRedo: ComputedRef<boolean>;
  normalizedToPx: (bbox: BoundingBox, widthPx: number, heightPx: number) => PixelRect;
  pxToNormalized: (rect: PixelRect, widthPx: number, heightPx: number) => BoundingBox;
  snapToWords: (rect: BoundingBox, words: readonly OcrWord[]) => SnapToWordsResult;
  snapToInkHull: (
    rect: BoundingBox,
    imageData: ImageData,
    luminanceThreshold?: number,
  ) => BoundingBox | null;
  recordPointerEvent: (event: PointerSampleInput) => StylusPointerSample;
  resetPointerState: () => void;
  setZoom: (value: number) => void;
  zoomIn: (step?: number) => void;
  zoomOut: (step?: number) => void;
  setPan: (point: Point2D) => void;
  setRotation: (degrees: number) => void;
  rotateBy: (deltaDegrees: number) => void;
  setActivePage: (page: number) => void;
  setSelection: (bbox: BoundingBox | null) => void;
  fitToWidth: (containerWidthPx: number, pageWidthPx: number) => number;
  pushHistory: (snapshot?: CanvasHistorySnapshot) => void;
  undo: () => CanvasHistorySnapshot | null;
  redo: () => CanvasHistorySnapshot | null;
  clearHistory: () => void;
}

function normalizeDegrees(value: number): number {
  if (!Number.isFinite(value)) {
    return 0;
  }

  const normalized = value % 360;
  return normalized < 0 ? normalized + 360 : normalized;
}

function cloneSnapshot(snapshot: CanvasHistorySnapshot): CanvasHistorySnapshot {
  return {
    zoom: snapshot.zoom,
    pan: { x: snapshot.pan.x, y: snapshot.pan.y },
    rotation: snapshot.rotation,
    activePage: snapshot.activePage,
    selection: snapshot.selection === null ? null : { ...snapshot.selection },
  };
}

export function useOcrCanvas(options: UseOcrCanvasOptions = {}): UseOcrCanvasReturn {
  const minZoom = options.minZoom ?? 0.25;
  const maxZoom = options.maxZoom ?? 5;
  const zoomStep = options.zoomStep ?? 0.25;
  const snapThreshold = options.snapThreshold ?? 0.008;
  const maxHistory = Math.max(1, options.maxHistory ?? 50);

  const zoom = shallowRef<number>(clamp(options.initialZoom ?? 1, minZoom, maxZoom));
  const pan = ref<Point2D>({ x: 0, y: 0 });
  const rotation = shallowRef<number>(0);
  const activePage = shallowRef<number>(Math.max(1, options.initialPage ?? 1));
  const selection = ref<BoundingBox | null>(null);
  const pressure = shallowRef<number>(0);
  const pointerType = shallowRef<string>('mouse');
  const tiltX = shallowRef<number>(0);
  const tiltY = shallowRef<number>(0);
  const lastPointerSample = shallowRef<StylusPointerSample | null>(null);

  const isStylusActive = computed<boolean>(() => pointerType.value === 'pen');

  const undoStack = ref<CanvasHistorySnapshot[]>([]);
  const redoStack = ref<CanvasHistorySnapshot[]>([]);

  const canUndo = computed(() => undoStack.value.length > 0);
  const canRedo = computed(() => redoStack.value.length > 0);

  const currentSnapshot = (): CanvasHistorySnapshot => ({
    zoom: zoom.value,
    pan: { x: pan.value.x, y: pan.value.y },
    rotation: rotation.value,
    activePage: activePage.value,
    selection: selection.value === null ? null : { ...selection.value },
  });

  const applySnapshot = (snapshot: CanvasHistorySnapshot): void => {
    zoom.value = clamp(snapshot.zoom, minZoom, maxZoom);
    pan.value = { x: snapshot.pan.x, y: snapshot.pan.y };
    rotation.value = normalizeDegrees(snapshot.rotation);
    activePage.value = Math.max(1, Math.round(snapshot.activePage));
    selection.value = snapshot.selection === null ? null : clampBbox(snapshot.selection);
  };

  const pushHistory = (snapshot?: CanvasHistorySnapshot): void => {
    const entry = cloneSnapshot(snapshot ?? currentSnapshot());
    const next = [...undoStack.value, entry];
    undoStack.value = next.length > maxHistory ? next.slice(next.length - maxHistory) : next;
    redoStack.value = [];
  };

  const undo = (): CanvasHistorySnapshot | null => {
    const previous = undoStack.value[undoStack.value.length - 1];
    if (previous === undefined) {
      return null;
    }

    redoStack.value = [...redoStack.value, currentSnapshot()];
    undoStack.value = undoStack.value.slice(0, -1);
    applySnapshot(previous);

    return cloneSnapshot(previous);
  };

  const redo = (): CanvasHistorySnapshot | null => {
    const nextEntry = redoStack.value[redoStack.value.length - 1];
    if (nextEntry === undefined) {
      return null;
    }

    undoStack.value = [...undoStack.value, currentSnapshot()];
    redoStack.value = redoStack.value.slice(0, -1);
    applySnapshot(nextEntry);

    return cloneSnapshot(nextEntry);
  };

  const clearHistory = (): void => {
    undoStack.value = [];
    redoStack.value = [];
  };

  const setZoom = (value: number): void => {
    zoom.value = clamp(value, minZoom, maxZoom);
  };

  const zoomIn = (step = zoomStep): void => {
    setZoom(zoom.value + Math.abs(step));
  };

  const zoomOut = (step = zoomStep): void => {
    setZoom(zoom.value - Math.abs(step));
  };

  const setPan = (point: Point2D): void => {
    pan.value = {
      x: Number.isFinite(point.x) ? point.x : 0,
      y: Number.isFinite(point.y) ? point.y : 0,
    };
  };

  const setRotation = (degrees: number): void => {
    rotation.value = normalizeDegrees(degrees);
  };

  const rotateBy = (deltaDegrees: number): void => {
    rotation.value = normalizeDegrees(rotation.value + deltaDegrees);
  };

  const setActivePage = (page: number): void => {
    activePage.value = Math.max(1, Math.round(page));
  };

  const setSelection = (bbox: BoundingBox | null): void => {
    selection.value = bbox === null ? null : clampBbox(bbox);
  };

  const fitToWidth = (containerWidthPx: number, pageWidthPx: number): number => {
    if (containerWidthPx <= 0 || pageWidthPx <= 0) {
      return zoom.value;
    }

    const ratio = clamp(containerWidthPx / pageWidthPx, minZoom, maxZoom);
    zoom.value = Number(ratio.toFixed(4));
    pan.value = { x: 0, y: 0 };
    return zoom.value;
  };

  const snapToWords = (rect: BoundingBox, words: readonly OcrWord[]): SnapToWordsResult => {
    return snapRectToWords(rect, words, snapThreshold);
  };

  const snapToInkHull = (
    rect: BoundingBox,
    imageData: ImageData,
    luminanceThreshold?: number,
  ): BoundingBox | null => {
    return estimateInkHullRect(rect, imageData, luminanceThreshold);
  };

  const recordPointerEvent = (event: PointerSampleInput): StylusPointerSample => {
    const safePressure = Number.isFinite(event.pressure) ? clamp(event.pressure, 0, 1) : 0;
    const safeType =
      typeof event.pointerType === 'string' && event.pointerType.trim().length > 0
        ? event.pointerType.trim()
        : 'mouse';
    const safeTiltX = Number.isFinite(event.tiltX) ? clamp(event.tiltX, -90, 90) : 0;
    const safeTiltY = Number.isFinite(event.tiltY) ? clamp(event.tiltY, -90, 90) : 0;
    const sample: StylusPointerSample = {
      pressure: safePressure,
      pointer_type: safeType,
      tilt_x: safeTiltX,
      tilt_y: safeTiltY,
      x: Number.isFinite(event.clientX) ? event.clientX : 0,
      y: Number.isFinite(event.clientY) ? event.clientY : 0,
      timestamp_ms:
        typeof event.timeStamp === 'number' && Number.isFinite(event.timeStamp)
          ? event.timeStamp
          : Date.now(),
    };

    pressure.value = safePressure;
    pointerType.value = safeType;
    tiltX.value = safeTiltX;
    tiltY.value = safeTiltY;
    lastPointerSample.value = sample;
    return sample;
  };

  const resetPointerState = (): void => {
    pressure.value = 0;
    pointerType.value = 'mouse';
    tiltX.value = 0;
    tiltY.value = 0;
    lastPointerSample.value = null;
  };

  return {
    zoom: readonly(zoom),
    pan: readonly(pan),
    rotation: readonly(rotation),
    activePage: readonly(activePage),
    selection: readonly(selection),
    pressure: readonly(pressure),
    pointerType: readonly(pointerType),
    tiltX: readonly(tiltX),
    tiltY: readonly(tiltY),
    isStylusActive,
    lastPointerSample: readonly(lastPointerSample),
    canUndo,
    canRedo,
    normalizedToPx,
    pxToNormalized,
    snapToWords,
    snapToInkHull,
    recordPointerEvent,
    resetPointerState,
    setZoom,
    zoomIn,
    zoomOut,
    setPan,
    setRotation,
    rotateBy,
    setActivePage,
    setSelection,
    fitToWidth,
    pushHistory,
    undo,
    redo,
    clearHistory,
  };
}
