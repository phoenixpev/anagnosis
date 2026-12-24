import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import type {
  AiCapabilities,
  ChunkUploadProgress,
  DiffHunk,
  OcrBatchSummary,
  OcrCommandItem,
  OcrExtractionItem,
  OcrTemplateData,
  OcrTemplateVariantData,
  SavedPrompt,
  ScanResponse,
  TemplateDriftReport,
  TemplateSimulationReport,
  TriagePageItem,
} from '../../types';
import { uploadFileInChunks } from '../../utils/chunkUploader';
import { createDraftStore } from '../../utils/indexedDbDrafts';
import OcrAiAssistPanel from '../OcrAiAssistPanel.vue';
import OcrBatchInbox from '../OcrBatchInbox.vue';
import OcrCommandPalette from '../OcrCommandPalette.vue';
import OcrPageTriageBar from '../OcrPageTriageBar.vue';
import OcrResultSplitView from '../OcrResultSplitView.vue';
import OcrTemplateBuilder from '../OcrTemplateBuilder.vue';

const mountedWrappers: VueWrapper[] = [];

function track<T extends VueWrapper>(wrapper: T): T {
  mountedWrappers.push(wrapper);
  return wrapper;
}

function makeJsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

function makeScanFixture(): ScanResponse {
  return {
    scan_id: 'scan-v11-1',
    status: 'completed',
    progress: { processed_pages: 2, total_pages: 2, percent: 100 },
    requires_password: false,
    original_filename: 'sample-doc.pdf',
    preview_urls: {
      '1': 'https://example.test/preview/1.png',
      '2': 'https://example.test/preview/2.png',
    },
    redacted_preview_urls: {},
    pii_findings: [],
    result: {
      id: 'res-v11-1',
      text: 'Alpha line one\nBeta line two',
      markdown: null,
      average_confidence: 0.82,
      file_hash: 'abc123',
      pages: [
        {
          page_number: 1,
          width_px: 1200,
          height_px: 1600,
          source_type: 'ocr_image',
          is_blank_candidate: false,
          ink_coverage_ratio: 0.08,
          orientation_degrees: 0,
          average_confidence: 0.94,
          blocks: [],
          lines: [
            {
              text: 'Alpha line one',
              confidence: 0.94,
              bbox: { x: 0.08, y: 0.08, w: 0.5, h: 0.04 },
              reading_direction: 'ltr',
              words: [
                {
                  text: 'Alpha',
                  confidence: 0.94,
                  bbox: { x: 0.08, y: 0.08, w: 0.15, h: 0.04 },
                },
              ],
            },
            {
              text: 'RTL sample line',
              confidence: 0.52,
              bbox: { x: 0.08, y: 0.16, w: 0.5, h: 0.04 },
              reading_direction: 'rtl',
              words: [],
            },
          ],
          words: [
            {
              text: 'Alpha',
              confidence: 0.94,
              bbox: { x: 0.08, y: 0.08, w: 0.15, h: 0.04 },
            },
          ],
        },
        {
          page_number: 2,
          width_px: 1200,
          height_px: 1600,
          source_type: 'ocr_image',
          is_blank_candidate: true,
          ink_coverage_ratio: 0.0,
          orientation_degrees: 0,
          average_confidence: 0.45,
          blocks: [],
          lines: [],
          words: [],
        },
      ],
      quality_report: {
        overall_score: 88,
        estimated_dpi: 300,
        skew_angle_degrees: 0,
        contrast_ratio: 0.85,
        lighting_variance: 0.05,
        blur_score: 0.9,
        ink_coverage_ratio: 0.08,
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
        stage_timings_ms: { ocr: 5 },
        cache_hit: false,
        retry_count: 0,
      },
      duplicate_of: null,
      warnings: [],
    },
  };
}

function makeExtraction(
  id: string,
  filename: string,
  versionLock = 1,
  status: OcrExtractionItem['status'] = 'needs_review',
): OcrExtractionItem {
  return {
    id,
    batch_id: 'batch-v11-1',
    document_id: `doc-${id}`,
    template_id: null,
    target_key: 'record',
    status,
    mapped_payload: { reference_code: `REF-${id}` },
    validation_errors: null,
    soft_warnings: null,
    reviewer_notes: [],
    locked_by_user_id: null,
    locked_by_name: null,
    locked_at: null,
    version_lock: versionLock,
    committed_by_user_id: null,
    approved_by_user_id: null,
    approved_at: null,
    original_filename: filename,
    average_confidence: 0.92,
  };
}

function makeBatchSummary(total = 2): OcrBatchSummary {
  return {
    id: 'batch-v11-1',
    status: 'ready_for_review',
    total_files: total,
    processed_files: total,
    failed_files: 0,
    target_key: 'record',
    metadata: null,
  };
}

function makeAiCapabilities(): AiCapabilities {
  return {
    enabled: true,
    active_provider: 'fake',
    allow_freeform_prompts: true,
    allow_image_context: false,
    pseudonymize_pii_default: false,
    privacy_profile: {
      provider_name: 'Local Sandbox',
      locality: 'self_hosted',
      requires_consent: false,
      endpoint_region: 'On-device',
      privacy_policy_url: null,
    },
    consent_policy_hash: 'hash-v11',
    actions: [],
    providers: ['fake'],
  };
}

function makeTemplate(): OcrTemplateData {
  return {
    id: 'tpl-v11-1',
    slug: 'monthly-form',
    name: 'Monthly Form',
    description: null,
    parent_template_id: null,
    target_key: 'record',
    ocr_profile: 'balanced',
    mode: 'standard',
    schema_version: 1,
    version: 1,
    definition: {
      zones: [
        {
          id: 'z_ref',
          type: 'field',
          key: 'ref_code',
          label: 'Reference',
          page_target: 1,
          bbox: { x: 0.1, y: 0.1, w: 0.3, h: 0.08 },
          strategy: 'zone',
        },
      ],
    },
    filename_pattern: null,
    auto_tags: [],
    auto_approve_config: null,
    is_active: true,
    match_count: 10,
    manual_override_rate: 0.3,
    owner_scope_key: 'user:1',
    owner_type: 'user',
    owner_id: '1',
  };
}

afterEach(() => {
  while (mountedWrappers.length > 0) {
    mountedWrappers.pop()?.unmount();
  }
  document.body.innerHTML = '';
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

// ---------------------------------------------------------------------------
// 1. indexedDbDrafts (in-memory fallback, TTL prune, LRU cap)
// ---------------------------------------------------------------------------

describe('indexedDbDrafts', () => {
  it('round-trips cloned values via in-memory fallback, prunes expired entries, and enforces LRU cap', async () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-24T10:00:00.000Z'));
    vi.stubGlobal('indexedDB', undefined);

    const store = createDraftStore({ maxEntries: 2, ttlMs: 1_000 });
    expect(store.isUsingFallback()).toBe(true);

    const payload = { values: { code: 'A-1' } };
    await store.set('draft:1', payload);
    payload.values.code = 'MUTATED';
    expect(await store.get<{ values: { code: string } }>('draft:1')).toEqual({
      values: { code: 'A-1' },
    });

    vi.advanceTimersByTime(100);
    await store.set('draft:2', { step: 2 });
    vi.advanceTimersByTime(100);
    await store.set('draft:3', { step: 3 });

    // LRU cap of 2 evicts oldest draft:1
    expect(await store.list('draft:')).toEqual(['draft:2', 'draft:3']);
    expect(await store.get('draft:1')).toBeNull();

    // TTL prune removes entries older than 1000ms
    vi.advanceTimersByTime(1_500);
    expect(await store.get('draft:2')).toBeNull();
    expect(await store.list()).toEqual([]);

    store.close();
  });
});

// ---------------------------------------------------------------------------
// 2. chunkUploader (progress, retry on 500, abort DELETE cleanup)
// ---------------------------------------------------------------------------

describe('chunkUploader', () => {
  it('reports chunk progress, retries transient HTTP 500 responses, and sends DELETE cleanup on abort', async () => {
    const file = new File([new Uint8Array(10)], 'upload.bin', { type: 'image/png' });
    const progressEvents: ChunkUploadProgress[] = [];
    let partZeroAttempts = 0;

    const fetchMock = vi.fn<typeof fetch>(async (input, init) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;
      const method = init?.method ?? 'GET';

      if (url === '/ocr/scans/chunks' && method === 'POST') {
        return makeJsonResponse({
          upload_id: 'up-1',
          chunk_size: 4,
          total_chunks: 3,
          uploaded_chunks: [],
        }, 201);
      }

      if (url === '/ocr/scans/chunks/up-1' && method === 'POST') {
        const body = init?.body;
        const idx = body instanceof FormData ? Number(body.get('chunk_index')) : -1;
        if (idx === 0 && partZeroAttempts === 0) {
          partZeroAttempts += 1;
          return makeJsonResponse({ code: 'temp_error', message: 'Server error' }, 500);
        }
        return makeJsonResponse({
          upload_id: 'up-1',
          chunk_index: idx,
          received_bytes: 4,
          uploaded_chunks: [idx],
        });
      }

      if (url === '/ocr/scans/chunks/up-1/complete' && method === 'POST') {
        return makeJsonResponse(makeScanFixture());
      }

      if (url === '/ocr/scans/chunks/up-1' && method === 'DELETE') {
        return makeJsonResponse({ aborted: true, upload_id: 'up-1' });
      }

      return makeJsonResponse({ code: 'not_found', message: `Unexpected ${method} ${url}` }, 404);
    });

    vi.stubGlobal('fetch', fetchMock);

    const completed = await uploadFileInChunks(file, {
      prefix: '/ocr',
      chunkSize: 4,
      maxRetries: 2,
      retryBaseDelayMs: 1,
      onProgress: (p) => progressEvents.push(p),
    });

    expect(partZeroAttempts).toBe(1);
    expect(completed.uploadId).toBe('up-1');
    expect(progressEvents[progressEvents.length - 1]?.percent).toBe(100);

    // Abort triggers DELETE cleanup
    const abortController = new AbortController();
    fetchMock.mockClear();
    fetchMock.mockImplementation(async (input, init) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;
      const method = init?.method ?? 'GET';
      if (url === '/ocr/scans/chunks' && method === 'POST') {
        return makeJsonResponse({
          upload_id: 'up-abort',
          chunk_size: 4,
          total_chunks: 3,
        }, 201);
      }
      if (url === '/ocr/scans/chunks/up-abort' && method === 'POST') {
        abortController.abort();
        throw new DOMException('Aborted', 'AbortError');
      }
      if (url === '/ocr/scans/chunks/up-abort' && method === 'DELETE') {
        return makeJsonResponse({ aborted: true, upload_id: 'up-abort' });
      }
      return makeJsonResponse({}, 404);
    });

    await expect(
      uploadFileInChunks(file, {
        prefix: '/ocr',
        chunkSize: 4,
        signal: abortController.signal,
        cleanupOnAbort: true,
      }),
    ).rejects.toThrow();

    const deleteCall = fetchMock.mock.calls.find(
      ([u, opts]) => String(u) === '/ocr/scans/chunks/up-abort' && opts?.method === 'DELETE',
    );
    expect(deleteCall).toBeDefined();
  });
});

// ---------------------------------------------------------------------------
// 3. OcrPageTriageBar
// ---------------------------------------------------------------------------

describe('OcrPageTriageBar', () => {
  it('emits toggle-blank, reorder, collate-duplex, and split events', async () => {
    const pages: TriagePageItem[] = [
      { page_number: 1, average_confidence: 0.95 },
      { page_number: 2, is_blank_candidate: true, skipped: false, average_confidence: 0.2 },
      { page_number: 3, average_confidence: 0.88 },
    ];

    const wrapper = track(
      mount(OcrPageTriageBar, {
        props: { pages, activePage: 1 },
      }),
    );

    await wrapper.get('button[aria-label="Skip page 2"]').trigger('click');
    expect(wrapper.emitted('toggle-blank')).toEqual([[2]]);

    await wrapper.get('button[aria-label="Move later: page 1"]').trigger('click');
    expect(wrapper.emitted('reorder')).toEqual([[[2, 1, 3]]]);

    const collateBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Collate duplex');
    expect(collateBtn).toBeDefined();
    await collateBtn?.trigger('click');
    expect(wrapper.emitted('collate-duplex')).toHaveLength(1);

    await wrapper.get('button[aria-label="Split after page 1"]').trigger('click');
    expect(wrapper.emitted('split')).toEqual([[1]]);
  });
});

// ---------------------------------------------------------------------------
// 4. OcrBatchInbox (tabs, 409 conflict + Reload Latest, Approve/Delete & Next, notes, J/K/A)
// ---------------------------------------------------------------------------

describe('OcrBatchInbox', () => {
  it('renders queue/tabs, handles 409 conflict banner + Reload Latest, Approve & Next, Delete & Next, reviewer note, and J/K/A shortcuts', async () => {
    let returnConflict = true;
    const fetchMock = vi.fn<typeof fetch>(async (input, init) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;
      const method = init?.method ?? 'GET';

      if (url === '/ocr/extractions/ext-1/approve' && method === 'POST') {
        if (returnConflict) {
          returnConflict = false;
          return makeJsonResponse(
            {
              code: 'optimistic_lock_conflict',
              message: 'Updated by Reviewer B.',
              locked_by: 'Reviewer B',
              version_lock: 3,
            },
            409,
          );
        }
        return makeJsonResponse({
          extraction: makeExtraction('ext-1', 'first.pdf', 4, 'committed'),
          next_extraction_id: 'ext-2',
        });
      }

      if (url === '/ocr/extractions/ext-1' && method === 'GET') {
        return makeJsonResponse(makeExtraction('ext-1', 'first.pdf', 3, 'needs_review'));
      }

      if (url === '/ocr/extractions/ext-2/notes' && method === 'POST') {
        return makeJsonResponse({
          field: 'reference_code',
          note: 'Checked against ledger.',
          created_at: '2026-12-24T12:00:00Z',
        });
      }

      if (url.startsWith('/ocr/extractions/ext-2?version_lock=') && method === 'DELETE') {
        return makeJsonResponse({ deleted: true, extraction_id: 'ext-2' });
      }

      if (url === '/ocr/extractions/ext-2/approve' && method === 'POST') {
        return makeJsonResponse({
          extraction: makeExtraction('ext-2', 'second.pdf', 2, 'committed'),
        });
      }

      return makeJsonResponse({}, 404);
    });
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = track(
      mount(OcrBatchInbox, {
        props: {
          batchId: 'batch-v11-1',
          initialBatch: makeBatchSummary(2),
          initialExtractions: [
            makeExtraction('ext-1', 'first.pdf', 1),
            makeExtraction('ext-2', 'second.pdf', 1),
          ],
          autoLoad: false,
          heartbeatIntervalMs: 60_000,
        },
      }),
    );

    expect(wrapper.findAll('[role="tab"]')).toHaveLength(1);
    expect(wrapper.text()).toContain('first.pdf');
    expect(wrapper.text()).toContain('second.pdf');

    // Trigger 409 conflict on Approve & Next
    const approveBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Approve & Next');
    expect(approveBtn).toBeDefined();
    await approveBtn?.trigger('click');
    await flushPromises();

    expect(wrapper.get('.ocr-inbox-conflict').text()).toContain('Version conflict detected');
    expect(wrapper.get('.ocr-inbox-conflict').text()).toContain('Reviewer B');
    expect(wrapper.get('.ocr-inbox-conflict').text()).toContain('v3');

    // Reload Latest clears banner and updates version_lock to v3
    const reloadBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Reload Latest');
    await reloadBtn?.trigger('click');
    await flushPromises();

    expect(wrapper.find('.ocr-inbox-conflict').exists()).toBe(false);
    expect(wrapper.text()).toContain('v3');

    // Keyboard shortcut 'a' approves ext-1 and advances to ext-2
    await wrapper.get('section[aria-label="Batch review inbox"]').trigger('keydown', { key: 'a' });
    await flushPromises();
    expect(wrapper.find('[aria-current="true"]').text()).toContain('second.pdf');

    // Keyboard shortcuts K and J cycle queue
    await wrapper.get('section[aria-label="Batch review inbox"]').trigger('keydown', { key: 'k' });
    expect(wrapper.find('[aria-current="true"]').text()).toContain('first.pdf');
    await wrapper.get('section[aria-label="Batch review inbox"]').trigger('keydown', { key: 'j' });
    expect(wrapper.find('[aria-current="true"]').text()).toContain('second.pdf');

    // Reviewer note submit on ext-2
    await wrapper.get('textarea').setValue('Checked against ledger.');
    await wrapper.get('form.ocr-inbox-note-form').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain('Checked against ledger.');

    // Delete & Next removes ext-2
    const deleteBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Delete & Next');
    await deleteBtn?.trigger('click');
    await flushPromises();
    expect(wrapper.findAll('.ocr-inbox-queue-btn')).toHaveLength(1);
  });
});

// ---------------------------------------------------------------------------
// 5. OcrCommandPalette (Shift+Tab trap, arrows, Enter, Escape focus restore, live match count)
// ---------------------------------------------------------------------------

describe('OcrCommandPalette', () => {
  it('traps Shift+Tab on immediate open, navigates with arrows, executes on Enter, announces live count, and restores focus on Escape', async () => {
    const trigger = document.createElement('button');
    trigger.textContent = 'Open commands';
    document.body.appendChild(trigger);
    trigger.focus();

    const commands: OcrCommandItem[] = [
      { id: 'cmd-one', label: 'Alpha Scan', category: 'Nav' },
      { id: 'cmd-two', label: 'Playground Debugger', category: 'Nav' },
      { id: 'cmd-three', label: 'Toggle Theme', category: 'UI' },
    ];

    const wrapper = track(
      mount(OcrCommandPalette, {
        props: { open: false, commands },
        attachTo: document.body,
      }),
    );

    await wrapper.setProps({ open: true });
    await nextTick();

    const dialog = document.body.querySelector<HTMLElement>('[role="dialog"]');
    const input = document.body.querySelector<HTMLInputElement>('input[role="combobox"]');
    const closeBtn = document.body.querySelector<HTMLButtonElement>('button.ocr-cmd-close');
    expect(dialog).not.toBeNull();
    expect(input).not.toBeNull();
    expect(closeBtn).not.toBeNull();

    // Live region reports initial match count
    const live = wrapper.get('[aria-live="polite"]');
    expect(live.text()).toBe('3 commands found.');

    // Shift+Tab from dialog root (immediate open before input focus) wraps inside dialog
    dialog?.focus();
    const immediateShiftTab = new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true });
    document.dispatchEvent(immediateShiftTab);
    expect(immediateShiftTab.defaultPrevented).toBe(true);
    expect(dialog?.contains(document.activeElement)).toBe(true);
    expect(document.activeElement).toBe(input);

    // Shift+Tab from first focusable inside dialog wraps to last focusable inside dialog
    closeBtn?.focus();
    const shiftTab = new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true });
    document.dispatchEvent(shiftTab);
    expect(shiftTab.defaultPrevented).toBe(true);
    expect(dialog?.contains(document.activeElement)).toBe(true);
    expect(document.activeElement).toBe(input);

    // Filter updates live match count
    if (input !== null) {
      input.value = 'Playground';
      input.dispatchEvent(new Event('input', { bubbles: true }));
    }
    await nextTick();
    expect(live.text()).toBe('1 command found.');

    // Clear filter and use ArrowDown + Enter to execute second command
    if (input !== null) {
      input.value = '';
      input.dispatchEvent(new Event('input', { bubbles: true }));
    }
    await nextTick();
    input?.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true }));
    await nextTick();
    input?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    await nextTick();

    expect(wrapper.emitted('execute')).toEqual([['cmd-two']]);
    expect(wrapper.emitted('close')).toHaveLength(1);

    // Re-open, then Escape closes and restores focus to trigger
    await wrapper.setProps({ open: false });
    trigger.focus();
    await wrapper.setProps({ open: true });
    await nextTick();

    const esc = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
    document.dispatchEvent(esc);
    await nextTick();
    expect(wrapper.emitted('update:open')).toContainEqual([false]);

    await wrapper.setProps({ open: false });
    await nextTick();
    expect(document.activeElement).toBe(trigger);
  });
});

// ---------------------------------------------------------------------------
// 6. OcrResultSplitView (lineStripMode, fontFamily, showMinimap)
// ---------------------------------------------------------------------------

describe('OcrResultSplitView v1.1 modes', () => {
  it('supports lineStripMode, fontFamily selection, and showMinimap page tiles', async () => {
    const wrapper = track(
      mount(OcrResultSplitView, {
        props: {
          scan: makeScanFixture(),
          lineStripMode: false,
          fontFamily: 'default',
          showMinimap: false,
        },
      }),
    );

    const lineStripBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Line strips');
    await lineStripBtn?.trigger('click');
    expect(wrapper.emitted('update:lineStripMode')).toEqual([[true]]);
    expect(wrapper.find('[aria-label="Line strip inspection"]').exists()).toBe(true);
    expect(wrapper.get('p[dir="rtl"]').text()).toBe('RTL sample line');

    const minimapBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Minimap');
    await minimapBtn?.trigger('click');
    expect(wrapper.emitted('update:showMinimap')).toEqual([[true]]);
    expect(wrapper.find('[aria-label="Page overview minimap"]').exists()).toBe(true);
    expect(wrapper.findAll('.ocr-sv-minimap-tile')).toHaveLength(2);

    const fontSelect = wrapper.get('select.ocr-sv-font-select');
    await fontSelect.setValue('dyslexic');
    expect(wrapper.emitted('update:fontFamily')).toEqual([['dyslexic']]);
    expect(wrapper.find('.ocr-font-dyslexic').exists()).toBe(true);
  });
});

// ---------------------------------------------------------------------------
// 7. OcrAiAssistPanel (diff-hunks accept/reject + saved prompts)
// ---------------------------------------------------------------------------

describe('OcrAiAssistPanel v1.1 workflows', () => {
  it('handles selective diff-hunk accept/reject and saved prompt load/select/save/delete', async () => {
    const fetchMock = vi.fn<typeof fetch>(async (input, init) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;
      const method = init?.method ?? 'GET';

      if (url === '/ocr/ai/prompts' && method === 'GET') {
        return makeJsonResponse([
          { id: 'sp-2', label: 'Loaded Prompt', prompt: 'Clean bullets', default_scope: 'text_only' },
        ]);
      }

      if (url === '/ocr/ai/prompts' && method === 'POST') {
        return makeJsonResponse({
          id: 'sp-3',
          label: 'New Saved',
          prompt: 'Clean bullets',
          default_scope: 'text_only',
        }, 201);
      }

      if (url === '/ocr/ai/prompts/sp-3' && method === 'DELETE') {
        return makeJsonResponse({ deleted: true });
      }

      return makeJsonResponse({}, 404);
    });
    vi.stubGlobal('fetch', fetchMock);

    const diffHunks: DiffHunk[] = [
      { id: 'h-1', start_line: 1, end_line: 1, original: 'old one', proposed: 'new one', status: 'pending' },
      { id: 'h-2', start_line: 2, end_line: 2, original: 'old two', proposed: 'new two', status: 'pending' },
    ];
    const savedPrompts: SavedPrompt[] = [
      { id: 'sp-1', label: 'Fix spacing', prompt: 'Fix OCR spaces', default_scope: 'text_only' },
    ];

    const wrapper = track(
      mount(OcrAiAssistPanel, {
        props: {
          scanId: 'scan-v11-1',
          ocrText: 'old one\nold two',
          capabilities: makeAiCapabilities(),
          diffHunks,
          savedPrompts,
        },
      }),
    );

    // Accept hunk h-1, reject hunk h-2, apply accepted hunks
    await wrapper.get('button[aria-label="Accept hunk h-1"]').trigger('click');
    await wrapper.get('button[aria-label="Reject hunk h-2"]').trigger('click');
    const applyBtn = wrapper.findAll('button').find((b) => b.text().startsWith('Apply accepted'));
    await applyBtn?.trigger('click');
    expect(wrapper.emitted('apply-text')).toEqual([['new one\nold two']]);

    // Saved prompts load, save, delete
    const loadBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Load saved prompts');
    await loadBtn?.trigger('click');
    await flushPromises();

    const promptSelect = wrapper.findAll('select').find((s) => s.text().includes('Loaded Prompt'));
    expect(promptSelect).toBeDefined();
    await promptSelect?.setValue('sp-2');
    expect(wrapper.get<HTMLTextAreaElement>('textarea').element.value).toBe('Clean bullets');

    await wrapper.get('input[placeholder="Prompt label"]').setValue('New Saved');
    const saveBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Save prompt');
    await saveBtn?.trigger('click');
    await flushPromises();

    const deleteBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Delete prompt');
    await deleteBtn?.trigger('click');
    await flushPromises();
    expect(fetchMock).toHaveBeenCalledWith(
      '/ocr/ai/prompts/sp-3',
      expect.objectContaining({ method: 'DELETE' }),
    );
  });
});

// ---------------------------------------------------------------------------
// 8. OcrTemplateBuilder (variants + drift heatmap + simulate)
// ---------------------------------------------------------------------------

describe('OcrTemplateBuilder v1.1 workflows', () => {
  it('supports variant create/delete, drift heatmap toggle and patch apply, and dry-run simulation', async () => {
    const simReport: TemplateSimulationReport = {
      template_id: 'tpl-v11-1',
      tested_count: 2,
      improved_count: 1,
      regressed_count: 0,
      unchanged_count: 1,
      snapshot_count: 2,
      pass_rate: 1.0,
      counts: { unchanged: 1, improved: 1, regressed: 0, broken: 0 },
      entries: [],
      snapshots: [
        { id: 's-1', label: 'Snap One', passed: true, fields: [], warnings: [] },
      ],
    };

    const fetchMock = vi.fn<typeof fetch>(async (input, init) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;
      if (url === '/ocr/templates/tpl-v11-1/simulate' && init?.method === 'POST') {
        return makeJsonResponse(simReport);
      }
      return makeJsonResponse({}, 404);
    });
    vi.stubGlobal('fetch', fetchMock);

    const variants: OcrTemplateVariantData[] = [
      {
        id: 'var-1',
        template_id: 'tpl-v11-1',
        label: 'Compact layout',
        definition: { zones: [] },
        visual_hashes: null,
        regression_snapshots: null,
        is_active: true,
      },
    ];

    const driftReport: TemplateDriftReport = {
      template_id: 'tpl-v11-1',
      template_slug: 'monthly-form',
      threshold: 0.25,
      sample_count: 4,
      override_count: 2,
      overall_override_rate: 0.5,
      drift_detected: true,
      drifted_fields: ['ref_code'],
      zones: [
        {
          zone_id: 'z_ref',
          field_key: 'ref_code',
          page: 1,
          samples: 4,
          overrides: 2,
          override_rate: 0.5,
          drifted: true,
          suggested_patch: {
            zone_id: 'z_ref',
            page: 1,
            current_bbox: { x: 0.1, y: 0.1, w: 0.3, h: 0.08 },
            suggested_bbox: { x: 0.14, y: 0.12, w: 0.28, h: 0.08 },
            delta: { dx: 0.04, dy: 0.02, dw: -0.02, dh: 0 },
            correction_count: 2,
          },
        },
      ],
      heatmap: [
        {
          zone_id: 'z_ref',
          field_key: 'ref_code',
          page: 1,
          bbox: { x: 0.1, y: 0.1, w: 0.3, h: 0.08 },
          intensity: 0.5,
          override_rate: 0.5,
          drifted: true,
        },
      ],
    };

    const wrapper = track(
      mount(OcrTemplateBuilder, {
        props: {
          scan: makeScanFixture(),
          template: makeTemplate(),
          variants,
          driftReport,
        },
      }),
    );

    // Variants create & delete emits
    await wrapper.get('input[placeholder="Variant label"]').setValue('Wide layout');
    await wrapper.get('form.ocr-tb-variant-form').trigger('submit');
    expect(wrapper.emitted('create-variant')).toEqual([['Wide layout']]);

    await wrapper.get('button[aria-label="Delete variant: Compact layout"]').trigger('click');
    expect(wrapper.emitted('delete-variant')).toEqual([['var-1']]);

    // Drift heatmap overlay toggle + suggested patch emit
    const heatmapBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Drift heatmap');
    await heatmapBtn?.trigger('click');
    expect(wrapper.find('.ocr-drift-overlay').exists()).toBe(true);

    await wrapper.get('button[aria-label="Update zone z_ref"]').trigger('click');
    expect(wrapper.emitted('apply-drift-patch')?.[0]).toEqual([driftReport.zones[0]?.suggested_patch]);

    // Impact simulation
    const simBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Run simulation');
    await simBtn?.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('Tested 2');
    expect(wrapper.text()).toContain('Improved 1');
    expect(wrapper.text()).toContain('Pass 100%');
    expect(wrapper.emitted('simulated')?.[0]).toEqual([simReport]);
  });
});
