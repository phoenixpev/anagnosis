/**
 * Default English UI strings mirroring `resources/lang/en/ocr.php` plus merge helper.
 */

import type { OcrTranslations } from '../types';

export type PartialOcrTranslations = {
  title?: string;
  privacy?: Partial<OcrTranslations['privacy']>;
  consent?: Partial<OcrTranslations['consent']>;
  errors?: Partial<OcrTranslations['errors']>;
  quality?: Partial<OcrTranslations['quality']>;
  validation?: Partial<OcrTranslations['validation']>;
  actions?: Partial<OcrTranslations['actions']>;
};

export const DEFAULT_OCR_TRANSLATIONS: OcrTranslations = {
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
): OcrTranslations {
  if (overrides === undefined || overrides === null) {
    return {
      title: DEFAULT_OCR_TRANSLATIONS.title,
      privacy: { ...DEFAULT_OCR_TRANSLATIONS.privacy },
      consent: { ...DEFAULT_OCR_TRANSLATIONS.consent },
      errors: { ...DEFAULT_OCR_TRANSLATIONS.errors },
      quality: { ...DEFAULT_OCR_TRANSLATIONS.quality },
      validation: { ...DEFAULT_OCR_TRANSLATIONS.validation },
      actions: { ...DEFAULT_OCR_TRANSLATIONS.actions },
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
