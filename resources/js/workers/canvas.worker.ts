/**
 * Lightweight offscreen-canvas grayscale, contrast, ink-coverage, and skew estimation worker.
 * Exports pure fallback helpers so environments without Worker/OffscreenCanvas stay functional.
 */

import type {
  CanvasAnalysisMetrics,
  CanvasWorkerRequest,
  CanvasWorkerResponse,
} from '../types';

function computeOtsuThreshold(histogram: Uint32Array, totalPixels: number): number {
  if (totalPixels <= 0) {
    return 128;
  }

  let totalSum = 0;
  for (let i = 0; i < 256; i += 1) {
    totalSum += i * (histogram[i] ?? 0);
  }

  let sumBackground = 0;
  let weightBackground = 0;
  let maxVariance = -1;
  let threshold = 128;

  for (let t = 0; t < 256; t += 1) {
    const count = histogram[t] ?? 0;
    weightBackground += count;
    if (weightBackground === 0) {
      continue;
    }

    const weightForeground = totalPixels - weightBackground;
    if (weightForeground === 0) {
      break;
    }

    sumBackground += t * count;
    const meanBackground = sumBackground / weightBackground;
    const meanForeground = (totalSum - sumBackground) / weightForeground;
    const betweenVariance =
      weightBackground * weightForeground * (meanBackground - meanForeground) ** 2;

    if (betweenVariance > maxVariance) {
      maxVariance = betweenVariance;
      threshold = t;
    }
  }

  return threshold;
}

function estimateSkewAngle(
  binaryInk: Uint8Array,
  width: number,
  height: number,
): number {
  if (width <= 0 || height <= 0) {
    return 0;
  }

  // Downsample sampling grid to keep skew estimation fast even on large pages.
  const stepX = Math.max(1, Math.floor(width / 160));
  const stepY = Math.max(1, Math.floor(height / 160));
  const sampledH = Math.ceil(height / stepY);
  const centerX = width * 0.5;
  const centerY = height * 0.5;

  let bestAngle = 0;
  let bestScore = -1;

  for (let angle = -12; angle <= 12; angle += 1) {
    const radians = (angle * Math.PI) / 180;
    const sinA = Math.sin(radians);
    const cosA = Math.cos(radians);
    const projection = new Int32Array(sampledH);

    for (let y = 0; y < height; y += stepY) {
      const rowOffset = y * width;
      const dy = y - centerY;
      for (let x = 0; x < width; x += stepX) {
        if ((binaryInk[rowOffset + x] ?? 0) === 0) {
          continue;
        }

        const dx = x - centerX;
        const rotatedY = Math.round((dx * sinA + dy * cosA + centerY) / stepY);
        if (rotatedY >= 0 && rotatedY < sampledH) {
          projection[rotatedY] = (projection[rotatedY] ?? 0) + 1;
        }
      }
    }

    let score = 0;
    for (let i = 0; i < sampledH; i += 1) {
      const count = projection[i] ?? 0;
      score += count * count;
    }

    if (score > bestScore) {
      bestScore = score;
      bestAngle = angle;
    }
  }

  return bestAngle;
}

export function analyzeImageData(imageData: ImageData): CanvasAnalysisMetrics {
  const { width, height, data } = imageData;
  const totalPixels = width * height;

  if (totalPixels <= 0) {
    return {
      width,
      height,
      ink_coverage_ratio: 0,
      contrast_ratio: 0,
      skew_angle_degrees: 0,
      otsu_threshold: 128,
    };
  }

  const histogram = new Uint32Array(256);
  const luminances = new Uint8Array(totalPixels);
  let minLum = 255;
  let maxLum = 0;

  for (let i = 0; i < totalPixels; i += 1) {
    const offset = i * 4;
    const r = data[offset] ?? 255;
    const g = data[offset + 1] ?? 255;
    const b = data[offset + 2] ?? 255;
    const lum = Math.min(255, Math.max(0, Math.round(0.299 * r + 0.587 * g + 0.114 * b)));

    luminances[i] = lum;
    histogram[lum] = (histogram[lum] ?? 0) + 1;

    if (lum < minLum) minLum = lum;
    if (lum > maxLum) maxLum = lum;
  }

  const threshold = computeOtsuThreshold(histogram, totalPixels);
  const binaryInk = new Uint8Array(totalPixels);
  let inkPixels = 0;

  for (let i = 0; i < totalPixels; i += 1) {
    if ((luminances[i] ?? 255) < threshold) {
      binaryInk[i] = 1;
      inkPixels += 1;
    }
  }

  return {
    width,
    height,
    ink_coverage_ratio: Number((inkPixels / totalPixels).toFixed(4)),
    contrast_ratio: Number(((maxLum - minLum) / 255).toFixed(4)),
    skew_angle_degrees: estimateSkewAngle(binaryInk, width, height),
    otsu_threshold: threshold,
  };
}

export function applyGrayscaleAndContrast(
  imageData: ImageData,
  contrastFactor = 1.15,
): ImageData {
  const { width, height, data } = imageData;
  const output = new Uint8ClampedArray(data.length);
  const factor = Number.isFinite(contrastFactor) ? Math.max(0.1, contrastFactor) : 1;

  for (let i = 0; i < data.length; i += 4) {
    const r = data[i] ?? 0;
    const g = data[i + 1] ?? 0;
    const b = data[i + 2] ?? 0;
    const a = data[i + 3] ?? 255;
    const lum = 0.299 * r + 0.587 * g + 0.114 * b;
    const adjusted = Math.min(255, Math.max(0, Math.round((lum - 128) * factor + 128)));

    output[i] = adjusted;
    output[i + 1] = adjusted;
    output[i + 2] = adjusted;
    output[i + 3] = a;
  }

  return new ImageData(output, width, height);
}

interface CanvasWorkerScopeLike {
  onmessage: ((event: MessageEvent<CanvasWorkerRequest>) => void) | null;
  postMessage: (message: CanvasWorkerResponse, transfer?: Transferable[]) => void;
}

function isCanvasWorkerRequest(value: unknown): value is CanvasWorkerRequest {
  if (typeof value !== 'object' || value === null) {
    return false;
  }

  const candidate = value as Record<string, unknown>;
  return typeof candidate['type'] === 'string' && typeof candidate['request_id'] === 'string';
}

const workerScope =
  typeof self !== 'undefined' &&
  typeof (self as unknown as { document?: unknown }).document === 'undefined' &&
  typeof self.postMessage === 'function'
    ? (self as unknown as CanvasWorkerScopeLike)
    : null;

if (workerScope !== null) {
  workerScope.onmessage = (event: MessageEvent<CanvasWorkerRequest>): void => {
    const payload: unknown = event.data;
    if (!isCanvasWorkerRequest(payload)) {
      workerScope.postMessage({
        type: 'error',
        request_id: 'unknown',
        message: 'Canvas worker request must include string type and request_id.',
      });
      return;
    }

    try {
      switch (payload.type) {
        case 'analyze': {
          const metrics = analyzeImageData(payload.image_data);
          workerScope.postMessage({
            type: 'analyzed',
            request_id: payload.request_id,
            metrics,
          });
          return;
        }
        case 'grayscale_contrast': {
          const processed = applyGrayscaleAndContrast(payload.image_data, payload.contrast);
          workerScope.postMessage(
            {
              type: 'processed',
              request_id: payload.request_id,
              image_data: processed,
            },
            [processed.data.buffer],
          );
          return;
        }
        default: {
          const exhaustiveCheck: never = payload;
          workerScope.postMessage({
            type: 'error',
            request_id: 'unknown',
            message: `Unsupported canvas worker request: ${String(exhaustiveCheck)}`,
          });
        }
      }
    } catch (error) {
      workerScope.postMessage({
        type: 'error',
        request_id: payload.request_id,
        message: error instanceof Error ? error.message : 'Canvas processing failed.',
      });
    }
  };
}
