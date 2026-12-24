<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, shallowRef, useId, useTemplateRef, watch } from 'vue';
import {
  checkRegexSafety,
  useOcrTemplateBuilder,
} from '../composables/useOcrTemplateBuilder';
import type {
  BoundingBox,
  DriftSuggestedPatch,
  ExtractionStrategy,
  OcrProfile,
  OcrTargetSchema,
  OcrTemplateData,
  OcrTemplateVariantData,
  OcrTemplateZone,
  OcrWord,
  Point2D,
  ScanResponse,
  TemplateDriftReport,
  TemplateMode,
  TemplateSimulationReport,
  TransformType,
  ZoneDirection,
  ZoneTransform,
  ZoneType,
} from '../types';
import { clamp, clampBbox } from '../utils/geometry';
import { DEFAULT_OCR_PREFIX } from '../utils/http';
import { formatTranslation, resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

type ActiveZoneType =
  | 'anchor'
  | 'negative_anchor'
  | 'field'
  | 'repeating_group'
  | 'redaction'
  | 'margin_mask';

const {
  scan,
  template = null,
  targetSchema = null,
  variants = [],
  driftReport = null,
  aiEnabled = false,
  isDraftingAi = false,
  prefix = DEFAULT_OCR_PREFIX,
  translations = null,
} = defineProps<{
  scan: ScanResponse | null;
  template?: OcrTemplateData | null;
  targetSchema?: OcrTargetSchema | null;
  variants?: readonly OcrTemplateVariantData[];
  driftReport?: TemplateDriftReport | null;
  aiEnabled?: boolean;
  isDraftingAi?: boolean;
  prefix?: string;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  saved: [template: OcrTemplateData];
  simulated: [report: TemplateSimulationReport];
  'create-variant': [label: string];
  'delete-variant': [variantId: string];
  'apply-drift-patch': [patch: DriftSuggestedPatch];
  'ai-draft': [];
}>();

const stageRef = useTemplateRef<HTMLElement>('stageEl');
const packInputRef = useTemplateRef<HTMLInputElement>('packInputEl');
const variantInputRef = useTemplateRef<HTMLInputElement>('variantInputEl');
const variantsHeadingRef = useTemplateRef<HTMLHeadingElement>('variantsHeadingEl');
const zoneHitRefs = new Map<string, HTMLButtonElement>();
const zoneListSelectRefs = new Map<string, HTMLButtonElement>();
const variantDeleteRefs = new Map<string, HTMLButtonElement>();
let pendingDeletedVariant: { id: string; nextId: string | null } | null = null;

const nameId = useId();
const slugId = useId();
const profileId = useId();
const modeId = useId();
const targetKeyId = useId();
const zoneLabelId = useId();
const zoneTypeId = useId();
const zoneKeyId = useId();
const zoneTargetId = useId();
const zonePageId = useId();
const zoneStrategyId = useId();
const zoneAnchorTextId = useId();
const zoneDirectionId = useId();
const zoneRegexId = useId();
const zoneTextId = useId();
const zoneXId = useId();
const zoneYId = useId();
const zoneWId = useId();
const zoneHId = useId();
const packImportId = useId();
const packImportDrawerId = useId();
const regexErrorId = useId();
const zoneHintId = useId();
const resizeHintId = useId();
const variantLabelId = useId();
const variantHintId = useId();

const t = computed(() => resolveTranslations(translations));

const activePage = shallowRef<number>(1);
const drawTool = shallowRef<ActiveZoneType>('field');
const draftRect = shallowRef<BoundingBox | null>(null);
const naturalImageDims = shallowRef<{ w: number; h: number } | null>(null);
const packImportOpen = shallowRef<boolean>(false);
const packImportJson = shallowRef<string>('');
const packImportErrors = shallowRef<string[]>([]);
const saveSuccessMessage = shallowRef<string | null>(null);
const newTransformType = shallowRef<TransformType>('trim');
const driftHeatmapEnabled = shallowRef<boolean>(false);
const newVariantLabel = shallowRef<string>('');
const liveAnnouncement = shallowRef<string>('');

const activePageData = computed(() => {
  const pages = scan?.result?.pages ?? [];
  return pages.find((p) => p.page_number === activePage.value) ?? pages[0] ?? null;
});

const activeWords = computed<readonly OcrWord[]>(() => activePageData.value?.words ?? []);

const builder = useOcrTemplateBuilder(template, {
  prefix,
  words: activeWords,
  activePage,
});

watch(
  () => template,
  (next) => {
    pendingDeletedVariant = null;
    if (next !== null && next !== undefined) {
      builder.setTemplate(next);
      return;
    }
    builder.reset();
    saveSuccessMessage.value = null;
  },
);

watch(
  () => targetSchema?.key,
  (schemaKey) => {
    if (schemaKey && !builder.template.value.target_key) {
      builder.updateMeta({ target_key: schemaKey });
    }
  },
  { immediate: true },
);

const ZONE_TYPES: ReadonlyArray<{ value: ActiveZoneType; label: string; cssClass: string }> = [
  { value: 'anchor', label: 'Anchor', cssClass: 'ocr-zone-anchor' },
  { value: 'negative_anchor', label: 'Negative Anchor', cssClass: 'ocr-zone-negative-anchor' },
  { value: 'field', label: 'Field', cssClass: 'ocr-zone-field' },
  { value: 'repeating_group', label: 'Repeating Group', cssClass: 'ocr-zone-repeating-group' },
  { value: 'redaction', label: 'Redaction', cssClass: 'ocr-zone-redaction' },
  { value: 'margin_mask', label: 'Margin Mask', cssClass: 'ocr-zone-margin-mask' },
];

const STRATEGIES: ReadonlyArray<{ value: ExtractionStrategy; label: string }> = [
  { value: 'zone', label: 'Fixed Zone' },
  { value: 'anchor_relative', label: 'Anchor Relative' },
  { value: 'regex', label: 'Regex Match' },
  { value: 'table', label: 'Table Columns' },
];

const TRANSFORM_OPTIONS: ReadonlyArray<{ value: TransformType; label: string }> = [
  { value: 'trim', label: 'Trim whitespace' },
  { value: 'uppercase', label: 'Uppercase' },
  { value: 'lowercase', label: 'Lowercase' },
  { value: 'strip_whitespace', label: 'Strip whitespace' },
  { value: 'digits_only', label: 'Digits only' },
  { value: 'collapse_spaces', label: 'Collapse spaces' },
  { value: 'replace', label: 'Replace text' },
  { value: 'regex_extract', label: 'Regex extract' },
  { value: 'strip_prefix', label: 'Strip prefix' },
  { value: 'strip_suffix', label: 'Strip suffix' },
  { value: 'split_take', label: 'Split & take' },
];

const PROFILE_LABELS: Readonly<Record<OcrProfile, string>> = {
  fast_draft: 'Fast Draft',
  balanced: 'Balanced',
  mobile_photo: 'Mobile Photo',
  thermal_receipt: 'Thermal Paper',
  book_page: 'Book Page',
  screenshot: 'Screenshot',
  archival_high_accuracy: 'Archival High Accuracy',
};

const selectedZone = computed(() => {
  const id = builder.selectedZoneId.value;
  if (id === null) {
    return null;
  }

  return builder.zones.value.find((z) => z.id === id) ?? null;
});

const pages = computed(() => scan?.result?.pages ?? []);
const extraPages = computed(() => pages.value.filter((p) => p.page_number > 1));

const activeDrawToolLabel = computed<string>(
  () => ZONE_TYPES.find((item) => item.value === drawTool.value)?.label ?? drawTool.value,
);

const previewUrl = computed<string | null>(() => {
  if (!scan) {
    return null;
  }

  return scan.preview_urls[String(activePageData.value?.page_number ?? activePage.value)] ?? null;
});

watch([previewUrl, activePage], () => {
  naturalImageDims.value = null;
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

const stageAspectStyle = computed<Record<string, string>>(() => {
  const dims = previewUrl.value !== null ? naturalImageDims.value : null;
  const w = dims?.w ?? activePageData.value?.width_px ?? 1240;
  const h = dims?.h ?? activePageData.value?.height_px ?? 1754;
  return {
    aspectRatio: `${Math.max(1, w)} / ${Math.max(1, h)}`,
  };
});

const visibleZones = computed(() =>
  builder.zones.value.filter((zone) => {
    if (zone.page_target === null || zone.page_target === undefined) return true;
    return zone.page_target === activePage.value;
  }),
);

const visibleDriftHeatmap = computed(() => {
  if (!driftHeatmapEnabled.value || !driftReport?.heatmap) {
    return [];
  }
  return driftReport.heatmap.filter((entry) => entry.page === activePage.value);
});

const driftSuggestedPatches = computed<DriftSuggestedPatch[]>(() => {
  if (!driftReport?.zones) {
    return [];
  }
  const patches: DriftSuggestedPatch[] = [];
  for (const zone of driftReport.zones) {
    if (zone.suggested_patch !== null) {
      patches.push(zone.suggested_patch);
    }
  }
  return patches;
});

const selectedZoneDriftPatch = computed<DriftSuggestedPatch | null>(() => {
  const zone = selectedZone.value;
  if (!zone || !driftReport?.zones) {
    return null;
  }
  return driftReport.zones.find((item) => item.zone_id === zone.id)?.suggested_patch ?? null;
});

const availableTargetFieldPaths = computed<string[]>(() => {
  if (!targetSchema) {
    return [];
  }

  const paths: string[] = [];
  for (const field of targetSchema.fields) {
    paths.push(field.path ?? field.key);
  }
  for (const rel of targetSchema.relations) {
    paths.push(rel.key);
    if (rel.fields && rel.fields.length > 0) {
      for (const sub of rel.fields) {
        paths.push(`${rel.key}.${sub.key}`);
      }
    }
  }
  return paths;
});

const schemaDriftWarnings = computed(() => {
  if (!targetSchema) {
    return [];
  }

  const validPaths = new Set(availableTargetFieldPaths.value);
  const items: Array<{ zone: (typeof builder.zones.value)[number]; message: string }> = [];

  for (const zone of builder.zones.value) {
    const fieldPath = zone.target_field_path;
    if (fieldPath && fieldPath.trim().length > 0 && !validPaths.has(fieldPath)) {
      items.push({
        zone,
        message: formatTranslation(t.value.validation.schema_drift_field_removed, {
          field: fieldPath,
        }),
      });
    }
  }

  return items;
});

const regexSafety = computed(() => {
  const pattern = selectedZone.value?.pattern ?? '';
  if (pattern.length === 0) {
    return null;
  }

  return checkRegexSafety(pattern);
});

const regexPreview = computed(() => {
  const zone = selectedZone.value;
  if (!zone || !zone.pattern || zone.pattern.length === 0) {
    return null;
  }

  return builder.testFieldRegex(zone.id, activeWords.value);
});

const isRegexInvalid = computed<boolean>(
  () =>
    (regexSafety.value !== null && !regexSafety.value.safe) ||
    Boolean(regexPreview.value?.error),
);

function setZoneHitRef(zoneId: string, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    zoneHitRefs.set(zoneId, el);
  } else {
    zoneHitRefs.delete(zoneId);
  }
}

function setZoneListSelectRef(zoneId: string, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    zoneListSelectRefs.set(zoneId, el);
  } else {
    zoneListSelectRefs.delete(zoneId);
  }
}

function setVariantDeleteRef(variantId: string, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    variantDeleteRefs.set(variantId, el);
  } else {
    variantDeleteRefs.delete(variantId);
  }
}

function restoreFocusAfterVariantDelete(nextId: string | null): void {
  if (nextId !== null) {
    const nextBtn = variantDeleteRefs.get(nextId);
    if (nextBtn !== undefined) {
      nextBtn.focus();
      return;
    }
  }
  if (variantInputRef.value !== null && !variantInputRef.value.disabled) {
    variantInputRef.value.focus();
    return;
  }
  variantsHeadingRef.value?.focus();
}

watch(
  () => variants.map((item) => item.id),
  (nextIds) => {
    const pending = pendingDeletedVariant;
    if (pending === null || nextIds.includes(pending.id)) {
      return;
    }
    pendingDeletedVariant = null;
    const active = typeof document !== 'undefined' ? document.activeElement : null;
    if (active !== null && active !== document.body && active.isConnected) {
      return;
    }
    restoreFocusAfterVariantDelete(pending.nextId);
  },
  { flush: 'post' },
);

function removeZoneAndRestoreFocus(zoneId: string, source: 'canvas' | 'list'): void {
  const ordered = source === 'canvas' ? visibleZones.value : builder.zones.value;
  const idx = ordered.findIndex((item) => item.id === zoneId);
  const nextId =
    idx >= 0 ? (ordered[idx + 1]?.id ?? ordered[idx - 1]?.id ?? null) : null;
  builder.removeZone(zoneId);
  void nextTick(() => {
    if (nextId !== null) {
      const target = (source === 'canvas' ? zoneHitRefs : zoneListSelectRefs).get(nextId);
      if (target !== undefined) {
        target.focus();
        return;
      }
    }
    stageRef.value?.focus();
  });
}

type DragState =
  | { kind: 'draw'; start: Point2D }
  | { kind: 'move'; zoneId: string; start: Point2D; origin: BoundingBox }
  | { kind: 'resize'; zoneId: string; origin: BoundingBox };

let activeDrag: DragState | null = null;
let revokeDownloadTimer: ReturnType<typeof setTimeout> | null = null;
let pendingDownloadUrl: string | null = null;

function createZoneId(type: ZoneType): string {
  const randomPart =
    typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
      ? crypto.randomUUID().slice(0, 8)
      : Math.random().toString(36).slice(2, 10);
  return `z_${type}_${randomPart}`;
}

function zoneCssClass(type: ZoneType): string {
  const found = ZONE_TYPES.find((item) => item.value === type);
  return found?.cssClass ?? 'ocr-zone-field';
}

function zoneStyle(bbox: BoundingBox): Record<string, string> {
  const c = clampBbox(bbox);
  return {
    left: `${c.x * 100}%`,
    top: `${c.y * 100}%`,
    width: `${Math.max(1, c.w * 100)}%`,
    height: `${Math.max(1, c.h * 100)}%`,
  };
}

function pointerToNormalized(event: PointerEvent): Point2D {
  const stage = stageRef.value;
  if (stage === null) {
    return { x: 0, y: 0 };
  }

  const rect = stage.getBoundingClientRect();
  if (rect.width <= 0 || rect.height <= 0) {
    return { x: 0, y: 0 };
  }

  return {
    x: clamp((event.clientX - rect.left) / rect.width, 0, 1),
    y: clamp((event.clientY - rect.top) / rect.height, 0, 1),
  };
}

function stopPointerTracking(): void {
  if (typeof window !== 'undefined') {
    window.removeEventListener('pointermove', onWindowPointerMove);
    window.removeEventListener('pointerup', onWindowPointerUp);
    window.removeEventListener('pointercancel', onWindowPointerUp);
  }
}

function startPointerTracking(): void {
  if (typeof window !== 'undefined') {
    window.addEventListener('pointermove', onWindowPointerMove);
    window.addEventListener('pointerup', onWindowPointerUp);
    window.addEventListener('pointercancel', onWindowPointerUp);
  }
}

function onWindowPointerMove(event: PointerEvent): void {
  if (activeDrag === null) {
    return;
  }

  const pt = pointerToNormalized(event);

  if (activeDrag.kind === 'draw') {
    const x1 = Math.min(activeDrag.start.x, pt.x);
    const y1 = Math.min(activeDrag.start.y, pt.y);
    const x2 = Math.max(activeDrag.start.x, pt.x);
    const y2 = Math.max(activeDrag.start.y, pt.y);
    draftRect.value = clampBbox({ x: x1, y: y1, w: x2 - x1, h: y2 - y1 });
    return;
  }

  if (activeDrag.kind === 'move') {
    const dx = pt.x - activeDrag.start.x;
    const dy = pt.y - activeDrag.start.y;
    const maxW = activeDrag.origin.w;
    const maxH = activeDrag.origin.h;
    builder.updateZone(activeDrag.zoneId, {
      bbox: {
        x: clamp(activeDrag.origin.x + dx, 0, Math.max(0, 1 - maxW)),
        y: clamp(activeDrag.origin.y + dy, 0, Math.max(0, 1 - maxH)),
        w: maxW,
        h: maxH,
      },
    });
    return;
  }

  if (activeDrag.kind === 'resize') {
    const w = clamp(pt.x - activeDrag.origin.x, 0.02, 1 - activeDrag.origin.x);
    const h = clamp(pt.y - activeDrag.origin.y, 0.015, 1 - activeDrag.origin.y);
    builder.updateZone(activeDrag.zoneId, {
      bbox: {
        x: activeDrag.origin.x,
        y: activeDrag.origin.y,
        w,
        h,
      },
    });
  }
}

function createZoneFromRect(bbox: BoundingBox): void {
  const count = builder.zones.value.length + 1;
  const zoneType = drawTool.value;
  const newZone: OcrTemplateZone = {
    id: createZoneId(zoneType),
    type: zoneType,
    key: zoneType === 'field' || zoneType === 'repeating_group' ? `${zoneType}_${count}` : undefined,
    label: `${activeDrawToolLabel.value} ${count}`,
    page_target: activePage.value,
    bbox: clampBbox(bbox),
    strategy: zoneType === 'field' ? 'zone' : zoneType === 'repeating_group' ? 'table' : undefined,
    transforms: zoneType === 'field' ? [{ type: 'trim' }] : undefined,
    weight: zoneType === 'anchor' ? 1.0 : undefined,
    required: zoneType === 'anchor' ? true : undefined,
    fuzzy_tolerance: zoneType === 'anchor' ? 0.8 : undefined,
  };
  builder.addZone(newZone);
}

function addDefaultZone(): void {
  const offset = (builder.zones.value.length % 5) * 0.03;
  createZoneFromRect({
    x: 0.1 + offset,
    y: 0.1 + offset,
    w: 0.3,
    h: 0.08,
  });
}

function onWindowPointerUp(): void {
  const completed = activeDrag;
  activeDrag = null;
  stopPointerTracking();

  if (
    completed?.kind === 'draw' &&
    draftRect.value !== null &&
    draftRect.value.w >= 0.015 &&
    draftRect.value.h >= 0.012
  ) {
    createZoneFromRect({ ...draftRect.value });
  }

  draftRect.value = null;
}

function onStagePointerDown(event: PointerEvent): void {
  if (event.button !== 0) {
    return;
  }

  const start = pointerToNormalized(event);
  activeDrag = { kind: 'draw', start };
  draftRect.value = { x: start.x, y: start.y, w: 0, h: 0 };
  startPointerTracking();
}

function onZonePointerDown(zone: { readonly id: string; readonly bbox: Readonly<BoundingBox> }, event: PointerEvent): void {
  if (event.button !== 0) {
    return;
  }

  builder.selectZone(zone.id);
  activeDrag = {
    kind: 'move',
    zoneId: zone.id,
    start: pointerToNormalized(event),
    origin: { ...zone.bbox },
  };
  startPointerTracking();
}

function onResizePointerDown(zone: { readonly id: string; readonly bbox: Readonly<BoundingBox> }): void {
  builder.selectZone(zone.id);
  activeDrag = {
    kind: 'resize',
    zoneId: zone.id,
    origin: { ...zone.bbox },
  };
  startPointerTracking();
}

function onZoneKeydown(zone: { readonly id: string; readonly bbox: Readonly<BoundingBox> }, event: KeyboardEvent): void {
  if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault();
    builder.selectZone(zone.id);
    return;
  }

  if (event.key === 'Delete' || event.key === 'Backspace') {
    event.preventDefault();
    removeZoneAndRestoreFocus(zone.id, 'canvas');
    return;
  }

  const step = event.shiftKey ? 0.02 : 0.005;
  let dx = 0;
  let dy = 0;

  if (event.key === 'ArrowLeft') dx = -step;
  else if (event.key === 'ArrowRight') dx = step;
  else if (event.key === 'ArrowUp') dy = -step;
  else if (event.key === 'ArrowDown') dy = step;
  else return;

  event.preventDefault();
  builder.updateZone(zone.id, {
    bbox: {
      x: clamp(zone.bbox.x + dx, 0, Math.max(0, 1 - zone.bbox.w)),
      y: clamp(zone.bbox.y + dy, 0, Math.max(0, 1 - zone.bbox.h)),
      w: zone.bbox.w,
      h: zone.bbox.h,
    },
  });
}

function onResizeKeydown(zone: { readonly id: string; readonly bbox: Readonly<BoundingBox> }, event: KeyboardEvent): void {
  const step = event.shiftKey ? 0.02 : 0.005;
  let dw = 0;
  let dh = 0;

  if (event.key === 'ArrowLeft') dw = -step;
  else if (event.key === 'ArrowRight') dw = step;
  else if (event.key === 'ArrowUp') dh = -step;
  else if (event.key === 'ArrowDown') dh = step;
  else return;

  event.preventDefault();
  builder.updateZone(zone.id, {
    bbox: {
      x: zone.bbox.x,
      y: zone.bbox.y,
      w: clamp(zone.bbox.w + dw, 0.02, Math.max(0.02, 1 - zone.bbox.x)),
      h: clamp(zone.bbox.h + dh, 0.015, Math.max(0.015, 1 - zone.bbox.y)),
    },
  });
}

function onZoneCoordPctInput(axis: 'x' | 'y' | 'w' | 'h', event: Event): void {
  const el = event.target;
  if (!(el instanceof HTMLInputElement)) {
    return;
  }
  const zone = selectedZone.value;
  if (!zone) {
    return;
  }
  const parsed = Number.parseFloat(el.value);
  if (!Number.isFinite(parsed)) {
    return;
  }
  const ratio = clamp(parsed / 100, 0, 1);
  const next: BoundingBox = { ...zone.bbox };
  if (axis === 'x') {
    next.x = clamp(ratio, 0, Math.max(0, 1 - next.w));
  } else if (axis === 'y') {
    next.y = clamp(ratio, 0, Math.max(0, 1 - next.h));
  } else if (axis === 'w') {
    next.w = clamp(ratio, 0.01, Math.max(0.01, 1 - next.x));
  } else {
    next.h = clamp(ratio, 0.01, Math.max(0.01, 1 - next.y));
  }
  patchSelected({ bbox: next });
}

function slugify(value: string): string {
  return value
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 100);
}

function onNameInput(event: Event): void {
  const input = event.target;
  if (!(input instanceof HTMLInputElement)) return;
  const nextName = input.value;
  const shouldAutoSlug =
    builder.template.value.id === null &&
    (builder.template.value.slug === '' ||
      builder.template.value.slug === slugify(builder.template.value.name));
  builder.updateMeta({
    name: nextName,
    slug: shouldAutoSlug ? slugify(nextName) : builder.template.value.slug,
  });
}

function onMetaInput(
  field: 'slug' | 'target_key' | 'ocr_profile' | 'mode',
  event: Event,
): void {
  const el = event.target;
  if (!(el instanceof HTMLInputElement) && !(el instanceof HTMLSelectElement)) {
    return;
  }

  if (field === 'ocr_profile') {
    builder.updateMeta({ ocr_profile: el.value as OcrProfile });
    return;
  }

  if (field === 'mode') {
    builder.updateMeta({ mode: el.value as TemplateMode });
    return;
  }

  if (field === 'target_key') {
    builder.updateMeta({ target_key: el.value.trim() || null });
    return;
  }

  builder.updateMeta({ slug: el.value });
}

function patchSelected(patch: Partial<OcrTemplateZone>): void {
  const zone = selectedZone.value;
  if (!zone) return;
  builder.updateZone(zone.id, patch);
}

function onPageTargetChange(event: Event): void {
  const el = event.target;
  if (!(el instanceof HTMLSelectElement)) return;
  const raw = el.value;
  if (raw === '') {
    patchSelected({ page_target: null });
    return;
  }
  const num = Number.parseInt(raw, 10);
  if (Number.isFinite(num) && num >= 1) {
    patchSelected({ page_target: num });
  }
}

function cloneTransforms(transforms: readonly ZoneTransform[] | undefined): ZoneTransform[] {
  return (transforms ?? []).map((item) => ({ ...item }));
}

function addTransform(): void {
  const zone = selectedZone.value;
  if (!zone) return;
  const current = cloneTransforms(zone.transforms);
  const type = newTransformType.value;
  let entry: ZoneTransform;
  if (type === 'regex_extract') {
    entry = { type, pattern: '', group: 1 };
  } else if (type === 'replace') {
    entry = { type, search: '', replace: '' };
  } else if (type === 'strip_prefix') {
    entry = { type, prefix: '' };
  } else if (type === 'strip_suffix') {
    entry = { type, suffix: '' };
  } else if (type === 'split_take') {
    entry = { type, delimiter: ' ', index: 0 };
  } else {
    entry = { type };
  }
  current.push(entry);
  patchSelected({ transforms: current });
}

function removeTransform(index: number): void {
  const zone = selectedZone.value;
  if (!zone) return;
  const current = cloneTransforms(zone.transforms).filter((_, idx) => idx !== index);
  patchSelected({ transforms: current });
}

function moveTransform(index: number, delta: -1 | 1): void {
  const zone = selectedZone.value;
  if (!zone) return;
  const list = cloneTransforms(zone.transforms);
  const targetIdx = index + delta;
  if (targetIdx < 0 || targetIdx >= list.length) return;
  const a = list[index];
  const b = list[targetIdx];
  if (a === undefined || b === undefined) return;
  list[index] = b;
  list[targetIdx] = a;
  patchSelected({ transforms: list });
}

type StringTransformField =
  | 'pattern'
  | 'search'
  | 'replace'
  | 'prefix'
  | 'suffix'
  | 'delimiter';

function onTransformFieldInput(
  index: number,
  field: StringTransformField,
  event: Event,
): void {
  const el = event.target;
  if (!(el instanceof HTMLInputElement)) {
    return;
  }

  const zone = selectedZone.value;
  if (!zone) return;
  const list = cloneTransforms(zone.transforms).map((item, idx) => {
    if (idx !== index) return item;
    const next: ZoneTransform = { ...item };
    next[field] = el.value;
    return next;
  });
  patchSelected({ transforms: list });
}

function onTransformIntInput(
  index: number,
  field: 'group' | 'index',
  event: Event,
): void {
  const el = event.target;
  if (!(el instanceof HTMLInputElement)) {
    return;
  }

  const zone = selectedZone.value;
  if (!zone) return;
  const parsed = Number.parseInt(el.value, 10);
  const list = cloneTransforms(zone.transforms).map((item, idx) => {
    if (idx !== index) return item;
    const next: ZoneTransform = { ...item };
    next[field] = Number.isFinite(parsed) ? parsed : field === 'index' ? 0 : undefined;
    return next;
  });
  patchSelected({ transforms: list });
}

function onSelectZoneType(event: Event): void {
  const el = event.target;
  if (!(el instanceof HTMLSelectElement)) return;
  patchSelected({ type: el.value as ZoneType });
}

function onSelectStrategy(event: Event): void {
  const el = event.target;
  if (!(el instanceof HTMLSelectElement)) return;
  patchSelected({ strategy: el.value as ExtractionStrategy });
}

function onSelectDirection(event: Event): void {
  const el = event.target;
  if (!(el instanceof HTMLSelectElement)) return;
  patchSelected({ direction: el.value as ZoneDirection });
}

function onTextValue(event: Event, key: 'label' | 'key' | 'target_field_path' | 'anchor_text' | 'pattern' | 'text'): void {
  const el = event.target;
  if (!(el instanceof HTMLInputElement) && !(el instanceof HTMLTextAreaElement) && !(el instanceof HTMLSelectElement)) {
    return;
  }

  const value = el.value;
  if (key === 'label') patchSelected({ label: value });
  else if (key === 'key') patchSelected({ key: value || undefined });
  else if (key === 'target_field_path') patchSelected({ target_field_path: value || undefined });
  else if (key === 'anchor_text') patchSelected({ anchor_text: value || undefined });
  else if (key === 'pattern') patchSelected({ pattern: value || null });
  else if (key === 'text') patchSelected({ text: value });
}

function revokePendingDownloadUrl(): void {
  if (revokeDownloadTimer !== null) {
    clearTimeout(revokeDownloadTimer);
    revokeDownloadTimer = null;
  }
  if (pendingDownloadUrl !== null) {
    URL.revokeObjectURL(pendingDownloadUrl);
    pendingDownloadUrl = null;
  }
}

function handleExportPack(): void {
  revokePendingDownloadUrl();
  const pack = builder.exportPack();
  const blob = new Blob([JSON.stringify(pack, null, 2)], { type: 'application/json' });
  const url = URL.createObjectURL(blob);
  pendingDownloadUrl = url;
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = `${builder.template.value.slug || 'ocr-template'}.pack.json`;
  document.body.appendChild(anchor);
  anchor.click();
  anchor.remove();

  revokeDownloadTimer = setTimeout(() => {
    revokePendingDownloadUrl();
  }, 1000);
}

function handleImportFile(event: Event): void {
  const input = event.target;
  if (!(input instanceof HTMLInputElement) || !input.files?.[0]) return;
  const file = input.files[0];
  input.value = '';
  const reader = new FileReader();
  reader.onload = () => {
    const content = typeof reader.result === 'string' ? reader.result : '';
    const result = builder.importPack(content);
    packImportErrors.value = result.errors;
    if (result.ok) {
      packImportOpen.value = false;
      packImportJson.value = '';
    }
  };
  reader.readAsText(file);
}

function handleImportJsonSubmit(): void {
  const result = builder.importPack(packImportJson.value);
  packImportErrors.value = result.errors;
  if (result.ok) {
    packImportOpen.value = false;
    packImportJson.value = '';
  }
}

async function handleSave(): Promise<void> {
  saveSuccessMessage.value = null;
  const saved = await builder.save();
  if (saved !== null) {
    saveSuccessMessage.value = `Saved "${saved.name}" (v${saved.version}).`;
    liveAnnouncement.value = saveSuccessMessage.value;
    emit('saved', saved);
  }
}

async function handleRunSimulation(): Promise<void> {
  const report = await builder.simulate();
  if (report !== null) {
    const count = report.snapshot_count ?? report.tested_count;
    liveAnnouncement.value = `Simulation finished across ${count} snapshot${count === 1 ? '' : 's'}.`;
    emit('simulated', report);
  }
}

function handleCreateVariant(): void {
  if (!builder.template.value.id) {
    return;
  }
  const label = newVariantLabel.value.trim();
  if (label.length === 0) {
    return;
  }
  emit('create-variant', label);
  newVariantLabel.value = '';
  liveAnnouncement.value = `Requested variant "${label}".`;
}

function handleDeleteVariant(variant: OcrTemplateVariantData): void {
  const idx = variants.findIndex((item) => item.id === variant.id);
  const nextId =
    idx >= 0 ? (variants[idx + 1]?.id ?? variants[idx - 1]?.id ?? null) : null;
  pendingDeletedVariant = { id: variant.id, nextId };
  emit('delete-variant', variant.id);
  liveAnnouncement.value = `Requested deletion of variant "${variant.label}".`;
}

function handleApplyDriftPatch(patch: DriftSuggestedPatch): void {
  builder.updateZone(patch.zone_id, {
    bbox: patch.suggested_bbox,
    page_target: patch.page,
  });
  emit('apply-drift-patch', patch);
  liveAnnouncement.value = `Updated zone ${patch.zone_id} to suggested bounds.`;
}

function toggleDriftHeatmap(): void {
  driftHeatmapEnabled.value = !driftHeatmapEnabled.value;
  liveAnnouncement.value = driftHeatmapEnabled.value
    ? 'Drift heatmap overlay enabled.'
    : 'Drift heatmap overlay hidden.';
}

function handleAiDraft(): void {
  emit('ai-draft');
  liveAnnouncement.value = 'Requested AI template draft.';
}

onBeforeUnmount(() => {
  pendingDeletedVariant = null;
  zoneHitRefs.clear();
  zoneListSelectRefs.clear();
  variantDeleteRefs.clear();
  stopPointerTracking();
  revokePendingDownloadUrl();
});
</script>

<template>
  <section class="ocr-root ocr-panel ocr-tb" aria-label="Template builder">
    <!-- Metadata Header -->
    <header class="ocr-tb-header">
      <div class="ocr-tb-meta-grid">
        <div>
          <label :for="nameId" class="ocr-label">Template name</label>
          <input
            :id="nameId"
            type="text"
            class="ocr-input ocr-focus-ring"
            placeholder="e.g. Monthly Statement"
            :value="builder.template.value.name"
            @input="onNameInput"
          />
        </div>

        <div>
          <label :for="slugId" class="ocr-label">Slug</label>
          <input
            :id="slugId"
            type="text"
            class="ocr-input ocr-mono ocr-focus-ring"
            placeholder="monthly-statement"
            :value="builder.template.value.slug"
            @input="onMetaInput('slug', $event)"
          />
        </div>

        <div>
          <label :for="targetKeyId" class="ocr-label">Target key</label>
          <input
            :id="targetKeyId"
            type="text"
            class="ocr-input ocr-mono ocr-focus-ring"
            placeholder="Optional"
            :value="builder.template.value.target_key ?? ''"
            @input="onMetaInput('target_key', $event)"
          />
        </div>

        <div>
          <label :for="profileId" class="ocr-label">OCR profile</label>
          <select
            :id="profileId"
            class="ocr-select ocr-focus-ring"
            :value="builder.template.value.ocr_profile"
            @change="onMetaInput('ocr_profile', $event)"
          >
            <option v-for="(label, key) in PROFILE_LABELS" :key="key" :value="key">
              {{ label }}
            </option>
          </select>
        </div>

        <div>
          <label :for="modeId" class="ocr-label">Mode</label>
          <select
            :id="modeId"
            class="ocr-select ocr-focus-ring"
            :value="builder.template.value.mode"
            @change="onMetaInput('mode', $event)"
          >
            <option value="standard">Standard</option>
            <option value="per_page">Per page</option>
            <option value="classification_only">Classification only</option>
          </select>
        </div>
      </div>

      <div class="ocr-tb-header-actions">
        <input
          ref="packInputEl"
          type="file"
          accept="application/json,.json"
          class="ocr-sr-only"
          tabindex="-1"
          aria-hidden="true"
          @change="handleImportFile"
        />
        <button
          v-if="aiEnabled"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :disabled="isDraftingAi"
          @click="handleAiDraft"
        >
          {{ isDraftingAi ? t.templates.ai_drafting : t.templates.ai_draft }}
        </button>
        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :aria-expanded="packImportOpen"
          :aria-controls="packImportDrawerId"
          @click="packImportOpen = !packImportOpen"
        >
          Import JSON Pack
        </button>
        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          @click="handleExportPack"
        >
          Export JSON Pack
        </button>
        <button
          type="button"
          class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
          :disabled="builder.isSaving.value || !builder.template.value.name.trim()"
          @click="handleSave"
        >
          {{ builder.isSaving.value ? 'Saving…' : t.actions.save }}
        </button>
      </div>
    </header>

    <!-- Import JSON Pack drawer -->
    <div v-if="packImportOpen" :id="packImportDrawerId" class="ocr-panel-muted ocr-tb-import-box">
      <div class="ocr-tb-import-header">
        <label :for="packImportId" class="ocr-label ocr-tb-no-margin">Paste portable Template Pack JSON</label>
        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          @click="packInputRef?.click()"
        >
          Choose .json file
        </button>
      </div>
      <textarea
        :id="packImportId"
        v-model="packImportJson"
        rows="4"
        class="ocr-textarea ocr-mono ocr-focus-ring"
        placeholder='{"format":"phoenixpev.anagnosis.template_pack","schema_version":1,"templates":[...]}'
      />
      <ul v-if="packImportErrors.length > 0" class="ocr-banner ocr-severity-error ocr-tb-error-list" role="alert">
        <li v-for="(err, idx) in packImportErrors" :key="`imp-${idx}`">{{ err }}</li>
      </ul>
      <div class="ocr-tb-import-actions">
        <button type="button" class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring" @click="handleImportJsonSubmit">
          Import
        </button>
        <button type="button" class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring" @click="packImportOpen = false">
          {{ t.actions.cancel }}
        </button>
      </div>
    </div>

    <!-- Warnings & status -->
    <div v-if="builder.piiWarnings.value.length > 0" class="ocr-banner ocr-severity-warning ocr-tb-alert" role="alert">
      <strong>{{ t.validation.pii_anchor_warning }}</strong>
      <ul class="ocr-tb-warn-list">
        <li v-for="warn in builder.piiWarnings.value" :key="warn.zone_id">
          Zone "{{ warn.label }}": {{ warn.findings.map((f) => `${f.type} (${f.match_preview})`).join(', ') }}
        </li>
      </ul>
    </div>

    <div v-if="schemaDriftWarnings.length > 0" class="ocr-banner ocr-severity-warning ocr-tb-alert" role="alert">
      <strong>Schema drift detected</strong>
      <ul class="ocr-tb-warn-list">
        <li v-for="item in schemaDriftWarnings" :key="`drift-${item.zone.id}`" class="ocr-tb-drift-row">
          <span>Zone "{{ item.zone.label }}": {{ item.message }}</span>
          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            :aria-label="`Remap ${item.zone.label}`"
            @click="builder.selectZone(item.zone.id)"
          >
            Remap
          </button>
          <button
            type="button"
            class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
            :aria-label="`Delete zone ${item.zone.label}`"
            @click="removeZoneAndRestoreFocus(item.zone.id, 'list')"
          >
            Delete zone
          </button>
        </li>
      </ul>
    </div>

    <div v-if="builder.error.value" class="ocr-banner ocr-severity-error ocr-tb-alert" role="alert">
      {{ builder.error.value }}
    </div>
    <p v-if="saveSuccessMessage" class="ocr-banner ocr-banner-info ocr-tb-alert" role="status" aria-live="polite">
      {{ saveSuccessMessage }}
    </p>
    <p class="ocr-sr-only" aria-live="polite">
      {{ liveAnnouncement }}
    </p>

    <!-- Drift suggested patches strip -->
    <div v-if="driftSuggestedPatches.length > 0" class="ocr-banner ocr-severity-warning ocr-tb-alert" role="status">
      <strong>Template drift suggestions ({{ driftSuggestedPatches.length }})</strong>
      <ul class="ocr-tb-warn-list">
        <li
          v-for="patch in driftSuggestedPatches"
          :key="`dp-${patch.zone_id}`"
          class="ocr-tb-drift-row"
        >
          <span class="ocr-tabular">
            Zone "{{ patch.zone_id }}" ({{ patch.correction_count }} correction{{ patch.correction_count === 1 ? '' : 's' }})
          </span>
          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            :aria-label="`${t.templates.update_zone} ${patch.zone_id}`"
            @click="handleApplyDriftPatch(patch)"
          >
            {{ t.templates.update_zone }}
          </button>
        </li>
      </ul>
    </div>

    <!-- Zone Tool Selector -->
    <div class="ocr-tb-tools" role="group" aria-label="Zone drawing tool">
      <button
        v-for="item in ZONE_TYPES"
        :key="item.value"
        type="button"
        class="ocr-btn ocr-btn-sm ocr-focus-ring"
        :class="{ 'ocr-btn-active': drawTool === item.value }"
        :aria-pressed="drawTool === item.value"
        @click="drawTool = item.value"
      >
        {{ item.label }}
      </button>

      <button
        type="button"
        class="ocr-btn ocr-btn-sm ocr-focus-ring"
        @click="addDefaultZone"
      >
        Add {{ activeDrawToolLabel }} zone
      </button>

      <button
        type="button"
        class="ocr-btn ocr-btn-sm ocr-focus-ring"
        :class="{ 'ocr-btn-active': driftHeatmapEnabled }"
        :aria-pressed="driftHeatmapEnabled"
        @click="toggleDriftHeatmap"
      >
        {{ t.templates.drift_heatmap }}
      </button>

      <div v-if="pages.length > 1" class="ocr-tb-page-picker">
        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :disabled="activePage <= 1"
          @click="activePage = Math.max(1, activePage - 1)"
        >
          Prev page
        </button>
        <span class="ocr-tabular ocr-tb-page-label">{{ activePage }} / {{ pages.length }}</span>
        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :disabled="activePage >= pages.length"
          @click="activePage = Math.min(pages.length, activePage + 1)"
        >
          Next page
        </button>
      </div>
    </div>

    <p :id="zoneHintId" class="ocr-sr-only">
      Use arrow keys to move, Shift plus arrow keys for larger steps, Enter or Space to select, or Delete to remove.
    </p>
    <p :id="resizeHintId" class="ocr-sr-only">
      Use arrow keys to resize width and height, or Shift plus arrow keys for larger steps.
    </p>

    <!-- Main Workbench Grid -->
    <div class="ocr-tb-grid">
      <!-- Left: Interactive Zone Canvas -->
      <div class="ocr-canvas-stage ocr-tb-canvas-pane">
        <div
          ref="stageEl"
          role="group"
          aria-label="Template zone canvas"
          tabindex="-1"
          class="ocr-tb-stage ocr-focus-ring"
          :style="stageAspectStyle"
          @pointerdown="onStagePointerDown"
        >
          <img
            v-if="previewUrl"
            :src="previewUrl"
            :alt="`Template canvas page ${activePage}`"
            class="ocr-tb-page-img"
            draggable="false"
            @load="onPreviewImageLoad"
            @error="onPreviewImageError"
          />
          <div v-else class="ocr-tb-no-preview ocr-subtle">
            Drag to draw normalized [0..1] template zones
          </div>

          <div
            v-for="zone in visibleZones"
            :key="zone.id"
            role="group"
            class="ocr-tb-zone"
            :class="[
              zoneCssClass(zone.type),
              builder.selectedZoneId.value === zone.id ? 'ocr-tb-zone-selected' : '',
            ]"
            :style="zoneStyle(zone.bbox)"
            :aria-label="`${zone.type} zone: ${zone.label}`"
          >
            <button
              :ref="(el) => setZoneHitRef(zone.id, el)"
              type="button"
              class="ocr-tb-zone-hit ocr-focus-ring"
              :aria-label="`Select and move ${zone.type} zone: ${zone.label}`"
              :aria-pressed="builder.selectedZoneId.value === zone.id"
              :aria-describedby="zoneHintId"
              @click="builder.selectZone(zone.id)"
              @pointerdown.stop="onZonePointerDown(zone, $event)"
              @keydown.stop="onZoneKeydown(zone, $event)"
            >
              <span class="ocr-tb-zone-tag">{{ zone.label }}</span>
            </button>
            <button
              type="button"
              class="ocr-tb-resize-handle ocr-focus-ring"
              :aria-label="`Resize ${zone.label}`"
              :aria-describedby="resizeHintId"
              @pointerdown.stop="onResizePointerDown(zone)"
              @keydown.stop="onResizeKeydown(zone, $event)"
            />
          </div>

          <div
            v-if="draftRect"
            class="ocr-tb-draft"
            :class="zoneCssClass(drawTool)"
            :style="zoneStyle(draftRect)"
          />

          <!-- Drift heatmap overlays -->
          <div
            v-for="entry in visibleDriftHeatmap"
            :key="`hm-${entry.zone_id}`"
            class="ocr-drift-overlay ocr-tb-drift-overlay"
            :style="zoneStyle(entry.bbox)"
            :title="`${entry.field_key}: ${Math.round(entry.override_rate * 100)}% override rate`"
            aria-hidden="true"
          >
            <span class="ocr-tb-drift-tag ocr-tabular">
              {{ Math.round(entry.override_rate * 100) }}%
            </span>
          </div>
        </div>
      </div>

      <!-- Right: Zone List & Inspector -->
      <aside class="ocr-tb-inspector">
        <div class="ocr-tb-list-section">
          <h3 class="ocr-tb-section-title ocr-tabular">Zones ({{ builder.zones.value.length }})</h3>
          <p v-if="builder.zones.value.length === 0" class="ocr-muted ocr-tb-empty-msg">
            Choose a tool above and drag on the document canvas to add a zone.
          </p>
          <ul v-else class="ocr-tb-zone-list">
            <li
              v-for="zone in builder.zones.value"
              :key="`list-${zone.id}`"
              class="ocr-tb-zone-item"
              :class="{ 'ocr-tb-zone-item-active': builder.selectedZoneId.value === zone.id }"
            >
              <button
                :ref="(el) => setZoneListSelectRef(zone.id, el)"
                type="button"
                class="ocr-tb-zone-select ocr-focus-ring"
                :aria-pressed="builder.selectedZoneId.value === zone.id"
                @click="builder.selectZone(zone.id)"
              >
                <span class="ocr-tb-zone-name">{{ zone.label }}</span>
                <span class="ocr-pill ocr-surface-subtle">{{ zone.type }}</span>
              </button>
              <button
                type="button"
                class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
                :aria-label="`Delete ${zone.label}`"
                @click="removeZoneAndRestoreFocus(zone.id, 'list')"
              >
                Delete
              </button>
            </li>
          </ul>
        </div>

        <div v-if="selectedZone" class="ocr-tb-editor">
          <h3 class="ocr-tb-section-title">Inspector: {{ selectedZone.label }}</h3>

          <div class="ocr-tb-form-grid">
            <div>
              <label :for="zoneLabelId" class="ocr-label">Label</label>
              <input
                :id="zoneLabelId"
                type="text"
                class="ocr-input ocr-focus-ring"
                :value="selectedZone.label"
                @input="onTextValue($event, 'label')"
              />
            </div>

            <div>
              <label :for="zoneTypeId" class="ocr-label">Zone type</label>
              <select
                :id="zoneTypeId"
                class="ocr-select ocr-focus-ring"
                :value="selectedZone.type"
                @change="onSelectZoneType"
              >
                <option v-for="item in ZONE_TYPES" :key="item.value" :value="item.value">
                  {{ item.label }}
                </option>
              </select>
            </div>

            <div>
              <label :for="zoneKeyId" class="ocr-label">Key</label>
              <input
                :id="zoneKeyId"
                type="text"
                class="ocr-input ocr-mono ocr-focus-ring"
                :value="selectedZone.key ?? ''"
                @input="onTextValue($event, 'key')"
              />
            </div>

            <div>
              <label :for="zonePageId" class="ocr-label">Page target</label>
              <select
                :id="zonePageId"
                class="ocr-select ocr-focus-ring"
                :value="selectedZone.page_target == null ? '' : String(selectedZone.page_target)"
                @change="onPageTargetChange"
              >
                <option value="">All pages</option>
                <option value="1">Page 1</option>
                <option
                  v-for="p in extraPages"
                  :key="`pg-${p.page_number}`"
                  :value="String(p.page_number)"
                >
                  Page {{ p.page_number }}
                </option>
              </select>
            </div>
          </div>

          <div v-if="selectedZone.type === 'anchor' || selectedZone.type === 'negative_anchor'">
            <label :for="zoneTextId" class="ocr-label">Anchor text</label>
            <input
              :id="zoneTextId"
              type="text"
              class="ocr-input ocr-focus-ring"
              :value="selectedZone.text ?? ''"
              placeholder="Exact static heading text (avoid personal data)"
              @input="onTextValue($event, 'text')"
            />
          </div>

          <template v-if="selectedZone.type === 'field' || selectedZone.type === 'repeating_group'">
            <div>
              <label :for="zoneTargetId" class="ocr-label">Target field path</label>
              <select
                v-if="availableTargetFieldPaths.length > 0"
                :id="zoneTargetId"
                class="ocr-select ocr-mono ocr-focus-ring"
                :value="selectedZone.target_field_path ?? ''"
                @change="onTextValue($event, 'target_field_path')"
              >
                <option value="">Unmapped</option>
                <option
                  v-for="path in availableTargetFieldPaths"
                  :key="path"
                  :value="path"
                >
                  {{ path }}
                </option>
              </select>
              <input
                v-else
                :id="zoneTargetId"
                type="text"
                class="ocr-input ocr-mono ocr-focus-ring"
                placeholder="e.g. reference_code"
                :value="selectedZone.target_field_path ?? ''"
                @input="onTextValue($event, 'target_field_path')"
              />
            </div>

            <div class="ocr-tb-form-grid">
              <div>
                <label :for="zoneStrategyId" class="ocr-label">Extraction strategy</label>
                <select
                  :id="zoneStrategyId"
                  class="ocr-select ocr-focus-ring"
                  :value="selectedZone.strategy ?? 'zone'"
                  @change="onSelectStrategy"
                >
                  <option v-for="strat in STRATEGIES" :key="strat.value" :value="strat.value">
                    {{ strat.label }}
                  </option>
                </select>
              </div>

              <div v-if="selectedZone.strategy === 'anchor_relative'">
                <label :for="zoneDirectionId" class="ocr-label">Direction</label>
                <select
                  :id="zoneDirectionId"
                  class="ocr-select ocr-focus-ring"
                  :value="selectedZone.direction ?? 'right_of'"
                  @change="onSelectDirection"
                >
                  <option value="right_of">Right of</option>
                  <option value="below">Below</option>
                  <option value="left_of">Left of</option>
                  <option value="above">Above</option>
                </select>
              </div>
            </div>

            <div v-if="selectedZone.strategy === 'anchor_relative'">
              <label :for="zoneAnchorTextId" class="ocr-label">Relative anchor label</label>
              <input
                :id="zoneAnchorTextId"
                type="text"
                class="ocr-input ocr-focus-ring"
                placeholder="e.g. Reference No:"
                :value="selectedZone.anchor_text ?? ''"
                @input="onTextValue($event, 'anchor_text')"
              />
            </div>

            <!-- Live Regex Test Preview -->
            <div>
              <label :for="zoneRegexId" class="ocr-label">Regex pattern (live preview)</label>
              <input
                :id="zoneRegexId"
                type="text"
                class="ocr-input ocr-mono ocr-focus-ring"
                :class="{ 'ocr-input-error': isRegexInvalid }"
                :aria-invalid="isRegexInvalid ? 'true' : undefined"
                :aria-describedby="isRegexInvalid ? regexErrorId : undefined"
                placeholder="e.g. ([A-Z]{2,4}-\d{4,})"
                :value="selectedZone.pattern ?? ''"
                @input="onTextValue($event, 'pattern')"
              />
              <p v-if="regexSafety && !regexSafety.safe" :id="regexErrorId" class="ocr-tb-msg-error" role="alert">
                {{ regexSafety.reason }}
              </p>
              <div v-else-if="regexPreview" class="ocr-tb-regex-preview">
                <span v-if="regexPreview.error" :id="regexErrorId" class="ocr-tb-msg-error" role="alert">{{ regexPreview.error }}</span>
                <template v-else-if="regexPreview.matches.length > 0">
                  <span class="ocr-subtle">Matches ({{ regexPreview.matches.length }}):</span>
                  <span
                    v-for="(m, idx) in regexPreview.matches.slice(0, 6)"
                    :key="`rx-${idx}`"
                    class="ocr-pill ocr-confidence-high ocr-mono"
                  >
                    {{ m }}
                  </span>
                </template>
                <span v-else class="ocr-subtle">No matches in active page words.</span>
              </div>
            </div>

            <!-- Transform Pipeline Editor -->
            <div class="ocr-tb-transforms">
              <div class="ocr-tb-transforms-header">
                <span class="ocr-label ocr-tb-no-margin">Transforms</span>
                <div class="ocr-tb-transform-add">
                  <select
                    v-model="newTransformType"
                    class="ocr-select ocr-tb-transform-select ocr-focus-ring"
                    aria-label="Transform type to add"
                  >
                    <option v-for="opt in TRANSFORM_OPTIONS" :key="opt.value" :value="opt.value">
                      {{ opt.label }}
                    </option>
                  </select>
                  <button
                    type="button"
                    class="ocr-btn ocr-btn-sm ocr-focus-ring"
                    @click="addTransform"
                  >
                    Add
                  </button>
                </div>
              </div>

              <p v-if="!selectedZone.transforms || selectedZone.transforms.length === 0" class="ocr-subtle ocr-tb-empty-msg">
                No transforms configured.
              </p>

              <ol v-else class="ocr-tb-transform-list">
                <li
                  v-for="(tr, idx) in selectedZone.transforms"
                  :key="`tr-${idx}-${tr.type}`"
                  class="ocr-panel-muted ocr-tb-transform-item"
                >
                  <div class="ocr-tb-transform-row">
                    <span class="ocr-mono ocr-tb-transform-name">{{ tr.type }}</span>
                    <div class="ocr-tb-transform-btns">
                      <button
                        type="button"
                        class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
                        :disabled="idx === 0"
                        :aria-label="`Move ${tr.type} up`"
                        @click="moveTransform(idx, -1)"
                      >
                        ↑
                      </button>
                      <button
                        type="button"
                        class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
                        :disabled="idx === selectedZone.transforms.length - 1"
                        :aria-label="`Move ${tr.type} down`"
                        @click="moveTransform(idx, 1)"
                      >
                        ↓
                      </button>
                      <button
                        type="button"
                        class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
                        :aria-label="`Remove ${tr.type}`"
                        @click="removeTransform(idx)"
                      >
                        ×
                      </button>
                    </div>
                  </div>
                  <div v-if="tr.type === 'regex_extract'" class="ocr-tb-form-grid ocr-tb-transform-opts">
                    <input
                      type="text"
                      class="ocr-input ocr-mono ocr-focus-ring"
                      placeholder="Pattern"
                      aria-label="Regex extract pattern"
                      :value="tr.pattern ?? ''"
                      @input="onTransformFieldInput(idx, 'pattern', $event)"
                    />
                    <input
                      type="number"
                      min="0"
                      step="1"
                      class="ocr-input ocr-mono ocr-focus-ring"
                      placeholder="Group (e.g. 1)"
                      aria-label="Regex extract capture group"
                      :value="tr.group ?? ''"
                      @input="onTransformIntInput(idx, 'group', $event)"
                    />
                  </div>
                  <div v-else-if="tr.type === 'replace'" class="ocr-tb-form-grid ocr-tb-transform-opts">
                    <input
                      type="text"
                      class="ocr-input ocr-mono ocr-focus-ring"
                      placeholder="Search"
                      aria-label="Replace search text"
                      :value="tr.search ?? ''"
                      @input="onTransformFieldInput(idx, 'search', $event)"
                    />
                    <input
                      type="text"
                      class="ocr-input ocr-mono ocr-focus-ring"
                      placeholder="Replace with"
                      aria-label="Replace value"
                      :value="tr.replace ?? ''"
                      @input="onTransformFieldInput(idx, 'replace', $event)"
                    />
                  </div>
                  <div v-else-if="tr.type === 'strip_prefix'" class="ocr-tb-transform-opts">
                    <input
                      type="text"
                      class="ocr-input ocr-mono ocr-focus-ring"
                      placeholder="Prefix to strip"
                      aria-label="Prefix to strip"
                      :value="tr.prefix ?? ''"
                      @input="onTransformFieldInput(idx, 'prefix', $event)"
                    />
                  </div>
                  <div v-else-if="tr.type === 'strip_suffix'" class="ocr-tb-transform-opts">
                    <input
                      type="text"
                      class="ocr-input ocr-mono ocr-focus-ring"
                      placeholder="Suffix to strip"
                      aria-label="Suffix to strip"
                      :value="tr.suffix ?? ''"
                      @input="onTransformFieldInput(idx, 'suffix', $event)"
                    />
                  </div>
                  <div v-else-if="tr.type === 'split_take'" class="ocr-tb-form-grid ocr-tb-transform-opts">
                    <input
                      type="text"
                      class="ocr-input ocr-mono ocr-focus-ring"
                      placeholder="Delimiter"
                      aria-label="Split delimiter"
                      :value="tr.delimiter ?? ''"
                      @input="onTransformFieldInput(idx, 'delimiter', $event)"
                    />
                    <input
                      type="number"
                      step="1"
                      class="ocr-input ocr-mono ocr-focus-ring"
                      placeholder="Index (e.g. 0)"
                      aria-label="Split segment index"
                      :value="tr.index ?? 0"
                      @input="onTransformIntInput(idx, 'index', $event)"
                    />
                  </div>
                </li>
              </ol>
            </div>
          </template>

          <div class="ocr-tb-form-grid" role="group" aria-label="Zone coordinates in percent">
            <div>
              <label :for="zoneXId" class="ocr-label">X (%)</label>
              <input
                :id="zoneXId"
                type="number"
                min="0"
                max="99"
                step="0.5"
                class="ocr-input ocr-tabular ocr-focus-ring"
                :value="Number((selectedZone.bbox.x * 100).toFixed(1))"
                @input="onZoneCoordPctInput('x', $event)"
              />
            </div>
            <div>
              <label :for="zoneYId" class="ocr-label">Y (%)</label>
              <input
                :id="zoneYId"
                type="number"
                min="0"
                max="99"
                step="0.5"
                class="ocr-input ocr-tabular ocr-focus-ring"
                :value="Number((selectedZone.bbox.y * 100).toFixed(1))"
                @input="onZoneCoordPctInput('y', $event)"
              />
            </div>
            <div>
              <label :for="zoneWId" class="ocr-label">Width (%)</label>
              <input
                :id="zoneWId"
                type="number"
                min="1"
                max="100"
                step="0.5"
                class="ocr-input ocr-tabular ocr-focus-ring"
                :value="Number((selectedZone.bbox.w * 100).toFixed(1))"
                @input="onZoneCoordPctInput('w', $event)"
              />
            </div>
            <div>
              <label :for="zoneHId" class="ocr-label">Height (%)</label>
              <input
                :id="zoneHId"
                type="number"
                min="1"
                max="100"
                step="0.5"
                class="ocr-input ocr-tabular ocr-focus-ring"
                :value="Number((selectedZone.bbox.h * 100).toFixed(1))"
                @input="onZoneCoordPctInput('h', $event)"
              />
            </div>
          </div>

          <p class="ocr-subtle ocr-tabular ocr-mono ocr-tb-coords">
            x {{ selectedZone.bbox.x.toFixed(3) }}, y {{ selectedZone.bbox.y.toFixed(3) }},
            w {{ selectedZone.bbox.w.toFixed(3) }}, h {{ selectedZone.bbox.h.toFixed(3) }}
          </p>

          <button
            v-if="selectedZoneDriftPatch"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            @click="handleApplyDriftPatch(selectedZoneDriftPatch)"
          >
            {{ t.templates.update_zone }} ({{ selectedZoneDriftPatch.correction_count }})
          </button>
        </div>

        <!-- Variants list / create / delete -->
        <div class="ocr-tb-editor">
          <h3
            ref="variantsHeadingEl"
            tabindex="-1"
            class="ocr-tb-section-title ocr-tabular ocr-focus-ring"
          >
            {{ t.templates.variants_title }} ({{ variants.length }})
          </h3>
          <p v-if="variants.length === 0" class="ocr-muted ocr-tb-empty-msg">
            {{ t.templates.variants_empty }}
          </p>
          <ul v-else class="ocr-tb-zone-list">
            <li
              v-for="variant in variants"
              :key="variant.id"
              class="ocr-tb-zone-item"
            >
              <span class="ocr-tb-zone-name">{{ variant.label }}</span>
              <span
                class="ocr-pill"
                :class="variant.is_active ? 'ocr-confidence-high' : 'ocr-surface-subtle'"
              >
                {{ variant.is_active ? 'Active' : 'Inactive' }}
              </span>
              <button
                :ref="(el) => setVariantDeleteRef(variant.id, el)"
                type="button"
                class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
                :aria-label="`${t.templates.delete_variant}: ${variant.label}`"
                @click="handleDeleteVariant(variant)"
              >
                {{ t.templates.delete_variant }}
              </button>
            </li>
          </ul>
          <form class="ocr-tb-variant-form" @submit.prevent="handleCreateVariant">
            <label :for="variantLabelId" class="ocr-sr-only">
              {{ t.templates.variant_label_placeholder }}
            </label>
            <input
              :id="variantLabelId"
              ref="variantInputEl"
              v-model="newVariantLabel"
              type="text"
              class="ocr-input ocr-focus-ring"
              :placeholder="t.templates.variant_label_placeholder"
              :disabled="!builder.template.value.id"
              :aria-describedby="!builder.template.value.id ? variantHintId : undefined"
            />
            <button
              type="submit"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              :disabled="!builder.template.value.id || !newVariantLabel.trim()"
            >
              {{ t.templates.create_variant }}
            </button>
          </form>
          <p v-if="!builder.template.value.id" :id="variantHintId" class="ocr-subtle ocr-tb-empty-msg">
            Save template first
          </p>
        </div>

        <!-- Dry-run Impact Simulator panel -->
        <div class="ocr-tb-editor">
          <div class="ocr-tb-sim-head">
            <h3 class="ocr-tb-section-title ocr-tb-no-margin">{{ t.templates.simulator_title }}</h3>
            <button
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              :disabled="!builder.template.value.id || builder.isSimulating.value"
              @click="handleRunSimulation"
            >
              {{ builder.isSimulating.value ? t.templates.simulating : t.templates.run_simulation }}
            </button>
          </div>
          <p v-if="!builder.template.value.id" class="ocr-subtle ocr-tb-empty-msg">
            Save the template before running a dry-run simulation.
          </p>
          <div v-if="builder.simulationReport.value" class="ocr-panel-muted ocr-tb-sim-report">
            <div class="ocr-tb-sim-pills ocr-tabular">
              <span class="ocr-pill ocr-surface-subtle">
                Tested {{ builder.simulationReport.value.snapshot_count ?? builder.simulationReport.value.tested_count }}
              </span>
              <span class="ocr-pill ocr-confidence-high">
                Improved {{ builder.simulationReport.value.counts?.improved ?? builder.simulationReport.value.improved_count }}
              </span>
              <span class="ocr-pill ocr-severity-error">
                Regressed {{ builder.simulationReport.value.counts?.regressed ?? builder.simulationReport.value.regressed_count }}
              </span>
              <span
                v-if="builder.simulationReport.value.counts?.broken"
                class="ocr-pill ocr-severity-error"
              >
                Broken {{ builder.simulationReport.value.counts.broken }}
              </span>
              <span class="ocr-pill ocr-surface-subtle">
                Unchanged {{ builder.simulationReport.value.counts?.unchanged ?? builder.simulationReport.value.unchanged_count }}
              </span>
              <span
                v-if="typeof builder.simulationReport.value.pass_rate === 'number'"
                class="ocr-pill ocr-confidence-high"
              >
                Pass {{ Math.round(builder.simulationReport.value.pass_rate * 100) }}%
              </span>
            </div>

            <ul
              v-if="builder.simulationReport.value.snapshots && builder.simulationReport.value.snapshots.length > 0"
              class="ocr-tb-zone-list"
            >
              <li
                v-for="snap in builder.simulationReport.value.snapshots"
                :key="snap.id"
                class="ocr-tb-zone-item"
              >
                <span class="ocr-tb-zone-name">{{ snap.label }}</span>
                <span
                  class="ocr-pill"
                  :class="snap.passed ? 'ocr-confidence-high' : 'ocr-severity-error'"
                >
                  {{ snap.passed ? 'Pass' : 'Fail' }}
                </span>
              </li>
            </ul>
          </div>
        </div>
      </aside>
    </div>
  </section>
</template>

<style scoped>
.ocr-tb {
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.ocr-tb-header {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 0.875rem 1rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-tb-meta-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr));
  gap: 0.625rem;
}

.ocr-tb-header-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.5rem;
}

.ocr-tb-import-box {
  margin: 0.75rem 1rem 0;
  padding: 0.75rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-tb-import-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-tb-import-actions {
  display: flex;
  gap: 0.5rem;
}

.ocr-tb-no-margin {
  margin: 0;
}

.ocr-tb-alert {
  margin: 0.625rem 1rem 0;
}

.ocr-tb-error-list,
.ocr-tb-warn-list {
  margin: 0.25rem 0 0;
  padding-left: 1.125rem;
  font-size: 0.8125rem;
}

.ocr-tb-drift-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  margin-top: 0.25rem;
}

.ocr-tb-tools {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
  padding: 0.5rem 1rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface);
}

.ocr-tb-page-picker {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  margin-left: auto;
}

.ocr-tb-page-label {
  font-size: 0.75rem;
  font-weight: 500;
}

.ocr-tb-grid {
  display: grid;
  grid-template-columns: 1fr;
}

@media (min-width: 900px) {
  .ocr-tb-grid {
    grid-template-columns: minmax(0, 1.2fr) minmax(19rem, 0.8fr);
  }
}

.ocr-tb-canvas-pane {
  border: 0;
  border-radius: 0;
  border-bottom: 1px solid var(--ocr-border-subtle);
  padding: 1rem;
  overflow: auto;
}

@media (min-width: 900px) {
  .ocr-tb-canvas-pane {
    border-bottom: 0;
    border-right: 1px solid var(--ocr-border-subtle);
  }
}

.ocr-tb-stage {
  position: relative;
  width: 100%;
  max-width: 46rem;
  margin: 0 auto;
  background-color: var(--ocr-surface);
  box-shadow: var(--ocr-shadow-sm);
  cursor: crosshair;
  user-select: none;
  touch-action: none;
}

.ocr-tb-page-img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: fill;
  pointer-events: none;
}

.ocr-tb-no-preview {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 0.875rem;
  padding: 1rem;
  text-align: center;
  pointer-events: none;
}

.ocr-tb-zone {
  position: absolute;
  border-radius: 2px;
}

.ocr-tb-zone-hit {
  position: absolute;
  inset: 0;
  padding: 0;
  border: 0;
  background: transparent;
  cursor: move;
  border-radius: 2px;
}

.ocr-tb-zone-selected {
  outline: 2px solid var(--ocr-accent);
  outline-offset: 2px;
  z-index: 10;
}

.ocr-tb-zone-tag {
  position: absolute;
  left: 0;
  top: 0;
  padding: 0 0.25rem;
  font-size: 0.625rem;
  font-weight: 600;
  line-height: 1rem;
  background-color: var(--ocr-surface);
  color: var(--ocr-text);
  border-bottom-right-radius: 2px;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  pointer-events: none;
}

.ocr-tb-resize-handle {
  position: absolute;
  right: -0.75rem;
  bottom: -0.75rem;
  width: 1.5rem;
  height: 1.5rem;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 4px;
  border: 0;
  background: transparent;
  cursor: nwse-resize;
  padding: 0;
}

.ocr-tb-resize-handle::after {
  content: '';
  width: 0.75rem;
  height: 0.75rem;
  border-radius: 2px;
  border: 1.5px solid var(--ocr-accent);
  background-color: var(--ocr-surface);
}

.ocr-tb-draft {
  position: absolute;
  pointer-events: none;
  opacity: 0.7;
}

.ocr-tb-inspector {
  display: flex;
  flex-direction: column;
  gap: 0.875rem;
  padding: 0.875rem;
  max-height: 44rem;
  overflow-y: auto;
}

.ocr-tb-section-title {
  margin: 0 0 0.5rem;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-tb-empty-msg {
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-tb-zone-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.ocr-tb-zone-item {
  display: flex;
  align-items: center;
  gap: 0.375rem;
  border: 1px solid var(--ocr-border-subtle);
  border-radius: var(--ocr-radius-sm);
  padding: 0.25rem 0.375rem;
  background-color: var(--ocr-surface);
}

.ocr-tb-zone-item-active {
  border-color: var(--ocr-accent);
  background-color: var(--ocr-accent-soft);
}

.ocr-tb-zone-select {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  flex: 1;
  min-width: 0;
  border: 0;
  background: transparent;
  color: var(--ocr-text);
  font-size: 0.8125rem;
  text-align: left;
  cursor: pointer;
  padding: 0.25rem;
  border-radius: 2px;
}

.ocr-tb-zone-name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;
}

.ocr-tb-editor {
  border-top: 1px solid var(--ocr-border-subtle);
  padding-top: 0.75rem;
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
}

.ocr-tb-form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.5rem;
}

.ocr-tb-msg-error {
  margin: 0.25rem 0 0;
  font-size: 0.75rem;
  color: var(--ocr-error-fg);
}

.ocr-tb-regex-preview {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
  margin-top: 0.375rem;
  font-size: 0.75rem;
}

.ocr-tb-transforms {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.ocr-tb-transforms-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.375rem;
}

.ocr-tb-transform-add {
  display: flex;
  align-items: center;
  gap: 0.375rem;
}

.ocr-tb-transform-select {
  width: auto;
  min-height: 1.75rem;
  padding: 0.1875rem 0.5rem;
  font-size: 0.75rem;
}

.ocr-tb-transform-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.ocr-tb-transform-item {
  padding: 0.375rem 0.5rem;
}

.ocr-tb-transform-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.375rem;
}

.ocr-tb-transform-name {
  font-size: 0.75rem;
  font-weight: 600;
}

.ocr-tb-transform-btns {
  display: inline-flex;
  gap: 0.125rem;
}

.ocr-tb-transform-opts {
  margin-top: 0.375rem;
}

.ocr-tb-coords {
  margin: 0;
  font-size: 0.75rem;
}

.ocr-tb-drift-overlay {
  position: absolute;
  pointer-events: none;
  border-radius: 2px;
  z-index: 6;
}

.ocr-tb-drift-tag {
  position: absolute;
  right: 0;
  top: 0;
  padding: 0 0.25rem;
  font-size: 0.625rem;
  font-weight: 700;
  background-color: var(--ocr-warning-bg);
  color: var(--ocr-warning-fg);
  border-bottom-left-radius: 2px;
}

.ocr-tb-variant-form {
  display: flex;
  gap: 0.375rem;
  align-items: center;
}

.ocr-tb-sim-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.375rem;
}

.ocr-tb-sim-report {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.5rem;
}

.ocr-tb-sim-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem;
}
</style>
