<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, useId, useTemplateRef, watch } from 'vue';
import { useOcrMapper } from '../composables/useOcrMapper';
import type { BindMode } from '../composables/useOcrMapper';
import type {
  BoundingBox,
  OcrWord,
  ProvenanceEntry,
  RelationCandidate,
  ScanResponse,
  TargetCommitResponse,
  UndoCommitResponse,
} from '../types';
import { DEFAULT_OCR_PREFIX } from '../utils/http';
import { formatTranslation, resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

const {
  scan,
  targetKey,
  existingModel = null,
  updateMode = false,
  autosave = false,
  mobileSheetOpen = undefined,
  prefix = DEFAULT_OCR_PREFIX,
  translations = null,
} = defineProps<{
  scan: ScanResponse | null;
  targetKey: string;
  existingModel?: Record<string, unknown> | null;
  updateMode?: boolean;
  autosave?: boolean;
  mobileSheetOpen?: boolean;
  prefix?: string;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  committed: [result: TargetCommitResponse];
  undone: [];
  'update:mobileSheetOpen': [open: boolean];
  'save-as-template': [
    mapping: {
      targetKey: string;
      values: Record<string, unknown>;
      provenance: Record<string, ProvenanceEntry>;
    },
  ];
  'field-focus': [fieldPath: string | null, bbox: BoundingBox | null];
}>();

const idPrefix = useId();
const warningAckId = useId();
const sheetDialogId = useId();
const sheetTitleId = useId();
const sheetTriggerRef = useTemplateRef<HTMLButtonElement>('sheetTriggerEl');
const sheetDialogRef = useTemplateRef<HTMLElement>('sheetDialogEl');
const fieldInputRefs = new Map<string, HTMLElement>();
const searchTimers = new Map<string, ReturnType<typeof setTimeout>>();

const t = computed(() => resolveTranslations(translations));

const existingModelId = computed<string | number | null>(() => {
  if (!updateMode || existingModel === null) {
    return null;
  }

  const rawId = existingModel['id'];
  if (typeof rawId === 'string' || typeof rawId === 'number') {
    return rawId;
  }

  return null;
});

const mapper = useOcrMapper(computed(() => targetKey), {
  prefix,
  scanId: computed(() => scan?.scan_id ?? null),
  existingModelId,
  autosave,
});

const isMobileViewport = shallowRef<boolean>(false);
const internalSheetOpen = shallowRef<boolean>(mobileSheetOpen ?? false);
const sheetAnnouncement = shallowRef<string>('');
const isSheetOpen = computed<boolean>(() =>
  mobileSheetOpen !== undefined ? mobileSheetOpen : internalSheetOpen.value,
);
let mobileMediaQuery: MediaQueryList | null = null;
let previousSheetFocus: HTMLElement | null = null;
let previousSheetOverflow: string | null = null;
let sheetTrapAttached = false;
let pendingErrorFocusPath: string | null = null;

const isMobileSheetActive = computed<boolean>(
  () => isMobileViewport.value && isSheetOpen.value,
);

const warningsAcknowledged = shallowRef<boolean>(false);
const errorJumpIndex = shallowRef<number>(0);
const relationQueries = ref<Record<string, string>>({});
const undoStatusMessage = shallowRef<string | null>(null);
const lastAnnouncedError = shallowRef<string>('');
const schemaError = shallowRef<string | null>(null);
let schemaRequestId = 0;

const schema = computed(() => mapper.schema.value);
const fields = computed(() => schema.value?.fields ?? []);
const relations = computed(() => schema.value?.relations ?? []);

const allowlistedPaths = computed<Set<string>>(() => {
  const keys = new Set<string>();
  for (const field of fields.value) {
    keys.add(field.key);
    if (field.path) keys.add(field.path);
  }
  for (const rel of relations.value) {
    keys.add(rel.key);
  }
  return keys;
});

const driftKeys = computed<string[]>(() => {
  if (!schema.value) {
    return [];
  }

  const extracted = scan?.result?.extracted_fields ?? {};
  const drifted: string[] = [];
  for (const key of Object.keys(extracted)) {
    const rootKey = key.split('.')[0] ?? key;
    if (!allowlistedPaths.value.has(key) && !allowlistedPaths.value.has(rootKey)) {
      drifted.push(key);
    }
  }
  return drifted;
});

const errorEntries = computed(() =>
  Object.entries(mapper.errors.value)
    .filter(([, msgs]) => msgs.length > 0)
    .map(([path, messages]) => ({ path, messages })),
);

const warningEntries = computed(() =>
  Object.entries(mapper.warnings.value)
    .filter(([, list]) => list.length > 0)
    .map(([path, list]) => ({ path, messages: list.map((w) => w.message) })),
);

const computedEntries = computed<Array<{ key: string; value: unknown }>>(() =>
  Object.entries(mapper.computedValues.value).map(([key, value]) => ({ key, value })),
);

const needsWarningAck = computed<boolean>(
  () => warningEntries.value.length > 0 || mapper.requiresWarningAcknowledgement.value,
);

const canCommit = computed<boolean>(
  () =>
    !mapper.isCommitting.value &&
    !mapper.isValidating.value &&
    (!needsWarningAck.value || warningsAcknowledged.value),
);

function hasExtractedFields(): boolean {
  const extracted = scan?.result?.extracted_fields;
  return extracted !== undefined && Object.keys(extracted).length > 0;
}

async function loadTargetSchema(): Promise<void> {
  const requestId = ++schemaRequestId;
  schemaError.value = null;
  if (!targetKey) {
    return;
  }

  const loaded = await mapper.loadSchema();
  if (requestId !== schemaRequestId) {
    return;
  }

  if (loaded === null) {
    schemaError.value = mapper.error.value;
    return;
  }

  if (hasExtractedFields()) {
    void mapper.validateAll();
  }
}

watch(
  () => targetKey,
  () => {
    void loadTargetSchema();
  },
  { immediate: true },
);

watch(
  () => scan?.scan_id,
  (nextScanId, prevScanId) => {
    warningsAcknowledged.value = false;
    if (prevScanId !== undefined && nextScanId !== prevScanId) {
      for (const timer of searchTimers.values()) {
        clearTimeout(timer);
      }
      searchTimers.clear();
      relationQueries.value = {};
      undoStatusMessage.value = null;
      errorJumpIndex.value = 0;
      const shouldReloadSchema = schema.value === null || mapper.isLoadingSchema.value;
      mapper.reset({ clearSavedDraft: false });
      if (shouldReloadSchema && targetKey) {
        void loadTargetSchema();
      }
    }

    const extracted = scan?.result?.extracted_fields;
    if (extracted && Object.keys(extracted).length > 0) {
      mapper.setValues({ ...extracted }, { persistDraft: false });
      if (schema.value !== null && !mapper.isLoadingSchema.value && schemaError.value === null) {
        void mapper.validateAll();
      }
    }
  },
  { immediate: true },
);

watch(
  errorEntries,
  (entries) => {
    if (entries.length === 0) {
      lastAnnouncedError.value = '';
      errorJumpIndex.value = 0;
      return;
    }

    const first = entries[0];
    const firstMsg = first?.messages[0] ?? '';
    lastAnnouncedError.value = `${entries.length} validation error${entries.length === 1 ? '' : 's'}. First error on ${first?.path ?? 'field'}: ${firstMsg}`;
  },
  { deep: true },
);

function setFieldRef(path: string, el: unknown): void {
  if (el instanceof HTMLElement) {
    fieldInputRefs.set(path, el);
  } else {
    fieldInputRefs.delete(path);
  }
}

function domKey(path: string): string {
  return path.replace(/[^a-zA-Z0-9_-]/g, '-');
}

function fieldDescribedBy(path: string): string | undefined {
  const safeKey = domKey(path);
  const ids: string[] = [];
  const errs = mapper.errors.value[path] ?? [];
  const warns = mapper.warnings.value[path] ?? [];
  errs.forEach((_, idx) => ids.push(`err-${idPrefix}-${safeKey}-${idx}`));
  warns.forEach((_, idx) => ids.push(`warn-${idPrefix}-${safeKey}-${idx}`));
  return ids.length > 0 ? ids.join(' ') : undefined;
}

interface SelectedRelationPill {
  key: string;
  label: string;
  isCreate: boolean;
  id?: string | number | null;
}

function getSelectedRelationPills(relKey: string, kind: string): SelectedRelationPill[] {
  const raw = mapper.values.value[relKey];
  const candidates = mapper.resolvedRelations.value[relKey]?.candidates ?? [];

  if (kind === 'belongs_to') {
    if (typeof raw === 'object' && raw !== null && !Array.isArray(raw)) {
      const rec = raw as { mode?: unknown; id?: unknown; raw_text?: unknown };
      const id =
        typeof rec.id === 'string' || typeof rec.id === 'number' ? rec.id : null;
      const isCreate = rec.mode === 'create';
      const label =
        typeof rec.raw_text === 'string' && rec.raw_text.trim().length > 0
          ? rec.raw_text
          : id !== null
            ? (candidates.find((c) => c.id === id)?.label ?? `#${id}`)
            : '';
      if (label.length > 0 || id !== null) {
        return [{ key: `${relKey}-${isCreate ? 'create' : String(id)}`, label, isCreate, id }];
      }
    } else if (typeof raw === 'string' || typeof raw === 'number') {
      const match = candidates.find((c) => c.id === raw);
      return [{ key: `${relKey}-${String(raw)}`, label: match?.label ?? String(raw), isCreate: false, id: raw }];
    }
    return [];
  }

  if (kind === 'belongs_to_many' && Array.isArray(raw)) {
    const pills: SelectedRelationPill[] = [];
    for (const item of raw) {
      const id =
        typeof item === 'object' && item !== null && 'id' in item
          ? (item as { id?: unknown }).id
          : item;
      if (typeof id === 'string' || typeof id === 'number') {
        const match = candidates.find((c) => c.id === id);
        pills.push({
          key: `${relKey}-${String(id)}`,
          label: match?.label ?? String(id),
          isCreate: false,
          id,
        });
      }
    }
    return pills;
  }

  return [];
}

function isRelationCandidateSelected(
  relKey: string,
  kind: string,
  candidateId: string | number,
): boolean {
  const raw: unknown = mapper.values.value[relKey];
  if (kind === 'belongs_to') {
    if (typeof raw === 'object' && raw !== null && !Array.isArray(raw)) {
      return (raw as { id?: unknown }).id === candidateId;
    }
    return (typeof raw === 'string' || typeof raw === 'number') && raw === candidateId;
  }

  if (kind === 'belongs_to_many' && Array.isArray(raw)) {
    return raw.some((item) => {
      const id =
        typeof item === 'object' && item !== null && 'id' in item
          ? (item as { id?: unknown }).id
          : item;
      return id === candidateId;
    });
  }

  return false;
}

function clearBelongsToRelation(relKey: string): void {
  mapper.setFieldValue(relKey, null, true);
}

function removeBelongsToManyItem(relKey: string, idToRemove: string | number): void {
  const existing = mapper.values.value[relKey];
  if (!Array.isArray(existing)) {
    return;
  }
  const next = existing
    .map((item) =>
      typeof item === 'object' && item !== null && 'id' in item
        ? (item as { id?: string | number }).id
        : item,
    )
    .filter((id): id is string | number => (typeof id === 'string' || typeof id === 'number') && id !== idToRemove)
    .map((id) => ({ id }));
  mapper.setFieldValue(relKey, next, true);
}

function getNestedRecord(key: string): Record<string, unknown> {
  const raw = mapper.values.value[key];
  if (typeof raw === 'object' && raw !== null && !Array.isArray(raw)) {
    return raw as Record<string, unknown>;
  }
  return {};
}

function getHasManyRows(key: string): Array<Record<string, unknown>> {
  const raw = mapper.values.value[key];
  if (!Array.isArray(raw)) {
    return [];
  }

  return raw.map((item) =>
    typeof item === 'object' && item !== null && !Array.isArray(item)
      ? (item as Record<string, unknown>)
      : {},
  );
}

function getFieldValue(path: string): string {
  const segments = path.split('.');
  let cursor: unknown = mapper.values.value;
  for (const segment of segments) {
    if (Array.isArray(cursor)) {
      const idx = Number.parseInt(segment, 10);
      cursor = Number.isFinite(idx) ? cursor[idx] : undefined;
    } else if (typeof cursor === 'object' && cursor !== null) {
      cursor = (cursor as Record<string, unknown>)[segment];
    } else {
      return '';
    }
  }

  if (cursor === undefined || cursor === null) {
    return '';
  }

  return String(cursor);
}

function getPreviousValue(key: string): string | null {
  if (!updateMode || existingModel === null) {
    return null;
  }

  const raw = existingModel[key];
  if (raw === undefined || raw === null) {
    return null;
  }

  return String(raw);
}

function hasDiff(key: string): boolean {
  if (!updateMode || existingModel === null) {
    return false;
  }

  const prev = getPreviousValue(key) ?? '';
  const next = getFieldValue(key);
  return prev !== next;
}

function focusFieldPath(path: string): void {
  mapper.setActiveField(path);
  const prov = mapper.provenance.value[path];
  emit('field-focus', path, prov?.bbox ?? null);
}

function handleJumpToNextError(): void {
  const entries = errorEntries.value;
  if (entries.length === 0) {
    return;
  }

  const safeIdx = errorJumpIndex.value % entries.length;
  const targetEntry = entries[safeIdx];
  errorJumpIndex.value = (safeIdx + 1) % entries.length;

  if (!targetEntry) {
    return;
  }

  focusFieldPath(targetEntry.path);
  if (isMobileViewport.value && !isSheetOpen.value) {
    pendingErrorFocusPath = targetEntry.path;
    setSheetOpen(true);
    void nextTick(() => {
      if (pendingErrorFocusPath === targetEntry.path && !isMobileSheetActive.value) {
        pendingErrorFocusPath = null;
      }
    });
    return;
  }

  void nextTick(() => {
    const el = fieldInputRefs.get(targetEntry.path);
    el?.focus();
    el?.scrollIntoView({ block: 'nearest' });
  });
}

function setSheetOpen(next: boolean): void {
  if (!next) {
    pendingErrorFocusPath = null;
  }
  internalSheetOpen.value = next;
  emit('update:mobileSheetOpen', next);
  sheetAnnouncement.value = next ? 'Mapper drawer opened.' : 'Mapper drawer closed.';
}

function getSheetFocusables(): HTMLElement[] {
  const container = sheetDialogRef.value;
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

function onSheetKeydown(event: KeyboardEvent): void {
  if (!isMobileViewport.value || !isSheetOpen.value) {
    return;
  }

  if (event.key === 'Escape') {
    event.preventDefault();
    event.stopPropagation();
    setSheetOpen(false);
    return;
  }

  if (event.key === 'Tab') {
    const focusables = getSheetFocusables();
    if (focusables.length === 0) {
      event.preventDefault();
      sheetDialogRef.value?.focus();
      return;
    }

    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    const active = document.activeElement as HTMLElement | null;

    if (event.shiftKey) {
      if (
        active === first ||
        active === sheetDialogRef.value ||
        active === null ||
        !sheetDialogRef.value?.contains(active)
      ) {
        event.preventDefault();
        last?.focus();
      }
      return;
    }

    if (active === last || active === null || !sheetDialogRef.value?.contains(active)) {
      event.preventDefault();
      first?.focus();
    }
  }
}

function attachSheetTrap(): void {
  if (typeof document === 'undefined') {
    return;
  }
  if (!sheetTrapAttached) {
    document.addEventListener('keydown', onSheetKeydown, true);
    sheetTrapAttached = true;
  }
  if (previousSheetOverflow === null) {
    previousSheetOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
  }
}

function detachSheetTrap(restoreFocus: boolean): void {
  if (typeof document === 'undefined') {
    return;
  }
  if (sheetTrapAttached) {
    document.removeEventListener('keydown', onSheetKeydown, true);
    sheetTrapAttached = false;
  }
  if (previousSheetOverflow !== null) {
    document.body.style.overflow = previousSheetOverflow;
    previousSheetOverflow = null;
  }
  if (restoreFocus) {
    const target = previousSheetFocus ?? sheetTriggerRef.value;
    previousSheetFocus = null;
    if (target !== null && target.isConnected) {
      target.focus();
    }
  }
}

function onViewportChange(event: MediaQueryListEvent): void {
  isMobileViewport.value = event.matches;
}

watch(
  () => mobileSheetOpen,
  (next) => {
    if (next !== undefined) {
      internalSheetOpen.value = next;
    }
  },
);

watch(
  isMobileSheetActive,
  (nowActive, wasActive) => {
    if (nowActive && !wasActive) {
      const focusPath = pendingErrorFocusPath;
      pendingErrorFocusPath = null;
      previousSheetFocus =
        typeof document !== 'undefined'
          ? (document.activeElement as HTMLElement | null)
          : null;
      attachSheetTrap();
      void nextTick(() => {
        if (focusPath !== null) {
          const el = fieldInputRefs.get(focusPath);
          if (el !== undefined) {
            el.focus();
            el.scrollIntoView({ block: 'nearest' });
            return;
          }
        }
        sheetDialogRef.value?.focus();
      });
    } else if (!nowActive && wasActive) {
      detachSheetTrap(true);
    }
  },
);

function onGlobalKeydown(event: KeyboardEvent): void {
  if (event.altKey && event.key.toLowerCase() === 'n' && errorEntries.value.length > 0) {
    event.preventDefault();
    handleJumpToNextError();
  }
}

onMounted(() => {
  if (typeof document !== 'undefined') {
    document.addEventListener('keydown', onGlobalKeydown);
  }
  if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
    mobileMediaQuery = window.matchMedia('(max-width: 767px)');
    isMobileViewport.value = mobileMediaQuery.matches;
    if (typeof mobileMediaQuery.addEventListener === 'function') {
      mobileMediaQuery.addEventListener('change', onViewportChange);
    }
  }
});

onBeforeUnmount(() => {
  if (typeof document !== 'undefined') {
    document.removeEventListener('keydown', onGlobalKeydown);
  }
  if (mobileMediaQuery !== null && typeof mobileMediaQuery.removeEventListener === 'function') {
    mobileMediaQuery.removeEventListener('change', onViewportChange);
    mobileMediaQuery = null;
  }
  detachSheetTrap(false);
  for (const timer of searchTimers.values()) {
    clearTimeout(timer);
  }
  searchTimers.clear();
});

function onFieldInput(path: string, event: Event): void {
  const el = event.target;
  if (!(el instanceof HTMLInputElement) && !(el instanceof HTMLTextAreaElement)) {
    return;
  }

  mapper.setFieldValue(path, el.value, true);
}

function onRelationSearchInput(relKey: string, event: Event): void {
  const el = event.target;
  if (!(el instanceof HTMLInputElement)) return;
  const query = el.value;
  relationQueries.value = { ...relationQueries.value, [relKey]: query };

  const existingTimer = searchTimers.get(relKey);
  if (existingTimer !== undefined) {
    clearTimeout(existingTimer);
  }

  searchTimers.set(
    relKey,
    setTimeout(() => {
      searchTimers.delete(relKey);
      void mapper.searchRelation(relKey, query);
    }, 250),
  );
}

function selectBelongsToCandidate(relKey: string, candidate: Readonly<RelationCandidate>): void {
  mapper.setFieldValue(
    relKey,
    { mode: 'match', id: candidate.id, raw_text: candidate.label },
    true,
  );
}

function selectBelongsToCreate(relKey: string): void {
  const query = (relationQueries.value[relKey] ?? '').trim();
  if (query.length === 0) return;
  mapper.setFieldValue(relKey, { mode: 'create', id: null, raw_text: query }, true);
}

function toggleBelongsToManyCandidate(relKey: string, candidate: Readonly<RelationCandidate>): void {
  const existing = mapper.values.value[relKey];
  const currentIds = Array.isArray(existing)
    ? existing.map((item) =>
        typeof item === 'object' && item !== null && 'id' in item
          ? (item as { id?: string | number }).id
          : item,
      )
    : [];

  const exists = currentIds.includes(candidate.id);
  const next = exists
    ? currentIds.filter((id) => id !== candidate.id)
    : [...currentIds, candidate.id];
  mapper.setFieldValue(
    relKey,
    next.map((id) => ({ id })),
    true,
  );
}

function addHasManyRow(rel: { readonly key: string; readonly fields?: readonly { readonly key: string }[] }): void {
  const current = getHasManyRows(rel.key);
  const emptyRow: Record<string, unknown> = {};
  for (const sub of rel.fields ?? []) {
    emptyRow[sub.key] = '';
  }
  mapper.setFieldValue(rel.key, [...current, emptyRow], true);
}

function removeHasManyRow(relKey: string, rowIndex: number): void {
  const current = getHasManyRows(relKey).filter((_, idx) => idx !== rowIndex);
  mapper.setFieldValue(relKey, current, true);
}

function updateHasManyCell(relKey: string, rowIndex: number, subKey: string, event: Event): void {
  const el = event.target;
  if (!(el instanceof HTMLInputElement)) return;
  const rows = getHasManyRows(relKey).map((row, idx) =>
    idx === rowIndex ? { ...row, [subKey]: el.value } : row,
  );
  mapper.setFieldValue(relKey, rows, true);
}

function updateHasOneField(relKey: string, subKey: string, event: Event): void {
  const el = event.target;
  if (!(el instanceof HTMLInputElement)) return;
  const existing = getNestedRecord(relKey);
  mapper.setFieldValue(relKey, { ...existing, [subKey]: el.value }, true);
}

function confidenceClassFor(path: string): string {
  const raw = mapper.provenance.value[path]?.confidence;
  if (raw === null || raw === undefined) return 'ocr-surface-subtle';
  if (raw >= 0.85) return 'ocr-confidence-high';
  if (raw >= 0.6) return 'ocr-confidence-medium';
  return 'ocr-confidence-low';
}

function provenanceCopy(): Record<string, ProvenanceEntry> {
  const copy: Record<string, ProvenanceEntry> = {};
  for (const [key, entry] of Object.entries(mapper.provenance.value)) {
    copy[key] = { ...entry, bbox: entry.bbox === null ? null : { ...entry.bbox } };
  }
  return copy;
}

function handleSaveAsTemplate(): void {
  emit('save-as-template', {
    targetKey,
    values: { ...mapper.values.value },
    provenance: provenanceCopy(),
  });
}

async function handleValidate(): Promise<void> {
  await mapper.validateAll();
}

async function handleCommit(): Promise<void> {
  if (!canCommit.value) {
    return;
  }

  undoStatusMessage.value = null;
  const result = await mapper.commit(warningsAcknowledged.value);
  if (result !== null) {
    emit('committed', result);
  }
}

async function handleUndo(): Promise<UndoCommitResponse | null> {
  const undone = await mapper.undoCommit();
  if (undone?.undone) {
    undoStatusMessage.value = 'Last commit undone.';
    emit('undone');
  }
  return undone;
}

function bindWord(word: OcrWord, mode: BindMode = 'replace', page = 1): void {
  const active = mapper.activeFieldPath.value;
  if (!active) {
    return;
  }

  mapper.bindBoxToField(active, word, mode, page);
  emit('field-focus', active, word.bbox);
  void mapper.validateField(active);
}

function selectFirstField(preferredKeys?: readonly string[]): string | null {
  const availableKeys = new Set(fields.value.map((field) => field.key));
  const key =
    preferredKeys?.find((candidate) => availableKeys.has(candidate)) ??
    fields.value[0]?.key ??
    null;

  if (key === null) {
    return null;
  }

  focusFieldPath(key);
  return key;
}

function applyValuesFromScan(
  values: Record<string, unknown>,
  options?: {
    selectFirst?: boolean;
    preferredKeys?: readonly string[];
    provenance?: Record<string, ProvenanceEntry>;
  },
): void {
  mapper.setValues({ ...values }, { persistDraft: false });
  if (schema.value !== null && !mapper.isLoadingSchema.value && schemaError.value === null) {
    void mapper.validateAll();
  }
  if (options?.selectFirst === true) {
    selectFirstField(options.preferredKeys);
  }
  sheetAnnouncement.value = 'Mapped fields updated from dewarped scan.';
}

async function handleRestoreDraft(): Promise<void> {
  const restored = await mapper.restoreDraft();
  if (restored) {
    sheetAnnouncement.value = 'Draft restored.';
    void mapper.validateAll();
  }
}

async function handleDiscardDraft(): Promise<void> {
  await mapper.clearDraft();
  sheetAnnouncement.value = 'Draft discarded.';
}

defineExpose({
  bindWord,
  selectFirstField,
  applyValuesFromScan,
  validateAll: () => mapper.validateAll(),
  undoCommit: () => handleUndo(),
  restoreDraft: () => handleRestoreDraft(),
  clearDraft: () => handleDiscardDraft(),
  getProvenance: () => provenanceCopy(),
});
</script>

<template>
  <section class="ocr-root ocr-panel ocr-mapper" aria-label="Model field mapper">
    <p class="ocr-sr-only" aria-live="polite">
      {{ sheetAnnouncement }}
    </p>

    <div v-if="isMobileViewport" class="ocr-mapper-sheet-bar">
      <button
        ref="sheetTriggerEl"
        type="button"
        class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
        :aria-expanded="isSheetOpen"
        :aria-controls="sheetDialogId"
        @click="setSheetOpen(!isSheetOpen)"
      >
        {{ isSheetOpen ? t.mapper.close_sheet : t.mapper.open_sheet }}
      </button>
    </div>

    <Teleport to="body" :disabled="!isMobileSheetActive">
      <div
        :class="isMobileSheetActive ? 'ocr-root ocr-sheet-backdrop' : ''"
        @click.self="isMobileSheetActive ? setSheetOpen(false) : undefined"
      >
        <div
          v-show="!isMobileViewport || isSheetOpen"
          :id="sheetDialogId"
          ref="sheetDialogEl"
          :role="isMobileSheetActive ? 'dialog' : undefined"
          :aria-modal="isMobileSheetActive ? 'true' : undefined"
          :aria-labelledby="isMobileSheetActive ? sheetTitleId : undefined"
          :tabindex="isMobileSheetActive ? -1 : undefined"
          :class="isMobileSheetActive ? 'ocr-sheet-panel ocr-focus-ring' : 'ocr-mapper-inline'"
        >
        <header class="ocr-mapper-header">
          <div>
            <h3 :id="sheetTitleId" class="ocr-mapper-title">
              {{ schema?.label ?? targetKey }}
              <span v-if="updateMode" class="ocr-pill ocr-surface-subtle">Update mode</span>
            </h3>
            <p v-if="schema?.description" class="ocr-mapper-desc ocr-muted">
              {{ schema.description }}
            </p>
          </div>

          <div class="ocr-mapper-header-actions">
            <button
              v-if="isMobileViewport && isSheetOpen"
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              @click="setSheetOpen(false)"
            >
              {{ t.mapper.close_sheet }}
            </button>
            <button
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              @click="handleSaveAsTemplate"
            >
              {{ t.actions.save_as_template }}
            </button>
          </div>
        </header>

        <div
          v-if="autosave && mapper.hasDraft.value"
          class="ocr-banner ocr-banner-info ocr-mapper-draft-banner"
          role="status"
        >
          <span>{{ t.mapper.draft_available }}</span>
          <div class="ocr-mapper-header-actions">
            <button
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              @click="handleRestoreDraft"
            >
              {{ t.mapper.restore_draft }}
            </button>
            <button
              type="button"
              class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
              @click="handleDiscardDraft"
            >
              {{ t.mapper.discard_draft }}
            </button>
          </div>
        </div>

        <div :class="isMobileViewport && isSheetOpen ? 'ocr-sheet-body overscroll-contain' : ''">

    <!-- Loading state -->
    <div v-if="mapper.isLoadingSchema.value" class="ocr-mapper-loading" role="status">
      <div class="ocr-skeleton ocr-mapper-skel-row" />
      <div class="ocr-skeleton ocr-mapper-skel-row" />
      <div class="ocr-skeleton ocr-mapper-skel-row" />
      <span class="ocr-sr-only">Loading target schema…</span>
    </div>

    <!-- Empty / missing schema -->
    <div v-else-if="!schema" class="ocr-mapper-empty ocr-muted">
      {{ schemaError ?? mapper.error.value ?? `No schema available for target "${targetKey}".` }}
    </div>

    <div v-else class="ocr-mapper-body">
      <!-- Schema drift banner -->
      <div v-if="driftKeys.length > 0" class="ocr-banner ocr-severity-warning" role="alert">
        <p class="ocr-mapper-banner-title">Schema drift detected</p>
        <ul class="ocr-mapper-msg-list">
          <li v-for="key in driftKeys" :key="`drift-${key}`">
            {{ formatTranslation(t.validation.schema_drift_field_removed, { field: key }) }}
          </li>
        </ul>
      </div>

      <!-- Phase 1/2 Hard Errors + Alt+N Jump-to-Next-Error bar -->
      <div
        v-if="errorEntries.length > 0"
        class="ocr-banner ocr-severity-error ocr-mapper-error-bar"
        role="alert"
        aria-live="assertive"
      >
        <div class="ocr-mapper-error-header">
          <strong class="ocr-tabular">
            {{ errorEntries.length }} hard error{{ errorEntries.length === 1 ? '' : 's' }} must be fixed
          </strong>
          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            @click="handleJumpToNextError"
          >
            {{ t.validation.jump_to_next_error }} (Alt+N)
          </button>
        </div>
        <span class="ocr-sr-only">{{ lastAnnouncedError }}</span>
      </div>

      <!-- Soft Warnings banner with explicit acknowledgement gate -->
      <div
        v-if="needsWarningAck"
        class="ocr-banner ocr-severity-warning ocr-mapper-warning-bar"
        role="status"
      >
        <p class="ocr-mapper-banner-title">Review warnings before committing</p>
        <ul class="ocr-mapper-msg-list">
          <li v-for="entry in warningEntries" :key="`w-${entry.path}`">
            <strong>{{ entry.path }}:</strong> {{ entry.messages.join(' ') }}
          </li>
        </ul>
        <label :for="warningAckId" class="ocr-mapper-ack-row">
          <input
            :id="warningAckId"
            v-model="warningsAcknowledged"
            type="checkbox"
            class="ocr-mapper-checkbox ocr-focus-ring"
          />
          <span>{{ t.validation.acknowledge_warnings }}</span>
        </label>
      </div>

      <!-- General API error -->
      <div
        v-if="(schemaError ?? mapper.error.value) && errorEntries.length === 0"
        class="ocr-banner ocr-severity-error"
        role="alert"
      >
        {{ schemaError ?? mapper.error.value }}
      </div>

      <!-- Allowlisted Target Fields -->
      <div class="ocr-mapper-fields">
        <div
          v-for="field in fields"
          :key="field.key"
          class="ocr-panel-muted ocr-mapper-field-card"
          :class="{
            'ocr-mapper-field-active': mapper.activeFieldPath.value === field.key,
          }"
        >
          <div class="ocr-mapper-field-head">
            <label :for="`map-${idPrefix}-${domKey(field.key)}`" class="ocr-mapper-field-label">
              {{ field.label }}
              <span v-if="field.required" class="ocr-mapper-req" aria-hidden="true">*</span>
            </label>

            <div class="ocr-mapper-field-pills">
              <span v-if="field.sensitive || field.pii" class="ocr-pill ocr-locality-external">
                Sensitive
              </span>
              <span
                v-if="mapper.provenance.value[field.key]?.confidence !== null && mapper.provenance.value[field.key]?.confidence !== undefined"
                class="ocr-pill ocr-tabular"
                :class="confidenceClassFor(field.key)"
              >
                {{ Math.round((mapper.provenance.value[field.key]?.confidence ?? 0) * 100) }}%
              </span>
              <button
                type="button"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                :class="{ 'ocr-btn-active': mapper.activeFieldPath.value === field.key }"
                :aria-pressed="mapper.activeFieldPath.value === field.key"
                :aria-label="`${mapper.activeFieldPath.value === field.key ? 'Mapping' : 'Map'} ${field.label}`"
                @click="focusFieldPath(field.key)"
              >
                {{ mapper.activeFieldPath.value === field.key ? 'Mapping…' : 'Map' }}
              </button>
            </div>
          </div>

          <!-- Update mode Current -> New diff -->
          <div v-if="hasDiff(field.key)" class="ocr-mapper-diff ocr-tabular">
            <span class="ocr-mapper-diff-old">{{ getPreviousValue(field.key) || '(empty)' }}</span>
            <span>to</span>
            <span class="ocr-mapper-diff-new">{{ getFieldValue(field.key) || '(empty)' }}</span>
          </div>

          <input
            :id="`map-${idPrefix}-${domKey(field.key)}`"
            :ref="(el) => setFieldRef(field.key, el)"
            type="text"
            class="ocr-input ocr-focus-ring"
            :class="{
              'ocr-input-error': (mapper.errors.value[field.key]?.length ?? 0) > 0,
              'ocr-input-warning':
                (mapper.errors.value[field.key]?.length ?? 0) === 0 &&
                (mapper.warnings.value[field.key]?.length ?? 0) > 0,
            }"
            :value="getFieldValue(field.key)"
            :aria-required="field.required ? 'true' : undefined"
            :aria-invalid="(mapper.errors.value[field.key]?.length ?? 0) > 0 ? 'true' : undefined"
            :aria-describedby="fieldDescribedBy(field.key)"
            @focus="focusFieldPath(field.key)"
            @input="onFieldInput(field.key, $event)"
            @blur="mapper.validateField(field.key)"
          />

          <p
            v-if="mapper.parsedValues.value[field.key]?.parsed_ok && mapper.parsedValues.value[field.key]?.normalized !== null"
            class="ocr-mapper-parsed ocr-subtle ocr-mono"
          >
            Normalized: {{ String(mapper.parsedValues.value[field.key]?.normalized ?? '') }}
          </p>

          <p
            v-for="(msg, idx) in mapper.errors.value[field.key] ?? []"
            :id="`err-${idPrefix}-${domKey(field.key)}-${idx}`"
            :key="`err-${field.key}-${idx}`"
            class="ocr-mapper-msg-error"
          >
            {{ msg }}
          </p>

          <p
            v-for="(warn, idx) in mapper.warnings.value[field.key] ?? []"
            :id="`warn-${idPrefix}-${domKey(field.key)}-${idx}`"
            :key="`warn-${field.key}-${idx}`"
            class="ocr-mapper-msg-warning"
          >
            {{ warn.message }}
          </p>
        </div>
      </div>

      <!-- Relations -->
      <div v-for="rel in relations" :key="rel.key" class="ocr-panel-muted ocr-mapper-relation">
        <div class="ocr-mapper-rel-head">
          <h4 class="ocr-mapper-rel-title">
            {{ rel.label }}
            <span v-if="rel.required" class="ocr-mapper-req" aria-hidden="true">*</span>
          </h4>
          <div class="ocr-mapper-field-pills">
            <span class="ocr-pill ocr-surface-subtle">{{ rel.kind }}</span>
            <span v-if="rel.allow_create" class="ocr-pill ocr-confidence-high">Allow create</span>
          </div>
        </div>

        <!-- BelongsTo / BelongsToMany async scoped search -->
        <template v-if="rel.kind === 'belongs_to' || rel.kind === 'belongs_to_many'">
          <div
            v-if="getSelectedRelationPills(rel.key, rel.kind).length > 0"
            class="ocr-mapper-selected-rels"
          >
            <span
              v-for="pill in getSelectedRelationPills(rel.key, rel.kind)"
              :key="pill.key"
              class="ocr-pill ocr-confidence-high ocr-mapper-selected-pill"
            >
              <span>{{ pill.isCreate ? `Create: ${pill.label}` : pill.label }}</span>
              <button
                type="button"
                class="ocr-mapper-pill-clear ocr-focus-ring"
                :aria-label="`Clear ${rel.label}: ${pill.label}`"
                @click="
                  rel.kind === 'belongs_to'
                    ? clearBelongsToRelation(rel.key)
                    : pill.id !== null && pill.id !== undefined
                      ? removeBelongsToManyItem(rel.key, pill.id)
                      : undefined
                "
              >
                ×
              </button>
            </span>
          </div>

          <label :for="`rel-search-${idPrefix}-${domKey(rel.key)}`" class="ocr-sr-only">
            Search {{ rel.label }}
          </label>
          <input
            :id="`rel-search-${idPrefix}-${domKey(rel.key)}`"
            :ref="(el) => setFieldRef(rel.key, el)"
            type="search"
            class="ocr-input ocr-focus-ring"
            :class="{
              'ocr-input-error': (mapper.errors.value[rel.key]?.length ?? 0) > 0,
              'ocr-input-warning':
                (mapper.errors.value[rel.key]?.length ?? 0) === 0 &&
                (mapper.warnings.value[rel.key]?.length ?? 0) > 0,
            }"
            :placeholder="`Search ${rel.label}…`"
            :value="relationQueries[rel.key] ?? ''"
            :aria-required="rel.required ? 'true' : undefined"
            :aria-invalid="(mapper.errors.value[rel.key]?.length ?? 0) > 0 ? 'true' : undefined"
            :aria-describedby="fieldDescribedBy(rel.key)"
            @input="onRelationSearchInput(rel.key, $event)"
          />

          <ul
            v-if="(mapper.resolvedRelations.value[rel.key]?.candidates?.length ?? 0) > 0"
            class="ocr-mapper-candidates"
          >
            <li
              v-for="cand in mapper.resolvedRelations.value[rel.key]?.candidates ?? []"
              :key="cand.id"
              class="ocr-mapper-cand-item"
            >
              <button
                type="button"
                class="ocr-btn ocr-btn-sm ocr-mapper-cand-btn ocr-focus-ring"
                :class="{
                  'ocr-btn-active': isRelationCandidateSelected(rel.key, rel.kind, cand.id),
                }"
                :aria-pressed="isRelationCandidateSelected(rel.key, rel.kind, cand.id)"
                @click="
                  rel.kind === 'belongs_to'
                    ? selectBelongsToCandidate(rel.key, cand)
                    : toggleBelongsToManyCandidate(rel.key, cand)
                "
              >
                <span>{{ cand.label }}</span>
                <span class="ocr-tabular ocr-subtle">{{ Math.round(cand.match_score * 100) }}%</span>
              </button>
            </li>
          </ul>

          <button
            v-if="rel.allow_create && (relationQueries[rel.key] ?? '').trim().length > 0 && rel.kind === 'belongs_to'"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            @click="selectBelongsToCreate(rel.key)"
          >
            Create "{{ (relationQueries[rel.key] ?? '').trim() }}"
          </button>
        </template>

        <!-- HasOne nested object -->
        <div
          v-else-if="rel.kind === 'has_one'"
          :ref="(el) => setFieldRef(rel.key, el)"
          tabindex="-1"
          class="ocr-mapper-nested-grid"
        >
          <div v-for="sub in rel.fields ?? []" :key="`${rel.key}.${sub.key}`">
            <label :for="`rel-${idPrefix}-${domKey(rel.key)}-${domKey(sub.key)}`" class="ocr-label">
              {{ sub.label }}
              <span v-if="sub.required" class="ocr-mapper-req" aria-hidden="true">*</span>
            </label>
            <input
              :id="`rel-${idPrefix}-${domKey(rel.key)}-${domKey(sub.key)}`"
              :ref="(el) => setFieldRef(`${rel.key}.${sub.key}`, el)"
              type="text"
              class="ocr-input ocr-focus-ring"
              :class="{
                'ocr-input-error': (mapper.errors.value[`${rel.key}.${sub.key}`]?.length ?? 0) > 0,
                'ocr-input-warning':
                  (mapper.errors.value[`${rel.key}.${sub.key}`]?.length ?? 0) === 0 &&
                  (mapper.warnings.value[`${rel.key}.${sub.key}`]?.length ?? 0) > 0,
              }"
              :value="String(getNestedRecord(rel.key)[sub.key] ?? '')"
              :aria-required="sub.required ? 'true' : undefined"
              :aria-invalid="(mapper.errors.value[`${rel.key}.${sub.key}`]?.length ?? 0) > 0 ? 'true' : undefined"
              :aria-describedby="fieldDescribedBy(`${rel.key}.${sub.key}`)"
              @focus="focusFieldPath(`${rel.key}.${sub.key}`)"
              @input="updateHasOneField(rel.key, sub.key, $event)"
            />
            <p
              v-for="(msg, idx) in mapper.errors.value[`${rel.key}.${sub.key}`] ?? []"
              :id="`err-${idPrefix}-${domKey(`${rel.key}.${sub.key}`)}-${idx}`"
              :key="`err-${rel.key}-${sub.key}-${idx}`"
              class="ocr-mapper-msg-error"
            >
              {{ msg }}
            </p>
            <p
              v-for="(warn, idx) in mapper.warnings.value[`${rel.key}.${sub.key}`] ?? []"
              :id="`warn-${idPrefix}-${domKey(`${rel.key}.${sub.key}`)}-${idx}`"
              :key="`warn-${rel.key}-${sub.key}-${idx}`"
              class="ocr-mapper-msg-warning"
            >
              {{ warn.message }}
            </p>
          </div>
        </div>

        <!-- HasMany repeatable rows -->
        <div
          v-else-if="rel.kind === 'has_many'"
          :ref="(el) => setFieldRef(rel.key, el)"
          tabindex="-1"
          class="ocr-mapper-hasmany"
        >
          <div
            v-for="(row, rIdx) in getHasManyRows(rel.key)"
            :key="`${rel.key}-row-${rIdx}`"
            class="ocr-surface-subtle ocr-mapper-row-card"
          >
            <div class="ocr-mapper-row-grid">
              <div v-for="sub in rel.fields ?? []" :key="`${rel.key}.${rIdx}.${sub.key}`">
                <label :for="`hm-${idPrefix}-${domKey(rel.key)}-${rIdx}-${domKey(sub.key)}`" class="ocr-label">
                  {{ sub.label }}
                  <span v-if="sub.required" class="ocr-mapper-req" aria-hidden="true">*</span>
                </label>
                <input
                  :id="`hm-${idPrefix}-${domKey(rel.key)}-${rIdx}-${domKey(sub.key)}`"
                  :ref="(el) => setFieldRef(`${rel.key}.${rIdx}.${sub.key}`, el)"
                  type="text"
                  class="ocr-input ocr-focus-ring"
                  :class="{
                    'ocr-input-error': (mapper.errors.value[`${rel.key}.${rIdx}.${sub.key}`]?.length ?? 0) > 0,
                    'ocr-input-warning':
                      (mapper.errors.value[`${rel.key}.${rIdx}.${sub.key}`]?.length ?? 0) === 0 &&
                      (mapper.warnings.value[`${rel.key}.${rIdx}.${sub.key}`]?.length ?? 0) > 0,
                  }"
                  :value="String(row[sub.key] ?? '')"
                  :aria-required="sub.required ? 'true' : undefined"
                  :aria-invalid="(mapper.errors.value[`${rel.key}.${rIdx}.${sub.key}`]?.length ?? 0) > 0 ? 'true' : undefined"
                  :aria-describedby="fieldDescribedBy(`${rel.key}.${rIdx}.${sub.key}`)"
                  @focus="focusFieldPath(`${rel.key}.${rIdx}.${sub.key}`)"
                  @input="updateHasManyCell(rel.key, rIdx, sub.key, $event)"
                />
                <p
                  v-for="(msg, idx) in mapper.errors.value[`${rel.key}.${rIdx}.${sub.key}`] ?? []"
                  :id="`err-${idPrefix}-${domKey(`${rel.key}.${rIdx}.${sub.key}`)}-${idx}`"
                  :key="`err-${rel.key}-${rIdx}-${sub.key}-${idx}`"
                  class="ocr-mapper-msg-error"
                >
                  {{ msg }}
                </p>
                <p
                  v-for="(warn, idx) in mapper.warnings.value[`${rel.key}.${rIdx}.${sub.key}`] ?? []"
                  :id="`warn-${idPrefix}-${domKey(`${rel.key}.${rIdx}.${sub.key}`)}-${idx}`"
                  :key="`warn-${rel.key}-${rIdx}-${sub.key}-${idx}`"
                  class="ocr-mapper-msg-warning"
                >
                  {{ warn.message }}
                </p>
              </div>
            </div>
            <button
              type="button"
              class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
              :aria-label="`Remove row ${rIdx + 1} from ${rel.label}`"
              @click="removeHasManyRow(rel.key, rIdx)"
            >
              Remove row
            </button>
          </div>

          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            @click="addHasManyRow(rel)"
          >
            Add {{ rel.label }} row
          </button>
        </div>

        <p
          v-for="(msg, idx) in mapper.errors.value[rel.key] ?? []"
          :id="`err-${idPrefix}-${domKey(rel.key)}-${idx}`"
          :key="`err-rel-${rel.key}-${idx}`"
          class="ocr-mapper-msg-error"
        >
          {{ msg }}
        </p>

        <p
          v-for="(warn, idx) in mapper.warnings.value[rel.key] ?? []"
          :id="`warn-${idPrefix}-${domKey(rel.key)}-${idx}`"
          :key="`warn-rel-${rel.key}-${idx}`"
          class="ocr-mapper-msg-warning"
        >
          {{ warn.message }}
        </p>
      </div>

      <!-- Computed values summary -->
      <div v-if="computedEntries.length > 0" class="ocr-panel-muted ocr-mapper-computed">
        <h4 class="ocr-mapper-rel-title">Computed values</h4>
        <dl class="ocr-mapper-computed-grid ocr-tabular">
          <div v-for="entry in computedEntries" :key="entry.key">
            <dt class="ocr-subtle">{{ entry.key }}</dt>
            <dd class="ocr-mono">{{ String(entry.value ?? '') }}</dd>
          </div>
        </dl>
      </div>
    </div>

    <!-- Action Bar -->
    <footer v-if="schema" class="ocr-mapper-footer">
      <button
        type="button"
        class="ocr-btn ocr-focus-ring"
        :disabled="mapper.isValidating.value"
        @click="handleValidate"
      >
        {{ mapper.isValidating.value ? 'Validating…' : 'Validate' }}
      </button>

      <button
        type="button"
        class="ocr-btn ocr-btn-primary ocr-focus-ring"
        :disabled="!canCommit"
        @click="handleCommit"
      >
        {{ mapper.isCommitting.value ? 'Committing…' : t.actions.commit }}
      </button>
    </footer>

    <!-- Undo Toast Bar -->
    <div
      v-if="mapper.undoToken.value"
      class="ocr-banner ocr-banner-info ocr-mapper-undo-toast"
      role="status"
      aria-live="polite"
    >
      <span>
        Saved {{ mapper.lastCommitResult.value?.model_summary ?? 'record' }}.
      </span>
      <button
        type="button"
        class="ocr-btn ocr-btn-sm ocr-focus-ring"
        :disabled="mapper.isUndoing.value"
        @click="handleUndo"
      >
        {{ mapper.isUndoing.value ? 'Undoing…' : t.actions.undo }}
      </button>
    </div>
    <p v-else-if="undoStatusMessage" class="ocr-banner ocr-banner-info ocr-mapper-undo-toast" role="status" aria-live="polite">
      {{ undoStatusMessage }}
    </p>
        </div>
        </div>
      </div>
    </Teleport>
  </section>
</template>

<style scoped>
.ocr-mapper {
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.ocr-mapper-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.875rem 1rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-mapper-title {
  margin: 0;
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 1rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-mapper-desc {
  margin: 0.25rem 0 0;
  font-size: 0.8125rem;
}

.ocr-mapper-loading,
.ocr-mapper-empty {
  padding: 1rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  font-size: 0.875rem;
}

.ocr-mapper-skel-row {
  height: 2.5rem;
  width: 100%;
}

.ocr-mapper-body {
  padding: 0.875rem 1rem;
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.ocr-mapper-banner-title {
  margin: 0;
  font-weight: 600;
}

.ocr-mapper-msg-list {
  margin: 0.25rem 0 0;
  padding-left: 1.125rem;
  font-size: 0.8125rem;
}

.ocr-mapper-error-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-mapper-warning-bar {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-mapper-ack-row {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-weight: 600;
  cursor: pointer;
}

.ocr-mapper-checkbox {
  width: 1rem;
  height: 1rem;
  accent-color: var(--ocr-accent);
}

.ocr-mapper-fields {
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
}

.ocr-mapper-field-card {
  padding: 0.625rem 0.75rem;
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.ocr-mapper-field-active {
  border-color: var(--ocr-accent);
  box-shadow: 0 0 0 2px var(--ocr-accent-soft);
}

.ocr-mapper-field-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.375rem;
}

.ocr-mapper-field-label {
  font-size: 0.8125rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-mapper-req {
  color: var(--ocr-error-fg);
  margin-left: 0.125rem;
}

.ocr-mapper-field-pills {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-mapper-diff {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
  font-size: 0.75rem;
}

.ocr-mapper-diff-old {
  text-decoration: line-through;
  color: var(--ocr-error-fg);
}

.ocr-mapper-diff-new {
  font-weight: 600;
  color: var(--ocr-confidence-high-fg);
}

.ocr-mapper-parsed {
  margin: 0;
  font-size: 0.75rem;
}

.ocr-mapper-msg-error {
  margin: 0;
  font-size: 0.75rem;
  color: var(--ocr-error-fg);
  font-weight: 500;
}

.ocr-mapper-msg-warning {
  margin: 0;
  font-size: 0.75rem;
  color: var(--ocr-warning-fg);
}

.ocr-mapper-relation,
.ocr-mapper-computed {
  padding: 0.75rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-mapper-rel-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-mapper-rel-title {
  margin: 0;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-mapper-selected-rels {
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
}

.ocr-mapper-selected-pill {
  gap: 0.25rem;
  padding-right: 0.25rem;
}

.ocr-mapper-pill-clear {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 1.5rem;
  min-height: 1.5rem;
  padding: 0;
  border: 0;
  border-radius: 9999px;
  background: transparent;
  color: inherit;
  font-size: 0.875rem;
  font-weight: 700;
  line-height: 1;
  cursor: pointer;
}

.ocr-mapper-pill-clear:hover {
  background-color: var(--ocr-surface);
}

.ocr-mapper-candidates {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
}

.ocr-mapper-cand-btn {
  gap: 0.5rem;
}

.ocr-mapper-nested-grid,
.ocr-mapper-row-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr));
  gap: 0.5rem;
}

.ocr-mapper-hasmany {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-mapper-row-card {
  padding: 0.625rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-mapper-computed-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(8rem, 1fr));
  gap: 0.5rem;
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-mapper-computed-grid dd {
  margin: 0.125rem 0 0;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-mapper-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 0.5rem;
  padding: 0.875rem 1rem;
  border-top: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-mapper-undo-toast {
  margin: 0 1rem 0.875rem;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-mapper-sheet-bar {
  display: flex;
  justify-content: flex-end;
  padding: 0.5rem 0.75rem;
  background-color: var(--ocr-surface-muted);
}

.ocr-mapper-inline {
  display: flex;
  flex-direction: column;
}

.ocr-mapper-header-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-mapper-draft-banner {
  margin: 0.625rem 0.875rem 0;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}
</style>
