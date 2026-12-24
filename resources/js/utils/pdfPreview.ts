/**
 * Client-side PDF preview image renderer using `pdfjs-dist` dynamically imported on demand.
 * Produces PNG `blob:` object URLs per page with zero external/CDN dependencies so previews
 * render even when server-side `pdftoppm` is unavailable or `browser_wasm` mode is active.
 */

const DEFAULT_PREVIEW_SCALE = 1.5;
const DEFAULT_MAX_PAGES = 50;
const MAX_CANVAS_DIMENSION_PX = 2000;
const PDF_WORKER_SPECIFIER: string = 'pdfjs-dist/build/pdf.worker.min.mjs';

export interface RenderPdfPreviewOptions {
  scale?: number;
  maxPages?: number;
  password?: string;
  signal?: AbortSignal;
}

export interface RenderPdfPreviewResult {
  previewUrls: Record<string, string>;
  pageCount: number;
  revoke: () => void;
}

type PdfJsModule = Awaited<ReturnType<typeof importPdfJs>>;
type PdfLoadingTask = ReturnType<PdfJsModule['getDocument']>;
type PdfDocumentProxy = Awaited<PdfLoadingTask['promise']>;

async function importPdfJs() {
  return await import('pdfjs-dist');
}

function hasDestroyMethod(value: object): value is { destroy: () => unknown } {
  return 'destroy' in value && typeof value.destroy === 'function';
}

function throwIfAborted(signal: AbortSignal | undefined): void {
  if (signal?.aborted) {
    throw new DOMException('PDF preview rendering aborted.', 'AbortError');
  }
}

function isAbortLikeError(error: unknown): boolean {
  if (typeof error !== 'object' || error === null || !('name' in error)) {
    return false;
  }

  return error.name === 'AbortError' || error.name === 'RenderingCancelledException';
}

function isWorkerLoadError(error: unknown): boolean {
  if (!(error instanceof Error)) {
    return false;
  }

  if (error.name === 'PasswordException' || error.name === 'InvalidPDFException') {
    return false;
  }

  const message = error.message.toLowerCase();
  return (
    message.includes('workersrc') ||
    message.includes('fake worker') ||
    message.includes('pdf.worker') ||
    message.includes('worker failed') ||
    message.includes('failed to fetch') ||
    message.includes('dynamically imported module')
  );
}

function resolveDefaultPdfWorkerSrc(): string | null {
  try {
    // Library build preserves this bare URL sentinel so consumers resolve pdf.worker.min.mjs without inlining it.
    return new URL('pdfjs-dist/build/pdf.worker.min.mjs', import.meta.url).toString();
  } catch {
    return null;
  }
}

async function tryLoadLocalPdfWorkerFallback(): Promise<boolean> {
  const scope = globalThis as typeof globalThis & { pdfjsWorker?: unknown };
  if (scope.pdfjsWorker !== undefined) {
    return true;
  }

  try {
    const workerModule: unknown = await import(PDF_WORKER_SPECIFIER);
    if (
      typeof workerModule === 'object' &&
      workerModule !== null &&
      'WorkerMessageHandler' in workerModule
    ) {
      scope.pdfjsWorker = workerModule;
      return true;
    }
  } catch {
    // Fall through to report an actionable configuration error.
  }

  return false;
}

async function readSourceBytes(source: ArrayBuffer | Blob | Uint8Array): Promise<Uint8Array> {
  if (source instanceof Uint8Array) {
    return source.slice();
  }

  if (source instanceof ArrayBuffer) {
    return new Uint8Array(source.slice(0));
  }

  return new Uint8Array(await source.arrayBuffer());
}

function canvasToPngBlob(canvas: HTMLCanvasElement): Promise<Blob> {
  return new Promise<Blob>((resolve, reject) => {
    canvas.toBlob((blob) => {
      if (blob === null) {
        reject(new Error('Failed to encode rendered PDF page as a PNG blob.'));
        return;
      }
      resolve(blob);
    }, 'image/png');
  });
}

async function openPdfDocument(
  pdfjs: PdfJsModule,
  pdfBytes: Uint8Array,
  password: string | undefined,
  signal: AbortSignal | undefined,
): Promise<{ loadingTask: PdfLoadingTask; pdfDoc: PdfDocumentProxy }> {
  const openOnce = async (): Promise<{ loadingTask: PdfLoadingTask; pdfDoc: PdfDocumentProxy }> => {
    throwIfAborted(signal);
    const loadingTask = pdfjs.getDocument(
      password !== undefined
        ? { data: pdfBytes.slice(), password }
        : { data: pdfBytes.slice() },
    );

    const onLoadingAbort = (): void => {
      void loadingTask.destroy().catch(() => {
        // Ignore teardown errors during abort.
      });
    };

    signal?.addEventListener('abort', onLoadingAbort, { once: true });
    try {
      const pdfDoc = await loadingTask.promise;
      return { loadingTask, pdfDoc };
    } catch (error) {
      try {
        await loadingTask.destroy();
      } catch {
        // Ignore teardown errors from a failed loading task.
      }
      throwIfAborted(signal);
      throw error;
    } finally {
      signal?.removeEventListener('abort', onLoadingAbort);
    }
  };

  try {
    return await openOnce();
  } catch (error) {
    if (isAbortLikeError(error) || signal?.aborted) {
      throwIfAborted(signal);
      throw error;
    }

    if (!isWorkerLoadError(error)) {
      throw error;
    }

    const fallbackLoaded = await tryLoadLocalPdfWorkerFallback();
    if (!fallbackLoaded) {
      throw new Error(
        'Unable to load the local PDF.js worker (pdfjs-dist/build/pdf.worker.min.mjs). ' +
          'Configure pdfjs.GlobalWorkerOptions.workerSrc in your application to render PDF previews.',
        { cause: error },
      );
    }

    return await openOnce();
  }
}

/**
 * Safely revokes `blob:` object URLs while ignoring non-blob URLs and environments
 * without `URL.revokeObjectURL`.
 */
export function revokePreviewUrls(urls: Readonly<Record<string, string>> | readonly string[]): void {
  if (typeof URL === 'undefined' || typeof URL.revokeObjectURL !== 'function') {
    return;
  }

  const values = Array.isArray(urls) ? urls : Object.values(urls);
  for (const url of values) {
    if (typeof url === 'string' && url.startsWith('blob:')) {
      URL.revokeObjectURL(url);
    }
  }
}

/**
 * Renders PDF pages in the browser onto capped white-background PNG canvases and returns
 * a map of 1-indexed page numbers to `blob:` object URLs along with an idempotent `revoke()`.
 */
export async function renderPdfToPreviewUrls(
  source: ArrayBuffer | Blob | Uint8Array,
  options: RenderPdfPreviewOptions = {},
): Promise<RenderPdfPreviewResult> {
  if (typeof document === 'undefined') {
    throw new Error('PDF preview rendering requires a browser DOM environment.');
  }

  if (typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function') {
    throw new Error('URL.createObjectURL is unavailable for PDF preview rendering.');
  }

  const { signal, password } = options;
  throwIfAborted(signal);

  const requestedScale =
    options.scale !== undefined && Number.isFinite(options.scale) && options.scale > 0
      ? options.scale
      : DEFAULT_PREVIEW_SCALE;
  const maxPages =
    options.maxPages !== undefined && Number.isFinite(options.maxPages)
      ? Math.max(0, Math.floor(options.maxPages))
      : DEFAULT_MAX_PAGES;

  const pdfBytes = await readSourceBytes(source);
  throwIfAborted(signal);

  const pdfjs = await importPdfJs();
  throwIfAborted(signal);

  if (!pdfjs.GlobalWorkerOptions.workerSrc) {
    const defaultWorkerSrc = resolveDefaultPdfWorkerSrc();
    if (defaultWorkerSrc !== null) {
      pdfjs.GlobalWorkerOptions.workerSrc = defaultWorkerSrc;
    }
  }

  const previewUrls: Record<string, string> = {};
  const { loadingTask, pdfDoc } = await openPdfDocument(pdfjs, pdfBytes, password, signal);

  try {
    try {
      throwIfAborted(signal);

      const pageCount = pdfDoc.numPages;
      const pagesToRender = Math.min(pageCount, maxPages);

      for (let pageNumber = 1; pageNumber <= pagesToRender; pageNumber += 1) {
        throwIfAborted(signal);

        const page = await pdfDoc.getPage(pageNumber);
        try {
          throwIfAborted(signal);

          const baseViewport = page.getViewport({ scale: requestedScale });
          const maxBaseDimension = Math.max(baseViewport.width, baseViewport.height);
          const clampedScale =
            maxBaseDimension > MAX_CANVAS_DIMENSION_PX
              ? (requestedScale * MAX_CANVAS_DIMENSION_PX) / maxBaseDimension
              : requestedScale;
          const viewport =
            clampedScale === requestedScale ? baseViewport : page.getViewport({ scale: clampedScale });

          const widthPx = Math.max(1, Math.min(MAX_CANVAS_DIMENSION_PX, Math.ceil(viewport.width)));
          const heightPx = Math.max(1, Math.min(MAX_CANVAS_DIMENSION_PX, Math.ceil(viewport.height)));
          const canvas = document.createElement('canvas');
          canvas.width = widthPx;
          canvas.height = heightPx;

          try {
            const ctx = canvas.getContext('2d');
            if (ctx === null) {
              throw new Error('Could not acquire 2D canvas context for PDF preview rendering.');
            }

            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, widthPx, heightPx);

            const renderTask = page.render({
              canvas,
              canvasContext: ctx,
              viewport,
            });

            const onRenderAbort = (): void => {
              try {
                renderTask.cancel();
              } catch {
                // Ignore cancellation errors during abort teardown.
              }
            };

            signal?.addEventListener('abort', onRenderAbort, { once: true });
            try {
              await renderTask.promise;
            } catch (error) {
              if (isAbortLikeError(error) || signal?.aborted) {
                throwIfAborted(signal);
              }
              throw error;
            } finally {
              signal?.removeEventListener('abort', onRenderAbort);
            }

            throwIfAborted(signal);
            const blob = await canvasToPngBlob(canvas);
            throwIfAborted(signal);

            previewUrls[String(pageNumber)] = URL.createObjectURL(blob);
          } finally {
            canvas.width = 0;
            canvas.height = 0;
          }
        } finally {
          page.cleanup();
        }
      }

      let revoked = false;
      const revoke = (): void => {
        if (revoked) {
          return;
        }
        revoked = true;
        revokePreviewUrls(previewUrls);
      };

      return { previewUrls, pageCount, revoke };
    } catch (error) {
      revokePreviewUrls(previewUrls);
      if (isAbortLikeError(error) || signal?.aborted) {
        throwIfAborted(signal);
      }
      throw error;
    } finally {
      if (hasDestroyMethod(pdfDoc)) {
        try {
          await pdfDoc.destroy();
        } catch {
          // Ignore teardown errors when closing the PDF document.
        }
      }
    }
  } finally {
    try {
      await loadingTask.destroy();
    } catch {
      // Ignore teardown errors if document already destroyed the task.
    }
  }
}
