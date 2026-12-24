import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick } from 'vue';
import type { EffectScope } from 'vue';
import { useOcrAi } from '../../composables/useOcrAi';
import { useOcrBatchInbox } from '../../composables/useOcrBatchInbox';
import { useOcrCanvas } from '../../composables/useOcrCanvas';
import { useOcrVoiceProofread } from '../../composables/useOcrVoiceProofread';
import type {
  AiCapabilities,
  AiCompareResultRow,
  CapabilitiesPayload,
  ExecutionTrace,
  ExportFormat,
  OcrBatchSummary,
  OcrExtractionItem,
  PipelineStageSnapshot,
  ScanResponse,
} from '../../types';
import {
  completePromptOnDevice,
  detectBrowserPromptAi,
  isBrowserPromptAiPresent,
} from '../../utils/browserPromptAi';
import {
  evaluateCameraQuality,
  selectSharpestFrame,
} from '../../utils/cameraQuality';
import { createOfflineQueue } from '../../utils/pwaOfflineQueue';
import OcrAiAssistPanel from '../OcrAiAssistPanel.vue';
import OcrDropzone from '../OcrDropzone.vue';
import OcrMobileCameraCapture from '../OcrMobileCameraCapture.vue';
import OcrPipelineInspector from '../OcrPipelineInspector.vue';
import OcrResultSplitView from '../OcrResultSplitView.vue';

const mountedWrappers: VueWrapper[] = [];
const activeScopes: EffectScope[] = [];

const originalLanguageModelDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'LanguageModel');
const originalAiDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'ai');
const originalIndexedDbDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'indexedDB');
const originalSpeechSynthesisDescriptor = Object.getOwnPropertyDescriptor(window, 'speechSynthesis');
const originalSpeechUtteranceDescriptor = Object.getOwnPropertyDescriptor(
  globalThis,
  'SpeechSynthesisUtterance',
);
const originalMediaDevicesDescriptor = Object.getOwnPropertyDescriptor(navigator, 'mediaDevices');

function track<T extends VueWrapper>(wrapper: T): T {
  mountedWrappers.push(wrapper);
  return wrapper;
}

function runInScope<T>(factory: () => T): T {
  const scope = effectScope();
  activeScopes.push(scope);
  const value = scope.run(factory);
  if (value === undefined) {
    throw new Error('effectScope failed to execute composable factory.');
  }
  return value;
}

function restoreGlobalProperty(
  target: object,
  key: string,
  descriptor: PropertyDescriptor | undefined,
): void {
  if (descriptor === undefined) {
    Reflect.deleteProperty(target, key);
  } else {
    Object.defineProperty(target, key, descriptor);
  }
}

function makeJsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

function makeImageData(
  width: number,
  height: number,
  pixelAt: (x: number, y: number) => [number, number, number],
): ImageData {
  const data = new Uint8ClampedArray(width * height * 4);
  for (let y = 0; y < height; y += 1) {
    for (let x = 0; x < width; x += 1) {
      const [r, g, b] = pixelAt(x, y);
      const offset = (y * width + x) * 4;
      data[offset] = r;
      data[offset + 1] = g;
      data[offset + 2] = b;
      data[offset + 3] = 255;
    }
  }
  return {
    data,
    width,
    height,
    colorSpace: 'srgb',
  };
}

function makeBatchFixture(): OcrBatchSummary {
  return {
    id: 'batch-v20-1',
    status: 'ready_for_review',
    total_files: 1,
    processed_files: 0,
    failed_files: 0,
    target_key: 'record',
    metadata: null,
  };
}

function makeExtractionFixture(
  overrides: Partial<OcrExtractionItem> = {},
): OcrExtractionItem {
  return {
    id: 'ext-v20-1',
    batch_id: 'batch-v20-1',
    document_id: 'doc-v20-1',
    template_id: null,
    target_key: 'record',
    status: 'draft',
    mapped_payload: { reference_code: 'REF-1001' },
    validation_errors: null,
    soft_warnings: null,
    reviewer_notes: null,
    locked_by_user_id: null,
    locked_at: null,
    version_lock: 1,
    committed_by_user_id: '101',
    approved_by_user_id: null,
    approved_at: null,
    original_filename: 'sample-record.png',
    average_confidence: 0.92,
    ...overrides,
  };
}

function makeAiCapabilities(overrides: Partial<AiCapabilities> = {}): AiCapabilities {
  return {
    enabled: true,
    active_provider: 'fake_alpha',
    allow_freeform_prompts: true,
    allow_image_context: false,
    pseudonymize_pii_default: false,
    privacy_profile: {
      provider_name: 'Alpha Sandbox AI',
      locality: 'external',
      requires_consent: true,
      endpoint_region: 'EU-Test',
      privacy_policy_url: 'https://example.test/privacy',
      pricing_hint: '$0.00',
    },
    consent_policy_hash: 'a'.repeat(64),
    actions: [
      {
        key: 'summarize',
        label: 'Summarize',
        default_scope: 'text_only',
        description: 'Summarize document text',
      },
    ],
    providers: ['fake_alpha', 'fake_beta', 'browser'],
    ...overrides,
  };
}

function makeCapabilitiesPayload(): CapabilitiesPayload {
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
      fixture: {
        available: true,
        locality: 'local_server',
        requires_consent: false,
        unavailable_reason: null,
      },
      browser_wasm: {
        available: true,
        locality: 'browser',
        requires_consent: false,
        unavailable_reason: null,
      },
    },
    installed_languages: ['eng'],
    profiles: ['fast_draft', 'balanced'],
    ai: makeAiCapabilities(),
    targets: [{ key: 'record', label: 'Generic Record', can_create: true }],
  };
}

class FakeSpeechSynthesisUtterance {
  text: string;
  rate = 1;
  pitch = 1;
  volume = 1;
  lang = '';
  onstart: (() => void) | null = null;
  onboundary: ((event: { name: string; charIndex: number }) => void) | null = null;
  onpause: (() => void) | null = null;
  onresume: (() => void) | null = null;
  onend: (() => void) | null = null;
  onerror: ((event: { error: string }) => void) | null = null;

  constructor(text: string) {
    this.text = text;
  }
}

afterEach(() => {
  while (mountedWrappers.length > 0) {
    mountedWrappers.pop()?.unmount();
  }
  while (activeScopes.length > 0) {
    activeScopes.pop()?.stop();
  }
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  vi.useRealTimers();
  restoreGlobalProperty(globalThis, 'LanguageModel', originalLanguageModelDescriptor);
  restoreGlobalProperty(globalThis, 'ai', originalAiDescriptor);
  restoreGlobalProperty(globalThis, 'indexedDB', originalIndexedDbDescriptor);
  restoreGlobalProperty(window, 'speechSynthesis', originalSpeechSynthesisDescriptor);
  restoreGlobalProperty(globalThis, 'SpeechSynthesisUtterance', originalSpeechUtteranceDescriptor);
  restoreGlobalProperty(navigator, 'mediaDevices', originalMediaDevicesDescriptor);
});

describe('browserPromptAi', () => {
  it('reports unsupported when no Prompt API surface exists', async () => {
    Reflect.deleteProperty(globalThis, 'LanguageModel');
    Reflect.deleteProperty(globalThis, 'ai');

    expect(isBrowserPromptAiPresent()).toBe(false);
    const descriptor = await detectBrowserPromptAi();
    expect(descriptor.supported).toBe(false);
    expect(descriptor.available).toBe(false);
    expect(descriptor.availability).toBe('unsupported');
    expect(descriptor.api_surface).toBe('none');

    await expect(completePromptOnDevice('Summarize this')).rejects.toThrow(/not available/i);
  });

  it('uses modern globalThis.LanguageModel and guarantees session.destroy()', async () => {
    const destroySpy = vi.fn();
    const promptSpy = vi.fn<(input: string, opts?: { signal?: AbortSignal }) => Promise<string>>(
      async () => 'Modern on-device response',
    );
    const createSpy = vi.fn(async () => ({
      prompt: promptSpy,
      destroy: destroySpy,
    }));

    Object.defineProperty(globalThis, 'LanguageModel', {
      configurable: true,
      writable: true,
      value: {
        availability: async () => 'available',
        create: createSpy,
      },
    });

    const descriptor = await detectBrowserPromptAi();
    expect(descriptor.available).toBe(true);
    expect(descriptor.api_surface).toBe('LanguageModel');

    const result = await completePromptOnDevice('Clean text', {
      systemPrompt: 'Be concise',
    });
    expect(result.api_surface).toBe('LanguageModel');
    expect(result.content).toBe('Modern on-device response');
    expect(createSpy).toHaveBeenCalledWith(
      expect.objectContaining({
        initialPrompts: [{ role: 'system', content: 'Be concise' }],
      }),
    );
    expect(destroySpy).toHaveBeenCalledTimes(1);
  });

  it('supports legacy globalThis.ai.languageModel and destroys session on error', async () => {
    const destroySpy = vi.fn();
    const createSpy = vi.fn(async () => ({
      prompt: async () => {
        throw new Error('Model failure');
      },
      destroy: destroySpy,
    }));

    Reflect.deleteProperty(globalThis, 'LanguageModel');
    Object.defineProperty(globalThis, 'ai', {
      configurable: true,
      writable: true,
      value: {
        languageModel: {
          capabilities: async () => ({ available: 'readily' }),
          create: createSpy,
        },
      },
    });

    const descriptor = await detectBrowserPromptAi();
    expect(descriptor.available).toBe(true);
    expect(descriptor.api_surface).toBe('ai.languageModel');

    await expect(
      completePromptOnDevice('Test prompt', { systemPrompt: 'System note' }),
    ).rejects.toThrow('Model failure');
    expect(createSpy).toHaveBeenCalledWith(
      expect.objectContaining({ systemPrompt: 'System note' }),
    );
    expect(destroySpy).toHaveBeenCalledTimes(1);
  });

  it('aborts cleanly before and during prompt execution and destroys session', async () => {
    const preAborted = new AbortController();
    preAborted.abort();
    await expect(
      completePromptOnDevice('Never runs', { signal: preAborted.signal }),
    ).rejects.toMatchObject({ name: 'AbortError' });

    const destroySpy = vi.fn();
    const controller = new AbortController();

    Object.defineProperty(globalThis, 'LanguageModel', {
      configurable: true,
      writable: true,
      value: {
        availability: async () => 'available',
        create: async () => ({
          prompt: async () => {
            controller.abort();
            return 'late output';
          },
          destroy: destroySpy,
        }),
      },
    });

    await expect(
      completePromptOnDevice('Abort mid-flight', { signal: controller.signal }),
    ).rejects.toMatchObject({ name: 'AbortError' });
    expect(destroySpy).toHaveBeenCalled();
  });
});

describe('cameraQuality', () => {
  it('distinguishes blurry vs sharp frames and detects glare and low light', () => {
    const blurry = makeImageData(24, 24, () => [128, 128, 128]);
    const sharp = makeImageData(24, 24, (x, y) => ((x + y) % 2 === 0 ? [0, 0, 0] : [255, 255, 255]));
    const glare = makeImageData(24, 24, (x) => (x < 6 ? [255, 255, 255] : [110, 110, 110]));
    const lowLight = makeImageData(24, 24, () => [18, 18, 18]);

    const blurryMetrics = evaluateCameraQuality(blurry);
    expect(blurryMetrics.is_blurry).toBe(true);
    expect(blurryMetrics.hints).toContain('blurry');
    expect(blurryMetrics.laplacian_variance).toBe(0);

    const sharpMetrics = evaluateCameraQuality(sharp);
    expect(sharpMetrics.is_blurry).toBe(false);
    expect(sharpMetrics.hints).toContain('sharp');
    expect(sharpMetrics.laplacian_variance).toBeGreaterThan(100);

    const glareMetrics = evaluateCameraQuality(glare);
    expect(glareMetrics.has_glare).toBe(true);
    expect(glareMetrics.hints).toContain('glare');
    expect(glareMetrics.glare_ratio).toBeGreaterThanOrEqual(0.08);

    const darkMetrics = evaluateCameraQuality(lowLight);
    expect(darkMetrics.mean_luminance).toBeLessThan(65);
    expect(darkMetrics.hints).toContain('low_light');
  });

  it('selects the sharpest frame from a 3-frame burst', () => {
    const blurry = makeImageData(20, 20, () => [120, 120, 120]);
    const sharpest = makeImageData(20, 20, (x, y) => ((x + y) % 2 === 0 ? [10, 10, 10] : [220, 220, 220]));
    const soft = makeImageData(20, 20, (x) => (x % 4 < 2 ? [100, 100, 100] : [140, 140, 140]));

    const selection = selectSharpestFrame([blurry, sharpest, soft]);
    expect(selection).not.toBeNull();
    expect(selection?.index).toBe(1);
    expect(selection?.allMetrics).toHaveLength(3);
    expect(selectSharpestFrame([])).toBeNull();
  });
});

describe('pwaOfflineQueue', () => {
  it('supports fallback store enqueue, list, remove, clear, and item/byte cap eviction', async () => {
    Object.defineProperty(globalThis, 'indexedDB', {
      configurable: true,
      writable: true,
      value: undefined,
    });
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-24T10:00:00Z'));

    const itemQueue = createOfflineQueue({ maxItems: 2, maxTotalBytes: 100 });
    expect(itemQueue.isUsingFallback()).toBe(true);

    const first = await itemQueue.enqueue({ id: 'q1', filename: 'a.png', blob: new Blob(['1234']) });
    vi.setSystemTime(new Date('2026-12-24T10:00:01Z'));
    await itemQueue.enqueue({ id: 'q2', filename: 'b.png', blob: new Blob(['1234']) });
    vi.setSystemTime(new Date('2026-12-24T10:00:02Z'));
    await itemQueue.enqueue({ id: 'q3', filename: 'c.png', blob: new Blob(['1234']) });

    const afterItemCap = await itemQueue.list();
    expect(afterItemCap.map((entry) => entry.id)).toEqual(['q2', 'q3']);
    expect(await itemQueue.get(first.id)).toBeNull();

    expect(await itemQueue.remove('q2')).toBe(true);
    expect(await itemQueue.remove('missing')).toBe(false);
    await itemQueue.clear();
    expect(await itemQueue.list()).toEqual([]);

    const byteQueue = createOfflineQueue({ maxItems: 10, maxTotalBytes: 10 });
    await byteQueue.enqueue({ id: 'b1', filename: '1.bin', blob: new Blob(['123456']) });
    vi.setSystemTime(new Date('2026-12-24T10:00:05Z'));
    await byteQueue.enqueue({ id: 'b2', filename: '2.bin', blob: new Blob(['123456']) });
    expect((await byteQueue.list()).map((entry) => entry.id)).toEqual(['b2']);
    await expect(
      byteQueue.enqueue({ id: 'too-big', filename: 'big.bin', blob: new Blob(['12345678901']) }),
    ).rejects.toThrow(RangeError);
  });

  it('handles partial failure and AbortSignal cancellation during flush', async () => {
    Object.defineProperty(globalThis, 'indexedDB', {
      configurable: true,
      writable: true,
      value: undefined,
    });
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-24T11:00:00Z'));

    const queue = createOfflineQueue({ maxItems: 5, maxTotalBytes: 1024 });
    await queue.enqueue({ id: 'f1', filename: '1.png', blob: new Blob(['a']) });
    vi.setSystemTime(new Date('2026-12-24T11:00:01Z'));
    await queue.enqueue({ id: 'f2', filename: '2.png', blob: new Blob(['b']) });
    vi.setSystemTime(new Date('2026-12-24T11:00:02Z'));
    await queue.enqueue({ id: 'f3', filename: '3.png', blob: new Blob(['c']) });

    const partial = await queue.flush(async (item) => {
      if (item.id === 'f2') {
        throw new Error('Network down');
      }
    });
    expect(partial.flushed_ids).toEqual(['f1', 'f3']);
    expect(partial.failed_ids).toEqual(['f2']);
    expect(partial.remaining_count).toBe(1);
    const failedEntry = await queue.get('f2');
    expect(failedEntry?.status).toBe('failed');
    expect(failedEntry?.last_error).toContain('Network down');

    vi.advanceTimersByTime(5000);

    const abortController = new AbortController();
    const abortedResult = await queue.flush(
      async () => {
        abortController.abort();
      },
      { signal: abortController.signal },
    );
    expect(abortedResult.flushed_ids).toEqual([]);
    expect((await queue.get('f2'))?.status).toBe('pending');
  });
});

describe('useOcrVoiceProofread', () => {
  it('falls back safely when speechSynthesis is unavailable', () => {
    Reflect.deleteProperty(window, 'speechSynthesis');
    Reflect.deleteProperty(globalThis, 'SpeechSynthesisUtterance');

    const voice = runInScope(() => useOcrVoiceProofread());
    expect(voice.isSupported.value).toBe(false);
    expect(voice.play(['Hello', 'world'])).toBe(false);
    expect(voice.error.value).toMatch(/not supported/i);
  });

  it('supports play, boundary highlighting, pause, resume, stop, rate clamping, and scope disposal', () => {
    const captured: { utterance: FakeSpeechSynthesisUtterance | null } = { utterance: null };
    const speakSpy = vi.fn((utterance: FakeSpeechSynthesisUtterance) => {
      captured.utterance = utterance;
    });
    const pauseSpy = vi.fn();
    const resumeSpy = vi.fn();
    const cancelSpy = vi.fn();

    Object.defineProperty(window, 'speechSynthesis', {
      configurable: true,
      writable: true,
      value: {
        speak: speakSpy,
        pause: pauseSpy,
        resume: resumeSpy,
        cancel: cancelSpy,
      },
    });
    Object.defineProperty(globalThis, 'SpeechSynthesisUtterance', {
      configurable: true,
      writable: true,
      value: FakeSpeechSynthesisUtterance,
    });

    const scope = effectScope();
    const voice = scope.run(() => useOcrVoiceProofread({ rate: 1.2 }));
    if (voice === undefined) {
      throw new Error('Failed to initialize useOcrVoiceProofread.');
    }

    expect(voice.isSupported.value).toBe(true);
    voice.setRate(0.1);
    expect(voice.rate.value).toBe(0.5);
    voice.setRate(4.2);
    expect(voice.rate.value).toBe(2.5);
    voice.setRate(Number.NaN);
    expect(voice.rate.value).toBe(1.0);

    expect(voice.play(['Alpha', 'Beta', 'Gamma'])).toBe(true);
    expect(voice.isSpeaking.value).toBe(true);
    expect(voice.activeWordIndex.value).toBe(0);
    expect(speakSpy).toHaveBeenCalledTimes(1);

    captured.utterance?.onboundary?.({ name: 'word', charIndex: 6 });
    expect(voice.activeWordIndex.value).toBe(1);

    voice.pause();
    expect(pauseSpy).toHaveBeenCalledTimes(1);
    expect(voice.isPaused.value).toBe(true);

    voice.resume();
    expect(resumeSpy).toHaveBeenCalledTimes(1);
    expect(voice.isPaused.value).toBe(false);

    voice.stop();
    expect(voice.isSpeaking.value).toBe(false);
    expect(voice.activeWordIndex.value).toBeNull();

    voice.play(['One', 'Two']);
    const cancelCallsBeforeDispose = cancelSpy.mock.calls.length;
    scope.stop();
    expect(cancelSpy.mock.calls.length).toBeGreaterThan(cancelCallsBeforeDispose);
  });
});

describe('useOcrCanvas stylus pointer tracking', () => {
  it('records clamped stylus pressure/tilt samples and resets pointer state', () => {
    const canvas = useOcrCanvas();

    const sample = canvas.recordPointerEvent({
      pointerType: 'pen',
      pressure: 0.72,
      tiltX: 15,
      tiltY: -10,
      clientX: 120,
      clientY: 240,
      timeStamp: 500,
    });

    expect(sample).toEqual({
      pressure: 0.72,
      pointer_type: 'pen',
      tilt_x: 15,
      tilt_y: -10,
      x: 120,
      y: 240,
      timestamp_ms: 500,
    });
    expect(canvas.isStylusActive.value).toBe(true);
    expect(canvas.pressure.value).toBe(0.72);
    expect(canvas.tiltX.value).toBe(15);
    expect(canvas.tiltY.value).toBe(-10);

    canvas.recordPointerEvent({
      pointerType: 'pen',
      pressure: 1.8,
      tiltX: -120,
      tiltY: 140,
      clientX: 10,
      clientY: 20,
    });
    expect(canvas.pressure.value).toBe(1);
    expect(canvas.tiltX.value).toBe(-90);
    expect(canvas.tiltY.value).toBe(90);

    canvas.resetPointerState();
    expect(canvas.isStylusActive.value).toBe(false);
    expect(canvas.pointerType.value).toBe('mouse');
    expect(canvas.pressure.value).toBe(0);
    expect(canvas.tiltX.value).toBe(0);
    expect(canvas.tiltY.value).toBe(0);
    expect(canvas.lastPointerSample.value).toBeNull();
  });
});

describe('useOcrBatchInbox four-eyes workflows', () => {
  it('calls request-approval, four-eyes/approve, and four-eyes/reject endpoints', async () => {
    const fetchMock = vi.fn<typeof fetch>()
      .mockResolvedValueOnce(
        makeJsonResponse(makeExtractionFixture({ status: 'pending_approval', version_lock: 2 })),
      )
      .mockResolvedValueOnce(
        makeJsonResponse(
          makeExtractionFixture({
            status: 'committed',
            version_lock: 3,
            approved_by_user_id: '202',
          }),
        ),
      )
      .mockResolvedValueOnce(
        makeJsonResponse(makeExtractionFixture({ status: 'rejected', version_lock: 4 })),
      );
    vi.stubGlobal('fetch', fetchMock);

    const inbox = runInScope(() =>
      useOcrBatchInbox('batch-v20-1', {
        autoStartHeartbeat: false,
        initialBatch: makeBatchFixture(),
        initialExtractions: [makeExtractionFixture()],
      }),
    );

    const requested = await inbox.requestApproval('ext-v20-1', 'Dual review requested');
    expect(requested?.status).toBe('pending_approval');
    expect(String(fetchMock.mock.calls[0]?.[0])).toBe('/ocr/extractions/ext-v20-1/request-approval');

    const approved = await inbox.approveFourEyes('ext-v20-1', 'Checked OK');
    expect(approved?.status).toBe('committed');
    expect(String(fetchMock.mock.calls[1]?.[0])).toBe('/ocr/extractions/ext-v20-1/four-eyes/approve');

    const rejected = await inbox.rejectFourEyes('ext-v20-1', 'Mismatch found');
    expect(rejected?.status).toBe('rejected');
    expect(String(fetchMock.mock.calls[2]?.[0])).toBe('/ocr/extractions/ext-v20-1/four-eyes/reject');
  });

  it('surfaces 403 self-approval error message and 409 optimistic lock conflict', async () => {
    const fetchMock = vi.fn<typeof fetch>()
      .mockResolvedValueOnce(
        makeJsonResponse(
          {
            code: 'four_eyes_self_approval_forbidden',
            message: 'Self-approval is forbidden under four-eyes dual control.',
          },
          403,
        ),
      )
      .mockResolvedValueOnce(
        makeJsonResponse(
          {
            code: 'optimistic_lock_conflict',
            message: 'Reload latest version first.',
            locked_by: 'reviewer-2',
            version_lock: 5,
          },
          409,
        ),
      );
    vi.stubGlobal('fetch', fetchMock);

    const inbox = runInScope(() =>
      useOcrBatchInbox('batch-v20-1', {
        autoStartHeartbeat: false,
        initialBatch: makeBatchFixture(),
        initialExtractions: [makeExtractionFixture({ status: 'pending_approval', version_lock: 2 })],
      }),
    );

    expect(await inbox.approveFourEyes('ext-v20-1')).toBeNull();
    expect(inbox.error.value).toContain('Self-approval is forbidden');

    expect(await inbox.rejectFourEyes('ext-v20-1', 'Stale')).toBeNull();
    expect(inbox.lockConflict.value?.locked_by).toBe('reviewer-2');
    expect(inbox.lockConflict.value?.current_version_lock).toBe(5);
  });

  it('routes 409 invalid_extraction_state to error/errorCode instead of lockConflict while optimistic_lock_conflict populates lockConflict', async () => {
    const fetchMock = vi.fn<typeof fetch>()
      .mockResolvedValueOnce(
        makeJsonResponse(
          {
            code: 'invalid_extraction_state',
            message: 'Only pending_approval extractions can be approved.',
          },
          409,
        ),
      )
      .mockResolvedValueOnce(
        makeJsonResponse(
          {
            code: 'optimistic_lock_conflict',
            message: 'Version conflict.',
            locked_by: 'reviewer-9',
            version_lock: 7,
          },
          409,
        ),
      );
    vi.stubGlobal('fetch', fetchMock);

    const inbox = runInScope(() =>
      useOcrBatchInbox('batch-v20-1', {
        autoStartHeartbeat: false,
        initialBatch: makeBatchFixture(),
        initialExtractions: [makeExtractionFixture({ status: 'draft', version_lock: 2 })],
      }),
    );

    expect(await inbox.approveFourEyes('ext-v20-1')).toBeNull();
    expect(inbox.errorCode.value).toBe('invalid_extraction_state');
    expect(inbox.error.value).toContain('Only pending_approval extractions can be approved.');
    expect(inbox.lockConflict.value).toBeNull();

    expect(await inbox.rejectFourEyes('ext-v20-1', 'Stale')).toBeNull();
    expect(inbox.errorCode.value).toBe('optimistic_lock_conflict');
    expect(inbox.error.value).toBeNull();
    expect(inbox.lockConflict.value?.locked_by).toBe('reviewer-9');
    expect(inbox.lockConflict.value?.current_version_lock).toBe(7);
  });
});

describe('useOcrAi compareProviders', () => {
  it('posts to /scans/{scan}/ai/compare and merges client_only browser fallback when LanguageModel is available', async () => {
    const destroySpy = vi.fn();
    Object.defineProperty(globalThis, 'LanguageModel', {
      configurable: true,
      writable: true,
      value: {
        availability: async () => 'available',
        create: async () => ({
          prompt: async () => 'On-device summary result',
          destroy: destroySpy,
        }),
      },
    });

    const serverRows: AiCompareResultRow[] = [
      {
        provider: 'fake_alpha',
        locality: 'external',
        content: 'Alpha cloud summary',
        input_tokens: 12,
        output_tokens: 8,
        latency_ms: 42,
        error: null,
        error_code: null,
        http_status: 200,
        status: 'completed',
        stripped_sensitive_fields: ['tax_ref'],
        consent_policy_hash: null,
      },
      {
        provider: 'browser',
        locality: 'browser',
        content: null,
        input_tokens: null,
        output_tokens: null,
        latency_ms: 0,
        error: 'Client only provider',
        error_code: 'browser_provider_client_only',
        http_status: 422,
        status: 'client_only',
        stripped_sensitive_fields: [],
        consent_policy_hash: null,
      },
    ];

    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(
      makeJsonResponse({ providers: ['fake_alpha', 'browser'], results: serverRows }),
    );
    vi.stubGlobal('fetch', fetchMock);

    const ai = runInScope(() =>
      useOcrAi('scan-cmp-1', {
        capabilities: makeAiCapabilities(),
        ocrText: 'Sample OCR body',
      }),
    );
    await ai.checkBrowserAi();
    expect(ai.browserAiAvailable.value).toBe(true);

    const rows = await ai.compareProviders(['fake_alpha', 'browser'], {
      prompt: 'Summarize',
    });

    expect(String(fetchMock.mock.calls[0]?.[0])).toBe('/ocr/scans/scan-cmp-1/ai/compare');
    expect(rows).toHaveLength(2);
    expect(rows[0]?.status).toBe('completed');
    expect(rows[0]?.content).toBe('Alpha cloud summary');
    expect(rows[1]?.status).toBe('completed');
    expect(rows[1]?.locality).toBe('browser');
    expect(rows[1]?.content).toBe('On-device summary result');
    expect(destroySpy).toHaveBeenCalledTimes(1);
  });
});

describe('OcrMobileCameraCapture', () => {
  it('shows unavailable alert, aria-live region, and file upload fallback when camera API is missing', async () => {
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      writable: true,
      value: undefined,
    });

    const wrapper = track(mount(OcrMobileCameraCapture));
    await flushPromises();

    expect(wrapper.find('[role="alert"]').exists()).toBe(true);
    expect(wrapper.find('[role="alert"]').text()).toContain('Live camera is unavailable');
    expect(wrapper.find('[aria-live="polite"]').exists()).toBe(true);

    const fileInput = wrapper.find('input[type="file"]');
    const sampleFile = new File(['png-bytes'], 'photo.png', { type: 'image/png' });
    Object.defineProperty(fileInput.element, 'files', {
      configurable: true,
      value: [sampleFile],
    });
    await fileInput.trigger('change');
    await flushPromises();

    const emitted = wrapper.emitted('captured');
    expect(emitted).toHaveLength(1);
    expect(emitted?.[0]?.[0]).toBe(sampleFile);
  });

  it('shows permission-denied alert and stops active stream tracks on unmount', async () => {
    const deniedMock = vi.fn().mockRejectedValueOnce(new DOMException('Denied', 'NotAllowedError'));
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      writable: true,
      value: { getUserMedia: deniedMock },
    });

    const deniedWrapper = track(mount(OcrMobileCameraCapture));
    await flushPromises();
    expect(deniedWrapper.find('[role="alert"]').text()).toContain('permission was denied');

    const stopSpy = vi.fn();
    const fakeStream = {
      getTracks: () => [{ stop: stopSpy }],
    };
    const activeMock = vi.fn().mockResolvedValueOnce(fakeStream);
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      writable: true,
      value: { getUserMedia: activeMock },
    });
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined);

    const activeWrapper = mount(OcrMobileCameraCapture);
    await flushPromises();
    activeWrapper.unmount();
    expect(stopSpy).toHaveBeenCalled();
  });
});

describe('OcrPipelineInspector', () => {
  const sampleTrace: ExecutionTrace = {
    engine: 'tesseract',
    driver: 'tesseract',
    data_locality: 'local_server',
    stage_timings_ms: {
      preprocess: 18,
      ocr: 120,
    },
    cache_hit: false,
    retry_count: 1,
  };

  const sampleSnapshots: PipelineStageSnapshot[] = [
    {
      stage: 'preprocess',
      label: 'Preprocess',
      duration_ms: 18,
      status: 'completed',
      summary: 'Deskewed by 0.8 degrees',
      metrics: { dpi: 300 },
    },
  ];

  it('stays hidden when debugEnabled is false even when debug slot is provided', () => {
    const wrapper = track(
      mount(OcrPipelineInspector, {
        props: { trace: sampleTrace, stageSnapshots: sampleSnapshots, debugEnabled: false },
        slots: { debug: '<div data-testid="debug-slot">Debug content</div>' },
      }),
    );
    expect(wrapper.find('section').exists()).toBe(false);
    expect(wrapper.find('[data-testid="debug-slot"]').exists()).toBe(false);
  });

  it('renders engine, locality, waterfall stages, and expandable snapshots when debugEnabled is true', async () => {
    const wrapper = track(
      mount(OcrPipelineInspector, {
        props: { trace: sampleTrace, stageSnapshots: sampleSnapshots, debugEnabled: true },
      }),
    );

    expect(wrapper.find('section').exists()).toBe(true);
    expect(wrapper.text()).toContain('tesseract');
    expect(wrapper.text()).toContain('Local Server');
    expect(wrapper.text()).toContain('Preprocess');
    expect(wrapper.text()).toContain('ocr');
    expect(wrapper.text()).toContain('120 ms');

    const toggleBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Show details'));
    expect(toggleBtn).toBeDefined();
    await toggleBtn?.trigger('click');
    await nextTick();
    expect(wrapper.text()).toContain('Deskewed by 0.8 degrees');
    expect(wrapper.text()).toContain('300');
  });
});

describe('OcrDropzone v2.0 opt-in props', () => {
  it('omits v2.0 controls when optional props are omitted', () => {
    const wrapper = track(
      mount(OcrDropzone, {
        props: { capabilities: makeCapabilitiesPayload() },
      }),
    );
    expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Scan from mobile');
  });

  it('renders zero-server-image toggle and emits create-handoff when opted in', async () => {
    const wrapper = track(
      mount(OcrDropzone, {
        props: {
          capabilities: makeCapabilitiesPayload(),
          zeroServerImageDefault: true,
          showQrHandoff: true,
        },
      }),
    );

    const checkbox = wrapper.find('input[type="checkbox"]');
    expect(checkbox.exists()).toBe(true);
    expect((checkbox.element as HTMLInputElement).checked).toBe(true);
    await checkbox.setValue(false);
    expect((checkbox.element as HTMLInputElement).checked).toBe(false);

    const handoffBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Scan from mobile'));
    expect(handoffBtn).toBeDefined();
    await handoffBtn?.trigger('click');
    expect(wrapper.emitted('create-handoff')).toHaveLength(1);
    expect(wrapper.emitted('qr-handoff')).toHaveLength(1);
  });
});

describe('OcrAiAssistPanel compare drawer', () => {
  it('opens compare drawer, runs comparison, displays per-row status and privacy badge, and applies result', async () => {
    const rows: AiCompareResultRow[] = [
      {
        provider: 'fake_alpha',
        locality: 'external',
        content: 'Alpha drafted summary',
        input_tokens: 10,
        output_tokens: 6,
        latency_ms: 35,
        error: null,
        error_code: null,
        http_status: 200,
        status: 'completed',
        stripped_sensitive_fields: ['tax_ref'],
        consent_policy_hash: null,
      },
      {
        provider: 'fake_beta',
        locality: 'external',
        content: null,
        input_tokens: null,
        output_tokens: null,
        latency_ms: 0,
        error: 'Consent needed for Beta',
        error_code: 'ai_consent_required',
        http_status: 428,
        status: 'consent_required',
        stripped_sensitive_fields: [],
        consent_policy_hash: 'b'.repeat(64),
      },
      {
        provider: 'browser',
        locality: 'browser',
        content: null,
        input_tokens: null,
        output_tokens: null,
        latency_ms: 0,
        error: 'Runs in browser only',
        error_code: 'browser_provider_client_only',
        http_status: 422,
        status: 'client_only',
        stripped_sensitive_fields: [],
        consent_policy_hash: null,
      },
    ];

    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(
      makeJsonResponse({ providers: ['fake_alpha', 'fake_beta', 'browser'], results: rows }),
    );
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = track(
      mount(OcrAiAssistPanel, {
        props: {
          scanId: 'scan-cmp-ui',
          ocrText: 'Sample text for comparison',
          capabilities: makeAiCapabilities(),
        },
      }),
    );

    const openBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Compare providers'));
    expect(openBtn).toBeDefined();
    await openBtn?.trigger('click');
    await nextTick();

    const runBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Run compare'));
    expect(runBtn).toBeDefined();
    await runBtn?.trigger('click');
    await flushPromises();

    expect(String(fetchMock.mock.calls[0]?.[0])).toBe('/ocr/scans/scan-cmp-ui/ai/compare');
    expect(wrapper.text()).toContain('Completed');
    expect(wrapper.text()).toContain('Consent required');
    expect(wrapper.text()).toContain('Client only');
    expect(wrapper.text()).toContain('Alpha drafted summary');
    expect(wrapper.text()).toContain('External AI');
    expect(wrapper.text()).toContain('Browser Only');
    expect(wrapper.text()).toContain('Stripped: tax_ref');

    const applyBtn = wrapper.find('button[aria-label="Apply fake_alpha"]');
    expect(applyBtn.exists()).toBe(true);
    await applyBtn.trigger('click');
    expect(wrapper.emitted('apply-text')?.[0]).toEqual(['Alpha drafted summary']);

    const consentRetryBtn = wrapper.find('button[aria-label="Review consent & retry — fake_beta"]');
    expect(consentRetryBtn.exists()).toBe(true);
    expect(consentRetryBtn.text()).toContain('Review consent & retry');
    expect(consentRetryBtn.attributes('disabled')).toBeUndefined();
    await consentRetryBtn.trigger('click');
    await nextTick();
    expect(document.body.querySelector('[role="dialog"]')).not.toBeNull();
  });

  it('disables compare trigger when prompt and action are both empty', async () => {
    const wrapper = track(
      mount(OcrAiAssistPanel, {
        props: {
          scanId: 'scan-cmp-empty',
          ocrText: 'Sample text for comparison',
          capabilities: makeAiCapabilities({ actions: [] }),
        },
      }),
    );

    const openBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Compare providers'));
    expect(openBtn).toBeDefined();
    await openBtn?.trigger('click');
    await nextTick();

    const runBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Run compare'));
    expect(runBtn).toBeDefined();
    expect(runBtn?.attributes('disabled')).toBeDefined();

    const promptArea = wrapper.find('textarea');
    await promptArea.setValue('Summarize briefly');
    await nextTick();
    expect(runBtn?.attributes('disabled')).toBeUndefined();
  });
});

describe('OcrResultSplitView default export formats', () => {
  it('exposes all 14 ExportFormat cases by default', async () => {
    const scan: ScanResponse = {
      scan_id: 'scan-export-1',
      status: 'completed',
      progress: { processed_pages: 1, total_pages: 1, percent: 100 },
      requires_password: false,
      original_filename: 'sample.png',
      preview_urls: {},
      redacted_preview_urls: {},
      pii_findings: [],
      result: {
        id: 'scan-export-1',
        text: 'Sample OCR text',
        markdown: null,
        average_confidence: 0.95,
        file_hash: '0'.repeat(64),
        pages: [],
        quality_report: {
          overall_score: 90,
          estimated_dpi: 300,
          skew_angle_degrees: 0,
          contrast_ratio: 10,
          lighting_variance: 0.1,
          blur_score: 100,
          ink_coverage_ratio: 0.1,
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
          stage_timings_ms: {},
          cache_hit: false,
          retry_count: 0,
        },
        duplicate_of: null,
        warnings: [],
      },
    };

    const expectedFormats: readonly ExportFormat[] = [
      'txt',
      'md',
      'json',
      'csv',
      'tsv',
      'xlsx',
      'pdf',
      'pdfa',
      'hocr',
      'alto',
      'page_xml',
      'vcf',
      'ics',
      'audit_pdf',
    ];

    const wrapper = track(mount(OcrResultSplitView, { props: { scan } }));
    const exportTrigger = wrapper.find('button[aria-haspopup="menu"]');
    expect(exportTrigger.exists()).toBe(true);

    await exportTrigger.trigger('click');
    await nextTick();
    expect(wrapper.findAll('[role="menuitem"]')).toHaveLength(14);
    await exportTrigger.trigger('click');
    await nextTick();

    for (let i = 0; i < expectedFormats.length; i += 1) {
      await exportTrigger.trigger('click');
      await nextTick();
      const menuItem = wrapper.findAll('[role="menuitem"]')[i];
      expect(menuItem).toBeDefined();
      await menuItem?.trigger('click');
      await nextTick();
    }

    expect(wrapper.emitted('export')).toEqual(expectedFormats.map((fmt) => [fmt]));
  });
});
