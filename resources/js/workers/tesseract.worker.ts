/**
 * @phoenixpev/anagnosis/workers/tesseract — Browser WASM OCR worker entry.
 * Uses `tesseract.js ^7.0` with IndexedDB traineddata caching and `pdfjs-dist ^6.5`
 * page rendering onto OffscreenCanvas. Strictly guarded to worker globals.
 */

import type * as TesseractTypes from 'tesseract.js';
import type {
  BoundingBox,
  OcrBlock,
  OcrLine,
  OcrPageResult,
  OcrProfile,
  OcrWord,
  PageSourceType,
  ReadingDirection,
  TesseractWorkerRequest,
  TesseractWorkerResponse,
  WorkerErrorCode,
  WorkerRequest,
  WorkerResponse,
} from '../types';

export type {
  BoundingBox,
  OcrBlock,
  OcrLine,
  OcrPageResult,
  OcrProfile,
  OcrWord,
  PageSourceType,
  ReadingDirection,
  TesseractWorkerRequest,
  TesseractWorkerResponse,
  WorkerErrorCode,
  WorkerRequest,
  WorkerResponse,
};

const TESSDATA_DB_NAME = 'anagnosis-tessdata-cache';
const TESSDATA_STORE_NAME = 'traineddata';
const TESSDATA_DB_VERSION = 1;
const TESSDATA_FETCH_TIMEOUT_MS = 30_000;

interface CachedLangEntry {
  key: string;
  data: ArrayBuffer;
  updated_at: number;
}

interface WorkerScopeLike {
  onmessage: ((event: MessageEvent<WorkerRequest>) => void) | null;
  postMessage: (message: WorkerResponse) => void;
}

function isWorkerRequest(value: unknown): value is WorkerRequest {
  if (typeof value !== 'object' || value === null) {
    return false;
  }

  const candidate = value as Record<string, unknown>;
  return typeof candidate['type'] === 'string' && typeof candidate['request_id'] === 'string';
}

function clampRatio(value: number): number {
  if (!Number.isFinite(value)) {
    return 0;
  }
  return Math.min(1, Math.max(0, value));
}

function normalizeBbox(bbox: TesseractTypes.Bbox, widthPx: number, heightPx: number): BoundingBox {
  const safeW = widthPx > 0 ? widthPx : 1;
  const safeH = heightPx > 0 ? heightPx : 1;

  const x = clampRatio(bbox.x0 / safeW);
  const y = clampRatio(bbox.y0 / safeH);
  const w = clampRatio((bbox.x1 - bbox.x0) / safeW);
  const h = clampRatio((bbox.y1 - bbox.y0) / safeH);

  return {
    x,
    y,
    w: Math.min(w, 1 - x),
    h: Math.min(h, 1 - y),
  };
}

function normalizeConfidence(value: number): number {
  if (!Number.isFinite(value)) {
    return 0;
  }
  return clampRatio(value > 1 ? value / 100 : value);
}

function mapProfileToPsm(profile: OcrProfile | undefined, psmEnum: typeof TesseractTypes.PSM): TesseractTypes.PSM {
  switch (profile) {
    case 'thermal_receipt':
    case 'book_page':
      return psmEnum.SINGLE_COLUMN;
    case 'mobile_photo':
      return psmEnum.AUTO_OSD;
    case 'fast_draft':
    case 'balanced':
    case 'screenshot':
    case 'archival_high_accuracy':
    default:
      return psmEnum.AUTO;
  }
}

function openTessdataDb(): Promise<IDBDatabase | null> {
  if (typeof indexedDB === 'undefined') {
    return Promise.resolve(null);
  }

  return new Promise((resolve) => {
    try {
      const request = indexedDB.open(TESSDATA_DB_NAME, TESSDATA_DB_VERSION);

      request.onupgradeneeded = () => {
        const db = request.result;
        if (!db.objectStoreNames.contains(TESSDATA_STORE_NAME)) {
          db.createObjectStore(TESSDATA_STORE_NAME, { keyPath: 'key' });
        }
      };

      request.onsuccess = () => resolve(request.result);
      request.onerror = () => resolve(null);
      request.onblocked = () => resolve(null);
    } catch {
      resolve(null);
    }
  });
}

async function readCachedTraineddata(key: string): Promise<Uint8Array | null> {
  const db = await openTessdataDb();
  if (db === null) {
    return null;
  }

  return new Promise((resolve) => {
    try {
      const tx = db.transaction(TESSDATA_STORE_NAME, 'readonly');
      const store = tx.objectStore(TESSDATA_STORE_NAME);
      const req = store.get(key);

      req.onsuccess = () => {
        const result = req.result as CachedLangEntry | undefined;
        db.close();
        if (result?.data instanceof ArrayBuffer) {
          resolve(new Uint8Array(result.data));
          return;
        }
        resolve(null);
      };

      req.onerror = () => {
        db.close();
        resolve(null);
      };
    } catch {
      db.close();
      resolve(null);
    }
  });
}

async function writeCachedTraineddata(key: string, data: ArrayBuffer): Promise<void> {
  const db = await openTessdataDb();
  if (db === null) {
    return;
  }

  await new Promise<void>((resolve) => {
    try {
      const tx = db.transaction(TESSDATA_STORE_NAME, 'readwrite');
      const store = tx.objectStore(TESSDATA_STORE_NAME);
      const entry: CachedLangEntry = {
        key,
        data,
        updated_at: Date.now(),
      };
      store.put(entry);
      tx.oncomplete = () => {
        db.close();
        resolve();
      };
      tx.onerror = () => {
        db.close();
        resolve();
      };
      tx.onabort = () => {
        db.close();
        resolve();
      };
    } catch {
      db.close();
      resolve();
    }
  });
}

async function resolveCachedLanguages(
  languages: readonly string[],
  langPath: string | undefined,
  gzip: boolean,
  useCache: boolean,
): Promise<{ langsArg: string[] | TesseractTypes.Lang[]; cacheHit: boolean }> {
  if (!useCache || !langPath) {
    return { langsArg: [...languages], cacheHit: false };
  }

  const baseUrl = langPath.replace(/\/+$/, '');
  const extension = gzip ? '.traineddata.gz' : '.traineddata';
  const resolved: TesseractTypes.Lang[] = [];
  let hits = 0;

  for (const lang of languages) {
    const cacheKey = `${baseUrl}:${lang}:${gzip ? 'gz' : 'raw'}`;
    const cached = await readCachedTraineddata(cacheKey);
    if (cached !== null) {
      resolved.push({ code: lang, data: cached });
      hits += 1;
      continue;
    }

    try {
      const fetchSignal =
        typeof AbortSignal !== 'undefined' && typeof AbortSignal.timeout === 'function'
          ? AbortSignal.timeout(TESSDATA_FETCH_TIMEOUT_MS)
          : undefined;
      const response = await fetch(`${baseUrl}/${lang}${extension}`, {
        signal: fetchSignal,
      });
      if (!response.ok) {
        return { langsArg: [...languages], cacheHit: false };
      }

      const buffer = await response.arrayBuffer();
      await writeCachedTraineddata(cacheKey, buffer.slice(0));
      resolved.push({ code: lang, data: new Uint8Array(buffer) });
    } catch {
      return { langsArg: [...languages], cacheHit: false };
    }
  }

  return {
    langsArg: resolved,
    cacheHit: hits === languages.length && languages.length > 0,
  };
}

function isImageDataValue(value: ArrayBuffer | Blob | ImageData): value is ImageData {
  if (typeof ImageData !== 'undefined' && value instanceof ImageData) {
    return true;
  }

  return (
    !(value instanceof ArrayBuffer) &&
    (typeof Blob === 'undefined' || !(value instanceof Blob))
  );
}

function hasDestroyMethod(value: object): value is { destroy: () => unknown } {
  return 'destroy' in value && typeof value.destroy === 'function';
}

function toImageLike(
  image: ArrayBuffer | Blob | ImageData,
  widthPx?: number,
  heightPx?: number,
): { imageLike: TesseractTypes.ImageLike; width: number; height: number } {
  if (isImageDataValue(image)) {
    if (typeof OffscreenCanvas !== 'undefined') {
      const canvas = new OffscreenCanvas(image.width, image.height);
      const ctx = canvas.getContext('2d');
      if (ctx !== null) {
        ctx.putImageData(image, 0, 0);
        return { imageLike: canvas, width: image.width, height: image.height };
      }
    }

    throw new Error('OffscreenCanvas is required to recognize raw ImageData in this worker.');
  }

  if (image instanceof ArrayBuffer) {
    return {
      imageLike: new Blob([image]),
      width: widthPx ?? 1,
      height: heightPx ?? 1,
    };
  }

  return {
    imageLike: image,
    width: widthPx ?? 1,
    height: heightPx ?? 1,
  };
}

async function resolveImageDimensions(
  image: ArrayBuffer | Blob | ImageData,
  hintWidth?: number,
  hintHeight?: number,
): Promise<{ width: number; height: number }> {
  if (isImageDataValue(image)) {
    return { width: image.width, height: image.height };
  }

  if (hintWidth !== undefined && hintWidth > 0 && hintHeight !== undefined && hintHeight > 0) {
    return { width: hintWidth, height: hintHeight };
  }

  if (typeof createImageBitmap === 'function') {
    const blob = image instanceof Blob ? image : new Blob([image]);
    const bitmap = await createImageBitmap(blob);
    try {
      return { width: bitmap.width, height: bitmap.height };
    } finally {
      bitmap.close();
    }
  }

  return { width: hintWidth ?? 1, height: hintHeight ?? 1 };
}

function mapTesseractPage(
  pageNumber: number,
  page: TesseractTypes.Page,
  widthPx: number,
  heightPx: number,
): OcrPageResult {
  const blocks: OcrBlock[] = [];
  const allLines: OcrLine[] = [];
  const allWords: OcrWord[] = [];

  for (const block of page.blocks ?? []) {
    const blockLines: OcrLine[] = [];

    for (const paragraph of block.paragraphs) {
      for (const line of paragraph.lines) {
        const lineWords: OcrWord[] = line.words.map((word) => {
          const mappedWord: OcrWord = {
            text: word.text,
            confidence: normalizeConfidence(word.confidence),
            bbox: normalizeBbox(word.bbox, widthPx, heightPx),
            reading_direction: paragraph.is_ltr ? 'ltr' : 'rtl',
          };
          allWords.push(mappedWord);
          return mappedWord;
        });

        const mappedLine: OcrLine = {
          text: line.text.trim(),
          confidence: normalizeConfidence(line.confidence),
          bbox: normalizeBbox(line.bbox, widthPx, heightPx),
          words: lineWords,
          reading_direction: paragraph.is_ltr ? 'ltr' : 'rtl',
        };
        blockLines.push(mappedLine);
        allLines.push(mappedLine);
      }
    }

    blocks.push({
      text: block.text.trim(),
      confidence: normalizeConfidence(block.confidence),
      bbox: normalizeBbox(block.bbox, widthPx, heightPx),
      lines: blockLines,
      block_type: 'paragraph',
    });
  }

  return {
    page_number: pageNumber,
    width_px: widthPx,
    height_px: heightPx,
    source_type: 'ocr_image',
    is_blank_candidate: allWords.length === 0,
    ink_coverage_ratio: 0,
    orientation_degrees: 0,
    average_confidence: normalizeConfidence(page.confidence),
    blocks,
    lines: allLines,
    words: allWords,
  };
}

function isPasswordError(error: unknown): boolean {
  if (typeof error !== 'object' || error === null) {
    return false;
  }

  const name = (error as { name?: unknown }).name;
  return name === 'PasswordException';
}

const workerScope =
  typeof self !== 'undefined' &&
  typeof (self as unknown as { document?: unknown }).document === 'undefined' &&
  typeof self.postMessage === 'function'
    ? (self as unknown as WorkerScopeLike)
    : null;

if (workerScope !== null) {
  let activeWorker: TesseractTypes.Worker | null = null;
  let activeLanguages: string[] = [];
  let activeRequestId: string | null = null;
  let activePageNumber = 1;
  let terminated = false;
  let operationQueue: Promise<void> = Promise.resolve();
  const cancelledIds = new Set<string>();
  const enqueueOperation = (task: () => Promise<void>): void => {
    operationQueue = operationQueue.then(task, task);
  };
  const recordCancelled = (requestId: string): void => {
    cancelledIds.add(requestId);
    if (cancelledIds.size > 64) {
      const oldest = cancelledIds.values().next().value;
      if (oldest !== undefined) {
        cancelledIds.delete(oldest);
      }
    }
  };

  const postError = (
    requestId: string,
    code: Extract<WorkerResponse, { type: 'error' }>['code'],
    message: string,
  ): void => {
    workerScope.postMessage({
      type: 'error',
      request_id: requestId,
      code,
      message,
    });
  };

  const disposeWorker = async (): Promise<void> => {
    if (activeWorker !== null) {
      const worker = activeWorker;
      activeWorker = null;
      activeLanguages = [];
      try {
        await worker.terminate();
      } catch {
        // Ignore termination failures.
      }
    }
  };

  const handleInit = async (
    request: Extract<WorkerRequest, { type: 'init' }>,
  ): Promise<void> => {
    if (terminated || cancelledIds.has(request.request_id)) {
      workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
      return;
    }

    activeRequestId = request.request_id;
    activePageNumber = 0;

    const tesseract = await import('tesseract.js');
    const requestedLangs = request.languages.length > 0 ? request.languages : ['eng'];
    const useIndexedDb = request.use_indexeddb_cache !== false;
    const gzip = request.gzip !== false;

    const { langsArg, cacheHit } = await resolveCachedLanguages(
      requestedLangs,
      request.lang_path,
      gzip,
      useIndexedDb,
    );

    if (terminated || cancelledIds.has(request.request_id)) {
      workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
      return;
    }

    await disposeWorker();

    const workerOptions: Partial<TesseractTypes.WorkerOptions> = {
      gzip,
      cacheMethod: useIndexedDb ? 'none' : 'write',
      logger: (message) => {
        if (terminated || activeRequestId === null || cancelledIds.has(activeRequestId)) {
          return;
        }

        workerScope.postMessage({
          type: 'progress',
          request_id: activeRequestId,
          page_number: activePageNumber,
          progress: clampRatio(message.progress),
          status: message.status,
        });
      },
    };

    if (request.worker_path !== undefined) {
      workerOptions.workerPath = request.worker_path;
    }
    if (request.core_path !== undefined) {
      workerOptions.corePath = request.core_path;
    }
    if (request.lang_path !== undefined && !cacheHit) {
      workerOptions.langPath = request.lang_path;
    }

    activeWorker = await tesseract.createWorker(
      langsArg,
      tesseract.OEM.LSTM_ONLY,
      workerOptions,
    );
    activeLanguages = [...requestedLangs];

    if (terminated || cancelledIds.has(request.request_id)) {
      await disposeWorker();
      workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
      return;
    }

    workerScope.postMessage({
      type: 'ready',
      request_id: request.request_id,
      languages: [...activeLanguages],
      engine: 'browser_wasm',
      cache_hit: cacheHit,
    });
  };

  const handleRecognize = async (
    request: Extract<WorkerRequest, { type: 'recognize' }>,
  ): Promise<void> => {
    if (terminated || cancelledIds.has(request.request_id)) {
      workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
      return;
    }

    const tesseract = await import('tesseract.js');
    activeRequestId = request.request_id;
    activePageNumber = request.page_number;

    if (terminated || cancelledIds.has(request.request_id)) {
      workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
      return;
    }

    if (activeWorker === null) {
      const initLangs = request.languages && request.languages.length > 0 ? request.languages : ['eng'];
      activeWorker = await tesseract.createWorker(initLangs, tesseract.OEM.LSTM_ONLY, {
        logger: (message) => {
          if (terminated || activeRequestId === null || cancelledIds.has(activeRequestId)) {
            return;
          }

          workerScope.postMessage({
            type: 'progress',
            request_id: activeRequestId,
            page_number: activePageNumber,
            progress: clampRatio(message.progress),
            status: message.status,
          });
        },
      });
      activeLanguages = [...initLangs];
    } else if (
      request.languages !== undefined &&
      request.languages.length > 0 &&
      request.languages.join('+') !== activeLanguages.join('+')
    ) {
      await activeWorker.reinitialize(request.languages.join('+'), tesseract.OEM.LSTM_ONLY);
      activeLanguages = [...request.languages];
    }

    if (terminated || cancelledIds.has(request.request_id)) {
      await disposeWorker();
      workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
      return;
    }

    await activeWorker.setParameters({
      tessedit_pageseg_mode: mapProfileToPsm(request.profile, tesseract.PSM),
    });

    const dimensions = await resolveImageDimensions(
      request.image,
      request.width_px,
      request.height_px,
    );
    const { imageLike } = toImageLike(request.image, dimensions.width, dimensions.height);

    const output = await activeWorker.recognize(imageLike, undefined, {
      text: true,
      blocks: true,
    });

    if (terminated || cancelledIds.has(request.request_id)) {
      workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
      return;
    }

    const mappedPage = mapTesseractPage(
      request.page_number,
      output.data,
      dimensions.width,
      dimensions.height,
    );

    workerScope.postMessage({
      type: 'result',
      request_id: request.request_id,
      page_number: request.page_number,
      page: mappedPage,
    });
  };

  const handleRenderPdfPage = async (
    request: Extract<WorkerRequest, { type: 'render_pdf_page' }>,
  ): Promise<void> => {
    if (terminated || cancelledIds.has(request.request_id)) {
      workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
      return;
    }

    if (typeof OffscreenCanvas === 'undefined') {
      postError(
        request.request_id,
        'engine_error',
        'OffscreenCanvas is unavailable for PDF rendering in this worker.',
      );
      return;
    }

    const pdfjs = await import('pdfjs-dist');
    if (request.pdf_worker_src !== undefined && request.pdf_worker_src.length > 0) {
      pdfjs.GlobalWorkerOptions.workerSrc = request.pdf_worker_src;
    }

    const loadingTask = pdfjs.getDocument({
      data: new Uint8Array(request.pdf_data),
      password: request.password,
      isOffscreenCanvasSupported: true,
    });

    try {
      const pdfDoc = await loadingTask.promise;
      try {
        if (terminated || cancelledIds.has(request.request_id)) {
          workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
          return;
        }

        const pageNumber = Math.min(Math.max(1, request.page_number), pdfDoc.numPages);
        const page = await pdfDoc.getPage(pageNumber);

        try {
          const viewport = page.getViewport({ scale: request.scale ?? 2.0 });
          const widthPx = Math.max(1, Math.ceil(viewport.width));
          const heightPx = Math.max(1, Math.ceil(viewport.height));
          const canvas = new OffscreenCanvas(widthPx, heightPx);
          const ctx = canvas.getContext('2d');

          if (ctx === null) {
            postError(request.request_id, 'engine_error', 'Could not acquire 2D OffscreenCanvas context.');
            return;
          }

          await page.render({
            canvas: null,
            canvasContext: ctx as unknown as CanvasRenderingContext2D,
            viewport,
          }).promise;

          if (terminated || cancelledIds.has(request.request_id)) {
            workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
            return;
          }

          const imageBlob = await canvas.convertToBlob({ type: 'image/png' });

          workerScope.postMessage({
            type: 'pdf_page_rendered',
            request_id: request.request_id,
            page_number: pageNumber,
            total_pages: pdfDoc.numPages,
            width_px: widthPx,
            height_px: heightPx,
            image_blob: imageBlob,
          });
        } finally {
          page.cleanup();
        }
      } finally {
        if (hasDestroyMethod(pdfDoc)) {
          await pdfDoc.destroy();
        }
      }
    } catch (error) {
      if (terminated || cancelledIds.has(request.request_id)) {
        workerScope.postMessage({ type: 'cancelled', request_id: request.request_id });
        return;
      }

      if (isPasswordError(error)) {
        postError(request.request_id, 'password_required', 'This PDF is password protected.');
        return;
      }

      postError(
        request.request_id,
        'engine_error',
        error instanceof Error ? error.message : 'PDF page rendering failed.',
      );
    } finally {
      try {
        await loadingTask.destroy();
      } catch {
        // Ignore teardown errors if document already destroyed the task.
      }
    }
  };

  workerScope.onmessage = (event: MessageEvent<WorkerRequest>): void => {
    const payload: unknown = event.data;

    if (!isWorkerRequest(payload)) {
      postError(
        'unknown',
        'invalid_request',
        'Worker message must include string type and request_id fields.',
      );
      return;
    }

    switch (payload.type) {
      case 'cancel':
        recordCancelled(payload.request_id);
        workerScope.postMessage({
          type: 'cancelled',
          request_id: payload.request_id,
        });
        return;

      case 'terminate':
        terminated = true;
        if (activeRequestId !== null) {
          recordCancelled(activeRequestId);
        }
        recordCancelled(payload.request_id);
        enqueueOperation(async () => {
          await disposeWorker();
          activeRequestId = null;
          workerScope.postMessage({
            type: 'cancelled',
            request_id: payload.request_id,
          });
        });
        return;

      case 'init':
        if (terminated) {
          workerScope.postMessage({ type: 'cancelled', request_id: payload.request_id });
          return;
        }
        cancelledIds.delete(payload.request_id);
        enqueueOperation(async () => {
          try {
            await handleInit(payload);
          } catch (error: unknown) {
            postError(
              payload.request_id,
              'engine_error',
              error instanceof Error ? error.message : 'Failed to initialize browser WASM OCR worker.',
            );
          }
        });
        return;

      case 'recognize':
        if (terminated) {
          workerScope.postMessage({ type: 'cancelled', request_id: payload.request_id });
          return;
        }
        cancelledIds.delete(payload.request_id);
        enqueueOperation(async () => {
          try {
            await handleRecognize(payload);
          } catch (error: unknown) {
            postError(
              payload.request_id,
              'engine_error',
              error instanceof Error ? error.message : 'Browser WASM OCR recognition failed.',
            );
          }
        });
        return;

      case 'render_pdf_page':
        if (terminated) {
          workerScope.postMessage({ type: 'cancelled', request_id: payload.request_id });
          return;
        }
        cancelledIds.delete(payload.request_id);
        enqueueOperation(async () => {
          try {
            await handleRenderPdfPage(payload);
          } catch (error: unknown) {
            postError(
              payload.request_id,
              'engine_error',
              error instanceof Error ? error.message : 'Failed to render PDF page in worker.',
            );
          }
        });
        return;

      default: {
        const exhaustiveCheck: never = payload;
        postError(
          'unknown',
          'invalid_request',
          `Unsupported worker request type: ${String(exhaustiveCheck)}`,
        );
      }
    }
  };
}
