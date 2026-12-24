/**
 * Default English UI strings mirroring `resources/lang/en/ocr.php` plus merge helper.
 */

import type { OcrTranslations, ResolvedOcrTranslations } from '../types';

export type PartialOcrTranslations = {
  title?: string;
  privacy?: Partial<OcrTranslations['privacy']>;
  consent?: Partial<OcrTranslations['consent']>;
  errors?: Partial<OcrTranslations['errors']>;
  quality?: Partial<OcrTranslations['quality']>;
  validation?: Partial<OcrTranslations['validation']>;
  actions?: Partial<OcrTranslations['actions']>;
  triage?: Partial<ResolvedOcrTranslations['triage']>;
  batch?: Partial<ResolvedOcrTranslations['batch']>;
  palette?: Partial<ResolvedOcrTranslations['palette']>;
  templates?: Partial<ResolvedOcrTranslations['templates']>;
  ai?: Partial<ResolvedOcrTranslations['ai']>;
  viewer?: Partial<ResolvedOcrTranslations['viewer']>;
  mapper?: Partial<ResolvedOcrTranslations['mapper']>;
  camera?: Partial<ResolvedOcrTranslations['camera']>;
  inspector?: Partial<ResolvedOcrTranslations['inspector']>;
  voice?: Partial<ResolvedOcrTranslations['voice']>;
  capture?: Partial<ResolvedOcrTranslations['capture']>;
};

export const DEFAULT_OCR_TRANSLATIONS: ResolvedOcrTranslations = {
  title: 'Anagnosis OCR',
  privacy: {
    browser: 'Browser Only',
    local_server: 'Local Server',
    self_hosted: 'Self-Hosted AI',
    external: 'External AI',
    disabled: 'AI Disabled',
    consent_required: 'Consent Required',
    offline_badge: 'Processed locally — no data leaves this server.',
    browser_badge: 'Processed on your device — no image leaves your browser.',
    self_hosted_badge: 'Processed by a self-hosted AI service.',
    external_badge: 'Processed by an external AI provider (:provider).',
  },
  consent: {
    title: 'External AI Processing Consent',
    description: 'Review the data that will be sent to :provider before continuing.',
    provider_label: 'Provider',
    locality_label: 'Data locality',
    region_label: 'Endpoint region',
    policy_label: 'Privacy policy',
    payload_preview: 'Payload preview',
    payload_size: 'Payload size: :bytes bytes',
    estimated_tokens: 'Estimated tokens: :tokens',
    estimated_cost: 'Estimated cost: :cost',
    pii_warning:
      'Potential personal data detected (:count items). Consider redacting or enabling pseudonymization before sending.',
    pseudonymize_label: 'Pseudonymize detected personal data before sending',
    sensitive_stripped_note:
      'Fields marked as sensitive are always stripped before external processing.',
    confirm_checkbox: 'I understand and consent to sending this content to :provider.',
    confirm_button: 'Confirm & Send',
    cancel_button: 'Cancel',
    open_redaction: 'Redact First',
  },
  errors: {
    ai_disabled: 'AI assistance is currently disabled.',
    ai_consent_required: 'Explicit user consent is required for this AI provider.',
    privacy_boundary_escalation: 'Cannot fall back to a lower-privacy data locality.',
    ai_context_budget_exceeded: 'The selected content exceeds the provider context budget.',
    ai_quota_exceeded: 'Daily AI usage quota has been reached.',
    pdf_password_required: 'This PDF is password protected.',
    binary_not_found: 'Required OCR binary ":binary" was not found.',
    unsupported_format: 'The uploaded file format is not supported.',
    file_too_large: 'The uploaded file exceeds the maximum allowed size of :max KB.',
    too_many_pages: 'The document exceeds the maximum allowed limit of :max pages.',
    redaction_verification_failed: 'Redaction verification failed; the output file was withheld.',
    optimistic_lock_conflict:
      'This item was updated by another reviewer. Reload the latest version before saving.',
    warnings_unacknowledged: 'Please acknowledge the warnings before committing.',
    scan_failed: 'OCR processing failed. Please try again or choose another driver.',
    provider_error: 'The AI provider failed to complete the request.',
  },
  quality: {
    overall_score: 'Document quality score: :score/100',
    low_dpi: 'Low resolution detected (~:dpi DPI). Aim for 300 DPI for best accuracy.',
    skewed: 'Page appears tilted (:angle°). Try applying deskew before scanning.',
    low_contrast: 'Low contrast detected. Increasing contrast may improve text recognition.',
    uneven_lighting: 'Uneven lighting or shadows detected across the page.',
    blurry: 'Image appears slightly blurry. Retake the photo with steady focus if possible.',
    blank_candidate: 'Blank page candidate — Skip?',
    oversized_downscaled: 'Oversized page was safely downscaled to fit processing limits.',
    low_confidence: 'Low recognition confidence on this section. Please verify manually.',
    good: 'Good scan quality.',
  },
  validation: {
    parse_error: 'Could not parse ":value" for :field.',
    invalid_date: 'Could not parse ":value" as a valid date.',
    invalid_number: 'Could not parse ":value" as a valid number.',
    invalid_bbox: 'Bounding box coordinates must be normalized between 0.0 and 1.0.',
    pii_anchor_warning:
      'This anchor region appears to contain personal data and may cause template matching issues.',
    schema_drift_field_removed: 'Target field ":field" was removed — remap or delete this zone.',
    math_mismatch: 'Computed sum (:computed) does not match reported value (:expected).',
    duplicate_detected: 'A record with the same identifier already exists.',
    acknowledge_warnings: 'Acknowledge warnings and save',
    jump_to_next_error: 'Jump to next error',
  },
  actions: {
    scan: 'Scan Document',
    cancel: 'Cancel',
    retry: 'Retry',
    discard: 'Discard',
    apply: 'Apply',
    save: 'Save',
    save_as_template: 'Save as Template',
    commit: 'Commit',
    undo: 'Undo',
    export: 'Export',
    redact: 'Redact',
    reload_latest: 'Reload Latest',
    unlock_pdf: 'Unlock PDF',
    clear_template: 'Clear Template',
  },
  triage: {
    title: 'Page Triage',
    empty: 'No pages available for triage.',
    collate_duplex: 'Collate duplex',
    blank_badge: 'Blank candidate',
    skip_page: 'Skip',
    include_page: 'Include',
    skipped: 'Skipped',
    move_left: 'Move earlier',
    move_right: 'Move later',
    split_after: 'Split after',
  },
  batch: {
    title: 'Batch Review Inbox',
    empty: 'No items in this batch queue.',
    loading: 'Loading batch queue…',
    approve_and_next: 'Approve & Next',
    delete_and_next: 'Delete & Next',
    add_note: 'Add note',
    note_field_label: 'Field',
    note_text_label: 'Reviewer note',
    notes_title: 'Reviewer notes',
    no_notes: 'No reviewer notes yet.',
    lock_active: 'Lock active',
    conflict_title: 'Version conflict detected',
    shortcuts_hint: 'Shortcuts: J next, K previous, A approve',
    open_tabs_label: 'Open review tabs',
    close_tab: 'Close tab',
    completed_banner: 'All items in this batch have been reviewed.',
  },
  palette: {
    title: 'Command palette',
    placeholder: 'Search commands…',
    empty: 'No matching commands found.',
    close: 'Close',
    matches_one: ':count command found.',
    matches_many: ':count commands found.',
  },
  templates: {
    variants_title: 'Variants',
    variants_empty: 'No template variants defined yet.',
    variant_label_placeholder: 'Variant label',
    create_variant: 'Create variant',
    delete_variant: 'Delete variant',
    drift_heatmap: 'Drift heatmap',
    update_zone: 'Update zone',
    simulator_title: 'Impact simulator',
    run_simulation: 'Run simulation',
    simulating: 'Simulating…',
    ai_draft: 'Draft with AI',
    ai_drafting: 'Drafting…',
  },
  ai: {
    diff_title: 'Suggested changes',
    accept_hunk: 'Accept',
    reject_hunk: 'Reject',
    apply_accepted: 'Apply accepted',
    saved_prompts: 'Saved prompts',
    load_saved_prompts: 'Load saved prompts',
    save_prompt: 'Save prompt',
    delete_prompt: 'Delete prompt',
    prompt_label_placeholder: 'Prompt label',
    token_estimate: '~:tokens tokens',
    cost_estimate: 'Est. $:cost',
    unverified_badge: 'Unverified on page',
    compare_title: 'Compare providers',
    compare_button: 'Compare providers',
    compare_close: 'Close comparison',
    comparing: 'Comparing providers…',
    compare_empty: 'Select providers and run comparison to review outputs side by side.',
    compare_run: 'Run compare',
    compare_select_providers: 'Providers to compare',
    compare_browser_ready: 'On-device AI ready',
    compare_consent_required: 'Consent required',
    compare_client_only: 'Client only',
    compare_unavailable: 'Unavailable',
    compare_forbidden: 'Not allowed',
    compare_completed: 'Completed',
    compare_error: 'Error',
    compare_latency: ':ms ms',
    compare_tokens: ':in in / :out out tokens',
    compare_stripped: 'Stripped: :fields',
    compare_apply: 'Apply',
    compare_review_consent_retry: 'Review consent & retry',
    compare_max_providers: 'Select up to :max providers to compare.',
    compare_action_label: 'Compare action',
    compare_action_none: 'Use prompt',
    compare_closed: 'Provider comparison closed.',
    compare_applied: 'Applied comparison result.',
    compare_no_results: 'Comparison returned no results.',
    compare_completed_one: 'Comparison completed for :count provider.',
    compare_completed_many: 'Comparison completed for :count providers.',
  },
  viewer: {
    line_strips: 'Line strips',
    font_label: 'Reading font',
    font_default: 'Default',
    font_mono: 'Monospace',
    font_dyslexic: 'Readable spacing',
    minimap: 'Minimap',
    reocr_region: 'Re-OCR region',
    reocr_active_word: 'Re-OCR selected word',
    reocr_hint: 'Drag on the page to re-OCR a region, or select a word and press Re-OCR selected word.',
    reocr_draw_banner: 'Draw a box on the document preview to extract text. Press Esc to cancel.',
    reocr_drawn_badge: 'Drawn region',
    reocr_drawn_status: 'Drawn region highlighted on page :page.',
    reocr_cancel_drawing: 'Cancel drawing',
    reocr_clear_box: 'Clear box',
    dewarp_toggle: 'Dewarp',
    dewarp_auto_flatten: 'Auto-flatten',
    dewarp_auto_book: 'Auto-flatten (book curve)',
    dewarp_perspective: '4-corner perspective',
    dewarp_apply: 'Apply perspective',
    dewarp_reset_corners: 'Reset corners',
    dewarp_revert: 'Revert original',
    dewarp_cancel: 'Done',
    dewarp_banner:
      'Flatten curved book pages automatically or drag the 4 corners to correct perspective.',
    dewarp_applied_badge: 'Dewarped',
    dewarp_working: 'Dewarping page…',
  },
  mapper: {
    open_sheet: 'Open mapper',
    close_sheet: 'Close mapper',
    draft_available: 'An autosaved draft is available for this record.',
    restore_draft: 'Restore draft',
    discard_draft: 'Discard draft',
  },
  camera: {
    title: 'Camera capture',
    capture: 'Capture',
    capturing: 'Capturing burst…',
    cancel: 'Cancel',
    fallback_upload: 'Upload photo',
    flip_camera: 'Switch camera',
    unavailable: 'Live camera is unavailable on this device. Upload a photo instead.',
    permission_denied: 'Camera permission was denied. Upload a photo instead.',
    starting: 'Starting camera…',
    quality_sharp: 'Sharp',
    quality_blurry: 'Blurry — hold steady',
    quality_glare: 'Glare detected',
    quality_low_light: 'Low light',
    burst_hint: 'Burst mode captures :count frames and keeps the sharpest image.',
    metrics_sharpness: 'Sharpness: :value',
    metrics_glare: 'Glare: :percent%',
    selected_frame: 'Selected frame :index of :total',
    retry_camera: 'Retry camera',
    preview_active: 'Camera preview active.',
    preview_label: 'Live camera preview',
    cancelled: 'Camera capture cancelled.',
    photo_selected: 'Photo selected.',
  },
  inspector: {
    title: 'Pipeline Inspector',
    debug_only_badge: 'Debug only',
    locality_label: 'Locality',
    driver_label: 'Driver',
    engine_label: 'Engine',
    cache_label: 'Cache',
    cache_hit: 'Cache hit',
    cache_miss: 'Cache miss',
    retries_label: 'Retries',
    total_duration: 'Total duration',
    stages_label: 'Stage timings',
    no_stages: 'No stage timings recorded.',
    snapshots_label: 'Stage snapshots',
    snapshot_toggle: 'Show details',
    snapshot_hide: 'Hide details',
    snapshot_preview_alt: 'Preview snapshot for :stage',
    status_cached: 'Cached',
    status_skipped: 'Skipped',
    status_failed: 'Failed',
    status_completed: 'Completed',
    snapshot_collapsed: 'Collapsed snapshot :stage.',
    snapshot_expanded: 'Expanded snapshot :stage.',
  },
  voice: {
    play: 'Read aloud',
    pause: 'Pause',
    resume: 'Resume',
    stop: 'Stop',
    rate_label: 'Speed',
    unsupported: 'Speech synthesis is not supported in this browser.',
    speaking: 'Reading aloud',
    paused: 'Paused',
    idle: 'Stopped',
    pause_error: 'Unable to pause speech synthesis.',
    resume_error: 'Unable to resume speech synthesis.',
    start_error: 'Unable to start speech synthesis.',
    synthesis_error: 'Speech synthesis error: :code.',
  },
  capture: {
    qr_handoff: 'Scan from mobile',
    zero_server_image: 'Zero-server-image mode',
    zero_server_image_hint: 'Keep source images on this device and avoid server image storage.',
    zero_server_image_browser_notice:
      'Zero-server-image mode routes scans through on-device Browser WASM so raw images never leave your browser.',
  },
};

function mergeSection<T extends Record<string, string>>(
  base: T,
  overrides: Partial<T> | undefined,
): T {
  if (overrides === undefined) {
    return { ...base };
  }

  const merged: Record<string, string> = { ...base };

  for (const key of Object.keys(base)) {
    const candidate = overrides[key as keyof T];
    if (typeof candidate === 'string') {
      merged[key] = candidate;
    }
  }

  return merged as T;
}

export function resolveTranslations(
  overrides?: PartialOcrTranslations | null,
): ResolvedOcrTranslations {
  if (overrides === undefined || overrides === null) {
    return {
      title: DEFAULT_OCR_TRANSLATIONS.title,
      privacy: { ...DEFAULT_OCR_TRANSLATIONS.privacy },
      consent: { ...DEFAULT_OCR_TRANSLATIONS.consent },
      errors: { ...DEFAULT_OCR_TRANSLATIONS.errors },
      quality: { ...DEFAULT_OCR_TRANSLATIONS.quality },
      validation: { ...DEFAULT_OCR_TRANSLATIONS.validation },
      actions: { ...DEFAULT_OCR_TRANSLATIONS.actions },
      triage: { ...DEFAULT_OCR_TRANSLATIONS.triage },
      batch: { ...DEFAULT_OCR_TRANSLATIONS.batch },
      palette: { ...DEFAULT_OCR_TRANSLATIONS.palette },
      templates: { ...DEFAULT_OCR_TRANSLATIONS.templates },
      ai: { ...DEFAULT_OCR_TRANSLATIONS.ai },
      viewer: { ...DEFAULT_OCR_TRANSLATIONS.viewer },
      mapper: { ...DEFAULT_OCR_TRANSLATIONS.mapper },
      camera: { ...DEFAULT_OCR_TRANSLATIONS.camera },
      inspector: { ...DEFAULT_OCR_TRANSLATIONS.inspector },
      voice: { ...DEFAULT_OCR_TRANSLATIONS.voice },
      capture: { ...DEFAULT_OCR_TRANSLATIONS.capture },
    };
  }

  return {
    title: typeof overrides.title === 'string' ? overrides.title : DEFAULT_OCR_TRANSLATIONS.title,
    privacy: mergeSection(DEFAULT_OCR_TRANSLATIONS.privacy, overrides.privacy),
    consent: mergeSection(DEFAULT_OCR_TRANSLATIONS.consent, overrides.consent),
    errors: mergeSection(DEFAULT_OCR_TRANSLATIONS.errors, overrides.errors),
    quality: mergeSection(DEFAULT_OCR_TRANSLATIONS.quality, overrides.quality),
    validation: mergeSection(DEFAULT_OCR_TRANSLATIONS.validation, overrides.validation),
    actions: mergeSection(DEFAULT_OCR_TRANSLATIONS.actions, overrides.actions),
    triage: mergeSection(DEFAULT_OCR_TRANSLATIONS.triage, overrides.triage),
    batch: mergeSection(DEFAULT_OCR_TRANSLATIONS.batch, overrides.batch),
    palette: mergeSection(DEFAULT_OCR_TRANSLATIONS.palette, overrides.palette),
    templates: mergeSection(DEFAULT_OCR_TRANSLATIONS.templates, overrides.templates),
    ai: mergeSection(DEFAULT_OCR_TRANSLATIONS.ai, overrides.ai),
    viewer: mergeSection(DEFAULT_OCR_TRANSLATIONS.viewer, overrides.viewer),
    mapper: mergeSection(DEFAULT_OCR_TRANSLATIONS.mapper, overrides.mapper),
    camera: mergeSection(DEFAULT_OCR_TRANSLATIONS.camera, overrides.camera),
    inspector: mergeSection(DEFAULT_OCR_TRANSLATIONS.inspector, overrides.inspector),
    voice: mergeSection(DEFAULT_OCR_TRANSLATIONS.voice, overrides.voice),
    capture: mergeSection(DEFAULT_OCR_TRANSLATIONS.capture, overrides.capture),
  };
}

export function formatTranslation(
  template: string,
  params?: Record<string, string | number>,
): string {
  if (params === undefined) {
    return template;
  }

  let output = template;

  for (const [key, value] of Object.entries(params)) {
    output = output.split(`:${key}`).join(String(value));
  }

  return output;
}
