<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, shallowRef, useId, useTemplateRef, watch } from 'vue';
import type { OcrCommandItem } from '../types';
import { formatTranslation, resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

const {
  open,
  commands,
  placeholder = undefined,
  translations = null,
} = defineProps<{
  open: boolean;
  commands: readonly OcrCommandItem[];
  placeholder?: string;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  close: [];
  execute: [commandId: string];
  'update:open': [open: boolean];
}>();

const dialogRef = useTemplateRef<HTMLElement>('dialogEl');
const inputRef = useTemplateRef<HTMLInputElement>('inputEl');
const bodyRef = useTemplateRef<HTMLElement>('bodyEl');
const optionRefs = new Map<number, HTMLElement>();

const titleId = useId();
const listboxId = useId();
const inputId = useId();

const t = computed(() => resolveTranslations(translations));
const query = shallowRef<string>('');
const activeIndex = shallowRef<number>(-1);

let previouslyFocused: HTMLElement | null = null;
let previousBodyOverflow: string | null = null;
let modalListenersAttached = false;

const filteredCommands = computed<OcrCommandItem[]>(() => {
  const needle = query.value.trim().toLowerCase();
  if (needle.length === 0) {
    return [...commands];
  }
  return commands.filter((cmd) => {
    if (cmd.label.toLowerCase().includes(needle)) return true;
    if (cmd.description?.toLowerCase().includes(needle)) return true;
    if (cmd.category?.toLowerCase().includes(needle)) return true;
    if (cmd.keywords?.some((kw) => kw.toLowerCase().includes(needle))) return true;
    return false;
  });
});

const liveMatchText = computed<string>(() => {
  if (!open) {
    return '';
  }
  const count = filteredCommands.value.length;
  if (count === 0) {
    return t.value.palette.empty;
  }
  return formatTranslation(
    count === 1 ? t.value.palette.matches_one : t.value.palette.matches_many,
    { count },
  );
});

const activeOptionId = computed<string | undefined>(() => {
  if (activeIndex.value < 0) {
    return undefined;
  }
  const item = filteredCommands.value[activeIndex.value];
  if (item === undefined || item.disabled) {
    return undefined;
  }
  return `${listboxId}-opt-${activeIndex.value}`;
});

function setOptionRef(index: number, el: unknown): void {
  if (el instanceof HTMLElement) {
    optionRefs.set(index, el);
  } else {
    optionRefs.delete(index);
  }
}

function closePalette(): void {
  emit('close');
  emit('update:open', false);
}

function executeCommand(command: OcrCommandItem): void {
  if (command.disabled) {
    return;
  }
  emit('execute', command.id);
  closePalette();
}

function findNextEnabledIndex(start: number, step: 1 | -1): number {
  const list = filteredCommands.value;
  if (list.length === 0) {
    return -1;
  }
  for (let offset = 0; offset < list.length; offset += 1) {
    const idx = (start + offset * step + list.length) % list.length;
    if (!list[idx]?.disabled) {
      return idx;
    }
  }
  return -1;
}

function scrollOptionIntoView(index: number): void {
  optionRefs.get(index)?.scrollIntoView({ block: 'nearest' });
}

function getFocusableElements(): HTMLElement[] {
  const container = dialogRef.value;
  if (container === null) {
    return [];
  }

  const selector = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
  ].join(', ');

  return Array.from(container.querySelectorAll<HTMLElement>(selector)).filter(
    (el) => !el.hasAttribute('hidden') && el.getAttribute('aria-hidden') !== 'true',
  );
}

function onModalKeydown(event: KeyboardEvent): void {
  if (!open) {
    return;
  }

  if (event.key === 'Escape') {
    event.preventDefault();
    event.stopPropagation();
    closePalette();
    return;
  }

  if (event.key === 'Tab') {
    const focusables = getFocusableElements();
    if (focusables.length === 0) {
      event.preventDefault();
      dialogRef.value?.focus();
      return;
    }

    // Keep .ocr-cmd-body at tabindex="0" for scrollable-region-focusable while cycling
    // Tab/Shift+Tab symmetrically between the dialog's primary controls (Close <-> combobox).
    const primaryFocusables =
      bodyRef.value !== null
        ? focusables.filter((el) => el !== bodyRef.value)
        : focusables;
    const ring = primaryFocusables.length > 0 ? primaryFocusables : focusables;
    const first = ring[0];
    const last = ring[ring.length - 1];
    const active = document.activeElement as HTMLElement | null;

    if (event.shiftKey) {
      if (
        active === first ||
        active === dialogRef.value ||
        active === bodyRef.value ||
        active === null ||
        !dialogRef.value?.contains(active)
      ) {
        event.preventDefault();
        last?.focus();
      }
      return;
    }

    if (
      active === last ||
      active === dialogRef.value ||
      active === bodyRef.value ||
      active === null ||
      !dialogRef.value?.contains(active)
    ) {
      event.preventDefault();
      first?.focus();
    }
  }
}

function onGlobalShortcut(event: KeyboardEvent): void {
  if (
    !event.defaultPrevented &&
    (event.metaKey || event.ctrlKey) &&
    !event.altKey &&
    !event.shiftKey &&
    event.key.toLowerCase() === 'k'
  ) {
    event.preventDefault();
    if (open) {
      closePalette();
    } else {
      emit('update:open', true);
    }
  }
}

function onInputKeydown(event: KeyboardEvent): void {
  const list = filteredCommands.value;
  if (list.length === 0) {
    return;
  }

  if (event.key === 'ArrowDown') {
    event.preventDefault();
    const startIdx = activeIndex.value < 0 ? 0 : activeIndex.value + 1;
    const nextIdx = findNextEnabledIndex(startIdx, 1);
    if (nextIdx !== -1) {
      activeIndex.value = nextIdx;
      scrollOptionIntoView(nextIdx);
    }
    return;
  }

  if (event.key === 'ArrowUp') {
    event.preventDefault();
    const startIdx = activeIndex.value < 0 ? list.length - 1 : activeIndex.value - 1;
    const prevIdx = findNextEnabledIndex(startIdx, -1);
    if (prevIdx !== -1) {
      activeIndex.value = prevIdx;
      scrollOptionIntoView(prevIdx);
    }
    return;
  }

  if (event.key === 'Home') {
    event.preventDefault();
    const firstIdx = findNextEnabledIndex(0, 1);
    if (firstIdx !== -1) {
      activeIndex.value = firstIdx;
      scrollOptionIntoView(firstIdx);
    }
    return;
  }

  if (event.key === 'End') {
    event.preventDefault();
    const lastIdx = findNextEnabledIndex(list.length - 1, -1);
    if (lastIdx !== -1) {
      activeIndex.value = lastIdx;
      scrollOptionIntoView(lastIdx);
    }
    return;
  }

  if (event.key === 'Enter') {
    if (activeIndex.value < 0) {
      return;
    }
    const selected = list[activeIndex.value];
    if (selected !== undefined && !selected.disabled) {
      event.preventDefault();
      executeCommand(selected);
    }
  }
}

function attachModalEffects(): void {
  if (typeof document === 'undefined') {
    return;
  }

  if (!modalListenersAttached) {
    document.addEventListener('keydown', onModalKeydown, true);
    modalListenersAttached = true;
  }

  if (previousBodyOverflow === null) {
    previousBodyOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
  }
}

function detachModalEffects(restoreFocus: boolean): void {
  if (typeof document === 'undefined') {
    return;
  }

  if (modalListenersAttached) {
    document.removeEventListener('keydown', onModalKeydown, true);
    modalListenersAttached = false;
  }

  if (previousBodyOverflow !== null) {
    document.body.style.overflow = previousBodyOverflow;
    previousBodyOverflow = null;
  }

  if (restoreFocus && previouslyFocused !== null) {
    const target = previouslyFocused;
    previouslyFocused = null;
    if (target.isConnected) {
      target.focus();
    }
  }
}

watch(filteredCommands, (list) => {
  activeIndex.value = list.findIndex((cmd) => !cmd.disabled);
});

watch(
  () => open,
  (isOpen, wasOpen) => {
    if (isOpen && !wasOpen) {
      query.value = '';
      activeIndex.value = commands.findIndex((cmd) => !cmd.disabled);
      previouslyFocused =
        typeof document !== 'undefined'
          ? (document.activeElement as HTMLElement | null)
          : null;
      attachModalEffects();
      void nextTick(() => {
        inputRef.value?.focus();
      });
    } else if (!isOpen && wasOpen) {
      detachModalEffects(true);
    }
  },
  { immediate: true },
);

onMounted(() => {
  if (typeof document !== 'undefined') {
    document.addEventListener('keydown', onGlobalShortcut);
  }
});

onBeforeUnmount(() => {
  if (typeof document !== 'undefined') {
    document.removeEventListener('keydown', onGlobalShortcut);
  }
  optionRefs.clear();
  detachModalEffects(false);
});
</script>

<template>
  <div class="ocr-root">
    <!-- Persistent polite live region for match counts -->
    <p class="ocr-sr-only" aria-live="polite">
      {{ liveMatchText }}
    </p>

    <Teleport to="body">
      <div
        v-if="open"
        class="ocr-modal-backdrop ocr-cmd-backdrop"
        @click.self="closePalette"
      >
        <div
          ref="dialogEl"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          tabindex="-1"
          class="ocr-modal-panel ocr-cmd-panel ocr-focus-ring"
        >
          <header class="ocr-cmd-header">
            <h2 :id="titleId" class="ocr-cmd-title">{{ t.palette.title }}</h2>
            <button
              type="button"
              class="ocr-btn ocr-btn-sm ocr-cmd-close ocr-focus-ring"
              :aria-label="`${t.palette.close} ${t.palette.title}`"
              @click="closePalette"
            >
              {{ t.palette.close }}
            </button>
          </header>

          <div class="ocr-cmd-search-wrap">
            <label :for="inputId" class="ocr-sr-only">{{ t.palette.placeholder }}</label>
            <input
              :id="inputId"
              ref="inputEl"
              v-model="query"
              type="text"
              role="combobox"
              aria-autocomplete="list"
              :aria-expanded="filteredCommands.length > 0"
              :aria-controls="filteredCommands.length > 0 ? listboxId : undefined"
              :aria-activedescendant="activeOptionId"
              class="ocr-input ocr-cmd-input ocr-focus-ring"
              :placeholder="placeholder ?? t.palette.placeholder"
              @keydown="onInputKeydown"
            />
          </div>

          <div
            ref="bodyEl"
            role="region"
            aria-label="Command results"
            tabindex="0"
            class="ocr-cmd-body ocr-focus-ring"
          >
            <p v-if="filteredCommands.length === 0" class="ocr-cmd-empty ocr-muted">
              {{ t.palette.empty }}
            </p>
            <ul
              v-else
              :id="listboxId"
              role="listbox"
              :aria-label="t.palette.title"
              class="ocr-cmd-list"
            >
              <li
                v-for="(cmd, idx) in filteredCommands"
                :id="`${listboxId}-opt-${idx}`"
                :key="cmd.id"
                :ref="(el) => setOptionRef(idx, el)"
                role="option"
                class="ocr-cmd-option"
                :class="{
                  'ocr-cmd-option-active': idx === activeIndex,
                  'ocr-cmd-option-disabled': cmd.disabled === true,
                }"
                :aria-selected="idx === activeIndex"
                :aria-disabled="cmd.disabled ? 'true' : undefined"
                @mouseenter="!cmd.disabled ? (activeIndex = idx) : undefined"
                @mousedown.prevent
                @click="executeCommand(cmd)"
              >
                <div class="ocr-cmd-option-main">
                  <span class="ocr-cmd-option-label">{{ cmd.label }}</span>
                  <span v-if="cmd.category" class="ocr-pill ocr-surface-subtle">
                    {{ cmd.category }}
                  </span>
                </div>
                <span v-if="cmd.description" class="ocr-cmd-option-desc ocr-muted">
                  {{ cmd.description }}
                </span>
                <kbd v-if="cmd.shortcut" class="ocr-cmd-shortcut ocr-mono">
                  {{ cmd.shortcut }}
                </kbd>
              </li>
            </ul>
          </div>

          <footer class="ocr-cmd-footer ocr-muted ocr-tabular">
            <span>{{ liveMatchText }}</span>
            <span>↑↓ Navigate · Enter Run · Esc Close</span>
          </footer>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.ocr-cmd-backdrop {
  align-items: flex-start;
  padding-top: 10vh;
}

.ocr-cmd-panel {
  max-width: 36rem;
  max-height: min(32rem, calc(100vh - 6rem));
}

.ocr-cmd-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.75rem 1rem 0.5rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
}

.ocr-cmd-title {
  margin: 0;
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-cmd-close {
  min-width: 1.5rem;
  min-height: 1.5rem;
}

.ocr-cmd-search-wrap {
  padding: 0.75rem 1rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
}

.ocr-cmd-input {
  min-height: 2.5rem;
}

.ocr-cmd-body {
  flex: 1;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding: 0.5rem;
}

.ocr-cmd-body:focus-visible {
  outline-offset: -2px;
  box-shadow: none;
}

.ocr-cmd-empty {
  margin: 0;
  padding: 1.5rem 1rem;
  text-align: center;
  font-size: 0.875rem;
}

.ocr-cmd-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}

.ocr-cmd-option {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: 0.25rem 0.75rem;
  min-height: 2.5rem;
  padding: 0.5rem 0.75rem;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid transparent;
  cursor: pointer;
  color: var(--ocr-text);
}

.ocr-cmd-option-active {
  background-color: var(--ocr-accent-soft);
  border-color: var(--ocr-accent-border);
}

.ocr-cmd-option-disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.ocr-cmd-option-main {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-cmd-option-label {
  font-size: 0.875rem;
  font-weight: 500;
}

.ocr-cmd-option-desc {
  grid-column: 1 / 2;
  font-size: 0.75rem;
}

.ocr-cmd-shortcut {
  grid-column: 2 / 3;
  grid-row: 1 / span 2;
  padding: 0.125rem 0.375rem;
  font-size: 0.75rem;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid var(--ocr-control-border);
  background-color: var(--ocr-surface-muted);
  color: var(--ocr-text);
}

.ocr-cmd-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.5rem 1rem;
  border-top: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
  font-size: 0.75rem;
}
</style>
