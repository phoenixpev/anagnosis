/**
 * Headless model-mapping, click-to-bind provenance, native Precognition dry-run
 * validation (via `@inertiajs/vue3 ^2.3` HTTP headers), commit, and undo composable.
 *
 * Zero dependency on deprecated `laravel-precognition-vue-inertia`.
 */

import {
  computed,
  getCurrentScope,
  onScopeDispose,
  readonly,
  ref,
  shallowRef,
  toValue,
  watch,
} from 'vue';
import type { ComputedRef, DeepReadonly, MaybeRef, Ref } from 'vue';
import type {
  BoundingBox,
  MapperDraftPayload,
  OcrTargetSchema,
  OcrWord,
  ParsedFieldValue,
  ProvenanceEntry,
  ProvenanceSource,
  RelationCandidate,
  ResolvedRelationResult,
  TargetCommitRequest,
  TargetCommitResponse,
  TargetSoftWarning,
  TargetValidationRequest,
  TargetValidationResponse,
  UndoCommitResponse,
} from '../types';
import {
  DEFAULT_OCR_PREFIX,
  isAbortError,
  joinOcrUrl,
  OcrApiError,
  ocrFetchJson,
} from '../utils/http';
import { getDefaultDraftStore } from '../utils/indexedDbDrafts';
import type { DraftStore } from '../utils/indexedDbDrafts';

export type BindMode = 'replace' | 'append' | 'sum';

export interface BindableBoxInput {
  text: string;
  bbox: BoundingBox | null;
  confidence?: number | null;
  page?: number;
  source?: ProvenanceSource;
  template_version?: number | null;
}

export interface UseOcrMapperOptions {
  prefix?: string;
  scanId?: MaybeRef<string | null>;
  existingModelId?: MaybeRef<string | number | null>;
  autosave?: boolean;
  autosaveDebounceMs?: number;
  draftStore?: DraftStore;
  initialValues?: Record<string, unknown>;
}

export interface SetValuesOptions {
  persistDraft?: boolean;
}

export interface ResetMapperOptions {
  clearSavedDraft?: boolean;
}

export interface UseOcrMapperReturn {
  schema: DeepReadonly<Ref<OcrTargetSchema | null>>;
  values: DeepReadonly<Ref<Record<string, unknown>>>;
  parsedValues: DeepReadonly<Ref<Record<string, ParsedFieldValue>>>;
  computedValues: DeepReadonly<Ref<Record<string, unknown>>>;
  resolvedRelations: DeepReadonly<Ref<Record<string, ResolvedRelationResult>>>;
  errors: DeepReadonly<Ref<Record<string, string[]>>>;
  warnings: DeepReadonly<Ref<Record<string, TargetSoftWarning[]>>>;
  provenance: DeepReadonly<Ref<Record<string, ProvenanceEntry>>>;
  activeFieldPath: Readonly<Ref<string | null>>;
  isLoadingSchema: Readonly<Ref<boolean>>;
  isValidating: Readonly<Ref<boolean>>;
  isCommitting: Readonly<Ref<boolean>>;
  isUndoing: Readonly<Ref<boolean>>;
  undoToken: Readonly<Ref<string | null>>;
  undoExpiresAt: Readonly<Ref<string | null>>;
  lastCommitResult: DeepReadonly<Ref<TargetCommitResponse | null>>;
  requiresWarningAcknowledgement: Readonly<Ref<boolean>>;
  hasDraft: Readonly<Ref<boolean>>;
  draftUpdatedAt: Readonly<Ref<string | null>>;
  error: Readonly<Ref<string | null>>;
  hasErrors: ComputedRef<boolean>;
  hasWarnings: ComputedRef<boolean>;
  loadSchema: (overrideTargetKey?: string) => Promise<OcrTargetSchema | null>;
  setActiveField: (fieldPath: string | null) => void;
  setFieldValue: (fieldPath: string, value: unknown, markVerified?: boolean) => void;
  setValues: (nextValues: Record<string, unknown>, setOptions?: SetValuesOptions) => void;
  bindBoxToField: (
    fieldPath: string,
    wordOrBbox: OcrWord | BindableBoxInput,
    mode?: BindMode,
    page?: number,
  ) => void;
  validateField: (fieldPath: string) => Promise<TargetValidationResponse | null>;
  validateAll: () => Promise<TargetValidationResponse | null>;
  commit: (
    acknowledgeWarnings?: boolean,
    opts?: {
      sourceScanIds?: string[];
      idempotencyKey?: string | null;
      duplicateResolution?: null | 'update_existing' | 'skip';
    },
  ) => Promise<TargetCommitResponse | null>;
  undoCommit: () => Promise<UndoCommitResponse | null>;
  searchRelation: (relationKey: string, query: string) => Promise<RelationCandidate[]>;
  saveDraftNow: () => Promise<void>;
  restoreDraft: () => Promise<boolean>;
  clearDraft: () => Promise<void>;
  reset: (resetOptions?: ResetMapperOptions) => void;
}

const FORBIDDEN_PATH_SEGMENTS = new Set(['__proto__', 'constructor', 'prototype']);

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isArrayIndexSegment(segment: string): boolean {
  return /^(0|[1-9]\d*)$/.test(segment);
}

function splitPath(path: string): string[] {
  return path
    .split('.')
    .map((segment) => segment.trim())
    .filter((segment) => segment.length > 0 && !FORBIDDEN_PATH_SEGMENTS.has(segment));
}

function getAtPath(source: Record<string, unknown>, path: string): unknown {
  const segments = splitPath(path);
  let cursor: unknown = source;

  for (const segment of segments) {
    if (Array.isArray(cursor) && isArrayIndexSegment(segment)) {
      cursor = cursor[Number(segment)];
    } else if (isPlainRecord(cursor)) {
      cursor = cursor[segment];
    } else {
      return undefined;
    }
  }

  return cursor;
}

function setAtSegments(
  node: unknown,
  segments: readonly string[],
  index: number,
  value: unknown,
): unknown {
  const segment = segments[index];
  if (segment === undefined) {
    return value;
  }

  const isLeaf = index === segments.length - 1;
  const nextSegment = segments[index + 1];
  const shouldBeArray = Array.isArray(node) || isArrayIndexSegment(segment);

  if (shouldBeArray && isArrayIndexSegment(segment)) {
    const arr = Array.isArray(node) ? [...node] : [];
    const numericIdx = Number(segment);
    if (isLeaf) {
      arr[numericIdx] = value;
    } else {
      const existing = arr[numericIdx];
      const nextContainer =
        existing !== undefined && existing !== null
          ? existing
          : nextSegment !== undefined && isArrayIndexSegment(nextSegment)
            ? []
            : {};
      arr[numericIdx] = setAtSegments(nextContainer, segments, index + 1, value);
    }
    return arr;
  }

  const obj: Record<string, unknown> = isPlainRecord(node) ? { ...node } : {};
  if (isLeaf) {
    obj[segment] = value;
  } else {
    const existing = obj[segment];
    const nextContainer =
      existing !== undefined && existing !== null
        ? existing
        : nextSegment !== undefined && isArrayIndexSegment(nextSegment)
          ? []
          : {};
    obj[segment] = setAtSegments(nextContainer, segments, index + 1, value);
  }
  return obj;
}

function setAtPath(
  source: Record<string, unknown>,
  path: string,
  value: unknown,
): Record<string, unknown> {
  const segments = splitPath(path);
  if (segments.length === 0) {
    return source;
  }

  const updated = setAtSegments(source, segments, 0, value);
  return isPlainRecord(updated) ? updated : source;
}

function parseNumericAmount(raw: unknown): { value: number; decimals: number } | null {
  if (typeof raw === 'number' && Number.isFinite(raw)) {
    const str = String(raw);
    const dot = str.indexOf('.');
    return { value: raw, decimals: dot === -1 ? 0 : str.length - dot - 1 };
  }

  if (typeof raw !== 'string') {
    return null;
  }

  // Strip currency symbols and whitespace, keeping digits, separators, and leading sign.
  let cleaned = raw.trim().replace(/[^0-9,.\-+]/g, '');
  if (cleaned.length === 0) {
    return null;
  }

  const lastComma = cleaned.lastIndexOf(',');
  const lastDot = cleaned.lastIndexOf('.');

  if (lastComma !== -1 && lastDot !== -1) {
    if (lastComma > lastDot) {
      cleaned = cleaned.replace(/\./g, '').replace(',', '.');
    } else {
      cleaned = cleaned.replace(/,/g, '');
    }
  } else if (lastComma !== -1) {
    const fractionalLen = cleaned.length - lastComma - 1;
    cleaned = fractionalLen === 2 ? cleaned.replace(',', '.') : cleaned.replace(/,/g, '');
  }

  const numeric = Number.parseFloat(cleaned);
  if (!Number.isFinite(numeric)) {
    return null;
  }

  const dotIndex = cleaned.indexOf('.');
  const decimals = dotIndex === -1 ? 0 : Math.min(4, cleaned.length - dotIndex - 1);

  return { value: numeric, decimals };
}

function normalizeRelationCandidatesPayload(payload: unknown): RelationCandidate[] {
  if (Array.isArray(payload)) {
    return payload as RelationCandidate[];
  }

  if (isPlainRecord(payload) && Array.isArray(payload['candidates'])) {
    return payload['candidates'] as RelationCandidate[];
  }

  if (isPlainRecord(payload) && Array.isArray(payload['data'])) {
    return payload['data'] as RelationCandidate[];
  }

  return [];
}

export function useOcrMapper(
  targetKey: MaybeRef<string>,
  options: UseOcrMapperOptions = {},
): UseOcrMapperReturn {
  const prefix = options.prefix ?? DEFAULT_OCR_PREFIX;

  const schema = shallowRef<OcrTargetSchema | null>(null);
  const values = ref<Record<string, unknown>>(
    options.initialValues !== undefined ? { ...options.initialValues } : {},
  );
  const parsedValues = ref<Record<string, ParsedFieldValue>>({});
  const computedValues = ref<Record<string, unknown>>({});
  const resolvedRelations = ref<Record<string, ResolvedRelationResult>>({});
  const errors = ref<Record<string, string[]>>({});
  const warnings = ref<Record<string, TargetSoftWarning[]>>({});
  const provenance = ref<Record<string, ProvenanceEntry>>({});
  const activeFieldPath = shallowRef<string | null>(null);
  const isLoadingSchema = shallowRef<boolean>(false);
  const isValidating = shallowRef<boolean>(false);
  const isCommitting = shallowRef<boolean>(false);
  const isUndoing = shallowRef<boolean>(false);
  const undoToken = shallowRef<string | null>(null);
  const undoExpiresAt = shallowRef<string | null>(null);
  const lastCommitResult = shallowRef<TargetCommitResponse | null>(null);
  const requiresWarningAcknowledgement = shallowRef<boolean>(false);
  const hasDraft = shallowRef<boolean>(false);
  const draftUpdatedAt = shallowRef<string | null>(null);
  const error = shallowRef<string | null>(null);

  const autosaveEnabled = options.autosave === true;
  const autosaveDebounceMs = Math.max(0, options.autosaveDebounceMs ?? 300);
  const draftStore: DraftStore | null = autosaveEnabled
    ? (options.draftStore ?? getDefaultDraftStore())
    : null;
  let draftTimer: ReturnType<typeof setTimeout> | null = null;
  let draftCheckSeq = 0;
  let draftSaveSeq = 0;
  let draftRestoreSeq = 0;
  let activeDraftKey: string | null = null;

  const getDraftKey = (): string | null => {
    const resolvedKey = toValue(targetKey);
    if (!resolvedKey) {
      return null;
    }
    const scanPart = toValue(options.scanId) ?? 'new';
    return `ocr_mapper_draft:${resolvedKey}:${scanPart}`;
  };

  const cancelDraftTimer = (): void => {
    if (draftTimer !== null) {
      clearTimeout(draftTimer);
      draftTimer = null;
    }
  };

  const saveDraftNow = async (): Promise<void> => {
    if (!autosaveEnabled || draftStore === null) {
      return;
    }
    cancelDraftTimer();
    const key = getDraftKey();
    if (key === null) {
      return;
    }
    const seq = ++draftSaveSeq;
    const updatedAt = new Date().toISOString();
    const payload: MapperDraftPayload = {
      key,
      target_key: toValue(targetKey),
      scan_id: toValue(options.scanId) ?? null,
      values: { ...values.value },
      provenance: { ...provenance.value },
      field_confidences: { ...fieldConfidences.value },
      manually_verified_fields: Array.from(manuallyVerifiedFields.value),
      updated_at: updatedAt,
    };
    await draftStore.set(key, payload);
    if (seq !== draftSaveSeq || getDraftKey() !== key) {
      return;
    }
    activeDraftKey = key;
    hasDraft.value = true;
    draftUpdatedAt.value = updatedAt;
  };

  const scheduleDraftSave = (): void => {
    if (!autosaveEnabled || draftStore === null) {
      return;
    }
    cancelDraftTimer();
    draftTimer = setTimeout(() => {
      draftTimer = null;
      void saveDraftNow();
    }, autosaveDebounceMs);
  };

  const checkExistingDraft = async (): Promise<void> => {
    if (!autosaveEnabled || draftStore === null) {
      return;
    }
    const key = getDraftKey();
    if (key === null) {
      hasDraft.value = false;
      draftUpdatedAt.value = null;
      return;
    }
    const seq = ++draftCheckSeq;
    try {
      const existing = await draftStore.get<MapperDraftPayload>(key);
      if (seq !== draftCheckSeq || getDraftKey() !== key) {
        return;
      }
      if (existing !== null && isPlainRecord(existing.values)) {
        activeDraftKey = key;
        hasDraft.value = true;
        draftUpdatedAt.value = typeof existing.updated_at === 'string' ? existing.updated_at : null;
      } else {
        activeDraftKey = key;
        hasDraft.value = false;
        draftUpdatedAt.value = null;
      }
    } catch {
      if (seq === draftCheckSeq) {
        hasDraft.value = false;
        draftUpdatedAt.value = null;
      }
    }
  };

  const restoreDraft = async (): Promise<boolean> => {
    if (draftStore === null) {
      return false;
    }
    const key = getDraftKey();
    if (key === null) {
      return false;
    }
    const seq = ++draftRestoreSeq;
    try {
      const existing = await draftStore.get<MapperDraftPayload>(key);
      if (seq !== draftRestoreSeq || getDraftKey() !== key) {
        return false;
      }
      if (existing === null || !isPlainRecord(existing.values)) {
        activeDraftKey = key;
        hasDraft.value = false;
        draftUpdatedAt.value = null;
        return false;
      }
      values.value = { ...existing.values };
      provenance.value = isPlainRecord(existing.provenance) ? { ...existing.provenance } : {};
      fieldConfidences.value = isPlainRecord(existing.field_confidences)
        ? { ...existing.field_confidences }
        : {};
      manuallyVerifiedFields.value = new Set(
        Array.isArray(existing.manually_verified_fields)
          ? existing.manually_verified_fields.filter((f): f is string => typeof f === 'string')
          : [],
      );
      parsedValues.value = {};
      activeDraftKey = key;
      hasDraft.value = true;
      draftUpdatedAt.value = typeof existing.updated_at === 'string' ? existing.updated_at : null;
      return true;
    } catch {
      return false;
    }
  };

  const clearDraft = async (overrideKey?: string | null): Promise<void> => {
    cancelDraftTimer();
    draftCheckSeq += 1;
    draftSaveSeq += 1;
    draftRestoreSeq += 1;
    hasDraft.value = false;
    draftUpdatedAt.value = null;
    if (draftStore === null) {
      return;
    }
    const key = overrideKey !== undefined ? overrideKey : (activeDraftKey ?? getDraftKey());
    if (key !== null) {
      if (key === activeDraftKey) {
        activeDraftKey = null;
      }
      await draftStore.delete(key);
    }
  };

  if (autosaveEnabled) {
    watch(
      () => [toValue(targetKey), toValue(options.scanId)] as const,
      () => {
        void checkExistingDraft();
      },
      { immediate: true },
    );
  }

  const manuallyVerifiedFields = ref<Set<string>>(new Set());
  const fieldConfidences = ref<Record<string, number>>({});

  const hasErrors = computed(() => Object.keys(errors.value).length > 0);
  const hasWarnings = computed(() => Object.keys(warnings.value).length > 0);

  const relationControllers = new Map<string, AbortController>();
  let validationController: AbortController | null = null;
  let commitController: AbortController | null = null;
  let undoController: AbortController | null = null;
  let schemaController: AbortController | null = null;

  const abortAll = (): void => {
    schemaController?.abort();
    schemaController = null;
    validationController?.abort();
    validationController = null;
    commitController?.abort();
    commitController = null;
    undoController?.abort();
    undoController = null;
    for (const controller of relationControllers.values()) {
      controller.abort();
    }
    relationControllers.clear();
  };

  const buildValidationPayload = (): TargetValidationRequest => ({
    scan_id: toValue(options.scanId) ?? null,
    existing_model_id: toValue(options.existingModelId) ?? null,
    values: { ...values.value },
    field_confidences: { ...fieldConfidences.value },
    manually_verified_fields: Array.from(manuallyVerifiedFields.value),
  });

  const loadSchema = async (overrideTargetKey?: string): Promise<OcrTargetSchema | null> => {
    const resolvedKey = overrideTargetKey ?? toValue(targetKey);
    if (!resolvedKey) {
      return null;
    }

    schemaController?.abort();
    const controller = new AbortController();
    schemaController = controller;
    isLoadingSchema.value = true;
    error.value = null;

    try {
      const { data } = await ocrFetchJson<OcrTargetSchema>(
        joinOcrUrl(prefix, `/targets/${encodeURIComponent(resolvedKey)}/schema`),
        { method: 'GET', signal: controller.signal },
      );
      schema.value = data;
      return data;
    } catch (cause) {
      if (isAbortError(cause)) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to load target schema.';
      return null;
    } finally {
      if (schemaController === controller) {
        schemaController = null;
        isLoadingSchema.value = false;
      }
    }
  };

  const setActiveField = (fieldPath: string | null): void => {
    activeFieldPath.value = fieldPath;
  };

  const invalidateParsedValue = (fieldPath: string): void => {
    if (fieldPath in parsedValues.value) {
      const nextParsed = { ...parsedValues.value };
      delete nextParsed[fieldPath];
      parsedValues.value = nextParsed;
    }
  };

  const setFieldValue = (fieldPath: string, value: unknown, markVerified = true): void => {
    values.value = setAtPath(values.value, fieldPath, value);
    invalidateParsedValue(fieldPath);

    if (markVerified) {
      const nextVerified = new Set(manuallyVerifiedFields.value);
      nextVerified.add(fieldPath);
      manuallyVerifiedFields.value = nextVerified;

      provenance.value = {
        ...provenance.value,
        [fieldPath]: {
          page: provenance.value[fieldPath]?.page ?? 1,
          bbox: provenance.value[fieldPath]?.bbox ?? null,
          raw_text: typeof value === 'string' ? value : String(value ?? ''),
          confidence: provenance.value[fieldPath]?.confidence ?? null,
          source: 'manual',
          template_version: provenance.value[fieldPath]?.template_version ?? null,
        },
      };
    }
    scheduleDraftSave();
  };

  const setValues = (
    nextValues: Record<string, unknown>,
    setOptions: SetValuesOptions = {},
  ): void => {
    values.value = { ...nextValues };
    parsedValues.value = {};
    if (setOptions.persistDraft !== false) {
      scheduleDraftSave();
    }
  };

  const bindBoxToField = (
    fieldPath: string,
    wordOrBbox: OcrWord | BindableBoxInput,
    mode: BindMode = 'replace',
    page = 1,
  ): void => {
    const incomingText = wordOrBbox.text.trim();
    const currentValue = getAtPath(values.value, fieldPath);
    let nextValue: string;

    if (mode === 'append') {
      const existingStr = typeof currentValue === 'string' ? currentValue.trim() : '';
      nextValue = existingStr.length > 0 ? `${existingStr} ${incomingText}` : incomingText;
    } else if (mode === 'sum') {
      const currentNum = parseNumericAmount(currentValue);
      const incomingNum = parseNumericAmount(incomingText);
      if (incomingNum !== null) {
        const total = (currentNum?.value ?? 0) + incomingNum.value;
        const decimals = Math.max(currentNum?.decimals ?? 0, incomingNum.decimals);
        nextValue = decimals > 0 ? total.toFixed(decimals) : String(total);
      } else {
        nextValue = incomingText;
      }
    } else {
      nextValue = incomingText;
    }

    values.value = setAtPath(values.value, fieldPath, nextValue);

    const entryPage = 'page' in wordOrBbox && typeof wordOrBbox.page === 'number'
      ? wordOrBbox.page
      : page;
    const confidence = wordOrBbox.confidence ?? null;
    const source: ProvenanceSource =
      'source' in wordOrBbox && wordOrBbox.source !== undefined ? wordOrBbox.source : 'ocr';
    const templateVersion =
      'template_version' in wordOrBbox ? (wordOrBbox.template_version ?? null) : null;

    if (typeof confidence === 'number' && Number.isFinite(confidence)) {
      fieldConfidences.value = {
        ...fieldConfidences.value,
        [fieldPath]: confidence,
      };
    }

    provenance.value = {
      ...provenance.value,
      [fieldPath]: {
        page: entryPage,
        bbox: wordOrBbox.bbox === null ? null : { ...wordOrBbox.bbox },
        raw_text: incomingText,
        confidence,
        source,
        template_version: templateVersion,
      },
    };
    scheduleDraftSave();
  };

  const validateField = async (fieldPath: string): Promise<TargetValidationResponse | null> => {
    const resolvedKey = toValue(targetKey);
    if (!resolvedKey) {
      return null;
    }

    validationController?.abort();
    const controller = new AbortController();
    validationController = controller;
    isValidating.value = true;
    error.value = null;

    try {
      const { data } = await ocrFetchJson<TargetValidationResponse>(
        joinOcrUrl(prefix, `/targets/${encodeURIComponent(resolvedKey)}/validate`),
        {
          method: 'POST',
          signal: controller.signal,
          allowedStatuses: [200, 422],
          headers: {
            Precognition: 'true',
            'Precognition-Validate-Only': fieldPath,
          },
          body: JSON.stringify(buildValidationPayload()),
        },
      );

      const safeErrors: Record<string, string[]> = isPlainRecord(data?.errors) ? data.errors : {};
      const safeWarnings: Record<string, TargetSoftWarning[]> = isPlainRecord(data?.warnings)
        ? data.warnings
        : {};
      const safeParsed: Record<string, ParsedFieldValue> = isPlainRecord(data?.parsed_values)
        ? data.parsed_values
        : {};
      const safeComputed: Record<string, unknown> = isPlainRecord(data?.computed_values)
        ? data.computed_values
        : {};
      const safeRelations: Record<string, ResolvedRelationResult> = isPlainRecord(
        data?.resolved_relations,
      )
        ? data.resolved_relations
        : {};

      const nextErrors: Record<string, string[]> = { ...errors.value };
      const fieldErrors = safeErrors[fieldPath];
      if (Array.isArray(fieldErrors) && fieldErrors.length > 0) {
        nextErrors[fieldPath] = fieldErrors;
      } else {
        delete nextErrors[fieldPath];
      }
      errors.value = nextErrors;

      const nextWarnings: Record<string, TargetSoftWarning[]> = { ...warnings.value };
      const fieldWarnings = safeWarnings[fieldPath];
      if (Array.isArray(fieldWarnings) && fieldWarnings.length > 0) {
        nextWarnings[fieldPath] = fieldWarnings;
      } else {
        delete nextWarnings[fieldPath];
      }
      warnings.value = nextWarnings;

      const fieldParsed = safeParsed[fieldPath];
      if (fieldParsed !== undefined) {
        parsedValues.value = {
          ...parsedValues.value,
          [fieldPath]: fieldParsed,
        };
      }

      if (Object.keys(safeComputed).length > 0) {
        computedValues.value = {
          ...computedValues.value,
          ...safeComputed,
        };
      }

      if (Object.keys(safeRelations).length > 0) {
        resolvedRelations.value = {
          ...resolvedRelations.value,
          ...safeRelations,
        };
      }

      requiresWarningAcknowledgement.value = Object.keys(nextWarnings).length > 0;
      return data;
    } catch (cause) {
      if (isAbortError(cause)) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Field validation failed.';
      return null;
    } finally {
      if (validationController === controller) {
        validationController = null;
        isValidating.value = false;
      }
    }
  };

  const validateAll = async (): Promise<TargetValidationResponse | null> => {
    const resolvedKey = toValue(targetKey);
    if (!resolvedKey) {
      return null;
    }

    validationController?.abort();
    const controller = new AbortController();
    validationController = controller;
    isValidating.value = true;
    error.value = null;

    try {
      const { data } = await ocrFetchJson<TargetValidationResponse>(
        joinOcrUrl(prefix, `/targets/${encodeURIComponent(resolvedKey)}/validate`),
        {
          method: 'POST',
          signal: controller.signal,
          allowedStatuses: [200, 422],
          headers: {
            Precognition: 'true',
          },
          body: JSON.stringify(buildValidationPayload()),
        },
      );

      const safeErrors: Record<string, string[]> = isPlainRecord(data?.errors) ? data.errors : {};
      const safeWarnings: Record<string, TargetSoftWarning[]> = isPlainRecord(data?.warnings)
        ? data.warnings
        : {};
      const safeParsed: Record<string, ParsedFieldValue> = isPlainRecord(data?.parsed_values)
        ? data.parsed_values
        : {};
      const safeComputed: Record<string, unknown> = isPlainRecord(data?.computed_values)
        ? data.computed_values
        : {};
      const safeRelations: Record<string, ResolvedRelationResult> = isPlainRecord(
        data?.resolved_relations,
      )
        ? data.resolved_relations
        : {};

      parsedValues.value = { ...safeParsed };
      computedValues.value = { ...safeComputed };
      resolvedRelations.value = { ...safeRelations };
      errors.value = { ...safeErrors };
      warnings.value = { ...safeWarnings };
      requiresWarningAcknowledgement.value = Boolean(data?.requires_warning_acknowledgement);

      return data;
    } catch (cause) {
      if (isAbortError(cause)) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Validation failed.';
      return null;
    } finally {
      if (validationController === controller) {
        validationController = null;
        isValidating.value = false;
      }
    }
  };

  const commit = async (
    acknowledgeWarnings = false,
    opts: {
      sourceScanIds?: string[];
      idempotencyKey?: string | null;
      duplicateResolution?: null | 'update_existing' | 'skip';
    } = {},
  ): Promise<TargetCommitResponse | null> => {
    const resolvedKey = toValue(targetKey);
    if (!resolvedKey) {
      error.value = 'No target key configured for commit.';
      return null;
    }

    commitController?.abort();
    const controller = new AbortController();
    commitController = controller;
    isCommitting.value = true;
    error.value = null;

    const existingId = toValue(options.existingModelId);
    const activeScanId = toValue(options.scanId);
    const path =
      existingId !== null && existingId !== undefined && String(existingId) !== ''
        ? `/targets/${encodeURIComponent(resolvedKey)}/${encodeURIComponent(String(existingId))}/commit`
        : `/targets/${encodeURIComponent(resolvedKey)}/commit`;

    const requestBody: TargetCommitRequest = {
      ...buildValidationPayload(),
      acknowledge_warnings: acknowledgeWarnings,
      provenance: { ...provenance.value },
      source_scan_ids:
        opts.sourceScanIds !== undefined
          ? [...opts.sourceScanIds]
          : activeScanId
            ? [activeScanId]
            : [],
      idempotency_key: opts.idempotencyKey ?? null,
      duplicate_resolution: opts.duplicateResolution ?? null,
    };

    try {
      const { data } = await ocrFetchJson<TargetCommitResponse>(joinOcrUrl(prefix, path), {
        method: 'POST',
        signal: controller.signal,
        body: JSON.stringify(requestBody),
      });

      lastCommitResult.value = data;
      undoToken.value = data.undo_token;
      undoExpiresAt.value = data.undo_expires_at;
      errors.value = {};
      requiresWarningAcknowledgement.value = false;
      if (autosaveEnabled) {
        void clearDraft();
      }

      return data;
    } catch (cause) {
      if (isAbortError(cause)) {
        return null;
      }

      if (cause instanceof OcrApiError) {
        if (cause.payload?.errors !== undefined) {
          errors.value = { ...cause.payload.errors };
        }
        if (cause.payload?.warnings !== undefined) {
          warnings.value = { ...cause.payload.warnings };
          requiresWarningAcknowledgement.value = true;
        }
        error.value = cause.message;
        return null;
      }

      error.value = cause instanceof Error ? cause.message : 'Commit failed.';
      return null;
    } finally {
      if (commitController === controller) {
        commitController = null;
        isCommitting.value = false;
      }
    }
  };

  const undoCommit = async (): Promise<UndoCommitResponse | null> => {
    const token = undoToken.value;
    if (!token || isUndoing.value) {
      return null;
    }

    undoController?.abort();
    const controller = new AbortController();
    undoController = controller;
    isUndoing.value = true;
    error.value = null;

    try {
      const { data } = await ocrFetchJson<UndoCommitResponse>(
        joinOcrUrl(prefix, `/commits/${encodeURIComponent(token)}/undo`),
        { method: 'POST', signal: controller.signal },
      );

      undoToken.value = null;
      undoExpiresAt.value = null;
      lastCommitResult.value = null;
      return data;
    } catch (cause) {
      if (isAbortError(cause)) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Undo commit failed.';
      return null;
    } finally {
      if (undoController === controller) {
        undoController = null;
        isUndoing.value = false;
      }
    }
  };

  const searchRelation = async (
    relationKey: string,
    query: string,
  ): Promise<RelationCandidate[]> => {
    const resolvedKey = toValue(targetKey);
    if (!resolvedKey) {
      return [];
    }

    const previous = relationControllers.get(relationKey);
    previous?.abort();

    const controller = new AbortController();
    relationControllers.set(relationKey, controller);

    try {
      const url = `${joinOcrUrl(
        prefix,
        `/targets/${encodeURIComponent(resolvedKey)}/relations/${encodeURIComponent(relationKey)}/search`,
      )}?q=${encodeURIComponent(query)}`;

      const { data } = await ocrFetchJson<unknown>(url, {
        method: 'GET',
        signal: controller.signal,
      });

      const candidates = normalizeRelationCandidatesPayload(data);
      const currentRelation = resolvedRelations.value[relationKey];

      resolvedRelations.value = {
        ...resolvedRelations.value,
        [relationKey]: {
          selected_id: currentRelation?.selected_id ?? null,
          selected_ids: currentRelation?.selected_ids,
          candidates,
          allow_create: currentRelation?.allow_create,
        },
      };

      return candidates;
    } catch (cause) {
      if (isAbortError(cause)) {
        return [];
      }
      error.value = cause instanceof Error ? cause.message : 'Relation search failed.';
      return [];
    } finally {
      if (relationControllers.get(relationKey) === controller) {
        relationControllers.delete(relationKey);
      }
    }
  };

  const reset = (resetOptions: ResetMapperOptions = {}): void => {
    abortAll();
    draftSaveSeq += 1;
    draftRestoreSeq += 1;
    if (resetOptions.clearSavedDraft === true && autosaveEnabled) {
      void clearDraft();
    } else {
      cancelDraftTimer();
      if (activeDraftKey !== null && activeDraftKey !== getDraftKey()) {
        activeDraftKey = null;
        hasDraft.value = false;
        draftUpdatedAt.value = null;
      }
    }
    isLoadingSchema.value = false;
    isValidating.value = false;
    isCommitting.value = false;
    isUndoing.value = false;
    values.value = {};
    parsedValues.value = {};
    computedValues.value = {};
    resolvedRelations.value = {};
    errors.value = {};
    warnings.value = {};
    provenance.value = {};
    fieldConfidences.value = {};
    manuallyVerifiedFields.value = new Set();
    activeFieldPath.value = null;
    undoToken.value = null;
    undoExpiresAt.value = null;
    lastCommitResult.value = null;
    requiresWarningAcknowledgement.value = false;
    error.value = null;
  };

  if (getCurrentScope()) {
    onScopeDispose(() => {
      draftCheckSeq += 1;
      draftSaveSeq += 1;
      draftRestoreSeq += 1;
      cancelDraftTimer();
      abortAll();
    });
  }

  return {
    schema: readonly(schema),
    values: readonly(values),
    parsedValues: readonly(parsedValues),
    computedValues: readonly(computedValues),
    resolvedRelations: readonly(resolvedRelations),
    errors: readonly(errors),
    warnings: readonly(warnings),
    provenance: readonly(provenance),
    activeFieldPath: readonly(activeFieldPath),
    isLoadingSchema: readonly(isLoadingSchema),
    isValidating: readonly(isValidating),
    isCommitting: readonly(isCommitting),
    isUndoing: readonly(isUndoing),
    undoToken: readonly(undoToken),
    undoExpiresAt: readonly(undoExpiresAt),
    lastCommitResult: readonly(lastCommitResult),
    requiresWarningAcknowledgement: readonly(requiresWarningAcknowledgement),
    hasDraft: readonly(hasDraft),
    draftUpdatedAt: readonly(draftUpdatedAt),
    error: readonly(error),
    hasErrors,
    hasWarnings,
    loadSchema,
    setActiveField,
    setFieldValue,
    setValues,
    bindBoxToField,
    validateField,
    validateAll,
    commit,
    undoCommit,
    searchRelation,
    saveDraftNow,
    restoreDraft,
    clearDraft,
    reset,
  };
}
