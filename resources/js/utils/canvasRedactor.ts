/**
 * HTML Canvas redaction flattener that strips EXIF/IPTC/XMP metadata via `canvas.toBlob()`
 * and burns solid opaque redaction rectangles directly into the output image pixels.
 */

import type { BoundingBox, PixelRect, RedactionBox } from '../types';
import { clamp, clampBbox, pxToNormalized } from './geometry';

export type RedactionImageSource = HTMLImageElement | HTMLCanvasElement | ImageBitmap;

export interface FlattenRedactionOptions {
  mimeType?: 'image/png' | 'image/jpeg' | 'image/webp';
  quality?: number;
  defaultFillColor?: string;
}

function getSourceDimensions(source: RedactionImageSource): { width: number; height: number } {
  if (typeof HTMLImageElement !== 'undefined' && source instanceof HTMLImageElement) {
    return {
      width: source.naturalWidth || source.width,
      height: source.naturalHeight || source.height,
    };
  }

  return {
    width: source.width,
    height: source.height,
  };
}

/**
 * Computes conservative integer pixel bounds using floor/ceil so no anti-aliased edge
 * pixel belonging to a redacted region can remain uncovered.
 */
export function computeRedactedPixelRect(
  bbox: BoundingBox,
  widthPx: number,
  heightPx: number,
): PixelRect {
  const safeW = Math.max(0, Math.round(widthPx));
  const safeH = Math.max(0, Math.round(heightPx));
  const clamped = clampBbox(bbox);

  const x1 = Math.floor(clamped.x * safeW);
  const y1 = Math.floor(clamped.y * safeH);
  const x2 = Math.min(safeW, Math.ceil((clamped.x + clamped.w) * safeW));
  const y2 = Math.min(safeH, Math.ceil((clamped.y + clamped.h) * safeH));

  return {
    x: x1,
    y: y1,
    w: Math.max(0, x2 - x1),
    h: Math.max(0, y2 - y1),
  };
}

export function flattenCanvasWithoutExif(
  imageSource: RedactionImageSource,
  boxes: readonly RedactionBox[],
  options: FlattenRedactionOptions = {},
): Promise<Blob> {
  if (typeof document === 'undefined') {
    return Promise.reject(new Error('Canvas redaction requires a browser DOM environment.'));
  }

  const { width, height } = getSourceDimensions(imageSource);
  if (width <= 0 || height <= 0) {
    return Promise.reject(new Error('Image source has invalid zero dimensions.'));
  }

  const canvas = document.createElement('canvas');
  canvas.width = width;
  canvas.height = height;

  const ctx = canvas.getContext('2d');
  if (ctx === null) {
    return Promise.reject(new Error('Could not acquire 2D canvas context for redaction.'));
  }

  // Re-encoding through a fresh canvas deterministically strips source EXIF/IPTC/XMP metadata.
  ctx.drawImage(imageSource, 0, 0, width, height);

  const defaultFill = options.defaultFillColor ?? '#000000';
  ctx.globalAlpha = 1;
  ctx.globalCompositeOperation = 'source-over';

  for (const box of boxes) {
    const pixelRect = computeRedactedPixelRect(box.bbox, width, height);
    if (pixelRect.w <= 0 || pixelRect.h <= 0) {
      continue;
    }

    ctx.fillStyle = box.fill_color ?? defaultFill;
    ctx.fillRect(pixelRect.x, pixelRect.y, pixelRect.w, pixelRect.h);
  }

  const mimeType = options.mimeType ?? 'image/png';
  const quality = options.quality === undefined ? undefined : clamp(options.quality, 0.1, 1);

  return new Promise<Blob>((resolve, reject) => {
    canvas.toBlob(
      (blob) => {
        if (blob === null) {
          reject(new Error('Failed to serialize flattened redacted image blob.'));
          return;
        }
        resolve(blob);
      },
      mimeType,
      quality,
    );
  });
}

/**
 * Tightens a normalized selection box to the bounding hull of dark ink pixels inside it.
 * Returns null if no ink pixels meet the luminance threshold inside the selection.
 */
export function estimateInkHullRect(
  rect: BoundingBox,
  imageData: ImageData,
  luminanceThreshold = 185,
): BoundingBox | null {
  const { width, height, data } = imageData;
  if (width <= 0 || height <= 0) {
    return null;
  }

  const pixelRect = computeRedactedPixelRect(rect, width, height);
  if (pixelRect.w <= 0 || pixelRect.h <= 0) {
    return null;
  }

  let minX = pixelRect.x + pixelRect.w;
  let minY = pixelRect.y + pixelRect.h;
  let maxX = -1;
  let maxY = -1;

  const endX = Math.min(width, pixelRect.x + pixelRect.w);
  const endY = Math.min(height, pixelRect.y + pixelRect.h);

  for (let y = pixelRect.y; y < endY; y += 1) {
    const rowOffset = y * width * 4;
    for (let x = pixelRect.x; x < endX; x += 1) {
      const idx = rowOffset + x * 4;
      const r = data[idx] ?? 255;
      const g = data[idx + 1] ?? 255;
      const b = data[idx + 2] ?? 255;
      const alpha = data[idx + 3] ?? 255;

      if (alpha < 16) {
        continue;
      }

      const luminance = 0.299 * r + 0.587 * g + 0.114 * b;
      if (luminance <= luminanceThreshold) {
        if (x < minX) minX = x;
        if (y < minY) minY = y;
        if (x > maxX) maxX = x;
        if (y > maxY) maxY = y;
      }
    }
  }

  if (maxX < minX || maxY < minY) {
    return null;
  }

  return pxToNormalized(
    {
      x: minX,
      y: minY,
      w: maxX - minX + 1,
      h: maxY - minY + 1,
    },
    width,
    height,
  );
}
