<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, shallowRef, useId, useTemplateRef, watch } from 'vue';
import type {
  BoundingBox,
  ExportFormat,
  OcrPageResult,
  OcrWarning,
  OcrWord,
  ScanResponse,
} from '../types';
import { clampBbox } from '../utils/geometry';
import { resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

const {
  scan,
  editable = true,
  showHeatmap = true,
  initialMinConfidence = 0,
  activePage = 1,
  activeFieldBbox = null,
  errorBboxes = [],
  translations = null,
} = defineProps<{
  scan: ScanResponse | null;
  editable?: boolean;
  showHeatmap?: boolean;
  initialMinConfidence?: number;
  activePage?: number;
  activeFieldBbox?: BoundingBox | null;
  errorBboxes?: readonly BoundingBox[];
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  'update:text': [text: string];
  'update:activePage': [page: number];
  'word-click': [word: OcrWord, event: MouseEvent | KeyboardEvent];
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
const exportContainerRef = useTemplateRef<HTMLElement>('exportContainerEl');
const exportTriggerRef = useTemplateRef<HTMLButtonElement>('exportTriggerEl');
const editorTabRef = useTemplateRef<HTMLButtonElement>('editorTabEl');
const syncTabRef = useTemplateRef<HTMLButtonElement>('syncTabEl');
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

const EXPORT_FORMATS: ReadonlyArray<{ format: ExportFormat; label: string }> = [
  { format: 'txt', label: 'Plain Text (.txt)' },
  { format: 'md', label: 'Markdown (.md)' },
  { format: 'json', label: 'JSON (.json)' },
  { format: 'csv', label: 'CSV (.csv)' },
  { format: 'tsv', label: 'TSV (.tsv)' },
  { format: 'pdf', label: 'Searchable PDF (.pdf)' },
];

watch(
  () => activePage,
  (next) => {
    currentPageNumber.value = Math.max(1, next);
    selectedWordIndex.value = null;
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
  const w = currentPage.value?.width_px ?? 1240;
  const h = currentPage.value?.height_px ?? 1754;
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
  currentPageNumber.value = pageNum;
  selectedWordIndex.value = null;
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
  exportMenuOpen.value = true;
  void nextTick(() => {
    const safeIdx = Math.max(0, Math.min(EXPORT_FORMATS.length - 1, focusIndex));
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
    openExportMenuAt(EXPORT_FORMATS.length - 1);
  }
}

function onExportMenuKeydown(index: number, event: KeyboardEvent): void {
  const total = EXPORT_FORMATS.length;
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
  if (event.key === 'Escape' && exportMenuOpen.value) {
    event.preventDefault();
    closeExportMenu(true);
  }
}

function detachMenuListeners(): void {
  if (typeof document !== 'undefined') {
    document.removeEventListener('click', onDocumentClick);
    document.removeEventListener('keydown', onDocumentKeydown);
  }
}

watch(exportMenuOpen, (isOpen) => {
  if (typeof document === 'undefined') {
    return;
  }

  if (isOpen) {
    document.addEventListener('click', onDocumentClick);
    document.addEventListener('keydown', onDocumentKeydown);
  } else {
    detachMenuListeners();
  }
});

onBeforeUnmount(() => {
  detachMenuListeners();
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

          <div ref="exportContainerEl" class="ocr-sv-export-wrap">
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
              <li v-for="(item, idx) in EXPORT_FORMATS" :key="item.format" role="none">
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

      <!-- Heatmap legend -->
      <div v-if="heatmapEnabled" class="ocr-sv-legend">
        <span class="ocr-pill ocr-confidence-high">High ≥ 85% (solid)</span>
        <span class="ocr-pill ocr-confidence-medium">Medium 60–84% (dashed)</span>
        <span class="ocr-pill ocr-confidence-low">Low &lt; 60% (dotted)</span>
      </div>

      <!-- Side-by-side split layout -->
      <div class="ocr-sv-grid">
        <!-- Left: image canvas with normalized bbox overlays -->
        <div class="ocr-canvas-stage ocr-sv-canvas-pane">
          <div class="ocr-sv-page-canvas" :style="pageAspectStyle">
            <img
              v-if="currentPreviewUrl"
              :src="currentPreviewUrl"
              :alt="`Scanned document page ${currentPage?.page_number ?? currentPageNumber}`"
              class="ocr-sv-page-img"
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
          </div>
        </div>

        <!-- Right: editable text & synchronized word panel -->
        <div class="ocr-sv-text-pane">
          <div class="ocr-sv-pane-header">
            <div class="ocr-sv-pane-tabs" role="tablist" aria-label="Text view mode">
              <button
                :id="editorTabId"
                ref="editorTabEl"
                type="button"
                role="tab"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                :class="{ 'ocr-btn-active': rightPaneMode === 'editor' }"
                :aria-selected="rightPaneMode === 'editor'"
                :aria-controls="editorPanelId"
                :tabindex="rightPaneMode === 'editor' ? 0 : -1"
                @click="rightPaneMode = 'editor'"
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
                :class="{ 'ocr-btn-active': rightPaneMode === 'sync' }"
                :aria-selected="rightPaneMode === 'sync'"
                :aria-controls="syncPanelId"
                :tabindex="rightPaneMode === 'sync' ? 0 : -1"
                @click="rightPaneMode = 'sync'"
                @keydown="onTabKeydown('sync', $event)"
              >
                Word sync ({{ currentWords.length }})
              </button>
            </div>
          </div>

          <div
            v-if="rightPaneMode === 'editor'"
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
              :value="localText"
              @input="onTextInput"
            />
            <pre v-else class="ocr-sv-readonly-pre">{{ localText }}</pre>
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

.ocr-sv-canvas-pane {
  border: 0;
  border-radius: 0;
  border-bottom: 1px solid var(--ocr-border-subtle);
  padding: 0.75rem;
  overflow: auto;
  max-height: 36rem;
}

@media (min-width: 768px) {
  .ocr-sv-canvas-pane {
    border-bottom: 0;
    border-right: 1px solid var(--ocr-border-subtle);
  }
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
  object-fit: contain;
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
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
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
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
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
</style>
