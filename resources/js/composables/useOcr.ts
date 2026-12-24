/**
 * Headless OCR lifecycle composable managing capabilities, server uploads,
 * password-protected PDF retries, polling, cancellation, region re-OCR,
 * template application, and local `browser_wasm` execution via Web Worker.
 */

import { computed, getCurrentScope, onScopeDispose, readonly, shallowRef } from 'vue';
import type { ComputedRef, DeepReadonly, Ref } from 'vue';
import type {
  BoundingBox,
  CapabilitiesPayload,
  ChunkUploadProgress,
  OcrPageResult,
  OcrProfile,
  OcrResult,
  OcrWord,
  PdfTextLayerMode,
  ScanProgress,
  ScanResponse,
  WorkerRequest,
  WorkerResponse,
} from '../types';
import { uploadFileInChunks } from '../utils/chunkUploader';
import {
  DEFAULT_OCR_PREFIX,
  isAbortError,
  joinOcrUrl,
  OcrApiError,
  ocrFetch,
  ocrFetchJson,
} from '../utils/http';
import { revokePreviewUrls } from '../utils/pdfPreview';
import { scanPii } from '../utils/piiScanner';

export type UseOcrStatus =
  | 'idle'
  | 'uploading'
  | 'queued'
  | 'processing'
  | 'completed'
  | 'failed'
  | 'cancelled'
  | 'password_required';

export interface UseOcrOptions {
  prefix?: string;
  driver?: string;
  profile?: OcrProfile;
  targetKey?: string;
  languages?: string[];
  pollIntervalMs?: number;
  maxPollAttempts?: number;
  workerFactory?: () => Worker;
}

export interface UploadScanOptions {
  driver?: string;
  profile?: OcrProfile;
  languages?: string[];
  pdfTextLayerMode?: PdfTextLayerMode;
  pdfPassword?: string;
  targetKey?: string;
  templateId?: string;
  deferred?: boolean;
  async?: boolean;
  fixtureKey?: string;
  preprocessOverrides?: Record<string, unknown>;
  zeroServerImage?: boolean;
  syncToServer?: boolean;
}

export interface BrowserWasmScanOptions {
  profile?: OcrProfile;
  languages?: string[];
  pdfPassword?: string;
  pdfScale?: number;
  pdfWorkerSrc?: string;
  workerPath?: string;
  corePath?: string;
  langPath?: string;
  syncToServer?: boolean;
  zeroServerImage?: boolean;
}

export interface UploadChunkedOptions extends UploadScanOptions {
  chunkSize?: number;
  maxRetries?: number;
  resumeUploadId?: string;
  uploadedChunks?: readonly number[];
  cleanupOnAbort?: boolean;
  onProgress?: (progress: ChunkUploadProgress) => void;
}

export interface ReocrRegionResponse {
  page: number;
  bbox: BoundingBox;
  text: string;
  words: OcrWord[];
  average_confidence: number;
  page_result?: OcrPageResult;
}

export interface UseOcrReturn {
  capabilities: DeepReadonly<Ref<CapabilitiesPayload | null>>;
  scan: DeepReadonly<Ref<ScanResponse | null>>;
  status: Readonly<Ref<UseOcrStatus>>;
  progress: DeepReadonly<Ref<ScanProgress | null>>;
  chunkProgress: DeepReadonly<Ref<ChunkUploadProgress | null>>;
  isScanning: ComputedRef<boolean>;
  error: Readonly<Ref<string | null>>;
  requiresPassword: Readonly<Ref<boolean>>;
  passwordRequiredScanId: Readonly<Ref<string | null>>;
  refreshCapabilities: () => Promise<CapabilitiesPayload | null>;
  upload: (files: File | File[], opts?: UploadScanOptions) => Promise<ScanResponse | null>;
  uploadChunked: (file: File, opts?: UploadChunkedOptions) => Promise<ScanResponse | null>;
  submitPassword: (password: string) => Promise<ScanResponse | null>;
  cancel: () => void;
  reocrRegion: (
    page: number,
    bbox: BoundingBox,
    overrides?: Record<string, unknown>,
  ) => Promise<ReocrRegionResponse | null>;
  applyTemplate: (templateId: string) => Promise<ScanResponse | null>;
  scanWithBrowserWasm: (file: File, opts?: BrowserWasmScanOptions) => Promise<OcrResult | null>;
}

function createRequestId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }

  return `req_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
}

async function computeSha256Hex(buffer: ArrayBuffer): Promise<string> {
  if (typeof crypto === 'undefined' || crypto.subtle === undefined) {
    return '';
  }

  try {
    const digest = await crypto.subtle.digest('SHA-256', buffer);
    const bytes = new Uint8Array(digest);
    return Array.from(bytes)
      .map((byte) => byte.toString(16).padStart(2, '0'))
      .join('');
  } catch {
    return '';
  }
}

function delayWithAbort(ms: number, signal: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    if (signal.aborted) {
      reject(new DOMException('Polling aborted.', 'AbortError'));
      return;
    }

    const timer = setTimeout(() => {
      signal.removeEventListener('abort', onAbort);
      resolve();
    }, ms);

    const onAbort = (): void => {
      clearTimeout(timer);
      reject(new DOMException('Polling aborted.', 'AbortError'));
    };

    signal.addEventListener('abort', onAbort, { once: true });
  });
}

function isPdfFile(file: File): boolean {
  return (
    file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf')
  );
}

function createLocalPreviewUrl(source: Blob): string | null {
  if (typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function') {
    return null;
  }

  try {
    return URL.createObjectURL(source);
  } catch {
    return null;
  }
}

export function useOcr(options: UseOcrOptions = {}): UseOcrReturn {
  const prefix = options.prefix ?? DEFAULT_OCR_PREFIX;
  const pollIntervalMs = options.pollIntervalMs ?? 800;
  const maxPollAttempts = options.maxPollAttempts ?? 120;

  const capabilities = shallowRef<CapabilitiesPayload | null>(null);
  const scan = shallowRef<ScanResponse | null>(null);
  const status = shallowRef<UseOcrStatus>('idle');
  const progress = shallowRef<ScanProgress | null>(null);
  const chunkProgress = shallowRef<ChunkUploadProgress | null>(null);
  const error = shallowRef<string | null>(null);
  const requiresPassword = shallowRef<boolean>(false);
  const passwordRequiredScanId = shallowRef<string | null>(null);

  const isScanning = computed(
    () =>
      status.value === 'uploading' ||
      status.value === 'queued' ||
      status.value === 'processing',
  );

  let activeController: AbortController | null = null;
  let capabilitiesController: AbortController | null = null;
  let reocrController: AbortController | null = null;
  let activeWorker: Worker | null = null;
  let activeWorkerRequestId: string | null = null;
  let requestSeq = 0;
  let capabilitiesSeq = 0;
  let reocrSeq = 0;
  const managedPreviewUrls: string[] = [];

  const revokeManagedPreviewUrls = (): void => {
    if (managedPreviewUrls.length === 0) {
      return;
    }
    revokePreviewUrls(managedPreviewUrls);
    managedPreviewUrls.length = 0;
  };

  // Retained in-memory only while awaiting a password retry; cleared immediately after success or cancel.
  let pendingPasswordFiles: File[] | null = null;
  let pendingPasswordOptions: UploadScanOptions | undefined;
  let pendingPasswordWasChunked = false;
  let pendingPasswordChunkOptions: UploadChunkedOptions | undefined;

  const clearPendingPasswordState = (): void => {
    pendingPasswordFiles = null;
    pendingPasswordOptions = undefined;
    pendingPasswordWasChunked = false;
    pendingPasswordChunkOptions = undefined;
  };

  const terminateWorker = (): void => {
    if (activeWorker !== null) {
      if (activeWorkerRequestId !== null) {
        try {
          const msg: WorkerRequest = {
            type: 'cancel',
            request_id: activeWorkerRequestId,
          };
          activeWorker.postMessage(msg);
        } catch {
          // Ignore worker postMessage errors during teardown.
        }
      }
      activeWorker.terminate();
      activeWorker = null;
      activeWorkerRequestId = null;
    }
  };

  const abortActiveRequest = (): void => {
    if (activeController !== null) {
      activeController.abort();
      activeController = null;
    }
    if (reocrController !== null) {
      reocrController.abort();
      reocrController = null;
    }
    terminateWorker();
  };

  const cancel = (): void => {
    requestSeq += 1;
    reocrSeq += 1;
    abortActiveRequest();
    revokeManagedPreviewUrls();
    clearPendingPasswordState();
    passwordRequiredScanId.value = null;
    requiresPassword.value = false;
    if (isScanning.value) {
      status.value = 'cancelled';
    }
  };

  const refreshCapabilities = async (): Promise<CapabilitiesPayload | null> => {
    capabilitiesController?.abort();
    const seq = ++capabilitiesSeq;
    const controller = new AbortController();
    capabilitiesController = controller;

    try {
      const { data } = await ocrFetchJson<CapabilitiesPayload>(
        joinOcrUrl(prefix, '/capabilities'),
        { method: 'GET', signal: controller.signal },
      );
      if (seq !== capabilitiesSeq) {
        return null;
      }
      capabilities.value = data;
      return data;
    } catch (cause) {
      if (isAbortError(cause) || seq !== capabilitiesSeq) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to load OCR capabilities.';
      return null;
    } finally {
      if (capabilitiesController === controller) {
        capabilitiesController = null;
      }
    }
  };

  const computePollDelayMs = (attempt: number, consecutiveErrors: number): number => {
    const maxDelayMs = Math.max(pollIntervalMs, 10_000);
    if (consecutiveErrors > 0) {
      const expDelay = Math.min(maxDelayMs, pollIntervalMs * Math.pow(2, consecutiveErrors));
      const jitter = 0.85 + Math.random() * 0.3;
      return Math.max(1, Math.round(expDelay * jitter));
    }

    if (attempt < 2) {
      return pollIntervalMs;
    }

    const expDelay = Math.min(maxDelayMs, pollIntervalMs * Math.pow(1.5, Math.min(8, attempt - 1)));
    const jitter = 0.85 + Math.random() * 0.3;
    return Math.max(1, Math.round(expDelay * jitter));
  };

  const isTransientPollError = (cause: unknown): boolean => {
    if (isAbortError(cause)) {
      return false;
    }
    if (cause instanceof OcrApiError) {
      return cause.status === 408 || cause.status === 429 || cause.status >= 500;
    }
    return true;
  };

  const extractScanFailureMessage = (data: ScanResponse): string => {
    const firstError = data.result?.warnings.find((w) => w.severity === 'error')?.message;
    return firstError && firstError.length > 0 ? firstError : 'OCR processing failed.';
  };

  const pollUntilComplete = async (
    scanId: string,
    seq: number,
    signal: AbortSignal,
  ): Promise<ScanResponse | null> => {
    const MAX_TRANSIENT_POLL_ERRORS = 3;
    let consecutiveTransientErrors = 0;

    for (let attempt = 0; attempt < maxPollAttempts; attempt += 1) {
      const delayMs = computePollDelayMs(attempt, consecutiveTransientErrors);
      await delayWithAbort(delayMs, signal);
      if (seq !== requestSeq || signal.aborted) {
        return null;
      }

      let data: ScanResponse;
      try {
        const res = await ocrFetchJson<ScanResponse>(
          joinOcrUrl(prefix, `/scans/${encodeURIComponent(scanId)}`),
          { method: 'GET', signal },
        );
        data = res.data;
        consecutiveTransientErrors = 0;
      } catch (cause) {
        if (isAbortError(cause) || seq !== requestSeq || signal.aborted) {
          return null;
        }
        if (isTransientPollError(cause) && consecutiveTransientErrors < MAX_TRANSIENT_POLL_ERRORS) {
          consecutiveTransientErrors += 1;
          continue;
        }
        status.value = 'failed';
        error.value = cause instanceof Error ? cause.message : 'OCR polling failed.';
        return null;
      }

      if (seq !== requestSeq) {
        return null;
      }

      scan.value = data;
      progress.value = data.progress;

      if (data.requires_password) {
        passwordRequiredScanId.value = data.scan_id;
        requiresPassword.value = true;
        status.value = 'password_required';
        return data;
      }

      if (data.status === 'completed') {
        status.value = 'completed';
        return data;
      }

      if (data.status === 'failed') {
        status.value = 'failed';
        error.value = extractScanFailureMessage(data);
        return data;
      }

      status.value = data.status === 'queued' ? 'queued' : 'processing';
    }

    status.value = 'failed';
    error.value = 'Timed out waiting for OCR scan completion.';
    return scan.value;
  };

  const buildUploadFormData = (files: readonly File[], opts: UploadScanOptions): FormData => {
    const formData = new FormData();

    if (files.length === 1 && files[0] !== undefined) {
      formData.append('file', files[0]);
    } else {
      for (const file of files) {
        formData.append('files[]', file);
      }
    }

    const driver = opts.driver ?? options.driver;
    const profile = opts.profile ?? options.profile;
    const targetKey = opts.targetKey ?? options.targetKey;
    const languages = opts.languages ?? options.languages;

    if (driver !== undefined && driver !== '') {
      formData.append('driver', driver);
    }
    if (profile !== undefined) {
      formData.append('profile', profile);
    }
    if (targetKey !== undefined && targetKey !== '') {
      formData.append('target_key', targetKey);
    }
    if (languages !== undefined) {
      for (const lang of languages) {
        formData.append('languages[]', lang);
      }
    }
    if (opts.pdfTextLayerMode !== undefined) {
      formData.append('pdf_text_layer_mode', opts.pdfTextLayerMode);
    }
    if (opts.pdfPassword !== undefined && opts.pdfPassword.length > 0) {
      formData.append('pdf_password', opts.pdfPassword);
    }
    if (opts.templateId !== undefined && opts.templateId !== '') {
      formData.append('template_id', opts.templateId);
    }
    if (opts.deferred === true) {
      formData.append('deferred', '1');
    }
    if (opts.async === true) {
      formData.append('async', '1');
    }
    if (opts.fixtureKey !== undefined && opts.fixtureKey !== '') {
      formData.append('fixture_key', opts.fixtureKey);
    }
    if (opts.preprocessOverrides !== undefined) {
      formData.append('preprocess_overrides', JSON.stringify(opts.preprocessOverrides));
    }
    if (opts.zeroServerImage === true) {
      formData.append('zero_server_image', '1');
    }

    return formData;
  };

  const syncBrowserResultToServer = async (
    result: OcrResult,
    zeroServerImage: boolean,
    signal: AbortSignal,
  ): Promise<ScanResponse> => {
    const { data } = await ocrFetchJson<ScanResponse>(joinOcrUrl(prefix, '/scans'), {
      method: 'POST',
      signal,
      body: JSON.stringify({
        driver: 'browser_wasm',
        browser_result: result,
        zero_server_image: zeroServerImage,
      }),
    });

    return data;
  };

  const sendWorkerMessage = <T extends WorkerResponse>(
    worker: Worker,
    request: WorkerRequest,
    matchTypes: ReadonlyArray<WorkerResponse['type']>,
    signal?: AbortSignal,
    onProgress?: (progressMsg: Extract<WorkerResponse, { type: 'progress' }>) => void,
  ): Promise<T> => {
    return new Promise<T>((resolve, reject) => {
      if (signal?.aborted) {
        reject(new DOMException('Browser WASM OCR cancelled.', 'AbortError'));
        return;
      }

      activeWorkerRequestId = request.request_id;
      let settled = false;

      const cleanup = (): void => {
        worker.removeEventListener('message', onMessage);
        worker.removeEventListener('error', onError);
        signal?.removeEventListener('abort', onAbort);
      };

      const onAbort = (): void => {
        if (settled) {
          return;
        }
        settled = true;
        cleanup();
        reject(new DOMException('Browser WASM OCR cancelled.', 'AbortError'));
        terminateWorker();
      };

      const onMessage = (event: MessageEvent<WorkerResponse>): void => {
        const msg = event.data;
        if (msg.request_id !== request.request_id || settled) {
          return;
        }

        if (msg.type === 'progress') {
          onProgress?.(msg);
          return;
        }

        if (msg.type === 'error') {
          settled = true;
          cleanup();
          const err = new Error(msg.message);
          err.name = msg.code === 'password_required' ? 'PasswordRequiredError' : 'WorkerError';
          reject(err);
          return;
        }

        if (msg.type === 'cancelled') {
          settled = true;
          cleanup();
          reject(new DOMException('Browser WASM OCR cancelled.', 'AbortError'));
          return;
        }

        if (matchTypes.includes(msg.type)) {
          settled = true;
          cleanup();
          resolve(msg as T);
        }
      };

      const onError = (event: ErrorEvent): void => {
        if (settled) {
          return;
        }
        settled = true;
        cleanup();
        reject(new Error(event.message || 'Browser WASM OCR worker error.'));
      };

      signal?.addEventListener('abort', onAbort, { once: true });
      worker.addEventListener('message', onMessage);
      worker.addEventListener('error', onError);
      worker.postMessage(request);
    });
  };

  const createBrowserWorker = (): Worker => {
    if (options.workerFactory !== undefined) {
      return options.workerFactory();
    }

    // Library build rewrites this URL to the published relative `./workers/tesseract.js` entry
    // without `@vite-ignore` or pre-bundled `/assets/` chunks so consumers bundle optional peers.
    return new Worker(new URL('../workers/tesseract.worker.ts', import.meta.url), {
      type: 'module',
    });
  };

  const executeBrowserWasmFiles = async (
    fileList: readonly File[],
    opts: BrowserWasmScanOptions = {},
  ): Promise<ScanResponse | null> => {
    if (fileList.length === 0) {
      error.value = 'Please select at least one file to scan.';
      return null;
    }

    abortActiveRequest();
    revokeManagedPreviewUrls();
    const seq = ++requestSeq;
    const controller = new AbortController();
    activeController = controller;

    error.value = null;
    passwordRequiredScanId.value = null;
    requiresPassword.value = false;
    status.value = 'processing';
    progress.value = { processed_pages: 0, total_pages: fileList.length, percent: 0 };

    const startedAt = performance.now();
    const worker = createBrowserWorker();
    activeWorker = worker;
    const localPreviewUrls: Record<string, string> = {};
    let committedPreviewUrls = false;

    try {
      const languages = opts.languages ?? options.languages ?? ['eng'];
      const profile = opts.profile ?? options.profile ?? 'balanced';

      await sendWorkerMessage<Extract<WorkerResponse, { type: 'ready' }>>(
        worker,
        {
          type: 'init',
          request_id: createRequestId(),
          languages,
          worker_path: opts.workerPath,
          core_path: opts.corePath,
          lang_path: opts.langPath,
        },
        ['ready'],
        controller.signal,
        (msg) => {
          if (seq === requestSeq) {
            progress.value = {
              processed_pages: 0,
              total_pages: fileList.length,
              percent: Math.round(msg.progress * 15),
            };
          }
        },
      );

      if (seq !== requestSeq || controller.signal.aborted) {
        return null;
      }

      const pages: OcrPageResult[] = [];
      const fileHashes: string[] = [];
      const totalFiles = fileList.length;

      for (let fileIndex = 0; fileIndex < totalFiles; fileIndex += 1) {
        const file = fileList[fileIndex];
        if (file === undefined) {
          continue;
        }

        const fileSliceStart = 15 + (fileIndex / Math.max(1, totalFiles)) * 85;
        const fileSliceSpan = 85 / Math.max(1, totalFiles);

        const fileBuffer = await file.arrayBuffer();
        if (seq !== requestSeq || controller.signal.aborted) {
          return null;
        }

        fileHashes.push(await computeSha256Hex(fileBuffer));

        if (isPdfFile(file)) {
          let pageNumber = 1;
          let totalPages = 1;

          while (pageNumber <= totalPages) {
            const rendered = await sendWorkerMessage<
              Extract<WorkerResponse, { type: 'pdf_page_rendered' }>
            >(
              worker,
              {
                type: 'render_pdf_page',
                request_id: createRequestId(),
                page_number: pageNumber,
                pdf_data: fileBuffer.slice(0),
                scale: opts.pdfScale ?? 2.0,
                password: opts.pdfPassword,
                pdf_worker_src: opts.pdfWorkerSrc,
              },
              ['pdf_page_rendered'],
              controller.signal,
            );

            totalPages = rendered.total_pages;
            const outputPageNumber = pages.length + 1;
            const pdfPagePreviewUrl = createLocalPreviewUrl(rendered.image_blob);
            if (pdfPagePreviewUrl !== null) {
              localPreviewUrls[String(outputPageNumber)] = pdfPagePreviewUrl;
            }

            const recognized = await sendWorkerMessage<Extract<WorkerResponse, { type: 'result' }>>(
              worker,
              {
                type: 'recognize',
                request_id: createRequestId(),
                page_number: pageNumber,
                image: rendered.image_blob,
                profile,
                languages,
                width_px: rendered.width_px,
                height_px: rendered.height_px,
              },
              ['result'],
              controller.signal,
              (msg) => {
                if (seq === requestSeq) {
                  const pageFraction = (pageNumber - 1 + msg.progress) / Math.max(1, totalPages);
                  progress.value = {
                    processed_pages: pages.length,
                    total_pages: Math.max(pages.length + (totalPages - pageNumber + 1), totalFiles),
                    percent: Math.round(fileSliceStart + pageFraction * fileSliceSpan),
                  };
                }
              },
            );

            pages.push({
              ...recognized.page,
              page_number: outputPageNumber,
            });
            progress.value = {
              processed_pages: pages.length,
              total_pages: Math.max(pages.length + (totalPages - pageNumber), totalFiles),
              percent: Math.round(fileSliceStart + (pageNumber / Math.max(1, totalPages)) * fileSliceSpan),
            };
            pageNumber += 1;
          }
        } else {
          const outputPageNumber = pages.length + 1;
          if (file.type.startsWith('image/')) {
            const imagePreviewUrl = createLocalPreviewUrl(file);
            if (imagePreviewUrl !== null) {
              localPreviewUrls[String(outputPageNumber)] = imagePreviewUrl;
            }
          }

          const recognized = await sendWorkerMessage<Extract<WorkerResponse, { type: 'result' }>>(
            worker,
            {
              type: 'recognize',
              request_id: createRequestId(),
              page_number: outputPageNumber,
              image: file,
              profile,
              languages,
            },
            ['result'],
            controller.signal,
            (msg) => {
              if (seq === requestSeq) {
                progress.value = {
                  processed_pages: pages.length,
                  total_pages: Math.max(pages.length + 1, totalFiles),
                  percent: Math.round(fileSliceStart + msg.progress * fileSliceSpan),
                };
              }
            },
          );
          pages.push({
            ...recognized.page,
            page_number: outputPageNumber,
          });
        }
      }

      if (seq !== requestSeq || controller.signal.aborted) {
        return null;
      }

      let fileHash: string;
      if (fileHashes.length === 1) {
        fileHash = fileHashes[0] ?? '';
      } else {
        const encoded = new TextEncoder().encode(fileHashes.join(':'));
        const combinedBuffer = new ArrayBuffer(encoded.byteLength);
        new Uint8Array(combinedBuffer).set(encoded);
        fileHash = await computeSha256Hex(combinedBuffer);
      }

      const fullText = pages
        .map((page) => page.lines.map((line) => line.text).join('\n'))
        .join('\n\n')
        .trim();
      const averageConfidence =
        pages.length > 0
          ? Number(
              (
                pages.reduce((sum, page) => sum + page.average_confidence, 0) / pages.length
              ).toFixed(4),
            )
          : 0;

      const ocrResult: OcrResult = {
        id: createRequestId(),
        text: fullText,
        markdown: null,
        average_confidence: averageConfidence,
        file_hash: fileHash,
        pages,
        quality_report: {
          overall_score: Math.round(averageConfidence * 100),
          estimated_dpi: 300,
          skew_angle_degrees: 0,
          contrast_ratio: 0,
          lighting_variance: 0,
          blur_score: 0,
          ink_coverage_ratio: 0,
          tips: [],
        },
        structured_payload: null,
        barcodes: [],
        figures: [],
        template_match: null,
        extracted_fields: {},
        trace: {
          engine: 'tesseract.js',
          driver: 'browser_wasm',
          data_locality: 'browser',
          stage_timings_ms: {
            ocr: Math.max(0, Math.round(performance.now() - startedAt)),
          },
          cache_hit: false,
          retry_count: 0,
        },
        duplicate_of: null,
        warnings: [],
      };

      const piiFindings = pages.flatMap((page) =>
        scanPii(
          page.lines.map((line) => line.text).join('\n'),
          page.page_number,
        ),
      );

      let finalScan: ScanResponse;
      if (opts.syncToServer === true) {
        finalScan = await syncBrowserResultToServer(
          ocrResult,
          opts.zeroServerImage ?? true,
          controller.signal,
        );
      } else {
        finalScan = {
          scan_id: ocrResult.id,
          status: 'completed',
          progress: {
            processed_pages: pages.length,
            total_pages: pages.length,
            percent: 100,
          },
          requires_password: false,
          original_filename: fileList.map((f) => f.name).join(', '),
          preview_urls: localPreviewUrls,
          redacted_preview_urls: {},
          pii_findings: piiFindings,
          result: ocrResult,
        };
      }

      if (seq !== requestSeq || controller.signal.aborted) {
        return null;
      }

      if (opts.syncToServer === true) {
        const mergedPreviewUrls: Record<string, string> = { ...finalScan.preview_urls };
        const unusedLocalUrls: string[] = [];

        for (const [pageKey, localUrl] of Object.entries(localPreviewUrls)) {
          const serverUrl = mergedPreviewUrls[pageKey];
          if (typeof serverUrl === 'string' && serverUrl.trim().length > 0) {
            unusedLocalUrls.push(localUrl);
          } else {
            mergedPreviewUrls[pageKey] = localUrl;
            managedPreviewUrls.push(localUrl);
          }
        }

        if (unusedLocalUrls.length > 0) {
          revokePreviewUrls(unusedLocalUrls);
        }

        finalScan = {
          ...finalScan,
          preview_urls: mergedPreviewUrls,
        };
      } else {
        managedPreviewUrls.push(...Object.values(localPreviewUrls));
      }

      committedPreviewUrls = true;
      scan.value = finalScan;
      clearPendingPasswordState();
      passwordRequiredScanId.value = null;
      progress.value = {
        processed_pages: pages.length,
        total_pages: pages.length,
        percent: 100,
      };
      status.value = 'completed';

      return finalScan;
    } catch (cause) {
      if (isAbortError(cause) || seq !== requestSeq) {
        if (seq === requestSeq) {
          status.value = 'cancelled';
        }
        return null;
      }

      if (cause instanceof Error && cause.name === 'PasswordRequiredError') {
        pendingPasswordFiles = [...fileList];
        pendingPasswordOptions = {
          driver: 'browser_wasm',
          profile: opts.profile,
          languages: opts.languages,
          zeroServerImage: opts.zeroServerImage,
          syncToServer: opts.syncToServer,
        };
        pendingPasswordWasChunked = false;
        pendingPasswordChunkOptions = undefined;
        passwordRequiredScanId.value = null;
        requiresPassword.value = true;
        status.value = 'password_required';
        error.value = cause.message;
        return null;
      }

      status.value = 'failed';
      error.value = cause instanceof Error ? cause.message : 'Browser WASM OCR scan failed.';
      return null;
    } finally {
      if (!committedPreviewUrls) {
        revokePreviewUrls(localPreviewUrls);
      }
      if (activeWorker === worker) {
        terminateWorker();
      }
      if (activeController === controller) {
        activeController = null;
      }
    }
  };

  const scanWithBrowserWasm = async (
    file: File,
    opts: BrowserWasmScanOptions = {},
  ): Promise<OcrResult | null> => {
    const result = await executeBrowserWasmFiles([file], opts);
    return result?.result ?? null;
  };

  const upload = async (
    files: File | File[],
    opts: UploadScanOptions = {},
  ): Promise<ScanResponse | null> => {
    const fileList = Array.isArray(files) ? files : [files];
    if (fileList.length === 0) {
      error.value = 'Please select at least one file to scan.';
      return null;
    }

    const effectiveDriver = opts.driver ?? options.driver;
    if (effectiveDriver === 'browser_wasm') {
      return await executeBrowserWasmFiles(fileList, {
        profile: opts.profile,
        languages: opts.languages,
        pdfPassword: opts.pdfPassword,
        syncToServer: opts.syncToServer ?? false,
        zeroServerImage: opts.zeroServerImage ?? true,
      });
    }

    abortActiveRequest();
    revokeManagedPreviewUrls();
    const seq = ++requestSeq;
    const controller = new AbortController();
    activeController = controller;

    error.value = null;
    passwordRequiredScanId.value = null;
    requiresPassword.value = false;
    chunkProgress.value = null;
    status.value = 'uploading';
    progress.value = { processed_pages: 0, total_pages: fileList.length, percent: 0 };

    try {
      const formData = buildUploadFormData(fileList, opts);
      const { status: httpStatus, data } = await ocrFetchJson<ScanResponse>(
        joinOcrUrl(prefix, '/scans'),
        {
          method: 'POST',
          body: formData,
          signal: controller.signal,
        },
      );

      if (seq !== requestSeq) {
        return null;
      }

      scan.value = data;
      progress.value = data.progress;

      if (data.requires_password) {
        pendingPasswordFiles = [...fileList];
        pendingPasswordOptions = { ...opts, pdfPassword: undefined };
        pendingPasswordWasChunked = false;
        pendingPasswordChunkOptions = undefined;
        passwordRequiredScanId.value = data.scan_id;
        requiresPassword.value = true;
        status.value = 'password_required';
        return data;
      }

      clearPendingPasswordState();
      passwordRequiredScanId.value = null;

      if (httpStatus === 202 || data.status === 'queued' || data.status === 'processing') {
        status.value = data.status === 'queued' ? 'queued' : 'processing';
        return await pollUntilComplete(data.scan_id, seq, controller.signal);
      }

      if (data.status === 'failed') {
        status.value = 'failed';
        error.value = extractScanFailureMessage(data);
        return data;
      }

      status.value = 'completed';
      return data;
    } catch (cause) {
      if (isAbortError(cause) || seq !== requestSeq) {
        if (seq === requestSeq) {
          status.value = 'cancelled';
        }
        return null;
      }

      if (cause instanceof OcrApiError && cause.code === 'pdf_password_required') {
        pendingPasswordFiles = [...fileList];
        pendingPasswordOptions = { ...opts, pdfPassword: undefined };
        pendingPasswordWasChunked = false;
        pendingPasswordChunkOptions = undefined;
        passwordRequiredScanId.value =
          typeof cause.payload?.scan_id === 'string' && cause.payload.scan_id.length > 0
            ? cause.payload.scan_id
            : null;
        requiresPassword.value = true;
        status.value = 'password_required';
        error.value = cause.message;
        return null;
      }

      status.value = 'failed';
      error.value = cause instanceof Error ? cause.message : 'OCR upload failed.';
      return null;
    } finally {
      if (activeController === controller) {
        activeController = null;
      }
    }
  };

  const buildCompleteChunkPayload = (opts: UploadScanOptions): Record<string, unknown> => {
    const payload: Record<string, unknown> = {};
    const driver = opts.driver ?? options.driver;
    const profile = opts.profile ?? options.profile;
    const targetKey = opts.targetKey ?? options.targetKey;
    const languages = opts.languages ?? options.languages;

    if (driver !== undefined && driver !== '') payload['driver'] = driver;
    if (profile !== undefined) payload['profile'] = profile;
    if (targetKey !== undefined && targetKey !== '') payload['target_key'] = targetKey;
    if (languages !== undefined) payload['languages'] = [...languages];
    if (opts.pdfTextLayerMode !== undefined) payload['pdf_text_layer_mode'] = opts.pdfTextLayerMode;
    if (opts.pdfPassword !== undefined && opts.pdfPassword.length > 0) payload['pdf_password'] = opts.pdfPassword;
    if (opts.templateId !== undefined && opts.templateId !== '') payload['template_id'] = opts.templateId;
    if (opts.deferred === true) payload['deferred'] = true;
    if (opts.async === true) payload['async'] = true;
    if (opts.fixtureKey !== undefined && opts.fixtureKey !== '') payload['fixture_key'] = opts.fixtureKey;
    if (opts.preprocessOverrides !== undefined) payload['preprocess_overrides'] = opts.preprocessOverrides;
    if (opts.zeroServerImage === true) payload['zero_server_image'] = true;

    return payload;
  };

  const uploadChunked = async (
    file: File,
    opts: UploadChunkedOptions = {},
  ): Promise<ScanResponse | null> => {
    abortActiveRequest();
    revokeManagedPreviewUrls();
    const seq = ++requestSeq;
    const controller = new AbortController();
    activeController = controller;

    error.value = null;
    passwordRequiredScanId.value = null;
    requiresPassword.value = false;
    chunkProgress.value = null;
    status.value = 'uploading';
    progress.value = { processed_pages: 0, total_pages: 1, percent: 0 };

    try {
      const { status: httpStatus, data } = await uploadFileInChunks(file, {
        prefix,
        chunkSize: opts.chunkSize,
        maxRetries: opts.maxRetries,
        resumeUploadId: opts.resumeUploadId,
        uploadedChunks: opts.uploadedChunks,
        cleanupOnAbort: opts.cleanupOnAbort,
        signal: controller.signal,
        completePayload: buildCompleteChunkPayload(opts),
        onProgress: (nextProgress) => {
          if (seq !== requestSeq) {
            return;
          }
          chunkProgress.value = nextProgress;
          progress.value = {
            processed_pages: nextProgress.uploaded_chunks,
            total_pages: nextProgress.total_chunks,
            percent: nextProgress.percent,
          };
          opts.onProgress?.(nextProgress);
        },
      });

      if (seq !== requestSeq) {
        return null;
      }

      scan.value = data;
      progress.value = data.progress;

      if (data.requires_password) {
        pendingPasswordFiles = [file];
        pendingPasswordOptions = { ...opts, pdfPassword: undefined };
        pendingPasswordWasChunked = true;
        pendingPasswordChunkOptions = {
          ...opts,
          pdfPassword: undefined,
          resumeUploadId: undefined,
          uploadedChunks: undefined,
        };
        passwordRequiredScanId.value = data.scan_id;
        requiresPassword.value = true;
        status.value = 'password_required';
        return data;
      }

      clearPendingPasswordState();
      passwordRequiredScanId.value = null;

      if (httpStatus === 202 || data.status === 'queued' || data.status === 'processing') {
        status.value = data.status === 'queued' ? 'queued' : 'processing';
        return await pollUntilComplete(data.scan_id, seq, controller.signal);
      }

      if (data.status === 'failed') {
        status.value = 'failed';
        error.value = extractScanFailureMessage(data);
        return data;
      }

      status.value = 'completed';
      return data;
    } catch (cause) {
      if (isAbortError(cause) || seq !== requestSeq) {
        if (seq === requestSeq) {
          status.value = 'cancelled';
        }
        return null;
      }

      if (cause instanceof OcrApiError && cause.code === 'pdf_password_required') {
        pendingPasswordFiles = [file];
        pendingPasswordOptions = { ...opts, pdfPassword: undefined };
        pendingPasswordWasChunked = true;
        pendingPasswordChunkOptions = {
          ...opts,
          pdfPassword: undefined,
          resumeUploadId: undefined,
          uploadedChunks: undefined,
        };
        passwordRequiredScanId.value =
          typeof cause.payload?.scan_id === 'string' && cause.payload.scan_id.length > 0
            ? cause.payload.scan_id
            : null;
        requiresPassword.value = true;
        status.value = 'password_required';
        error.value = cause.message;
        return null;
      }

      status.value = 'failed';
      error.value = cause instanceof Error ? cause.message : 'Chunked OCR upload failed.';
      return null;
    } finally {
      if (activeController === controller) {
        activeController = null;
      }
    }
  };

  const submitPassword = async (password: string): Promise<ScanResponse | null> => {
    const files = pendingPasswordFiles;
    const savedOptions = pendingPasswordOptions ?? {};
    const wasChunked = pendingPasswordWasChunked;
    const savedChunkOptions = pendingPasswordChunkOptions ?? savedOptions;

    if (files === null || files.length === 0) {
      error.value = 'No password-protected document is awaiting unlock.';
      return null;
    }

    const transientPassword = password;
    if (wasChunked && files[0] !== undefined) {
      return await uploadChunked(files[0], {
        ...savedChunkOptions,
        pdfPassword: transientPassword,
      });
    }

    return await upload(files, {
      ...savedOptions,
      pdfPassword: transientPassword,
    });
  };

  const reocrRegion = async (
    page: number,
    bbox: BoundingBox,
    overrides: Record<string, unknown> = {},
  ): Promise<ReocrRegionResponse | null> => {
    const activeScanId = scan.value?.scan_id;
    if (!activeScanId) {
      error.value = 'No active scan available for region re-OCR.';
      return null;
    }

    reocrController?.abort();
    const seq = ++reocrSeq;
    const controller = new AbortController();
    reocrController = controller;
    error.value = null;

    try {
      const { data } = await ocrFetchJson<ReocrRegionResponse>(
        joinOcrUrl(prefix, `/scans/${encodeURIComponent(activeScanId)}/reocr-region`),
        {
          method: 'POST',
          signal: controller.signal,
          body: JSON.stringify({
            page,
            bbox,
            overrides,
          }),
        },
      );
      if (seq !== reocrSeq) {
        return null;
      }
      return data;
    } catch (cause) {
      if (isAbortError(cause) || seq !== reocrSeq) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Region re-OCR failed.';
      return null;
    } finally {
      if (reocrController === controller) {
        reocrController = null;
      }
    }
  };

  const applyTemplate = async (templateId: string): Promise<ScanResponse | null> => {
    const activeScanId = scan.value?.scan_id;
    if (!activeScanId) {
      error.value = 'No active scan available to apply a template.';
      return null;
    }

    abortActiveRequest();
    const seq = ++requestSeq;
    const controller = new AbortController();
    activeController = controller;
    error.value = null;
    status.value = 'processing';

    try {
      const response = await ocrFetch(
        joinOcrUrl(
          prefix,
          `/scans/${encodeURIComponent(activeScanId)}/apply-template/${encodeURIComponent(templateId)}`,
        ),
        { method: 'POST', signal: controller.signal },
      );
      if (seq !== requestSeq) {
        return null;
      }
      const data = (await response.json()) as ScanResponse;
      if (seq !== requestSeq) {
        return null;
      }
      scan.value = data;
      progress.value = data.progress;
      if (data.status === 'failed') {
        status.value = 'failed';
        error.value = extractScanFailureMessage(data);
        return data;
      }
      status.value = 'completed';
      return data;
    } catch (cause) {
      if (isAbortError(cause) || seq !== requestSeq) {
        if (seq === requestSeq) {
          status.value = 'cancelled';
        }
        return null;
      }
      status.value = 'failed';
      error.value = cause instanceof Error ? cause.message : 'Failed to apply template.';
      return null;
    } finally {
      if (activeController === controller) {
        activeController = null;
      }
    }
  };

  if (getCurrentScope()) {
    onScopeDispose(() => {
      capabilitiesController?.abort();
      capabilitiesController = null;
      abortActiveRequest();
      revokeManagedPreviewUrls();
      clearPendingPasswordState();
      passwordRequiredScanId.value = null;
    });
  }

  return {
    capabilities: readonly(capabilities),
    scan: readonly(scan),
    status: readonly(status),
    progress: readonly(progress),
    chunkProgress: readonly(chunkProgress),
    isScanning,
    error: readonly(error),
    requiresPassword: readonly(requiresPassword),
    passwordRequiredScanId: readonly(passwordRequiredScanId),
    refreshCapabilities,
    upload,
    uploadChunked,
    submitPassword,
    cancel,
    reocrRegion,
    applyTemplate,
    scanWithBrowserWasm,
  };
}
