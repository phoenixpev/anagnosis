/**
 * Native `fetch()` + `ReadableStream` SSE POST client.
 * Supports Laravel CSRF headers, JSON POST payloads, multi-line data frames,
 * CRLF/LF chunk boundaries, and clean `AbortController` cancellation.
 */

import type {
  AiDeltaEventData,
  AiDoneEventData,
  AiErrorEventData,
  AiGroundingEventData,
  AiMetaEventData,
  AiSseEvent,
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
    case 'meta':
      return { event: 'meta', data: parsed as unknown as AiMetaEventData };
    case 'delta':
      return typeof parsed['text'] === 'string'
        ? { event: 'delta', data: parsed as unknown as AiDeltaEventData }
        : null;
    case 'grounding':
      return isRecord(parsed['fields'])
        ? { event: 'grounding', data: parsed as unknown as AiGroundingEventData }
        : null;
    case 'done':
      return { event: 'done', data: parsed as unknown as AiDoneEventData };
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
      const { value, done } = await reader.read();

      if (done) {
        buffer += decoder.decode();
        break;
      }

      buffer += decoder.decode(value, { stream: true });
      const { events, remainder } = parseSseChunk(buffer);
      buffer = remainder;

      for (const message of events) {
        dispatchMessage(message);
      }
    }

    // Flush any trailing SSE block without a final double newline.
    const trailing = buffer.trim();
    if (trailing.length > 0) {
      const parsed = parseSingleBlock(trailing);
      if (parsed !== null) {
        dispatchMessage(parsed);
      }
    }
  } finally {
    try {
      await reader.cancel();
    } catch {
      // Ignore cancel errors after stream completion or abort.
    }
    reader.releaseLock();
  }
}
