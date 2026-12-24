<script setup lang="ts">
import { computed, nextTick, onMounted, shallowRef, useId, useTemplateRef, watch } from 'vue';
import { useOcrBatchInbox } from '../composables/useOcrBatchInbox';
import type {
  OcrBatchSummary,
  OcrExtractionItem,
} from '../types';
import { DEFAULT_OCR_PREFIX } from '../utils/http';
import { resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

const {
  batchId,
  targetKey = null,
  prefix = DEFAULT_OCR_PREFIX,
  heartbeatIntervalMs = 30_000,
  initialBatch = null,
  initialExtractions = undefined,
  autoLoad = true,
  translations = null,
} = defineProps<{
  batchId: string;
  targetKey?: string | null;
  prefix?: string;
  heartbeatIntervalMs?: number;
  initialBatch?: OcrBatchSummary | null;
  initialExtractions?: readonly OcrExtractionItem[];
  autoLoad?: boolean;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  'batch-completed': [batch: OcrBatchSummary];
  'extraction-selected': [extraction: OcrExtractionItem];
}>();

const noteFieldId = useId();
const noteTextId = useId();
const tabsIdPrefix = useId();
const detailPanelId = useId();
const t = computed(() => resolveTranslations(translations));

const inbox = useOcrBatchInbox(computed(() => batchId), {
  prefix,
  targetKey: computed(() => targetKey),
  heartbeatIntervalMs,
  initialBatch,
  initialExtractions,
  onBatchCompleted: (completed) => {
    emit('batch-completed', completed);
  },
});

const noteFieldInput = shallowRef<string>('general');
const noteTextInput = shallowRef<string>('');
const tablistRef = useTemplateRef<HTMLDivElement>('tablist');
const queueRef = useTemplateRef<HTMLElement>('queueEl');
const headingRef = useTemplateRef<HTMLHeadingElement>('headingEl');

const activeItem = computed(() => inbox.activeExtraction.value);

const activeTab = computed<OcrExtractionItem | null>(() => {
  const activeId = inbox.activeExtractionId.value;
  if (activeId === null) {
    return null;
  }
  return inbox.openTabs.value.find((tab) => tab.id === activeId) ?? null;
});

function tabDomId(tabId: string): string {
  return `${tabsIdPrefix}-tab-${tabId.replace(/[^a-zA-Z0-9_-]/g, '-')}`;
}

const rovingTabId = computed<string | null>(() => {
  const activeId = inbox.activeExtractionId.value;
  if (activeId !== null && inbox.openTabs.value.some((tab) => tab.id === activeId)) {
    return activeId;
  }
  return inbox.openTabs.value[0]?.id ?? null;
});

const activeTabDomId = computed<string | undefined>(() => {
  const tab = activeTab.value;
  return tab !== null ? tabDomId(tab.id) : undefined;
});

const canApproveActive = computed<boolean>(() => {
  const item = activeItem.value;
  if (item === null) {
    return false;
  }
  return (
    !inbox.isSaving.value &&
    inbox.lockConflict.value === null &&
    item.status !== 'committed' &&
    item.status !== 'rejected'
  );
});

const canDeleteActive = computed<boolean>(
  () => activeItem.value !== null && !inbox.isSaving.value && inbox.lockConflict.value === null,
);

const activeTabCloseLabel = computed<string>(() => {
  const tab = activeTab.value;
  if (tab === null) {
    return 'Close active tab';
  }
  return `Close active tab: ${tab.original_filename ?? tab.id}`;
});

const payloadEntries = computed<Array<{ key: string; value: string }>>(() => {
  const payload = activeItem.value?.mapped_payload;
  if (!payload) {
    return [];
  }
  return Object.entries(payload).map(([key, value]) => ({
    key,
    value: typeof value === 'string' ? value : JSON.stringify(value),
  }));
});

const validationErrorEntries = computed<Array<{ field: string; messages: string[] }>>(() => {
  const raw = activeItem.value?.validation_errors;
  if (!raw) {
    return [];
  }
  return Object.entries(raw)
    .filter(([, msgs]) => msgs.length > 0)
    .map(([field, messages]) => ({ field, messages }));
});

const softWarningEntries = computed<Array<{ field: string; messages: string[] }>>(() => {
  const raw = activeItem.value?.soft_warnings;
  if (!raw) {
    return [];
  }
  return Object.entries(raw)
    .filter(([, list]) => list.length > 0)
    .map(([field, list]) => ({ field, messages: list.map((w) => w.message) }));
});

watch(
  () => inbox.activeExtraction.value,
  (next) => {
    if (next !== null) {
      emit('extraction-selected', next);
    }
  },
);

watch(
  () => batchId,
  () => {
    if (autoLoad && batchId) {
      void inbox.loadBatch();
    }
  },
);

onMounted(() => {
  if (autoLoad && batchId && initialExtractions === undefined) {
    void inbox.loadBatch();
  }
});

function statusClass(status: OcrExtractionItem['status']): string {
  if (status === 'committed') return 'ocr-confidence-high';
  if (status === 'rejected') return 'ocr-severity-error';
  if (status === 'needs_review' || status === 'needs_clarification') return 'ocr-confidence-medium';
  return 'ocr-surface-subtle';
}

function isEditableTarget(target: EventTarget | null): boolean {
  if (!(target instanceof HTMLElement)) {
    return false;
  }
  const tag = target.tagName.toLowerCase();
  if (tag === 'input' || tag === 'textarea' || tag === 'select') {
    return true;
  }
  return target.isContentEditable;
}

function onInboxKeydown(event: KeyboardEvent): void {
  if (event.ctrlKey || event.metaKey || event.altKey || isEditableTarget(event.target)) {
    return;
  }

  const key = event.key.toLowerCase();
  if (key === 'j') {
    event.preventDefault();
    inbox.selectNext();
  } else if (key === 'k') {
    event.preventDefault();
    inbox.selectPrevious();
  } else if (key === 'a' && canApproveActive.value) {
    event.preventDefault();
    void inbox.approveAndNext();
  }
}

async function closeTabAndRestoreFocus(tabId: string): Promise<void> {
  inbox.closeTab(tabId);
  await nextTick();
  const nextActiveTab = tablistRef.value?.querySelector<HTMLButtonElement>(
    '[role="tab"][aria-selected="true"]',
  );
  if (nextActiveTab !== null && nextActiveTab !== undefined) {
    nextActiveTab.focus();
    return;
  }
  const firstQueueBtn = queueRef.value?.querySelector<HTMLButtonElement>('.ocr-inbox-queue-btn');
  if (firstQueueBtn !== null && firstQueueBtn !== undefined) {
    firstQueueBtn.focus();
    return;
  }
  headingRef.value?.focus();
}

async function onTabKeydown(event: KeyboardEvent, tabId: string): Promise<void> {
  if (event.ctrlKey || event.metaKey || event.altKey) {
    return;
  }

  if (event.key === 'Delete') {
    event.preventDefault();
    await closeTabAndRestoreFocus(tabId);
    return;
  }

  const tabs = inbox.openTabs.value;
  const currentIdx = tabs.findIndex((tab) => tab.id === tabId);
  if (tabs.length === 0 || currentIdx === -1) {
    return;
  }

  let targetIdx = -1;
  if (event.key === 'ArrowRight') {
    targetIdx = (currentIdx + 1) % tabs.length;
  } else if (event.key === 'ArrowLeft') {
    targetIdx = (currentIdx - 1 + tabs.length) % tabs.length;
  } else if (event.key === 'Home') {
    targetIdx = 0;
  } else if (event.key === 'End') {
    targetIdx = tabs.length - 1;
  }

  if (targetIdx === -1) {
    return;
  }

  const targetTab = tabs[targetIdx];
  if (targetTab === undefined) {
    return;
  }

  event.preventDefault();
  inbox.selectExtraction(targetTab.id);
  await nextTick();
  const nextBtn = document.getElementById(tabDomId(targetTab.id));
  if (nextBtn instanceof HTMLElement) {
    nextBtn.focus();
  }
}

async function handleReloadLatest(): Promise<void> {
  await inbox.reloadLatest();
}

async function handleApproveAndNext(): Promise<void> {
  if (!canApproveActive.value) {
    return;
  }
  await inbox.approveAndNext();
}

async function handleDeleteAndNext(): Promise<void> {
  if (!canDeleteActive.value) {
    return;
  }
  await inbox.deleteAndNext();
}

async function handleSubmitNote(): Promise<void> {
  const note = noteTextInput.value.trim();
  if (note.length === 0) {
    return;
  }
  const created = await inbox.addReviewerNote(noteFieldInput.value, note);
  if (created !== null) {
    noteTextInput.value = '';
  }
}
</script>

<template>
  <section
    class="ocr-root ocr-panel ocr-inbox"
    aria-label="Batch review inbox"
    tabindex="-1"
    @keydown="onInboxKeydown"
  >
    <header class="ocr-inbox-header">
      <div class="ocr-inbox-heading">
        <h3 ref="headingEl" tabindex="-1" class="ocr-inbox-title ocr-focus-ring">{{ t.batch.title }}</h3>
        <span class="ocr-pill ocr-surface-subtle ocr-mono">{{ batchId }}</span>
        <span v-if="inbox.batch.value" class="ocr-pill ocr-confidence-high">
          {{ inbox.batch.value.status }}
        </span>
        <span class="ocr-pill ocr-surface-subtle ocr-tabular">
          {{ inbox.pendingCount.value }} pending
        </span>
        <span class="ocr-pill ocr-confidence-high ocr-tabular">
          {{ inbox.approvedCount.value }} committed
        </span>
        <span v-if="inbox.rejectedCount.value > 0" class="ocr-pill ocr-severity-error ocr-tabular">
          {{ inbox.rejectedCount.value }} rejected
        </span>
      </div>

      <p class="ocr-inbox-hint ocr-muted">{{ t.batch.shortcuts_hint }}</p>
    </header>

    <p class="ocr-sr-only" aria-live="polite">
      {{ inbox.announcement.value }}
    </p>

    <!-- Open review tabs -->
    <div v-if="inbox.openTabs.value.length > 0" class="ocr-inbox-tabs-bar">
      <div
        ref="tablist"
        class="ocr-inbox-tabs"
        role="tablist"
        :aria-label="t.batch.open_tabs_label"
      >
        <button
          v-for="tab in inbox.openTabs.value"
          :id="tabDomId(tab.id)"
          :key="`tab-${tab.id}`"
          type="button"
          role="tab"
          class="ocr-inbox-tab-btn ocr-focus-ring"
          :class="{ 'ocr-inbox-tab-active': tab.id === inbox.activeExtractionId.value }"
          :aria-selected="tab.id === inbox.activeExtractionId.value"
          :aria-controls="tab.id === inbox.activeExtractionId.value && activeItem ? detailPanelId : undefined"
          :tabindex="tab.id === rovingTabId ? 0 : -1"
          @click="inbox.selectExtraction(tab.id)"
          @keydown="onTabKeydown($event, tab.id)"
        >
          {{ tab.original_filename ?? tab.id }}
        </button>
      </div>
      <button
        v-if="activeTab"
        type="button"
        class="ocr-inbox-tab-close ocr-focus-ring"
        :aria-label="activeTabCloseLabel"
        :title="activeTabCloseLabel"
        @click="closeTabAndRestoreFocus(activeTab.id)"
      >
        <span aria-hidden="true">×</span>
      </button>
    </div>

    <!-- Batch completed banner -->
    <div v-if="inbox.isBatchCompleted.value" class="ocr-banner ocr-confidence-high ocr-inbox-alert" role="status">
      {{ t.batch.completed_banner }}
    </div>

    <!-- Optimistic lock 409 conflict banner -->
    <div
      v-if="inbox.lockConflict.value"
      class="ocr-banner ocr-severity-error ocr-inbox-alert ocr-inbox-conflict"
      role="alert"
    >
      <div class="ocr-inbox-conflict-text">
        <strong>{{ t.batch.conflict_title }}</strong>
        <p class="ocr-inbox-conflict-msg">
          {{ inbox.lockConflict.value.message }}
        </p>
        <p v-if="inbox.lockConflict.value.locked_by" class="ocr-inbox-conflict-meta ocr-tabular">
          Locked by: {{ inbox.lockConflict.value.locked_by }}
        </p>
        <p v-if="inbox.lockConflict.value.current_version_lock !== null" class="ocr-inbox-conflict-meta ocr-tabular">
          Latest version: v{{ inbox.lockConflict.value.current_version_lock }}
        </p>
      </div>
      <div class="ocr-inbox-conflict-actions">
        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :disabled="inbox.isSaving.value"
          @click="handleReloadLatest"
        >
          {{ t.actions.reload_latest }}
        </button>
      </div>
    </div>

    <!-- General error banner -->
    <div v-if="inbox.error.value" class="ocr-banner ocr-severity-error ocr-inbox-alert" role="alert">
      <span>{{ inbox.error.value }}</span>
      <button
        type="button"
        class="ocr-btn ocr-btn-sm ocr-focus-ring"
        @click="inbox.loadBatch()"
      >
        {{ t.actions.retry }}
      </button>
    </div>

    <!-- Loading skeleton -->
    <div v-if="inbox.isLoading.value" class="ocr-inbox-loading" role="status">
      <div class="ocr-skeleton ocr-inbox-skel" />
      <div class="ocr-skeleton ocr-inbox-skel" />
      <div class="ocr-skeleton ocr-inbox-skel" />
      <span class="ocr-sr-only">{{ t.batch.loading }}</span>
    </div>

    <!-- Empty state -->
    <div v-else-if="inbox.extractions.value.length === 0" class="ocr-inbox-empty ocr-muted">
      {{ t.batch.empty }}
    </div>

    <!-- Split queue + active extraction pane -->
    <div v-else class="ocr-inbox-grid">
      <aside ref="queueEl" class="ocr-inbox-queue" aria-label="Extraction queue">
        <ul class="ocr-inbox-queue-list">
          <li
            v-for="item in inbox.extractions.value"
            :key="item.id"
            class="ocr-inbox-queue-row"
          >
            <button
              type="button"
              class="ocr-inbox-queue-btn ocr-focus-ring"
              :class="{ 'ocr-inbox-queue-btn-active': item.id === inbox.activeExtractionId.value }"
              :aria-current="item.id === inbox.activeExtractionId.value ? 'true' : undefined"
              @click="inbox.selectExtraction(item.id)"
            >
              <span class="ocr-inbox-queue-name">
                {{ item.original_filename ?? item.id }}
              </span>
              <span class="ocr-inbox-queue-meta">
                <span class="ocr-pill" :class="statusClass(item.status)">
                  {{ item.status }}
                </span>
                <span class="ocr-pill ocr-surface-subtle ocr-tabular">
                  v{{ item.version_lock }}
                </span>
                <span v-if="item.locked_by_name" class="ocr-pill ocr-confidence-medium">
                  {{ item.locked_by_name }}
                </span>
              </span>
            </button>
          </li>
        </ul>
      </aside>

      <div
        v-if="activeItem"
        :id="detailPanelId"
        class="ocr-inbox-detail"
        :role="activeTabDomId !== undefined ? 'tabpanel' : undefined"
        :aria-labelledby="activeTabDomId"
      >
        <div class="ocr-inbox-detail-head">
          <div>
            <h4 class="ocr-inbox-detail-title">
              {{ activeItem.original_filename ?? activeItem.id }}
            </h4>
            <div class="ocr-inbox-detail-badges">
              <span class="ocr-pill" :class="statusClass(activeItem.status)">
                {{ activeItem.status }}
              </span>
              <span class="ocr-pill ocr-surface-subtle ocr-tabular">
                v{{ activeItem.version_lock }}
              </span>
              <span v-if="inbox.isHeartbeatActive.value" class="ocr-pill ocr-confidence-high">
                {{ t.batch.lock_active }}
              </span>
              <span
                v-if="typeof activeItem.average_confidence === 'number'"
                class="ocr-pill ocr-surface-subtle ocr-tabular"
              >
                {{ Math.round(activeItem.average_confidence * 100) }}%
              </span>
            </div>
          </div>

          <div class="ocr-inbox-detail-actions">
            <button
              type="button"
              class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
              :disabled="!canApproveActive"
              @click="handleApproveAndNext"
            >
              {{ t.batch.approve_and_next }}
            </button>
            <button
              type="button"
              class="ocr-btn ocr-btn-danger ocr-btn-sm ocr-focus-ring"
              :disabled="!canDeleteActive"
              @click="handleDeleteAndNext"
            >
              {{ t.batch.delete_and_next }}
            </button>
          </div>
        </div>

        <!-- Validation errors -->
        <div v-if="validationErrorEntries.length > 0" class="ocr-banner ocr-severity-error" role="alert">
          <ul class="ocr-inbox-msg-list">
            <li v-for="entry in validationErrorEntries" :key="`ve-${entry.field}`">
              <strong>{{ entry.field }}:</strong> {{ entry.messages.join(' ') }}
            </li>
          </ul>
        </div>

        <!-- Soft warnings -->
        <div v-if="softWarningEntries.length > 0" class="ocr-banner ocr-severity-warning" role="status">
          <ul class="ocr-inbox-msg-list">
            <li v-for="entry in softWarningEntries" :key="`sw-${entry.field}`">
              <strong>{{ entry.field }}:</strong> {{ entry.messages.join(' ') }}
            </li>
          </ul>
        </div>

        <!-- Mapped payload preview -->
        <div class="ocr-panel-muted ocr-inbox-section">
          <h5 class="ocr-inbox-section-title">Extracted fields</h5>
          <p v-if="payloadEntries.length === 0" class="ocr-muted ocr-inbox-empty-inline">
            No mapped fields available.
          </p>
          <dl v-else class="ocr-inbox-payload-grid">
            <div v-for="entry in payloadEntries" :key="entry.key">
              <dt class="ocr-subtle">{{ entry.key }}</dt>
              <dd class="ocr-mono">{{ entry.value }}</dd>
            </div>
          </dl>
        </div>

        <!-- Reviewer notes -->
        <div class="ocr-panel-muted ocr-inbox-section">
          <h5 class="ocr-inbox-section-title">{{ t.batch.notes_title }}</h5>

          <p v-if="!activeItem.reviewer_notes || activeItem.reviewer_notes.length === 0" class="ocr-muted ocr-inbox-empty-inline">
            {{ t.batch.no_notes }}
          </p>
          <ul v-else class="ocr-inbox-notes-list">
            <li
              v-for="(note, idx) in activeItem.reviewer_notes"
              :key="note.id ?? `note-${idx}`"
              class="ocr-inbox-note-item"
            >
              <span class="ocr-pill ocr-surface-subtle ocr-mono">{{ note.field ?? note.type ?? 'general' }}</span>
              <span class="ocr-inbox-note-body">{{ note.note }}</span>
              <span v-if="note.author_name" class="ocr-subtle ocr-inbox-note-author">
                {{ note.author_name }}
              </span>
            </li>
          </ul>

          <form class="ocr-inbox-note-form" @submit.prevent="handleSubmitNote">
            <div class="ocr-inbox-note-inputs">
              <div>
                <label :for="noteFieldId" class="ocr-label">{{ t.batch.note_field_label }}</label>
                <input
                  :id="noteFieldId"
                  v-model="noteFieldInput"
                  type="text"
                  class="ocr-input ocr-mono ocr-focus-ring"
                  placeholder="general"
                />
              </div>
              <div class="ocr-inbox-note-text-col">
                <label :for="noteTextId" class="ocr-label">{{ t.batch.note_text_label }}</label>
                <textarea
                  :id="noteTextId"
                  v-model="noteTextInput"
                  rows="2"
                  class="ocr-textarea ocr-focus-ring"
                  placeholder="Add a note for this field…"
                />
              </div>
            </div>
            <div class="ocr-inbox-note-submit">
              <button
                type="submit"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                :disabled="inbox.isSaving.value || noteTextInput.trim().length === 0"
              >
                {{ t.batch.add_note }}
              </button>
            </div>
          </form>
        </div>
      </div>

      <div v-else class="ocr-inbox-detail ocr-inbox-detail-empty ocr-muted">
        <p class="ocr-inbox-empty-inline">
          Select an extraction from the queue to review its fields and notes.
        </p>
      </div>
    </div>
  </section>
</template>

<style scoped>
.ocr-inbox {
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.ocr-inbox-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.75rem 1rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-inbox-heading {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-inbox-title {
  margin: 0;
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-inbox-hint {
  margin: 0;
  font-size: 0.75rem;
}

.ocr-inbox-tabs-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.375rem 0.75rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface);
}

.ocr-inbox-tabs {
  display: flex;
  flex-wrap: wrap;
  flex: 1 1 auto;
  min-width: 0;
  gap: 0.25rem;
}

.ocr-inbox-tab-btn {
  min-width: 1.5rem;
  min-height: 1.5rem;
  padding: 0.1875rem 0.5rem;
  border: 1px solid var(--ocr-control-border);
  border-radius: var(--ocr-radius-sm);
  background-color: var(--ocr-surface-muted);
  color: var(--ocr-text);
  font-size: 0.75rem;
  font-weight: 500;
  cursor: pointer;
}

.ocr-inbox-tab-active {
  border-color: var(--ocr-accent);
  background-color: var(--ocr-accent-soft);
}

.ocr-inbox-tab-close {
  flex: 0 0 auto;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 1.75rem;
  min-height: 1.75rem;
  padding: 0;
  border: 1px solid var(--ocr-control-border);
  border-radius: var(--ocr-radius-sm);
  background-color: var(--ocr-surface-muted);
  color: var(--ocr-text-muted);
  cursor: pointer;
}

.ocr-inbox-tab-close:hover {
  background-color: var(--ocr-surface-subtle);
  border-color: var(--ocr-border-strong);
  color: var(--ocr-text);
}

.ocr-inbox-alert {
  margin: 0.625rem 0.75rem 0;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-inbox-conflict-text {
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
}

.ocr-inbox-conflict-msg,
.ocr-inbox-conflict-meta {
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-inbox-conflict-actions {
  display: flex;
  gap: 0.375rem;
}

.ocr-inbox-loading,
.ocr-inbox-empty {
  padding: 1.25rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  font-size: 0.875rem;
}

.ocr-inbox-skel {
  height: 2.5rem;
  width: 100%;
}

.ocr-inbox-grid {
  display: grid;
  grid-template-columns: 1fr;
}

@media (min-width: 768px) {
  .ocr-inbox-grid {
    grid-template-columns: minmax(14rem, 0.38fr) minmax(0, 0.62fr);
  }
}

.ocr-inbox-queue {
  border-bottom: 1px solid var(--ocr-border-subtle);
  max-height: 36rem;
  overflow-y: auto;
}

@media (min-width: 768px) {
  .ocr-inbox-queue {
    border-bottom: 0;
    border-right: 1px solid var(--ocr-border-subtle);
  }
}

.ocr-inbox-queue-list {
  list-style: none;
  margin: 0;
  padding: 0.5rem;
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.ocr-inbox-queue-btn {
  width: 100%;
  min-height: 2.5rem;
  padding: 0.5rem 0.625rem;
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.375rem;
  text-align: left;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid var(--ocr-control-border);
  background-color: var(--ocr-surface);
  color: var(--ocr-text);
  cursor: pointer;
}

.ocr-inbox-queue-btn-active {
  border: 2px solid var(--ocr-accent);
  background-color: var(--ocr-accent-soft);
}

.ocr-inbox-queue-name {
  font-size: 0.8125rem;
  font-weight: 600;
  word-break: break-word;
}

.ocr-inbox-queue-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem;
}

.ocr-inbox-detail {
  padding: 0.875rem 1rem;
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.ocr-inbox-detail-empty {
  justify-content: center;
  align-items: center;
  text-align: center;
  min-height: 10rem;
}

.ocr-inbox-detail-head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
}

.ocr-inbox-detail-title {
  margin: 0;
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-inbox-detail-badges {
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
  margin-top: 0.375rem;
}

.ocr-inbox-detail-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
}

.ocr-inbox-msg-list {
  margin: 0;
  padding-left: 1.125rem;
  font-size: 0.8125rem;
}

.ocr-inbox-section {
  padding: 0.75rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-inbox-section-title {
  margin: 0;
  font-size: 0.8125rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-inbox-empty-inline {
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-inbox-payload-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr));
  gap: 0.5rem;
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-inbox-payload-grid dd {
  margin: 0.125rem 0 0;
  font-weight: 600;
  word-break: break-word;
}

.ocr-inbox-notes-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.ocr-inbox-note-item {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.375rem;
  font-size: 0.8125rem;
}

.ocr-inbox-note-body {
  color: var(--ocr-text);
}

.ocr-inbox-note-author {
  font-size: 0.75rem;
}

.ocr-inbox-note-form {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding-top: 0.5rem;
  border-top: 1px solid var(--ocr-border-subtle);
}

.ocr-inbox-note-inputs {
  display: grid;
  grid-template-columns: 1fr;
  gap: 0.5rem;
}

@media (min-width: 640px) {
  .ocr-inbox-note-inputs {
    grid-template-columns: minmax(8rem, 0.35fr) minmax(0, 0.65fr);
  }
}

.ocr-inbox-note-submit {
  display: flex;
  justify-content: flex-end;
}
</style>
