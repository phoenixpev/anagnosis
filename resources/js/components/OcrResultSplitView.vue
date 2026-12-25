<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, shallowRef, useId, useTemplateRef, watch } from 'vue';
import type {
  BoundingBox,
  ExportFormat,
  OcrFontFamily,
  OcrLine,
  OcrPageResult,
  OcrProfile,
  OcrWarning,
  OcrWord,
  Point2D,
  QuadPoints,
  ScanResponse,
} from '../types';
import { clamp, clampBbox, defaultQuadForRect } from '../utils/geometry';
import { formatTranslation, resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

const {
  scan,
  editable = true,
  showHeatmap = true,
  initialMinConfidence = 0,
  activePage = 1,
  activeFieldBbox = null,
  errorBboxes = [],
  lineStripMode = false,
  fontFamily = 'default',
  showMinimap = false,
  dewarpEnabled = true,
  isDewarping = false,
  isDewarped = false,
  exportFormats = undefined,
  translations = null,
} = defineProps<{
  scan: ScanResponse | null;
  editable?: boolean;
  showHeatmap?: boolean;
  initialMinConfidence?: number;
  activePage?: number;
  activeFieldBbox?: BoundingBox | null;
  errorBboxes?: readonly BoundingBox[];
  lineStripMode?: boolean;
  fontFamily?: OcrFontFamily;
  showMinimap?: boolean;
  dewarpEnabled?: boolean;
  isDewarping?: boolean;
  isDewarped?: boolean;
  exportFormats?: readonly ExportFormat[];
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  'update:text': [text: string];
  'update:activePage': [page: number];
  'update:lineStripMode': [enabled: boolean];
  'update:fontFamily': [font: OcrFontFamily];
  'update:showMinimap': [enabled: boolean];
  'word-click': [word: OcrWord, event: MouseEvent | KeyboardEvent];
  'reocr-region': [payload: { page: number; bbox: BoundingBox }];
  'dewarp-apply': [
    payload: {
      page: number;
      mode: 'auto_flatten' | 'auto_book' | 'perspective';
      quad: QuadPoints | null;
      profile: OcrProfile;
    },
  ];
  'dewarp-revert': [payload: { page: number }];
  'save-as-template': [];
  export: [format: ExportFormat];
}>();

const confidenceSliderId = useId();
const textAreaId = useId();
const exportMenuId = useId();
const editorTabId = useId();
const syncTabId = useId();
const editorPanelId = useId();
const syncPanelId = useId();
const fontSelectId = useId();
const dewarpCornerHintId = useId();
const exportContainerRef = useTemplateRef<HTMLElement>('exportContainerEl');
const exportTriggerRef = useTemplateRef<HTMLButtonElement>('exportTriggerEl');
const editorTabRef = useTemplateRef<HTMLButtonElement>('editorTabEl');
const syncTabRef = useTemplateRef<HTMLButtonElement>('syncTabEl');
const pageCanvasRef = useTemplateRef<HTMLElement>('pageCanvasEl');
const reocrToggleRef = useTemplateRef<HTMLButtonElement>('reocrToggleEl');
const cancelDrawingBtnRef = useTemplateRef<HTMLButtonElement>('cancelDrawingBtnEl');
const dewarpBarRef = useTemplateRef<HTMLElement>('dewarpBarEl');
const dewarpToggleRef = useTemplateRef<HTMLButtonElement>('dewarpToggleEl');
const dewarpDoneBtnRef = useTemplateRef<HTMLButtonElement>('dewarpDoneBtnEl');
const wordButtonRefs = new Map<number, HTMLButtonElement>();
const syncChipRefs = new Map<number, HTMLButtonElement>();
const exportItemRefs = new Map<number, HTMLButtonElement>();

const t = computed(() => resolveTranslations(translations));

const currentPageNumber = shallowRef<number>(activePage);
const localText = shallowRef<string>(scan?.result?.text ?? '');
const heatmapEnabled = shallowRef<boolean>(showHeatmap);
const minConfidence = shallowRef<number>(initialMinConfidence);
const zoomPercent = shallowRef<number>(100);
const selectedWordIndex = shallowRef<number | null>(null);
const rightPaneMode = shallowRef<'editor' | 'sync'>('editor');
const exportMenuOpen = shallowRef<boolean>(false);
const localLineStripMode = shallowRef<boolean>(lineStripMode);
const localFontFamily = shallowRef<OcrFontFamily>(fontFamily);
const localShowMinimap = shallowRef<boolean>(showMinimap);
const reocrMode = shallowRef<boolean>(false);
const reocrDraftRect = shallowRef<BoundingBox | null>(null);
const lastReocrRect = shallowRef<BoundingBox | null>(null);
const dewarpMode = shallowRef<boolean>(false);
const perspectiveHandlesActive = shallowRef<boolean>(false);
const dewarpQuad = shallowRef<QuadPoints>(defaultQuadForRect(1, 1));
const naturalImageDims = shallowRef<{ w: number; h: number } | null>(null);
const liveAnnouncement = shallowRef<string>('');
let reocrStart: Point2D | null = null;
let activeReocrPointerId: number | null = null;
let activeCornerIndex: 0 | 1 | 2 | 3 | null = null;
let activeCornerPointerId: number | null = null;
let activeCornerButton: HTMLButtonElement | null = null;

const DEWARP_CORNER_LABELS: readonly string[] = [
  'Top-left dewarp corner',
  'Top-right dewarp corner',
  'Bottom-right dewarp corner',
  'Bottom-left dewarp corner',
];

const ALL_EXPORT_FORMATS: ReadonlyArray<{ format: ExportFormat; label: string }> = [
  { format: 'txt', label: 'Plain Text (.txt)' },
  { format: 'md', label: 'Markdown (.md)' },
  { format: 'json', label: 'JSON (.json)' },
  { format: 'csv', label: 'CSV (.csv)' },
  { format: 'tsv', label: 'TSV (.tsv)' },
  { format: 'xlsx', label: 'Excel (.xlsx)' },
  { format: 'pdf', label: 'Searchable PDF (.pdf)' },
  { format: 'pdfa', label: 'Archival PDF/A (.pdf)' },
  { format: 'hocr', label: 'hOCR (.hocr)' },
  { format: 'alto', label: 'ALTO XML (.xml)' },
  { format: 'page_xml', label: 'PAGE XML (.xml)' },
  { format: 'vcf', label: 'vCard (.vcf)' },
  { format: 'ics', label: 'iCalendar (.ics)' },
  { format: 'audit_pdf', label: 'Audit Report PDF (.pdf)' },
];

const EXPORT_FORMAT_MAP = new Map<ExportFormat, { format: ExportFormat; label: string }>(
  ALL_EXPORT_FORMATS.map((entry) => [entry.format, entry]),
);

const visibleExportFormats = computed<ReadonlyArray<{ format: ExportFormat; label: string }>>(() => {
  if (exportFormats === undefined) {
    return ALL_EXPORT_FORMATS;
  }
  const seen = new Set<ExportFormat>();
  const items: Array<{ format: ExportFormat; label: string }> = [];
  for (const fmt of exportFormats) {
    if (seen.has(fmt)) {
      continue;
    }
    const entry = EXPORT_FORMAT_MAP.get(fmt);
    if (entry !== undefined) {
      seen.add(fmt);
      items.push(entry);
    }
  }
  return items;
});

watch(
  () => activePage,
  (next) => {
    const nextPage = Math.max(1, next);
    if (nextPage !== currentPageNumber.value) {
      selectedWordIndex.value = null;
      cancelReocrSelection();
      lastReocrRect.value = null;
      resetDewarpState();
    }
    currentPageNumber.value = nextPage;
  },
);

watch(
  () => scan?.scan_id,
  () => {
    selectedWordIndex.value = null;
    cancelReocrSelection();
    lastReocrRect.value = null;
    resetDewarpState();
  },
);

watch(
  () => scan?.result?.text,
  (next) => {
    localText.value = next ?? '';
  },
);

watch(
  () => showHeatmap,
  (next) => {
    heatmapEnabled.value = next;
  },
);

watch(
  () => initialMinConfidence,
  (next) => {
    minConfidence.value = next;
  },
);

watch(
  () => lineStripMode,
  (next) => {
    localLineStripMode.value = next;
  },
);

watch(
  () => fontFamily,
  (next) => {
    localFontFamily.value = next;
  },
);

watch(
  () => showMinimap,
  (next) => {
    localShowMinimap.value = next;
  },
);

const pages = computed<readonly OcrPageResult[]>(() => scan?.result?.pages ?? []);

const currentPage = computed<OcrPageResult | null>(() => {
  if (pages.value.length === 0) {
    return null;
  }

  return (
    pages.value.find((p) => p.page_number === currentPageNumber.value) ??
    pages.value[0] ??
    null
  );
});

const currentWords = computed<readonly OcrWord[]>(() => currentPage.value?.words ?? []);
const currentLines = computed<readonly OcrLine[]>(() => currentPage.value?.lines ?? []);
const selectedWord = computed<OcrWord | null>(() => {
  const idx = selectedWordIndex.value;
  if (idx === null) {
    return null;
  }
  return currentWords.value[idx] ?? null;
});
const fontFamilyClass = computed<string>(() => {
  if (localFontFamily.value === 'mono') return 'ocr-font-mono';
  if (localFontFamily.value === 'dyslexic') return 'ocr-font-dyslexic';
  return 'ocr-font-default';
});
const rovingWordIndex = computed<number>(() => {
  const total = currentWords.value.length;
  if (total === 0) {
    return 0;
  }
  const idx = selectedWordIndex.value;
  if (idx === null || idx < 0 || idx >= total) {
    return 0;
  }
  return idx;
});

const currentPreviewUrl = computed<string | null>(() => {
  if (!scan) {
    return null;
  }

  const key = String(currentPage.value?.page_number ?? currentPageNumber.value);
  return scan.preview_urls[key] ?? null;
});

watch(currentPreviewUrl, (next) => {
  naturalImageDims.value = null;
  lastReocrRect.value = null;
  cancelReocrSelection();
  if (next === null && dewarpMode.value) {
    resetDewarpState();
  }
});

const dewarpPolygonSvg = computed<string>(() =>
  dewarpQuad.value.map((pt) => `${pt.x * 100},${pt.y * 100}`).join(' '),
);

const dewarpBarMessage = computed<string>(() => {
  if (isDewarping) {
    return t.value.viewer.dewarp_working;
  }
  if (dewarpMode.value) {
    return t.value.viewer.dewarp_banner;
  }
  return 'Dewarped preview active';
});

function onPreviewImageLoad(event: Event): void {
  const target = event.target;
  if (!(target instanceof HTMLImageElement)) {
    return;
  }
  if (target.naturalWidth > 0 && target.naturalHeight > 0) {
    naturalImageDims.value = {
      w: target.naturalWidth,
      h: target.naturalHeight,
    };
  }
}

function onPreviewImageError(): void {
  naturalImageDims.value = null;
}

const drawnBadgeClasses = computed<string[]>(() => {
  const rect = lastReocrRect.value;
  const classes: string[] = ['ocr-sv-reocr-badge'];
  if (rect === null) {
    return classes;
  }
  if (rect.y < 0.05) {
    classes.push(rect.y + rect.h <= 0.92 ? 'ocr-sv-reocr-badge-below' : 'ocr-sv-reocr-badge-inside');
  }
  if (rect.x > 0.75) {
    classes.push('ocr-sv-reocr-badge-end');
  }
  return classes;
});

const drawnStatusMessage = computed<string>(() =>
  formatTranslation(t.value.viewer.reocr_drawn_status, {
    page: currentPage.value?.page_number ?? currentPageNumber.value,
  }),
);

const oversizedWarnings = computed<OcrWarning[]>(() => {
  const warnings = scan?.result?.warnings ?? [];
  return warnings.filter((w) => w.code === 'oversized_page_downscaled');
});

const averageConfidencePct = computed<number | null>(() => {
  const raw = scan?.result?.average_confidence;
  if (raw === undefined || !Number.isFinite(raw)) {
    return null;
  }

  return Math.round(raw * 100);
});

const qualityScore = computed<number | null>(() => {
  const score = scan?.result?.quality_report?.overall_score;
  if (score === undefined || !Number.isFinite(score)) {
    return null;
  }

  return Math.round(score);
});

const pageAspectStyle = computed<Record<string, string>>(() => {
  const dims = currentPreviewUrl.value !== null ? naturalImageDims.value : null;
  const w = dims?.w ?? currentPage.value?.width_px ?? 1240;
  const h = dims?.h ?? currentPage.value?.height_px ?? 1754;
  return {
    aspectRatio: `${Math.max(1, w)} / ${Math.max(1, h)}`,
    width: `${zoomPercent.value}%`,
  };
});

function setWordRef(index: number, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    wordButtonRefs.set(index, el);
  } else {
    wordButtonRefs.delete(index);
  }
}

function setSyncChipRef(index: number, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    syncChipRefs.set(index, el);
  } else {
    syncChipRefs.delete(index);
  }
}

function setExportItemRef(index: number, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    exportItemRefs.set(index, el);
  } else {
    exportItemRefs.delete(index);
  }
}

function wordClass(word: OcrWord, index: number): string[] {
  const classes: string[] = ['ocr-sv-word-box', 'ocr-focus-ring'];

  if (heatmapEnabled.value) {
    if (word.confidence >= 0.85) {
      classes.push('ocr-bbox-high');
    } else if (word.confidence >= 0.6) {
      classes.push('ocr-bbox-medium');
    } else {
      classes.push('ocr-bbox-low');
    }
  } else {
    classes.push('ocr-sv-word-neutral');
  }

  if (word.confidence < minConfidence.value) {
    classes.push('ocr-sv-word-dimmed');
  }

  if (selectedWordIndex.value === index) {
    classes.push('ocr-bbox-active');
  }

  return classes;
}

function chipClass(word: OcrWord, index: number): string[] {
  const classes: string[] = ['ocr-sv-chip', 'ocr-focus-ring'];

  if (word.confidence >= 0.85) {
    classes.push('ocr-confidence-high');
  } else if (word.confidence >= 0.6) {
    classes.push('ocr-confidence-medium');
  } else {
    classes.push('ocr-confidence-low');
  }

  if (word.confidence < minConfidence.value) {
    classes.push('ocr-sv-word-dimmed');
  }

  if (selectedWordIndex.value === index) {
    classes.push('ocr-bbox-active');
  }

  return classes;
}

function bboxStyle(bbox: BoundingBox): Record<string, string> {
  const clamped = clampBbox(bbox);
  return {
    left: `${clamped.x * 100}%`,
    top: `${clamped.y * 100}%`,
    width: `${Math.max(0.4, clamped.w * 100)}%`,
    height: `${Math.max(0.4, clamped.h * 100)}%`,
  };
}

function handlePageSelect(pageNum: number): void {
  if (pageNum !== currentPageNumber.value) {
    lastReocrRect.value = null;
    resetDewarpState();
  }
  currentPageNumber.value = pageNum;
  selectedWordIndex.value = null;
  cancelReocrSelection();
  emit('update:activePage', pageNum);
}

function onTextInput(event: Event): void {
  const target = event.target;
  if (!(target instanceof HTMLTextAreaElement)) {
    return;
  }

  localText.value = target.value;
  emit('update:text', target.value);
}

function selectWord(word: OcrWord, index: number, event: MouseEvent | KeyboardEvent, focusChip: boolean): void {
  selectedWordIndex.value = index;
  emit('word-click', word, event);

  if (focusChip && rightPaneMode.value === 'sync') {
    syncChipRefs.get(index)?.scrollIntoView({ block: 'nearest' });
  } else if (!focusChip) {
    wordButtonRefs.get(index)?.scrollIntoView({ block: 'nearest' });
  }
}

function onOverlayKeydown(index: number, event: KeyboardEvent): void {
  const total = currentWords.value.length;
  if (total === 0) {
    return;
  }

  if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
    event.preventDefault();
    const nextIdx = (index + 1) % total;
    selectedWordIndex.value = nextIdx;
    wordButtonRefs.get(nextIdx)?.focus();
    return;
  }

  if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
    event.preventDefault();
    const prevIdx = (index - 1 + total) % total;
    selectedWordIndex.value = prevIdx;
    wordButtonRefs.get(prevIdx)?.focus();
    return;
  }

  if (event.key === 'Home') {
    event.preventDefault();
    selectedWordIndex.value = 0;
    wordButtonRefs.get(0)?.focus();
    return;
  }

  if (event.key === 'End') {
    event.preventDefault();
    const lastIdx = total - 1;
    selectedWordIndex.value = lastIdx;
    wordButtonRefs.get(lastIdx)?.focus();
  }
}

function onTabKeydown(mode: 'editor' | 'sync', event: KeyboardEvent): void {
  let targetMode: 'editor' | 'sync' | null = null;
  if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
    targetMode = mode === 'editor' ? 'sync' : 'editor';
  } else if (event.key === 'Home') {
    targetMode = 'editor';
  } else if (event.key === 'End') {
    targetMode = 'sync';
  }

  if (targetMode === null) {
    return;
  }

  event.preventDefault();
  if (localLineStripMode.value) {
    localLineStripMode.value = false;
    emit('update:lineStripMode', false);
  }
  rightPaneMode.value = targetMode;
  void nextTick(() => {
    if (targetMode === 'editor') {
      editorTabRef.value?.focus();
    } else {
      syncTabRef.value?.focus();
    }
  });
}

function closeExportMenu(restoreFocus: boolean): void {
  if (!exportMenuOpen.value) {
    return;
  }
  exportMenuOpen.value = false;
  if (restoreFocus) {
    void nextTick(() => {
      exportTriggerRef.value?.focus();
    });
  }
}

function openExportMenuAt(focusIndex: number): void {
  const total = visibleExportFormats.value.length;
  if (total === 0) {
    return;
  }
  exportMenuOpen.value = true;
  void nextTick(() => {
    const safeIdx = Math.max(0, Math.min(total - 1, focusIndex));
    exportItemRefs.get(safeIdx)?.focus();
  });
}

function onExportTriggerKeydown(event: KeyboardEvent): void {
  if (event.key === 'ArrowDown' || event.key === 'Enter' || event.key === ' ') {
    event.preventDefault();
    openExportMenuAt(0);
    return;
  }

  if (event.key === 'ArrowUp') {
    event.preventDefault();
    openExportMenuAt(visibleExportFormats.value.length - 1);
  }
}

function onExportMenuKeydown(index: number, event: KeyboardEvent): void {
  const total = visibleExportFormats.value.length;
  if (total === 0) {
    return;
  }

  if (event.key === 'ArrowDown') {
    event.preventDefault();
    exportItemRefs.get((index + 1) % total)?.focus();
    return;
  }

  if (event.key === 'ArrowUp') {
    event.preventDefault();
    exportItemRefs.get((index - 1 + total) % total)?.focus();
    return;
  }

  if (event.key === 'Home') {
    event.preventDefault();
    exportItemRefs.get(0)?.focus();
    return;
  }

  if (event.key === 'End') {
    event.preventDefault();
    exportItemRefs.get(total - 1)?.focus();
    return;
  }

  if (event.key === 'Escape') {
    event.preventDefault();
    event.stopPropagation();
    closeExportMenu(true);
    return;
  }

  if (event.key === 'Tab') {
    closeExportMenu(false);
  }
}

function onDocumentClick(event: MouseEvent): void {
  const container = exportContainerRef.value;
  if (container !== null && event.target instanceof Node && !container.contains(event.target)) {
    exportMenuOpen.value = false;
  }
}

function onDocumentKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Escape') {
    return;
  }

  if (exportMenuOpen.value) {
    event.preventDefault();
    closeExportMenu(true);
    return;
  }

  if (reocrDraftRect.value !== null || reocrStart !== null) {
    event.preventDefault();
    cancelReocrSelection();
    liveAnnouncement.value = 'Region re-OCR selection cancelled.';
    return;
  }

  if (dewarpMode.value) {
    event.preventDefault();
    const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
    const shouldRestoreFocus =
      activeEl === null ||
      activeEl === document.body ||
      activeEl === dewarpDoneBtnRef.value ||
      (dewarpBarRef.value?.contains(activeEl) ?? false) ||
      (pageCanvasRef.value?.contains(activeEl) ?? false);
    closeDewarpMode(shouldRestoreFocus);
    return;
  }

  if (reocrMode.value) {
    event.preventDefault();
    const shouldRestoreFocus =
      typeof document !== 'undefined' && document.activeElement === cancelDrawingBtnRef.value;
    reocrMode.value = false;
    cancelReocrSelection();
    liveAnnouncement.value = 'Region re-OCR selection mode disabled.';
    if (shouldRestoreFocus) {
      void nextTick(() => {
        reocrToggleRef.value?.focus();
      });
    }
  }
}

function detachDocumentListeners(): void {
  if (typeof document !== 'undefined') {
    document.removeEventListener('click', onDocumentClick);
    document.removeEventListener('keydown', onDocumentKeydown);
  }
}

watch(
  [exportMenuOpen, reocrMode, reocrDraftRect, dewarpMode],
  ([menuOpen, reocrActive, draftRect, dewarpActive]) => {
    if (typeof document === 'undefined') {
      return;
    }

    if (menuOpen) {
      document.addEventListener('click', onDocumentClick);
    } else {
      document.removeEventListener('click', onDocumentClick);
    }

    if (menuOpen || reocrActive || draftRect !== null || dewarpActive) {
      document.addEventListener('keydown', onDocumentKeydown);
    } else {
      document.removeEventListener('keydown', onDocumentKeydown);
    }
  },
);

function isMismatchedPointer(event: PointerEvent): boolean {
  return (
    activeReocrPointerId !== null &&
    typeof event.pointerId === 'number' &&
    event.pointerId !== activeReocrPointerId
  );
}

function releaseReocrPointerCapture(): void {
  const pointerId = activeReocrPointerId;
  activeReocrPointerId = null;
  const canvas = pageCanvasRef.value;
  if (canvas === null || pointerId === null || typeof canvas.releasePointerCapture !== 'function') {
    return;
  }
  try {
    if (typeof canvas.hasPointerCapture !== 'function' || canvas.hasPointerCapture(pointerId)) {
      canvas.releasePointerCapture(pointerId);
    }
  } catch {
    // Ignore synthetic pointer events without an active capture.
  }
}

function stopReocrPointerTracking(): void {
  releaseReocrPointerCapture();
  if (typeof window !== 'undefined') {
    window.removeEventListener('pointermove', onReocrPointerMove);
    window.removeEventListener('pointerup', onReocrPointerUp);
    window.removeEventListener('pointercancel', onReocrPointerCancel);
  }
}

function cancelReocrSelection(): void {
  if (reocrStart !== null || reocrDraftRect.value !== null || activeReocrPointerId !== null) {
    reocrStart = null;
    reocrDraftRect.value = null;
    stopReocrPointerTracking();
  }
}

function pointerToCanvasNormalized(event: PointerEvent): Point2D {
  const canvas = pageCanvasRef.value;
  if (canvas === null) {
    return { x: 0, y: 0 };
  }
  const rect = canvas.getBoundingClientRect();
  if (rect.width <= 0 || rect.height <= 0) {
    return { x: 0, y: 0 };
  }
  return {
    x: clamp((event.clientX - rect.left) / rect.width, 0, 1),
    y: clamp((event.clientY - rect.top) / rect.height, 0, 1),
  };
}

function onCanvasPointerDown(event: PointerEvent): void {
  if (!reocrMode.value || event.button !== 0 || activeReocrPointerId !== null) {
    return;
  }
  event.preventDefault();
  lastReocrRect.value = null;
  reocrStart = pointerToCanvasNormalized(event);
  reocrDraftRect.value = { x: reocrStart.x, y: reocrStart.y, w: 0, h: 0 };
  activeReocrPointerId = typeof event.pointerId === 'number' ? event.pointerId : null;
  const canvas = pageCanvasRef.value;
  if (canvas !== null && activeReocrPointerId !== null && typeof canvas.setPointerCapture === 'function') {
    try {
      canvas.setPointerCapture(activeReocrPointerId);
    } catch {
      // Ignore synthetic pointer events without an active browser pointer ID.
    }
  }
  if (typeof window !== 'undefined') {
    window.addEventListener('pointermove', onReocrPointerMove);
    window.addEventListener('pointerup', onReocrPointerUp);
    window.addEventListener('pointercancel', onReocrPointerCancel);
  }
}

function onReocrPointerMove(event: PointerEvent): void {
  if (reocrStart === null || isMismatchedPointer(event)) {
    return;
  }
  const pt = pointerToCanvasNormalized(event);
  const x1 = Math.min(reocrStart.x, pt.x);
  const y1 = Math.min(reocrStart.y, pt.y);
  const x2 = Math.max(reocrStart.x, pt.x);
  const y2 = Math.max(reocrStart.y, pt.y);
  reocrDraftRect.value = clampBbox({ x: x1, y: y1, w: x2 - x1, h: y2 - y1 });
}

function onReocrPointerUp(event: PointerEvent): void {
  if (isMismatchedPointer(event)) {
    return;
  }
  const rect = reocrDraftRect.value;
  reocrStart = null;
  reocrDraftRect.value = null;
  stopReocrPointerTracking();
  if (rect !== null && rect.w >= 0.008 && rect.h >= 0.008) {
    const normalized = clampBbox(rect);
    const page = currentPage.value?.page_number ?? currentPageNumber.value;
    lastReocrRect.value = normalized;
    emit('reocr-region', {
      page,
      bbox: normalized,
    });
    liveAnnouncement.value = `Requested region re-OCR on page ${page}. ${t.value.viewer.reocr_drawn_badge}.`;
  }
}

function onReocrPointerCancel(event: PointerEvent): void {
  if (isMismatchedPointer(event)) {
    return;
  }
  cancelReocrSelection();
  liveAnnouncement.value = 'Region re-OCR selection cancelled.';
}

function toggleLineStripMode(): void {
  const next = !localLineStripMode.value;
  localLineStripMode.value = next;
  emit('update:lineStripMode', next);
  liveAnnouncement.value = next ? 'Line strip mode enabled.' : 'Line strip mode disabled.';
}

function toggleMinimap(): void {
  const next = !localShowMinimap.value;
  localShowMinimap.value = next;
  emit('update:showMinimap', next);
  liveAnnouncement.value = next ? 'Page overview minimap shown.' : 'Page overview minimap hidden.';
}

function onFontFamilyChange(event: Event): void {
  const target = event.target;
  if (!(target instanceof HTMLSelectElement)) {
    return;
  }
  const next = target.value as OcrFontFamily;
  localFontFamily.value = next;
  emit('update:fontFamily', next);
  liveAnnouncement.value = `Reading font changed to ${next}.`;
}

function toggleReocrMode(): void {
  const next = !reocrMode.value;
  reocrMode.value = next;
  if (next) {
    dewarpMode.value = false;
    perspectiveHandlesActive.value = false;
    stopCornerPointerTracking();
  } else {
    cancelReocrSelection();
  }
  liveAnnouncement.value = next
    ? t.value.viewer.reocr_draw_banner
    : 'Region re-OCR selection mode disabled.';
}

function cloneQuad(quad: QuadPoints): QuadPoints {
  return [
    { x: quad[0].x, y: quad[0].y },
    { x: quad[1].x, y: quad[1].y },
    { x: quad[2].x, y: quad[2].y },
    { x: quad[3].x, y: quad[3].y },
  ];
}

function stopCornerPointerTracking(): void {
  const pointerId = activeCornerPointerId;
  const targetBtn = activeCornerButton;
  activeCornerIndex = null;
  activeCornerPointerId = null;
  activeCornerButton = null;

  if (targetBtn !== null && pointerId !== null && typeof targetBtn.releasePointerCapture === 'function') {
    try {
      if (typeof targetBtn.hasPointerCapture !== 'function' || targetBtn.hasPointerCapture(pointerId)) {
        targetBtn.releasePointerCapture(pointerId);
      }
    } catch {
      // Ignore synthetic pointer events without an active capture.
    }
  }

  if (typeof window !== 'undefined') {
    window.removeEventListener('pointermove', onDewarpCornerPointerMove);
    window.removeEventListener('pointerup', onDewarpCornerPointerUp);
    window.removeEventListener('pointercancel', onDewarpCornerPointerUp);
  }
}

function resetDewarpState(): void {
  stopCornerPointerTracking();
  dewarpMode.value = false;
  perspectiveHandlesActive.value = false;
  dewarpQuad.value = defaultQuadForRect(1, 1);
}

function toggleDewarpMode(): void {
  if (dewarpMode.value) {
    closeDewarpMode(false);
    return;
  }
  reocrMode.value = false;
  cancelReocrSelection();
  dewarpMode.value = true;
  liveAnnouncement.value = t.value.viewer.dewarp_banner;
}

function closeDewarpMode(restoreFocus: boolean): void {
  stopCornerPointerTracking();
  dewarpMode.value = false;
  perspectiveHandlesActive.value = false;
  liveAnnouncement.value = 'Dewarp mode closed.';
  if (restoreFocus && !isDewarping) {
    void nextTick(() => {
      dewarpToggleRef.value?.focus();
    });
  }
}

function togglePerspectiveHandles(): void {
  const next = !perspectiveHandlesActive.value;
  perspectiveHandlesActive.value = next;
  if (!next) {
    stopCornerPointerTracking();
  }
  liveAnnouncement.value = next
    ? '4-corner perspective handles shown. Drag or use arrow keys to adjust.'
    : '4-corner perspective handles hidden.';
}

function resetDewarpQuad(): void {
  dewarpQuad.value = defaultQuadForRect(1, 1);
  liveAnnouncement.value = 'Perspective corners reset.';
}

function emitAutoFlattenDewarp(): void {
  const page = currentPage.value?.page_number ?? currentPageNumber.value;
  emit('dewarp-apply', {
    page,
    mode: 'auto_flatten',
    quad: null,
    profile: 'book_page',
  });
  liveAnnouncement.value = t.value.viewer.dewarp_working;
}

function emitPerspectiveDewarp(): void {
  const page = currentPage.value?.page_number ?? currentPageNumber.value;
  emit('dewarp-apply', {
    page,
    mode: 'perspective',
    quad: cloneQuad(dewarpQuad.value),
    profile: 'mobile_photo',
  });
  liveAnnouncement.value = t.value.viewer.dewarp_working;
}

function emitDewarpRevert(): void {
  const page = currentPage.value?.page_number ?? currentPageNumber.value;
  emit('dewarp-revert', { page });
  liveAnnouncement.value = 'Reverting to original page image.';
}

function onDewarpCornerPointerDown(index: 0 | 1 | 2 | 3, event: PointerEvent): void {
  if (isDewarping || event.button !== 0 || activeCornerIndex !== null) {
    return;
  }
  event.preventDefault();
  activeCornerIndex = index;
  activeCornerPointerId = typeof event.pointerId === 'number' ? event.pointerId : null;
  activeCornerButton = event.currentTarget instanceof HTMLButtonElement ? event.currentTarget : null;

  if (
    activeCornerButton !== null &&
    activeCornerPointerId !== null &&
    typeof activeCornerButton.setPointerCapture === 'function'
  ) {
    try {
      activeCornerButton.setPointerCapture(activeCornerPointerId);
    } catch {
      // Ignore synthetic pointer events without an active browser pointer ID.
    }
  }

  if (typeof window !== 'undefined') {
    window.addEventListener('pointermove', onDewarpCornerPointerMove);
    window.addEventListener('pointerup', onDewarpCornerPointerUp);
    window.addEventListener('pointercancel', onDewarpCornerPointerUp);
  }
}

function onDewarpCornerPointerMove(event: PointerEvent): void {
  if (activeCornerIndex === null) {
    return;
  }
  if (
    activeCornerPointerId !== null &&
    typeof event.pointerId === 'number' &&
    event.pointerId !== activeCornerPointerId
  ) {
    return;
  }

  const pt = pointerToCanvasNormalized(event);
  const updated = cloneQuad(dewarpQuad.value);
  updated[activeCornerIndex] = pt;
  dewarpQuad.value = updated;
}

function onDewarpCornerPointerUp(event: PointerEvent): void {
  if (
    activeCornerPointerId !== null &&
    typeof event.pointerId === 'number' &&
    event.pointerId !== activeCornerPointerId
  ) {
    return;
  }
  stopCornerPointerTracking();
}

function onDewarpCornerKeydown(index: 0 | 1 | 2 | 3, event: KeyboardEvent): void {
  if (isDewarping) {
    return;
  }
  const step = event.shiftKey ? 0.05 : 0.01;
  let dx = 0;
  let dy = 0;

  if (event.key === 'ArrowLeft') dx = -step;
  else if (event.key === 'ArrowRight') dx = step;
  else if (event.key === 'ArrowUp') dy = -step;
  else if (event.key === 'ArrowDown') dy = step;
  else return;

  event.preventDefault();
  const updated = cloneQuad(dewarpQuad.value);
  const current = updated[index];
  const nextPoint: Point2D = {
    x: clamp(current.x + dx, 0, 1),
    y: clamp(current.y + dy, 0, 1),
  };
  updated[index] = nextPoint;
  dewarpQuad.value = updated;
  const label = DEWARP_CORNER_LABELS[index] ?? 'Corner';
  liveAnnouncement.value = `${label} moved to ${Math.round(nextPoint.x * 100)}%, ${Math.round(nextPoint.y * 100)}%.`;
}

function cancelDrawingMode(): void {
  reocrMode.value = false;
  cancelReocrSelection();
  liveAnnouncement.value = 'Region re-OCR selection mode disabled.';
  void nextTick(() => {
    reocrToggleRef.value?.focus();
  });
}

function clearReocrBox(): void {
  lastReocrRect.value = null;
  liveAnnouncement.value = 'Drawn region cleared.';
  void nextTick(() => {
    if (reocrMode.value) {
      cancelDrawingBtnRef.value?.focus();
      return;
    }
    reocrToggleRef.value?.focus();
  });
}

function triggerSelectedWordReocr(): void {
  const word = selectedWord.value;
  if (word === null) {
    return;
  }
  emit('reocr-region', {
    page: currentPage.value?.page_number ?? currentPageNumber.value,
    bbox: clampBbox(word.bbox),
  });
  liveAnnouncement.value = `Requested re-OCR for "${word.text}".`;
}

function triggerLineReocr(line: OcrLine): void {
  emit('reocr-region', {
    page: currentPage.value?.page_number ?? currentPageNumber.value,
    bbox: clampBbox(line.bbox),
  });
  liveAnnouncement.value = `Requested re-OCR for line on page ${currentPage.value?.page_number ?? currentPageNumber.value}.`;
}

function selectPaneTab(mode: 'editor' | 'sync'): void {
  if (localLineStripMode.value) {
    localLineStripMode.value = false;
    emit('update:lineStripMode', false);
  }
  rightPaneMode.value = mode;
}

onBeforeUnmount(() => {
  detachDocumentListeners();
  stopReocrPointerTracking();
  stopCornerPointerTracking();
});

function handleExport(format: ExportFormat): void {
  closeExportMenu(true);
  emit('export', format);
}

function zoomOut(): void {
  zoomPercent.value = Math.max(50, zoomPercent.value - 25);
}

function zoomIn(): void {
  zoomPercent.value = Math.min(200, zoomPercent.value + 25);
}

function zoomFit(): void {
  zoomPercent.value = 100;
}
</script>

<template>
  <section class="ocr-root ocr-panel ocr-sv" aria-label="OCR result split view">
    <!-- Empty state -->
    <div v-if="!scan || !scan.result" class="ocr-sv-empty ocr-muted">
      <p class="ocr-sv-empty-title">No scan result loaded</p>
      <p class="ocr-sv-empty-sub">Upload or select a document to inspect bounding boxes and edit extracted text.</p>
    </div>

    <template v-else>
      <!-- Oversized page downscaled banner -->
      <div
        v-for="(warning, idx) in oversizedWarnings"
        :key="`oversized-${idx}`"
        class="ocr-banner ocr-banner-info ocr-sv-banner"
        role="status"
      >
        {{ warning.message || t.quality.oversized_downscaled }}
      </div>

      <!-- Toolbar -->
      <div class="ocr-sv-toolbar">
        <div class="ocr-sv-toolbar-group">
          <div v-if="pages.length > 1" class="ocr-sv-page-nav" role="group" aria-label="Page navigation">
            <button
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              :disabled="currentPageNumber <= 1"
              aria-label="Previous page"
              @click="handlePageSelect(currentPageNumber - 1)"
            >
              Prev
            </button>
            <span class="ocr-tabular ocr-sv-page-indicator">
              Page {{ currentPageNumber }} / {{ pages.length }}
            </span>
            <button
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              :disabled="currentPageNumber >= pages.length"
              aria-label="Next page"
              @click="handlePageSelect(currentPageNumber + 1)"
            >
              Next
            </button>
          </div>

          <div class="ocr-sv-zoom" role="group" aria-label="Zoom controls">
            <button
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              aria-label="Zoom out"
              @click="zoomOut"
            >
              −
            </button>
            <span class="ocr-tabular ocr-sv-zoom-label">{{ zoomPercent }}%</span>
            <button
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              aria-label="Zoom in"
              @click="zoomIn"
            >
              +
            </button>
            <button
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              @click="zoomFit"
            >
              Fit
            </button>
          </div>

          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            :class="{ 'ocr-btn-active': heatmapEnabled }"
            :aria-pressed="heatmapEnabled"
            @click="heatmapEnabled = !heatmapEnabled"
          >
            Heatmap
          </button>

          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            :class="{ 'ocr-btn-active': localLineStripMode }"
            :aria-pressed="localLineStripMode"
            @click="toggleLineStripMode"
          >
            {{ t.viewer.line_strips }}
          </button>

          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            :class="{ 'ocr-btn-active': localShowMinimap }"
            :aria-pressed="localShowMinimap"
            @click="toggleMinimap"
          >
            {{ t.viewer.minimap }}
          </button>

          <button
            ref="reocrToggleEl"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            :class="{ 'ocr-btn-active': reocrMode }"
            :aria-pressed="reocrMode"
            @click="toggleReocrMode"
          >
            {{ t.viewer.reocr_region }}
          </button>

          <button
            v-if="dewarpEnabled && currentPreviewUrl"
            ref="dewarpToggleEl"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            :class="{ 'ocr-btn-active': dewarpMode }"
            :aria-pressed="dewarpMode"
            :disabled="isDewarping"
            @click="toggleDewarpMode"
          >
            {{ t.viewer.dewarp_toggle }}
          </button>

          <span
            v-if="isDewarped && !dewarpMode"
            class="ocr-pill ocr-confidence-high ocr-sv-dewarp-badge"
          >
            {{ t.viewer.dewarp_applied_badge }}
          </span>

          <button
            v-if="selectedWord"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            @click="triggerSelectedWordReocr"
          >
            {{ t.viewer.reocr_active_word }}
          </button>

          <div class="ocr-sv-font-control">
            <label :for="fontSelectId" class="ocr-label ocr-sv-conf-label">
              {{ t.viewer.font_label }}
            </label>
            <select
              :id="fontSelectId"
              class="ocr-select ocr-sv-font-select ocr-focus-ring"
              :value="localFontFamily"
              @change="onFontFamilyChange"
            >
              <option value="default">{{ t.viewer.font_default }}</option>
              <option value="mono">{{ t.viewer.font_mono }}</option>
              <option value="dyslexic">{{ t.viewer.font_dyslexic }}</option>
            </select>
          </div>

          <div class="ocr-sv-conf-control">
            <label :for="confidenceSliderId" class="ocr-label ocr-sv-conf-label ocr-tabular">
              Min {{ Math.round(minConfidence * 100) }}%
            </label>
            <input
              :id="confidenceSliderId"
              v-model.number="minConfidence"
              type="range"
              min="0"
              max="1"
              step="0.05"
              class="ocr-sv-range ocr-focus-ring"
            />
          </div>
        </div>

        <div class="ocr-sv-toolbar-group">
          <span v-if="averageConfidencePct !== null" class="ocr-pill ocr-surface-subtle ocr-tabular">
            Avg {{ averageConfidencePct }}%
          </span>
          <span v-if="qualityScore !== null" class="ocr-pill ocr-surface-subtle ocr-tabular">
            Quality {{ qualityScore }}/100
          </span>

          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            @click="emit('save-as-template')"
          >
            {{ t.actions.save_as_template }}
          </button>

          <div v-if="visibleExportFormats.length > 0" ref="exportContainerEl" class="ocr-sv-export-wrap">
            <button
              ref="exportTriggerEl"
              type="button"
              class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
              aria-haspopup="menu"
              :aria-expanded="exportMenuOpen"
              :aria-controls="exportMenuId"
              @click="exportMenuOpen ? closeExportMenu(false) : openExportMenuAt(0)"
              @keydown="onExportTriggerKeydown"
            >
              {{ t.actions.export }}
            </button>

            <ul
              v-if="exportMenuOpen"
              :id="exportMenuId"
              role="menu"
              class="ocr-sv-export-menu"
            >
              <li v-for="(item, idx) in visibleExportFormats" :key="item.format" role="none">
                <button
                  :ref="(el) => setExportItemRef(idx, el)"
                  type="button"
                  role="menuitem"
                  class="ocr-sv-export-item ocr-focus-ring"
                  @click="handleExport(item.format)"
                  @keydown="onExportMenuKeydown(idx, $event)"
                >
                  {{ item.label }}
                </button>
              </li>
            </ul>
          </div>
        </div>
      </div>

      <p class="ocr-sr-only" aria-live="polite">
        {{ liveAnnouncement }}
      </p>

      <!-- Heatmap legend -->
      <div v-if="heatmapEnabled" class="ocr-sv-legend">
        <span class="ocr-pill ocr-confidence-high">High ≥ 85% (solid)</span>
        <span class="ocr-pill ocr-confidence-medium">Medium 60–84% (dashed)</span>
        <span class="ocr-pill ocr-confidence-low">Low &lt; 60% (dotted)</span>
      </div>

      <!-- Page overview minimap -->
      <div
        v-if="localShowMinimap && pages.length > 0"
        class="ocr-minimap-rail ocr-sv-minimap"
        role="region"
        aria-label="Page overview minimap"
      >
        <button
          v-for="pg in pages"
          :key="`mini-${pg.page_number}`"
          type="button"
          class="ocr-minimap-tile ocr-sv-minimap-tile ocr-focus-ring"
          :class="{ 'ocr-minimap-tile-active': pg.page_number === currentPageNumber }"
          :aria-current="pg.page_number === currentPageNumber ? 'page' : undefined"
          :aria-label="`Jump to page ${pg.page_number} (${Math.round(pg.average_confidence * 100)}% confidence)`"
          @click="handlePageSelect(pg.page_number)"
        >
          <span class="ocr-tabular ocr-sv-minimap-num">{{ pg.page_number }}</span>
          <span
            v-if="pg.average_confidence < 0.6"
            class="ocr-sv-minimap-warn"
            aria-hidden="true"
          >!</span>
          <span class="ocr-tabular ocr-sv-minimap-pct">{{ Math.round(pg.average_confidence * 100) }}%</span>
        </button>
      </div>

      <!-- Side-by-side split layout -->
      <div class="ocr-sv-grid">
        <!-- Left: draw bar + image canvas with normalized bbox overlays -->
        <div class="ocr-sv-canvas-column">
          <div
            v-if="reocrMode || lastReocrRect"
            class="ocr-sv-draw-bar"
            role="region"
            :aria-label="t.viewer.reocr_region"
          >
            <p class="ocr-sv-draw-bar-text">
              {{ reocrMode ? t.viewer.reocr_draw_banner : drawnStatusMessage }}
            </p>
            <div class="ocr-sv-draw-bar-actions">
              <button
                v-if="lastReocrRect"
                type="button"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                @click="clearReocrBox"
              >
                {{ t.viewer.reocr_clear_box }}
              </button>
              <button
                v-if="reocrMode"
                ref="cancelDrawingBtnEl"
                type="button"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                @click="cancelDrawingMode"
              >
                {{ t.viewer.reocr_cancel_drawing }}
              </button>
            </div>
          </div>

          <div
            v-if="(dewarpEnabled && dewarpMode) || isDewarped"
            ref="dewarpBarEl"
            class="ocr-sv-dewarp-bar"
            role="region"
            :aria-label="t.viewer.dewarp_toggle"
          >
            <p class="ocr-sv-draw-bar-text" role="status">
              {{ dewarpBarMessage }}
            </p>
            <div class="ocr-sv-draw-bar-actions">
              <template v-if="dewarpEnabled && dewarpMode">
                <button
                  type="button"
                  class="ocr-btn ocr-btn-sm ocr-focus-ring"
                  :disabled="isDewarping"
                  @click="emitAutoFlattenDewarp"
                >
                  {{ t.viewer.dewarp_auto_flatten }}
                </button>
                <button
                  type="button"
                  class="ocr-btn ocr-btn-sm ocr-focus-ring"
                  :class="{ 'ocr-btn-active': perspectiveHandlesActive }"
                  :aria-pressed="perspectiveHandlesActive"
                  :disabled="isDewarping"
                  @click="togglePerspectiveHandles"
                >
                  {{ t.viewer.dewarp_perspective }}
                </button>
                <template v-if="perspectiveHandlesActive">
                  <button
                    type="button"
                    class="ocr-btn ocr-btn-sm ocr-focus-ring"
                    :disabled="isDewarping"
                    @click="resetDewarpQuad"
                  >
                    {{ t.viewer.dewarp_reset_corners }}
                  </button>
                  <button
                    type="button"
                    class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
                    :disabled="isDewarping"
                    @click="emitPerspectiveDewarp"
                  >
                    {{ t.viewer.dewarp_apply }}
                  </button>
                </template>
              </template>
              <button
                v-if="isDewarped"
                type="button"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                :disabled="isDewarping"
                @click="emitDewarpRevert"
              >
                {{ t.viewer.dewarp_revert }}
              </button>
              <button
                v-if="dewarpEnabled && dewarpMode"
                ref="dewarpDoneBtnEl"
                type="button"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                @click="closeDewarpMode(true)"
              >
                {{ t.viewer.dewarp_cancel }}
              </button>
            </div>
          </div>

          <p :id="dewarpCornerHintId" class="ocr-sr-only">
            Use arrow keys to move this corner, or Shift plus arrow keys for larger steps. Press Escape to exit dewarp mode.
          </p>

          <div class="ocr-canvas-stage ocr-sv-canvas-pane">
            <div
              ref="pageCanvasEl"
              class="ocr-sv-page-canvas"
              :class="{
                'ocr-sv-reocr-cursor': reocrMode,
                'ocr-sv-drawing-active': reocrMode,
                'ocr-sv-dewarp-active': dewarpMode,
              }"
              :style="pageAspectStyle"
              @pointerdown="onCanvasPointerDown"
            >
              <img
                v-if="currentPreviewUrl"
                :src="currentPreviewUrl"
                :alt="`Scanned document page ${currentPage?.page_number ?? currentPageNumber}`"
                class="ocr-sv-page-img"
                draggable="false"
                @load="onPreviewImageLoad"
                @error="onPreviewImageError"
              />
              <div v-else class="ocr-sv-no-preview ocr-subtle">
                Page {{ currentPage?.page_number ?? currentPageNumber }} (no server preview image)
              </div>

              <!-- Word bounding boxes -->
              <button
                v-for="(word, idx) in currentWords"
                :key="`w-${currentPageNumber}-${idx}`"
                :ref="(el) => setWordRef(idx, el)"
                type="button"
                :tabindex="idx === rovingWordIndex ? 0 : -1"
                :class="wordClass(word, idx)"
                :style="bboxStyle(word.bbox)"
                :aria-label="`${word.text} (${Math.round(word.confidence * 100)}% confidence)`"
                :aria-pressed="selectedWordIndex === idx"
                :title="`${word.text} — ${Math.round(word.confidence * 100)}%`"
                @click="selectWord(word, idx, $event, true)"
                @keydown="onOverlayKeydown(idx, $event)"
              >
                <span class="ocr-sr-only">{{ word.text }}</span>
              </button>

              <!-- Active field provenance highlight -->
              <div
                v-if="activeFieldBbox"
                class="ocr-bbox-active ocr-sv-field-highlight"
                :style="bboxStyle(activeFieldBbox)"
                aria-hidden="true"
              />

              <!-- Validation hard-error bounding boxes -->
              <div
                v-for="(errBox, idx) in errorBboxes"
                :key="`err-${idx}`"
                class="ocr-bbox-error ocr-sv-field-highlight"
                :style="bboxStyle(errBox)"
                aria-hidden="true"
              />

              <!-- Persistent last drawn region re-OCR selection -->
              <div
                v-if="lastReocrRect"
                class="ocr-sv-reocr-selection"
                :style="bboxStyle(lastReocrRect)"
                aria-hidden="true"
              >
                <span :class="drawnBadgeClasses">
                  {{ t.viewer.reocr_drawn_badge }}
                </span>
              </div>

              <!-- Region re-OCR draft selection rectangle -->
              <div
                v-if="reocrDraftRect"
                class="ocr-sv-reocr-draft"
                :style="bboxStyle(reocrDraftRect)"
                aria-hidden="true"
              />

              <!-- 4-corner perspective dewarp polygon & draggable handles -->
              <template v-if="dewarpEnabled && dewarpMode && perspectiveHandlesActive">
                <svg
                  class="ocr-sv-dewarp-svg"
                  viewBox="0 0 100 100"
                  preserveAspectRatio="none"
                  aria-hidden="true"
                >
                  <polygon
                    class="ocr-sv-dewarp-polygon"
                    :points="dewarpPolygonSvg"
                    vector-effect="non-scaling-stroke"
                  />
                </svg>

                <button
                  v-for="(pt, idx) in dewarpQuad"
                  :key="`dewarp-corner-${idx}`"
                  type="button"
                  class="ocr-sv-dewarp-handle ocr-focus-ring"
                  :style="{ left: `${pt.x * 100}%`, top: `${pt.y * 100}%` }"
                  :aria-label="`${idx + 1}: ${DEWARP_CORNER_LABELS[idx] ?? 'Corner'}: x ${Math.round(pt.x * 100)}%, y ${Math.round(pt.y * 100)}%`"
                  :aria-describedby="dewarpCornerHintId"
                  :disabled="isDewarping"
                  @pointerdown.stop="onDewarpCornerPointerDown(idx as 0 | 1 | 2 | 3, $event)"
                  @keydown="onDewarpCornerKeydown(idx as 0 | 1 | 2 | 3, $event)"
                >
                  {{ idx + 1 }}
                </button>
              </template>
            </div>
          </div>
        </div>

        <!-- Right: editable text, synchronized words, or line strips -->
        <div class="ocr-sv-text-pane">
          <div class="ocr-sv-pane-header">
            <div class="ocr-sv-pane-tabs" role="tablist" aria-label="Text view mode">
              <button
                :id="editorTabId"
                ref="editorTabEl"
                type="button"
                role="tab"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                :class="{ 'ocr-btn-active': !localLineStripMode && rightPaneMode === 'editor' }"
                :aria-selected="!localLineStripMode && rightPaneMode === 'editor'"
                :aria-controls="!localLineStripMode && rightPaneMode === 'editor' ? editorPanelId : undefined"
                :tabindex="rightPaneMode === 'editor' ? 0 : -1"
                @click="selectPaneTab('editor')"
                @keydown="onTabKeydown('editor', $event)"
              >
                {{ editable ? 'Editable text' : 'Extracted text' }}
              </button>
              <button
                :id="syncTabId"
                ref="syncTabEl"
                type="button"
                role="tab"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                :class="{ 'ocr-btn-active': !localLineStripMode && rightPaneMode === 'sync' }"
                :aria-selected="!localLineStripMode && rightPaneMode === 'sync'"
                :aria-controls="!localLineStripMode && rightPaneMode === 'sync' ? syncPanelId : undefined"
                :tabindex="rightPaneMode === 'sync' ? 0 : -1"
                @click="selectPaneTab('sync')"
                @keydown="onTabKeydown('sync', $event)"
              >
                Word sync ({{ currentWords.length }})
              </button>
            </div>
          </div>

          <div
            v-if="localLineStripMode"
            class="ocr-sv-panel-scroll ocr-focus-ring"
            role="region"
            aria-label="Line strip inspection"
            tabindex="0"
          >
            <p v-if="currentLines.length === 0" class="ocr-sv-empty-sub ocr-muted ocr-sv-strip-empty">
              No recognized lines on this page.
            </p>
            <ol v-else class="ocr-sv-linestrips">
              <li
                v-for="(line, lIdx) in currentLines"
                :key="`line-${currentPageNumber}-${lIdx}`"
                class="ocr-linestrip-row ocr-sv-linestrip-item"
              >
                <div class="ocr-sv-linestrip-meta">
                  <span class="ocr-pill ocr-surface-subtle ocr-tabular">L{{ lIdx + 1 }}</span>
                  <span
                    class="ocr-pill ocr-tabular"
                    :class="
                      line.confidence >= 0.85
                        ? 'ocr-confidence-high'
                        : line.confidence >= 0.6
                          ? 'ocr-confidence-medium'
                          : 'ocr-confidence-low'
                    "
                  >
                    {{ Math.round(line.confidence * 100) }}%
                  </span>
                  <span v-if="line.reading_direction === 'rtl'" class="ocr-pill ocr-surface-subtle">
                    RTL
                  </span>
                  <button
                    type="button"
                    class="ocr-btn ocr-btn-sm ocr-focus-ring"
                    :aria-label="`${t.viewer.reocr_region} line ${lIdx + 1}`"
                    @click="triggerLineReocr(line)"
                  >
                    {{ t.viewer.reocr_region }}
                  </button>
                </div>
                <p
                  class="ocr-sv-linestrip-text"
                  :class="fontFamilyClass"
                  :dir="line.reading_direction === 'rtl' ? 'rtl' : 'ltr'"
                >
                  {{ line.text }}
                </p>
              </li>
            </ol>
          </div>

          <div
            v-else-if="rightPaneMode === 'editor'"
            :id="editorPanelId"
            role="tabpanel"
            :aria-labelledby="editorTabId"
            tabindex="0"
            class="ocr-sv-editor-wrap ocr-focus-ring"
          >
            <label :for="textAreaId" class="ocr-sr-only">Extracted OCR text</label>
            <textarea
              v-if="editable"
              :id="textAreaId"
              class="ocr-textarea ocr-sv-textarea ocr-focus-ring"
              :class="fontFamilyClass"
              :value="localText"
              @input="onTextInput"
            />
            <pre v-else class="ocr-sv-readonly-pre" :class="fontFamilyClass">{{ localText }}</pre>
          </div>

          <div
            v-else
            :id="syncPanelId"
            role="tabpanel"
            :aria-labelledby="syncTabId"
            tabindex="0"
            class="ocr-sv-panel-scroll ocr-focus-ring"
          >
            <ul class="ocr-sv-chips-wrap" aria-label="Recognized words">
              <li
                v-for="(word, idx) in currentWords"
                :key="`c-${currentPageNumber}-${idx}`"
                class="ocr-sv-chip-item"
              >
                <button
                  :ref="(el) => setSyncChipRef(idx, el)"
                  type="button"
                  :class="chipClass(word, idx)"
                  :aria-pressed="selectedWordIndex === idx"
                  :title="`${Math.round(word.confidence * 100)}% confidence`"
                  @click="selectWord(word, idx, $event, false)"
                >
                  <span>{{ word.text }}</span>
                  <span class="ocr-sv-chip-pct ocr-tabular">{{ Math.round(word.confidence * 100) }}%</span>
                </button>
              </li>
            </ul>
          </div>
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.ocr-sv {
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.ocr-sv-empty {
  padding: 2.5rem 1.25rem;
  text-align: center;
}

.ocr-sv-empty-title {
  margin: 0;
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-sv-empty-sub {
  margin: 0.375rem 0 0;
  font-size: 0.8125rem;
}

.ocr-sv-banner {
  margin: 0.625rem 0.75rem 0;
}

.ocr-sv-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.625rem 0.75rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-sv-toolbar-group {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-sv-page-nav,
.ocr-sv-zoom {
  display: inline-flex;
  align-items: center;
  gap: 0.25rem;
}

.ocr-sv-page-indicator,
.ocr-sv-zoom-label {
  font-size: 0.75rem;
  font-weight: 500;
  padding: 0 0.25rem;
  white-space: nowrap;
}

.ocr-sv-conf-control {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
}

.ocr-sv-conf-label {
  margin: 0;
  font-size: 0.75rem;
  white-space: nowrap;
}

.ocr-sv-range {
  width: 5.5rem;
  accent-color: var(--ocr-accent);
}

.ocr-sv-export-wrap {
  position: relative;
}

.ocr-sv-export-menu {
  position: absolute;
  right: 0;
  top: calc(100% + 0.25rem);
  z-index: 30;
  min-width: 12.5rem;
  margin: 0;
  padding: 0.25rem;
  list-style: none;
  background-color: var(--ocr-surface-elevated);
  border: 1px solid var(--ocr-border);
  border-radius: var(--ocr-radius-md);
  box-shadow: var(--ocr-shadow-md);
}

.ocr-sv-export-item {
  width: 100%;
  text-align: left;
  padding: 0.4375rem 0.625rem;
  border: 0;
  border-radius: var(--ocr-radius-sm);
  background: transparent;
  color: var(--ocr-text);
  font-size: 0.8125rem;
  cursor: pointer;
}

.ocr-sv-export-item:hover {
  background-color: var(--ocr-surface-subtle);
}

.ocr-sv-legend {
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
  padding: 0.375rem 0.75rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface);
  font-size: 0.6875rem;
}

.ocr-sv-grid {
  display: grid;
  grid-template-columns: 1fr;
  min-height: 24rem;
}

@media (min-width: 768px) {
  .ocr-sv-grid {
    grid-template-columns: minmax(0, 1.15fr) minmax(0, 0.85fr);
  }
}

.ocr-sv-canvas-column {
  display: flex;
  flex-direction: column;
  min-width: 0;
  border-bottom: 1px solid var(--ocr-border-subtle);
}

@media (min-width: 768px) {
  .ocr-sv-canvas-column {
    border-bottom: 0;
    border-right: 1px solid var(--ocr-border-subtle);
  }
}

.ocr-sv-draw-bar,
.ocr-sv-dewarp-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  flex-shrink: 0;
  padding: 0.5rem 0.75rem;
  background-color: var(--ocr-accent-soft);
  color: var(--ocr-text);
  border-bottom: 1px solid var(--ocr-accent-border);
  font-size: 0.8125rem;
  line-height: 1.25rem;
}

.ocr-sv-dewarp-badge {
  font-size: 0.6875rem;
}

.ocr-sv-draw-bar-text {
  margin: 0;
  font-weight: 500;
}

.ocr-sv-draw-bar-actions {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-sv-canvas-pane {
  flex: 1;
  border: 0;
  border-radius: 0;
  padding: 0.75rem;
  overflow: auto;
  max-height: 36rem;
}

.ocr-sv-page-canvas {
  position: relative;
  margin: 0 auto;
  background-color: var(--ocr-surface);
  box-shadow: var(--ocr-shadow-sm);
  min-width: 12rem;
}

.ocr-sv-page-img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: fill;
}

.ocr-sv-no-preview {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 0.8125rem;
  padding: 1rem;
  text-align: center;
}

.ocr-sv-word-box {
  position: absolute;
  padding: 0;
  margin: 0;
  cursor: pointer;
  border-radius: 2px;
  transition: opacity var(--ocr-transition-fast) var(--ocr-ease-standard);
}

.ocr-sv-word-neutral {
  background-color: rgba(29, 78, 216, 0.08);
  border: 1px solid rgba(29, 78, 216, 0.4);
}

.ocr-sv-word-box.ocr-sv-word-dimmed {
  opacity: 0.35;
}

.ocr-sv-chip.ocr-sv-word-dimmed {
  opacity: 1;
  background-color: var(--ocr-surface-subtle);
  color: var(--ocr-text-muted);
  border: 1px dashed var(--ocr-control-border);
}

.ocr-sv-field-highlight {
  position: absolute;
  pointer-events: none;
  border-radius: 2px;
}

.ocr-sv-text-pane {
  display: flex;
  flex-direction: column;
  min-width: 0;
  max-height: 36rem;
}

.ocr-sv-pane-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0.5rem 0.75rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-sv-pane-tabs {
  display: inline-flex;
  gap: 0.375rem;
}

.ocr-sv-editor-wrap {
  flex: 1;
  padding: 0.75rem;
  display: flex;
}

.ocr-sv-textarea {
  flex: 1;
  min-height: 18rem;
  resize: vertical;
  font-size: 0.8125rem;
  line-height: 1.4rem;
}

.ocr-sv-readonly-pre {
  flex: 1;
  margin: 0;
  padding: 0.625rem;
  overflow: auto;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-subtle);
  font-size: 0.8125rem;
  line-height: 1.4rem;
  white-space: pre-wrap;
  word-break: break-word;
}

.ocr-sv-panel-scroll {
  flex: 1;
  overflow-y: auto;
}

.ocr-sv-chips-wrap {
  list-style: none;
  margin: 0;
  padding: 0.75rem;
  display: flex;
  flex-wrap: wrap;
  align-content: flex-start;
  gap: 0.375rem;
}

.ocr-sv-chip-item {
  display: inline-flex;
}

.ocr-sv-chip {
  display: inline-flex;
  align-items: center;
  gap: 0.25rem;
  padding: 0.1875rem 0.5rem;
  border-radius: var(--ocr-radius-sm);
  font-size: 0.75rem;
  line-height: 1.125rem;
  cursor: pointer;
}

.ocr-sv-chip-pct {
  font-size: 0.6875rem;
  opacity: 0.85;
}

.ocr-sv-font-control {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
}

.ocr-sv-font-select {
  width: auto;
  min-height: 1.75rem;
  padding: 0.1875rem 0.5rem;
  font-size: 0.75rem;
}

.ocr-sv-minimap {
  display: flex;
  flex-wrap: nowrap;
  gap: 0.375rem;
  padding: 0.5rem 0.75rem;
  overflow-x: auto;
}

.ocr-sv-minimap-tile {
  position: relative;
  display: inline-flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  min-width: 3.25rem;
  min-height: 3.5rem;
  padding: 0.25rem 0.375rem;
  border-radius: var(--ocr-radius-sm);
  cursor: pointer;
}

.ocr-sv-minimap-num {
  font-size: 0.875rem;
  font-weight: 700;
}

.ocr-sv-minimap-pct {
  font-size: 0.6875rem;
  color: var(--ocr-text-muted);
}

.ocr-sv-minimap-warn {
  position: absolute;
  top: 0.125rem;
  right: 0.25rem;
  font-size: 0.75rem;
  font-weight: 700;
  color: var(--ocr-error-fg);
}

.ocr-sv-reocr-cursor,
.ocr-sv-drawing-active {
  cursor: crosshair;
  touch-action: none;
  user-select: none;
  -webkit-user-select: none;
}

.ocr-sv-drawing-active .ocr-sv-word-box,
.ocr-sv-drawing-active .ocr-sv-page-img,
.ocr-sv-dewarp-active .ocr-sv-word-box,
.ocr-sv-dewarp-active .ocr-sv-page-img {
  pointer-events: none;
}

.ocr-sv-dewarp-svg {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  pointer-events: none;
  z-index: 16;
}

.ocr-sv-dewarp-polygon {
  fill: rgba(29, 78, 216, 0.12);
  fill: color-mix(in srgb, var(--ocr-accent) 14%, transparent);
  stroke: var(--ocr-accent);
  stroke-width: 2;
}

.ocr-sv-dewarp-handle {
  position: absolute;
  transform: translate(-50%, -50%);
  z-index: 17;
  width: 1.75rem;
  height: 1.75rem;
  border-radius: 9999px;
  border: 2px solid var(--ocr-accent);
  background-color: var(--ocr-surface);
  color: var(--ocr-accent);
  font-size: 0.75rem;
  font-weight: 700;
  cursor: grab;
  box-shadow: var(--ocr-shadow-sm);
  touch-action: none;
}

.ocr-sv-dewarp-handle:active {
  cursor: grabbing;
}

.ocr-sv-dewarp-handle:disabled {
  cursor: not-allowed;
  opacity: 0.6;
}

.ocr-sv-reocr-selection {
  position: absolute;
  border: 2px dashed var(--ocr-accent);
  background-color: rgba(29, 78, 216, 0.12);
  background-color: color-mix(in srgb, var(--ocr-accent) 12%, transparent);
  box-shadow: 0 0 0 2px var(--ocr-accent-soft);
  pointer-events: none;
  z-index: 14;
}

.ocr-sv-reocr-badge {
  position: absolute;
  top: -1.375rem;
  left: -2px;
  display: inline-flex;
  align-items: center;
  padding: 0.0625rem 0.375rem;
  border-radius: 3px;
  background-color: var(--ocr-accent);
  color: var(--ocr-accent-contrast);
  font-size: 0.6875rem;
  font-weight: 600;
  line-height: 1.125rem;
  white-space: nowrap;
  pointer-events: none;
}

.ocr-sv-reocr-badge-below {
  top: calc(100% + 2px);
}

.ocr-sv-reocr-badge-inside {
  top: 2px;
  left: 2px;
}

.ocr-sv-reocr-badge-end {
  left: auto;
  right: -2px;
}

.ocr-sv-reocr-draft {
  position: absolute;
  border: 2px dashed var(--ocr-accent);
  background-color: rgba(29, 78, 216, 0.18);
  background-color: color-mix(in srgb, var(--ocr-accent) 18%, transparent);
  pointer-events: none;
  z-index: 15;
}

.ocr-sv-strip-empty {
  padding: 1rem;
  text-align: center;
}

.ocr-sv-linestrips {
  list-style: none;
  margin: 0;
  padding: 0.75rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-sv-linestrip-item {
  padding: 0.5rem 0.625rem;
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.ocr-sv-linestrip-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-sv-linestrip-text {
  margin: 0;
  font-size: 0.875rem;
  word-break: break-word;
}
</style>
