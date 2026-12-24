<script setup lang="ts">
import { computed, shallowRef, watch } from 'vue';
import type { ProvenanceEntry } from '../types';
import { clampBbox } from '../utils/geometry';
import { resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

const {
  previewUrl,
  provenance,
  activeField = null,
  altText = 'Document source preview',
  translations = null,
} = defineProps<{
  previewUrl: string | null;
  provenance: Record<string, ProvenanceEntry>;
  activeField?: string | null;
  altText?: string;
  translations?: PartialOcrTranslations | null;
}>();

const t = computed(() => resolveTranslations(translations));
const imageFailed = shallowRef<boolean>(false);

watch(
  () => previewUrl,
  () => {
    imageFailed.value = false;
  },
);

const activeEntry = computed<ProvenanceEntry | null>(() => {
  if (!activeField) {
    return null;
  }

  return provenance[activeField] ?? null;
});

const highlightStyle = computed<Record<string, string> | null>(() => {
  const bbox = activeEntry.value?.bbox;
  if (!bbox) {
    return null;
  }

  const clamped = clampBbox(bbox);
  return {
    left: `${clamped.x * 100}%`,
    top: `${clamped.y * 100}%`,
    width: `${Math.max(0.5, clamped.w * 100)}%`,
    height: `${Math.max(0.5, clamped.h * 100)}%`,
  };
});

const confidencePercent = computed<number | null>(() => {
  const raw = activeEntry.value?.confidence;
  if (raw === null || raw === undefined || !Number.isFinite(raw)) {
    return null;
  }

  return Math.round(raw * 100);
});

const confidenceClass = computed<string>(() => {
  const raw = activeEntry.value?.confidence;
  if (raw === null || raw === undefined) {
    return 'ocr-surface-subtle';
  }

  if (raw >= 0.85) {
    return 'ocr-confidence-high';
  }

  if (raw >= 0.6) {
    return 'ocr-confidence-medium';
  }

  return 'ocr-confidence-low';
});

const sourceLabel = computed<string>(() => {
  const source = activeEntry.value?.source;
  switch (source) {
    case 'template':
      return 'Template';
    case 'manual':
      return 'Manual';
    case 'ai':
      return 'AI';
    case 'ocr':
    default:
      return 'OCR';
  }
});

const liveAnnouncement = computed<string>(() => {
  if (!activeField) {
    return 'No provenance field selected.';
  }

  if (!activeEntry.value) {
    return `No provenance recorded for ${activeField}.`;
  }

  const pageText =
    typeof activeEntry.value.page === 'number' ? ` on page ${activeEntry.value.page}` : '';
  const confText =
    confidencePercent.value !== null ? `, confidence ${confidencePercent.value}%` : '';
  return `Highlighting ${activeField}${pageText}${confText}.`;
});
</script>

<template>
  <section class="ocr-root ocr-panel ocr-source-viewer" aria-label="Source provenance viewer">
    <header class="ocr-source-header">
      <div class="ocr-source-title-row">
        <span class="ocr-source-title">
          {{ activeField ? activeField : 'Source verification' }}
        </span>

        <span
          v-if="activeEntry && typeof activeEntry.page === 'number'"
          class="ocr-pill ocr-surface-subtle ocr-tabular"
        >
          Page {{ activeEntry.page }}
        </span>

        <span
          v-if="activeEntry && confidencePercent !== null"
          class="ocr-pill ocr-tabular"
          :class="confidenceClass"
        >
          {{ confidencePercent }}%
        </span>

        <span
          v-if="activeEntry"
          class="ocr-pill ocr-surface-subtle"
        >
          {{ sourceLabel }}
        </span>
      </div>

      <p v-if="activeEntry?.raw_text" class="ocr-source-raw ocr-mono">
        {{ activeEntry.raw_text }}
      </p>
      <p v-if="activeField && activeEntry && !activeEntry.bbox" class="ocr-source-note ocr-muted">
        Recorded without bounding box coordinates ({{ sourceLabel }}).
      </p>
      <p v-else-if="activeField && !activeEntry" class="ocr-source-note ocr-muted">
        No source region recorded for this field.
      </p>
    </header>

    <div class="ocr-sr-only" aria-live="polite">
      {{ liveAnnouncement }}
    </div>

    <div class="ocr-canvas-stage ocr-source-stage">
      <div v-if="previewUrl && !imageFailed" class="ocr-source-frame">
        <img
          :src="previewUrl"
          :alt="altText"
          class="ocr-source-image"
          @error="imageFailed = true"
        />

        <div
          v-if="highlightStyle"
          class="ocr-source-highlight"
          :style="highlightStyle"
          role="img"
          :aria-label="`Highlighted region for ${activeField ?? 'selected field'}`"
        >
          <span v-if="activeField" class="ocr-source-highlight-tag">
            {{ activeField }}
          </span>
        </div>
      </div>

      <div v-else class="ocr-source-empty ocr-muted">
        <p class="ocr-source-empty-title">
          {{ imageFailed ? t.errors.scan_failed : 'No document preview available' }}
        </p>
        <p v-if="activeEntry?.bbox" class="ocr-source-empty-coords ocr-mono ocr-tabular">
          x: {{ activeEntry.bbox.x.toFixed(3) }}, y: {{ activeEntry.bbox.y.toFixed(3) }},
          w: {{ activeEntry.bbox.w.toFixed(3) }}, h: {{ activeEntry.bbox.h.toFixed(3) }}
        </p>
      </div>
    </div>
  </section>
</template>

<style scoped>
.ocr-source-viewer {
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.ocr-source-header {
  padding: 0.75rem 0.875rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-source-title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.ocr-source-title {
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-source-raw {
  margin: 0.375rem 0 0;
  font-size: 0.75rem;
  color: var(--ocr-text-muted);
  word-break: break-word;
}

.ocr-source-note {
  margin: 0.25rem 0 0;
  font-size: 0.8125rem;
}

.ocr-source-stage {
  padding: 0.75rem;
  border: 0;
  border-radius: 0;
  min-height: 14rem;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: auto;
}

.ocr-source-frame {
  position: relative;
  display: inline-block;
  max-width: 100%;
  line-height: 0;
}

.ocr-source-image {
  display: block;
  max-width: 100%;
  height: auto;
  border-radius: var(--ocr-radius-sm);
  box-shadow: var(--ocr-shadow-sm);
}

.ocr-source-highlight {
  position: absolute;
  border: 2px solid var(--ocr-accent);
  background-color: rgba(29, 78, 216, 0.16);
  box-shadow: 0 0 0 3px var(--ocr-accent-soft);
  border-radius: 2px;
  pointer-events: none;
  transition: all var(--ocr-transition-normal) var(--ocr-ease-standard);
}

.ocr-source-highlight-tag {
  position: absolute;
  left: 0;
  bottom: calc(100% + 2px);
  padding: 0.0625rem 0.375rem;
  border-radius: 2px;
  background-color: var(--ocr-accent);
  color: var(--ocr-accent-contrast);
  font-size: 0.6875rem;
  font-weight: 600;
  line-height: 1rem;
  white-space: nowrap;
}

.ocr-source-empty {
  text-align: center;
  padding: 2rem 1rem;
}

.ocr-source-empty-title {
  margin: 0;
  font-size: 0.875rem;
  font-weight: 500;
}

.ocr-source-empty-coords {
  margin: 0.375rem 0 0;
  font-size: 0.75rem;
}
</style>
