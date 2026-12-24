/**
 * Native `fetch()` + `ReadableStream` SSE POST client.
 * Supports Laravel CSRF headers, JSON POST payloads, multi-line data frames,
 * CRLF/LF chunk boundaries, and clean `AbortController` cancellation.
 */

import type {
  AiDeltaEventData,
  AiDoneEventData,
  AiErrorEventData,
  AiGroundingEntry,
  AiGroundingEventData,
  AiMetaEventData,
  AiSseEvent,
  DataLocality,
} from '../types';
import { buildCsrfHeaders, OcrApiError, parseErrorPayload } from './http';

export interface RawSseMessage {
  event: string;
  data: string;
  id?: string;
  retry?: number;
}

export interface ParsedSseChunk {
  events: RawSseMessage[];
  remainder: string;
}

function parseSingleBlock(block: string): RawSseMessage | null {
  const lines = block.split(/\r\n|\n|\r/);
  let eventName = 'message';
  const dataLines: string[] = [];
  let id: string | undefined;
  let retry: number | undefined;
  let hasField = false;

  for (const line of lines) {
    if (line === '' || line.startsWith(':')) {
      continue;
    }

    const colonIndex = line.indexOf(':');
    const field = colonIndex === -1 ? line : line.slice(0, colonIndex);
    let value = colonIndex === -1 ? '' : line.slice(colonIndex + 1);

    if (value.startsWith(' ')) {
      value = value.slice(1);
    }

    hasField = true;

    switch (field) {
      case 'event':
        eventName = value;
        break;
      case 'data':
        dataLines.push(value);
        break;
      case 'id':
        if (!value.includes('\0')) {
          id = value;
        }
        break;
      case 'retry': {
        const parsedRetry = Number.parseInt(value, 10);
        if (Number.isFinite(parsedRetry) && parsedRetry >= 0) {
          retry = parsedRetry;
        }
        break;
      }
      default:
        break;
    }
  }

  if (!hasField) {
    return null;
  }

  const message: RawSseMessage = {
    event: eventName,
    data: dataLines.join('\n'),
  };

  if (id !== undefined) {
    message.id = id;
  }

  if (retry !== undefined) {
    message.retry = retry;
  }

  return message;
}

export function parseSseChunk(buffer: string): ParsedSseChunk {
  const events: RawSseMessage[] = [];
  const normalized = buffer.replace(/\r\n/g, '\n');
  let cursor = 0;

  while (cursor < normalized.length) {
    const boundary = normalized.indexOf('\n\n', cursor);
    if (boundary === -1) {
      break;
    }

    const block = normalized.slice(cursor, boundary);
    cursor = boundary + 2;

    if (block.trim().length === 0) {
      continue;
    }

    const parsed = parseSingleBlock(block);
    if (parsed !== null) {
      events.push(parsed);
    }
  }

  return {
    events,
    remainder: normalized.slice(cursor),
  };
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

const VALID_LOCALITIES = new Set<DataLocality>(['browser', 'local_server', 'self_hosted', 'external']);

function isValidLocality(value: unknown): value is DataLocality {
  return typeof value === 'string' && VALID_LOCALITIES.has(value as DataLocality);
}

function isStringArray(value: unknown): value is string[] {
  return Array.isArray(value) && value.every((item) => typeof item === 'string');
}

function parseMetaEventData(parsed: Record<string, unknown>): AiMetaEventData | null {
  const provider = parsed['provider'];
  const locality = parsed['locality'];
  const model = parsed['model'];
  const pseudonymizedCount = parsed['pseudonymized_count'];
  const strippedSensitiveFields = parsed['stripped_sensitive_fields'];
  const estimatedInputTokens = parsed['estimated_input_tokens'];

  if (typeof provider !== 'string' || !isValidLocality(locality)) {
    return null;
  }

  if (model !== null && model !== undefined && typeof model !== 'string') {
    return null;
  }

  if (
    typeof pseudonymizedCount !== 'number' ||
    !Number.isFinite(pseudonymizedCount) ||
    !isStringArray(strippedSensitiveFields) ||
    typeof estimatedInputTokens !== 'number' ||
    !Number.isFinite(estimatedInputTokens)
  ) {
    return null;
  }

  return {
    provider,
    locality,
    model: model ?? null,
    pseudonymized_count: pseudonymizedCount,
    stripped_sensitive_fields: strippedSensitiveFields,
    estimated_input_tokens: estimatedInputTokens,
  };
}

function parseGroundingEventData(parsed: Record<string, unknown>): AiGroundingEventData | null {
  const rawFields = parsed['fields'];
  if (!isRecord(rawFields)) {
    return null;
  }

  const fields: Record<string, AiGroundingEntry> = {};
  for (const [key, entry] of Object.entries(rawFields)) {
    if (!isRecord(entry) || typeof entry['grounded'] !== 'boolean') {
      return null;
    }

    const mapped: AiGroundingEntry = { grounded: entry['grounded'] };
    const matchedConfidence = entry['matched_word_confidence'];
    if (matchedConfidence === null || typeof matchedConfidence === 'number') {
      mapped.matched_word_confidence = matchedConfidence;
    }
    const badge = entry['badge'];
    if (badge === null || typeof badge === 'string') {
      mapped.badge = badge;
    }
    fields[key] = mapped;
  }

  return { fields };
}

function parseDoneEventData(parsed: Record<string, unknown>): AiDoneEventData | null {
  const content = parsed['content'];
  const structuredData = parsed['structured_data'];
  const inputTokens = parsed['input_tokens'];
  const outputTokens = parsed['output_tokens'];
  const auditLogId = parsed['audit_log_id'];

  if (typeof content !== 'string') {
    return null;
  }

  const normalizedStructuredData =
    Array.isArray(structuredData) && structuredData.length === 0 ? null : structuredData;

  if (
    normalizedStructuredData !== null &&
    normalizedStructuredData !== undefined &&
    !isRecord(normalizedStructuredData)
  ) {
    return null;
  }

  if (
    inputTokens !== null &&
    inputTokens !== undefined &&
    (typeof inputTokens !== 'number' || !Number.isFinite(inputTokens))
  ) {
    return null;
  }

  if (
    outputTokens !== null &&
    outputTokens !== undefined &&
    (typeof outputTokens !== 'number' || !Number.isFinite(outputTokens))
  ) {
    return null;
  }

  if (auditLogId !== null && auditLogId !== undefined && typeof auditLogId !== 'string') {
    return null;
  }

  return {
    content,
    structured_data: normalizedStructuredData ?? null,
    input_tokens: inputTokens ?? null,
    output_tokens: outputTokens ?? null,
    audit_log_id: auditLogId ?? null,
  };
}

export function parseAiSseEvent(eventName: string, rawData: string): AiSseEvent | null {
  if (rawData.trim() === '') {
    return null;
  }

  let parsed: unknown;
  try {
    parsed = JSON.parse(rawData);
  } catch {
    if (eventName === 'error') {
      return {
        event: 'error',
        data: { code: 'provider_error', message: rawData },
      };
    }
    return null;
  }

  if (!isRecord(parsed)) {
    return null;
  }

  switch (eventName) {
    case 'meta': {
      const meta = parseMetaEventData(parsed);
      return meta !== null ? { event: 'meta', data: meta } : null;
    }
    case 'delta':
      return typeof parsed['text'] === 'string'
        ? { event: 'delta', data: { text: parsed['text'] } satisfies AiDeltaEventData }
        : null;
    case 'grounding': {
      const grounding = parseGroundingEventData(parsed);
      return grounding !== null ? { event: 'grounding', data: grounding } : null;
    }
    case 'done': {
      const done = parseDoneEventData(parsed);
      return done !== null ? { event: 'done', data: done } : null;
    }
    case 'error':
      return {
        event: 'error',
        data: {
          code: typeof parsed['code'] === 'string' ? parsed['code'] : 'provider_error',
          message:
            typeof parsed['message'] === 'string'
              ? parsed['message']
              : 'AI stream returned an error.',
        } satisfies AiErrorEventData,
      };
    default:
      return null;
  }
}

export interface SsePostOptions<TEvent> {
  signal?: AbortSignal;
  headers?: HeadersInit;
  parseEvent?: (message: RawSseMessage) => TEvent | null;
  onEvent: (event: TEvent) => void;
  onRawEvent?: (message: RawSseMessage) => void;
}

function createAbortError(signal?: AbortSignal): DOMException {
  if (signal?.reason instanceof DOMException && signal.reason.name === 'AbortError') {
    return signal.reason;
  }

  return new DOMException('Stream aborted.', 'AbortError');
}

export async function streamSsePost<TEvent = RawSseMessage>(
  url: string,
  body: unknown,
  options: SsePostOptions<TEvent>,
): Promise<void> {
  const headers = buildCsrfHeaders(options.headers);
  headers.set('Content-Type', 'application/json');
  headers.set('Accept', 'text/event-stream');

  const response = await fetch(url, {
    method: 'POST',
    headers,
    credentials: 'same-origin',
    body: JSON.stringify(body),
    signal: options.signal,
  });

  if (!response.ok) {
    const payload = await parseErrorPayload(response);
    const message =
      typeof payload?.message === 'string' && payload.message.length > 0
        ? payload.message
        : `SSE request failed with HTTP ${response.status}`;

    throw new OcrApiError(message, response.status, payload, response.headers);
  }

  const contentType = response.headers.get('content-type') ?? '';

  // Support servers that reply with a single JSON payload when streaming is not used.
  if (contentType.includes('application/json')) {
    const jsonText = await response.text();
    const fallbackMessage: RawSseMessage = { event: 'done', data: jsonText };
    options.onRawEvent?.(fallbackMessage);
    const parsed = options.parseEvent
      ? options.parseEvent(fallbackMessage)
      : (fallbackMessage as unknown as TEvent);
    if (parsed !== null) {
      options.onEvent(parsed);
    }
    return;
  }

  if (response.body === null) {
    throw new OcrApiError('Streaming response body is unavailable.', response.status, null, response.headers);
  }

  const reader = response.body.getReader();
  const decoder = new TextDecoder('utf-8');
  let buffer = '';
  let abortedBySignal = false;
  let cancelPromise: Promise<void> | null = null;

  const cancelReader = (): Promise<void> => {
    if (cancelPromise === null) {
      try {
        cancelPromise = Promise.resolve(reader.cancel()).catch(() => {
          // Ignore cancel errors after stream completion or abort.
        });
      } catch {
        cancelPromise = Promise.resolve();
      }
    }
    return cancelPromise;
  };

  const onAbort = (): void => {
    abortedBySignal = true;
    void cancelReader();
  };

  const throwIfAborted = (): void => {
    if (abortedBySignal || options.signal?.aborted) {
      throw createAbortError(options.signal);
    }
  };

  if (options.signal !== undefined) {
    if (options.signal.aborted) {
      await cancelReader();
      reader.releaseLock();
      throw createAbortError(options.signal);
    }
    options.signal.addEventListener('abort', onAbort, { once: true });
  }

  const dispatchMessage = (message: RawSseMessage): void => {
    options.onRawEvent?.(message);
    const parsed = options.parseEvent
      ? options.parseEvent(message)
      : (message as unknown as TEvent);
    if (parsed !== null) {
      options.onEvent(parsed);
    }
  };

  try {
    for (;;) {
      throwIfAborted();
      const { value, done } = await reader.read();
      throwIfAborted();

      if (done) {
        buffer += decoder.decode();
        break;
      }

      buffer += decoder.decode(value, { stream: true });
      const { events, remainder } = parseSseChunk(buffer);
      buffer = remainder;

      for (const message of events) {
        dispatchMessage(message);
        throwIfAborted();
      }
    }

    // Flush any trailing SSE block without a final double newline.
    const trailing = buffer.trim();
    if (trailing.length > 0) {
      const parsed = parseSingleBlock(trailing);
      if (parsed !== null) {
        dispatchMessage(parsed);
        throwIfAborted();
      }
    }
  } finally {
    options.signal?.removeEventListener('abort', onAbort);
    await cancelReader();
    reader.releaseLock();
  }
}
