/**
 * CSRF-safe fetch helper honoring Laravel's XSRF-TOKEN cookie and meta csrf-token tag.
 */

import type { OcrApiErrorPayload } from '../types';

export const DEFAULT_OCR_PREFIX = '/ocr' as const;

export class OcrApiError extends Error {
  public readonly status: number;
  public readonly code: string | null;
  public readonly payload: OcrApiErrorPayload | null;
  public readonly headers: Headers;

  public constructor(
    message: string,
    status: number,
    payload: OcrApiErrorPayload | null,
    headers: Headers,
  ) {
    super(message);
    this.name = 'OcrApiError';
    this.status = status;
    this.code = typeof payload?.code === 'string' ? payload.code : null;
    this.payload = payload;
    this.headers = headers;
  }
}

export function isAbortError(error: unknown): boolean {
  if (error instanceof DOMException) {
    return error.name === 'AbortError';
  }

  return error instanceof Error && error.name === 'AbortError';
}

function readCookie(name: string): string | null {
  if (typeof document === 'undefined' || typeof document.cookie !== 'string') {
    return null;
  }

  const target = `${name}=`;
  const parts = document.cookie.split(';');

  for (const part of parts) {
    const trimmed = part.trim();
    if (trimmed.startsWith(target)) {
      const rawValue = trimmed.slice(target.length);
      try {
        return decodeURIComponent(rawValue);
      } catch {
        return rawValue;
      }
    }
  }

  return null;
}

function readMetaCsrfToken(): string | null {
  if (typeof document === 'undefined') {
    return null;
  }

  const meta = document.querySelector('meta[name="csrf-token"]');
  const content = meta?.getAttribute('content');

  return typeof content === 'string' && content.length > 0 ? content : null;
}

export function getCsrfTokens(): { xsrfToken: string | null; metaToken: string | null } {
  return {
    xsrfToken: readCookie('XSRF-TOKEN'),
    metaToken: readMetaCsrfToken(),
  };
}

export function buildCsrfHeaders(extra?: HeadersInit): Headers {
  const headers = new Headers(extra);

  if (!headers.has('X-Requested-With')) {
    headers.set('X-Requested-With', 'XMLHttpRequest');
  }

  if (!headers.has('Accept')) {
    headers.set('Accept', 'application/json');
  }

  const { xsrfToken, metaToken } = getCsrfTokens();

  if (xsrfToken !== null && !headers.has('X-XSRF-TOKEN')) {
    headers.set('X-XSRF-TOKEN', xsrfToken);
  } else if (metaToken !== null && !headers.has('X-CSRF-TOKEN')) {
    headers.set('X-CSRF-TOKEN', metaToken);
  }

  return headers;
}

export function joinOcrUrl(prefix: string, path: string): string {
  const normalizedPrefix = prefix.trim().replace(/\/+$/, '');
  const normalizedPath = path.trim().replace(/^\/+/, '');

  if (normalizedPrefix === '') {
    return `/${normalizedPath}`;
  }

  if (normalizedPath === '') {
    return normalizedPrefix;
  }

  return `${normalizedPrefix}/${normalizedPath}`;
}

export function isErrorPayload(value: unknown): value is OcrApiErrorPayload {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

export async function parseErrorPayload(response: Response): Promise<OcrApiErrorPayload | null> {
  const contentType = response.headers.get('content-type') ?? '';
  if (!contentType.includes('json')) {
    return null;
  }

  try {
    const parsed: unknown = await response.json();
    return isErrorPayload(parsed) ? parsed : null;
  } catch {
    return null;
  }
}

export const DEFAULT_OCR_TIMEOUT_MS = 30_000 as const;

export interface OcrFetchOptions extends RequestInit {
  allowedStatuses?: readonly number[];
  timeoutMs?: number | null;
}

export interface OcrJsonResponse<T> {
  status: number;
  headers: Headers;
  data: T;
}

function resolveFetchSignal(
  callerSignal: AbortSignal | null | undefined,
  timeoutMs: number | null | undefined,
): { signal: AbortSignal | undefined; cleanup: () => void } {
  const effectiveTimeout = timeoutMs === undefined ? DEFAULT_OCR_TIMEOUT_MS : timeoutMs;
  const hasTimeout =
    effectiveTimeout !== null &&
    Number.isFinite(effectiveTimeout) &&
    effectiveTimeout > 0 &&
    typeof AbortSignal !== 'undefined' &&
    typeof AbortSignal.timeout === 'function';

  if (!hasTimeout) {
    return { signal: callerSignal ?? undefined, cleanup: () => {} };
  }

  const timeoutSignal = AbortSignal.timeout(effectiveTimeout);
  if (!callerSignal) {
    return { signal: timeoutSignal, cleanup: () => {} };
  }

  if (typeof AbortSignal.any === 'function') {
    return { signal: AbortSignal.any([callerSignal, timeoutSignal]), cleanup: () => {} };
  }

  const merged = new AbortController();
  if (callerSignal.aborted) {
    merged.abort(callerSignal.reason);
    return { signal: merged.signal, cleanup: () => {} };
  }
  if (timeoutSignal.aborted) {
    merged.abort(timeoutSignal.reason);
    return { signal: merged.signal, cleanup: () => {} };
  }

  const abortFromCaller = (): void => merged.abort(callerSignal.reason);
  const abortFromTimeout = (): void => merged.abort(timeoutSignal.reason);

  callerSignal.addEventListener('abort', abortFromCaller, { once: true });
  timeoutSignal.addEventListener('abort', abortFromTimeout, { once: true });

  return {
    signal: merged.signal,
    cleanup: () => {
      callerSignal.removeEventListener('abort', abortFromCaller);
      timeoutSignal.removeEventListener('abort', abortFromTimeout);
    },
  };
}

export async function ocrFetch(url: string, options: OcrFetchOptions = {}): Promise<Response> {
  const { allowedStatuses, timeoutMs, signal: callerSignal, headers, credentials, ...rest } = options;
  const mergedHeaders = buildCsrfHeaders(headers);
  const { signal, cleanup } = resolveFetchSignal(callerSignal, timeoutMs);

  let response: Response;
  try {
    response = await fetch(url, {
      ...rest,
      signal,
      headers: mergedHeaders,
      credentials: credentials ?? 'same-origin',
    });
  } finally {
    cleanup();
  }

  const isAllowed =
    response.ok || (allowedStatuses !== undefined && allowedStatuses.includes(response.status));

  if (!isAllowed) {
    const payload = await parseErrorPayload(response);
    const message =
      typeof payload?.message === 'string' && payload.message.length > 0
        ? payload.message
        : `Request failed with HTTP ${response.status}`;

    throw new OcrApiError(message, response.status, payload, response.headers);
  }

  return response;
}

export async function ocrFetchJson<T>(
  url: string,
  options: OcrFetchOptions = {},
): Promise<OcrJsonResponse<T>> {
  const headers = new Headers(options.headers);
  const hasBody = options.body !== undefined && options.body !== null;
  const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData;

  if (hasBody && !isFormData && !headers.has('Content-Type')) {
    headers.set('Content-Type', 'application/json');
  }

  const response = await ocrFetch(url, {
    ...options,
    headers,
  });

  const data = (await response.json()) as T;

  return {
    status: response.status,
    headers: response.headers,
    data,
  };
}
