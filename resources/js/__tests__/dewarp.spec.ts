import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import OcrPreprocessCanvas from '../components/OcrPreprocessCanvas.vue';
import OcrResultSplitView from '../components/OcrResultSplitView.vue';
import type { QuadPoints, ScanResponse } from '../types';
import {
  detectDocumentSheet,
  estimateBookCurvatureField,
  isIdentityQuad,
} from '../utils/dewarp';
import { defaultQuadForRect } from '../utils/geometry';

const mountedWrappers: VueWrapper[] = [];

function track<T extends VueWrapper>(wrapper: T): T {
  mountedWrappers.push(wrapper);
  return wrapper;
}

function buildSyntheticInkBuffer(
  width: number,
  height: number,
  curvatureAmplitudePx: number,
): Float32Array {
  const ink = new Float32Array(width * height);
  const lineSpacing = 22;

  for (let baseY = 24; baseY < height - 24; baseY += lineSpacing) {
    for (let x = 20; x < width - 20; x += 1) {
      // Simulate typical word gaps along each text line so cross-correlation resembles print.
      if (x % 29 > 23) {
        continue;
      }
      const u = x / width - 0.5;
      const centerY = baseY + curvatureAmplitudePx * u * u;
      for (let dy = -2; dy <= 2; dy += 1) {
        const y = Math.round(centerY + dy);
        if (y >= 0 && y < height) {
          ink[y * width + x] = 40 - Math.abs(dy) * 8;
        }
      }
    }
  }

  return ink;
}

function makeScanFixture(): ScanResponse {
  return {
    scan_id: 'scan-dewarp-1',
    status: 'completed',
    progress: { processed_pages: 1, total_pages: 1, percent: 100 },
    requires_password: false,
    original_filename: 'book-page.png',
    preview_urls: {
      '1': 'https://example.test/preview/page-1.png',
    },
    redacted_preview_urls: {},
    pii_findings: [],
    result: {
      id: 'res-dewarp-1',
      text: 'Sample curved page text',
      markdown: null,
      average_confidence: 0.91,
      file_hash: 'a'.repeat(64),
      pages: [
        {
          page_number: 1,
          width_px: 1200,
          height_px: 1600,
          source_type: 'ocr_image',
          is_blank_candidate: false,
          ink_coverage_ratio: 0.12,
          orientation_degrees: 0,
          average_confidence: 0.91,
          blocks: [],
          lines: [],
          words: [
            {
              text: 'Sample',
              confidence: 0.93,
              bbox: { x: 0.1, y: 0.1, w: 0.2, h: 0.04 },
            },
          ],
        },
      ],
      quality_report: {
        overall_score: 85,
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
  };
}

function findButton(wrapper: VueWrapper, label: string) {
  return wrapper.findAll('button').find((btn) => btn.text().trim() === label);
}

afterEach(() => {
  while (mountedWrappers.length > 0) {
    mountedWrappers.pop()?.unmount();
  }
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('isIdentityQuad', () => {
  it('accepts identity and epsilon-perturbed quads and rejects warped quads', () => {
    expect(isIdentityQuad(defaultQuadForRect(1, 1))).toBe(true);

    const withinEpsilon: QuadPoints = [
      { x: 0.004, y: 0.002 },
      { x: 0.996, y: 0.003 },
      { x: 0.998, y: 0.997 },
      { x: 0.003, y: 0.996 },
    ];
    expect(isIdentityQuad(withinEpsilon)).toBe(true);

    const warped: QuadPoints = [
      { x: 0.02, y: 0 },
      { x: 1, y: 0 },
      { x: 1, y: 1 },
      { x: 0, y: 1 },
    ];
    expect(isIdentityQuad(warped)).toBe(false);
    expect(isIdentityQuad(warped, 0.025)).toBe(true);
    expect(isIdentityQuad(warped, 0.015)).toBe(false);
  });
});

describe('estimateBookCurvatureField', () => {
  it('recovers non-zero curve polarity and magnitude for synthetic curved lines', () => {
    const width = 240;
    const height = 320;
    const downwardArc = buildSyntheticInkBuffer(width, height, 60);
    const downwardField = estimateBookCurvatureField(downwardArc, width, height);

    expect(downwardField.pass1Bands.length).toBeGreaterThan(0);
    expect(downwardField.maxShiftPx).toBeGreaterThan(2.0);

    const leftDown = downwardField.evaluateShiftNormalized(0.2, 0.5) * height;
    const centerDown = downwardField.evaluateShiftNormalized(0.5, 0.5) * height;
    const rightDown = downwardField.evaluateShiftNormalized(0.8, 0.5) * height;

    expect(leftDown).toBeGreaterThan(centerDown + 2.0);
    expect(rightDown).toBeGreaterThan(centerDown + 2.0);
    // Expected sag difference across u=0.3 is 60 * 0.3^2 = 5.4 px
    const measuredSag = (leftDown + rightDown) * 0.5 - centerDown;
    expect(measuredSag).toBeGreaterThan(3.0);
    expect(measuredSag).toBeLessThan(9.0);

    const upwardArc = buildSyntheticInkBuffer(width, height, -60);
    const upwardField = estimateBookCurvatureField(upwardArc, width, height);

    const leftUp = upwardField.evaluateShiftNormalized(0.2, 0.5) * height;
    const centerUp = upwardField.evaluateShiftNormalized(0.5, 0.5) * height;
    const rightUp = upwardField.evaluateShiftNormalized(0.8, 0.5) * height;

    expect(leftUp).toBeLessThan(centerUp - 2.0);
    expect(rightUp).toBeLessThan(centerUp - 2.0);
  });

  it('produces near-zero shift on flat lines and zero shift on blank ink maps', () => {
    const width = 240;
    const height = 320;
    const flatInk = buildSyntheticInkBuffer(width, height, 0);
    const flatField = estimateBookCurvatureField(flatInk, width, height);

    expect(flatField.maxShiftPx).toBeLessThan(2.0);

    const blankField = estimateBookCurvatureField(new Float32Array(width * height), width, height);
    expect(blankField.maxShiftPx).toBe(0);
    expect(blankField.evaluateShiftNormalized(0.25, 0.5)).toBe(0);
  });
});

function buildSyntheticCurvedSheetLuma(
  width: number,
  height: number,
  corners: QuadPoints,
  edgeBowPx: number,
): Float32Array {
  const luma = new Float32Array(width * height);
  luma.fill(35);

  const [tl, tr, br, bl] = corners;
  const scaleX = width - 1;
  const scaleY = height - 1;

  for (let y = 0; y < height; y += 1) {
    const ny = y / scaleY;
    for (let x = 0; x < width; x += 1) {
      const nx = x / scaleX;

      // Approximate parametric bounds along curved sheet edges.
      const leftBound = tl.x + (bl.x - tl.x) * ny - (edgeBowPx / scaleX) * Math.sin(Math.PI * ny);
      const rightBound = tr.x + (br.x - tr.x) * ny + (edgeBowPx / scaleX) * Math.sin(Math.PI * ny);
      if (nx < leftBound || nx > rightBound) {
        continue;
      }

      const u = (nx - leftBound) / Math.max(1e-6, rightBound - leftBound);
      const topBound = tl.y + (tr.y - tl.y) * u + (edgeBowPx / scaleY) * Math.sin(Math.PI * u);
      const bottomBound = bl.y + (br.y - bl.y) * u + (edgeBowPx / scaleY) * Math.sin(Math.PI * u);
      if (ny < topBound || ny > bottomBound) {
        continue;
      }

      const v = (ny - topBound) / Math.max(1e-6, bottomBound - topBound);
      // Paint faint dark horizontal bars inside the sheet to mimic printed lines.
      const isInk = u > 0.14 && u < 0.86 && v > 0.12 && v < 0.88 && Math.floor(v * 20) % 2 === 1 && (v * 20) % 1 < 0.35;
      luma[y * width + x] = isInk ? 70 : 235;
    }
  }

  return luma;
}

describe('detectDocumentSheet', () => {
  it('detects a skewed and curved bright sheet on a dark slate background', () => {
    const width = 260;
    const height = 320;
    const expectedCorners: QuadPoints = [
      { x: 0.18, y: 0.14 },
      { x: 0.8, y: 0.1 },
      { x: 0.86, y: 0.86 },
      { x: 0.12, y: 0.88 },
    ];
    const luma = buildSyntheticCurvedSheetLuma(width, height, expectedCorners, 10);

    const sheet = detectDocumentSheet(luma, width, height);
    expect(sheet).not.toBeNull();
    if (sheet === null) {
      return;
    }

    expect(sheet.top).toHaveLength(65);
    expect(sheet.bottom).toHaveLength(65);
    expect(sheet.left).toHaveLength(65);
    expect(sheet.right).toHaveLength(65);

    for (let i = 0; i < 4; i += 1) {
      const actual = sheet.corners[i];
      const expected = expectedCorners[i];
      expect(actual).toBeDefined();
      expect(expected).toBeDefined();
      if (actual === undefined || expected === undefined) {
        continue;
      }
      expect(Math.abs(actual.x - expected.x)).toBeLessThan(0.03);
      expect(Math.abs(actual.y - expected.y)).toBeLessThan(0.03);
    }

    // Endpoints stay pinned to the detected corners.
    expect(sheet.top[0]).toEqual(sheet.corners[0]);
    expect(sheet.left[0]).toEqual(sheet.corners[0]);
    expect(sheet.top[64]).toEqual(sheet.corners[1]);
    expect(sheet.right[0]).toEqual(sheet.corners[1]);
    expect(sheet.bottom[64]).toEqual(sheet.corners[2]);
    expect(sheet.right[64]).toEqual(sheet.corners[2]);
    expect(sheet.bottom[0]).toEqual(sheet.corners[3]);
    expect(sheet.left[64]).toEqual(sheet.corners[3]);

    // Midpoint of the bowed top edge lies strictly below the straight TL-TR chord.
    const topMid = sheet.top[32];
    const topChordY = (sheet.corners[0].y + sheet.corners[1].y) * 0.5;
    expect(topMid).toBeDefined();
    expect((topMid?.y ?? 0) - topChordY).toBeGreaterThan(0.015);
  });

  it('returns null for full-bleed white images and tiny images below 40x40', () => {
    const fullBleed = new Float32Array(260 * 320);
    fullBleed.fill(250);
    expect(detectDocumentSheet(fullBleed, 260, 320)).toBeNull();

    const lowContrastCorners: QuadPoints = [
      { x: 0.2, y: 0.2 },
      { x: 0.8, y: 0.2 },
      { x: 0.8, y: 0.8 },
      { x: 0.2, y: 0.8 },
    ];
    const lowContrast = buildSyntheticCurvedSheetLuma(200, 240, lowContrastCorners, 0).map((v) =>
      v > 120 ? 205 : 175,
    );
    expect(detectDocumentSheet(new Float32Array(lowContrast), 200, 240)).toBeNull();

    const tiny = buildSyntheticCurvedSheetLuma(39, 39, lowContrastCorners, 0);
    expect(detectDocumentSheet(tiny, 39, 39)).toBeNull();
  });
});

describe('OcrResultSplitView dewarp controls', () => {
  it('enforces mutual exclusivity with Re-OCR region and emits auto_flatten, perspective, and revert payloads', async () => {
    const wrapper = track(
      mount(OcrResultSplitView, {
        props: {
          scan: makeScanFixture(),
        },
        attachTo: document.body,
      }),
    );

    const reocrBtn = findButton(wrapper, 'Re-OCR region');
    const dewarpBtn = findButton(wrapper, 'Dewarp');
    expect(reocrBtn).toBeDefined();
    expect(dewarpBtn).toBeDefined();
    expect(dewarpBtn?.attributes('aria-pressed')).toBe('false');

    // Enable Re-OCR mode first, then Dewarp should disable it
    await reocrBtn?.trigger('click');
    await nextTick();
    expect(reocrBtn?.attributes('aria-pressed')).toBe('true');

    await dewarpBtn?.trigger('click');
    await nextTick();
    expect(dewarpBtn?.attributes('aria-pressed')).toBe('true');
    expect(reocrBtn?.attributes('aria-pressed')).toBe('false');
    expect(wrapper.find('.ocr-sv-dewarp-bar').exists()).toBe(true);
    expect(wrapper.find('.ocr-sv-page-canvas').classes()).toContain('ocr-sv-dewarp-active');

    // Auto-flatten emits book_page auto_flatten payload
    const autoBtn = findButton(wrapper, 'Auto-flatten');
    expect(autoBtn).toBeDefined();
    await autoBtn?.trigger('click');
    expect(wrapper.emitted('dewarp-apply')?.[0]).toEqual([
      {
        page: 1,
        mode: 'auto_flatten',
        quad: null,
        profile: 'book_page',
      },
    ]);

    // Reveal 4-corner perspective handles, nudge top-left handle via keyboard, and apply
    const perspectiveBtn = findButton(wrapper, '4-corner perspective');
    expect(perspectiveBtn).toBeDefined();
    await perspectiveBtn?.trigger('click');
    await nextTick();
    expect(perspectiveBtn?.attributes('aria-pressed')).toBe('true');

    const handles = wrapper.findAll('.ocr-sv-dewarp-handle');
    expect(handles).toHaveLength(4);
    await handles[0]?.trigger('keydown', { key: 'ArrowRight' });
    await handles[0]?.trigger('keydown', { key: 'ArrowDown', shiftKey: true });
    await nextTick();
    expect(handles[0]?.attributes('aria-label')).toContain('x 1%, y 5%');

    const applyPerspectiveBtn = findButton(wrapper, 'Apply perspective');
    expect(applyPerspectiveBtn).toBeDefined();
    await applyPerspectiveBtn?.trigger('click');

    const secondApply = wrapper.emitted('dewarp-apply')?.[1]?.[0] as
      | { page: number; mode: string; profile: string; quad: QuadPoints | null }
      | undefined;
    expect(secondApply?.page).toBe(1);
    expect(secondApply?.mode).toBe('perspective');
    expect(secondApply?.profile).toBe('mobile_photo');
    expect(secondApply?.quad?.[0].x).toBeCloseTo(0.01, 5);
    expect(secondApply?.quad?.[0].y).toBeCloseTo(0.05, 5);

    // Reset corners restores unit quad
    const resetBtn = findButton(wrapper, 'Reset corners');
    await resetBtn?.trigger('click');
    await nextTick();
    expect(wrapper.findAll('.ocr-sv-dewarp-handle')[0]?.attributes('aria-label')).toContain('x 0%, y 0%');

    // Escape exits dewarp mode and restores focus to Dewarp toggle
    const doneBtn = findButton(wrapper, 'Done');
    (doneBtn?.element as HTMLButtonElement | undefined)?.focus();
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    await nextTick();
    expect(dewarpBtn?.attributes('aria-pressed')).toBe('false');
    expect(document.activeElement).toBe(dewarpBtn?.element);

    // Enabling Re-OCR while Dewarp is open closes Dewarp
    await dewarpBtn?.trigger('click');
    await nextTick();
    expect(dewarpBtn?.attributes('aria-pressed')).toBe('true');
    await reocrBtn?.trigger('click');
    await nextTick();
    expect(reocrBtn?.attributes('aria-pressed')).toBe('true');
    expect(dewarpBtn?.attributes('aria-pressed')).toBe('false');

    // Dewarped state shows badge and Revert original button
    await wrapper.setProps({ isDewarped: true });
    await nextTick();
    expect(wrapper.find('.ocr-sv-dewarp-badge').text()).toBe('Dewarped');
    const revertBtn = findButton(wrapper, 'Revert original');
    expect(revertBtn).toBeDefined();
    await revertBtn?.trigger('click');
    expect(wrapper.emitted('dewarp-revert')).toEqual([[{ page: 1 }]]);

    // Working state disables dewarp action buttons and announces working copy
    await wrapper.setProps({ isDewarping: true });
    await nextTick();
    expect(wrapper.find('.ocr-sv-dewarp-bar').text()).toContain('Dewarping page…');
    expect(dewarpBtn?.attributes('disabled')).toBeDefined();
    expect(findButton(wrapper, 'Revert original')?.attributes('disabled')).toBeDefined();
  });
});

function stubCanvasForDewarpTests(): {
  revokeMock: ReturnType<typeof vi.fn>;
  createUrlMock: ReturnType<typeof vi.fn>;
} {
  const createUrlMock = vi.fn(() => 'blob:mock-dewarped-preview');
  const revokeMock = vi.fn();
  vi.stubGlobal('URL', {
    ...URL,
    createObjectURL: createUrlMock,
    revokeObjectURL: revokeMock,
  });

  const makeImageData = (w: number, h: number): ImageData => ({
    width: w,
    height: h,
    colorSpace: 'srgb',
    data: new Uint8ClampedArray(w * h * 4).fill(255),
  });

  vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockImplementation(
    () =>
      ({
        save: vi.fn(),
        restore: vi.fn(),
        clearRect: vi.fn(),
        translate: vi.fn(),
        rotate: vi.fn(),
        drawImage: vi.fn(),
        getImageData: (_x: number, _y: number, w: number, h: number) => makeImageData(w, h),
        createImageData: (w: number, h: number) => makeImageData(w, h),
        putImageData: vi.fn(),
      }) as unknown as CanvasRenderingContext2D,
  );

  vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(function (cb, type) {
    cb(new Blob(['fake-png'], { type: type ?? 'image/png' }));
  });

  return { revokeMock, createUrlMock };
}

describe('OcrPreprocessCanvas dewarp fallback', () => {
  it('falls back to local auto-dewarp on 404 preview_not_found and surfaces 500 errors', async () => {
    const { createUrlMock } = stubCanvasForDewarpTests();
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({ code: 'preview_not_found', message: 'Preview missing' }),
          { status: 404, headers: { 'Content-Type': 'application/json' } },
        ),
      )
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({ code: 'server_error', message: 'Backend failure' }),
          { status: 500, headers: { 'Content-Type': 'application/json' } },
        ),
      );
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = track(
      mount(OcrPreprocessCanvas, {
        props: {
          imageUrl: 'https://example.test/page-1.png',
          scanId: 'scan-missing-preview',
        },
      }),
    );

    const dewarpTool = findButton(wrapper, 'Dewarp');
    await dewarpTool?.trigger('click');
    await nextTick();

    const autoBtn = findButton(wrapper, 'Auto-flatten');
    expect(autoBtn).toBeDefined();
    await autoBtn?.trigger('click');
    await flushPromises();

    expect(fetchMock).toHaveBeenCalledTimes(1);
    const requestInit = fetchMock.mock.calls[0]?.[1];
    expect(JSON.parse(String(requestInit?.body))).toMatchObject({ profile: 'book_page' });
    expect(createUrlMock).toHaveBeenCalledTimes(1);
    expect(wrapper.emitted('apply')?.[0]).toEqual([
      expect.objectContaining({
        profile: 'book_page',
        previewUrl: 'blob:mock-dewarped-preview',
      }),
    ]);

    // Non-404 error must surface in role="alert" instead of falling back locally.
    await autoBtn?.trigger('click');
    await flushPromises();
    expect(wrapper.find('[role="alert"]').text()).toContain('Backend failure');
    expect(createUrlMock).toHaveBeenCalledTimes(1);
  });

  it('runs local perspective warp when scanId is null and quad corners are moved', async () => {
    const { createUrlMock } = stubCanvasForDewarpTests();
    const fetchMock = vi.fn<typeof fetch>();
    vi.stubGlobal('fetch', fetchMock);

    const wrapper = track(
      mount(OcrPreprocessCanvas, {
        props: {
          imageUrl: 'https://example.test/page-2.png',
          scanId: null,
        },
      }),
    );

    await findButton(wrapper, 'Dewarp')?.trigger('click');
    await nextTick();

    const firstHandle = wrapper.findAll('.ocr-pp-corner-handle')[0];
    await firstHandle?.trigger('keydown', { key: 'ArrowRight', shiftKey: true });
    await nextTick();

    await findButton(wrapper, 'Apply')?.trigger('click');
    await flushPromises();

    expect(fetchMock).not.toHaveBeenCalled();
    expect(createUrlMock).toHaveBeenCalledTimes(1);
    expect(wrapper.emitted('apply')?.[0]).toEqual([
      expect.objectContaining({
        previewUrl: 'blob:mock-dewarped-preview',
      }),
    ]);
  });
});
