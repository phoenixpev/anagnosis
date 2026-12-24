/**
 * Client-side document image dewarping utilities:
 * - 4-corner perspective rectification via homography
 * - 2-pass integral-image adaptive-ink book-page curvature flattening
 */

import type { Point2D, QuadPoints } from '../types';
import {
  applyPerspectiveTransform,
  clamp,
  computePerspectiveHomography,
  defaultQuadForRect,
} from './geometry';

const MAX_OUTPUT_PIXELS = 4_000_000;
const MIN_OUTPUT_SIDE = 16;
const DEFAULT_MAX_SIDE = 2048;
const DEFAULT_MIME_TYPE = 'image/png';
const DEFAULT_QUALITY = 0.92;
const ANALYSIS_MAX_WIDTH = 380;
const BOX_MEAN_RADIUS = 6;
const DARK_MARGIN_LUMA_THRESHOLD = 115;
const INK_NOISE_FLOOR = 9;
const INK_MAX_VALUE = 50;
const DEFAULT_NUM_STRIPS = 14;
const MIN_STRIPS = 8;
const MAX_STRIPS = 20;
const STRIP_RANGE_START = 0.14;
const STRIP_RANGE_END = 0.86;
const DEFAULT_MAX_LAG_PX = 12;
const DEFAULT_MIN_CORRELATION = 0.35;
const MIN_OVERLAP_RATIO = 0.55;
const MAX_NORMALIZED_SHIFT = 0.08;
const MIN_APPLIED_SHIFT_PX = 2.0;

const BOOK_BANDS: ReadonlyArray<readonly [number, number]> = [
  [0.03, 0.25],
  [0.25, 0.48],
  [0.48, 0.72],
  [0.72, 0.94],
];

export interface AutoDewarpOptions {
  maxSide?: number;
  numStrips?: number;
  maxLagPx?: number;
  minCorrelation?: number;
  mimeType?: string;
  quality?: number;
}

export interface AutoDewarpResult {
  blob: Blob;
  previewUrl: string;
  width: number;
  height: number;
  maxShiftPx: number;
  applied: boolean;
}

export interface PerspectiveWarpOptions {
  maxSide?: number;
  mimeType?: string;
  quality?: number;
}

export interface PerspectiveWarpResult {
  blob: Blob;
  previewUrl: string;
  width: number;
  height: number;
}

export type DewarpFromUrlOptions =
  | ({ mode: 'auto_book' } & AutoDewarpOptions)
  | ({ mode: 'perspective'; quad: QuadPoints } & PerspectiveWarpOptions);

export type DewarpFromUrlResult = AutoDewarpResult | PerspectiveWarpResult;

export interface BookCurvatureBand {
  centerY: number;
  coeffs: [number, number, number];
}

export interface BookCurvatureFieldOptions {
  numStrips?: number;
  maxLagPx?: number;
  minCorrelation?: number;
}

export interface BookCurvatureField {
  width: number;
  height: number;
  pass1Bands: BookCurvatureBand[];
  pass2Bands: BookCurvatureBand[];
  maxShiftNorm: number;
  maxShiftPx: number;
  evaluateShiftNormalized: (xNorm: number, yNorm: number) => number;
}

/**
 * Returns true when all 4 normalized corners match the unit rectangle within `epsilon`.
 */
export function isIdentityQuad(quad: QuadPoints, epsilon = 0.005): boolean {
  const identity = defaultQuadForRect(1, 1);

  for (let i = 0; i < 4; i += 1) {
    const pt = quad[i];
    const ref = identity[i];
    if (pt === undefined || ref === undefined) {
      return false;
    }
    if (Math.abs(pt.x - ref.x) > epsilon || Math.abs(pt.y - ref.y) > epsilon) {
      return false;
    }
  }

  return true;
}

function getSourceDimensions(source: HTMLImageElement | HTMLCanvasElement): {
  width: number;
  height: number;
} {
  if (typeof HTMLCanvasElement !== 'undefined' && source instanceof HTMLCanvasElement) {
    return {
      width: source.width,
      height: source.height,
    };
  }

  const img = source as HTMLImageElement;
  return {
    width: img.naturalWidth || img.width,
    height: img.naturalHeight || img.height,
  };
}

function clampOutputDimensions(
  rawWidth: number,
  rawHeight: number,
  maxSide: number,
): { width: number; height: number } {
  const safeMaxSide = Math.max(MIN_OUTPUT_SIDE, Math.round(maxSide));
  let width = Math.max(MIN_OUTPUT_SIDE, rawWidth);
  let height = Math.max(MIN_OUTPUT_SIDE, rawHeight);

  const longest = Math.max(width, height);
  if (longest > safeMaxSide) {
    const scale = safeMaxSide / longest;
    width *= scale;
    height *= scale;
  }

  const pixels = width * height;
  if (pixels > MAX_OUTPUT_PIXELS) {
    const scale = Math.sqrt(MAX_OUTPUT_PIXELS / pixels);
    width *= scale;
    height *= scale;
  }

  return {
    width: Math.max(MIN_OUTPUT_SIDE, Math.round(width)),
    height: Math.max(MIN_OUTPUT_SIDE, Math.round(height)),
  };
}

function createCanvas(width: number, height: number): {
  canvas: HTMLCanvasElement;
  ctx: CanvasRenderingContext2D;
} {
  if (typeof document === 'undefined') {
    throw new Error('Canvas dewarping requires a browser DOM environment.');
  }

  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, Math.round(width));
  canvas.height = Math.max(1, Math.round(height));

  const ctx = canvas.getContext('2d');
  if (ctx === null) {
    throw new Error('Unable to acquire 2D canvas context for dewarping.');
  }

  return { canvas, ctx };
}

function canvasToBlob(
  canvas: HTMLCanvasElement,
  mimeType: string,
  quality: number,
): Promise<Blob> {
  return new Promise<Blob>((resolve, reject) => {
    canvas.toBlob(
      (blob) => {
        if (blob === null) {
          reject(new Error('Failed to encode dewarped canvas image.'));
          return;
        }
        resolve(blob);
      },
      mimeType,
      clamp(quality, 0, 1),
    );
  });
}

function pointDistance(a: Point2D, b: Point2D): number {
  return Math.hypot(b.x - a.x, b.y - a.y);
}

/**
 * Computes an adaptive ink map using an integral image box mean while ignoring
 * dark background margins and book spines.
 */
function buildAdaptiveInkMap(
  rgba: Uint8ClampedArray,
  width: number,
  height: number,
): Float32Array {
  const count = width * height;
  const luma = new Float32Array(count);
  const stride = width + 1;
  const sat = new Float64Array(stride * (height + 1));

  for (let y = 0; y < height; y += 1) {
    let rowSum = 0;
    const rowOffset = y * width;
    const satRow = (y + 1) * stride;
    const prevSatRow = y * stride;

    for (let x = 0; x < width; x += 1) {
      const idx = rowOffset + x;
      const p = idx * 4;
      const r = rgba[p] ?? 255;
      const g = rgba[p + 1] ?? 255;
      const b = rgba[p + 2] ?? 255;
      const gray = 0.299 * r + 0.587 * g + 0.114 * b;

      luma[idx] = gray;
      rowSum += gray;
      sat[satRow + x + 1] = (sat[prevSatRow + x + 1] ?? 0) + rowSum;
    }
  }

  const ink = new Float32Array(count);
  const radius = BOX_MEAN_RADIUS;

  for (let y = 0; y < height; y += 1) {
    const y0 = Math.max(0, y - radius);
    const y1 = Math.min(height - 1, y + radius);
    const rowOffset = y * width;
    const sy0 = y0 * stride;
    const sy1 = (y1 + 1) * stride;

    for (let x = 0; x < width; x += 1) {
      const x0 = Math.max(0, x - radius);
      const x1 = Math.min(width - 1, x + radius);
      const area = (x1 - x0 + 1) * (y1 - y0 + 1);
      const boxSum =
        (sat[sy1 + x1 + 1] ?? 0) -
        (sat[sy0 + x1 + 1] ?? 0) -
        (sat[sy1 + x0] ?? 0) +
        (sat[sy0 + x0] ?? 0);
      const localMean = boxSum / area;

      if (localMean < DARK_MARGIN_LUMA_THRESHOLD) {
        ink[rowOffset + x] = 0;
        continue;
      }

      const gray = luma[rowOffset + x] ?? localMean;
      ink[rowOffset + x] = clamp(localMean - gray - INK_NOISE_FLOOR, 0, INK_MAX_VALUE);
    }
  }

  return ink;
}

function solveLinearSystem3(matrix: number[][], rhs: number[]): [number, number, number] | null {
  const n = 3;
  const augmented: number[][] = [];

  for (let row = 0; row < n; row += 1) {
    const sourceRow = matrix[row];
    const rhsVal = rhs[row];
    if (sourceRow === undefined || rhsVal === undefined || sourceRow.length !== n) {
      return null;
    }
    augmented.push([...sourceRow, rhsVal]);
  }

  for (let col = 0; col < n; col += 1) {
    let pivotRow = col;
    let pivotAbs = Math.abs(augmented[col]?.[col] ?? 0);

    for (let row = col + 1; row < n; row += 1) {
      const candidate = Math.abs(augmented[row]?.[col] ?? 0);
      if (candidate > pivotAbs) {
        pivotAbs = candidate;
        pivotRow = row;
      }
    }

    if (pivotAbs < 1e-12) {
      return null;
    }

    if (pivotRow !== col) {
      const currentRow = augmented[col];
      const targetRow = augmented[pivotRow];
      if (currentRow === undefined || targetRow === undefined) {
        return null;
      }
      augmented[col] = targetRow;
      augmented[pivotRow] = currentRow;
    }

    const activeRow = augmented[col];
    const pivot = activeRow?.[col];
    if (activeRow === undefined || pivot === undefined || Math.abs(pivot) < 1e-12) {
      return null;
    }

    for (let row = col + 1; row < n; row += 1) {
      const targetRow = augmented[row];
      const targetVal = targetRow?.[col];
      if (targetRow === undefined || targetVal === undefined) {
        return null;
      }

      const factor = targetVal / pivot;
      targetRow[col] = 0;

      for (let k = col + 1; k <= n; k += 1) {
        targetRow[k] = (targetRow[k] ?? 0) - factor * (activeRow[k] ?? 0);
      }
    }
  }

  const solution: [number, number, number] = [0, 0, 0];

  for (let row = n - 1; row >= 0; row -= 1) {
    const activeRow = augmented[row];
    const diag = activeRow?.[row];
    if (activeRow === undefined || diag === undefined || Math.abs(diag) < 1e-12) {
      return null;
    }

    let sum = activeRow[n] ?? 0;
    for (let col = row + 1; col < n; col += 1) {
      sum -= (activeRow[col] ?? 0) * (solution[col] ?? 0);
    }

    const value = sum / diag;
    if (!Number.isFinite(value)) {
      return null;
    }
    solution[row] = value;
  }

  return solution;
}

interface StripCorrelationResult {
  lag: number;
  correlation: number;
}

/**
 * Finds the lag shifting `currProfile` downward relative to `prevProfile`
 * (`currProfile[i + lag] ≈ prevProfile[i]`) via normalized Pearson correlation
 * with parabolic sub-pixel peak interpolation.
 */
function correlateStripProfiles(
  prevProfile: Float32Array,
  currProfile: Float32Array,
  maxLag: number,
  minCorrelation: number,
): StripCorrelationResult | null {
  const length = prevProfile.length;
  const minOverlap = Math.ceil(length * MIN_OVERLAP_RATIO);
  const effectiveMaxLag = Math.min(maxLag, Math.max(0, length - minOverlap));

  const corrSize = effectiveMaxLag * 2 + 1;
  const correlations = new Float64Array(corrSize);
  correlations.fill(Number.NEGATIVE_INFINITY);

  let bestLag = 0;
  let bestCorr = Number.NEGATIVE_INFINITY;

  for (let lag = -effectiveMaxLag; lag <= effectiveMaxLag; lag += 1) {
    const iStart = Math.max(0, -lag);
    const iEnd = Math.min(length, length - lag);
    const overlap = iEnd - iStart;
    if (overlap < minOverlap) {
      continue;
    }

    let sumA = 0;
    let sumB = 0;
    for (let i = iStart; i < iEnd; i += 1) {
      sumA += prevProfile[i] ?? 0;
      sumB += currProfile[i + lag] ?? 0;
    }

    const meanA = sumA / overlap;
    const meanB = sumB / overlap;

    let num = 0;
    let varA = 0;
    let varB = 0;
    for (let i = iStart; i < iEnd; i += 1) {
      const da = (prevProfile[i] ?? 0) - meanA;
      const db = (currProfile[i + lag] ?? 0) - meanB;
      num += da * db;
      varA += da * da;
      varB += db * db;
    }

    const denom = Math.sqrt(varA * varB);
    if (denom <= 1e-9) {
      continue;
    }

    const corr = num / denom;
    correlations[lag + effectiveMaxLag] = corr;

    if (
      corr > bestCorr + 1e-7 ||
      (Math.abs(corr - bestCorr) <= 1e-7 && Math.abs(lag) < Math.abs(bestLag))
    ) {
      bestCorr = corr;
      bestLag = lag;
    }
  }

  if (!Number.isFinite(bestCorr) || bestCorr < minCorrelation) {
    return null;
  }

  let subPixelOffset = 0;
  if (bestLag > -effectiveMaxLag && bestLag < effectiveMaxLag) {
    const rPrev = correlations[bestLag - 1 + effectiveMaxLag] ?? Number.NEGATIVE_INFINITY;
    const rCurr = correlations[bestLag + effectiveMaxLag] ?? Number.NEGATIVE_INFINITY;
    const rNext = correlations[bestLag + 1 + effectiveMaxLag] ?? Number.NEGATIVE_INFINITY;
    if (rPrev > -1.5 && rCurr > -1.5 && rNext > -1.5) {
      const curvature = rPrev - 2 * rCurr + rNext;
      if (curvature < -1e-9) {
        subPixelOffset = clamp((0.5 * (rPrev - rNext)) / curvature, -0.5, 0.5);
      }
    }
  }

  return {
    lag: bestLag + subPixelOffset,
    correlation: bestCorr,
  };
}

function fitWeightedQuadratic(
  xs: readonly number[],
  ys: readonly number[],
  weights: readonly number[],
): [number, number, number] | null {
  if (xs.length < 3 || ys.length !== xs.length || weights.length !== xs.length) {
    return null;
  }

  let wSum = 0;
  let wySum = 0;
  for (let i = 0; i < xs.length; i += 1) {
    const w = weights[i] ?? 0;
    wSum += w;
    wySum += w * (ys[i] ?? 0);
  }
  if (wSum <= 1e-9) {
    return null;
  }

  const meanY = wySum / wSum;
  let s0 = 0;
  let s1 = 0;
  let s2 = 0;
  let s3 = 0;
  let s4 = 0;
  let t0 = 0;
  let t1 = 0;
  let t2 = 0;

  for (let i = 0; i < xs.length; i += 1) {
    const w = weights[i] ?? 0;
    if (w <= 0) {
      continue;
    }
    const u = (xs[i] ?? 0.5) - 0.5;
    const u2 = u * u;
    const y = (ys[i] ?? 0) - meanY;

    s0 += w;
    s1 += w * u;
    s2 += w * u2;
    s3 += w * u2 * u;
    s4 += w * u2 * u2;

    t0 += w * y;
    t1 += w * u * y;
    t2 += w * u2 * y;
  }

  const matrix = [
    [s0, s1, s2],
    [s1, s2 + 1e-8, s3],
    [s2, s3, s4 + 1e-8],
  ];
  const rhs = [t0, t1, t2];

  return solveLinearSystem3(matrix, rhs);
}

function estimatePassBands(
  ink: Float32Array,
  width: number,
  height: number,
  numStrips: number,
  maxLag: number,
  minCorrelation: number,
): BookCurvatureBand[] {
  const bands: BookCurvatureBand[] = [];
  const xStart = width * STRIP_RANGE_START;
  const xEnd = width * STRIP_RANGE_END;
  const step = (xEnd - xStart) / Math.max(1, numStrips - 1);
  const halfWin = Math.max(4, step * 0.9);
  const mid = Math.floor(numStrips / 2);

  for (const [yFrac0, yFrac1] of BOOK_BANDS) {
    const y0 = Math.floor(clamp(yFrac0 * height, 0, height - 1));
    const y1 = Math.ceil(clamp(yFrac1 * height, y0 + 1, height));
    const bh = y1 - y0;
    if (bh < 6) {
      continue;
    }

    const profiles: Float32Array[] = [];
    const stripXNorm: number[] = [];
    const stripEnergies: number[] = [];

    for (let s = 0; s < numStrips; s += 1) {
      const cx = xStart + s * step;
      const sx0 = Math.floor(clamp(cx - halfWin, 0, width - 1));
      const sx1 = Math.ceil(clamp(cx + halfWin, sx0 + 1, width));
      const stripW = Math.max(1, sx1 - sx0);
      const profile = new Float32Array(bh);
      let energy = 0;

      for (let dy = 0; dy < bh; dy += 1) {
        const rowOffset = (y0 + dy) * width;
        let rowSum = 0;
        for (let x = sx0; x < sx1; x += 1) {
          rowSum += ink[rowOffset + x] ?? 0;
        }
        const meanInk = rowSum / stripW;
        profile[dy] = meanInk;
        energy += meanInk;
      }

      profiles.push(profile);
      stripXNorm.push(cx / width);
      stripEnergies.push(energy);
    }

    const midProfile = profiles[mid];
    const midEnergy = stripEnergies[mid] ?? 0;
    if (midProfile === undefined || midEnergy <= 1e-3) {
      continue;
    }

    const cumShift = new Float64Array(numStrips);
    const weights = new Float64Array(numStrips);
    const valid = new Uint8Array(numStrips);

    cumShift[mid] = 0;
    weights[mid] = Math.log1p(midEnergy);
    valid[mid] = 1;

    // March outward to the right from anchor strip.
    let anchorRight = mid;
    for (let s = mid + 1; s < numStrips; s += 1) {
      if (s - anchorRight > 2) {
        break;
      }
      const prevProfile = profiles[anchorRight];
      const currProfile = profiles[s];
      const energy = stripEnergies[s] ?? 0;
      if (prevProfile === undefined || currProfile === undefined || energy <= 1e-3) {
        continue;
      }

      const match = correlateStripProfiles(prevProfile, currProfile, maxLag, minCorrelation);
      if (match === null) {
        continue;
      }

      cumShift[s] = (cumShift[anchorRight] ?? 0) + match.lag;
      weights[s] = match.correlation * Math.log1p(energy);
      valid[s] = 1;
      anchorRight = s;
    }

    // March outward to the left from anchor strip.
    let anchorLeft = mid;
    for (let s = mid - 1; s >= 0; s -= 1) {
      if (anchorLeft - s > 2) {
        break;
      }
      const prevProfile = profiles[anchorLeft];
      const currProfile = profiles[s];
      const energy = stripEnergies[s] ?? 0;
      if (prevProfile === undefined || currProfile === undefined || energy <= 1e-3) {
        continue;
      }

      const match = correlateStripProfiles(prevProfile, currProfile, maxLag, minCorrelation);
      if (match === null) {
        continue;
      }

      cumShift[s] = (cumShift[anchorLeft] ?? 0) + match.lag;
      weights[s] = match.correlation * Math.log1p(energy);
      valid[s] = 1;
      anchorLeft = s;
    }

    const xs: number[] = [];
    const ys: number[] = [];
    const ws: number[] = [];

    for (let s = 0; s < numStrips; s += 1) {
      if (valid[s] !== 1) {
        continue;
      }
      xs.push(stripXNorm[s] ?? 0.5);
      ys.push((cumShift[s] ?? 0) / height);
      ws.push(weights[s] ?? 0);
    }

    const coeffs = fitWeightedQuadratic(xs, ys, ws);
    if (coeffs !== null) {
      bands.push({
        centerY: (yFrac0 + yFrac1) * 0.5,
        coeffs,
      });
    }
  }

  return bands;
}

function evaluateBandPoly(band: BookCurvatureBand, xNorm: number): number {
  const u = xNorm - 0.5;
  return band.coeffs[0] + band.coeffs[1] * u + band.coeffs[2] * u * u;
}

function evaluateBandList(
  bands: readonly BookCurvatureBand[],
  xNorm: number,
  yNorm: number,
): number {
  const first = bands[0];
  if (first === undefined) {
    return 0;
  }

  if (bands.length === 1 || yNorm <= first.centerY) {
    return evaluateBandPoly(first, xNorm);
  }

  const last = bands[bands.length - 1];
  if (last === undefined || yNorm >= last.centerY) {
    return evaluateBandPoly(last ?? first, xNorm);
  }

  for (let i = 0; i < bands.length - 1; i += 1) {
    const low = bands[i];
    const high = bands[i + 1];
    if (low === undefined || high === undefined) {
      continue;
    }
    if (yNorm >= low.centerY && yNorm <= high.centerY) {
      const span = high.centerY - low.centerY;
      const t = span > 1e-6 ? (yNorm - low.centerY) / span : 0;
      return evaluateBandPoly(low, xNorm) * (1 - t) + evaluateBandPoly(high, xNorm) * t;
    }
  }

  return evaluateBandPoly(last, xNorm);
}

function warpInkGridVertically(
  ink: Float32Array,
  width: number,
  height: number,
  bands: readonly BookCurvatureBand[],
): Float32Array {
  const warped = new Float32Array(width * height);

  for (let x = 0; x < width; x += 1) {
    const xNorm = x / width;

    for (let y = 0; y < height; y += 1) {
      const shiftNorm = clamp(
        evaluateBandList(bands, xNorm, y / height),
        -MAX_NORMALIZED_SHIFT,
        MAX_NORMALIZED_SHIFT,
      );
      const srcY = y + shiftNorm * height;

      if (srcY < 0 || srcY > height - 1) {
        warped[y * width + x] = 0;
        continue;
      }

      const y0 = Math.floor(srcY);
      const y1 = Math.min(height - 1, y0 + 1);
      const fy = srcY - y0;
      const v0 = ink[y0 * width + x] ?? 0;
      const v1 = ink[y1 * width + x] ?? 0;
      warped[y * width + x] = v0 * (1 - fy) + v1 * fy;
    }
  }

  return warped;
}

/**
 * Pure, canvas-free 2-pass book-page curvature estimator operating on an adaptive ink map.
 */
export function estimateBookCurvatureField(
  ink: Float32Array,
  width: number,
  height: number,
  options: BookCurvatureFieldOptions = {},
): BookCurvatureField {
  const zeroField: BookCurvatureField = {
    width,
    height,
    pass1Bands: [],
    pass2Bands: [],
    maxShiftNorm: 0,
    maxShiftPx: 0,
    evaluateShiftNormalized: () => 0,
  };

  if (width < 16 || height < 16 || ink.length < width * height) {
    return zeroField;
  }

  const numStrips = Math.round(
    clamp(options.numStrips ?? DEFAULT_NUM_STRIPS, MIN_STRIPS, MAX_STRIPS),
  );
  const maxLag1 = Math.max(2, Math.round(options.maxLagPx ?? DEFAULT_MAX_LAG_PX));
  const maxLag2 = Math.max(4, Math.round(maxLag1 / 2));
  const minCorrelation = clamp(options.minCorrelation ?? DEFAULT_MIN_CORRELATION, 0.05, 0.99);

  const pass1Bands = estimatePassBands(ink, width, height, numStrips, maxLag1, minCorrelation);
  if (pass1Bands.length === 0) {
    return zeroField;
  }

  const warpedInk = warpInkGridVertically(ink, width, height, pass1Bands);
  const pass2Bands = estimatePassBands(
    warpedInk,
    width,
    height,
    numStrips,
    maxLag2,
    minCorrelation,
  );

  const evaluateShiftNormalized = (xNorm: number, yNorm: number): number => {
    const s2 = evaluateBandList(pass2Bands, xNorm, yNorm);
    const s1 = evaluateBandList(pass1Bands, xNorm, yNorm + s2);
    return clamp(s2 + s1, -MAX_NORMALIZED_SHIFT, MAX_NORMALIZED_SHIFT);
  };

  let maxShiftNorm = 0;
  const sampleSteps = 32;
  for (let sy = 0; sy <= sampleSteps; sy += 1) {
    const yNorm = sy / sampleSteps;
    for (let sx = 0; sx <= sampleSteps; sx += 1) {
      const xNorm = sx / sampleSteps;
      const absShift = Math.abs(evaluateShiftNormalized(xNorm, yNorm));
      if (absShift > maxShiftNorm) {
        maxShiftNorm = absShift;
      }
    }
  }

  return {
    width,
    height,
    pass1Bands,
    pass2Bands,
    maxShiftNorm,
    maxShiftPx: maxShiftNorm * height,
    evaluateShiftNormalized,
  };
}

function samplePaperColor(
  data: Uint8ClampedArray,
  width: number,
  height: number,
): [number, number, number] {
  const cx = Math.floor(clamp(width * 0.5, 0, width - 1));
  const cy = Math.floor(clamp(height * 0.02, 0, height - 1));

  let rSum = 0;
  let gSum = 0;
  let bSum = 0;
  let count = 0;

  for (let dy = -1; dy <= 1; dy += 1) {
    const y = Math.floor(clamp(cy + dy, 0, height - 1));
    for (let dx = -2; dx <= 2; dx += 1) {
      const x = Math.floor(clamp(cx + dx, 0, width - 1));
      const p = (y * width + x) * 4;
      rSum += data[p] ?? 255;
      gSum += data[p + 1] ?? 255;
      bSum += data[p + 2] ?? 255;
      count += 1;
    }
  }

  if (count === 0) {
    return [255, 255, 255];
  }

  return [
    Math.round(clamp(rSum / count, 0, 255)),
    Math.round(clamp(gSum / count, 0, 255)),
    Math.round(clamp(bSum / count, 0, 255)),
  ];
}

/**
 * Rectifies a quadrilateral region of `source` into a flat rectangular image
 * using inverse homography mapping and bilinear RGB interpolation.
 */
export async function warpImagePerspective(
  source: HTMLImageElement | HTMLCanvasElement,
  quad: QuadPoints,
  options: PerspectiveWarpOptions = {},
): Promise<PerspectiveWarpResult> {
  const { width: srcW, height: srcH } = getSourceDimensions(source);
  if (srcW <= 0 || srcH <= 0) {
    throw new Error('Cannot apply perspective warp to an empty image source.');
  }

  const maxSide = options.maxSide ?? DEFAULT_MAX_SIDE;
  const mimeType = options.mimeType ?? DEFAULT_MIME_TYPE;
  const quality = options.quality ?? DEFAULT_QUALITY;

  const fullCorners: QuadPoints = [
    { x: quad[0].x * (srcW - 1), y: quad[0].y * (srcH - 1) },
    { x: quad[1].x * (srcW - 1), y: quad[1].y * (srcH - 1) },
    { x: quad[2].x * (srcW - 1), y: quad[2].y * (srcH - 1) },
    { x: quad[3].x * (srcW - 1), y: quad[3].y * (srcH - 1) },
  ];

  const topWidth = pointDistance(fullCorners[0], fullCorners[1]);
  const bottomWidth = pointDistance(fullCorners[3], fullCorners[2]);
  const leftHeight = pointDistance(fullCorners[0], fullCorners[3]);
  const rightHeight = pointDistance(fullCorners[1], fullCorners[2]);

  const { width: dstW, height: dstH } = clampOutputDimensions(
    Math.max(topWidth, bottomWidth),
    Math.max(leftHeight, rightHeight),
    maxSide,
  );

  const readDims =
    srcW * srcH > MAX_OUTPUT_PIXELS
      ? clampOutputDimensions(srcW, srcH, Math.max(srcW, srcH))
      : { width: srcW, height: srcH };

  const { ctx: srcCtx } = createCanvas(readDims.width, readDims.height);
  srcCtx.drawImage(source, 0, 0, readDims.width, readDims.height);
  const srcData = srcCtx.getImageData(0, 0, readDims.width, readDims.height).data;

  const srcCorners: QuadPoints = [
    { x: quad[0].x * (readDims.width - 1), y: quad[0].y * (readDims.height - 1) },
    { x: quad[1].x * (readDims.width - 1), y: quad[1].y * (readDims.height - 1) },
    { x: quad[2].x * (readDims.width - 1), y: quad[2].y * (readDims.height - 1) },
    { x: quad[3].x * (readDims.width - 1), y: quad[3].y * (readDims.height - 1) },
  ];
  const dstCorners: QuadPoints = [
    { x: 0, y: 0 },
    { x: dstW - 1, y: 0 },
    { x: dstW - 1, y: dstH - 1 },
    { x: 0, y: dstH - 1 },
  ];

  const homography = computePerspectiveHomography(dstCorners, srcCorners);
  if (homography === null) {
    throw new Error('Degenerate perspective quad; could not compute homography matrix.');
  }

  const { canvas: outCanvas, ctx: outCtx } = createCanvas(dstW, dstH);
  const outImage = outCtx.createImageData(dstW, dstH);
  const outData = outImage.data;
  const maxSrcX = readDims.width - 1;
  const maxSrcY = readDims.height - 1;

  for (let dy = 0; dy < dstH; dy += 1) {
    for (let dx = 0; dx < dstW; dx += 1) {
      const dstIdx = (dy * dstW + dx) * 4;
      const mapped = applyPerspectiveTransform(homography, { x: dx, y: dy });

      if (
        mapped === null ||
        mapped.x < 0 ||
        mapped.x > maxSrcX ||
        mapped.y < 0 ||
        mapped.y > maxSrcY
      ) {
        outData[dstIdx] = 255;
        outData[dstIdx + 1] = 255;
        outData[dstIdx + 2] = 255;
        outData[dstIdx + 3] = 255;
        continue;
      }

      const x0 = Math.floor(mapped.x);
      const y0 = Math.floor(mapped.y);
      const x1 = Math.min(maxSrcX, x0 + 1);
      const y1 = Math.min(maxSrcY, y0 + 1);
      const fx = mapped.x - x0;
      const fy = mapped.y - y0;
      const invFx = 1 - fx;
      const invFy = 1 - fy;

      const w00 = invFx * invFy;
      const w10 = fx * invFy;
      const w01 = invFx * fy;
      const w11 = fx * fy;

      const i00 = (y0 * readDims.width + x0) * 4;
      const i10 = (y0 * readDims.width + x1) * 4;
      const i01 = (y1 * readDims.width + x0) * 4;
      const i11 = (y1 * readDims.width + x1) * 4;

      outData[dstIdx] = Math.round(
        (srcData[i00] ?? 255) * w00 +
          (srcData[i10] ?? 255) * w10 +
          (srcData[i01] ?? 255) * w01 +
          (srcData[i11] ?? 255) * w11,
      );
      outData[dstIdx + 1] = Math.round(
        (srcData[i00 + 1] ?? 255) * w00 +
          (srcData[i10 + 1] ?? 255) * w10 +
          (srcData[i01 + 1] ?? 255) * w01 +
          (srcData[i11 + 1] ?? 255) * w11,
      );
      outData[dstIdx + 2] = Math.round(
        (srcData[i00 + 2] ?? 255) * w00 +
          (srcData[i10 + 2] ?? 255) * w10 +
          (srcData[i01 + 2] ?? 255) * w01 +
          (srcData[i11 + 2] ?? 255) * w11,
      );
      outData[dstIdx + 3] = 255;
    }
  }

  outCtx.putImageData(outImage, 0, 0);
  const blob = await canvasToBlob(outCanvas, mimeType, quality);

  return {
    blob,
    previewUrl: URL.createObjectURL(blob),
    width: dstW,
    height: dstH,
  };
}

/**
 * Automatically detects and flattens curved book-page text lines using a 2-pass
 * adaptive-ink strip cross-correlation field and a single bilinear vertical warp pass.
 */
export async function autoDewarpBookPage(
  source: HTMLImageElement | HTMLCanvasElement,
  options: AutoDewarpOptions = {},
): Promise<AutoDewarpResult> {
  const { width: srcW, height: srcH } = getSourceDimensions(source);
  if (srcW <= 0 || srcH <= 0) {
    throw new Error('Cannot auto-dewarp an empty image source.');
  }

  const maxSide = options.maxSide ?? DEFAULT_MAX_SIDE;
  const mimeType = options.mimeType ?? DEFAULT_MIME_TYPE;
  const quality = options.quality ?? DEFAULT_QUALITY;

  const { width: dstW, height: dstH } = clampOutputDimensions(srcW, srcH, maxSide);
  const { canvas: outCanvas, ctx: outCtx } = createCanvas(dstW, dstH);
  outCtx.drawImage(source, 0, 0, dstW, dstH);

  const aw = Math.min(ANALYSIS_MAX_WIDTH, dstW);
  const ah = Math.max(MIN_OUTPUT_SIDE, Math.round(dstH * (aw / dstW)));
  const { ctx: analysisCtx } = createCanvas(aw, ah);
  analysisCtx.drawImage(outCanvas, 0, 0, aw, ah);
  const analysisRgba = analysisCtx.getImageData(0, 0, aw, ah).data;

  const ink = buildAdaptiveInkMap(analysisRgba, aw, ah);
  const field = estimateBookCurvatureField(ink, aw, ah, {
    numStrips: options.numStrips,
    maxLagPx: options.maxLagPx,
    minCorrelation: options.minCorrelation,
  });

  const maxShiftPx = field.maxShiftNorm * dstH;
  if (maxShiftPx < MIN_APPLIED_SHIFT_PX) {
    const blob = await canvasToBlob(outCanvas, mimeType, quality);
    return {
      blob,
      previewUrl: URL.createObjectURL(blob),
      width: dstW,
      height: dstH,
      maxShiftPx,
      applied: false,
    };
  }

  const srcImage = outCtx.getImageData(0, 0, dstW, dstH);
  const srcData = srcImage.data;
  const [bgR, bgG, bgB] = samplePaperColor(srcData, dstW, dstH);
  const outImage = outCtx.createImageData(dstW, dstH);
  const outData = outImage.data;
  const maxSrcY = dstH - 1;

  for (let x = 0; x < dstW; x += 1) {
    const xNorm = x / dstW;

    for (let y = 0; y < dstH; y += 1) {
      const dstIdx = (y * dstW + x) * 4;
      const shiftNorm = field.evaluateShiftNormalized(xNorm, y / dstH);
      const srcY = y + shiftNorm * dstH;

      if (srcY < 0 || srcY > maxSrcY) {
        outData[dstIdx] = bgR;
        outData[dstIdx + 1] = bgG;
        outData[dstIdx + 2] = bgB;
        outData[dstIdx + 3] = 255;
        continue;
      }

      const y0 = Math.floor(srcY);
      const y1 = Math.min(maxSrcY, y0 + 1);
      const fy = srcY - y0;
      const invFy = 1 - fy;

      const i0 = (y0 * dstW + x) * 4;
      const i1 = (y1 * dstW + x) * 4;

      outData[dstIdx] = Math.round((srcData[i0] ?? bgR) * invFy + (srcData[i1] ?? bgR) * fy);
      outData[dstIdx + 1] = Math.round(
        (srcData[i0 + 1] ?? bgG) * invFy + (srcData[i1 + 1] ?? bgG) * fy,
      );
      outData[dstIdx + 2] = Math.round(
        (srcData[i0 + 2] ?? bgB) * invFy + (srcData[i1 + 2] ?? bgB) * fy,
      );
      outData[dstIdx + 3] = 255;
    }
  }

  outCtx.putImageData(outImage, 0, 0);
  const blob = await canvasToBlob(outCanvas, mimeType, quality);

  return {
    blob,
    previewUrl: URL.createObjectURL(blob),
    width: dstW,
    height: dstH,
    maxShiftPx,
    applied: true,
  };
}

function loadImageElement(imageUrl: string): Promise<HTMLImageElement> {
  return new Promise<HTMLImageElement>((resolve, reject) => {
    const img = new Image();
    img.crossOrigin = 'anonymous';
    img.onload = () => resolve(img);
    img.onerror = () => {
      // Fallback without CORS if host rejects anonymous cross-origin image headers.
      const fallback = new Image();
      fallback.onload = () => resolve(fallback);
      fallback.onerror = () => {
        reject(new Error('Could not load document image for dewarping.'));
      };
      fallback.src = imageUrl;
    };
    img.src = imageUrl;
  });
}

/**
 * Loads an image from `imageUrl` and applies either automatic book-curve flattening
 * or 4-corner perspective rectification.
 */
export async function dewarpImageFromUrl(
  imageUrl: string,
  options: DewarpFromUrlOptions,
): Promise<DewarpFromUrlResult> {
  if (!imageUrl) {
    throw new Error('Image URL is required for dewarping.');
  }

  const image = await loadImageElement(imageUrl);

  if (options.mode === 'auto_book') {
    return autoDewarpBookPage(image, {
      maxSide: options.maxSide,
      numStrips: options.numStrips,
      maxLagPx: options.maxLagPx,
      minCorrelation: options.minCorrelation,
      mimeType: options.mimeType,
      quality: options.quality,
    });
  }

  return warpImagePerspective(image, options.quad, {
    maxSide: options.maxSide,
    mimeType: options.mimeType,
    quality: options.quality,
  });
}
