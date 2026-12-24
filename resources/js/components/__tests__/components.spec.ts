import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick } from 'vue';
import type { EffectScope } from 'vue';
import { useOcrMapper } from '../../composables/useOcrMapper';
import type {
  AiCapabilities,
  CapabilitiesPayload,
  DataLocality,
  OcrTargetSchema,
  OcrWord,
  PiiFinding,
  PrivacyProfile,
  ProvenanceEntry,
  RedactionBox,
  ScanResponse,
  TargetCommitResponse,
  TargetValidationResponse,
  TemplateMatchResult,
} from '../../types';
import {
  computeRedactedPixelRect,
  estimateInkHullRect,
  flattenCanvasWithoutExif,
} from '../../utils/canvasRedactor';
import { parseAiSseEvent, streamSsePost } from '../../utils/sseClient';
import OcrAiAssistPanel from '../OcrAiAssistPanel.vue';
import OcrAiConsentModal from '../OcrAiConsentModal.vue';
import OcrDropzone from '../OcrDropzone.vue';
import OcrPrivacyBadge from '../OcrPrivacyBadge.vue';
import OcrQuickFillButton from '../OcrQuickFillButton.vue';
import OcrResultSplitView from '../OcrResultSplitView.vue';
import OcrSourceViewer from '../OcrSourceViewer.vue';
import OcrTemplateMatchBanner from '../OcrTemplateMatchBanner.vue';

const mountedWrappers: VueWrapper[] = [];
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

function trackWrapper<T extends VueWrapper>(wrapper: T): T {
  mountedWrappers.push(wrapper);
  return wrapper;
}

function makePrivacyProfile(
  locality: DataLocality,
  overrides: Partial<PrivacyProfile> = {},
): PrivacyProfile {
  return {
    provider_name:
      locality === 'external'
        ? 'Mock External AI'
        : locality === 'self_hosted'
          ? 'Local Ollama'
          : 'Local Engine',
    locality,
    requires_consent: locality === 'external',
    endpoint_region: locality === 'external' ? 'EU-West' : 'On-device',
    privacy_policy_url: locality === 'external' ? 'https://example.test/privacy' : null,
    pricing_hint: locality === 'external' ? '$0.00' : null,
    ...overrides,
  };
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
      browser_wasm: {
        available: true,
        locality: 'browser',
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

function makeAiCapabilities(overrides: Partial<AiCapabilities> = {}): AiCapabilities {
  return {
    enabled: true,
    active_provider: 'fake',
    allow_freeform_prompts: true,
    allow_image_context: false,
    pseudonymize_pii_default: false,
    privacy_profile: makePrivacyProfile('external'),
    consent_policy_hash: 'abcdef1234567890abcdef1234567890',
    actions: [
      {
        key: 'clean_typos',
        label: 'Clean OCR typos',
        default_scope: 'text_only',
        description: 'Fix common character misreads.',
      },
    ],
    providers: ['fake'],
    ...overrides,
  };
}

function makeScanResponse(): ScanResponse {
  return {
    scan_id: 'scan-202',
    status: 'completed',
    progress: { processed_pages: 1, total_pages: 1, percent: 100 },
    requires_password: false,
    original_filename: 'unlocked.pdf',
    preview_urls: { '1': '/ocr/scans/scan-202/pages/1/preview' },
    redacted_preview_urls: {},
    pii_findings: [],
    result: {
      id: 'scan-202',
      text: 'Unlocked document content',
      markdown: null,
      average_confidence: 0.96,
      file_hash: 'def456',
      pages: [],
      quality_report: {
        overall_score: 94,
        estimated_dpi: 300,
        skew_angle_degrees: 0,
        contrast_ratio: 0.9,
        lighting_variance: 0.02,
        blur_score: 0.95,
        ink_coverage_ratio: 0.14,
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
        stage_timings_ms: { ocr: 3 },
        cache_hit: false,
        retry_count: 0,
      },
      duplicate_of: null,
      warnings: [],
    },
  };
}

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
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

function findCheckboxByLabel(wrapper: VueWrapper, labelText: string) {
  const label = wrapper.findAll('label').find((el) => el.text().includes(labelText));
  if (label === undefined) {
    throw new Error(`Label containing "${labelText}" not found`);
  }
  const forId = label.attributes('for');
  if (forId === undefined || forId === '') {
    throw new Error(`Label "${labelText}" is missing a "for" attribute`);
  }
  return wrapper.find<HTMLInputElement>(`#${forId}`);
}

function findBodyCheckboxByLabel(labelText: string): HTMLInputElement {
  const label = Array.from(document.body.querySelectorAll('label')).find((el) =>
    el.textContent?.includes(labelText),
  );
  if (label === undefined) {
    throw new Error(`Label containing "${labelText}" not found in document.body`);
  }
  const forId = label.getAttribute('for');
  if (forId === null || forId === '') {
    throw new Error(`Label "${labelText}" is missing a "for" attribute`);
  }
  const input = document.body.querySelector<HTMLInputElement>(`#${CSS.escape(forId)}`);
  if (input === null) {
    throw new Error(`Checkbox "#${forId}" not found in document.body`);
  }
  return input;
}

afterEach(() => {
  while (mountedWrappers.length > 0) {
    mountedWrappers.pop()?.unmount();
  }
  while (activeScopes.length > 0) {
    activeScopes.pop()?.stop();
  }
  document.body.innerHTML = '';
  document.body.style.overflow = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('OcrPrivacyBadge', () => {
  it.each<[DataLocality, string, string, string]>([
    ['browser', 'Browser Only', 'ocr-locality-browser', 'false'],
    ['local_server', 'Local Server', 'ocr-locality-local-server', 'false'],
    ['self_hosted', 'Self-Hosted AI', 'ocr-locality-self-hosted', 'false'],
    ['external', 'External AI', 'ocr-locality-external', 'true'],
  ])(
    'renders locality cue for %s',
    (locality, expectedLabel, expectedClass, expectedConsent) => {
      const profile = makePrivacyProfile(locality);
      const wrapper = trackWrapper(
        mount(OcrPrivacyBadge, {
          props: { privacyProfile: profile },
        }),
      );

      expect(wrapper.attributes('role')).toBeUndefined();
      expect(wrapper.attributes('aria-label')).toBeUndefined();
      expect(wrapper.attributes('data-locality')).toBe(locality);
      expect(wrapper.attributes('data-requires-consent')).toBe(expectedConsent);
      expect(wrapper.classes()).toContain(expectedClass);
      expect(wrapper.find('.ocr-privacy-label').text()).toBe(expectedLabel);

      if (locality === 'external') {
        expect(wrapper.text()).toContain('Consent Required');
        expect(wrapper.attributes('title')).toContain('Mock External AI');
        expect(wrapper.attributes('title')).toContain('EU-West');
      } else {
        expect(wrapper.find('.ocr-privacy-consent-hint').exists()).toBe(false);
      }
    },
  );

  it('falls back to driverLocality when privacyProfile is null and keeps screen-reader consent text in compact mode', () => {
    const defaultNull = trackWrapper(
      mount(OcrPrivacyBadge, {
        props: { privacyProfile: null },
      }),
    );
    expect(defaultNull.attributes('data-locality')).toBe('local_server');
    expect(defaultNull.attributes('aria-label')).toBeUndefined();
    expect(defaultNull.find('.ocr-privacy-label').text()).toBe('Local Server');

    const browserFallback = trackWrapper(
      mount(OcrPrivacyBadge, {
        props: { privacyProfile: null, driverLocality: 'browser' },
      }),
    );
    expect(browserFallback.attributes('data-locality')).toBe('browser');
    expect(browserFallback.attributes('aria-label')).toBeUndefined();
    expect(browserFallback.find('.ocr-privacy-label').text()).toBe('Browser Only');

    const compactExternal = trackWrapper(
      mount(OcrPrivacyBadge, {
        props: { privacyProfile: makePrivacyProfile('external'), compact: true },
      }),
    );
    expect(compactExternal.attributes('aria-label')).toBeUndefined();
    expect(compactExternal.find('.ocr-privacy-consent-hint').exists()).toBe(false);
    expect(compactExternal.find('.ocr-sr-only').exists()).toBe(true);
    expect(compactExternal.find('.ocr-sr-only').text().trim()).toBe('(Consent Required)');
  });
});

describe('OcrAiConsentModal', () => {
  const samplePii: PiiFinding[] = Array.from({ length: 10 }, (_, idx) => ({
    type: 'email',
    match_preview: `u${idx}***@example.test`,
    start_offset: idx * 20,
    end_offset: idx * 20 + 18,
    page: 1,
    bbox: null,
    confidence: 0.99,
  }));

  it('gates Confirm on an unchecked-by-default checkbox, emits pseudonymize toggle, and resets on reopen', async () => {
    const wrapper = trackWrapper(
      mount(OcrAiConsentModal, {
        props: {
          open: true,
          privacyProfile: makePrivacyProfile('external'),
          consentPolicyHash: 'abcdef1234567890abcdef1234567890',
          piiFindings: samplePii,
          payloadPreview: 'Sample text to review before sending',
          estimatedTokens: 128,
          estimatedCost: '$0.002',
          strippedSensitiveFields: ['tax_ref'],
          pseudonymizePii: false,
        },
        attachTo: document.body,
      }),
    );
    await nextTick();

    const dialog = document.body.querySelector('[role="dialog"]');
    expect(dialog).not.toBeNull();

    const confirmBtn = Array.from(document.body.querySelectorAll('button')).find((btn) =>
      btn.textContent?.includes('Confirm & Send'),
    );
    expect(confirmBtn).toBeDefined();
    expect(confirmBtn?.disabled).toBe(true);

    // Clicking disabled Confirm emits nothing
    confirmBtn?.click();
    await nextTick();
    expect(wrapper.emitted('confirm')).toBeUndefined();

    // PII warning renders masked previews with overflow badge
    const alert = document.body.querySelector('[role="alert"]');
    expect(alert).not.toBeNull();
    expect(alert?.textContent).toContain('10 items');
    expect(alert?.textContent).toContain('u0***@example.test');
    expect(alert?.textContent).toContain('+2 more');
    expect(dialog?.textContent).toContain('tax_ref');

    // Toggle pseudonymize + check confirmation checkbox
    const pseudoCheckbox = findBodyCheckboxByLabel('Pseudonymize detected personal data');
    const consentCheckbox = findBodyCheckboxByLabel('I understand and consent');
    pseudoCheckbox.checked = true;
    pseudoCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
    consentCheckbox.checked = true;
    consentCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
    await nextTick();

    expect(confirmBtn?.disabled).toBe(false);
    confirmBtn?.click();
    await nextTick();
    expect(wrapper.emitted('confirm')).toEqual([[{ pseudonymizePii: true }]]);

    // Closing and reopening resets confirmation checkbox to unchecked
    await wrapper.setProps({ open: false });
    await nextTick();
    expect(document.body.querySelector('[role="dialog"]')).toBeNull();

    await wrapper.setProps({ open: true });
    await nextTick();

    const reopenedCheckbox = findBodyCheckboxByLabel('I understand and consent');
    expect(reopenedCheckbox.checked).toBe(false);
    const reopenedConfirm = Array.from(document.body.querySelectorAll('button')).find((btn) =>
      btn.textContent?.includes('Confirm & Send'),
    );
    expect(reopenedConfirm?.disabled).toBe(true);
  });

  it('expands Payload Inspector, emits open-redaction, cancels on Escape/backdrop, and rejects unsafe policy URLs', async () => {
    const wrapper = trackWrapper(
      mount(OcrAiConsentModal, {
        props: {
          open: true,
          privacyProfile: makePrivacyProfile('external', {
            privacy_policy_url: 'javascript:alert(1)',
          }),
          payloadPreview: 'Inspectable payload text',
          estimatedTokens: 64,
          estimatedCost: '$0.001',
        },
        attachTo: document.body,
      }),
    );
    await nextTick();

    const dialog = document.body.querySelector('[role="dialog"]');
    expect(dialog).not.toBeNull();
    expect(dialog?.querySelector('a[href]')).toBeNull();

    const inspectorBtn = dialog?.querySelector<HTMLButtonElement>('.ocr-consent-inspector-toggle');
    expect(inspectorBtn?.getAttribute('aria-expanded')).toBe('false');
    inspectorBtn?.click();
    await nextTick();
    expect(inspectorBtn?.getAttribute('aria-expanded')).toBe('true');
    expect(dialog?.textContent).toContain('Inspectable payload text');
    expect(dialog?.textContent).toContain('64');
    expect(dialog?.textContent).toContain('$0.001');

    // Escape closes modal
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await nextTick();
    expect(wrapper.emitted('cancel')).toHaveLength(1);

    // Backdrop click emits cancel, inner panel click does not
    const backdrop = document.body.querySelector<HTMLElement>('.ocr-modal-backdrop');
    dialog?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await nextTick();
    expect(wrapper.emitted('cancel')).toHaveLength(1);

    backdrop?.dispatchEvent(new MouseEvent('click', { bubbles: false }));
    await nextTick();
    expect(wrapper.emitted('cancel')).toHaveLength(2);

    // Safe https URL renders link
    await wrapper.setProps({
      privacyProfile: makePrivacyProfile('external', {
        privacy_policy_url: 'https://example.test/privacy',
      }),
    });
    await nextTick();
    const link = document.body.querySelector('a[href="https://example.test/privacy"]');
    expect(link?.getAttribute('rel')).toBe('noopener noreferrer');

    const redactBtn = Array.from(document.body.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Redact First'),
    );
    redactBtn?.click();
    await nextTick();
    expect(wrapper.emitted('open-redaction')).toHaveLength(1);
  });

  it('traps Shift+Tab immediately after opening by wrapping focus to the last focusable element', async () => {
    trackWrapper(
      mount(OcrAiConsentModal, {
        props: {
          open: true,
          privacyProfile: makePrivacyProfile('external'),
        },
        attachTo: document.body,
      }),
    );
    await nextTick();

    const dialog = document.body.querySelector<HTMLElement>('[role="dialog"]');
    expect(dialog).not.toBeNull();
    expect(document.activeElement).toBe(dialog);

    const focusables = Array.from(
      dialog?.querySelectorAll<HTMLElement>(
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
      ) ?? [],
    ).filter((el) => !el.hasAttribute('hidden') && el.getAttribute('aria-hidden') !== 'true');
    const lastFocusable = focusables[focusables.length - 1];
    expect(lastFocusable).toBeDefined();

    const shiftTab = new KeyboardEvent('keydown', {
      key: 'Tab',
      shiftKey: true,
      bubbles: true,
      cancelable: true,
    });
    document.dispatchEvent(shiftTab);
    await nextTick();

    expect(shiftTab.defaultPrevented).toBe(true);
    expect(dialog?.contains(document.activeElement)).toBe(true);
    expect(document.activeElement).toBe(lastFocusable);
    expect(lastFocusable?.textContent?.trim()).toBe('Cancel');
  });
});

describe('OcrAiAssistPanel', () => {
  it('stays completely hidden when AI is disabled or null without fetching', () => {
    const fetchMock = vi.fn<typeof fetch>();
    vi.stubGlobal('fetch', fetchMock);

    const disabledWrapper = trackWrapper(
      mount(OcrAiAssistPanel, {
        props: {
          scanId: 'scan-1',
          capabilities: makeAiCapabilities({ enabled: false, active_provider: null, privacy_profile: null }),
        },
        global: { stubs: { Teleport: true } },
      }),
    );
    expect(disabledWrapper.find('section').exists()).toBe(false);

    const nullWrapper = trackWrapper(
      mount(OcrAiAssistPanel, {
        props: {
          scanId: 'scan-1',
          capabilities: null,
        },
        global: { stubs: { Teleport: true } },
      }),
    );
    expect(nullWrapper.find('section').exists()).toBe(false);
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('renders when enabled, enforces consent modal before SSE streaming, shows grounding, and emits apply-text', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(
      sseResponse([
        'event: delta\ndata: {"text":"Clean text"}\n\n',
        'event: grounding\ndata: {"fields":{"ref":{"grounded":true,"matched_word_confidence":0.98},"note":{"grounded":false,"badge":"unverified"}}}\n\n',
        'event: done\ndata: {"content":"Clean text","structured_data":null,"input_tokens":20,"output_tokens":5,"audit_log_id":"aud-1"}\n\n',
      ]),
    );
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = trackWrapper(
      mount(OcrAiAssistPanel, {
        props: {
          scanId: 'scan-1',
          ocrText: 'Contact alice@example.test',
          capabilities: makeAiCapabilities(),
        },
        global: { stubs: { Teleport: true } },
      }),
    );

    expect(wrapper.find('section').exists()).toBe(true);
    expect(wrapper.text()).toContain('AI Assist');
    expect(wrapper.find('option[value="image_and_text"]').attributes('disabled')).toBeDefined();

    // Clicking action opens consent modal without hitting fetch
    const actionBtn = wrapper
      .findAll('button')
      .find((btn) => btn.text().includes('Clean OCR typos'));
    await actionBtn?.trigger('click');
    await nextTick();

    expect(fetchMock).not.toHaveBeenCalled();
    expect(wrapper.find('[role="dialog"]').exists()).toBe(true);

    // Check consent and confirm
    await findCheckboxByLabel(wrapper, 'I understand and consent').setValue(true);
    const confirmBtn = wrapper
      .findAll('button')
      .find((btn) => btn.text().includes('Confirm & Send'));
    await confirmBtn?.trigger('click');
    await flushPromises();

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(wrapper.find('.ocr-ai-stream-pre').text()).toBe('Clean text');
    expect(wrapper.text()).toContain('verified 98%');
    expect(wrapper.text()).toContain('unverified');

    const applyBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Apply Text'));
    await applyBtn?.trigger('click');
    expect(wrapper.emitted('apply-text')).toEqual([['Clean text']]);
  });

  it('streams directly without consent modal for self_hosted providers and hides freeform form when disabled', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(
      sseResponse([
        'event: delta\ndata: {"text":"Local result"}\n\n',
        'event: done\ndata: {"content":"Local result","structured_data":null,"input_tokens":10,"output_tokens":4,"audit_log_id":null}\n\n',
      ]),
    );
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = trackWrapper(
      mount(OcrAiAssistPanel, {
        props: {
          scanId: 'scan-1',
          capabilities: makeAiCapabilities({
            active_provider: 'ollama',
            allow_freeform_prompts: false,
            privacy_profile: makePrivacyProfile('self_hosted'),
            consent_policy_hash: null,
          }),
        },
        global: { stubs: { Teleport: true } },
      }),
    );

    expect(wrapper.find('textarea').exists()).toBe(false);
    const actionBtn = wrapper
      .findAll('button')
      .find((btn) => btn.text().includes('Clean OCR typos'));
    await actionBtn?.trigger('click');
    await flushPromises();

    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(wrapper.find('.ocr-ai-stream-pre').text()).toBe('Local result');
  });
});

describe('OcrDropzone', () => {
  it('disables unavailable drivers and renders accessible reason hints', async () => {
    const wrapper = trackWrapper(
      mount(OcrDropzone, {
        props: {
          capabilities: makeCapabilities(),
        },
      }),
    );
    await nextTick();

    const tesseractOption = wrapper.find('option[value="tesseract"]');
    expect(tesseractOption.attributes('disabled')).toBeDefined();
    expect(tesseractOption.text()).toContain('(Unavailable)');
    expect(tesseractOption.attributes('title')).toBe("Binary 'tesseract' not found in PATH");

    const fixtureOption = wrapper.find('option[value="fixture"]');
    expect(fixtureOption.attributes('disabled')).toBeUndefined();
    expect(wrapper.find('.ocr-dropzone-hints').text()).toContain(
      "Binary 'tesseract' not found in PATH",
    );
    expect(wrapper.find<HTMLSelectElement>('select').element.value).toBe('fixture');
  });

  it('falls back to the first available driver when capabilities.default_driver is unavailable', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(jsonResponse(makeScanResponse(), 200));
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = trackWrapper(
      mount(OcrDropzone, {
        props: {
          capabilities: makeCapabilities({
            default_driver: 'tesseract',
          }),
        },
      }),
    );
    await nextTick();

    const select = wrapper.find<HTMLSelectElement>('select');
    expect(select.element.value).toBe('fixture');
    expect(wrapper.find('option[value="tesseract"]').attributes('disabled')).toBeDefined();

    const fileInput = wrapper.find('input[type="file"]');
    Object.defineProperty(fileInput.element, 'files', {
      value: [new File(['png-data'], 'sample.png', { type: 'image/png' })],
      configurable: true,
    });
    await fileInput.trigger('change');
    await flushPromises();

    expect(fetchMock).toHaveBeenCalledTimes(1);
    const body = fetchMock.mock.calls[0]?.[1]?.body;
    expect(body).toBeInstanceOf(FormData);
    if (body instanceof FormData) {
      expect(body.get('driver')).toBe('fixture');
    }
  });

  it('falls back after async capabilities fetch when default_driver is unavailable', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(
      jsonResponse(
        makeCapabilities({
          default_driver: 'tesseract',
        }),
        200,
      ),
    );
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = trackWrapper(mount(OcrDropzone));
    await flushPromises();

    expect(wrapper.find<HTMLSelectElement>('select').element.value).toBe('fixture');
    expect(wrapper.find('option[value="tesseract"]').attributes('disabled')).toBeDefined();
  });

  it('emits the exact server scan_id on password-required (HTTP 422 pdf_password_required)', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(
      jsonResponse(
        {
          code: 'pdf_password_required',
          message: 'This PDF is password protected.',
          scan_id: 'scan-server-422-exact',
        },
        422,
      ),
    );
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = trackWrapper(
      mount(OcrDropzone, {
        props: {
          capabilities: makeCapabilities(),
        },
      }),
    );
    await nextTick();

    const fileInput = wrapper.find('input[type="file"]');
    Object.defineProperty(fileInput.element, 'files', {
      value: [new File(['%PDF-encrypted'], 'secret.pdf', { type: 'application/pdf' })],
      configurable: true,
    });
    await fileInput.trigger('change');
    await flushPromises();

    expect(wrapper.emitted('password-required')).toEqual([['scan-server-422-exact']]);
  });

  it('prompts inline on pdf_password_required, clears password after submit, and hides prompt on unlock', async () => {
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
      .mockResolvedValueOnce(
        jsonResponse(
          {
            code: 'pdf_password_required',
            message: 'Incorrect password.',
            scan_id: 'scan-locked',
          },
          422,
        ),
      )
      .mockResolvedValueOnce(jsonResponse(completed, 200));
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = trackWrapper(
      mount(OcrDropzone, {
        props: {
          capabilities: makeCapabilities(),
        },
      }),
    );
    await nextTick();

    const pdfFile = new File(['%PDF-encrypted'], 'protected.pdf', { type: 'application/pdf' });
    const fileInput = wrapper.find('input[type="file"]');
    Object.defineProperty(fileInput.element, 'files', {
      value: [pdfFile],
      configurable: true,
    });
    await fileInput.trigger('change');
    await flushPromises();

    expect(wrapper.emitted('password-required')).toEqual([['scan-locked']]);
    const passwordInput = wrapper.find<HTMLInputElement>('input[type="password"]');
    expect(passwordInput.exists()).toBe(true);
    expect(passwordInput.attributes('autocomplete')).toBe('off');

    // Wrong password attempt: re-mounted prompt must be empty (secret cleared)
    await passwordInput.setValue('wrong-secret');
    await wrapper.find('.ocr-dropzone-password').trigger('submit');
    await flushPromises();

    const wrongRetryBody = fetchMock.mock.calls[1]?.[1]?.body;
    expect(wrongRetryBody).toBeInstanceOf(FormData);
    if (wrongRetryBody instanceof FormData) {
      expect(wrongRetryBody.get('pdf_password')).toBe('wrong-secret');
    }

    const repromptInput = wrapper.find<HTMLInputElement>('input[type="password"]');
    expect(repromptInput.exists()).toBe(true);
    expect(repromptInput.element.value).toBe('');

    // Valid password unlocks PDF and hides the inline prompt
    await repromptInput.setValue('unlock-me');
    await wrapper.find('.ocr-dropzone-password').trigger('submit');
    await flushPromises();

    const retryBody = fetchMock.mock.calls[2]?.[1]?.body;
    expect(retryBody).toBeInstanceOf(FormData);
    if (retryBody instanceof FormData) {
      expect(retryBody.get('pdf_password')).toBe('unlock-me');
    }

    expect(wrapper.find('input[type="password"]').exists()).toBe(false);
    expect(wrapper.emitted('scanned')).toEqual([[completed]]);
  });

  it('shows progress with Cancel during scan and displays alert on failure', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(
      jsonResponse({ message: 'Server failed' }, 500),
    );
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = trackWrapper(
      mount(OcrDropzone, {
        props: {
          capabilities: makeCapabilities(),
        },
      }),
    );
    await nextTick();

    const fileInput = wrapper.find('input[type="file"]');
    Object.defineProperty(fileInput.element, 'files', {
      value: [new File(['bad'], 'broken.png', { type: 'image/png' })],
      configurable: true,
    });
    await fileInput.trigger('change');
    await flushPromises();

    expect(wrapper.find('[role="alert"]').text()).toContain('Server failed');
    expect(wrapper.emitted('error')).toEqual([['Server failed']]);
  });
});

describe('OcrTemplateMatchBanner', () => {
  const autoMatch: TemplateMatchResult = {
    decision: 'auto_applied',
    applied_template_id: 'tpl-1',
    applied_template_name: 'Acme Standard Layout',
    score: 0.93,
    shift: { dx: 0.012, dy: -0.008, sx: 1, sy: 1 },
    candidates: [
      {
        template_id: 'tpl-1',
        name: 'Acme Standard Layout',
        score: 0.93,
        text_score: 0.96,
        layout_score: 0.91,
        visual_score: 0.88,
        structure_score: 1,
        matched_anchors: ['ACME SUPPLIES'],
        failed_anchors: [],
        negative_anchor_triggered: false,
      },
    ],
  };

  it('renders auto_applied state with score, shift vector, and clear-template emit', async () => {
    const wrapper = trackWrapper(
      mount(OcrTemplateMatchBanner, {
        props: { match: autoMatch },
      }),
    );

    expect(wrapper.attributes('data-decision')).toBe('auto_applied');
    expect(wrapper.classes()).toContain('ocr-match-banner-applied');
    expect(wrapper.text()).toContain('Template auto-applied: Acme Standard Layout');
    expect(wrapper.text()).toContain('93% match');
    expect(wrapper.text()).toContain('dx +0.012, dy -0.008');

    const clearBtn = wrapper
      .findAll('button')
      .find((btn) => btn.text().includes('Clear Template'));
    await clearBtn?.trigger('click');
    expect(wrapper.emitted('clear-template')).toHaveLength(1);
  });

  it('renders suggested state with Apply action and expandable score breakdown', async () => {
    const suggested: TemplateMatchResult = {
      decision: 'suggested',
      applied_template_id: null,
      applied_template_name: null,
      score: 0.74,
      shift: null,
      candidates: [
        {
          template_id: 'tpl-2',
          name: 'Utility Statement',
          score: 0.74,
          text_score: 0.8,
          layout_score: 0.72,
          visual_score: 0.65,
          structure_score: 0.9,
          matched_anchors: ['Account Number'],
          failed_anchors: ['Meter Reading'],
          negative_anchor_triggered: true,
        },
      ],
    };

    const wrapper = trackWrapper(
      mount(OcrTemplateMatchBanner, {
        props: { match: suggested },
      }),
    );

    expect(wrapper.attributes('data-decision')).toBe('suggested');
    expect(wrapper.classes()).toContain('ocr-severity-warning');
    expect(wrapper.text()).toContain('Suggested template: Utility Statement');
    expect(wrapper.text()).toContain('74% match');

    const detailsBtn = wrapper
      .findAll('button')
      .find((btn) => btn.text().includes('Score details'));
    expect(detailsBtn?.attributes('aria-expanded')).toBe('false');
    await detailsBtn?.trigger('click');

    expect(detailsBtn?.attributes('aria-expanded')).toBe('true');
    expect(wrapper.text()).toContain('80%');
    expect(wrapper.text()).toContain('Account Number');
    expect(wrapper.text()).toContain('Meter Reading');
    expect(wrapper.text()).toContain('Negative anchor triggered');

    const applyBtn = wrapper.findAll('button').find((btn) => btn.text() === 'Apply');
    await applyBtn?.trigger('click');
    expect(wrapper.emitted('change-template')).toEqual([['tpl-2']]);
  });

  it('renders none state when match is null or decision is none', () => {
    const wrapper = trackWrapper(
      mount(OcrTemplateMatchBanner, {
        props: { match: null },
      }),
    );

    expect(wrapper.attributes('data-decision')).toBe('none');
    expect(wrapper.classes()).toContain('ocr-panel-muted');
    expect(wrapper.text()).toContain('No template matched');
    expect(wrapper.find('.ocr-match-score').exists()).toBe(false);
    expect(wrapper.findAll('button').some((b) => b.text().includes('Clear Template'))).toBe(false);
  });
});

describe('OcrSourceViewer', () => {
  it('highlights provenance bbox with confidence pill bands and resets image failure on URL change', async () => {
    const provenance: Record<string, ProvenanceEntry> = {
      high_field: {
        page: 2,
        bbox: { x: 0.1, y: 0.2, w: 0.3, h: 0.05 },
        raw_text: 'REF-2026-001',
        confidence: 0.94,
        source: 'template',
        template_version: 1,
      },
      medium_field: {
        page: 1,
        bbox: { x: 0.2, y: 0.3, w: 0.001, h: 0.002 },
        raw_text: 'EST-72',
        confidence: 0.72,
        source: 'ocr',
        template_version: null,
      },
      low_field: {
        page: 1,
        bbox: null,
        raw_text: 'BLURRY',
        confidence: 0.42,
        source: 'manual',
        template_version: null,
      },
    };

    const wrapper = trackWrapper(
      mount(OcrSourceViewer, {
        props: {
          previewUrl: '/ocr/scans/s1/pages/2/preview',
          provenance,
          activeField: 'high_field',
        },
      }),
    );

    expect(wrapper.text()).toContain('Page 2');
    expect(wrapper.text()).toContain('94%');
    expect(wrapper.text()).toContain('Template');
    expect(wrapper.text()).toContain('REF-2026-001');
    expect(wrapper.find('.ocr-confidence-high').exists()).toBe(true);

    const highlight = wrapper.find('.ocr-source-highlight');
    expect(highlight.exists()).toBe(true);
    expect(highlight.attributes('style')).toContain('left: 10%');
    expect(highlight.attributes('style')).toContain('top: 20%');
    expect(highlight.attributes('style')).toContain('width: 30%');
    expect(highlight.attributes('style')).toContain('height: 5%');
    expect(wrapper.find('[aria-live="polite"]').text()).toContain('Highlighting high_field on page 2, confidence 94%.');

    // Medium confidence enforces minimum 0.5% highlight dimensions
    await wrapper.setProps({ activeField: 'medium_field' });
    expect(wrapper.find('.ocr-confidence-medium').text()).toBe('72%');
    expect(wrapper.find('.ocr-source-highlight').attributes('style')).toContain('width: 0.5%');
    expect(wrapper.find('.ocr-source-highlight').attributes('style')).toContain('height: 0.5%');

    // Low confidence without bbox hides overlay and displays note
    await wrapper.setProps({ activeField: 'low_field' });
    expect(wrapper.find('.ocr-confidence-low').text()).toBe('42%');
    expect(wrapper.find('.ocr-source-highlight').exists()).toBe(false);
    expect(wrapper.text()).toContain('Recorded without bounding box coordinates (Manual).');

    // Image error triggers fallback with coords; changing previewUrl resets error state
    await wrapper.setProps({ activeField: 'high_field' });
    await wrapper.find('img').trigger('error');
    expect(wrapper.find('.ocr-source-empty').exists()).toBe(true);
    expect(wrapper.find('.ocr-source-empty-coords').text()).toContain('x: 0.100');

    await wrapper.setProps({ previewUrl: '/ocr/scans/s1/pages/2/preview?v=2' });
    expect(wrapper.find('img').exists()).toBe(true);
    expect(wrapper.find('.ocr-source-empty').exists()).toBe(false);

    // Missing provenance entry displays helpful notice
    await wrapper.setProps({ activeField: 'unknown_field' });
    expect(wrapper.text()).toContain('No source region recorded for this field.');
  });
});

function makeSolidImageData(
  width: number,
  height: number,
  paint?: (pixels: Uint8ClampedArray) => void,
): ImageData {
  const pixels = new Uint8ClampedArray(width * height * 4);
  pixels.fill(255);
  paint?.(pixels);
  return new ImageData(pixels, width, height);
}

function findBodyInputByLabel(labelText: string): HTMLInputElement {
  const label = Array.from(document.body.querySelectorAll('label')).find((el) =>
    el.textContent?.includes(labelText),
  );
  if (label === undefined) {
    throw new Error(`Label containing "${labelText}" not found in document.body`);
  }
  const forId = label.getAttribute('for');
  if (forId === null || forId === '') {
    throw new Error(`Label "${labelText}" is missing a "for" attribute`);
  }
  const input = document.body.querySelector<HTMLInputElement>(`#${CSS.escape(forId)}`);
  if (input === null) {
    throw new Error(`Input "#${forId}" not found in document.body`);
  }
  return input;
}

describe('canvasRedactor', () => {
  it('computes conservative floor/ceil redacted pixel bounds and handles zero or overflow coords', () => {
    expect(
      computeRedactedPixelRect({ x: 0.104, y: 0.204, w: 0.201, h: 0.101 }, 100, 200),
    ).toEqual({
      x: 10,
      y: 40,
      w: 21,
      h: 21,
    });

    // clampBbox() clamps x to 0 without reducing w (conservative: preserves redacted width
    // instead of shrinking coverage) and caps h to 1 - y.
    expect(
      computeRedactedPixelRect({ x: -0.2, y: 0.9, w: 0.5, h: 0.4 }, 100, 100),
    ).toEqual({
      x: 0,
      y: 90,
      w: 50,
      h: 10,
    });

    // IEEE-754 (0.2 + 0.4) * 100 === 60.00000000000001; Math.ceil conservatively covers row 60.
    expect(
      computeRedactedPixelRect({ x: 0.2, y: 0.2, w: 0.4, h: 0.4 }, 0, 100),
    ).toEqual({
      x: 0,
      y: 20,
      w: 0,
      h: 41,
    });
  });

  it('tightens ink hull rect to opaque dark pixels and ignores transparent or blank regions', () => {
    const blank = makeSolidImageData(10, 10);
    expect(estimateInkHullRect({ x: 0, y: 0, w: 1, h: 1 }, blank)).toBeNull();
    expect(estimateInkHullRect({ x: 0, y: 0, w: 0, h: 1 }, blank)).toBeNull();

    const withInk = makeSolidImageData(10, 10, (pixels) => {
      // Transparent dark pixel at (1, 1) must be ignored (alpha < 16).
      const transIdx = (1 * 10 + 1) * 4;
      pixels[transIdx] = 0;
      pixels[transIdx + 1] = 0;
      pixels[transIdx + 2] = 0;
      pixels[transIdx + 3] = 0;

      // Dark opaque ink spanning x=[3..5], y=[4..6].
      for (const [px, py] of [
        [3, 4],
        [5, 6],
      ] as const) {
        const idx = (py * 10 + px) * 4;
        pixels[idx] = 10;
        pixels[idx + 1] = 10;
        pixels[idx + 2] = 10;
        pixels[idx + 3] = 255;
      }
    });

    const hull = estimateInkHullRect({ x: 0, y: 0, w: 1, h: 1 }, withInk, 185);
    expect(hull).not.toBeNull();
    expect(hull?.x).toBeCloseTo(0.3, 5);
    expect(hull?.y).toBeCloseTo(0.4, 5);
    expect(hull?.w).toBeCloseTo(0.3, 5);
    expect(hull?.h).toBeCloseTo(0.3, 5);
  });

  it('flattens opaque redaction boxes onto canvas, clamps quality, and rejects invalid states', async () => {
    const zeroCanvas = document.createElement('canvas');
    zeroCanvas.width = 0;
    zeroCanvas.height = 0;
    await expect(flattenCanvasWithoutExif(zeroCanvas, [])).rejects.toThrow(
      'Image source has invalid zero dimensions.',
    );

    const sourceCanvas = document.createElement('canvas');
    sourceCanvas.width = 200;
    sourceCanvas.height = 100;

    const originalGetContextDescriptor = Object.getOwnPropertyDescriptor(
      HTMLCanvasElement.prototype,
      'getContext',
    );
    const fillRectCalls: Array<[number, number, number, number, string]> = [];
    const drawImage = vi.fn<(...args: unknown[]) => void>();
    const fakeCtx: {
      globalAlpha: number;
      globalCompositeOperation: string;
      fillStyle: string;
      drawImage: typeof drawImage;
      fillRect: (x: number, y: number, w: number, h: number) => void;
    } = {
      globalAlpha: 0.5,
      globalCompositeOperation: 'multiply',
      fillStyle: '',
      drawImage,
      fillRect(x: number, y: number, w: number, h: number) {
        fillRectCalls.push([x, y, w, h, fakeCtx.fillStyle]);
      },
    };

    try {
      Object.defineProperty(HTMLCanvasElement.prototype, 'getContext', {
        configurable: true,
        value: () => null,
      });
      await expect(flattenCanvasWithoutExif(sourceCanvas, [])).rejects.toThrow(
        'Could not acquire 2D canvas context for redaction.',
      );

      Object.defineProperty(HTMLCanvasElement.prototype, 'getContext', {
        configurable: true,
        value: () => fakeCtx,
      });

      const expectedBlob = new Blob(['png-bytes'], { type: 'image/png' });
      const toBlobSpy = vi
        .spyOn(HTMLCanvasElement.prototype, 'toBlob')
        .mockImplementationOnce((callback) => {
          callback(expectedBlob);
        })
        .mockImplementationOnce((callback) => {
          callback(null);
        });

      try {
        const boxes: RedactionBox[] = [
          { id: 'b1', page: 1, bbox: { x: 0.1, y: 0.2, w: 0.25, h: 0.3 } },
          { id: 'b2', page: 1, bbox: { x: 0.5, y: 0.5, w: 0, h: 0.2 }, fill_color: '#112233' },
          { id: 'b3', page: 1, bbox: { x: 0.5, y: 0.1, w: 0.1, h: 0.2 }, fill_color: '#112233' },
        ];

        const result = await flattenCanvasWithoutExif(sourceCanvas, boxes, {
          mimeType: 'image/jpeg',
          quality: 1.8,
          defaultFillColor: '#010101',
        });

        expect(result).toBe(expectedBlob);
        expect(drawImage).toHaveBeenCalledWith(sourceCanvas, 0, 0, 200, 100);
        expect(fakeCtx.globalAlpha).toBe(1);
        expect(fakeCtx.globalCompositeOperation).toBe('source-over');
        // For b3, IEEE-754 (0.1 + 0.2) * 100 === 30.000000000000004, so Math.ceil covers row 30 (h: 21).
        expect(fillRectCalls).toEqual([
          [20, 20, 50, 30, '#010101'],
          [100, 10, 20, 21, '#112233'],
        ]);
        expect(toBlobSpy).toHaveBeenCalledWith(expect.any(Function), 'image/jpeg', 1);

        await expect(flattenCanvasWithoutExif(sourceCanvas, boxes)).rejects.toThrow(
          'Failed to serialize flattened redacted image blob.',
        );
      } finally {
        toBlobSpy.mockRestore();
      }
    } finally {
      if (originalGetContextDescriptor !== undefined) {
        Object.defineProperty(HTMLCanvasElement.prototype, 'getContext', originalGetContextDescriptor);
      } else {
        Reflect.deleteProperty(HTMLCanvasElement.prototype, 'getContext');
      }
    }
  });
});

describe('OcrQuickFillButton', () => {
  const contactSchema: OcrTargetSchema = {
    key: 'contact',
    label: 'Contact',
    fields: [
      { key: 'name', label: 'Name', type: 'string', required: true },
      { key: 'email', label: 'Email', type: 'email', required: false },
    ],
    relations: [],
  };

  it('opens accessible dialog, binds :value with aria-required/aria-describedby, validates, and emits filled', async () => {
    const baseScan = makeScanResponse();
    const scanWithFields: ScanResponse = {
      ...baseScan,
      result: baseScan.result
        ? {
            ...baseScan.result,
            extracted_fields: {
              name: 'Jordan Doe',
              email: 'not-an-email',
            },
          }
        : null,
    };

    const invalidResponse: TargetValidationResponse = {
      valid: false,
      requires_warning_acknowledgement: true,
      parsed_values: {
        name: { raw: 'Jordan Doe', normalized: 'JORDAN DOE', parsed_ok: true },
        email: { raw: 'not-an-email', normalized: null, parsed_ok: false, error: 'Invalid email.' },
      },
      computed_values: {},
      resolved_relations: {},
      errors: { email: ['Enter a valid email value.'] },
      warnings: { name: [{ code: 'low_conf', message: 'Double-check spelling.' }] },
    };

    const validWithWarningResponse: TargetValidationResponse = {
      valid: true,
      requires_warning_acknowledgement: true,
      parsed_values: {
        name: { raw: 'Jordan Doe', normalized: 'JORDAN DOE', parsed_ok: true },
        email: { raw: 'jordan@example.test', normalized: 'jordan@example.test', parsed_ok: true },
      },
      computed_values: {},
      resolved_relations: {},
      errors: {},
      warnings: { name: [{ code: 'low_conf', message: 'Double-check spelling.' }] },
    };

    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(jsonResponse(contactSchema, 200))
      .mockResolvedValueOnce(jsonResponse(scanWithFields, 200))
      .mockResolvedValueOnce(jsonResponse(invalidResponse, 422))
      .mockResolvedValueOnce(jsonResponse(validWithWarningResponse, 200));
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = trackWrapper(
      mount(OcrQuickFillButton, {
        props: {
          target: 'contact',
          label: 'Scan to fill contact',
          capabilities: makeCapabilities(),
        },
        attachTo: document.body,
      }),
    );

    await wrapper.find('button').trigger('click');
    await flushPromises();

    const dialog = document.body.querySelector<HTMLElement>('[role="dialog"]');
    expect(dialog).not.toBeNull();
    expect(dialog?.getAttribute('aria-modal')).toBe('true');
    const titleId = dialog?.getAttribute('aria-labelledby');
    const descId = dialog?.getAttribute('aria-describedby');
    expect(titleId).toBeTruthy();
    expect(descId).toBeTruthy();
    expect(document.getElementById(titleId ?? '')?.textContent).toContain('Scan to fill contact');
    expect(document.getElementById(descId ?? '')?.textContent).toContain('Upload a document');

    const closeBtn = dialog?.querySelector<HTMLButtonElement>('button[aria-label="Close dialog"]');
    expect(closeBtn).not.toBeNull();

    const fileInput = dialog?.querySelector<HTMLInputElement>('input[type="file"]');
    expect(fileInput).not.toBeNull();
    if (fileInput !== null && fileInput !== undefined) {
      Object.defineProperty(fileInput, 'files', {
        value: [new File(['png-data'], 'sample.png', { type: 'image/png' })],
        configurable: true,
      });
      fileInput.dispatchEvent(new Event('change', { bubbles: true }));
    }
    await flushPromises();

    const nameInput = findBodyInputByLabel('Name');
    const emailInput = findBodyInputByLabel('Email');

    expect(nameInput.value).toBe('Jordan Doe');
    expect(nameInput.getAttribute('aria-required')).toBe('true');
    expect(nameInput.getAttribute('aria-invalid')).toBeNull();
    const nameDescribedBy = nameInput.getAttribute('aria-describedby');
    expect(nameDescribedBy).toBeTruthy();
    expect(document.getElementById(nameDescribedBy ?? '')?.textContent).toContain(
      'Double-check spelling.',
    );

    expect(emailInput.value).toBe('not-an-email');
    expect(emailInput.getAttribute('aria-required')).toBeNull();
    expect(emailInput.getAttribute('aria-invalid')).toBe('true');
    const emailDescribedBy = emailInput.getAttribute('aria-describedby');
    expect(emailDescribedBy).toBeTruthy();
    expect(document.getElementById(emailDescribedBy ?? '')?.textContent).toContain(
      'Enter a valid email value.',
    );

    const fillBtn = Array.from(document.body.querySelectorAll('button')).find(
      (btn) => btn.textContent?.trim() === 'Fill form',
    );
    expect(fillBtn?.disabled).toBe(true);

    // Fix invalid email value and re-validate
    emailInput.value = 'jordan@example.test';
    emailInput.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();
    expect(emailInput.value).toBe('jordan@example.test');

    const revalidateBtn = Array.from(document.body.querySelectorAll('button')).find(
      (btn) => btn.textContent?.trim() === 'Re-validate',
    );
    revalidateBtn?.click();
    await flushPromises();

    expect(emailInput.getAttribute('aria-invalid')).toBeNull();
    expect(fillBtn?.disabled).toBe(true);

    // Acknowledge warning to enable Fill form
    const ackCheckbox = findBodyCheckboxByLabel('Acknowledge warnings');
    ackCheckbox.checked = true;
    ackCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
    await nextTick();

    expect(fillBtn?.disabled).toBe(false);
    fillBtn?.click();
    await nextTick();

    const emitted = wrapper.emitted('filled');
    expect(emitted).toHaveLength(1);
    expect(emitted?.[0]?.[0]).toEqual({
      name: 'JORDAN DOE',
      email: 'jordan@example.test',
    });
    expect(document.body.querySelector('[role="dialog"]')).toBeNull();
  });

  it('closes dialog when Close dialog button is clicked', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn<typeof fetch>().mockResolvedValueOnce(
        jsonResponse({ key: 'contact', label: 'Contact', fields: [], relations: [] }, 200),
      ),
    );

    const wrapper = trackWrapper(
      mount(OcrQuickFillButton, {
        props: {
          target: 'contact',
          capabilities: makeCapabilities(),
        },
        attachTo: document.body,
      }),
    );

    await wrapper.find('button').trigger('click');
    await flushPromises();

    const closeBtn = document.body.querySelector<HTMLButtonElement>('button[aria-label="Close dialog"]');
    expect(closeBtn).not.toBeNull();
    closeBtn?.click();
    await nextTick();

    expect(document.body.querySelector('[role="dialog"]')).toBeNull();
  });

  it('traps Shift+Tab immediately after opening and restores trigger focus on Escape', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn<typeof fetch>().mockResolvedValueOnce(
        jsonResponse({ key: 'contact', label: 'Contact', fields: [], relations: [] }, 200),
      ),
    );

    const wrapper = trackWrapper(
      mount(OcrQuickFillButton, {
        props: {
          target: 'contact',
          capabilities: makeCapabilities(),
        },
        attachTo: document.body,
      }),
    );

    const trigger = wrapper.find<HTMLButtonElement>('button');
    trigger.element.focus();
    await trigger.trigger('click');
    await flushPromises();

    const dialog = document.body.querySelector<HTMLElement>('[role="dialog"]');
    expect(dialog).not.toBeNull();
    expect(document.activeElement).toBe(dialog);

    const focusables = Array.from(
      dialog?.querySelectorAll<HTMLElement>(
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
      ) ?? [],
    ).filter((el) => !el.hasAttribute('hidden') && el.getAttribute('aria-hidden') !== 'true');
    const lastFocusable = focusables[focusables.length - 1];
    expect(lastFocusable).toBeDefined();

    const shiftTab = new KeyboardEvent('keydown', {
      key: 'Tab',
      shiftKey: true,
      bubbles: true,
      cancelable: true,
    });
    document.dispatchEvent(shiftTab);
    await nextTick();

    expect(shiftTab.defaultPrevented).toBe(true);
    expect(dialog?.contains(document.activeElement)).toBe(true);
    expect(document.activeElement).toBe(lastFocusable);
    expect(lastFocusable?.textContent?.trim()).toBe('Cancel');

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    await nextTick();

    expect(document.body.querySelector('[role="dialog"]')).toBeNull();
    expect(document.activeElement).toBe(trigger.element);
  });
});

describe('OcrResultSplitView', () => {
  it('exposes aria-pressed state on word sync chips and toggles selection', async () => {
    const words: OcrWord[] = [
      { text: 'Alpha', confidence: 0.96, bbox: { x: 0.1, y: 0.1, w: 0.15, h: 0.04 } },
      { text: 'Beta', confidence: 0.72, bbox: { x: 0.3, y: 0.1, w: 0.15, h: 0.04 } },
    ];
    const baseScan = makeScanResponse();
    const scanWithWords: ScanResponse = {
      ...baseScan,
      result: baseScan.result
        ? {
            ...baseScan.result,
            text: 'Alpha Beta',
            pages: [
              {
                page_number: 1,
                width_px: 800,
                height_px: 1000,
                source_type: 'ocr_image',
                is_blank_candidate: false,
                ink_coverage_ratio: 0.1,
                orientation_degrees: 0,
                average_confidence: 0.84,
                blocks: [],
                lines: [],
                words,
              },
            ],
          }
        : null,
    };

    const wrapper = trackWrapper(
      mount(OcrResultSplitView, {
        props: { scan: scanWithWords },
      }),
    );

    const syncTab = wrapper
      .findAll('button[role="tab"]')
      .find((btn) => btn.text().includes('Word sync'));
    expect(syncTab).toBeDefined();
    await syncTab?.trigger('click');
    await nextTick();

    const chips = wrapper.findAll('.ocr-sv-chip');
    expect(chips).toHaveLength(2);
    expect(chips[0]?.attributes('aria-pressed')).toBe('false');
    expect(chips[1]?.attributes('aria-pressed')).toBe('false');

    await chips[0]?.trigger('click');
    await nextTick();
    expect(chips[0]?.attributes('aria-pressed')).toBe('true');
    expect(chips[1]?.attributes('aria-pressed')).toBe('false');

    await chips[1]?.trigger('click');
    await nextTick();
    expect(chips[0]?.attributes('aria-pressed')).toBe('false');
    expect(chips[1]?.attributes('aria-pressed')).toBe('true');
  });
});

describe('useOcrMapper', () => {
  it('resets all loading flags to false when reset() aborts in-flight requests', async () => {
    const commitResp: TargetCommitResponse = {
      status: 'committed',
      model_type: 'App\\Models\\Record',
      model_id: '77',
      model_summary: 'REF-77',
      diff: null,
      undo_token: 'undo-inflight-77',
      undo_expires_at: '2026-12-24T18:00:00Z',
      extraction_id: 'ext-77',
      chain_of_custody_hash: 'sha256-77',
    };

    const signals: AbortSignal[] = [];
    const hangUntilAborted = (_input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
      const signal = init?.signal;
      if (signal !== null && signal !== undefined) {
        signals.push(signal);
      }
      return new Promise<Response>((_, reject) => {
        if (signal === null || signal === undefined) {
          return;
        }
        signal.addEventListener(
          'abort',
          () => reject(new DOMException('Aborted', 'AbortError')),
          { once: true },
        );
      });
    };

    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(jsonResponse(commitResp, 201))
      .mockImplementation(hangUntilAborted);
    vi.stubGlobal('fetch', fetchMock);

    const mapper = runInScope(() => useOcrMapper('record', { scanId: 'scan-inflight' }));
    const initialCommit = await mapper.commit(true);
    expect(initialCommit?.undo_token).toBe('undo-inflight-77');

    const schemaPromise = mapper.loadSchema();
    const validatePromise = mapper.validateAll();
    const commitPromise = mapper.commit(true);
    const undoPromise = mapper.undoCommit();

    expect(mapper.isLoadingSchema.value).toBe(true);
    expect(mapper.isValidating.value).toBe(true);
    expect(mapper.isCommitting.value).toBe(true);
    expect(mapper.isUndoing.value).toBe(true);

    mapper.reset();

    expect(mapper.isLoadingSchema.value).toBe(false);
    expect(mapper.isValidating.value).toBe(false);
    expect(mapper.isCommitting.value).toBe(false);
    expect(mapper.isUndoing.value).toBe(false);
    expect(signals).toHaveLength(4);
    for (const signal of signals) {
      expect(signal.aborted).toBe(true);
    }

    await Promise.all([schemaPromise, validatePromise, commitPromise, undoPromise]);

    expect(mapper.isLoadingSchema.value).toBe(false);
    expect(mapper.isValidating.value).toBe(false);
    expect(mapper.isCommitting.value).toBe(false);
    expect(mapper.isUndoing.value).toBe(false);
  });
});

describe('sseClient', () => {
  it('delivers done event fields when structured_data is an empty JSON array', async () => {
    const rawDone = JSON.stringify({
      content: 'Cleaned summary',
      structured_data: [],
      input_tokens: 18,
      output_tokens: 9,
      audit_log_id: 'aud-empty-arr',
    });

    const parsed = parseAiSseEvent('done', rawDone);
    expect(parsed).not.toBeNull();
    expect(parsed?.event).toBe('done');
    if (parsed?.event === 'done') {
      expect(parsed.data.content).toBe('Cleaned summary');
      expect(parsed.data.input_tokens).toBe(18);
      expect(parsed.data.output_tokens).toBe(9);
      expect(parsed.data.audit_log_id).toBe('aud-empty-arr');
      expect(Array.isArray(parsed.data.structured_data)).toBe(false);
    }

    // Non-empty array remains invalid.
    const invalidDone = JSON.stringify({
      content: 'Bad payload',
      structured_data: ['unexpected'],
      input_tokens: 1,
      output_tokens: 1,
      audit_log_id: null,
    });
    expect(parseAiSseEvent('done', invalidDone)).toBeNull();

    // Verify end-to-end delivery through streamSsePost.
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(
        sseResponse([
          'event: delta\ndata: {"text":"Cleaned summary"}\n\n',
          `event: done\ndata: ${rawDone}\n\n`,
        ]),
      )
      .mockResolvedValueOnce(jsonResponse(JSON.parse(rawDone), 200));
    vi.stubGlobal('fetch', fetchMock);

    const streamedEvents: Array<ReturnType<typeof parseAiSseEvent>> = [];
    await streamSsePost('/ocr/scans/scan-1/ai/assist', { stream: true }, {
      parseEvent: (msg) => parseAiSseEvent(msg.event, msg.data),
      onEvent: (event) => {
        streamedEvents.push(event);
      },
    });

    const streamedDone = streamedEvents.find((event) => event?.event === 'done');
    expect(streamedDone).toBeDefined();
    if (streamedDone?.event === 'done') {
      expect(streamedDone.data.content).toBe('Cleaned summary');
      expect(streamedDone.data.input_tokens).toBe(18);
      expect(streamedDone.data.output_tokens).toBe(9);
      expect(streamedDone.data.audit_log_id).toBe('aud-empty-arr');
    }

    const jsonFallbackEvents: Array<ReturnType<typeof parseAiSseEvent>> = [];
    await streamSsePost('/ocr/scans/scan-1/ai/assist', { stream: false }, {
      parseEvent: (msg) => parseAiSseEvent(msg.event, msg.data),
      onEvent: (event) => {
        jsonFallbackEvents.push(event);
      },
    });

    expect(jsonFallbackEvents).toHaveLength(1);
    const fallbackDone = jsonFallbackEvents[0];
    expect(fallbackDone?.event).toBe('done');
    if (fallbackDone?.event === 'done') {
      expect(fallbackDone.data.content).toBe('Cleaned summary');
      expect(fallbackDone.data.input_tokens).toBe(18);
      expect(fallbackDone.data.output_tokens).toBe(9);
      expect(fallbackDone.data.audit_log_id).toBe('aud-empty-arr');
    }
  });
});
