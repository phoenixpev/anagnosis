import { afterEach, describe, expect, it, vi } from 'vitest';
import type { OcrWord, QuadPoints, TemplateMatchShift } from '../../types';
import {
  applyPerspectiveTransform,
  bboxArea,
  bboxContainsPoint,
  bboxIntersection,
  bboxIntersectionArea,
  bboxUnion,
  clamp,
  clampBbox,
  computePerspectiveHomography,
  defaultQuadForRect,
  expandBbox,
  invertMatrix3x3,
  normalizedToPx,
  pxToNormalized,
  shiftBbox,
  snapRectToWords,
} from '../geometry';
import { OcrApiError, isAbortError } from '../http';
import {
  DEFAULT_OCR_TRANSLATIONS,
  formatTranslation,
  resolveTranslations,
} from '../i18n';
import {
  isValidIban,
  isValidLuhn,
  maskPii,
  scanPii,
  scanWordsForPii,
} from '../piiScanner';
import {
  parseAiSseEvent,
  parseSseChunk,
  streamSsePost,
} from '../sseClient';
import type { RawSseMessage } from '../sseClient';

function makeWord(
  text: string,
  x: number,
  y: number,
  w: number,
  h: number,
  confidence = 0.96,
): OcrWord {
  return {
    text,
    confidence,
    bbox: { x, y, w, h },
  };
}

function createChunkedStream(chunks: readonly string[]): ReadableStream<Uint8Array> {
  const encoder = new TextEncoder();
  return new ReadableStream<Uint8Array>({
    start(controller) {
      for (const chunk of chunks) {
        controller.enqueue(encoder.encode(chunk));
      }
      controller.close();
    },
  });
}

function expectDefined<T>(value: T | null | undefined, label = 'value'): T {
  expect(value, `${label} should be defined`).toBeDefined();
  if (value === null || value === undefined) {
    throw new Error(`Expected ${label} to be defined`);
  }
  return value;
}

afterEach(() => {
  vi.unstubAllGlobals();
  if (typeof document !== 'undefined') {
    document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/';
    document.querySelectorAll('meta[name="csrf-token"]').forEach((node) => node.remove());
  }
});

describe('piiScanner', () => {
  describe('isValidIban', () => {
    it('accepts valid mod-97 synthetic IBANs with spaces or lowercase letters', () => {
      expect(isValidIban('GB82 WEST 1234 5698 7654 32')).toBe(true);
      expect(isValidIban('gb82west12345698765432')).toBe(true);
      expect(isValidIban('DE89 3704 0044 0532 0130 00')).toBe(true);
      expect(isValidIban('DE89-3704-0044-0532-0130-00')).toBe(true);
    });

    it('rejects IBANs with invalid check digits, wrong length, or unknown country', () => {
      expect(isValidIban('GB83 WEST 1234 5698 7654 32')).toBe(false);
      expect(isValidIban('DE90 3704 0044 0532 0130 00')).toBe(false);
      expect(isValidIban('GB82 WEST 1234 5698 7654')).toBe(false);
      expect(isValidIban('ZZ82 1234 5678 9012 3456')).toBe(false);
      expect(isValidIban('')).toBe(false);
      expect(isValidIban('NOT-AN-IBAN')).toBe(false);
    });
  });

  describe('isValidLuhn', () => {
    it('accepts valid Luhn test card numbers across 15 and 16 digits', () => {
      expect(isValidLuhn('4242 4242 4242 4242')).toBe(true);
      expect(isValidLuhn('4111-1111-1111-1111')).toBe(true);
      expect(isValidLuhn('3782 822463 10005')).toBe(true);
    });

    it('rejects invalid check digits, repeated digits, and out-of-range lengths', () => {
      expect(isValidLuhn('4242 4242 4242 4243')).toBe(false);
      expect(isValidLuhn('3782 822463 10006')).toBe(false);
      expect(isValidLuhn('0000000000000000')).toBe(false);
      expect(isValidLuhn('424242424242')).toBe(false);
      expect(isValidLuhn('42424242424242424242')).toBe(false);
      expect(isValidLuhn('4242-abcd-4242-4242')).toBe(false);
    });
  });

  describe('maskPii', () => {
    it('masks each supported PII category without exposing full values', () => {
      expect(maskPii('email', 'alice@example.test')).toBe('a***@example.test');
      expect(maskPii('iban', 'GB82 WEST 1234 5698 7654 32')).toBe('GB82****5432');
      expect(maskPii('payment_card', '4242 4242 4242 4242')).toBe('**** **** **** 4242');
      expect(maskPii('national_id', '123-45-6789')).toBe('***-**-6789');
      expect(maskPii('national_id', 'AB 12 34 56 C')).toBe('AB****C');
      expect(maskPii('phone', '+44 20 7946 0958')).toBe('+44***958');
      expect(maskPii('phone', '(555) 234-5678')).toBe('***-***-678');
      expect(maskPii('custom_type', 'secret-value')).toBe('***');
    });
  });

  describe('scanPii', () => {
    it('returns an empty array for empty input', () => {
      expect(scanPii('')).toEqual([]);
    });

    it('detects IBAN, payment card, email, SSN, UK NINO, and phone in offset order with masked previews', () => {
      const text = [
        'IBAN: DE89 3704 0044 0532 0130 00',
        'Card: 4242 4242 4242 4242',
        'Email: jordan.doe@example.test',
        'SSN: 123-45-6789',
        'NINO: AB 12 34 56 C',
        'Tel: +44 20 7946 0958',
      ].join(' | ');

      const findings = scanPii(text, 2);

      expect(findings.map((f) => f.type)).toEqual([
        'iban',
        'payment_card',
        'email',
        'national_id',
        'national_id',
        'phone',
      ]);

      for (let i = 1; i < findings.length; i += 1) {
        const prev = expectDefined(findings[i - 1], 'previous finding');
        const curr = expectDefined(findings[i], 'current finding');
        expect(curr.start_offset).toBeGreaterThanOrEqual(prev.end_offset);
      }

      for (const finding of findings) {
        expect(finding.page).toBe(2);
        expect(finding.bbox).toBeNull();
      }

      expect(findings[0]?.match_preview).toBe('DE89****3000');
      expect(findings[1]?.match_preview).toBe('**** **** **** 4242');
      expect(findings[2]?.match_preview).toBe('j***@example.test');
      expect(findings[3]?.match_preview).toBe('***-**-6789');
      expect(findings[4]?.match_preview).toBe('AB****C');
      expect(findings[5]?.match_preview).toBe('+44***958');

      // Raw personal data must never leak into match_preview.
      const previews = findings.map((f) => f.match_preview).join(' ');
      expect(previews).not.toContain('3704');
      expect(previews).not.toContain('4242 4242');
      expect(previews).not.toContain('jordan.doe');
      expect(previews).not.toContain('123-45-6789');
      expect(previews).not.toContain('7946');
    });

    it('distinguishes phone numbers from dates and rejects invalid SSN prefixes', () => {
      const nonPiiText = [
        'Issued: 2026-12-24',
        'Due: 24-12-2026',
        'Dot date: 2026.12.24',
        'EU dot: 12.24.2026',
        'Spaced: 2026 12 24',
        'Slash: 01/12/2026',
        'Short: 123-456',
        'Invalid SSN A: 000-12-3456',
        'Invalid SSN B: 666-12-3456',
        'Invalid SSN C: 912-45-6789',
        'Invalid SSN D: 123-00-6789',
        'Invalid SSN E: 123-45-0000',
      ].join('\n');

      expect(scanPii(nonPiiText)).toEqual([]);

      // Invalid IBAN and invalid card must never be reported under their respective PII types.
      expect(
        scanPii('Invalid IBAN: GB83 WEST 1234 5698 7654 32').filter((f) => f.type === 'iban'),
      ).toEqual([]);
      expect(
        scanPii('Invalid card: 4242 4242 4242 4243').filter((f) => f.type === 'payment_card'),
      ).toEqual([]);

      const phoneMatches = scanPii('Call (555) 234-5678 or 555-867-5309.');
      expect(phoneMatches).toHaveLength(2);
      expect(phoneMatches.every((finding) => finding.type === 'phone')).toBe(true);
    });

    it('deduplicates overlapping payment card spans so cards are not double-reported as phones', () => {
      const findings = scanPii('4111-1111-1111-1111');
      expect(findings).toHaveLength(1);
      expect(findings[0]?.type).toBe('payment_card');
    });

    it('suppresses false-positive phone matches on invalid IBANs while still detecting trailing phones and cards under non-IBAN prefixes', () => {
      expect(scanPii('GB83 WEST 1234 5698 7654 32')).toEqual([]);

      const trailingPhone = scanPii('GB83 WEST 1234 5698 7654 32 Tel: +44 20 7946 0958');
      expect(trailingPhone).toHaveLength(1);
      expect(trailingPhone[0]?.type).toBe('phone');
      expect(trailingPhone[0]?.match_preview).toBe('+44***958');

      const cardUnderNonIbanPrefix = scanPii('XX12 4242 4242 4242 4242');
      expect(cardUnderNonIbanPrefix).toHaveLength(1);
      expect(cardUnderNonIbanPrefix[0]?.type).toBe('payment_card');
      expect(cardUnderNonIbanPrefix[0]?.match_preview).toBe('**** **** **** 4242');
    });
  });

  describe('scanWordsForPii', () => {
    it('returns an empty array when given no words', () => {
      expect(scanWordsForPii([])).toEqual([]);
    });

    it('computes union bounding boxes across multi-word PII findings and single-word matches', () => {
      const words: OcrWord[] = [
        makeWord('Account', 0.05, 0.1, 0.1, 0.03),
        makeWord('GB82', 0.2, 0.1, 0.06, 0.03),
        makeWord('WEST', 0.27, 0.1, 0.07, 0.03),
        makeWord('1234', 0.35, 0.1, 0.06, 0.03),
        makeWord('5698', 0.42, 0.1, 0.06, 0.03),
        makeWord('7654', 0.49, 0.1, 0.06, 0.03),
        makeWord('32', 0.56, 0.1, 0.04, 0.03),
        makeWord('contact@example.test', 0.2, 0.2, 0.25, 0.04),
      ];

      const findings = scanWordsForPii(words, 3);
      expect(findings).toHaveLength(2);

      const ibanFinding = expectDefined(findings[0], 'ibanFinding');
      expect(ibanFinding.type).toBe('iban');
      expect(ibanFinding.page).toBe(3);
      const ibanBbox = expectDefined(ibanFinding.bbox, 'ibanBbox');
      expect(ibanBbox.x).toBeCloseTo(0.2, 5);
      expect(ibanBbox.y).toBeCloseTo(0.1, 5);
      expect(ibanBbox.w).toBeCloseTo(0.4, 5);
      expect(ibanBbox.h).toBeCloseTo(0.03, 5);

      const emailFinding = expectDefined(findings[1], 'emailFinding');
      expect(emailFinding.type).toBe('email');
      const emailBbox = expectDefined(emailFinding.bbox, 'emailBbox');
      expect(emailBbox.x).toBeCloseTo(0.2, 5);
      expect(emailBbox.y).toBeCloseTo(0.2, 5);
      expect(emailBbox.w).toBeCloseTo(0.25, 5);
      expect(emailBbox.h).toBeCloseTo(0.04, 5);
    });
  });
});

describe('sseClient', () => {
  describe('parseSseChunk', () => {
    it('parses LF and CRLF blocks, multi-line data, comments, id, retry, and keeps trailing remainder', () => {
      const raw = [
        ': heartbeat comment',
        '',
        'event: meta',
        'id: evt-1',
        'retry: 2500',
        'data: {"provider":"fake"}',
        '',
        'data: line one',
        'data:line two',
        '',
        'event: delta',
        'id: bad\0id',
        'data: {"text":"partial',
      ].join('\r\n');

      const first = parseSseChunk(raw);
      expect(first.events).toEqual<RawSseMessage[]>([
        {
          event: 'meta',
          id: 'evt-1',
          retry: 2500,
          data: '{"provider":"fake"}',
        },
        {
          event: 'message',
          data: 'line one\nline two',
        },
      ]);
      expect(first.remainder).toBe('event: delta\nid: bad\0id\ndata: {"text":"partial');

      const second = parseSseChunk(`${first.remainder}"}\n\n`);
      expect(second.events).toEqual<RawSseMessage[]>([
        {
          event: 'delta',
          data: '{"text":"partial"}',
        },
      ]);
      expect(second.remainder).toBe('');
    });

    it('handles mixed CRLF and LF delimiters and skips comment-only or empty blocks', () => {
      const result = parseSseChunk('\n\n: keepalive\r\n\r\nevent: delta\ndata: {"text":"hi"}\r\n\r\n');
      expect(result.events).toEqual<RawSseMessage[]>([
        { event: 'delta', data: '{"text":"hi"}' },
      ]);
      expect(result.remainder).toBe('');
    });
  });

  describe('parseAiSseEvent', () => {
    it('parses all canonical AI SSE event types', () => {
      expect(
        parseAiSseEvent(
          'meta',
          JSON.stringify({
            provider: 'fake',
            locality: 'external',
            model: 'mock-v1',
            pseudonymized_count: 1,
            stripped_sensitive_fields: ['tax_ref'],
            estimated_input_tokens: 120,
          }),
        ),
      ).toEqual({
        event: 'meta',
        data: {
          provider: 'fake',
          locality: 'external',
          model: 'mock-v1',
          pseudonymized_count: 1,
          stripped_sensitive_fields: ['tax_ref'],
          estimated_input_tokens: 120,
        },
      });

      expect(parseAiSseEvent('delta', '{"text":"Hello "}')).toEqual({
        event: 'delta',
        data: { text: 'Hello ' },
      });

      expect(
        parseAiSseEvent(
          'grounding',
          '{"fields":{"doc_ref":{"grounded":true,"matched_word_confidence":0.98}}}',
        ),
      ).toEqual({
        event: 'grounding',
        data: {
          fields: {
            doc_ref: { grounded: true, matched_word_confidence: 0.98 },
          },
        },
      });

      expect(
        parseAiSseEvent(
          'done',
          '{"content":"Hello world","structured_data":null,"input_tokens":10,"output_tokens":5,"audit_log_id":"aud-1"}',
        ),
      ).toEqual({
        event: 'done',
        data: {
          content: 'Hello world',
          structured_data: null,
          input_tokens: 10,
          output_tokens: 5,
          audit_log_id: 'aud-1',
        },
      });

      expect(parseAiSseEvent('error', '{"code":"rate_limited","message":"Try later"}')).toEqual({
        event: 'error',
        data: { code: 'rate_limited', message: 'Try later' },
      });
    });

    it('falls back to provider_error for plain-text error events and rejects invalid payloads', () => {
      expect(parseAiSseEvent('error', 'Upstream stream failed')).toEqual({
        event: 'error',
        data: { code: 'provider_error', message: 'Upstream stream failed' },
      });
      expect(parseAiSseEvent('delta', '')).toBeNull();
      expect(parseAiSseEvent('delta', 'not-json')).toBeNull();
      expect(parseAiSseEvent('delta', '["array"]')).toBeNull();
      expect(parseAiSseEvent('delta', '{"text":123}')).toBeNull();
      expect(parseAiSseEvent('grounding', '{"fields":"invalid"}')).toBeNull();
      expect(parseAiSseEvent('unknown', '{"ok":true}')).toBeNull();
    });
  });

  describe('streamSsePost', () => {
    it('posts JSON with CSRF headers and parses chunked CRLF/LF SSE events including trailing block', async () => {
      document.cookie = 'XSRF-TOKEN=encoded%2Btoken; path=/';

      const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
        new Response(
          createChunkedStream([
            'event: meta\r\ndata: {"provider":"fake","locality":"external","model":"mock-v1",',
            '"pseudonymized_count":2,"stripped_sensitive_fields":[],"estimated_input_tokens":64}\r\n\r\n',
            'event: delta\ndata: {"text":"Part 1 "}\n\n',
            'event: done\r\ndata: {"content":"Part 1 Done","structured_data":null,"input_tokens":64,"output_tokens":8,"audit_log_id":null}',
          ]),
          {
            status: 200,
            headers: { 'Content-Type': 'text/event-stream; charset=utf-8' },
          },
        ),
      );
      vi.stubGlobal('fetch', fetchMock);

      const events: RawSseMessage[] = [];
      const rawEvents: RawSseMessage[] = [];

      await streamSsePost('/ocr/scans/scan-1/ai/assist', { prompt: 'Clean text' }, {
        onEvent: (event) => events.push(event),
        onRawEvent: (raw) => rawEvents.push(raw),
      });

      expect(fetchMock).toHaveBeenCalledTimes(1);
      const call = expectDefined(fetchMock.mock.calls[0], 'fetch call');
      expect(call[0]).toBe('/ocr/scans/scan-1/ai/assist');
      const init = expectDefined(call[1], 'fetch init');
      expect(init.method).toBe('POST');
      expect(init.credentials).toBe('same-origin');
      expect(init.body).toBe(JSON.stringify({ prompt: 'Clean text' }));

      const headers = new Headers(init.headers);
      expect(headers.get('Content-Type')).toBe('application/json');
      expect(headers.get('Accept')).toBe('text/event-stream');
      expect(headers.get('X-Requested-With')).toBe('XMLHttpRequest');
      expect(headers.get('X-XSRF-TOKEN')).toBe('encoded+token');

      expect(events).toHaveLength(3);
      expect(rawEvents).toHaveLength(3);
      expect(events[0]?.event).toBe('meta');
      expect(events[1]).toEqual({ event: 'delta', data: '{"text":"Part 1 "}' });
      expect(events[2]?.event).toBe('done');
    });

    it('maps application/json responses to a single done event', async () => {
      const payload = {
        content: 'Completed',
        structured_data: null,
        input_tokens: 10,
        output_tokens: 4,
        audit_log_id: 'aud-2',
      };
      vi.stubGlobal(
        'fetch',
        vi.fn<typeof fetch>().mockResolvedValue(
          new Response(JSON.stringify(payload), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
          }),
        ),
      );

      const received: Array<ReturnType<typeof parseAiSseEvent>> = [];
      await streamSsePost('/ocr/scans/scan-1/ai/assist', { stream: false }, {
        parseEvent: (msg) => parseAiSseEvent(msg.event, msg.data),
        onEvent: (event) => received.push(event),
      });

      expect(received).toEqual([{ event: 'done', data: payload }]);
    });

    it('throws OcrApiError with status and payload on HTTP 428 and when body is null', async () => {
      vi.stubGlobal(
        'fetch',
        vi.fn<typeof fetch>().mockResolvedValueOnce(
          new Response(
            JSON.stringify({
              code: 'ai_consent_required',
              message: 'Consent required.',
              required_provider: 'fake',
              consent_policy_hash: 'hash-123',
            }),
            {
              status: 428,
              headers: { 'Content-Type': 'application/json' },
            },
          ),
        ),
      );

      try {
        await streamSsePost('/ocr/scans/scan-1/ai/assist', {}, { onEvent: () => {} });
        expect.unreachable('Expected OcrApiError to be thrown for HTTP 428');
      } catch (error) {
        expect(error).toBeInstanceOf(OcrApiError);
        if (!(error instanceof OcrApiError)) {
          throw new Error('Expected OcrApiError');
        }
        expect(error.status).toBe(428);
        expect(error.code).toBe('ai_consent_required');
        expect(error.payload?.consent_policy_hash).toBe('hash-123');
      }

      vi.stubGlobal(
        'fetch',
        vi.fn<typeof fetch>().mockResolvedValueOnce(
          new Response(null, {
            status: 200,
            headers: { 'Content-Type': 'text/event-stream' },
          }),
        ),
      );

      await expect(
        streamSsePost('/ocr/scans/scan-1/ai/assist', {}, { onEvent: () => {} }),
      ).rejects.toThrow('Streaming response body is unavailable.');
    });

    it('supports AbortController cancellation mid-stream and cancels reader cleanly', async () => {
      const controller = new AbortController();
      const encoder = new TextEncoder();
      const cancelSpy = vi.fn<() => Promise<void>>().mockResolvedValue(undefined);

      const stream = new ReadableStream<Uint8Array>({
        start(streamController) {
          streamController.enqueue(encoder.encode('event: delta\ndata: {"text":"First"}\n\n'));
        },
        pull() {
          if (controller.signal.aborted) {
            return Promise.reject(new DOMException('Stream aborted', 'AbortError'));
          }
          return new Promise<void>((_, reject) => {
            controller.signal.addEventListener(
              'abort',
              () => reject(new DOMException('Stream aborted', 'AbortError')),
              { once: true },
            );
          });
        },
        cancel: cancelSpy,
      });

      vi.stubGlobal(
        'fetch',
        vi.fn<typeof fetch>().mockResolvedValue(
          new Response(stream, {
            status: 200,
            headers: { 'Content-Type': 'text/event-stream' },
          }),
        ),
      );

      const chunks: string[] = [];
      let caughtError: unknown = null;

      try {
        await streamSsePost('/ocr/scans/scan-1/ai/assist', {}, {
          signal: controller.signal,
          parseEvent: (msg) => parseAiSseEvent(msg.event, msg.data),
          onEvent: (event) => {
            if (event.event === 'delta') {
              chunks.push(event.data.text);
              controller.abort();
            }
          },
        });
      } catch (error) {
        caughtError = error;
      }

      expect(chunks).toEqual(['First']);
      expect(isAbortError(caughtError)).toBe(true);
      expect(cancelSpy).toHaveBeenCalledTimes(1);
    });
  });
});

describe('geometry', () => {
  it('clamps scalars and normalized bounding boxes including non-finite and overflow values', () => {
    expect(clamp(1.5, 0, 1)).toBe(1);
    expect(clamp(-0.2, 0, 1)).toBe(0);
    expect(clamp(Number.NaN, 0, 1)).toBe(0);
    expect(clamp(Number.POSITIVE_INFINITY, 0, 1)).toBe(0);

    expect(clampBbox({ x: -0.1, y: 0.8, w: 0.5, h: 0.4 })).toEqual({
      x: 0,
      y: 0.8,
      w: 0.5,
      h: 0.19999999999999996,
    });
    expect(clampBbox({ x: 0.7, y: 0.2, w: 0.6, h: -0.3 })).toEqual({
      x: 0.7,
      y: 0.2,
      w: 0.30000000000000004,
      h: 0,
    });
  });

  it('converts between normalized and pixel rectangles and guards zero dimensions', () => {
    const px = normalizedToPx({ x: 0.1, y: 0.25, w: 0.5, h: 0.2 }, 1000, 2000);
    expect(px).toEqual({ x: 100, y: 500, w: 500, h: 400 });

    const norm = pxToNormalized(px, 1000, 2000);
    expect(norm.x).toBeCloseTo(0.1, 6);
    expect(norm.y).toBeCloseTo(0.25, 6);
    expect(norm.w).toBeCloseTo(0.5, 6);
    expect(norm.h).toBeCloseTo(0.2, 6);

    expect(pxToNormalized({ x: 10, y: 20, w: 30, h: 40 }, 0, 100)).toEqual({
      x: 0,
      y: 0,
      w: 0,
      h: 0,
    });
    expect(pxToNormalized({ x: 10, y: 20, w: 30, h: 40 }, 100, -5)).toEqual({
      x: 0,
      y: 0,
      w: 0,
      h: 0,
    });
  });

  it('computes area, intersection, union, containment, and expansion', () => {
    const a = { x: 0.1, y: 0.1, w: 0.4, h: 0.4 };
    const b = { x: 0.3, y: 0.2, w: 0.4, h: 0.4 };
    const touching = { x: 0.5, y: 0.1, w: 0.2, h: 0.2 };

    expect(bboxArea(a)).toBeCloseTo(0.16, 6);
    expect(bboxArea({ x: 0, y: 0, w: -1, h: 0.5 })).toBe(0);

    const overlap = expectDefined(bboxIntersection(a, b), 'overlap');
    expect(overlap.x).toBeCloseTo(0.3, 6);
    expect(overlap.y).toBeCloseTo(0.2, 6);
    expect(overlap.w).toBeCloseTo(0.2, 6);
    expect(overlap.h).toBeCloseTo(0.3, 6);
    expect(bboxIntersectionArea(a, b)).toBeCloseTo(0.06, 6);

    expect(bboxIntersection(a, touching)).toBeNull();
    expect(bboxIntersectionArea(a, touching)).toBe(0);

    expect(bboxUnion([])).toBeNull();
    const union = expectDefined(bboxUnion([a, b]), 'union');
    expect(union.x).toBeCloseTo(0.1, 6);
    expect(union.y).toBeCloseTo(0.1, 6);
    expect(union.w).toBeCloseTo(0.6, 6);
    expect(union.h).toBeCloseTo(0.5, 6);

    expect(bboxContainsPoint(a, { x: 0.2, y: 0.3 })).toBe(true);
    expect(bboxContainsPoint(a, { x: 0.6, y: 0.3 })).toBe(false);

    const expanded = expandBbox({ x: 0.01, y: 0.02, w: 0.1, h: 0.1 }, 0.05);
    expect(expanded.x).toBe(0);
    expect(expanded.y).toBe(0);
    expect(expanded.w).toBeCloseTo(0.2, 6);
    expect(expanded.h).toBeCloseTo(0.2, 6);
  });

  it('shifts bounding boxes and falls back to unit scale for non-positive sx/sy', () => {
    const shifted = shiftBbox(
      { x: 0.2, y: 0.3, w: 0.2, h: 0.1 },
      { dx: 0.05, dy: -0.1, sx: 1.5, sy: 0.5 },
    );
    expect(shifted.x).toBeCloseTo(0.35, 6);
    expect(shifted.y).toBeCloseTo(0.05, 6);
    expect(shifted.w).toBeCloseTo(0.3, 6);
    expect(shifted.h).toBeCloseTo(0.05, 6);

    const invalidScale: TemplateMatchShift = { dx: 0.1, dy: 0.2, sx: 0, sy: -2 };
    const fallbackShifted = shiftBbox({ x: 0.2, y: 0.2, w: 0.2, h: 0.2 }, invalidScale);
    expect(fallbackShifted.x).toBeCloseTo(0.3, 6);
    expect(fallbackShifted.y).toBeCloseTo(0.4, 6);
    expect(fallbackShifted.w).toBeCloseTo(0.2, 6);
    expect(fallbackShifted.h).toBeCloseTo(0.2, 6);
  });

  it('snaps a rectangle to nearby words using threshold expansion', () => {
    const words: OcrWord[] = [
      makeWord('ALPHA', 0.1, 0.1, 0.1, 0.04),
      makeWord('BETA', 0.21, 0.1, 0.08, 0.04),
      makeWord('FAR', 0.7, 0.7, 0.1, 0.04),
    ];

    const snapped = snapRectToWords({ x: 0.195, y: 0.105, w: 0.01, h: 0.03 }, words, 0.01);
    expect(snapped.words.map((word) => word.text)).toEqual(['ALPHA', 'BETA']);
    expect(snapped.bbox.x).toBeCloseTo(0.1, 5);
    expect(snapped.bbox.w).toBeCloseTo(0.19, 5);

    const missed = snapRectToWords({ x: 0.5, y: 0.5, w: 0.05, h: 0.05 }, words, 0.005);
    expect(missed.words).toEqual([]);
    expect(missed.bbox).toEqual({ x: 0.5, y: 0.5, w: 0.05, h: 0.05 });
  });

  it('computes perspective homography, inverts it cleanly, and rejects degenerate quads', () => {
    const dst = defaultQuadForRect(100, 200);
    const identity = expectDefined(computePerspectiveHomography(dst, dst), 'identity matrix');
    expect(applyPerspectiveTransform(identity, { x: 42, y: 73 })).toEqual({ x: 42, y: 73 });

    const src: QuadPoints = [
      { x: 12, y: 18 },
      { x: 96, y: 8 },
      { x: 108, y: 192 },
      { x: 4, y: 186 },
    ];

    const homography = expectDefined(computePerspectiveHomography(src, dst), 'homography');
    const inverse = expectDefined(invertMatrix3x3(homography), 'inverse matrix');

    for (let i = 0; i < 4; i += 1) {
      const sourcePt = expectDefined(src[i], 'source point');
      const targetPt = expectDefined(dst[i], 'target point');
      const mapped = expectDefined(applyPerspectiveTransform(homography, sourcePt), 'mapped');
      expect(mapped.x).toBeCloseTo(targetPt.x, 4);
      expect(mapped.y).toBeCloseTo(targetPt.y, 4);

      const roundTrip = expectDefined(applyPerspectiveTransform(inverse, mapped), 'roundTrip');
      expect(roundTrip.x).toBeCloseTo(sourcePt.x, 4);
      expect(roundTrip.y).toBeCloseTo(sourcePt.y, 4);
    }

    // Collinear source points must be rejected.
    expect(
      computePerspectiveHomography(
        [
          { x: 0, y: 0 },
          { x: 10, y: 10 },
          { x: 20, y: 20 },
          { x: 30, y: 30 },
        ],
        dst,
      ),
    ).toBeNull();

    // Duplicate corners must be rejected.
    expect(
      computePerspectiveHomography(
        [
          { x: 0, y: 0 },
          { x: 0, y: 0 },
          { x: 100, y: 100 },
          { x: 0, y: 100 },
        ],
        dst,
      ),
    ).toBeNull();

    // Singular 3x3 matrix inversion returns null.
    expect(invertMatrix3x3([1, 2, 3, 2, 4, 6, 3, 6, 9])).toBeNull();

    // Division by zero (w = 0) in projective transform returns null.
    expect(applyPerspectiveTransform([1, 0, 0, 0, 1, 0, 1, 0, -1], { x: 1, y: 0 })).toBeNull();
  });
});

describe('i18n', () => {
  it('merges partial nested overrides while preserving defaults and immutability', () => {
    const defaults = resolveTranslations(undefined);
    expect(defaults).toEqual(DEFAULT_OCR_TRANSLATIONS);
    expect(resolveTranslations(null)).toEqual(DEFAULT_OCR_TRANSLATIONS);

    defaults.privacy.browser = 'Mutated';
    expect(DEFAULT_OCR_TRANSLATIONS.privacy.browser).toBe('Browser Only');

    const merged = resolveTranslations({
      title: 'Custom OCR',
      privacy: {
        external: 'Cloud Provider',
      },
      actions: {
        scan: 'Run Scan',
      },
    });

    expect(merged.title).toBe('Custom OCR');
    expect(merged.privacy.external).toBe('Cloud Provider');
    expect(merged.privacy.local_server).toBe(DEFAULT_OCR_TRANSLATIONS.privacy.local_server);
    expect(merged.actions.scan).toBe('Run Scan');
    expect(merged.actions.cancel).toBe(DEFAULT_OCR_TRANSLATIONS.actions.cancel);
    expect(merged.consent.confirm_button).toBe(DEFAULT_OCR_TRANSLATIONS.consent.confirm_button);
  });

  it('formats single, multiple, repeated, and numeric placeholders cleanly', () => {
    expect(formatTranslation('Static text')).toBe('Static text');
    expect(
      formatTranslation('Send :count items to :provider (:provider)', {
        count: 3,
        provider: 'Sandbox AI',
      }),
    ).toBe('Send 3 items to Sandbox AI (Sandbox AI)');
    expect(formatTranslation('Size: :bytes bytes', { bytes: 2048 })).toBe('Size: 2048 bytes');
  });
});
