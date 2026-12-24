<script setup lang="ts">
import {
  computed,
  onBeforeUnmount,
  onMounted,
  shallowRef,
  useId,
  useTemplateRef,
  watch,
} from 'vue';
import type { CameraCaptureQualityMeta, CameraQualityMetrics } from '../types';
import {
  evaluateCameraQuality,
} from '../utils/cameraQuality';
import { formatTranslation, resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

const {
  burstFrames = 3,
  facingMode = 'environment',
  translations = null,
} = defineProps<{
  burstFrames?: number;
  facingMode?: 'environment' | 'user';
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  captured: [blob: Blob, qualityMeta: CameraCaptureQualityMeta];
  cancel: [];
}>();

const videoRef = useTemplateRef<HTMLVideoElement>('videoEl');
const fallbackInputRef = useTemplateRef<HTMLInputElement>('fallbackInputEl');
const titleId = useId();
const fallbackInputId = useId();

const t = computed(() => resolveTranslations(translations));

const effectiveBurstFrames = computed<number>(() => {
  if (!Number.isFinite(burstFrames)) {
    return 3;
  }
  return Math.min(10, Math.max(1, Math.round(burstFrames)));
});

const cameraState = shallowRef<'starting' | 'active' | 'captured' | 'stopped' | 'unavailable' | 'denied'>('starting');
const activeFacingMode = shallowRef<'environment' | 'user'>(facingMode);
const hasActiveStream = shallowRef<boolean>(false);
const isCapturing = shallowRef<boolean>(false);
const liveMetrics = shallowRef<CameraQualityMetrics | null>(null);
const statusAnnouncement = shallowRef<string>('');
const errorMessage = shallowRef<string | null>(null);

let activeStream: MediaStream | null = null;
let analysisTimer: ReturnType<typeof setInterval> | null = null;
let burstWaitTimer: ReturnType<typeof setTimeout> | null = null;
let burstWaitResolver: (() => void) | null = null;
let liveAnalysisCanvas: HTMLCanvasElement | null = null;
let liveAnalysisCtx: CanvasRenderingContext2D | null = null;
let streamSeq = 0;
let fallbackSeq = 0;
let captureAborted = false;
let unmounted = false;

const burstHintText = computed<string>(() =>
  formatTranslation(t.value.camera.burst_hint, { count: effectiveBurstFrames.value }),
);

const sharpnessLabel = computed<string | null>(() => {
  if (liveMetrics.value === null) {
    return null;
  }
  return formatTranslation(t.value.camera.metrics_sharpness, {
    value: Math.round(liveMetrics.value.laplacian_variance),
  });
});

const glareLabel = computed<string | null>(() => {
  if (liveMetrics.value === null) {
    return null;
  }
  return formatTranslation(t.value.camera.metrics_glare, {
    percent: Math.round(liveMetrics.value.glare_ratio * 100),
  });
});

interface QualityBadge {
  key: string;
  label: string;
  className: string;
}

const qualityBadges = computed<QualityBadge[]>(() => {
  const metrics = liveMetrics.value;
  if (metrics === null) {
    return [];
  }

  const badges: QualityBadge[] = [];
  for (const hint of metrics.hints) {
    switch (hint) {
      case 'sharp':
        badges.push({
          key: 'sharp',
          label: t.value.camera.quality_sharp,
          className: 'ocr-confidence-high',
        });
        break;
      case 'blurry':
        badges.push({
          key: 'blurry',
          label: t.value.camera.quality_blurry,
          className: 'ocr-severity-warning',
        });
        break;
      case 'glare':
        badges.push({
          key: 'glare',
          label: t.value.camera.quality_glare,
          className: 'ocr-severity-warning',
        });
        break;
      case 'low_light':
        badges.push({
          key: 'low_light',
          label: t.value.camera.quality_low_light,
          className: 'ocr-severity-error',
        });
        break;
    }
  }

  return badges;
});

function clearAnalysisTimer(): void {
  if (analysisTimer !== null) {
    clearInterval(analysisTimer);
    analysisTimer = null;
  }
}

function cancelBurstWait(): void {
  if (burstWaitTimer !== null) {
    clearTimeout(burstWaitTimer);
    burstWaitTimer = null;
  }
  if (burstWaitResolver !== null) {
    const resolve = burstWaitResolver;
    burstWaitResolver = null;
    resolve();
  }
}

function stopTracks(stream: MediaStream | null): void {
  if (stream === null) {
    return;
  }
  const tracks = stream.getTracks();
  tracks.forEach((track) => {
    track.stop();
  });
}

function releaseCanvas(canvas: HTMLCanvasElement | null): void {
  if (canvas === null) {
    return;
  }
  canvas.width = 0;
  canvas.height = 0;
}

function getReusableAnalysisCanvas(
  width: number,
  height: number,
): { canvas: HTMLCanvasElement; ctx: CanvasRenderingContext2D } | null {
  if (typeof document === 'undefined') {
    return null;
  }
  if (liveAnalysisCanvas === null) {
    liveAnalysisCanvas = document.createElement('canvas');
    liveAnalysisCtx = liveAnalysisCanvas.getContext('2d', { willReadFrequently: true });
  }
  if (liveAnalysisCtx === null) {
    return null;
  }
  if (liveAnalysisCanvas.width !== width || liveAnalysisCanvas.height !== height) {
    liveAnalysisCanvas.width = width;
    liveAnalysisCanvas.height = height;
  }
  return { canvas: liveAnalysisCanvas, ctx: liveAnalysisCtx };
}

function stopCamera(): void {
  streamSeq += 1;
  fallbackSeq += 1;
  captureAborted = true;
  clearAnalysisTimer();
  cancelBurstWait();

  stopTracks(activeStream);
  activeStream = null;
  hasActiveStream.value = false;

  const video = videoRef.value;
  if (video !== null) {
    video.srcObject = null;
  }
}

function drawVideoToCanvas(
  video: HTMLVideoElement,
  canvas: HTMLCanvasElement,
  maxWidth: number,
): { width: number; height: number } | null {
  if (video.readyState < 2 || video.videoWidth <= 0 || video.videoHeight <= 0) {
    return null;
  }

  const scale = video.videoWidth > maxWidth ? maxWidth / video.videoWidth : 1;
  const targetWidth = Math.max(3, Math.round(video.videoWidth * scale));
  const targetHeight = Math.max(3, Math.round(video.videoHeight * scale));
  if (canvas.width !== targetWidth || canvas.height !== targetHeight) {
    canvas.width = targetWidth;
    canvas.height = targetHeight;
  }

  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  if (ctx === null) {
    return null;
  }

  ctx.drawImage(video, 0, 0, targetWidth, targetHeight);
  return { width: targetWidth, height: targetHeight };
}

function runLiveQualitySample(): void {
  if (
    isCapturing.value ||
    cameraState.value !== 'active' ||
    (typeof document !== 'undefined' && document.hidden)
  ) {
    return;
  }
  const video = videoRef.value;
  if (video === null || video.readyState < 2 || video.videoWidth <= 0 || video.videoHeight <= 0) {
    return;
  }
  try {
    const scale = video.videoWidth > 320 ? 320 / video.videoWidth : 1;
    const width = Math.max(3, Math.round(video.videoWidth * scale));
    const height = Math.max(3, Math.round(video.videoHeight * scale));
    const analysis = getReusableAnalysisCanvas(width, height);
    if (analysis === null) {
      return;
    }
    analysis.ctx.drawImage(video, 0, 0, width, height);
    const imageData = analysis.ctx.getImageData(0, 0, width, height);
    liveMetrics.value = evaluateCameraQuality(imageData, { stride: 2 });
  } catch {
    // Ignore transient frame read failures while video metadata settles.
  }
}

async function startCamera(): Promise<void> {
  if (unmounted) {
    return;
  }

  stopCamera();
  captureAborted = false;
  errorMessage.value = null;
  liveMetrics.value = null;

  if (
    typeof navigator === 'undefined' ||
    typeof navigator.mediaDevices?.getUserMedia !== 'function'
  ) {
    cameraState.value = 'unavailable';
    errorMessage.value = t.value.camera.unavailable;
    statusAnnouncement.value = '';
    return;
  }

  cameraState.value = 'starting';
  statusAnnouncement.value = t.value.camera.starting;
  const seq = streamSeq;

  try {
    const stream = await navigator.mediaDevices.getUserMedia({
      video: {
        facingMode: { ideal: activeFacingMode.value },
        width: { ideal: 1920 },
        height: { ideal: 1080 },
      },
      audio: false,
    });

    if (unmounted || seq !== streamSeq) {
      stopTracks(stream);
      return;
    }

    activeStream = stream;
    hasActiveStream.value = true;
    const video = videoRef.value;
    if (video !== null) {
      video.srcObject = stream;
      try {
        await video.play();
      } catch {
        // Autoplay may resolve asynchronously once metadata is ready.
      }
    }

    if (unmounted || seq !== streamSeq) {
      stopTracks(stream);
      if (activeStream === stream) {
        activeStream = null;
        hasActiveStream.value = false;
      }
      if (video !== null && video.srcObject === stream) {
        video.srcObject = null;
      }
      return;
    }

    cameraState.value = 'active';
    statusAnnouncement.value = t.value.camera.preview_active;
    clearAnalysisTimer();
    analysisTimer = setInterval(runLiveQualitySample, 600);
    runLiveQualitySample();
  } catch (cause) {
    if (unmounted || seq !== streamSeq) {
      return;
    }
    const isPermissionError =
      (cause instanceof DOMException &&
        (cause.name === 'NotAllowedError' || cause.name === 'PermissionDeniedError')) ||
      (cause instanceof Error &&
        (cause.name === 'NotAllowedError' || cause.name === 'PermissionDeniedError'));

    if (isPermissionError) {
      cameraState.value = 'denied';
      errorMessage.value = t.value.camera.permission_denied;
      statusAnnouncement.value = '';
    } else {
      cameraState.value = 'unavailable';
      errorMessage.value = t.value.camera.unavailable;
      statusAnnouncement.value = '';
    }
  }
}

function waitAbortable(ms: number): Promise<void> {
  return new Promise((resolve) => {
    if (captureAborted || unmounted) {
      resolve();
      return;
    }
    burstWaitResolver = resolve;
    burstWaitTimer = setTimeout(() => {
      burstWaitTimer = null;
      burstWaitResolver = null;
      resolve();
    }, ms);
  });
}

function canvasToBlob(canvas: HTMLCanvasElement): Promise<Blob | null> {
  return new Promise((resolve) => {
    if (typeof canvas.toBlob !== 'function') {
      resolve(null);
      return;
    }
    try {
      canvas.toBlob(
        (blob) => {
          resolve(blob);
        },
        'image/jpeg',
        0.92,
      );
    } catch {
      resolve(null);
    }
  });
}

async function handleCapture(): Promise<void> {
  if (isCapturing.value || cameraState.value !== 'active' || !hasActiveStream.value) {
    return;
  }

  isCapturing.value = true;
  captureAborted = false;
  errorMessage.value = null;
  statusAnnouncement.value = t.value.camera.capturing;

  let bestCanvas: HTMLCanvasElement | null = null;
  let scratchCanvas: HTMLCanvasElement | null = null;

  try {
    const video = videoRef.value;
    if (video === null || typeof document === 'undefined') {
      errorMessage.value = t.value.camera.unavailable;
      statusAnnouncement.value = '';
      return;
    }

    const count = effectiveBurstFrames.value;
    let evaluatedCount = 0;
    let bestIndex = 0;
    let bestMetrics: CameraQualityMetrics | null = null;
    let bestRankScore = -Infinity;
    let bestGlare = Infinity;

    for (let i = 0; i < count; i += 1) {
      if (captureAborted || unmounted) {
        return;
      }
      if (scratchCanvas === null) {
        scratchCanvas = document.createElement('canvas');
      }
      const dims = drawVideoToCanvas(video, scratchCanvas, 1920);
      if (dims !== null) {
        const analysisScale = dims.width > 320 ? 320 / dims.width : 1;
        const analysisWidth = Math.max(3, Math.round(dims.width * analysisScale));
        const analysisHeight = Math.max(3, Math.round(dims.height * analysisScale));
        const analysis = getReusableAnalysisCanvas(analysisWidth, analysisHeight);

        if (analysis !== null) {
          analysis.ctx.drawImage(scratchCanvas, 0, 0, analysisWidth, analysisHeight);
          const imageData = analysis.ctx.getImageData(0, 0, analysisWidth, analysisHeight);
          const metrics = evaluateCameraQuality(imageData, { stride: 2 });
          const frameMetrics: CameraQualityMetrics = {
            ...metrics,
            width: dims.width,
            height: dims.height,
          };
          const glareFactor = 1 - Math.min(0.6, frameMetrics.glare_ratio * 2);
          const rankScore = frameMetrics.laplacian_variance * glareFactor;

          if (
            bestCanvas === null ||
            rankScore > bestRankScore ||
            (rankScore === bestRankScore && frameMetrics.glare_ratio < bestGlare)
          ) {
            const previousBest: HTMLCanvasElement | null = bestCanvas;
            bestCanvas = scratchCanvas;
            scratchCanvas = previousBest;
            bestIndex = evaluatedCount;
            bestMetrics = frameMetrics;
            bestRankScore = rankScore;
            bestGlare = frameMetrics.glare_ratio;
          }
          evaluatedCount += 1;
        }
      }
      if (i < count - 1) {
        await waitAbortable(80);
      }
    }

    if (captureAborted || unmounted) {
      return;
    }

    if (evaluatedCount === 0 || bestCanvas === null || bestMetrics === null) {
      errorMessage.value = t.value.camera.unavailable;
      statusAnnouncement.value = '';
      return;
    }

    const blob = await canvasToBlob(bestCanvas);
    if (captureAborted || unmounted) {
      return;
    }

    if (blob === null) {
      errorMessage.value = t.value.camera.unavailable;
      statusAnnouncement.value = '';
      return;
    }

    const qualityMeta: CameraCaptureQualityMeta = {
      ...bestMetrics,
      burst_frames_evaluated: evaluatedCount,
      selected_frame_index: bestIndex,
      source: evaluatedCount > 1 ? 'camera_burst' : 'camera_single',
    };

    liveMetrics.value = bestMetrics;
    statusAnnouncement.value = formatTranslation(t.value.camera.selected_frame, {
      index: bestIndex + 1,
      total: evaluatedCount,
    });
    stopCamera();
    cameraState.value = 'captured';
    emit('captured', blob, qualityMeta);
  } finally {
    releaseCanvas(scratchCanvas);
    releaseCanvas(bestCanvas);
    isCapturing.value = false;
  }
}

function handleCancel(): void {
  stopCamera();
  cameraState.value = 'stopped';
  statusAnnouncement.value = t.value.camera.cancelled;
  emit('cancel');
}

function handleFlipCamera(): void {
  activeFacingMode.value = activeFacingMode.value === 'environment' ? 'user' : 'environment';
  void startCamera();
}

function openFallbackPicker(): void {
  fallbackInputRef.value?.click();
}

async function evaluateFallbackFile(file: File): Promise<CameraCaptureQualityMeta> {
  const defaultMeta: CameraCaptureQualityMeta = {
    laplacian_variance: 0,
    glare_ratio: 0,
    mean_luminance: 0,
    is_blurry: false,
    has_glare: false,
    hints: [],
    width: 0,
    height: 0,
    score: 0,
    burst_frames_evaluated: 1,
    selected_frame_index: 0,
    source: 'file_fallback',
  };

  if (typeof createImageBitmap !== 'function' || typeof document === 'undefined') {
    return defaultMeta;
  }

  let bitmap: ImageBitmap | null = null;
  let canvas: HTMLCanvasElement | null = null;
  try {
    bitmap = await createImageBitmap(file);
    const scale = bitmap.width > 960 ? 960 / bitmap.width : 1;
    const width = Math.max(3, Math.round(bitmap.width * scale));
    const height = Math.max(3, Math.round(bitmap.height * scale));
    canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    if (ctx === null) {
      return { ...defaultMeta, width: bitmap.width, height: bitmap.height };
    }
    ctx.drawImage(bitmap, 0, 0, width, height);
    const imageData = ctx.getImageData(0, 0, width, height);
    const metrics = evaluateCameraQuality(imageData, { stride: 2 });
    return {
      ...metrics,
      width: bitmap.width,
      height: bitmap.height,
      burst_frames_evaluated: 1,
      selected_frame_index: 0,
      source: 'file_fallback',
    };
  } catch {
    return defaultMeta;
  } finally {
    releaseCanvas(canvas);
    bitmap?.close();
  }
}

async function onFallbackFileChange(event: Event): Promise<void> {
  const input = event.target;
  if (!(input instanceof HTMLInputElement) || input.files === null) {
    return;
  }

  const file = input.files[0];
  input.value = '';
  if (file === undefined) {
    return;
  }

  stopCamera();
  const seq = ++fallbackSeq;
  const qualityMeta = await evaluateFallbackFile(file);
  if (unmounted || seq !== fallbackSeq) {
    return;
  }
  cameraState.value = 'captured';
  statusAnnouncement.value = t.value.camera.photo_selected;
  emit('captured', file, qualityMeta);
}

watch(
  () => facingMode,
  (next) => {
    if (next !== activeFacingMode.value) {
      activeFacingMode.value = next;
      if (cameraState.value === 'active' || cameraState.value === 'starting') {
        void startCamera();
      }
    }
  },
);

onMounted(() => {
  void startCamera();
});

onBeforeUnmount(() => {
  unmounted = true;
  stopCamera();
  releaseCanvas(liveAnalysisCanvas);
  liveAnalysisCanvas = null;
  liveAnalysisCtx = null;
});
</script>

<template>
  <section
    class="ocr-root ocr-panel ocr-camera-shell"
    :aria-labelledby="titleId"
    @keydown.escape="handleCancel"
  >
    <header class="ocr-camera-header">
      <div class="ocr-camera-heading-group">
        <h3 :id="titleId" class="ocr-camera-title">{{ t.camera.title }}</h3>
        <span class="ocr-subtle ocr-camera-subtitle">{{ burstHintText }}</span>
      </div>

      <div v-if="qualityBadges.length > 0" class="ocr-camera-hints">
        <span
          v-for="badge in qualityBadges"
          :key="badge.key"
          class="ocr-pill"
          :class="badge.className"
        >
          {{ badge.label }}
        </span>
      </div>
    </header>

    <!-- Inline error alert while preview remains active -->
    <div
      v-if="errorMessage && cameraState === 'active'"
      class="ocr-banner ocr-severity-error ocr-camera-inline-error"
      role="alert"
    >
      {{ errorMessage }}
    </div>

    <!-- Live viewport + quad guide overlay -->
    <div
      v-if="cameraState === 'active' || cameraState === 'starting'"
      class="ocr-camera-stage"
    >
      <video
        ref="videoEl"
        class="ocr-camera-video"
        autoplay
        playsinline
        muted
        :aria-label="t.camera.preview_label"
      />

      <!-- Document quad framing guide -->
      <svg
        class="ocr-camera-guide-svg"
        viewBox="0 0 100 100"
        preserveAspectRatio="none"
        aria-hidden="true"
      >
        <polygon
          points="10,10 90,10 90,90 10,90"
          class="ocr-camera-guide-frame"
        />
        <polyline points="10,22 10,10 22,10" class="ocr-camera-guide-corner" />
        <polyline points="78,10 90,10 90,22" class="ocr-camera-guide-corner" />
        <polyline points="90,78 90,90 78,90" class="ocr-camera-guide-corner" />
        <polyline points="22,90 10,90 10,78" class="ocr-camera-guide-corner" />
      </svg>

      <div v-if="cameraState === 'starting'" class="ocr-camera-overlay-note">
        <span class="ocr-camera-badge">{{ t.camera.starting }}</span>
      </div>

      <div v-else-if="sharpnessLabel || glareLabel" class="ocr-camera-metrics ocr-tabular">
        <span v-if="sharpnessLabel" class="ocr-camera-badge">{{ sharpnessLabel }}</span>
        <span v-if="glareLabel" class="ocr-camera-badge">{{ glareLabel }}</span>
      </div>
    </div>

    <!-- Fallback when camera unavailable or denied -->
    <div
      v-else-if="cameraState === 'unavailable' || cameraState === 'denied'"
      class="ocr-banner ocr-severity-warning ocr-camera-fallback"
      role="alert"
    >
      <p class="ocr-camera-fallback-text">
        {{ errorMessage ?? t.camera.unavailable }}
      </p>
      <div class="ocr-camera-fallback-actions">
        <button
          type="button"
          class="ocr-btn ocr-btn-primary ocr-camera-btn ocr-focus-ring"
          @click="openFallbackPicker"
        >
          {{ t.camera.fallback_upload }}
        </button>
        <button
          type="button"
          class="ocr-btn ocr-camera-btn ocr-focus-ring"
          @click="startCamera"
        >
          {{ t.camera.retry_camera }}
        </button>
      </div>
    </div>

    <!-- Idle state after capture or manual stop -->
    <div
      v-else
      class="ocr-banner ocr-banner-info ocr-camera-fallback"
      role="status"
    >
      <p class="ocr-camera-fallback-text">
        {{ cameraState === 'captured' ? t.camera.photo_selected : t.camera.cancelled }}
      </p>
      <div class="ocr-camera-fallback-actions">
        <button
          type="button"
          class="ocr-btn ocr-camera-btn ocr-focus-ring"
          @click="startCamera"
        >
          {{ t.camera.retry_camera }}
        </button>
        <button
          type="button"
          class="ocr-btn ocr-camera-btn ocr-focus-ring"
          @click="openFallbackPicker"
        >
          {{ t.camera.fallback_upload }}
        </button>
      </div>
    </div>

    <!-- Hidden file input fallback -->
    <input
      :id="fallbackInputId"
      ref="fallbackInputEl"
      type="file"
      accept="image/*"
      capture="environment"
      class="ocr-sr-only"
      tabindex="-1"
      aria-hidden="true"
      @change="onFallbackFileChange"
    />

    <!-- Action controls -->
    <div class="ocr-camera-actions">
      <button
        type="button"
        class="ocr-btn ocr-btn-primary ocr-camera-btn ocr-focus-ring"
        :disabled="cameraState !== 'active' || !hasActiveStream || isCapturing"
        :aria-busy="isCapturing ? 'true' : undefined"
        @click="handleCapture"
      >
        {{ isCapturing ? t.camera.capturing : t.camera.capture }}
      </button>

      <button
        v-if="cameraState === 'active'"
        type="button"
        class="ocr-btn ocr-camera-btn ocr-focus-ring"
        :disabled="isCapturing"
        @click="handleFlipCamera"
      >
        {{ t.camera.flip_camera }}
      </button>

      <button
        v-if="cameraState === 'active' || cameraState === 'starting'"
        type="button"
        class="ocr-btn ocr-camera-btn ocr-focus-ring"
        :disabled="isCapturing"
        @click="openFallbackPicker"
      >
        {{ t.camera.fallback_upload }}
      </button>

      <button
        type="button"
        class="ocr-btn ocr-camera-btn ocr-camera-cancel ocr-focus-ring"
        @click="handleCancel"
      >
        {{ t.camera.cancel }}
      </button>
    </div>

    <!-- Persistent live region for screen reader announcements -->
    <p class="ocr-sr-only" aria-live="polite" aria-atomic="true">
      {{ statusAnnouncement }}
    </p>
  </section>
</template>

<style scoped>
.ocr-camera-shell {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 1rem;
}

.ocr-camera-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-camera-heading-group {
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
}

.ocr-camera-title {
  margin: 0;
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-camera-subtitle {
  font-size: 0.75rem;
}

.ocr-camera-hints {
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
}

.ocr-camera-stage {
  position: relative;
  width: 100%;
  aspect-ratio: 4 / 3;
  max-height: 28rem;
  overflow: hidden;
  border-radius: var(--ocr-radius-md);
  border: 1px solid var(--ocr-control-border);
  background-color: var(--ocr-camera-stage-bg);
}

.ocr-camera-video {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.ocr-camera-guide-svg {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  pointer-events: none;
}

.ocr-camera-guide-frame {
  fill: none;
  stroke: var(--ocr-camera-guide);
  stroke-width: 0.5;
  stroke-dasharray: 2 2;
  opacity: 0.78;
}

.ocr-camera-guide-corner {
  fill: none;
  stroke: var(--ocr-camera-guide);
  stroke-width: 1.4;
  stroke-linecap: round;
  stroke-linejoin: round;
}

.ocr-camera-overlay-note {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  pointer-events: none;
}

.ocr-camera-metrics {
  position: absolute;
  left: 0.625rem;
  right: 0.625rem;
  bottom: 0.625rem;
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
  pointer-events: none;
}

.ocr-camera-badge {
  display: inline-flex;
  align-items: center;
  padding: 0.1875rem 0.5rem;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid var(--ocr-camera-badge-border);
  background-color: var(--ocr-camera-badge-bg);
  color: var(--ocr-camera-badge-fg);
  font-size: 0.75rem;
  font-weight: 500;
  line-height: 1.125rem;
}

.ocr-camera-fallback {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.625rem;
}

.ocr-camera-fallback-text {
  margin: 0;
  font-size: 0.875rem;
}

.ocr-camera-fallback-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.ocr-camera-inline-error {
  margin: 0;
  font-size: 0.875rem;
}

.ocr-camera-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.ocr-camera-btn {
  min-height: 2.75rem;
  min-width: 5rem;
  padding: 0.5rem 1rem;
}

.ocr-camera-cancel {
  margin-left: auto;
}
</style>
