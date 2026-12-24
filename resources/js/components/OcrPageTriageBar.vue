<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, shallowRef } from 'vue';
import type { TriagePageItem } from '../types';
import { resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

const {
  pages,
  activePage,
  translations = null,
} = defineProps<{
  pages: readonly TriagePageItem[];
  activePage: number;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  select: [page: number];
  reorder: [order: number[]];
  split: [afterPage: number];
  'collate-duplex': [];
  'toggle-blank': [page: number];
}>();

const t = computed(() => resolveTranslations(translations));
const announcement = shallowRef<string>('');
const moveLeftRefs = new Map<number, HTMLButtonElement>();
const moveRightRefs = new Map<number, HTMLButtonElement>();
const thumbRefs = new Map<number, HTMLButtonElement>();
let collateCount = 0;
let splitCount = 0;

function setButtonRef(
  map: Map<number, HTMLButtonElement>,
  pageNumber: number,
  el: unknown,
): void {
  if (el instanceof HTMLButtonElement) {
    map.set(pageNumber, el);
  } else {
    map.delete(pageNumber);
  }
}

onBeforeUnmount(() => {
  moveLeftRefs.clear();
  moveRightRefs.clear();
  thumbRefs.clear();
});

const blankCandidateCount = computed(
  () => pages.filter((p) => p.is_blank_candidate === true).length,
);

const skippedCount = computed(
  () => pages.filter((p) => p.skipped === true).length,
);

function formatConfidence(value: number | null | undefined): string | null {
  if (typeof value !== 'number' || !Number.isFinite(value)) {
    return null;
  }
  return `${Math.round(value * 100)}%`;
}

function handleSelect(pageNumber: number): void {
  const pos = pages.findIndex((p) => p.page_number === pageNumber) + 1;
  emit('select', pageNumber);
  announcement.value = `Selected page ${pageNumber} (position ${pos} of ${pages.length}).`;
}

function handleMove(index: number, delta: -1 | 1): void {
  const targetIdx = index + delta;
  if (targetIdx < 0 || targetIdx >= pages.length) {
    return;
  }

  const order = pages.map((p) => p.page_number);
  const current = order[index];
  const neighbor = order[targetIdx];
  if (current === undefined || neighbor === undefined) {
    return;
  }

  order[index] = neighbor;
  order[targetIdx] = current;
  const orderSummary = order.join(', ');
  const movedToBoundary =
    (delta === -1 && targetIdx === 0) ||
    (delta === 1 && targetIdx === pages.length - 1);

  emit('reorder', order);
  announcement.value = `Moved page ${current} to position ${targetIdx + 1} of ${order.length} (order: ${orderSummary}).`;

  if (movedToBoundary) {
    void nextTick(() => {
      const clickedBtn = (delta === -1 ? moveLeftRefs : moveRightRefs).get(current);
      if (clickedBtn !== undefined && !clickedBtn.disabled) {
        return;
      }
      const oppositeBtn = (delta === -1 ? moveRightRefs : moveLeftRefs).get(current);
      if (oppositeBtn !== undefined && !oppositeBtn.disabled) {
        oppositeBtn.focus();
        return;
      }
      thumbRefs.get(current)?.focus();
    });
  }
}

function handleSplit(afterPage: number): void {
  splitCount += 1;
  emit('split', afterPage);
  announcement.value = `Requested document split (${splitCount}) after page ${afterPage} of ${pages.length}.`;
}

function handleCollateDuplex(): void {
  collateCount += 1;
  const orderSummary = pages.map((p) => p.page_number).join(', ');
  emit('collate-duplex');
  announcement.value = `Requested duplex collation (${collateCount}) for ${pages.length} pages (order: ${orderSummary}).`;
}

function handleToggleBlank(page: TriagePageItem): void {
  const nextSkipped = !page.skipped;
  const nextSkippedCount = Math.max(0, skippedCount.value + (nextSkipped ? 1 : -1));
  emit('toggle-blank', page.page_number);
  announcement.value = nextSkipped
    ? `Skipped page ${page.page_number} (${nextSkippedCount} of ${pages.length} skipped).`
    : `Included page ${page.page_number} (${nextSkippedCount} of ${pages.length} skipped).`;
}
</script>

<template>
  <section class="ocr-root ocr-panel ocr-triage" aria-label="Page triage bar">
    <header class="ocr-triage-header">
      <div class="ocr-triage-heading">
        <h3 class="ocr-triage-title">{{ t.triage.title }}</h3>
        <span class="ocr-pill ocr-surface-subtle ocr-tabular">
          {{ pages.length }} {{ pages.length === 1 ? 'page' : 'pages' }}
        </span>
        <span v-if="blankCandidateCount > 0" class="ocr-pill ocr-severity-warning ocr-tabular">
          {{ blankCandidateCount }} {{ t.triage.blank_badge.toLowerCase() }}
        </span>
        <span v-if="skippedCount > 0" class="ocr-pill ocr-surface-subtle ocr-tabular">
          {{ skippedCount }} {{ t.triage.skipped.toLowerCase() }}
        </span>
      </div>

      <button
        type="button"
        class="ocr-btn ocr-btn-sm ocr-triage-target ocr-focus-ring"
        :disabled="pages.length < 2"
        @click="handleCollateDuplex"
      >
        {{ t.triage.collate_duplex }}
      </button>
    </header>

    <p class="ocr-sr-only" aria-live="polite">
      {{ announcement }}
    </p>

    <div v-if="pages.length === 0" class="ocr-triage-empty ocr-muted">
      {{ t.triage.empty }}
    </div>

    <ol v-else class="ocr-triage-strip" aria-label="Ordered pages">
      <li
        v-for="(page, idx) in pages"
        :key="`triage-page-${page.page_number}`"
        class="ocr-triage-card"
        :class="{
          'ocr-triage-card-active': page.page_number === activePage,
          'ocr-triage-card-skipped': page.skipped === true,
          'ocr-triage-card-blank': page.is_blank_candidate === true,
        }"
      >
        <button
          :ref="(el) => setButtonRef(thumbRefs, page.page_number, el)"
          type="button"
          class="ocr-triage-thumb-btn ocr-focus-ring"
          :aria-current="page.page_number === activePage ? 'page' : undefined"
          :aria-label="`Page ${page.page_number}${page.skipped ? `, ${t.triage.skipped}` : ''}${page.is_blank_candidate ? `, ${t.triage.blank_badge}` : ''}`"
          @click="handleSelect(page.page_number)"
        >
          <div class="ocr-triage-thumb">
            <img
              v-if="page.preview_url"
              :src="page.preview_url"
              :alt="page.label ?? `Page ${page.page_number} thumbnail`"
              class="ocr-triage-thumb-img"
            />
            <span v-else class="ocr-triage-thumb-placeholder ocr-tabular">
              {{ page.page_number }}
            </span>
          </div>
          <span class="ocr-triage-page-label ocr-tabular">
            {{ page.label ?? `Page ${page.page_number}` }}
          </span>
        </button>

        <div class="ocr-triage-meta">
          <span
            v-if="formatConfidence(page.average_confidence) !== null"
            class="ocr-pill ocr-surface-subtle ocr-tabular"
          >
            {{ formatConfidence(page.average_confidence) }}
          </span>
          <span v-if="page.is_blank_candidate" class="ocr-pill ocr-confidence-medium">
            {{ t.triage.blank_badge }}
          </span>
          <span v-if="page.skipped" class="ocr-pill ocr-severity-warning">
            {{ t.triage.skipped }}
          </span>
        </div>

        <div class="ocr-triage-controls">
          <button
            :ref="(el) => setButtonRef(moveLeftRefs, page.page_number, el)"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-triage-target ocr-focus-ring"
            :disabled="idx === 0"
            :aria-label="`${t.triage.move_left}: page ${page.page_number}`"
            @click="handleMove(idx, -1)"
          >
            <span aria-hidden="true">←</span>
            <span class="ocr-sr-only">{{ t.triage.move_left }}</span>
          </button>

          <button
            :ref="(el) => setButtonRef(moveRightRefs, page.page_number, el)"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-triage-target ocr-focus-ring"
            :disabled="idx === pages.length - 1"
            :aria-label="`${t.triage.move_right}: page ${page.page_number}`"
            @click="handleMove(idx, 1)"
          >
            <span aria-hidden="true">→</span>
            <span class="ocr-sr-only">{{ t.triage.move_right }}</span>
          </button>

          <button
            v-if="page.is_blank_candidate || page.skipped"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-triage-target ocr-focus-ring"
            :class="{ 'ocr-btn-active': page.skipped === true }"
            :aria-pressed="page.skipped === true"
            :aria-label="`${page.skipped ? t.triage.include_page : t.triage.skip_page} page ${page.page_number}`"
            @click="handleToggleBlank(page)"
          >
            {{ page.skipped ? t.triage.include_page : t.triage.skip_page }}
          </button>

          <button
            v-if="idx < pages.length - 1"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-triage-target ocr-focus-ring"
            :aria-label="`${t.triage.split_after} page ${page.page_number}`"
            @click="handleSplit(page.page_number)"
          >
            {{ t.triage.split_after }}
          </button>
        </div>
      </li>
    </ol>
  </section>
</template>

<style scoped>
.ocr-triage {
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.ocr-triage-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.625rem 0.75rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-triage-heading {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-triage-title {
  margin: 0;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-triage-empty {
  padding: 1rem;
  font-size: 0.8125rem;
  text-align: center;
}

.ocr-triage-strip {
  list-style: none;
  margin: 0;
  padding: 0.75rem;
  display: flex;
  gap: 0.625rem;
  overflow-x: auto;
  overscroll-behavior-x: contain;
}

.ocr-triage-card {
  flex: 0 0 11rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.5rem;
  border-radius: var(--ocr-radius-md);
  border: 1px solid var(--ocr-control-border);
  background-color: var(--ocr-surface);
}

.ocr-triage-card-active {
  border: 2px solid var(--ocr-accent);
  background-color: var(--ocr-accent-soft);
}

.ocr-triage-card-blank {
  border-style: dashed;
  border-color: var(--ocr-warning-border);
}

.ocr-triage-card-skipped {
  border-style: dashed;
  background-image: repeating-linear-gradient(
    -45deg,
    transparent,
    transparent 6px,
    rgba(100, 116, 139, 0.12) 6px,
    rgba(100, 116, 139, 0.12) 12px
  );
}

.ocr-triage-thumb-btn {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.375rem;
  width: 100%;
  min-height: 2rem;
  padding: 0.25rem;
  border: 1px solid var(--ocr-control-border);
  border-radius: var(--ocr-radius-sm);
  background-color: var(--ocr-surface-muted);
  color: var(--ocr-text);
  cursor: pointer;
}

.ocr-triage-thumb {
  width: 100%;
  aspect-ratio: 3 / 4;
  max-height: 7.5rem;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  border-radius: 2px;
  background-color: var(--ocr-surface);
}

.ocr-triage-thumb-img {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.ocr-triage-thumb-placeholder {
  font-size: 1.5rem;
  font-weight: 700;
  color: var(--ocr-text-muted);
}

.ocr-triage-page-label {
  font-size: 0.75rem;
  font-weight: 600;
}

.ocr-triage-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem;
}

.ocr-triage-controls {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem;
  margin-top: auto;
}

.ocr-triage-target {
  min-width: 1.5rem;
  min-height: 1.5rem;
}
</style>
