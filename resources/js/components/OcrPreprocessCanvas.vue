<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, shallowRef, useId, useTemplateRef, watch } from 'vue';
import { useOcrCanvas } from '../composables/useOcrCanvas';
import { useOcrRedaction } from '../composables/useOcrRedaction';
import type { ServerRedactionResponse } from '../composables/useOcrRedaction';
import type {
  BoundingBox,
  OcrProfile,
  Point2D,
  QuadPoints,
  RedactionBox,
} from '../types';
import { autoFlattenDocument, isIdentityQuad, warpImagePerspective } from '../utils/dewarp';
import { clamp, clampBbox, defaultQuadForRect } from '../utils/geometry';
import { DEFAULT_OCR_PREFIX, OcrApiError, isAbortError, joinOcrUrl, ocrFetchJson } from '../utils/http';
import { resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

type CanvasTool = 'inspect' | 'dewarp' | 'crop' | 'redact';

interface PreprocessPreviewApiResponse {
  before_preview_url?: string | null;
  after_preview_url?: string | null;
  before_score?: number | null;
  after_score?: number | null;
  preview_url?: string;
  before_url?: string;
  after_url?: string;
  confidence_before?: number | null;
  confidence_after?: number | null;
  confidence_delta?: number | null;
}

const {
  imageUrl,
  scanId = null,
  pageNumber = 1,
  initialProfile = 'balanced',
  redactionEnabled = true,
  baselineConfidence = null,
  prefix = DEFAULT_OCR_PREFIX,
  translations = null,
} = defineProps<{
  imageUrl: string;
  scanId?: string | null;
  pageNumber?: number;
  initialProfile?: OcrProfile;
  redactionEnabled?: boolean;
  baselineConfidence?: number | null;
  prefix?: string;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  apply: [
    result: {
      profile: OcrProfile;
      rotation: number;
      crop: BoundingBox | null;
      quad: QuadPoints;
      previewUrl: string;
      confidenceDelta: number | null;
    },
  ];
  redacted: [
    payload: {
      blob: Blob | null;
      serverResult: ServerRedactionResponse | null;
      boxes: RedactionBox[];
    },
  ];
}>();

const stageRef = useTemplateRef<HTMLElement>('stageEl');
const canvasRef = useTemplateRef<HTMLCanvasElement>('canvasEl');
const redactionAdjustRefs = new Map<string, HTMLButtonElement>();

const profileId = useId();
const curtainInputId = useId();
const boxMoveHintId = useId();
const cornerMoveHintId = useId();

const t = computed(() => resolveTranslations(translations));

const canvasState = useOcrCanvas({ initialPage: pageNumber });
const redaction = useOcrRedaction({ prefix });

const activeTool = shallowRef<CanvasTool>('inspect');
const selectedProfile = shallowRef<OcrProfile>(initialProfile);
const curtainPercent = shallowRef<number>(50);
const beforePreviewUrl = shallowRef<string>(imageUrl);
const previewUrl = shallowRef<string>(imageUrl);
const confidenceDelta = shallowRef<number | null>(null);
const isLoadingImage = shallowRef<boolean>(false);
const isApplying = shallowRef<boolean>(false);
const imageError = shallowRef<string | null>(null);
const statusMessage = shallowRef<string | null>(null);

const quadPoints = shallowRef<QuadPoints>(defaultQuadForRect(1, 1));
const cropBox = shallowRef<BoundingBox | null>(null);
const draftRect = shallowRef<BoundingBox | null>(null);
const naturalWidth = shallowRef<number>(800);
const naturalHeight = shallowRef<number>(1100);

let loadedImage: HTMLImageElement | null = null;
let imageLoadToken = 0;
let previewController: AbortController | null = null;
let createdObjectUrl: string | null = null;

type DragMode =
  | { kind: 'corner'; index: 0 | 1 | 2 | 3 }
  | { kind: 'curtain' }
  | { kind: 'crop'; start: Point2D }
  | { kind: 'redact'; start: Point2D };

let activeDrag: DragMode | null = null;

const PROFILE_LABELS: Readonly<Record<OcrProfile, string>> = {
  fast_draft: 'Fast Draft',
  balanced: 'Balanced',
  mobile_photo: 'Mobile Photo',
  thermal_receipt: 'Thermal Paper',
  book_page: 'Book Page',
  screenshot: 'Screenshot',
  archival_high_accuracy: 'Archival High Accuracy',
};

const CORNER_LABELS: readonly string[] = [
  'Top-left dewarp handle',
  'Top-right dewarp handle',
  'Bottom-right dewarp handle',
  'Bottom-left dewarp handle',
];

const pageRedactionBoxes = computed<readonly RedactionBox[]>(
  () => redaction.boxesByPage.value[pageNumber] ?? [],
);

const deltaBadge = computed<{ text: string; className: string } | null>(() => {
  const delta = confidenceDelta.value;
  if (delta === null || !Number.isFinite(delta)) {
    return null;
  }

  const pct = delta * (Math.abs(delta) <= 1 ? 100 : 1);
  const rounded = pct.toFixed(1);

  if (pct > 0.05) {
    return { text: `+${rounded}% confidence`, className: 'ocr-confidence-high' };
  }

  if (pct < -0.05) {
    return { text: `${rounded}% confidence`, className: 'ocr-confidence-low' };
  }

  return { text: '0.0% change', className: 'ocr-surface-subtle' };
});

const polygonPointsSvg = computed<string>(() =>
  quadPoints.value.map((pt) => `${pt.x * 100},${pt.y * 100}`).join(' '),
);

const stageAspectStyle = computed<Record<string, string>>(() => {
  const rot = canvasState.rotation.value % 180;
  const w = rot === 90 ? naturalHeight.value : naturalWidth.value;
  const h = rot === 90 ? naturalWidth.value : naturalHeight.value;
  return {
    aspectRatio: `${Math.max(1, w)} / ${Math.max(1, h)}`,
  };
});

const afterClipStyle = computed<Record<string, string>>(() => ({
  clipPath: `inset(0 ${100 - curtainPercent.value}% 0 0)`,
}));

const localFilterStyle = computed<string>(() => {
  switch (selectedProfile.value) {
    case 'thermal_receipt':
      return 'grayscale(1) contrast(1.45)';
    case 'mobile_photo':
      return 'contrast(1.18) brightness(1.06)';
    case 'book_page':
      return 'grayscale(0.7) contrast(1.22)';
    case 'archival_high_accuracy':
      return 'grayscale(0.4) contrast(1.15)';
    case 'fast_draft':
      return 'grayscale(1) contrast(1.1)';
    case 'screenshot':
    case 'balanced':
    default:
      return 'none';
  }
});

const showCurtain = computed<boolean>(
  () =>
    previewUrl.value !== beforePreviewUrl.value ||
    previewUrl.value !== imageUrl ||
    localFilterStyle.value !== 'none',
);

function revokeCreatedUrl(): void {
  if (createdObjectUrl !== null) {
    URL.revokeObjectURL(createdObjectUrl);
    createdObjectUrl = null;
  }
}

function drawBaseCanvas(): void {
  const canvas = canvasRef.value;
  if (canvas === null || loadedImage === null) {
    return;
  }

  const deg = canvasState.rotation.value % 360;
  const swap = deg === 90 || deg === 270;
  const targetW = swap ? loadedImage.naturalHeight : loadedImage.naturalWidth;
  const targetH = swap ? loadedImage.naturalWidth : loadedImage.naturalHeight;

  canvas.width = Math.max(1, targetW);
  canvas.height = Math.max(1, targetH);

  const ctx = canvas.getContext('2d');
  if (ctx === null) {
    return;
  }

  ctx.save();
  ctx.clearRect(0, 0, canvas.width, canvas.height);
  ctx.translate(canvas.width / 2, canvas.height / 2);
  ctx.rotate((deg * Math.PI) / 180);
  ctx.drawImage(
    loadedImage,
    -loadedImage.naturalWidth / 2,
    -loadedImage.naturalHeight / 2,
  );
  ctx.restore();
}

function loadSourceImage(url: string): void {
  const token = ++imageLoadToken;
  isLoadingImage.value = true;
  imageError.value = null;

  if (!url) {
    isLoadingImage.value = false;
    loadedImage = null;
    return;
  }

  const img = new Image();
  img.crossOrigin = 'anonymous';
  img.onload = () => {
    if (token !== imageLoadToken) {
      return;
    }

    loadedImage = img;
    naturalWidth.value = img.naturalWidth || 800;
    naturalHeight.value = img.naturalHeight || 1100;
    isLoadingImage.value = false;
    drawBaseCanvas();
  };
  img.onerror = () => {
    if (token !== imageLoadToken) {
      return;
    }

    // Fallback without CORS if host rejects anonymous cross-origin image headers.
    const fallbackImg = new Image();
    fallbackImg.onload = () => {
      if (token !== imageLoadToken) {
        return;
      }
      loadedImage = fallbackImg;
      naturalWidth.value = fallbackImg.naturalWidth || 800;
      naturalHeight.value = fallbackImg.naturalHeight || 1100;
      isLoadingImage.value = false;
      drawBaseCanvas();
    };
    fallbackImg.onerror = () => {
      if (token !== imageLoadToken) {
        return;
      }
      isLoadingImage.value = false;
      imageError.value = 'Could not load document image preview.';
    };
    fallbackImg.src = url;
  };
  img.src = url;
}

watch(
  () => imageUrl,
  (next) => {
    revokeCreatedUrl();
    beforePreviewUrl.value = next;
    previewUrl.value = next;
    confidenceDelta.value = null;
    loadSourceImage(next);
  },
);

watch(
  () => initialProfile,
  (next) => {
    selectedProfile.value = next;
  },
);

watch(
  () => canvasState.rotation.value,
  () => {
    drawBaseCanvas();
  },
);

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

function buildRectFromPoints(a: Point2D, b: Point2D): BoundingBox {
  const x1 = Math.min(a.x, b.x);
  const y1 = Math.min(a.y, b.y);
  const x2 = Math.max(a.x, b.x);
  const y2 = Math.max(a.y, b.y);
  return clampBbox({ x: x1, y: y1, w: x2 - x1, h: y2 - y1 });
}

function stopWindowPointerTracking(): void {
  if (typeof window !== 'undefined') {
    window.removeEventListener('pointermove', onWindowPointerMove);
    window.removeEventListener('pointerup', onWindowPointerUp);
    window.removeEventListener('pointercancel', onWindowPointerUp);
  }
}

function startWindowPointerTracking(): void {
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

  if (activeDrag.kind === 'corner') {
    const updated: QuadPoints = [
      { ...quadPoints.value[0] },
      { ...quadPoints.value[1] },
      { ...quadPoints.value[2] },
      { ...quadPoints.value[3] },
    ];
    updated[activeDrag.index] = pt;
    quadPoints.value = updated;
    return;
  }

  if (activeDrag.kind === 'curtain') {
    curtainPercent.value = Math.round(pt.x * 100);
    return;
  }

  if (activeDrag.kind === 'crop' || activeDrag.kind === 'redact') {
    draftRect.value = buildRectFromPoints(activeDrag.start, pt);
  }
}

function onWindowPointerUp(): void {
  if (activeDrag === null) {
    stopWindowPointerTracking();
    return;
  }

  const completed = activeDrag;
  activeDrag = null;
  stopWindowPointerTracking();

  if (draftRect.value !== null && draftRect.value.w > 0.01 && draftRect.value.h > 0.01) {
    if (completed.kind === 'crop') {
      cropBox.value = { ...draftRect.value };
      statusMessage.value = 'Crop area updated.';
    } else if (completed.kind === 'redact') {
      redaction.addBox(pageNumber, draftRect.value, { label: 'Redacted region' });
      statusMessage.value = 'Redaction box added.';
    }
  }

  draftRect.value = null;
}

function onStagePointerDown(event: PointerEvent): void {
  if (activeTool.value === 'crop') {
    const start = pointerToNormalized(event);
    activeDrag = { kind: 'crop', start };
    draftRect.value = { x: start.x, y: start.y, w: 0, h: 0 };
    startWindowPointerTracking();
    return;
  }

  if (activeTool.value === 'redact' && redactionEnabled) {
    const start = pointerToNormalized(event);
    activeDrag = { kind: 'redact', start };
    draftRect.value = { x: start.x, y: start.y, w: 0, h: 0 };
    startWindowPointerTracking();
  }
}

function onCornerPointerDown(index: 0 | 1 | 2 | 3): void {
  activeDrag = { kind: 'corner', index };
  startWindowPointerTracking();
}

function onCornerKeydown(index: 0 | 1 | 2 | 3, event: KeyboardEvent): void {
  const step = event.shiftKey ? 0.05 : 0.01;
  const current = quadPoints.value[index];
  let dx = 0;
  let dy = 0;

  if (event.key === 'ArrowLeft') dx = -step;
  else if (event.key === 'ArrowRight') dx = step;
  else if (event.key === 'ArrowUp') dy = -step;
  else if (event.key === 'ArrowDown') dy = step;
  else return;

  event.preventDefault();
  const updated: QuadPoints = [
    { ...quadPoints.value[0] },
    { ...quadPoints.value[1] },
    { ...quadPoints.value[2] },
    { ...quadPoints.value[3] },
  ];
  updated[index] = {
    x: clamp(current.x + dx, 0, 1),
    y: clamp(current.y + dy, 0, 1),
  };
  quadPoints.value = updated;
}

function onCurtainPointerDown(): void {
  activeDrag = { kind: 'curtain' };
  startWindowPointerTracking();
}

function handleRotate(): void {
  canvasState.pushHistory();
  canvasState.rotateBy(90);
  statusMessage.value = `Rotated to ${canvasState.rotation.value} degrees.`;
}

function onRootKeydown(event: KeyboardEvent): void {
  const target = event.target;
  if (
    target instanceof HTMLInputElement ||
    target instanceof HTMLTextAreaElement ||
    target instanceof HTMLSelectElement
  ) {
    return;
  }

  if (event.altKey && !event.ctrlKey && !event.metaKey && event.key.toLowerCase() === 'r') {
    event.preventDefault();
    handleRotate();
    return;
  }

  if (
    target === stageRef.value &&
    !event.ctrlKey &&
    !event.metaKey &&
    !event.altKey &&
    event.key.toLowerCase() === 'r'
  ) {
    event.preventDefault();
    handleRotate();
  }
}

function addDefaultCropRegion(): void {
  cropBox.value = { x: 0.1, y: 0.1, w: 0.8, h: 0.8 };
  statusMessage.value = 'Crop region added. Use arrow keys to move or Alt+arrow keys to resize.';
}

function addDefaultRedactionBox(): void {
  if (!redactionEnabled) {
    return;
  }
  const offset = (pageRedactionBoxes.value.length % 5) * 0.04;
  redaction.addBox(
    pageNumber,
    clampBbox({ x: 0.12 + offset, y: 0.12 + offset, w: 0.3, h: 0.12 }),
    { label: `Redacted region ${pageRedactionBoxes.value.length + 1}` },
  );
  statusMessage.value = 'Redaction box added. Use arrow keys to move or Alt+arrow keys to resize.';
}

function applyRectKeyAdjustment(
  bbox: BoundingBox,
  event: KeyboardEvent,
): BoundingBox | null {
  const step = event.shiftKey ? 0.05 : 0.01;
  let dx = 0;
  let dy = 0;

  if (event.key === 'ArrowLeft') dx = -step;
  else if (event.key === 'ArrowRight') dx = step;
  else if (event.key === 'ArrowUp') dy = -step;
  else if (event.key === 'ArrowDown') dy = step;
  else return null;

  if (event.altKey) {
    return clampBbox({
      x: bbox.x,
      y: bbox.y,
      w: clamp(bbox.w + dx, 0.02, 1 - bbox.x),
      h: clamp(bbox.h + dy, 0.02, 1 - bbox.y),
    });
  }

  return clampBbox({
    x: clamp(bbox.x + dx, 0, Math.max(0, 1 - bbox.w)),
    y: clamp(bbox.y + dy, 0, Math.max(0, 1 - bbox.h)),
    w: bbox.w,
    h: bbox.h,
  });
}

function setRedactionAdjustRef(boxId: string, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    redactionAdjustRefs.set(boxId, el);
  } else {
    redactionAdjustRefs.delete(boxId);
  }
}

function removeRedactionBoxAndRestoreFocus(boxId: string): void {
  const boxes = pageRedactionBoxes.value;
  const idx = boxes.findIndex((item) => item.id === boxId);
  const nextBoxId =
    idx >= 0 ? (boxes[idx + 1]?.id ?? boxes[idx - 1]?.id ?? null) : null;
  redaction.removeBox(pageNumber, boxId);
  statusMessage.value = 'Redaction box removed.';
  void nextTick(() => {
    if (nextBoxId !== null) {
      const nextBtn = redactionAdjustRefs.get(nextBoxId);
      if (nextBtn !== undefined) {
        nextBtn.focus();
        return;
      }
    }
    stageRef.value?.focus();
  });
}

function onCropKeydown(event: KeyboardEvent): void {
  if (cropBox.value === null) {
    return;
  }
  if (event.key === 'Delete' || event.key === 'Backspace') {
    event.preventDefault();
    resetCrop();
    void nextTick(() => {
      stageRef.value?.focus();
    });
    return;
  }
  const next = applyRectKeyAdjustment(cropBox.value, event);
  if (next !== null) {
    event.preventDefault();
    cropBox.value = next;
  }
}

function onRedactionKeydown(
  box: { readonly id: string; readonly bbox: Readonly<BoundingBox> },
  event: KeyboardEvent,
): void {
  if (event.key === 'Delete' || event.key === 'Backspace') {
    event.preventDefault();
    removeRedactionBoxAndRestoreFocus(box.id);
    return;
  }
  const next = applyRectKeyAdjustment(box.bbox, event);
  if (next !== null) {
    event.preventDefault();
    redaction.updateBox(pageNumber, box.id, next);
  }
}

function resetDewarp(): void {
  quadPoints.value = defaultQuadForRect(1, 1);
  statusMessage.value = 'Perspective corners reset.';
}

function resetCrop(): void {
  cropBox.value = null;
  statusMessage.value = 'Crop reset.';
}

function boxStyle(bbox: BoundingBox): Record<string, string> {
  return {
    left: `${bbox.x * 100}%`,
    top: `${bbox.y * 100}%`,
    width: `${bbox.w * 100}%`,
    height: `${bbox.h * 100}%`,
  };
}

function isPreviewNotFoundError(cause: unknown): boolean {
  return (
    cause instanceof OcrApiError &&
    (cause.status === 404 || cause.code === 'preview_not_found')
  );
}

async function applyLocalDewarp(
  mode: 'auto_flatten' | 'perspective',
  signal: AbortSignal,
): Promise<string | null> {
  const canvas = canvasRef.value;
  if (canvas === null || canvas.width <= 0 || canvas.height <= 0) {
    imageError.value = 'Document preview canvas is not ready for local dewarping.';
    return null;
  }

  if (mode === 'auto_flatten') {
    const result = await autoFlattenDocument(canvas, { mimeType: 'image/png' });
    if (signal.aborted) {
      URL.revokeObjectURL(result.previewUrl);
      return null;
    }
    revokeCreatedUrl();
    createdObjectUrl = result.previewUrl;
    previewUrl.value = result.previewUrl;
    confidenceDelta.value = null;
    if (result.method === 'both') {
      statusMessage.value = 'Document boundary and curve flattened locally.';
    } else if (result.method === 'coons_patch') {
      statusMessage.value = 'Document boundary flattened locally.';
    } else if (result.method === 'book_curve') {
      statusMessage.value = 'Book page curve flattened locally.';
    } else {
      statusMessage.value = 'Page already appears flat; no warp needed.';
    }
    return result.previewUrl;
  }

  const result = await warpImagePerspective(canvas, quadPoints.value, { mimeType: 'image/png' });
  if (signal.aborted) {
    URL.revokeObjectURL(result.previewUrl);
    return null;
  }
  revokeCreatedUrl();
  createdObjectUrl = result.previewUrl;
  previewUrl.value = result.previewUrl;
  confidenceDelta.value = null;
  statusMessage.value = 'Perspective warp applied locally.';
  return result.previewUrl;
}

async function handleAutoFlatten(): Promise<void> {
  selectedProfile.value = 'book_page';
  await runApply('auto_flatten');
}

async function handleApply(): Promise<void> {
  await runApply(null);
}

async function runApply(requestedDewarpMode: 'auto_flatten' | null): Promise<void> {
  isApplying.value = true;
  imageError.value = null;
  statusMessage.value = null;

  previewController?.abort();
  const controller = new AbortController();
  previewController = controller;

  let nextPreviewUrl = previewUrl.value;
  let nextDelta: number | null = confidenceDelta.value;
  const localDewarpMode: 'auto_flatten' | 'perspective' | null =
    activeTool.value === 'dewarp'
      ? (requestedDewarpMode ?? (isIdentityQuad(quadPoints.value) ? null : 'perspective'))
      : null;

  if (scanId !== null && scanId !== '') {
    try {
      const { data } = await ocrFetchJson<PreprocessPreviewApiResponse>(
        joinOcrUrl(prefix, `/scans/${encodeURIComponent(scanId)}/preprocess-preview`),
        {
          method: 'POST',
          signal: controller.signal,
          body: JSON.stringify({
            page: pageNumber,
            profile: selectedProfile.value,
            rotation: canvasState.rotation.value,
            crop: cropBox.value,
            quad: quadPoints.value,
          }),
        },
      );

      if (typeof data.before_preview_url === 'string' && data.before_preview_url.length > 0) {
        beforePreviewUrl.value = data.before_preview_url;
      } else if (typeof data.before_url === 'string' && data.before_url.length > 0) {
        beforePreviewUrl.value = data.before_url;
      }

      if (typeof data.after_preview_url === 'string' && data.after_preview_url.length > 0) {
        nextPreviewUrl = data.after_preview_url;
      } else if (typeof data.after_url === 'string' && data.after_url.length > 0) {
        nextPreviewUrl = data.after_url;
      } else if (typeof data.preview_url === 'string' && data.preview_url.length > 0) {
        nextPreviewUrl = data.preview_url;
      }

      if (typeof data.confidence_delta === 'number') {
        nextDelta = data.confidence_delta;
      } else if (
        typeof data.after_score === 'number' &&
        typeof data.before_score === 'number'
      ) {
        nextDelta = (data.after_score - data.before_score) / 100;
      } else if (
        typeof data.confidence_after === 'number' &&
        (typeof data.confidence_before === 'number' || baselineConfidence !== null)
      ) {
        const before = data.confidence_before ?? baselineConfidence ?? 0;
        nextDelta = data.confidence_after - before;
      }

      if (nextPreviewUrl !== createdObjectUrl) {
        revokeCreatedUrl();
      }
      previewUrl.value = nextPreviewUrl;
      confidenceDelta.value = nextDelta;
      statusMessage.value = 'Pre-processing preview updated.';
    } catch (cause) {
      if (isAbortError(cause)) {
        return;
      }
      if (localDewarpMode !== null && isPreviewNotFoundError(cause)) {
        try {
          const localUrl = await applyLocalDewarp(localDewarpMode, controller.signal);
          if (localUrl === null) {
            if (!controller.signal.aborted) {
              isApplying.value = false;
            }
            return;
          }
          nextPreviewUrl = localUrl;
          nextDelta = null;
        } catch (localCause) {
          if (controller.signal.aborted) {
            return;
          }
          imageError.value =
            localCause instanceof Error ? localCause.message : 'Failed to dewarp image locally.';
          isApplying.value = false;
          return;
        }
      } else {
        imageError.value =
          cause instanceof Error ? cause.message : 'Failed to generate pre-processing preview.';
        isApplying.value = false;
        return;
      }
    } finally {
      if (previewController === controller) {
        previewController = null;
      }
    }
  } else if (localDewarpMode !== null) {
    try {
      const localUrl = await applyLocalDewarp(localDewarpMode, controller.signal);
      if (localUrl === null) {
        if (!controller.signal.aborted) {
          isApplying.value = false;
        }
        return;
      }
      nextPreviewUrl = localUrl;
      nextDelta = null;
    } catch (localCause) {
      if (controller.signal.aborted) {
        return;
      }
      imageError.value =
        localCause instanceof Error ? localCause.message : 'Failed to dewarp image locally.';
      isApplying.value = false;
      return;
    } finally {
      if (previewController === controller) {
        previewController = null;
      }
    }
  } else {
    statusMessage.value = 'Pre-processing settings applied locally.';
    if (previewController === controller) {
      previewController = null;
    }
  }

  isApplying.value = false;
  emit('apply', {
    profile: selectedProfile.value,
    rotation: canvasState.rotation.value,
    crop: cropBox.value === null ? null : { ...cropBox.value },
    quad: [
      { ...quadPoints.value[0] },
      { ...quadPoints.value[1] },
      { ...quadPoints.value[2] },
      { ...quadPoints.value[3] },
    ],
    previewUrl: nextPreviewUrl,
    confidenceDelta: nextDelta,
  });
}

async function handleApplyRedactions(): Promise<void> {
  const boxes: RedactionBox[] = pageRedactionBoxes.value.map((box) => ({
    ...box,
    bbox: { ...box.bbox },
  }));
  if (boxes.length === 0) {
    return;
  }

  imageError.value = null;
  statusMessage.value = null;
  const previousPreviewUrl = previewUrl.value;
  const previousObjectUrl = createdObjectUrl;
  let nextObjectUrl: string | null = null;
  let flattenedBlob: Blob | null = null;
  let serverResult: ServerRedactionResponse | null = null;

  const canvas = canvasRef.value;
  if (canvas !== null) {
    try {
      flattenedBlob = await redaction.flattenCanvasWithoutExif(canvas, boxes, {
        mimeType: 'image/png',
      });
      nextObjectUrl = URL.createObjectURL(flattenedBlob);
      previewUrl.value = nextObjectUrl;
    } catch (cause) {
      imageError.value =
        cause instanceof Error
          ? cause.message
          : 'Could not flatten image locally due to canvas restrictions.';
      if (scanId === null || scanId === '') {
        return;
      }
    }
  }

  if (scanId !== null && scanId !== '') {
    serverResult = await redaction.commitServerRedaction(scanId);
    if (serverResult === null) {
      if (nextObjectUrl !== null) {
        URL.revokeObjectURL(nextObjectUrl);
        if (previewUrl.value === nextObjectUrl) {
          previewUrl.value = previousPreviewUrl;
        }
      }
      imageError.value = redaction.error.value ?? 'Failed to commit redaction to server.';
      return;
    }
    if (serverResult.redacted_preview_url) {
      if (nextObjectUrl !== null) {
        URL.revokeObjectURL(nextObjectUrl);
        nextObjectUrl = null;
      }
      if (previousObjectUrl !== null && createdObjectUrl === previousObjectUrl) {
        revokeCreatedUrl();
      }
      previewUrl.value = serverResult.redacted_preview_url;
    } else if (nextObjectUrl !== null) {
      if (previousObjectUrl !== null && createdObjectUrl === previousObjectUrl) {
        revokeCreatedUrl();
      }
      createdObjectUrl = nextObjectUrl;
    }
  } else if (nextObjectUrl !== null) {
    if (previousObjectUrl !== null && createdObjectUrl === previousObjectUrl) {
      revokeCreatedUrl();
    }
    createdObjectUrl = nextObjectUrl;
  }

  statusMessage.value = `Applied ${boxes.length} redaction box${boxes.length === 1 ? '' : 'es'}.`;
  emit('redacted', {
    blob: flattenedBlob,
    serverResult,
    boxes,
  });
}

onMounted(() => {
  loadSourceImage(imageUrl);
});

onBeforeUnmount(() => {
  imageLoadToken += 1;
  previewController?.abort();
  previewController = null;
  redactionAdjustRefs.clear();
  stopWindowPointerTracking();
  revokeCreatedUrl();
});
</script>

<template>
  <section
    class="ocr-root ocr-panel ocr-preprocess"
    tabindex="-1"
    aria-label="Image pre-processing and redaction canvas"
    @keydown="onRootKeydown"
  >
    <!-- Toolbar -->
    <div class="ocr-pp-toolbar">
      <div class="ocr-pp-tools" role="group" aria-label="Canvas tools">
        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :class="{ 'ocr-btn-active': activeTool === 'inspect' }"
          :aria-pressed="activeTool === 'inspect'"
          @click="activeTool = 'inspect'"
        >
          Inspect
        </button>
        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :class="{ 'ocr-btn-active': activeTool === 'dewarp' }"
          :aria-pressed="activeTool === 'dewarp'"
          @click="activeTool = 'dewarp'"
        >
          Dewarp
        </button>
        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :class="{ 'ocr-btn-active': activeTool === 'crop' }"
          :aria-pressed="activeTool === 'crop'"
          @click="activeTool = 'crop'"
        >
          Crop
        </button>
        <button
          v-if="redactionEnabled"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :class="{ 'ocr-btn-active': activeTool === 'redact' }"
          :aria-pressed="activeTool === 'redact'"
          @click="activeTool = 'redact'"
        >
          {{ t.actions.redact }}
        </button>
      </div>

      <div class="ocr-pp-controls">
        <label :for="profileId" class="ocr-sr-only">Profile preset</label>
        <select
          :id="profileId"
          v-model="selectedProfile"
          class="ocr-select ocr-pp-select ocr-focus-ring"
        >
          <option v-for="(label, key) in PROFILE_LABELS" :key="key" :value="key">
            {{ label }}
          </option>
        </select>

        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          title="Rotate 90 degrees (Alt+R)"
          @click="handleRotate"
        >
          Rotate (Alt+R)
        </button>

        <button
          v-if="activeTool === 'crop'"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          @click="addDefaultCropRegion"
        >
          Add crop region
        </button>

        <button
          v-if="redactionEnabled && activeTool === 'redact'"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          @click="addDefaultRedactionBox"
        >
          Add redaction box
        </button>

        <button
          v-if="activeTool === 'dewarp'"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          @click="resetDewarp"
        >
          Reset corners
        </button>

        <button
          v-if="activeTool === 'dewarp'"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :disabled="isApplying"
          @click="handleAutoFlatten"
        >
          {{ t.viewer.dewarp_auto_flatten }}
        </button>

        <button
          v-if="cropBox"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          @click="resetCrop"
        >
          Reset crop
        </button>

        <template v-if="redactionEnabled">
          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            :disabled="!redaction.canUndo.value"
            @click="redaction.undo()"
          >
            {{ t.actions.undo }}
          </button>
          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            :disabled="!redaction.canRedo.value"
            @click="redaction.redo()"
          >
            Redo
          </button>
        </template>

        <span
          v-if="deltaBadge"
          class="ocr-pill ocr-tabular"
          :class="deltaBadge.className"
        >
          {{ deltaBadge.text }}
        </span>

        <button
          type="button"
          class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
          :disabled="isApplying"
          @click="handleApply"
        >
          {{ isApplying ? 'Applying…' : t.actions.apply }}
        </button>

        <button
          v-if="redactionEnabled && pageRedactionBoxes.length > 0"
          type="button"
          class="ocr-btn ocr-btn-danger ocr-btn-sm ocr-focus-ring"
          :disabled="redaction.isCommitting.value"
          @click="handleApplyRedactions"
        >
          {{ redaction.isCommitting.value ? 'Redacting…' : `Flatten & Redact (${pageRedactionBoxes.length})` }}
        </button>
      </div>
    </div>

    <!-- Error / Status banners -->
    <div v-if="imageError" class="ocr-banner ocr-severity-error ocr-pp-alert" role="alert">
      {{ imageError }}
    </div>
    <p class="ocr-sr-only" aria-live="polite" aria-atomic="true">
      {{ statusMessage ?? '' }}
    </p>

    <p :id="boxMoveHintId" class="ocr-sr-only">
      Use arrow keys to move, Shift plus arrow keys for larger steps, Alt plus arrow keys to resize, or Delete to remove.
    </p>
    <p :id="cornerMoveHintId" class="ocr-sr-only">
      Use arrow keys to move this corner, or Shift plus arrow keys for larger steps.
    </p>

    <!-- Canvas stage -->
    <div class="ocr-canvas-stage ocr-pp-viewport">
      <div v-if="isLoadingImage" class="ocr-skeleton ocr-pp-skeleton" role="status">
        <span class="ocr-sr-only">Loading document image…</span>
      </div>

      <div
        v-show="!isLoadingImage"
        ref="stageEl"
        role="group"
        aria-label="Document preview stage. Press R to rotate 90 degrees."
        tabindex="0"
        class="ocr-pp-stage ocr-focus-ring"
        :class="{
          'ocr-pp-cursor-cross': activeTool === 'crop' || activeTool === 'redact',
        }"
        :style="stageAspectStyle"
        @pointerdown="onStagePointerDown"
      >
        <!-- Original canvas layer -->
        <canvas ref="canvasEl" role="img" aria-label="Document preview canvas" class="ocr-pp-canvas" />

        <!-- After preview clipped by curtain slider -->
        <img
          v-if="showCurtain"
          :src="previewUrl"
          alt="Pre-processed document preview"
          class="ocr-pp-after-img"
          :style="{
            ...afterClipStyle,
            filter: previewUrl === imageUrl ? localFilterStyle : 'none',
            transform: previewUrl === imageUrl && canvasState.rotation.value % 360 !== 0
              ? `rotate(${canvasState.rotation.value}deg)`
              : undefined,
          }"
        />

        <!-- Curtain divider handle -->
        <div
          v-if="showCurtain"
          class="ocr-curtain-divider"
          :style="{ left: `${curtainPercent}%` }"
        >
          <div
            class="ocr-curtain-knob ocr-pp-curtain-knob"
            aria-hidden="true"
            @pointerdown.stop="onCurtainPointerDown"
          >
            ↔
          </div>
        </div>

        <!-- Crop overlay -->
        <div
          v-if="cropBox"
          tabindex="0"
          role="application"
          aria-roledescription="resizable crop region"
          class="ocr-pp-crop-box ocr-pp-crop-interactive ocr-focus-ring"
          :style="boxStyle(cropBox)"
          :aria-label="`Selected crop region: x ${Math.round(cropBox.x * 100)}%, y ${Math.round(cropBox.y * 100)}%, width ${Math.round(cropBox.w * 100)}%, height ${Math.round(cropBox.h * 100)}%`"
          :aria-describedby="boxMoveHintId"
          @keydown.stop="onCropKeydown"
        />

        <!-- Redaction boxes -->
        <div
          v-for="box in pageRedactionBoxes"
          :key="box.id"
          role="group"
          :aria-label="`Redaction box: ${box.label ?? box.id}`"
          class="ocr-pattern-redacted ocr-pp-redaction-box"
          :style="boxStyle(box.bbox)"
        >
          <button
            :ref="(el) => setRedactionAdjustRef(box.id, el)"
            type="button"
            class="ocr-pp-redaction-adjust ocr-focus-ring"
            :aria-label="`Adjust ${box.label ?? box.id}`"
            :aria-describedby="boxMoveHintId"
            @pointerdown.stop
            @keydown.stop="onRedactionKeydown(box, $event)"
          />
          <button
            type="button"
            class="ocr-pp-redaction-remove ocr-focus-ring"
            :aria-label="`Remove redaction ${box.label ?? box.id}`"
            @pointerdown.stop
            @click.stop="removeRedactionBoxAndRestoreFocus(box.id)"
          >
            ×
          </button>
        </div>

        <!-- Active drag draft -->
        <div
          v-if="draftRect"
          class="ocr-pp-draft-box"
          :class="activeTool === 'redact' ? 'ocr-pattern-redacted' : 'ocr-pp-crop-box'"
          :style="boxStyle(draftRect)"
        />

        <!-- 4-point dewarp polygon & handles -->
        <template v-if="activeTool === 'dewarp'">
          <svg
            class="ocr-pp-svg"
            viewBox="0 0 100 100"
            preserveAspectRatio="none"
            aria-hidden="true"
          >
            <polygon
              :points="polygonPointsSvg"
              fill="rgba(29, 78, 216, 0.12)"
              stroke="var(--ocr-accent)"
              stroke-width="0.6"
              vector-effect="non-scaling-stroke"
            />
          </svg>

          <button
            v-for="(pt, idx) in quadPoints"
            :key="`corner-${idx}`"
            type="button"
            class="ocr-pp-corner-handle ocr-focus-ring"
            :style="{ left: `${pt.x * 100}%`, top: `${pt.y * 100}%` }"
            :aria-label="`${idx + 1}: ${CORNER_LABELS[idx] ?? 'Corner'}: x ${Math.round(pt.x * 100)}%, y ${Math.round(pt.y * 100)}%`"
            :aria-describedby="cornerMoveHintId"
            @pointerdown.stop="onCornerPointerDown(idx as 0 | 1 | 2 | 3)"
            @keydown="onCornerKeydown(idx as 0 | 1 | 2 | 3, $event)"
          >
            {{ idx + 1 }}
          </button>
        </template>
      </div>
    </div>

    <!-- Accessible Before/After curtain slider control -->
    <div v-if="showCurtain" class="ocr-pp-curtain-bar">
      <label :for="curtainInputId" class="ocr-label ocr-pp-curtain-label">
        Before / After split
      </label>
      <input
        :id="curtainInputId"
        v-model.number="curtainPercent"
        type="range"
        min="0"
        max="100"
        step="1"
        class="ocr-pp-range ocr-focus-ring"
      />
      <span class="ocr-tabular ocr-subtle ocr-pp-curtain-value">{{ curtainPercent }}%</span>
    </div>
  </section>
</template>

<style scoped>
.ocr-preprocess {
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.ocr-pp-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.625rem 0.75rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-pp-tools,
.ocr-pp-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-pp-select {
  width: auto;
  min-height: 1.75rem;
  padding: 0.1875rem 0.5rem;
  font-size: 0.75rem;
}

.ocr-pp-alert {
  margin: 0.625rem 0.75rem 0;
}

.ocr-pp-viewport {
  border: 0;
  border-radius: 0;
  padding: 1.5rem;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 18rem;
  overflow: auto;
}

.ocr-pp-skeleton {
  width: 100%;
  max-width: 28rem;
  height: 22rem;
}

.ocr-pp-stage {
  position: relative;
  width: 100%;
  max-width: 44rem;
  background-color: var(--ocr-surface);
  box-shadow: var(--ocr-shadow-sm);
  user-select: none;
  touch-action: none;
}

.ocr-pp-cursor-cross {
  cursor: crosshair;
}

.ocr-pp-canvas,
.ocr-pp-after-img {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: contain;
  display: block;
}

.ocr-pp-after-img {
  pointer-events: none;
}

.ocr-pp-curtain-knob {
  pointer-events: auto;
  cursor: ew-resize;
  font-size: 0.875rem;
  font-weight: 700;
}

.ocr-pp-crop-box {
  position: absolute;
  border: 2px dashed var(--ocr-accent);
  background-color: rgba(29, 78, 216, 0.12);
  pointer-events: none;
}

.ocr-pp-crop-interactive {
  pointer-events: auto;
}

.ocr-pp-draft-box {
  position: absolute;
  pointer-events: none;
}

.ocr-pp-redaction-box {
  position: absolute;
  display: flex;
  align-items: flex-start;
  justify-content: flex-end;
}

.ocr-pp-redaction-adjust {
  position: absolute;
  inset: 0;
  padding: 0;
  border: 0;
  background: transparent;
  cursor: default;
}

.ocr-pp-redaction-remove {
  position: relative;
  z-index: 1;
  width: 1.5rem;
  height: 1.5rem;
  margin: 2px;
  border: 1px solid var(--ocr-redaction-border);
  border-radius: 9999px;
  background-color: var(--ocr-surface);
  color: var(--ocr-text);
  font-size: 0.875rem;
  font-weight: 700;
  line-height: 1;
  cursor: pointer;
}

.ocr-pp-svg {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  pointer-events: none;
}

.ocr-pp-corner-handle {
  position: absolute;
  transform: translate(-50%, -50%);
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
}

.ocr-pp-corner-handle:active {
  cursor: grabbing;
}

.ocr-pp-curtain-bar {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.5rem 0.875rem;
  border-top: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-pp-curtain-label {
  margin: 0;
  white-space: nowrap;
}

.ocr-pp-range {
  flex: 1;
  accent-color: var(--ocr-accent);
}

.ocr-pp-curtain-value {
  min-width: 2.5rem;
  text-align: right;
  font-size: 0.75rem;
}
</style>
