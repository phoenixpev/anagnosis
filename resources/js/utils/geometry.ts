/**
 * Pure geometry helpers for normalized [0.0, 1.0] document coordinates,
 * pixel conversions, word snapping, and 4-point perspective homography matrices.
 */

import type {
  BoundingBox,
  Matrix3x3,
  OcrWord,
  PixelRect,
  Point2D,
  QuadPoints,
  TemplateMatchShift,
} from '../types';

export function clamp(value: number, min: number, max: number): number {
  if (!Number.isFinite(value)) {
    return min;
  }

  if (value < min) {
    return min;
  }

  if (value > max) {
    return max;
  }

  return value;
}

export function clampBbox(bbox: BoundingBox): BoundingBox {
  const x = clamp(bbox.x, 0, 1);
  const y = clamp(bbox.y, 0, 1);
  const w = clamp(bbox.w, 0, 1 - x);
  const h = clamp(bbox.h, 0, 1 - y);

  return { x, y, w, h };
}

export function normalizedToPx(bbox: BoundingBox, widthPx: number, heightPx: number): PixelRect {
  const safeW = Math.max(0, widthPx);
  const safeH = Math.max(0, heightPx);
  const clamped = clampBbox(bbox);

  return {
    x: clamped.x * safeW,
    y: clamped.y * safeH,
    w: clamped.w * safeW,
    h: clamped.h * safeH,
  };
}

export function pxToNormalized(rect: PixelRect, widthPx: number, heightPx: number): BoundingBox {
  if (widthPx <= 0 || heightPx <= 0) {
    return { x: 0, y: 0, w: 0, h: 0 };
  }

  return clampBbox({
    x: rect.x / widthPx,
    y: rect.y / heightPx,
    w: rect.w / widthPx,
    h: rect.h / heightPx,
  });
}

export function bboxArea(bbox: BoundingBox): number {
  return Math.max(0, bbox.w) * Math.max(0, bbox.h);
}

export function bboxIntersection(a: BoundingBox, b: BoundingBox): BoundingBox | null {
  const x1 = Math.max(a.x, b.x);
  const y1 = Math.max(a.y, b.y);
  const x2 = Math.min(a.x + a.w, b.x + b.w);
  const y2 = Math.min(a.y + a.h, b.y + b.h);

  const w = x2 - x1;
  const h = y2 - y1;

  if (w <= 0 || h <= 0) {
    return null;
  }

  return { x: x1, y: y1, w, h };
}

export function bboxIntersectionArea(a: BoundingBox, b: BoundingBox): number {
  const intersection = bboxIntersection(a, b);
  return intersection === null ? 0 : bboxArea(intersection);
}

export function bboxUnion(boxes: readonly BoundingBox[]): BoundingBox | null {
  if (boxes.length === 0) {
    return null;
  }

  let minX = Number.POSITIVE_INFINITY;
  let minY = Number.POSITIVE_INFINITY;
  let maxX = Number.NEGATIVE_INFINITY;
  let maxY = Number.NEGATIVE_INFINITY;

  for (const box of boxes) {
    minX = Math.min(minX, box.x);
    minY = Math.min(minY, box.y);
    maxX = Math.max(maxX, box.x + box.w);
    maxY = Math.max(maxY, box.y + box.h);
  }

  if (!Number.isFinite(minX) || !Number.isFinite(minY)) {
    return null;
  }

  return clampBbox({
    x: minX,
    y: minY,
    w: Math.max(0, maxX - minX),
    h: Math.max(0, maxY - minY),
  });
}

export function bboxContainsPoint(bbox: BoundingBox, point: Point2D): boolean {
  return (
    point.x >= bbox.x &&
    point.x <= bbox.x + bbox.w &&
    point.y >= bbox.y &&
    point.y <= bbox.y + bbox.h
  );
}

export function expandBbox(bbox: BoundingBox, margin: number): BoundingBox {
  const pad = Math.max(0, margin);
  return clampBbox({
    x: bbox.x - pad,
    y: bbox.y - pad,
    w: bbox.w + pad * 2,
    h: bbox.h + pad * 2,
  });
}

export function shiftBbox(bbox: BoundingBox, shift: TemplateMatchShift): BoundingBox {
  const sx = Number.isFinite(shift.sx) && shift.sx > 0 ? shift.sx : 1;
  const sy = Number.isFinite(shift.sy) && shift.sy > 0 ? shift.sy : 1;

  return clampBbox({
    x: bbox.x * sx + shift.dx,
    y: bbox.y * sy + shift.dy,
    w: bbox.w * sx,
    h: bbox.h * sy,
  });
}

export interface SnapToWordsResult {
  bbox: BoundingBox;
  words: OcrWord[];
}

export function snapRectToWords(
  rect: BoundingBox,
  words: readonly OcrWord[],
  threshold = 0.008,
): SnapToWordsResult {
  const normalizedRect = clampBbox(rect);
  const searchRect = expandBbox(normalizedRect, threshold);
  const matched: OcrWord[] = [];

  for (const word of words) {
    if (bboxIntersection(searchRect, word.bbox) !== null) {
      matched.push(word);
    }
  }

  if (matched.length === 0) {
    return {
      bbox: normalizedRect,
      words: [],
    };
  }

  const union = bboxUnion(matched.map((word) => word.bbox));

  return {
    bbox: union ?? normalizedRect,
    words: matched,
  };
}

export function defaultQuadForRect(width = 1, height = 1): QuadPoints {
  return [
    { x: 0, y: 0 },
    { x: width, y: 0 },
    { x: width, y: height },
    { x: 0, y: height },
  ];
}

/**
 * Solves an 8x8 linear system Ax = b via Gaussian elimination with partial pivoting.
 * Returns null if the system is singular or numerically degenerate.
 */
function solveLinearSystem8(matrix: number[][], rhs: number[]): number[] | null {
  const n = 8;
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
        const ak = activeRow[k] ?? 0;
        const tk = targetRow[k] ?? 0;
        targetRow[k] = tk - factor * ak;
      }
    }
  }

  const solution = new Array<number>(n).fill(0);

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

    solution[row] = sum / diag;
  }

  return solution;
}

/**
 * Computes the 3x3 projective homography matrix mapping `src` quad to `dst` quad.
 * Points should be ordered consistently (e.g. top-left, top-right, bottom-right, bottom-left).
 */
export function computePerspectiveHomography(src: QuadPoints, dst: QuadPoints): Matrix3x3 | null {
  const matrix: number[][] = [];
  const rhs: number[] = [];

  for (let i = 0; i < 4; i += 1) {
    const sp = src[i];
    const dp = dst[i];
    if (sp === undefined || dp === undefined) {
      return null;
    }

    matrix.push([sp.x, sp.y, 1, 0, 0, 0, -dp.x * sp.x, -dp.x * sp.y]);
    rhs.push(dp.x);

    matrix.push([0, 0, 0, sp.x, sp.y, 1, -dp.y * sp.x, -dp.y * sp.y]);
    rhs.push(dp.y);
  }

  const solved = solveLinearSystem8(matrix, rhs);
  if (solved === null) {
    return null;
  }

  const [h0, h1, h2, h3, h4, h5, h6, h7] = solved;
  if (
    h0 === undefined ||
    h1 === undefined ||
    h2 === undefined ||
    h3 === undefined ||
    h4 === undefined ||
    h5 === undefined ||
    h6 === undefined ||
    h7 === undefined
  ) {
    return null;
  }

  return [h0, h1, h2, h3, h4, h5, h6, h7, 1];
}

export function applyPerspectiveTransform(matrix: Matrix3x3, point: Point2D): Point2D | null {
  const [h0, h1, h2, h3, h4, h5, h6, h7, h8] = matrix;
  const w = h6 * point.x + h7 * point.y + h8;

  if (!Number.isFinite(w) || Math.abs(w) < 1e-12) {
    return null;
  }

  return {
    x: (h0 * point.x + h1 * point.y + h2) / w,
    y: (h3 * point.x + h4 * point.y + h5) / w,
  };
}

export function invertMatrix3x3(matrix: Matrix3x3): Matrix3x3 | null {
  const [a, b, c, d, e, f, g, h, i] = matrix;

  const c00 = e * i - f * h;
  const c01 = -(d * i - f * g);
  const c02 = d * h - e * g;
  const c10 = -(b * i - c * h);
  const c11 = a * i - c * g;
  const c12 = -(a * h - b * g);
  const c20 = b * f - c * e;
  const c21 = -(a * f - c * d);
  const c22 = a * e - b * d;

  const determinant = a * c00 + b * c01 + c * c02;
  if (!Number.isFinite(determinant) || Math.abs(determinant) < 1e-12) {
    return null;
  }

  const inv = 1 / determinant;

  return [
    c00 * inv,
    c10 * inv,
    c20 * inv,
    c01 * inv,
    c11 * inv,
    c21 * inv,
    c02 * inv,
    c12 * inv,
    c22 * inv,
  ];
}
