/**
 * Pure client-side camera capture quality estimators operating on `ImageData`
 * with zero external dependencies: Laplacian variance blur score, saturated glare
 * ratio, mean luminance, and burst sharpest-frame selection.
 */

import type { CameraQualityHint, CameraQualityMetrics } from '../types';

export const DEFAULT_BLUR_VARIANCE_THRESHOLD = 100 as const;
export const DEFAULT_GLARE_LUMINANCE_THRESHOLD = 245 as const;
export const DEFAULT_GLARE_RATIO_THRESHOLD = 0.08 as const;
export const DEFAULT_LOW_LIGHT_THRESHOLD = 65 as const;

export interface CameraQualityOptions {
  blurThreshold?: number;
  glareLuminanceThreshold?: number;
  glareRatioThreshold?: number;
  lowLightThreshold?: number;
  stride?: number;
}

export interface SharpestFrameSelection {
  index: number;
  imageData: ImageData;
  metrics: CameraQualityMetrics;
  allMetrics: CameraQualityMetrics[];
}

function clampValue(value: number, min: number, max: number): number {
  if (!Number.isFinite(value)) {
    return min;
  }
  return Math.min(max, Math.max(min, value));
}

function normalizeStride(stride?: number): number {
  if (stride === undefined || !Number.isFinite(stride)) {
    return 1;
  }
  return Math.max(1, Math.floor(stride));
}

function luminanceAt(data: Uint8ClampedArray, byteOffset: number): number {
  const r = data[byteOffset] ?? 0;
  const g = data[byteOffset + 1] ?? 0;
  const b = data[byteOffset + 2] ?? 0;
  return 0.299 * r + 0.587 * g + 0.114 * b;
}

function buildGrayscaleGrid(
  imageData: ImageData,
  stride: number,
): { grid: Float32Array; width: number; height: number } {
  const srcWidth = Math.max(0, Math.floor(imageData.width));
  const srcHeight = Math.max(0, Math.floor(imageData.height));
  const width = Math.ceil(srcWidth / stride);
  const height = Math.ceil(srcHeight / stride);
  const grid = new Float32Array(width * height);
  const pixels = imageData.data;

  for (let gy = 0; gy < height; gy += 1) {
    const sy = gy * stride;
    const rowOffset = sy * srcWidth;
    const dstRow = gy * width;

    for (let gx = 0; gx < width; gx += 1) {
      const sx = gx * stride;
      const byteOffset = (rowOffset + sx) * 4;
      grid[dstRow + gx] = luminanceAt(pixels, byteOffset);
    }
  }

  return { grid, width, height };
}

function computeLaplacianVarianceFromGrid(
  grid: Float32Array,
  width: number,
  height: number,
): number {
  if (width < 3 || height < 3) {
    return 0;
  }

  let count = 0;
  let mean = 0;
  let m2 = 0;

  for (let y = 1; y < height - 1; y += 1) {
    const rowOffset = y * width;
    for (let x = 1; x < width - 1; x += 1) {
      const idx = rowOffset + x;
      const center = grid[idx] ?? 0;
      const top = grid[idx - width] ?? 0;
      const bottom = grid[idx + width] ?? 0;
      const left = grid[idx - 1] ?? 0;
      const right = grid[idx + 1] ?? 0;

      const laplacian = top + bottom + left + right - 4 * center;
      count += 1;
      const delta = laplacian - mean;
      mean += delta / count;
      const delta2 = laplacian - mean;
      m2 += delta * delta2;
    }
  }

  if (count === 0) {
    return 0;
  }

  return Number((m2 / count).toFixed(2));
}

/**
 * Computes the variance of a discrete 4-neighbor Laplacian kernel using Welford's
 * single-pass online algorithm for numerical stability. Higher values indicate sharper edges.
 */
export function estimateLaplacianVariance(
  imageData: ImageData,
  options: { stride?: number } = {},
): number {
  const stride = normalizeStride(options.stride);
  const { grid, width, height } = buildGrayscaleGrid(imageData, stride);
  return computeLaplacianVarianceFromGrid(grid, width, height);
}

/**
 * Estimates the fraction of sampled pixels whose luminance meets or exceeds `luminanceThreshold`.
 */
export function estimateGlareRatio(
  imageData: ImageData,
  luminanceThreshold: number = DEFAULT_GLARE_LUMINANCE_THRESHOLD,
  stride: number = 1,
): number {
  const step = normalizeStride(stride);
  const width = Math.max(0, Math.floor(imageData.width));
  const height = Math.max(0, Math.floor(imageData.height));
  if (width === 0 || height === 0) {
    return 0;
  }

  const threshold = clampValue(luminanceThreshold, 0, 255);
  const pixels = imageData.data;
  let brightCount = 0;
  let totalCount = 0;

  for (let y = 0; y < height; y += step) {
    const rowOffset = y * width;
    for (let x = 0; x < width; x += step) {
      const byteOffset = (rowOffset + x) * 4;
      if (luminanceAt(pixels, byteOffset) >= threshold) {
        brightCount += 1;
      }
      totalCount += 1;
    }
  }

  if (totalCount === 0) {
    return 0;
  }

  return Number(clampValue(brightCount / totalCount, 0, 1).toFixed(4));
}

/**
 * Computes mean BT.601 luminance in [0, 255].
 */
export function estimateMeanLuminance(imageData: ImageData, stride: number = 1): number {
  const step = normalizeStride(stride);
  const width = Math.max(0, Math.floor(imageData.width));
  const height = Math.max(0, Math.floor(imageData.height));
  if (width === 0 || height === 0) {
    return 0;
  }

  const pixels = imageData.data;
  let sum = 0;
  let totalCount = 0;

  for (let y = 0; y < height; y += step) {
    const rowOffset = y * width;
    for (let x = 0; x < width; x += step) {
      const byteOffset = (rowOffset + x) * 4;
      sum += luminanceAt(pixels, byteOffset);
      totalCount += 1;
    }
  }

  if (totalCount === 0) {
    return 0;
  }

  return Number(clampValue(sum / totalCount, 0, 255).toFixed(2));
}

/**
 * Evaluates sharpness, glare, and lighting metrics for a single captured frame.
 */
export function evaluateCameraQuality(
  imageData: ImageData,
  options: CameraQualityOptions = {},
): CameraQualityMetrics {
  const blurThreshold = options.blurThreshold ?? DEFAULT_BLUR_VARIANCE_THRESHOLD;
  const glareLumThreshold = clampValue(
    options.glareLuminanceThreshold ?? DEFAULT_GLARE_LUMINANCE_THRESHOLD,
    0,
    255,
  );
  const glareRatioThreshold = options.glareRatioThreshold ?? DEFAULT_GLARE_RATIO_THRESHOLD;
  const lowLightThreshold = options.lowLightThreshold ?? DEFAULT_LOW_LIGHT_THRESHOLD;
  const stride = normalizeStride(options.stride);

  const srcWidth = Math.max(0, Math.floor(imageData.width));
  const srcHeight = Math.max(0, Math.floor(imageData.height));
  const width = Math.ceil(srcWidth / stride);
  const height = Math.ceil(srcHeight / stride);
  const grid = new Float32Array(width * height);
  const pixels = imageData.data;

  // Single BT.601 luminance pass computing glare ratio, mean luminance, and grayscale grid together.
  let brightCount = 0;
  let luminanceSum = 0;
  let totalCount = 0;

  for (let gy = 0; gy < height; gy += 1) {
    const sy = gy * stride;
    const rowOffset = sy * srcWidth;
    const dstRow = gy * width;

    for (let gx = 0; gx < width; gx += 1) {
      const sx = gx * stride;
      const byteOffset = (rowOffset + sx) * 4;
      const lum = luminanceAt(pixels, byteOffset);
      grid[dstRow + gx] = lum;
      luminanceSum += lum;
      if (lum >= glareLumThreshold) {
        brightCount += 1;
      }
      totalCount += 1;
    }
  }

  const laplacianVariance = computeLaplacianVarianceFromGrid(grid, width, height);
  const glareRatio =
    totalCount > 0 ? Number(clampValue(brightCount / totalCount, 0, 1).toFixed(4)) : 0;
  const meanLuminance =
    totalCount > 0 ? Number(clampValue(luminanceSum / totalCount, 0, 255).toFixed(2)) : 0;

  const isBlurry = laplacianVariance < blurThreshold;
  const hasGlare = glareRatio >= glareRatioThreshold;
  const isLowLight = meanLuminance < lowLightThreshold;

  const hints: CameraQualityHint[] = [];
  if (isBlurry) {
    hints.push('blurry');
  } else {
    hints.push('sharp');
  }
  if (hasGlare) {
    hints.push('glare');
  }
  if (isLowLight) {
    hints.push('low_light');
  }

  // Normalized 0–100 composite score weighting sharpness strongly while penalizing glare/darkness.
  const sharpnessScore = clampValue((laplacianVariance / Math.max(1, blurThreshold * 2.5)) * 100, 0, 100);
  const glarePenalty = Math.min(40, glareRatio * 200);
  const lowLightPenalty = isLowLight
    ? clampValue(((lowLightThreshold - meanLuminance) / Math.max(1, lowLightThreshold)) * 25, 0, 25)
    : 0;
  const score = Math.round(clampValue(sharpnessScore - glarePenalty - lowLightPenalty, 0, 100));

  return {
    laplacian_variance: laplacianVariance,
    glare_ratio: glareRatio,
    mean_luminance: meanLuminance,
    is_blurry: isBlurry,
    has_glare: hasGlare,
    hints,
    width: Math.max(0, Math.floor(imageData.width)),
    height: Math.max(0, Math.floor(imageData.height)),
    score,
  };
}

/**
 * Selects the sharpest frame from a burst (typically 3 frames), applying a glare penalty
 * so an overexposed frame does not outrank a clean sharp frame.
 */
export function selectSharpestFrame(
  frames: readonly ImageData[],
  options: CameraQualityOptions = {},
): SharpestFrameSelection | null {
  if (frames.length === 0) {
    return null;
  }

  const allMetrics: CameraQualityMetrics[] = [];
  let bestIndex = 0;
  let bestRankScore = -Infinity;
  let bestGlare = Infinity;

  for (let i = 0; i < frames.length; i += 1) {
    const frame = frames[i];
    if (frame === undefined) {
      continue;
    }

    const metrics = evaluateCameraQuality(frame, options);
    allMetrics.push(metrics);

    const glareFactor = 1 - Math.min(0.6, metrics.glare_ratio * 2);
    const rankScore = metrics.laplacian_variance * glareFactor;

    if (
      rankScore > bestRankScore ||
      (rankScore === bestRankScore && metrics.glare_ratio < bestGlare)
    ) {
      bestIndex = i;
      bestRankScore = rankScore;
      bestGlare = metrics.glare_ratio;
    }
  }

  const selectedFrame = frames[bestIndex];
  const selectedMetrics = allMetrics[bestIndex];
  if (selectedFrame === undefined || selectedMetrics === undefined) {
    return null;
  }

  return {
    index: bestIndex,
    imageData: selectedFrame,
    metrics: selectedMetrics,
    allMetrics,
  };
}
