/**
 * Client-side document image dewarping utilities:
 * - Automatic curved sheet boundary detection + bilinear Coons Patch unwarping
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
const MIN_SHEET_DIMENSION = 40;
const SHEET_DEFAULT_MIN_CONTRAST = 45;
const SHEET_THRESHOLD_RATIO = 0.32;
const SHEET_MORPH_RADIUS = 3;
const SHEET_MIN_AREA_RATIO = 0.1;
const SHEET_MAX_AREA_RATIO = 0.9;
const SHEET_MAX_BORDER_TOUCH_RATIO = 0.25;
const SHEET_MIN_CONTOUR_POINTS = 80;
const SHEET_MIN_CORNER_ANGLE = 0.35;
const SHEET_MIN_QUAD_AREA = 0.05;
const SHEET_MIN_EDGE_LENGTH = 0.12;
const COONS_SAMPLES = 65;
const COONS_SMOOTH_PASSES = 3;
const AUTO_FLATTEN_ANALYSIS_WIDTH = 260;
const AUTO_FLATTEN_RESIDUAL_THRESHOLD_PX = 6.0;

const CW_DX: readonly number[] = [-1, -1, 0, 1, 1, 1, 0, -1];
const CW_DY: readonly number[] = [0, -1, -1, -1, 0, 1, 1, 1];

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

export type AutoFlattenMethod = 'coons_patch' | 'book_curve' | 'both' | 'none';

export interface CoonsSheet {
  top: readonly Point2D[];
  bottom: readonly Point2D[];
  left: readonly Point2D[];
  right: readonly Point2D[];
  corners: QuadPoints;
}

export interface AutoFlattenOptions {
  maxSide?: number;
  analysisWidth?: number;
  minContrast?: number;
  residualCurveThresholdPx?: number;
  numStrips?: number;
  maxLagPx?: number;
  minCorrelation?: number;
  mimeType?: string;
  quality?: number;
}

export interface AutoFlattenResult {
  blob: Blob;
  previewUrl: string;
  width: number;
  height: number;
  applied: boolean;
  method: AutoFlattenMethod;
  maxShiftPx: number;
  corners: QuadPoints | null;
}

export type DewarpFromUrlOptions =
  | ({ mode: 'auto_flatten' } & AutoFlattenOptions)
  | ({ mode: 'auto_book' } & AutoDewarpOptions)
  | ({ mode: 'perspective'; quad: QuadPoints } & PerspectiveWarpOptions);

export type DewarpFromUrlResult = AutoFlattenResult | AutoDewarpResult | PerspectiveWarpResult;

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

function cloneQuad(quad: QuadPoints): QuadPoints {
  return [
    { x: quad[0].x, y: quad[0].y },
    { x: quad[1].x, y: quad[1].y },
    { x: quad[2].x, y: quad[2].y },
    { x: quad[3].x, y: quad[3].y },
  ];
}

function morphPass1D(
  src: Uint8Array,
  dst: Uint8Array,
  width: number,
  height: number,
  radius: number,
  horizontal: boolean,
  isDilate: boolean,
): void {
  const trigger = isDilate ? 1 : 0;
  const hitVal = isDilate ? 1 : 0;
  const missVal = isDilate ? 0 : 1;

  if (horizontal) {
    for (let y = 0; y < height; y += 1) {
      const row = y * width;
      for (let x = 0; x < width; x += 1) {
        const x0 = Math.max(0, x - radius);
        const x1 = Math.min(width - 1, x + radius);
        let value = missVal;
        for (let kx = x0; kx <= x1; kx += 1) {
          if (src[row + kx] === trigger) {
            value = hitVal;
            break;
          }
        }
        dst[row + x] = value;
      }
    }
    return;
  }

  for (let y = 0; y < height; y += 1) {
    const y0 = Math.max(0, y - radius);
    const y1 = Math.min(height - 1, y + radius);
    const row = y * width;
    for (let x = 0; x < width; x += 1) {
      let value = missVal;
      for (let ky = y0; ky <= y1; ky += 1) {
        if (src[ky * width + x] === trigger) {
          value = hitVal;
          break;
        }
      }
      dst[row + x] = value;
    }
  }
}

function sliceContourCyclic(
  contour: readonly Point2D[],
  startIdx: number,
  endIdx: number,
): Point2D[] {
  const nc = contour.length;
  const out: Point2D[] = [];
  let idx = startIdx % nc;
  const target = endIdx % nc;

  for (let guard = 0; guard <= nc; guard += 1) {
    const pt = contour[idx];
    if (pt !== undefined) {
      out.push(pt);
    }
    if (idx === target) {
      break;
    }
    idx = (idx + 1) % nc;
  }

  return out;
}

function resampleAndSmoothChain(
  points: readonly Point2D[],
  sampleCount: number,
  smoothPasses: number,
): Point2D[] {
  const count = points.length;
  const first = points[0];
  const last = points[count - 1];
  if (first === undefined || last === undefined || count < 2) {
    const fallback = first ?? { x: 0, y: 0 };
    return Array.from({ length: sampleCount }, () => ({ x: fallback.x, y: fallback.y }));
  }

  const cumLen = new Float64Array(count);
  for (let i = 1; i < count; i += 1) {
    const prev = points[i - 1];
    const curr = points[i];
    cumLen[i] =
      (cumLen[i - 1] ?? 0) +
      (prev !== undefined && curr !== undefined ? pointDistance(prev, curr) : 0);
  }

  const totalLen = cumLen[count - 1] ?? 0;
  if (totalLen <= 1e-9) {
    return Array.from({ length: sampleCount }, () => ({ x: first.x, y: first.y }));
  }

  let cur: Point2D[] = new Array<Point2D>(sampleCount);
  let seg = 0;
  for (let k = 0; k < sampleCount; k += 1) {
    if (k === 0) {
      cur[k] = { x: first.x, y: first.y };
      continue;
    }
    if (k === sampleCount - 1) {
      cur[k] = { x: last.x, y: last.y };
      continue;
    }

    const target = (k / (sampleCount - 1)) * totalLen;
    while (seg < count - 2 && (cumLen[seg + 1] ?? 0) < target) {
      seg += 1;
    }
    const p0 = points[seg] ?? first;
    const p1 = points[seg + 1] ?? last;
    const l0 = cumLen[seg] ?? 0;
    const l1 = cumLen[seg + 1] ?? totalLen;
    const span = l1 - l0;
    const t = span > 1e-9 ? clamp((target - l0) / span, 0, 1) : 0;
    cur[k] = {
      x: p0.x + (p1.x - p0.x) * t,
      y: p0.y + (p1.y - p0.y) * t,
    };
  }

  for (let pass = 0; pass < smoothPasses; pass += 1) {
    const next: Point2D[] = new Array<Point2D>(sampleCount);
    next[0] = { x: first.x, y: first.y };
    next[sampleCount - 1] = { x: last.x, y: last.y };
    for (let k = 1; k < sampleCount - 1; k += 1) {
      const prev = cur[k - 1] ?? first;
      const mid = cur[k] ?? first;
      const after = cur[k + 1] ?? last;
      next[k] = {
        x: 0.25 * prev.x + 0.5 * mid.x + 0.25 * after.x,
        y: 0.25 * prev.y + 0.5 * mid.y + 0.25 * after.y,
      };
    }
    cur = next;
  }

  return cur;
}

/**
 * Pure, canvas-free detector for a contrasting bright document sheet resting on a
 * darker background. Returns normalized `[0, 1]` Coons-patch boundary chains and
 * clockwise `[TL, TR, BR, BL]` corners, or `null` for flat/full-bleed inputs.
 */
export function detectDocumentSheet(
  luma: Float32Array,
  width: number,
  height: number,
  options?: { minContrast?: number },
): CoonsSheet | null {
  const count = width * height;
  if (width < MIN_SHEET_DIMENSION || height < MIN_SHEET_DIMENSION || luma.length < count) {
    return null;
  }

  const borderLen = 4 * width + 4 * (height - 4);
  const borderSamples = new Float32Array(borderLen);
  let bIdx = 0;
  for (let y = 0; y < height; y += 1) {
    const rowOffset = y * width;
    if (y < 2 || y >= height - 2) {
      for (let x = 0; x < width; x += 1) {
        borderSamples[bIdx] = luma[rowOffset + x] ?? 0;
        bIdx += 1;
      }
    } else {
      borderSamples[bIdx] = luma[rowOffset] ?? 0;
      borderSamples[bIdx + 1] = luma[rowOffset + 1] ?? 0;
      borderSamples[bIdx + 2] = luma[rowOffset + width - 2] ?? 0;
      borderSamples[bIdx + 3] = luma[rowOffset + width - 1] ?? 0;
      bIdx += 4;
    }
  }
  borderSamples.sort();
  const midIdx = bIdx >> 1;
  const borderMed =
    bIdx % 2 === 1
      ? (borderSamples[midIdx] ?? 0)
      : ((borderSamples[midIdx - 1] ?? 0) + (borderSamples[midIdx] ?? 0)) * 0.5;

  const ix0 = Math.floor(width * 0.3);
  const ix1 = Math.floor(width * 0.7);
  const iy0 = Math.floor(height * 0.3);
  const iy1 = Math.floor(height * 0.7);
  const innerCols = Math.floor((ix1 - ix0) / 2) + 1;
  const innerRows = Math.floor((iy1 - iy0) / 2) + 1;
  const innerSamples = new Float32Array(innerCols * innerRows);
  let innerCount = 0;
  for (let y = iy0; y <= iy1; y += 2) {
    const rowOffset = y * width;
    for (let x = ix0; x <= ix1; x += 2) {
      innerSamples[innerCount] = luma[rowOffset + x] ?? 0;
      innerCount += 1;
    }
  }
  if (innerCount === 0) {
    return null;
  }
  const sortedInner = innerSamples.subarray(0, innerCount).sort();
  const paperRef = sortedInner[Math.min(innerCount - 1, Math.floor(innerCount * 0.8))] ?? 0;

  const minContrast = options?.minContrast ?? SHEET_DEFAULT_MIN_CONTRAST;
  if (paperRef - borderMed < minContrast) {
    return null;
  }

  const threshold = borderMed + (paperRef - borderMed) * SHEET_THRESHOLD_RATIO;
  const mask = new Uint8Array(count);
  for (let i = 0; i < count; i += 1) {
    mask[i] = (luma[i] ?? 0) >= threshold ? 1 : 0;
  }

  const tmp = new Uint8Array(count);
  morphPass1D(mask, tmp, width, height, SHEET_MORPH_RADIUS, true, true);
  morphPass1D(tmp, mask, width, height, SHEET_MORPH_RADIUS, false, true);
  morphPass1D(mask, tmp, width, height, SHEET_MORPH_RADIUS, true, false);
  morphPass1D(tmp, mask, width, height, SHEET_MORPH_RADIUS, false, false);

  const labels = new Int32Array(count);
  const queue = new Int32Array(count);
  let bestLabel = 0;
  let bestArea = 0;
  let bestBorderTouch = 0;
  let currentLabel = 0;

  for (let startIdx = 0; startIdx < count; startIdx += 1) {
    if (mask[startIdx] !== 1 || labels[startIdx] !== 0) {
      continue;
    }

    currentLabel += 1;
    let head = 0;
    let tail = 0;
    let area = 0;
    let borderTouch = 0;

    labels[startIdx] = currentLabel;
    queue[tail] = startIdx;
    tail += 1;

    while (head < tail) {
      const idx = queue[head] ?? 0;
      head += 1;
      area += 1;

      const y = Math.floor(idx / width);
      const x = idx - y * width;
      if (x === 0 || x === width - 1 || y === 0 || y === height - 1) {
        borderTouch += 1;
      }

      if (x > 0) {
        const n = idx - 1;
        if (mask[n] === 1 && labels[n] === 0) {
          labels[n] = currentLabel;
          queue[tail] = n;
          tail += 1;
        }
      }
      if (x < width - 1) {
        const n = idx + 1;
        if (mask[n] === 1 && labels[n] === 0) {
          labels[n] = currentLabel;
          queue[tail] = n;
          tail += 1;
        }
      }
      if (y > 0) {
        const n = idx - width;
        if (mask[n] === 1 && labels[n] === 0) {
          labels[n] = currentLabel;
          queue[tail] = n;
          tail += 1;
        }
      }
      if (y < height - 1) {
        const n = idx + width;
        if (mask[n] === 1 && labels[n] === 0) {
          labels[n] = currentLabel;
          queue[tail] = n;
          tail += 1;
        }
      }
    }

    if (area > bestArea) {
      bestArea = area;
      bestLabel = currentLabel;
      bestBorderTouch = borderTouch;
    }
  }

  const areaRatio = bestArea / count;
  if (
    bestLabel === 0 ||
    areaRatio < SHEET_MIN_AREA_RATIO ||
    areaRatio > SHEET_MAX_AREA_RATIO ||
    bestBorderTouch > 2 * (width + height) * SHEET_MAX_BORDER_TOUCH_RATIO
  ) {
    return null;
  }

  const comp = tmp;
  let boundaryCount = 0;
  let startX = 0;
  let startY = 0;
  let bestSum = Number.POSITIVE_INFINITY;

  for (let y = 0; y < height; y += 1) {
    const rowOffset = y * width;
    for (let x = 0; x < width; x += 1) {
      const idx = rowOffset + x;
      const inComp = labels[idx] === bestLabel ? 1 : 0;
      comp[idx] = inComp;
      if (inComp === 0) {
        continue;
      }

      const isBoundary =
        x === 0 ||
        x === width - 1 ||
        y === 0 ||
        y === height - 1 ||
        labels[idx - 1] !== bestLabel ||
        labels[idx + 1] !== bestLabel ||
        labels[idx - width] !== bestLabel ||
        labels[idx + width] !== bestLabel;

      if (isBoundary) {
        boundaryCount += 1;
        const sum = x + y;
        if (sum < bestSum) {
          bestSum = sum;
          startX = x;
          startY = y;
        }
      }
    }
  }

  if (boundaryCount < SHEET_MIN_CONTOUR_POINTS) {
    return null;
  }

  const maxSteps = boundaryCount * 3 + 100;
  const contour: Point2D[] = [];
  let cx = startX;
  let cy = startY;
  let backDir = 0;

  for (let step = 0; step < maxSteps; step += 1) {
    contour.push({ x: cx, y: cy });
    let found = false;

    for (let k = 1; k <= 8; k += 1) {
      const d = (backDir + k) & 7;
      const nx = cx + (CW_DX[d] ?? 0);
      const ny = cy + (CW_DY[d] ?? 0);
      if (nx >= 0 && nx < width && ny >= 0 && ny < height && comp[ny * width + nx] === 1) {
        if (nx === startX && ny === startY) {
          found = false;
          break;
        }
        cx = nx;
        cy = ny;
        backDir = (d & 1) === 0 ? (d + 6) & 7 : (d + 5) & 7;
        found = true;
        break;
      }
    }

    if (!found) {
      break;
    }
  }

  const nc = contour.length;
  if (nc < SHEET_MIN_CONTOUR_POINTS) {
    return null;
  }

  const win = Math.round(clamp(Math.floor(nc / 45), 6, 20));
  const candidates: Array<{ idx: number; angle: number }> = [];

  for (let i = 0; i < nc; i += 1) {
    const prev = contour[(i - win + nc) % nc];
    const curr = contour[i];
    const next = contour[(i + win) % nc];
    if (prev === undefined || curr === undefined || next === undefined) {
      continue;
    }

    const v1x = curr.x - prev.x;
    const v1y = curr.y - prev.y;
    const v2x = next.x - curr.x;
    const v2y = next.y - curr.y;
    const len1 = Math.hypot(v1x, v1y);
    const len2 = Math.hypot(v2x, v2y);
    if (len1 < 1e-6 || len2 < 1e-6) {
      continue;
    }

    const cos = clamp((v1x * v2x + v1y * v2y) / (len1 * len2), -1, 1);
    const angle = Math.acos(cos);
    if (angle >= SHEET_MIN_CORNER_ANGLE) {
      candidates.push({ idx: i, angle });
    }
  }

  if (candidates.length < 4) {
    return null;
  }

  candidates.sort((a, b) => b.angle - a.angle);
  const minSep = Math.max(10, Math.floor(nc / 10));
  const picked: number[] = [];

  for (const candidate of candidates) {
    let separated = true;
    for (const existing of picked) {
      const diff = Math.abs(candidate.idx - existing);
      const circDist = Math.min(diff, nc - diff);
      if (circDist < minSep) {
        separated = false;
        break;
      }
    }
    if (separated) {
      picked.push(candidate.idx);
      if (picked.length === 4) {
        break;
      }
    }
  }

  if (picked.length < 4) {
    return null;
  }

  picked.sort((a, b) => a - b);

  let tlPos = 0;
  let tlSum = Number.POSITIVE_INFINITY;
  for (let i = 0; i < 4; i += 1) {
    const pt = contour[picked[i] ?? 0];
    if (pt === undefined) {
      return null;
    }
    const sum = pt.x + pt.y;
    if (sum < tlSum) {
      tlSum = sum;
      tlPos = i;
    }
  }

  const idxTL = picked[tlPos % 4] ?? 0;
  const idxTR = picked[(tlPos + 1) % 4] ?? 0;
  const idxBR = picked[(tlPos + 2) % 4] ?? 0;
  const idxBL = picked[(tlPos + 3) % 4] ?? 0;

  const normX = Math.max(1, width - 1);
  const normY = Math.max(1, height - 1);
  const toNorm = (pt: Point2D): Point2D => ({
    x: clamp(pt.x / normX, 0, 1),
    y: clamp(pt.y / normY, 0, 1),
  });

  const c0 = contour[idxTL];
  const c1 = contour[idxTR];
  const c2 = contour[idxBR];
  const c3 = contour[idxBL];
  if (c0 === undefined || c1 === undefined || c2 === undefined || c3 === undefined) {
    return null;
  }

  const corners: QuadPoints = [toNorm(c0), toNorm(c1), toNorm(c2), toNorm(c3)];

  let signedArea2 = 0;
  for (let i = 0; i < 4; i += 1) {
    const pA = corners[i];
    const pB = corners[(i + 1) % 4];
    if (pA === undefined || pB === undefined) {
      return null;
    }
    if (pointDistance(pA, pB) < SHEET_MIN_EDGE_LENGTH) {
      return null;
    }
    signedArea2 += pA.x * pB.y - pB.x * pA.y;
  }

  if (signedArea2 * 0.5 <= SHEET_MIN_QUAD_AREA) {
    return null;
  }

  const topChain = sliceContourCyclic(contour, idxTL, idxTR).map(toNorm);
  const rightChain = sliceContourCyclic(contour, idxTR, idxBR).map(toNorm);
  const bottomChain = sliceContourCyclic(contour, idxBR, idxBL).reverse().map(toNorm);
  const leftChain = sliceContourCyclic(contour, idxBL, idxTL).reverse().map(toNorm);

  return {
    top: resampleAndSmoothChain(topChain, COONS_SAMPLES, COONS_SMOOTH_PASSES),
    bottom: resampleAndSmoothChain(bottomChain, COONS_SAMPLES, COONS_SMOOTH_PASSES),
    left: resampleAndSmoothChain(leftChain, COONS_SAMPLES, COONS_SMOOTH_PASSES),
    right: resampleAndSmoothChain(rightChain, COONS_SAMPLES, COONS_SMOOTH_PASSES),
    corners,
  };
}

function interpolateChainPoint(
  chain: readonly Point2D[],
  t: number,
  scaleX: number,
  scaleY: number,
): Point2D {
  const count = chain.length;
  const maxIdx = Math.max(0, count - 1);
  const f = clamp(t, 0, 1) * maxIdx;
  const i0 = Math.min(Math.max(0, maxIdx - 1), Math.floor(f));
  const i1 = Math.min(maxIdx, i0 + 1);
  const frac = f - i0;
  const p0 = chain[i0] ?? { x: 0, y: 0 };
  const p1 = chain[i1] ?? p0;

  return {
    x: (p0.x + (p1.x - p0.x) * frac) * scaleX,
    y: (p0.y + (p1.y - p0.y) * frac) * scaleY,
  };
}

function computeChainLengthPx(chain: readonly Point2D[], scaleX: number, scaleY: number): number {
  let total = 0;
  for (let i = 1; i < chain.length; i += 1) {
    const prev = chain[i - 1];
    const curr = chain[i];
    if (prev !== undefined && curr !== undefined) {
      total += Math.hypot((curr.x - prev.x) * scaleX, (curr.y - prev.y) * scaleY);
    }
  }
  return total;
}

function sampleCoonsInnerPaperColor(
  srcData: Uint8ClampedArray,
  srcW: number,
  srcH: number,
  sheet: CoonsSheet,
): [number, number, number] {
  const maxSrcX = Math.max(0, srcW - 1);
  const maxSrcY = Math.max(0, srcH - 1);
  const tlX = sheet.corners[0].x * maxSrcX;
  const tlY = sheet.corners[0].y * maxSrcY;
  const trX = sheet.corners[1].x * maxSrcX;
  const trY = sheet.corners[1].y * maxSrcY;
  const brX = sheet.corners[2].x * maxSrcX;
  const brY = sheet.corners[2].y * maxSrcY;
  const blX = sheet.corners[3].x * maxSrcX;
  const blY = sheet.corners[3].y * maxSrcY;

  const grid = 15;
  const total = grid * grid;
  const rs = new Uint8Array(total);
  const gs = new Uint8Array(total);
  const bs = new Uint8Array(total);
  let count = 0;

  for (let gy = 0; gy < grid; gy += 1) {
    const v = 0.15 + (gy / (grid - 1)) * 0.7;
    const invV = 1 - v;
    const lv = interpolateChainPoint(sheet.left, v, maxSrcX, maxSrcY);
    const rv = interpolateChainPoint(sheet.right, v, maxSrcX, maxSrcY);

    for (let gx = 0; gx < grid; gx += 1) {
      const u = 0.15 + (gx / (grid - 1)) * 0.7;
      const invU = 1 - u;
      const tu = interpolateChainPoint(sheet.top, u, maxSrcX, maxSrcY);
      const bu = interpolateChainPoint(sheet.bottom, u, maxSrcX, maxSrcY);

      const bilX =
        invU * invV * tlX + u * invV * trX + u * v * brX + invU * v * blX;
      const bilY =
        invU * invV * tlY + u * invV * trY + u * v * brY + invU * v * blY;

      const sx = Math.round(clamp(invV * tu.x + v * bu.x + invU * lv.x + u * rv.x - bilX, 0, maxSrcX));
      const sy = Math.round(clamp(invV * tu.y + v * bu.y + invU * lv.y + u * rv.y - bilY, 0, maxSrcY));
      const p = (sy * srcW + sx) * 4;
      rs[count] = srcData[p] ?? 255;
      gs[count] = srcData[p + 1] ?? 255;
      bs[count] = srcData[p + 2] ?? 255;
      count += 1;
    }
  }

  if (count === 0) {
    return [255, 255, 255];
  }

  const rSorted = rs.subarray(0, count).sort();
  const gSorted = gs.subarray(0, count).sort();
  const bSorted = bs.subarray(0, count).sort();
  const mid = count >> 1;

  return [rSorted[mid] ?? 255, gSorted[mid] ?? 255, bSorted[mid] ?? 255];
}

function renderCoonsPatchCanvas(
  source: HTMLImageElement | HTMLCanvasElement,
  srcW: number,
  srcH: number,
  sheet: CoonsSheet,
  maxSide: number,
): HTMLCanvasElement {
  const fullScaleX = Math.max(1, srcW - 1);
  const fullScaleY = Math.max(1, srcH - 1);
  const topLen = computeChainLengthPx(sheet.top, fullScaleX, fullScaleY);
  const bottomLen = computeChainLengthPx(sheet.bottom, fullScaleX, fullScaleY);
  const leftLen = computeChainLengthPx(sheet.left, fullScaleX, fullScaleY);
  const rightLen = computeChainLengthPx(sheet.right, fullScaleX, fullScaleY);

  const { width: dstW, height: dstH } = clampOutputDimensions(
    Math.max(topLen, bottomLen),
    Math.max(leftLen, rightLen),
    maxSide,
  );

  const readDims =
    srcW * srcH > MAX_OUTPUT_PIXELS
      ? clampOutputDimensions(srcW, srcH, Math.max(srcW, srcH))
      : { width: srcW, height: srcH };

  const { ctx: srcCtx } = createCanvas(readDims.width, readDims.height);
  srcCtx.drawImage(source, 0, 0, readDims.width, readDims.height);
  const srcData = srcCtx.getImageData(0, 0, readDims.width, readDims.height).data;
  const [bgR, bgG, bgB] = sampleCoonsInnerPaperColor(
    srcData,
    readDims.width,
    readDims.height,
    sheet,
  );

  const maxSrcX = Math.max(0, readDims.width - 1);
  const maxSrcY = Math.max(0, readDims.height - 1);

  const topX = new Float64Array(dstW);
  const topY = new Float64Array(dstW);
  const botX = new Float64Array(dstW);
  const botY = new Float64Array(dstW);
  const denomU = Math.max(1, dstW - 1);

  for (let dx = 0; dx < dstW; dx += 1) {
    const u = dx / denomU;
    const tPt = interpolateChainPoint(sheet.top, u, maxSrcX, maxSrcY);
    const bPt = interpolateChainPoint(sheet.bottom, u, maxSrcX, maxSrcY);
    topX[dx] = tPt.x;
    topY[dx] = tPt.y;
    botX[dx] = bPt.x;
    botY[dx] = bPt.y;
  }

  const leftX = new Float64Array(dstH);
  const leftY = new Float64Array(dstH);
  const rightX = new Float64Array(dstH);
  const rightY = new Float64Array(dstH);
  const denomV = Math.max(1, dstH - 1);

  for (let dy = 0; dy < dstH; dy += 1) {
    const v = dy / denomV;
    const lPt = interpolateChainPoint(sheet.left, v, maxSrcX, maxSrcY);
    const rPt = interpolateChainPoint(sheet.right, v, maxSrcX, maxSrcY);
    leftX[dy] = lPt.x;
    leftY[dy] = lPt.y;
    rightX[dy] = rPt.x;
    rightY[dy] = rPt.y;
  }

  const tlX = sheet.corners[0].x * maxSrcX;
  const tlY = sheet.corners[0].y * maxSrcY;
  const trX = sheet.corners[1].x * maxSrcX;
  const trY = sheet.corners[1].y * maxSrcY;
  const brX = sheet.corners[2].x * maxSrcX;
  const brY = sheet.corners[2].y * maxSrcY;
  const blX = sheet.corners[3].x * maxSrcX;
  const blY = sheet.corners[3].y * maxSrcY;

  const { canvas: outCanvas, ctx: outCtx } = createCanvas(dstW, dstH);
  const outImage = outCtx.createImageData(dstW, dstH);
  const outData = outImage.data;

  for (let dy = 0; dy < dstH; dy += 1) {
    const v = dy / denomV;
    const invV = 1 - v;
    const lvX = leftX[dy] ?? tlX;
    const lvY = leftY[dy] ?? tlY;
    const rvX = rightX[dy] ?? trX;
    const rvY = rightY[dy] ?? trY;
    const rowBase = dy * dstW;

    for (let dx = 0; dx < dstW; dx += 1) {
      const u = dx / denomU;
      const invU = 1 - u;

      const bilX =
        invU * invV * tlX + u * invV * trX + u * v * brX + invU * v * blX;
      const bilY =
        invU * invV * tlY + u * invV * trY + u * v * brY + invU * v * blY;

      const sx = invV * (topX[dx] ?? tlX) + v * (botX[dx] ?? blX) + invU * lvX + u * rvX - bilX;
      const sy = invV * (topY[dx] ?? tlY) + v * (botY[dx] ?? blY) + invU * lvY + u * rvY - bilY;

      const dstIdx = (rowBase + dx) * 4;
      if (sx < 0 || sx > maxSrcX || sy < 0 || sy > maxSrcY) {
        outData[dstIdx] = bgR;
        outData[dstIdx + 1] = bgG;
        outData[dstIdx + 2] = bgB;
        outData[dstIdx + 3] = 255;
        continue;
      }

      const x0 = Math.floor(sx);
      const y0 = Math.floor(sy);
      const x1 = Math.min(maxSrcX, x0 + 1);
      const y1 = Math.min(maxSrcY, y0 + 1);
      const fx = sx - x0;
      const fy = sy - y0;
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
        (srcData[i00] ?? bgR) * w00 +
          (srcData[i10] ?? bgR) * w10 +
          (srcData[i01] ?? bgR) * w01 +
          (srcData[i11] ?? bgR) * w11,
      );
      outData[dstIdx + 1] = Math.round(
        (srcData[i00 + 1] ?? bgG) * w00 +
          (srcData[i10 + 1] ?? bgG) * w10 +
          (srcData[i01 + 1] ?? bgG) * w01 +
          (srcData[i11 + 1] ?? bgG) * w11,
      );
      outData[dstIdx + 2] = Math.round(
        (srcData[i00 + 2] ?? bgB) * w00 +
          (srcData[i10 + 2] ?? bgB) * w10 +
          (srcData[i01 + 2] ?? bgB) * w01 +
          (srcData[i11 + 2] ?? bgB) * w11,
      );
      outData[dstIdx + 3] = 255;
    }
  }

  outCtx.putImageData(outImage, 0, 0);
  return outCanvas;
}

/**
 * Automatically flattens a photographed document image using:
 * 1. Sheet boundary detection + single-pass bilinear Coons Patch unwarping
 * 2. Optional residual book-curve refinement if lines remain curved
 * Falls back to `autoDewarpBookPage` when no contrasting sheet boundary is found.
 */
export async function autoFlattenDocument(
  source: HTMLImageElement | HTMLCanvasElement,
  options: AutoFlattenOptions = {},
): Promise<AutoFlattenResult> {
  const { width: srcW, height: srcH } = getSourceDimensions(source);
  if (srcW <= 0 || srcH <= 0) {
    throw new Error('Cannot auto-flatten an empty image source.');
  }

  const maxSide = options.maxSide ?? DEFAULT_MAX_SIDE;
  const mimeType = options.mimeType ?? DEFAULT_MIME_TYPE;
  const quality = options.quality ?? DEFAULT_QUALITY;
  const analysisWidth = Math.max(1, options.analysisWidth ?? AUTO_FLATTEN_ANALYSIS_WIDTH);
  const residualThresholdPx =
    options.residualCurveThresholdPx ?? AUTO_FLATTEN_RESIDUAL_THRESHOLD_PX;

  const aw = Math.min(analysisWidth, srcW);
  const ah = Math.max(1, Math.round(srcH * (aw / srcW)));
  const { ctx: analysisCtx } = createCanvas(aw, ah);
  analysisCtx.drawImage(source, 0, 0, aw, ah);
  const analysisRgba = analysisCtx.getImageData(0, 0, aw, ah).data;

  const pixelCount = aw * ah;
  const luma = new Float32Array(pixelCount);
  for (let i = 0; i < pixelCount; i += 1) {
    const p = i * 4;
    const r = analysisRgba[p] ?? 0;
    const g = analysisRgba[p + 1] ?? 0;
    const b = analysisRgba[p + 2] ?? 0;
    luma[i] = 0.299 * r + 0.587 * g + 0.114 * b;
  }

  const sheet = detectDocumentSheet(luma, aw, ah, { minContrast: options.minContrast });
  if (sheet !== null) {
    const coonsCanvas = renderCoonsPatchCanvas(source, srcW, srcH, sheet, maxSide);
    const refined = await autoDewarpBookPage(coonsCanvas, {
      maxSide,
      numStrips: options.numStrips,
      maxLagPx: options.maxLagPx,
      minCorrelation: options.minCorrelation,
      mimeType,
      quality,
    });

    if (refined.applied && refined.maxShiftPx >= residualThresholdPx) {
      return {
        ...refined,
        method: 'both',
        corners: cloneQuad(sheet.corners),
      };
    }

    URL.revokeObjectURL(refined.previewUrl);
    const blob = await canvasToBlob(coonsCanvas, mimeType, quality);

    return {
      blob,
      previewUrl: URL.createObjectURL(blob),
      width: coonsCanvas.width,
      height: coonsCanvas.height,
      applied: true,
      method: 'coons_patch',
      maxShiftPx: 0,
      corners: cloneQuad(sheet.corners),
    };
  }

  const bookRes = await autoDewarpBookPage(source, {
    maxSide,
    numStrips: options.numStrips,
    maxLagPx: options.maxLagPx,
    minCorrelation: options.minCorrelation,
    mimeType,
    quality,
  });

  return {
    ...bookRes,
    method: bookRes.applied ? 'book_curve' : 'none',
    corners: null,
  };
}

/**
 * Loads an image from `imageUrl` and applies automatic document flattening,
 * automatic book-curve flattening, or 4-corner perspective rectification.
 */
export async function dewarpImageFromUrl(
  imageUrl: string,
  options: DewarpFromUrlOptions,
): Promise<DewarpFromUrlResult> {
  if (!imageUrl) {
    throw new Error('Image URL is required for dewarping.');
  }

  const image = await loadImageElement(imageUrl);

  if (options.mode === 'auto_flatten') {
    return autoFlattenDocument(image, {
      maxSide: options.maxSide,
      analysisWidth: options.analysisWidth,
      minContrast: options.minContrast,
      residualCurveThresholdPx: options.residualCurveThresholdPx,
      numStrips: options.numStrips,
      maxLagPx: options.maxLagPx,
      minCorrelation: options.minCorrelation,
      mimeType: options.mimeType,
      quality: options.quality,
    });
  }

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
