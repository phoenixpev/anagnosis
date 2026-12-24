import { effectScope } from 'vue';
import type { EffectScope } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type {
  AiCapabilities,
  CapabilitiesPayload,
  OcrTargetSchema,
  OcrTemplateData,
  OcrWord,
  ScanResponse,
  TargetCommitResponse,
  TargetValidationResponse,
  WorkerRequest,
  WorkerResponse,
} from '../../types';
import { useOcr } from '../useOcr';
import { useOcrAi } from '../useOcrAi';
import { useOcrCanvas } from '../useOcrCanvas';
import { useOcrMapper } from '../useOcrMapper';
import { useOcrRedaction } from '../useOcrRedaction';
import {
  TEMPLATE_PACK_FORMAT,
  TEMPLATE_REGEX_MAX_LENGTH,
  checkRegexSafety,
  useOcrTemplateBuilder,
} from '../useOcrTemplateBuilder';

const activeScopes: EffectScope[] = [];

function runInScope<T>(factory: () => T): T {
  const scope = effectScope();
  activeScopes.push(scope);
  const result = scope.run(factory);
  if (result === undefined) {
    throw new Error('effectScope failed to run composable factory');
  }
  return result;
}

function expectDefined<T>(value: T | null | undefined, label = 'value'): T {
  expect(value, `${label} should be defined`).toBeDefined();
  if (value === null || value === undefined) {
    throw new Error(`Expected ${label} to be defined`);
  }
  return value;
}

function makeCapabilities(overrides: Partial<CapabilitiesPayload> = {}): CapabilitiesPayload {
  return {
    default_driver: 'fixture',
    default_profile: 'balanced',
    workspace_store: 'cache',
    limits: {
      max_file_size_kb: 25600,
      max_pdf_pages: 50,
      max_image_megapixels: 50,
    },
    drivers: {
      tesseract: {
        available: false,
        locality: 'local_server',
        requires_consent: false,
        unavailable_reason: "Binary 'tesseract' not found in PATH",
      },
      fixture: {
        available: true,
        locality: 'local_server',
        requires_consent: false,
        unavailable_reason: null,
      },
    },
    installed_languages: ['eng'],
    profiles: ['fast_draft', 'balanced', 'mobile_photo'],
    ai: {
      enabled: false,
      active_provider: null,
      allow_freeform_prompts: false,
      allow_image_context: false,
      pseudonymize_pii_default: false,
      privacy_profile: null,
      consent_policy_hash: null,
      actions: [],
      providers: [],
    },
    targets: [],
    ...overrides,
  };
}

function makeScanResponse(overrides: Partial<ScanResponse> = {}): ScanResponse {
  return {
    scan_id: 'scan-101',
    status: 'completed',
    progress: { processed_pages: 1, total_pages: 1, percent: 100 },
    requires_password: false,
    original_filename: 'sample.pdf',
    preview_urls: { '1': '/ocr/scans/scan-101/pages/1/preview' },
    redacted_preview_urls: {},
    pii_findings: [],
    result: {
      id: 'scan-101',
      text: 'ACME SUPPLIES REF-2026-001',
      markdown: null,
      average_confidence: 0.94,
      file_hash: 'abc123',
      pages: [],
      quality_report: {
        overall_score: 92,
        estimated_dpi: 300,
        skew_angle_degrees: 0,
        contrast_ratio: 0.85,
        lighting_variance: 0.05,
        blur_score: 0.9,
        ink_coverage_ratio: 0.12,
        tips: [],
      },
      structured_payload: null,
      barcodes: [],
      figures: [],
      template_match: null,
      extracted_fields: {},
      trace: {
        engine: 'fixture',
        driver: 'fixture',
        data_locality: 'local_server',
        stage_timings_ms: { ocr: 4 },
        cache_hit: false,
        retry_count: 0,
      },
      duplicate_of: null,
      warnings: [],
    },
    ...overrides,
  };
}

function makeExternalAiCaps(overrides: Partial<AiCapabilities> = {}): AiCapabilities {
  return {
    enabled: true,
    active_provider: 'fake',
    allow_freeform_prompts: true,
    allow_image_context: false,
    pseudonymize_pii_default: false,
    privacy_profile: {
      provider_name: 'Mock External AI (Sandbox)',
      locality: 'external',
      requires_consent: true,
      endpoint_region: 'Local Mock Sandbox',
      privacy_policy_url: 'https://example.test/privacy',
      pricing_hint: '$0.00',
    },
    consent_policy_hash: 'hash-v1',
    actions: [
      {
        key: 'clean_typos',
        label: 'Clean OCR typos',
        default_scope: 'text_only',
        description: 'Fix obvious OCR misreads.',
      },
    ],
    providers: ['fake'],
    ...overrides,
  };
}

function makeTemplate(overrides: Partial<OcrTemplateData> = {}): OcrTemplateData {
  return {
    id: null,
    slug: 'acme-standard',
    name: 'Acme Standard Layout',
    description: 'Layout for Acme documents',
    parent_template_id: null,
    target_key: 'document_record',
    ocr_profile: 'balanced',
    mode: 'standard',
    schema_version: 1,
    version: 1,
    definition: {
      zones: [
        {
          id: 'z_anchor_1',
          type: 'anchor',
          label: 'Header Anchor',
          page_target: 1,
          bbox: { x: 0.05, y: 0.05, w: 0.35, h: 0.05 },
          text: 'ACME SUPPLIES LTD',
        },
        {
          id: 'z_field_1',
          type: 'field',
          key: 'doc_ref',
          label: 'Reference',
          page_target: 1,
          strategy: 'regex',
          bbox: { x: 0.4, y: 0.12, w: 0.3, h: 0.05 },
          pattern: 'REF-([0-9]{4})',
          target_field_path: 'doc_ref',
        },
      ],
    },
    filename_pattern: null,
    auto_tags: ['acme'],
    auto_approve_config: null,
    is_active: true,
    match_count: 0,
    manual_override_rate: 0,
    owner_scope_key: 'global',
    owner_type: null,
    owner_id: null,
    ...overrides,
  };
}

function makeWord(text: string, x: number, y: number, w: number, h: number): OcrWord {
  return { text, confidence: 0.95, bbox: { x, y, w, h } };
}

function jsonResponse(body: unknown, status = 200, headers: Record<string, string> = {}): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', ...headers },
  });
}

function sseResponse(events: readonly string[]): Response {
  const encoder = new TextEncoder();
  const stream = new ReadableStream<Uint8Array>({
    start(controller) {
      for (const chunk of events) {
        controller.enqueue(encoder.encode(chunk));
      }
      controller.close();
    },
  });
  return new Response(stream, {
    status: 200,
    headers: { 'Content-Type': 'text/event-stream; charset=utf-8' },
  });
}

afterEach(() => {
  while (activeScopes.length > 0) {
    activeScopes.pop()?.stop();
  }
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('useOcr', () => {
  it('loads capabilities and handles capability fetch failures', async () => {
    const caps = makeCapabilities();
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(jsonResponse(caps))
      .mockResolvedValueOnce(jsonResponse({ message: 'Service unavailable' }, 503));
    vi.stubGlobal('fetch', fetchMock);

    const ocr = runInScope(() => useOcr({ prefix: '/custom-ocr' }));
    const loaded = await ocr.refreshCapabilities();

    expect(loaded).toEqual(caps);
    expect(ocr.capabilities.value).toEqual(caps);
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/custom-ocr/capabilities');

    const failed = await ocr.refreshCapabilities();
    expect(failed).toBeNull();
    expect(ocr.error.value).toBe('Service unavailable');
  });

  it('rejects empty uploads without hitting fetch', async () => {
    const fetchMock = vi.fn<typeof fetch>();
    vi.stubGlobal('fetch', fetchMock);

    const ocr = runInScope(() => useOcr());
    const result = await ocr.upload([]);

    expect(result).toBeNull();
    expect(ocr.error.value).toBe('Please select at least one file to scan.');
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('uploads single and multiple files with FormData metadata', async () => {
    const scanResp = makeScanResponse();
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(jsonResponse(scanResp))
      .mockResolvedValueOnce(jsonResponse(scanResp));
    vi.stubGlobal('fetch', fetchMock);

    const ocr = runInScope(() => useOcr({ driver: 'fixture', profile: 'balanced' }));
    const singleFile = new File(['hello'], 'doc-1.png', { type: 'image/png' });

    const uploaded = await ocr.upload(singleFile, {
      languages: ['eng', 'deu'],
      targetKey: 'document_record',
      templateId: 'auto',
      fixtureKey: 'doc-1',
    });

    expect(uploaded).toEqual(scanResp);
    expect(ocr.status.value).toBe('completed');
    expect(ocr.isScanning.value).toBe(false);

    const firstBody = fetchMock.mock.calls[0]?.[1]?.body;
    expect(firstBody).toBeInstanceOf(FormData);
    if (firstBody instanceof FormData) {
      expect(firstBody.get('file')).toBe(singleFile);
      expect(firstBody.get('driver')).toBe('fixture');
      expect(firstBody.get('profile')).toBe('balanced');
      expect(firstBody.get('target_key')).toBe('document_record');
      expect(firstBody.get('template_id')).toBe('auto');
      expect(firstBody.get('fixture_key')).toBe('doc-1');
      expect(firstBody.getAll('languages[]')).toEqual(['eng', 'deu']);
    }

    const fileA = new File(['a'], 'p1.png', { type: 'image/png' });
    const fileB = new File(['b'], 'p2.png', { type: 'image/png' });
    await ocr.upload([fileA, fileB]);

    const secondBody = fetchMock.mock.calls[1]?.[1]?.body;
    expect(secondBody).toBeInstanceOf(FormData);
    if (secondBody instanceof FormData) {
      expect(secondBody.getAll('files[]')).toEqual([fileA, fileB]);
    }
  });

  it('polls queued 202 scans until completion using fake timers', async () => {
    vi.useFakeTimers();

    const queued = makeScanResponse({
      status: 'queued',
      progress: { processed_pages: 0, total_pages: 2, percent: 0 },
      result: null,
    });
    const processing = makeScanResponse({
      status: 'processing',
      progress: { processed_pages: 1, total_pages: 2, percent: 50 },
      result: null,
    });
    const completed = makeScanResponse({
      status: 'completed',
      progress: { processed_pages: 2, total_pages: 2, percent: 100 },
    });

    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(jsonResponse(queued, 202))
      .mockResolvedValueOnce(jsonResponse(processing, 200))
      .mockResolvedValueOnce(jsonResponse(completed, 200));
    vi.stubGlobal('fetch', fetchMock);

    const ocr = runInScope(() => useOcr({ pollIntervalMs: 50 }));
    const file = new File(['pdf'], 'multi.pdf', { type: 'application/pdf' });

    const promise = ocr.upload(file, { async: true });
    await vi.advanceTimersByTimeAsync(50);
    await vi.advanceTimersByTimeAsync(50);
    const result = await promise;

    expect(result).toEqual(completed);
    expect(ocr.status.value).toBe('completed');
    expect(ocr.progress.value?.percent).toBe(100);
    expect(fetchMock).toHaveBeenCalledTimes(3);
  });

  it('handles pdf_password_required retry and clears pending file after success', async () => {
    const completed = makeScanResponse();
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(
        jsonResponse(
          {
            code: 'pdf_password_required',
            message: 'This PDF is password protected.',
            scan_id: 'scan-locked',
          },
          422,
        ),
      )
      .mockResolvedValueOnce(jsonResponse(completed, 200));
    vi.stubGlobal('fetch', fetchMock);

    const ocr = runInScope(() => useOcr());
    const lockedPdf = new File(['%PDF-encrypted'], 'locked.pdf', { type: 'application/pdf' });

    const firstAttempt = await ocr.upload(lockedPdf);
    expect(firstAttempt).toBeNull();
    expect(ocr.requiresPassword.value).toBe(true);
    expect(ocr.status.value).toBe('password_required');
    expect(ocr.error.value).toBe('This PDF is password protected.');

    const secondAttempt = await ocr.submitPassword('s3cr3t');
    expect(secondAttempt).toEqual(completed);
    expect(ocr.requiresPassword.value).toBe(false);
    expect(ocr.status.value).toBe('completed');

    const retryBody = fetchMock.mock.calls[1]?.[1]?.body;
    expect(retryBody).toBeInstanceOf(FormData);
    if (retryBody instanceof FormData) {
      expect(retryBody.get('pdf_password')).toBe('s3cr3t');
      expect(retryBody.get('file')).toBe(lockedPdf);
    }

    // Pending password file must be cleared once completed.
    const extraRetry = await ocr.submitPassword('again');
    expect(extraRetry).toBeNull();
    expect(ocr.error.value).toBe('No password-protected document is awaiting unlock.');
  });

  it('cancels an in-flight upload cleanly and clears pending password state', async () => {
    let capturedSignal: AbortSignal | undefined;
    const fetchMock = vi.fn<typeof fetch>().mockImplementation((_input, init) => {
      capturedSignal = init?.signal ?? undefined;
      return new Promise<Response>((_, reject) => {
        capturedSignal?.addEventListener(
          'abort',
          () => reject(new DOMException('Aborted', 'AbortError')),
          { once: true },
        );
      });
    });
    vi.stubGlobal('fetch', fetchMock);

    const ocr = runInScope(() => useOcr());
    const file = new File(['img'], 'slow.png', { type: 'image/png' });

    const uploadPromise = ocr.upload(file);
    expect(ocr.isScanning.value).toBe(true);

    ocr.cancel();
    const result = await uploadPromise;

    expect(result).toBeNull();
    expect(capturedSignal?.aborted).toBe(true);
    expect(ocr.status.value).toBe('cancelled');
    expect(ocr.isScanning.value).toBe(false);
  });

  it('runs reocrRegion and applyTemplate against the active scan', async () => {
    const initialScan = makeScanResponse();
    const updatedScan = makeScanResponse({
      result: {
        ...expectDefined(initialScan.result, 'initial result'),
        extracted_fields: { doc_ref: 'REF-2026-001' },
      },
    });
    const reocrResp = {
      page: 1,
      bbox: { x: 0.1, y: 0.2, w: 0.3, h: 0.1 },
      text: 'REF-2026-001',
      words: [],
      average_confidence: 0.99,
    };

    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(jsonResponse(initialScan))
      .mockResolvedValueOnce(jsonResponse(reocrResp))
      .mockResolvedValueOnce(jsonResponse(updatedScan));
    vi.stubGlobal('fetch', fetchMock);

    const ocr = runInScope(() => useOcr());
    expect(await ocr.reocrRegion(1, { x: 0, y: 0, w: 0.1, h: 0.1 })).toBeNull();

    await ocr.upload(new File(['img'], 'doc.png', { type: 'image/png' }));
    const region = await ocr.reocrRegion(1, { x: 0.1, y: 0.2, w: 0.3, h: 0.1 }, { psm: 7 });
    expect(region).toEqual(reocrResp);
    expect(fetchMock.mock.calls[1]?.[0]).toBe('/ocr/scans/scan-101/reocr-region');

    const templated = await ocr.applyTemplate('tpl-99');
    expect(templated).toEqual(updatedScan);
    expect(fetchMock.mock.calls[2]?.[0]).toBe('/ocr/scans/scan-101/apply-template/tpl-99');
  });

  it('executes browser_wasm driver via injected workerFactory and terminates worker', async () => {
    const terminateSpy = vi.fn<() => void>();
    const listeners = new Map<string, Set<EventListener>>();

    const dispatchWorkerMessage = (data: WorkerResponse): void => {
      const set = listeners.get('message');
      if (!set) {
        return;
      }
      const event = new MessageEvent<WorkerResponse>('message', { data });
      for (const listener of set) {
        listener(event);
      }
    };

    const fakeWorker = {
      addEventListener: (type: string, listener: EventListener) => {
        const set = listeners.get(type) ?? new Set<EventListener>();
        set.add(listener);
        listeners.set(type, set);
      },
      removeEventListener: (type: string, listener: EventListener) => {
        listeners.get(type)?.delete(listener);
      },
      postMessage: (msg: WorkerRequest) => {
        queueMicrotask(() => {
          if (msg.type === 'init') {
            dispatchWorkerMessage({
              type: 'ready',
              request_id: msg.request_id,
              languages: msg.languages,
              engine: 'browser_wasm',
            });
          } else if (msg.type === 'recognize') {
            dispatchWorkerMessage({
              type: 'result',
              request_id: msg.request_id,
              page_number: msg.page_number,
              page: {
                page_number: 1,
                width_px: 800,
                height_px: 600,
                source_type: 'ocr_image',
                is_blank_candidate: false,
                ink_coverage_ratio: 0.1,
                orientation_degrees: 0,
                average_confidence: 0.93,
                blocks: [],
                lines: [
                  {
                    text: 'Browser OCR text',
                    confidence: 0.93,
                    bbox: { x: 0.1, y: 0.1, w: 0.4, h: 0.05 },
                    words: [],
                  },
                ],
                words: [],
              },
            });
          }
        });
      },
      terminate: terminateSpy,
    } as unknown as Worker;

    const ocr = runInScope(() => useOcr({ workerFactory: () => fakeWorker }));
    const file = new File(['png-bytes'], 'local.png', { type: 'image/png' });

    const scanResult = await ocr.upload(file, { driver: 'browser_wasm', syncToServer: false });

    expect(scanResult?.status).toBe('completed');
    expect(scanResult?.result?.text).toBe('Browser OCR text');
    expect(scanResult?.result?.trace.data_locality).toBe('browser');
    expect(terminateSpy).toHaveBeenCalledTimes(1);
  });
});

describe('useOcrCanvas', () => {
  it('manages zoom bounds, fitToWidth, pan, rotation wrap, activePage, and clamped selection', () => {
    const canvas = runInScope(() =>
      useOcrCanvas({ initialZoom: 1, minZoom: 0.5, maxZoom: 3, zoomStep: 0.5 }),
    );

    canvas.zoomIn();
    expect(canvas.zoom.value).toBe(1.5);
    canvas.setZoom(10);
    expect(canvas.zoom.value).toBe(3);
    canvas.zoomOut(5);
    expect(canvas.zoom.value).toBe(0.5);

    expect(canvas.fitToWidth(900, 1200)).toBe(0.75);
    expect(canvas.pan.value).toEqual({ x: 0, y: 0 });
    expect(canvas.fitToWidth(0, 1200)).toBe(0.75);

    canvas.setPan({ x: 20, y: -15 });
    expect(canvas.pan.value).toEqual({ x: 20, y: -15 });

    canvas.setRotation(-90);
    expect(canvas.rotation.value).toBe(270);
    canvas.rotateBy(180);
    expect(canvas.rotation.value).toBe(90);

    canvas.setActivePage(0);
    expect(canvas.activePage.value).toBe(1);
    canvas.setActivePage(2.7);
    expect(canvas.activePage.value).toBe(3);

    canvas.setSelection({ x: -0.2, y: 0.5, w: 0.5, h: 0.8 });
    expect(canvas.selection.value).toEqual({ x: 0, y: 0.5, w: 0.5, h: 0.5 });

    const snapped = canvas.snapToWords(
      { x: 0.1, y: 0.1, w: 0.05, h: 0.04 },
      [makeWord('TOKEN', 0.105, 0.1, 0.08, 0.04)],
    );
    expect(snapped.words.map((w) => w.text)).toEqual(['TOKEN']);
  });

  it('tracks undo/redo snapshots with cloning, redo reset on new push, and maxHistory cap', () => {
    const canvas = runInScope(() => useOcrCanvas({ maxHistory: 2 }));

    expect(canvas.canUndo.value).toBe(false);
    expect(canvas.canRedo.value).toBe(false);
    expect(canvas.undo()).toBeNull();
    expect(canvas.redo()).toBeNull();

    canvas.setZoom(1);
    canvas.pushHistory();
    canvas.setZoom(1.5);
    canvas.pushHistory();
    canvas.setZoom(2);
    canvas.pushHistory();
    canvas.setZoom(2.5);

    // maxHistory: 2 retains zoom=1.5 and zoom=2
    const firstUndo = expectDefined(canvas.undo(), 'firstUndo');
    expect(firstUndo.zoom).toBe(2);
    expect(canvas.zoom.value).toBe(2);
    expect(canvas.canRedo.value).toBe(true);

    const secondUndo = expectDefined(canvas.undo(), 'secondUndo');
    expect(secondUndo.zoom).toBe(1.5);
    expect(canvas.canUndo.value).toBe(false);

    const firstRedo = expectDefined(canvas.redo(), 'firstRedo');
    expect(firstRedo.zoom).toBe(2);
    expect(canvas.zoom.value).toBe(2);

    // Pushing a new snapshot clears redo stack.
    canvas.pushHistory();
    expect(canvas.canRedo.value).toBe(false);

    canvas.clearHistory();
    expect(canvas.canUndo.value).toBe(false);
    expect(canvas.canRedo.value).toBe(false);
  });
});

describe('useOcrMapper', () => {
  it('loads target schema and binds boxes with replace, append, and sum modes', async () => {
    const schema: OcrTargetSchema = {
      key: 'document_record',
      label: 'Document Record',
      can_create: true,
      fields: [
        { key: 'title', label: 'Title', type: 'string', required: true },
        { key: 'amount', label: 'Amount', type: 'decimal', required: true },
      ],
      relations: [],
    };
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(jsonResponse(schema));
    vi.stubGlobal('fetch', fetchMock);

    const mapper = runInScope(() => useOcrMapper('document_record', { scanId: 'scan-1' }));
    const loaded = await mapper.loadSchema();
    expect(loaded).toEqual(schema);
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/ocr/targets/document_record/schema');

    // replace (default)
    mapper.bindBoxToField('title', makeWord('Alpha', 0.1, 0.1, 0.1, 0.03), 'replace', 2);
    expect(mapper.values.value['title']).toBe('Alpha');
    expect(mapper.provenance.value['title']).toEqual({
      page: 2,
      bbox: { x: 0.1, y: 0.1, w: 0.1, h: 0.03 },
      raw_text: 'Alpha',
      confidence: 0.95,
      source: 'ocr',
      template_version: null,
    });

    // append
    mapper.bindBoxToField('title', makeWord('Corp', 0.22, 0.1, 0.1, 0.03), 'append', 2);
    expect(mapper.values.value['title']).toBe('Alpha Corp');

    // sum across currency, US thousands, EU decimal, and non-numeric fallback
    mapper.bindBoxToField('amount', makeWord('$1,200.50', 0.5, 0.2, 0.1, 0.03), 'sum');
    expect(mapper.values.value['amount']).toBe('1200.50');
    mapper.bindBoxToField('amount', makeWord('40.25', 0.5, 0.24, 0.1, 0.03), 'sum');
    expect(mapper.values.value['amount']).toBe('1240.75');

    mapper.setFieldValue('eu_total', '10,50');
    mapper.bindBoxToField('eu_total', makeWord('2,25', 0.5, 0.3, 0.1, 0.03), 'sum');
    expect(mapper.values.value['eu_total']).toBe('12.75');

    mapper.setFieldValue('mixed_total', '1.000,50');
    mapper.bindBoxToField('mixed_total', makeWord('0,50', 0.5, 0.34, 0.1, 0.03), 'sum');
    expect(mapper.values.value['mixed_total']).toBe('1001.00');

    mapper.bindBoxToField('note', makeWord('N/A', 0.1, 0.5, 0.1, 0.03), 'sum');
    expect(mapper.values.value['note']).toBe('N/A');

    // Prototype pollution segments are stripped.
    mapper.setFieldValue('__proto__.polluted', 'bad');
    expect(({} as Record<string, unknown>)['polluted']).toBeUndefined();
  });

  it('sends Precognition headers for validateField and validateAll without losing sibling errors', async () => {
    const fieldResp: TargetValidationResponse = {
      valid: false,
      requires_warning_acknowledgement: false,
      parsed_values: {
        issued_at: { raw: 'O1/12/2026', normalized: null, parsed_ok: false },
      },
      computed_values: {},
      resolved_relations: {},
      errors: {
        issued_at: ['Invalid date format.'],
      },
      warnings: {},
    };
    const allResp: TargetValidationResponse = {
      valid: false,
      requires_warning_acknowledgement: true,
      parsed_values: {
        issued_at: { raw: 'O1/12/2026', normalized: null, parsed_ok: false },
      },
      computed_values: { items_sum: '100.00' },
      resolved_relations: {},
      errors: {
        issued_at: ['Invalid date format.'],
      },
      warnings: {
        total_amount: [{ code: 'math_mismatch', message: 'Sum does not match total.' }],
      },
    };

    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(jsonResponse(fieldResp, 422))
      .mockResolvedValueOnce(jsonResponse(allResp, 422));
    vi.stubGlobal('fetch', fetchMock);

    const mapper = runInScope(() => useOcrMapper('document_record', { scanId: 'scan-1' }));
    mapper.setFieldValue('issued_at', 'O1/12/2026');

    const single = await mapper.validateField('issued_at');
    expect(single?.errors['issued_at']).toEqual(['Invalid date format.']);
    expect(mapper.hasErrors.value).toBe(true);

    const firstHeaders = new Headers(fetchMock.mock.calls[0]?.[1]?.headers);
    expect(firstHeaders.get('Precognition')).toBe('true');
    expect(firstHeaders.get('Precognition-Validate-Only')).toBe('issued_at');

    const full = await mapper.validateAll();
    expect(full?.warnings['total_amount']).toHaveLength(1);
    expect(mapper.computedValues.value['items_sum']).toBe('100.00');
    expect(mapper.hasWarnings.value).toBe(true);
    expect(mapper.requiresWarningAcknowledgement.value).toBe(true);

    const secondHeaders = new Headers(fetchMock.mock.calls[1]?.[1]?.headers);
    expect(secondHeaders.get('Precognition')).toBe('true');
    expect(secondHeaders.get('Precognition-Validate-Only')).toBeNull();
  });

  it('commits create/update payloads, surfaces unacknowledged warnings, searches relations, and undoes commits', async () => {
    const commitResp: TargetCommitResponse = {
      status: 'committed',
      model_type: 'App\\Models\\Record',
      model_id: '42',
      model_summary: 'REF-2026-001',
      diff: null,
      undo_token: 'undo-tok-1',
      undo_expires_at: '2026-12-24T04:10:00Z',
      extraction_id: 'ext-1',
      chain_of_custody_hash: 'sha256-abc',
    };

    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(
        jsonResponse(
          {
            code: 'warnings_unacknowledged',
            message: 'Please acknowledge warnings.',
            warnings: { total: [{ code: 'math_mismatch', message: 'Mismatch' }] },
          },
          422,
        ),
      )
      .mockResolvedValueOnce(jsonResponse(commitResp, 201))
      .mockResolvedValueOnce(jsonResponse({ undone: true, mode: 'create' }, 200))
      .mockResolvedValueOnce(jsonResponse({ candidates: [{ id: 7, label: 'Acme', match_score: 0.96, matched_on: 'name' }] }));
    vi.stubGlobal('fetch', fetchMock);

    const mapper = runInScope(() => useOcrMapper('document_record', { scanId: 'scan-55' }));
    mapper.setFieldValue('doc_ref', 'REF-2026-001');

    // Unacknowledged warning rejected
    expect(await mapper.commit(false)).toBeNull();
    expect(mapper.requiresWarningAcknowledgement.value).toBe(true);
    expect(mapper.warnings.value['total']).toHaveLength(1);

    // Acknowledged commit succeeds
    const committed = await mapper.commit(true);
    expect(committed).toEqual(commitResp);
    expect(fetchMock.mock.calls[1]?.[0]).toBe('/ocr/targets/document_record/commit');
    expect(mapper.undoToken.value).toBe('undo-tok-1');
    expect(mapper.requiresWarningAcknowledgement.value).toBe(false);

    // Undo clears undoToken and lastCommitResult
    const undone = await mapper.undoCommit();
    expect(undone).toEqual({ undone: true, mode: 'create' });
    expect(fetchMock.mock.calls[2]?.[0]).toBe('/ocr/commits/undo-tok-1/undo');
    expect(mapper.undoToken.value).toBeNull();
    expect(await mapper.undoCommit()).toBeNull();

    // Relation search hydrates resolvedRelations
    const candidates = await mapper.searchRelation('supplier', 'Acme');
    expect(candidates).toHaveLength(1);
    expect(mapper.resolvedRelations.value['supplier']?.candidates).toEqual(candidates);
    expect(fetchMock.mock.calls[3]?.[0]).toBe('/ocr/targets/document_record/relations/supplier/search?q=Acme');

    // Update mode routes to /{modelId}/commit
    const updateMapper = runInScope(() =>
      useOcrMapper('document_record', { existingModelId: 99 }),
    );
    const updateFetch = vi.fn<typeof fetch>().mockResolvedValueOnce(jsonResponse(commitResp, 200));
    vi.stubGlobal('fetch', updateFetch);
    await updateMapper.commit(false);
    expect(updateFetch.mock.calls[0]?.[0]).toBe('/ocr/targets/document_record/99/commit');
  });
});

describe('useOcrTemplateBuilder', () => {
  it('supports zone CRUD with bbox clamping and selection cleanup', () => {
    const builder = runInScope(() => useOcrTemplateBuilder(makeTemplate()));
    expect(builder.zones.value).toHaveLength(2);

    builder.addZone({
      id: 'z_new',
      type: 'field',
      label: 'Total',
      bbox: { x: -0.2, y: 0.4, w: 0.5, h: 0.8 },
    });
    expect(builder.zones.value).toHaveLength(3);
    expect(builder.selectedZoneId.value).toBe('z_new');
    expect(builder.zones.value[2]?.bbox).toEqual({ x: 0, y: 0.4, w: 0.5, h: 0.6 });

    builder.updateZone('z_new', { label: 'Grand Total', bbox: { x: 0.2, y: 0.5, w: 0.9, h: 0.1 } });
    expect(builder.zones.value[2]?.label).toBe('Grand Total');
    expect(builder.zones.value[2]?.bbox.w).toBeCloseTo(0.8, 5);

    builder.removeZone('z_new');
    expect(builder.zones.value).toHaveLength(2);
    expect(builder.selectedZoneId.value).toBeNull();
  });

  it('guards regex execution against ReDoS, excessive length, backreferences, and invalid syntax', () => {
    expect(checkRegexSafety('REF-([0-9]{4})').safe).toBe(true);
    expect(checkRegexSafety('').safe).toBe(false);
    expect(checkRegexSafety('a'.repeat(TEMPLATE_REGEX_MAX_LENGTH + 1)).safe).toBe(false);
    expect(checkRegexSafety('(a+)+').safe).toBe(false);
    expect(checkRegexSafety('([a-z]*){2,}').safe).toBe(false);
    expect(checkRegexSafety('(\\w+)\\1').safe).toBe(false);
    expect(checkRegexSafety('a{101}').safe).toBe(false);
    expect(checkRegexSafety('[unclosed').safe).toBe(false);

    const builder = runInScope(() => useOcrTemplateBuilder(makeTemplate()));
    const result = builder.testFieldRegex('z_field_1', [
      makeWord('REF-2026', 0.42, 0.13, 0.2, 0.03),
      makeWord('OTHER', 0.1, 0.8, 0.1, 0.03),
    ]);
    expect(result.error).toBeNull();
    expect(result.matches).toEqual(['2026']);
    expect(result.matchedWords.map((w) => w.text)).toEqual(['REF-2026']);

    builder.updateZone('z_field_1', { pattern: '(a+)+' });
    const unsafe = builder.testFieldRegex('z_field_1', [makeWord('aaaa', 0.42, 0.13, 0.2, 0.03)]);
    expect(unsafe.matches).toEqual([]);
    expect(unsafe.error).toContain('ReDoS');

    const missing = builder.testFieldRegex('nonexistent', []);
    expect(missing.error).toContain('not found');
  });

  it('warns when anchor or negative_anchor zones contain PII and ignores field/redaction zones', () => {
    const words: OcrWord[] = [
      makeWord('billing@example.test', 0.06, 0.06, 0.25, 0.03),
      makeWord('123-45-6789', 0.06, 0.22, 0.2, 0.03),
      makeWord('alice@example.test', 0.5, 0.5, 0.25, 0.03),
    ];

    const template = makeTemplate({
      definition: {
        zones: [
          {
            id: 'z_anchor_email',
            type: 'anchor',
            label: 'Header Email',
            page_target: 1,
            bbox: { x: 0.05, y: 0.05, w: 0.3, h: 0.05 },
            text: 'billing@example.test',
          },
          {
            id: 'z_neg_ssn',
            type: 'negative_anchor',
            label: 'Negative Anchor',
            page_target: 1,
            bbox: { x: 0.05, y: 0.2, w: 0.3, h: 0.05 },
          },
          {
            id: 'z_field_email',
            type: 'field',
            label: 'Contact Email',
            page_target: 1,
            bbox: { x: 0.48, y: 0.48, w: 0.3, h: 0.05 },
          },
          {
            id: 'z_redaction_email',
            type: 'redaction',
            label: 'Redact Email',
            page_target: 1,
            bbox: { x: 0.48, y: 0.48, w: 0.3, h: 0.05 },
          },
        ],
      },
    });

    const builder = runInScope(() => useOcrTemplateBuilder(template, { words, activePage: 1 }));
    expect(builder.piiWarnings.value).toHaveLength(2);
    expect(builder.piiWarnings.value[0]?.zone_id).toBe('z_anchor_email');
    // Deduplicated across zone.text and overlapping word
    expect(builder.piiWarnings.value[0]?.findings).toHaveLength(1);
    expect(builder.piiWarnings.value[1]?.zone_id).toBe('z_neg_ssn');
    expect(builder.piiWarnings.value[1]?.findings[0]?.type).toBe('national_id');
  });

  it('exports portable packs and strictly rejects regex, x_start, x_end, base64, code, and ReDoS keys on importPack', () => {
    const builder = runInScope(() => useOcrTemplateBuilder(makeTemplate()));
    const exported = builder.exportPack();
    expect(exported.format).toBe(TEMPLATE_PACK_FORMAT);
    expect(exported.schema_version).toBe(1);
    expect(exported.templates).toHaveLength(1);

    const importer = runInScope(() => useOcrTemplateBuilder());
    const validResult = importer.importPack(JSON.stringify(exported));
    expect(validResult.ok).toBe(true);
    expect(validResult.errors).toEqual([]);
    expect(importer.template.value.slug).toBe('acme-standard');

    // Invalid JSON / wrong format / wrong version
    expect(importer.importPack('{broken').ok).toBe(false);
    expect(importer.importPack({ ...exported, format: 'other' }).ok).toBe(false);
    expect(importer.importPack({ ...exported, schema_version: 99 }).ok).toBe(false);

    const buildPackWithZone = (zonePatch: Record<string, unknown>) => ({
      format: TEMPLATE_PACK_FORMAT,
      schema_version: 1,
      exported_at: '2026-12-24T00:00:00Z',
      templates: [
        {
          slug: 'bad-tpl',
          name: 'Bad Template',
          description: null,
          target_key: null,
          ocr_profile: 'balanced',
          mode: 'standard',
          schema_version: 1,
          version: 1,
          filename_pattern: null,
          auto_tags: [],
          definition: {
            zones: [
              {
                id: 'z1',
                type: 'field',
                label: 'Zone',
                bbox: { x: 0.1, y: 0.1, w: 0.2, h: 0.1 },
                ...zonePatch,
              },
            ],
          },
        },
      ],
    });

    const regexKeyResult = importer.importPack(buildPackWithZone({ regex: 'REF-\\d+' }));
    expect(regexKeyResult.ok).toBe(false);
    expect(regexKeyResult.errors.join(' ')).toContain('regex');

    const xBoundsResult = importer.importPack(buildPackWithZone({ x_start: 0.1, x_end: 0.4 }));
    expect(xBoundsResult.ok).toBe(false);
    expect(xBoundsResult.errors.join(' ')).toContain('x_start');
    expect(xBoundsResult.errors.join(' ')).toContain('x_end');

    const base64Result = importer.importPack(buildPackWithZone({ base64: 'iVBORw0KGgo=' }));
    expect(base64Result.ok).toBe(false);
    expect(base64Result.errors.join(' ')).toContain('base64');

    const dataUrlResult = importer.importPack(
      buildPackWithZone({ text: 'data:image/png;base64,iVBORw0KGgo=' }),
    );
    expect(dataUrlResult.ok).toBe(false);
    expect(dataUrlResult.errors.join(' ')).toContain('data URL');

    const codeResult = importer.importPack(buildPackWithZone({ code: 'globalThis.pwn()' }));
    expect(codeResult.ok).toBe(false);
    expect(codeResult.errors.join(' ')).toContain('code');

    const redosResult = importer.importPack(buildPackWithZone({ pattern: '(a+)+' }));
    expect(redosResult.ok).toBe(false);
    expect(redosResult.errors.join(' ')).toContain('ReDoS');

    const outOfRangeBbox = importer.importPack(
      buildPackWithZone({ bbox: { x: 0.8, y: 0.1, w: 0.5, h: 0.1 } }),
    );
    expect(outOfRangeBbox.ok).toBe(false);
  });

  it('saves via POST for new templates, PUT for existing templates, and simulates saved drafts', async () => {
    const savedTemplate = makeTemplate({ id: 'tpl-42', version: 2 });
    const simReport = {
      template_id: 'tpl-42',
      tested_count: 3,
      improved_count: 2,
      regressed_count: 0,
      unchanged_count: 1,
      entries: [],
    };
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(jsonResponse(savedTemplate, 201))
      .mockResolvedValueOnce(jsonResponse(savedTemplate, 200))
      .mockResolvedValueOnce(jsonResponse(simReport, 200));
    vi.stubGlobal('fetch', fetchMock);

    const builder = runInScope(() => useOcrTemplateBuilder(makeTemplate()));
    expect(await builder.simulate()).toBeNull();
    expect(builder.error.value).toContain('Save the template');

    await builder.save();
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/ocr/templates');
    expect(fetchMock.mock.calls[0]?.[1]?.method).toBe('POST');

    await builder.save();
    expect(fetchMock.mock.calls[1]?.[0]).toBe('/ocr/templates/tpl-42');
    expect(fetchMock.mock.calls[1]?.[1]?.method).toBe('PUT');

    const report = await builder.simulate();
    expect(report).toEqual(simReport);
    expect(builder.simulationReport.value).toEqual(simReport);
  });
});

describe('useOcrRedaction', () => {
  it('supports add, remove, clearPage, clearAll, undo/redo, and server commit', async () => {
    const redaction = runInScope(() => useOcrRedaction({ maxHistory: 3 }));

    expect(redaction.undo()).toBe(false);
    expect(redaction.redo()).toBe(false);

    const box1 = redaction.addBox(1, { x: -0.1, y: 0.2, w: 0.4, h: 0.1 }, { label: 'SSN' });
    expect(box1.bbox).toEqual({ x: 0, y: 0.2, w: 0.4, h: 0.1 });
    expect(box1.fill_color).toBe('#000000');

    const box2 = redaction.addBox(2, { x: 0.1, y: 0.5, w: 0.3, h: 0.1 });
    expect(redaction.boxesByPage.value[1]).toHaveLength(1);
    expect(redaction.boxesByPage.value[2]).toHaveLength(1);
    expect(redaction.canUndo.value).toBe(true);

    // Removing unknown id is a no-op and does not push history
    redaction.removeBox(1, 'missing-id');
    expect(redaction.boxesByPage.value[1]).toHaveLength(1);

    // Undo box2, redo box2
    expect(redaction.undo()).toBe(true);
    expect(redaction.boxesByPage.value[2]).toBeUndefined();
    expect(redaction.canRedo.value).toBe(true);

    expect(redaction.redo()).toBe(true);
    expect(redaction.boxesByPage.value[2]?.[0]?.id).toBe(box2.id);

    redaction.removeBox(1, box1.id);
    expect(redaction.boxesByPage.value[1]).toBeUndefined();
    expect(redaction.canRedo.value).toBe(false);

    redaction.clearPage(2);
    expect(redaction.boxesByPage.value).toEqual({});
    expect(redaction.undo()).toBe(true);
    expect(redaction.boxesByPage.value[2]).toHaveLength(1);

    redaction.clearAll();
    expect(redaction.boxesByPage.value).toEqual({});
    expect(redaction.undo()).toBe(true);

    // Guard empty scanId
    expect(await redaction.commitServerRedaction('')).toBeNull();
    expect(redaction.error.value).toBe('No scan ID provided for redaction commit.');

    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(
      jsonResponse({
        scan_id: 'scan-101',
        redacted_preview_url: '/ocr/scans/scan-101/redacted-preview',
        verified: true,
        box_count: 1,
      }),
    );
    vi.stubGlobal('fetch', fetchMock);

    const committed = await redaction.commitServerRedaction('scan-101');
    expect(committed?.verified).toBe(true);
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/ocr/scans/scan-101/redact');
  });
});

describe('useOcrAi', () => {
  it('blocks requests with zero fetch calls when AI is disabled', async () => {
    const fetchMock = vi.fn<typeof fetch>();
    vi.stubGlobal('fetch', fetchMock);

    const ai = runInScope(() =>
      useOcrAi('scan-101', {
        capabilities: { ...makeExternalAiCaps(), enabled: false, active_provider: null, privacy_profile: null, consent_policy_hash: null },
      }),
    );

    expect(ai.isAvailable.value).toBe(false);
    expect(await ai.requestAssist({ action_key: 'clean_typos' })).toBe(false);
    expect(ai.error.value).toBe('AI assistance is currently disabled.');
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('auto-opens consent modal for external providers, scans PII, and confirms with policy hash', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
      sseResponse([
        'event: meta\ndata: {"provider":"fake","locality":"external","model":"mock-v1","pseudonymized_count":1,"stripped_sensitive_fields":["tax_ref"],"estimated_input_tokens":42}\n\n',
        'event: delta\ndata: {"text":"Cleaned "}\n\n',
        'event: delta\ndata: {"text":"Output"}\n\n',
        'event: grounding\ndata: {"fields":{"doc_ref":{"grounded":true,"matched_word_confidence":0.97}}}\n\n',
        'event: done\ndata: {"content":"Cleaned Output","structured_data":null,"input_tokens":42,"output_tokens":10,"audit_log_id":"aud-9"}\n\n',
      ]),
    );
    vi.stubGlobal('fetch', fetchMock);

    const ai = runInScope(() =>
      useOcrAi('scan-101', {
        capabilities: makeExternalAiCaps(),
      }),
    );

    const initiated = await ai.requestAssist({
      action_key: 'clean_typos',
      ocr_text: 'Email alice@example.test',
    });

    expect(initiated).toBe(false);
    expect(ai.consentModalOpen.value).toBe(true);
    expect(ai.piiFindings.value).toHaveLength(1);
    expect(ai.piiFindings.value[0]?.type).toBe('email');
    expect(fetchMock).not.toHaveBeenCalled();

    // Cancel clears pending params without sending data.
    ai.cancelConsent();
    expect(ai.consentModalOpen.value).toBe(false);
    expect(fetchMock).not.toHaveBeenCalled();

    // Request again and confirm with pseudonymization enabled.
    await ai.requestAssist({
      action_key: 'clean_typos',
      ocr_text: 'Email alice@example.test',
    });
    expect(ai.consentModalOpen.value).toBe(true);

    const ran = await ai.confirmConsentAndRun({ pseudonymizePii: true });
    expect(ran).toBe(true);
    expect(ai.consentModalOpen.value).toBe(false);
    expect(ai.streamedText.value).toBe('Cleaned Output');
    expect(ai.grounding.value['doc_ref']?.grounded).toBe(true);
    expect(ai.lastMeta.value?.stripped_sensitive_fields).toEqual(['tax_ref']);
    expect(ai.lastDone.value?.audit_log_id).toBe('aud-9');

    const sentBody = JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body)) as Record<string, unknown>;
    expect(sentBody['ai_consent_confirmed']).toBe(true);
    expect(sentBody['ai_consent_provider']).toBe('fake');
    expect(sentBody['ai_consent_policy_hash']).toBe('hash-v1');
    expect(sentBody['pseudonymize_pii']).toBe(true);

    // Same confirmed (provider, hash) executes directly without re-opening modal.
    fetchMock.mockResolvedValueOnce(
      sseResponse(['event: done\ndata: {"content":"Again","structured_data":null,"input_tokens":10,"output_tokens":5,"audit_log_id":"aud-10"}\n\n']),
    );
    const secondRun = await ai.requestAssist({ action_key: 'clean_typos' });
    expect(secondRun).toBe(true);
    expect(ai.consentModalOpen.value).toBe(false);
  });

  it('resets consent confirmation and re-opens modal with fresh policy hash on HTTP 428', async () => {
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(
        jsonResponse(
          {
            code: 'ai_consent_required',
            message: 'Consent policy changed.',
            required_provider: 'fake',
            consent_policy_hash: 'hash-v2',
          },
          428,
        ),
      )
      .mockResolvedValueOnce(
        sseResponse([
          'event: done\ndata: {"content":"Approved","structured_data":null,"input_tokens":10,"output_tokens":2,"audit_log_id":"aud-11"}\n\n',
        ]),
      );
    vi.stubGlobal('fetch', fetchMock);

    const ai = runInScope(() =>
      useOcrAi('scan-101', { capabilities: makeExternalAiCaps({ consent_policy_hash: 'hash-v1' }) }),
    );

    await ai.requestAssist({ action_key: 'clean_typos' });
    const firstAttempt = await ai.confirmConsentAndRun();
    expect(firstAttempt).toBe(false);
    expect(ai.consentModalOpen.value).toBe(true);
    expect(ai.consentPolicyHash.value).toBe('hash-v2');
    expect(ai.error.value).toBe('Consent policy changed.');

    const secondAttempt = await ai.confirmConsentAndRun();
    expect(secondAttempt).toBe(true);
    expect(ai.streamedText.value).toBe('Approved');

    const retriedBody = JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body)) as Record<string, unknown>;
    expect(retriedBody['ai_consent_policy_hash']).toBe('hash-v2');
  });

  it('preserves partial streamed text non-destructively when SSE stream is cancelled', async () => {
    const encoder = new TextEncoder();

    const fetchMock = vi.fn<typeof fetch>().mockImplementation((_input, init) => {
      const signal = init?.signal ?? undefined;
      let rejectPending: ((reason: unknown) => void) | null = null;
      const rejectAbort = (): void => {
        rejectPending?.(new DOMException('Cancelled', 'AbortError'));
      };
      signal?.addEventListener('abort', rejectAbort, { once: true });

      const stream = new ReadableStream<Uint8Array>({
        start(controller) {
          controller.enqueue(encoder.encode('event: delta\ndata: {"text":"Partial draft "}\n\n'));
        },
        pull() {
          if (signal?.aborted) {
            return Promise.reject(new DOMException('Cancelled', 'AbortError'));
          }
          return new Promise<void>((_, reject) => {
            rejectPending = reject;
          });
        },
        cancel() {
          signal?.removeEventListener('abort', rejectAbort);
          rejectAbort();
        },
      });

      return Promise.resolve(
        new Response(stream, {
          status: 200,
          headers: { 'Content-Type': 'text/event-stream' },
        }),
      );
    });
    vi.stubGlobal('fetch', fetchMock);

    const ai = runInScope(() =>
      useOcrAi('scan-101', {
        capabilities: makeExternalAiCaps({
          active_provider: 'ollama',
          privacy_profile: {
            provider_name: 'Ollama (Self-Hosted)',
            locality: 'self_hosted',
            requires_consent: false,
            endpoint_region: 'Local',
            privacy_policy_url: null,
          },
          consent_policy_hash: null,
        }),
      }),
    );

    const streamPromise = ai.requestAssist({ action_key: 'clean_typos' });
    await vi.waitFor(() => {
      expect(ai.streamedText.value).toBe('Partial draft ');
    });

    ai.cancelStream();
    const ok = await streamPromise;

    expect(ok).toBe(false);
    expect(ai.isStreaming.value).toBe(false);
    expect(ai.streamedText.value).toBe('Partial draft ');
    expect(ai.error.value).toBeNull();

    ai.resetStream();
    expect(ai.streamedText.value).toBe('');
  });
});
