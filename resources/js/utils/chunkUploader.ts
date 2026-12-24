/**
 * Resumable chunked file uploader targeting:
 * - POST   {prefix}/scans/chunks
 * - POST   {prefix}/scans/chunks/{uploadId}
 * - POST   {prefix}/scans/chunks/{uploadId}/complete
 * - DELETE {prefix}/scans/chunks/{uploadId}
 *
 * Supports `AbortController` cancellation, transient retry backoff, resume skipping,
 * and deterministic byte-level progress callbacks.
 */

import type {
  ChunkUploadInitRequest,
  ChunkUploadInitResponse,
  ChunkUploadPartResponse,
  ChunkUploadProgress,
  ScanResponse,
} from '../types';
import {
  DEFAULT_OCR_PREFIX,
  isAbortError,
  joinOcrUrl,
  OcrApiError,
  ocrFetch,
  ocrFetchJson,
} from './http';

export const DEFAULT_CHUNK_SIZE_BYTES = 2 * 1024 * 1024;
export const DEFAULT_CHUNK_MAX_RETRIES = 3 as const;
export const DEFAULT_CHUNK_RETRY_BASE_MS = 350 as const;

export interface ChunkRequestOptions {
  signal?: AbortSignal;
  timeoutMs?: number | null;
}

export interface ChunkUploadOptions {
  prefix?: string;
  chunkSize?: number;
  maxRetries?: number;
  retryBaseDelayMs?: number;
  signal?: AbortSignal;
  timeoutMs?: number | null;
  resumeUploadId?: string;
  uploadedChunks?: readonly number[];
  cleanupOnAbort?: boolean;
  completePayload?: Record<string, unknown>;
  onProgress?: (progress: ChunkUploadProgress) => void;
}

export interface ChunkUploadCompleteResult {
  status: number;
  data: ScanResponse;
  uploadId: string;
}

function isTransientChunkError(error: unknown): boolean {
  if (isAbortError(error)) {
    return false;
  }
  if (error instanceof OcrApiError) {
    return error.status === 408 || error.status === 429 || error.status >= 500;
  }
  return true;
}

function waitWithAbort(ms: number, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) {
      reject(new DOMException('Chunk upload aborted.', 'AbortError'));
      return;
    }

    const timer = setTimeout(() => {
      signal?.removeEventListener('abort', onAbort);
      resolve();
    }, ms);

    const onAbort = (): void => {
      clearTimeout(timer);
      reject(new DOMException('Chunk upload aborted.', 'AbortError'));
    };

    signal?.addEventListener('abort', onAbort, { once: true });
  });
}

function computeRetryDelay(attempt: number, baseDelayMs: number): number {
  const exp = Math.min(8_000, baseDelayMs * Math.pow(2, attempt));
  const jitter = 0.85 + Math.random() * 0.3;
  return Math.max(1, Math.round(exp * jitter));
}

export async function initChunkUpload(
  prefix: string,
  file: File,
  options: ChunkRequestOptions & { chunkSize?: number } = {},
): Promise<ChunkUploadInitResponse> {
  const requestedChunkSize = Math.max(1, Math.floor(options.chunkSize ?? DEFAULT_CHUNK_SIZE_BYTES));
  const totalChunks = Math.max(1, Math.ceil(file.size / requestedChunkSize));

  const payload: ChunkUploadInitRequest = {
    filename: file.name,
    total_size: file.size,
    total_chunks: totalChunks,
    mime_type: file.type || null,
    chunk_size: requestedChunkSize,
  };

  const { data } = await ocrFetchJson<ChunkUploadInitResponse>(
    joinOcrUrl(prefix, '/scans/chunks'),
    {
      method: 'POST',
      signal: options.signal,
      timeoutMs: options.timeoutMs,
      body: JSON.stringify(payload),
    },
  );

  return data;
}

export async function uploadChunkPart(
  prefix: string,
  uploadId: string,
  chunkIndex: number,
  chunkBlob: Blob,
  totalChunks: number,
  filename: string,
  options: ChunkRequestOptions = {},
): Promise<ChunkUploadPartResponse> {
  const formData = new FormData();
  formData.append('chunk', chunkBlob, filename);
  formData.append('chunk_index', String(chunkIndex));
  formData.append('total_chunks', String(totalChunks));
  formData.append('filename', filename);

  const { data } = await ocrFetchJson<ChunkUploadPartResponse>(
    joinOcrUrl(prefix, `/scans/chunks/${encodeURIComponent(uploadId)}`),
    {
      method: 'POST',
      signal: options.signal,
      timeoutMs: options.timeoutMs,
      body: formData,
    },
  );

  return data;
}

export async function completeChunkUpload(
  prefix: string,
  uploadId: string,
  payload: Record<string, unknown> = {},
  options: ChunkRequestOptions = {},
): Promise<ChunkUploadCompleteResult> {
  const { status, data } = await ocrFetchJson<ScanResponse>(
    joinOcrUrl(prefix, `/scans/chunks/${encodeURIComponent(uploadId)}/complete`),
    {
      method: 'POST',
      signal: options.signal,
      timeoutMs: options.timeoutMs,
      body: JSON.stringify(payload),
    },
  );

  return {
    status,
    data,
    uploadId,
  };
}

export async function abortChunkUpload(
  prefix: string,
  uploadId: string,
  options: ChunkRequestOptions = {},
): Promise<void> {
  await ocrFetch(
    joinOcrUrl(prefix, `/scans/chunks/${encodeURIComponent(uploadId)}`),
    {
      method: 'DELETE',
      signal: options.signal,
      timeoutMs: options.timeoutMs ?? 10_000,
    },
  );
}

export async function uploadFileInChunks(
  file: File,
  options: ChunkUploadOptions = {},
): Promise<ChunkUploadCompleteResult> {
  const prefix = options.prefix ?? DEFAULT_OCR_PREFIX;
  const requestedChunkSize = Math.max(1, Math.floor(options.chunkSize ?? DEFAULT_CHUNK_SIZE_BYTES));
  const maxRetries = Math.max(0, options.maxRetries ?? DEFAULT_CHUNK_MAX_RETRIES);
  const retryBaseDelayMs = Math.max(1, options.retryBaseDelayMs ?? DEFAULT_CHUNK_RETRY_BASE_MS);
  const cleanupOnAbort = options.cleanupOnAbort ?? true;

  if (options.signal?.aborted) {
    throw new DOMException('Chunk upload aborted.', 'AbortError');
  }

  let uploadId: string;
  let effectiveChunkSize = requestedChunkSize;
  let totalChunks = Math.max(1, Math.ceil(file.size / effectiveChunkSize));
  const completedChunks = new Set<number>(options.uploadedChunks ?? []);

  if (options.resumeUploadId !== undefined && options.resumeUploadId.length > 0) {
    uploadId = options.resumeUploadId;
  } else {
    const initialized = await initChunkUpload(prefix, file, {
      chunkSize: requestedChunkSize,
      signal: options.signal,
      timeoutMs: options.timeoutMs,
    });
    uploadId = initialized.upload_id;
    if (Number.isFinite(initialized.chunk_size) && initialized.chunk_size > 0) {
      effectiveChunkSize = initialized.chunk_size;
    }
    if (Number.isFinite(initialized.total_chunks) && initialized.total_chunks > 0) {
      totalChunks = initialized.total_chunks;
    } else {
      totalChunks = Math.max(1, Math.ceil(file.size / effectiveChunkSize));
    }
    for (const idx of initialized.uploaded_chunks ?? []) {
      if (Number.isInteger(idx) && idx >= 0 && idx < totalChunks) {
        completedChunks.add(idx);
      }
    }
  }

  const computeUploadedBytes = (): number => {
    let total = 0;
    for (const idx of completedChunks) {
      const start = idx * effectiveChunkSize;
      const end = Math.min(file.size, start + effectiveChunkSize);
      if (end > start) {
        total += end - start;
      }
    }
    return Math.min(file.size, total);
  };

  const emitProgress = (): void => {
    const uploadedBytes = computeUploadedBytes();
    const percent =
      file.size > 0
        ? Math.min(100, Math.round((uploadedBytes / file.size) * 100))
        : completedChunks.size >= totalChunks
          ? 100
          : 0;

    options.onProgress?.({
      upload_id: uploadId,
      uploaded_chunks: completedChunks.size,
      total_chunks: totalChunks,
      uploaded_bytes: uploadedBytes,
      total_bytes: file.size,
      percent,
    });
  };

  emitProgress();

  const tryAbortCleanup = async (): Promise<void> => {
    if (!cleanupOnAbort) {
      return;
    }
    try {
      await abortChunkUpload(prefix, uploadId, { timeoutMs: 5_000 });
    } catch {
      // Best-effort cleanup on abort; never mask the cancellation error.
    }
  };

  try {
    for (let chunkIndex = 0; chunkIndex < totalChunks; chunkIndex += 1) {
      if (completedChunks.has(chunkIndex)) {
        continue;
      }

      if (options.signal?.aborted) {
        throw new DOMException('Chunk upload aborted.', 'AbortError');
      }

      const start = chunkIndex * effectiveChunkSize;
      const end = Math.min(file.size, start + effectiveChunkSize);
      const blob = file.slice(start, end, file.type || 'application/octet-stream');

      let uploaded = false;
      for (let attempt = 0; attempt <= maxRetries; attempt += 1) {
        try {
          const partResult = await uploadChunkPart(
            prefix,
            uploadId,
            chunkIndex,
            blob,
            totalChunks,
            file.name,
            {
              signal: options.signal,
              timeoutMs: options.timeoutMs,
            },
          );
          completedChunks.add(chunkIndex);
          for (const idx of partResult.uploaded_chunks ?? []) {
            if (Number.isInteger(idx) && idx >= 0 && idx < totalChunks) {
              completedChunks.add(idx);
            }
          }
          emitProgress();
          uploaded = true;
          break;
        } catch (cause) {
          if (isAbortError(cause) || options.signal?.aborted) {
            throw cause;
          }
          if (!isTransientChunkError(cause) || attempt >= maxRetries) {
            throw cause;
          }
          await waitWithAbort(computeRetryDelay(attempt, retryBaseDelayMs), options.signal);
        }
      }

      if (!uploaded) {
        throw new Error(`Chunk ${chunkIndex + 1} of ${totalChunks} failed to upload.`);
      }
    }

    return await completeChunkUpload(
      prefix,
      uploadId,
      options.completePayload ?? {},
      {
        signal: options.signal,
        timeoutMs: options.timeoutMs,
      },
    );
  } catch (cause) {
    if (isAbortError(cause) || options.signal?.aborted) {
      await tryAbortCleanup();
    }
    throw cause;
  }
}
