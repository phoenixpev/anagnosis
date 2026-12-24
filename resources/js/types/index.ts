/**
 * @phoenixpev/anagnosis — Shared TypeScript contracts.
 * All keys and string union literals use strictly snake_case to match PHP DTOs & HTTP payloads.
 */

export const ANAGNOSIS_VERSION = '0.1.0' as const;

export type DataLocality = 'browser' | 'local_server' | 'self_hosted' | 'external';

export type OcrProfile =
  | 'fast_draft'
  | 'balanced'
  | 'mobile_photo'
  | 'thermal_receipt'
  | 'book_page'
  | 'screenshot'
  | 'archival_high_accuracy';

export type PageSourceType = 'native_pdf_text' | 'ocr_image' | 'acroform' | 'embedded_xml';

export type PdfTextLayerMode = 'skip' | 'redo' | 'force';

export type ContextScope = 'text_only' | 'selected_excerpt' | 'image_and_text';

export type ExportFormat =
  | 'txt'
  | 'md'
  | 'json'
  | 'csv'
  | 'tsv'
  | 'xlsx'
  | 'pdf'
  | 'pdfa'
  | 'hocr'
  | 'alto'
  | 'page_xml'
  | 'vcf'
  | 'ics'
  | 'audit_pdf';

export type ReadingDirection = 'ltr' | 'rtl';

export interface PrivacyProfile {
  provider_name: string;
  locality: DataLocality;
  requires_consent: boolean;
  endpoint_region: string | null;
  privacy_policy_url: string | null;
  pricing_hint?: string | null;
}

/** Normalized bounding box where all coordinates are ratios in [0.0, 1.0]. */
export interface BoundingBox {
  x: number;
  y: number;
  w: number;
  h: number;
}

export interface OcrWord {
  text: string;
  confidence: number;
  bbox: BoundingBox;
  is_handwritten_suspect?: boolean;
  is_strikethrough?: boolean;
  is_inverted?: boolean;
  font_size_estimate?: number | null;
  is_bold_estimate?: boolean;
  reading_direction?: ReadingDirection;
}

export interface OcrLine {
  text: string;
  confidence: number;
  bbox: BoundingBox;
  words: OcrWord[];
  reading_direction?: ReadingDirection;
}

export interface OcrBlock {
  text: string;
  confidence: number;
  bbox: BoundingBox;
  lines: OcrLine[];
  block_type?:
    | 'paragraph'
    | 'heading'
    | 'table'
    | 'list'
    | 'header'
    | 'footer'
    | 'sidebar'
    | 'footnote'
    | 'figure'
    | 'barcode'
    | (string & {});
  reading_direction?: ReadingDirection;
  column_index?: number;
}

export interface OcrPageResult {
  page_number: number;
  width_px: number;
  height_px: number;
  source_type: PageSourceType;
  is_blank_candidate: boolean;
  ink_coverage_ratio: number;
  orientation_degrees: number;
  average_confidence: number;
  blocks: OcrBlock[];
  lines: OcrLine[];
  words: OcrWord[];
}

export interface DocumentQualityReport {
  overall_score: number;
  estimated_dpi: number;
  skew_angle_degrees: number;
  contrast_ratio: number;
  lighting_variance: number;
  blur_score: number;
  ink_coverage_ratio: number;
  tips: string[];
}

export interface OcrWarning {
  code: string;
  message: string;
  severity?: 'info' | 'warning' | 'error';
  page?: number | null;
  context?: Record<string, unknown>;
}

export interface ExecutionTrace {
  engine: string;
  driver: string;
  data_locality: DataLocality;
  stage_timings_ms: Record<string, number>;
  cache_hit: boolean;
  retry_count: number;
}

export interface TemplateMatchShift {
  dx: number;
  dy: number;
  sx: number;
  sy: number;
}

export interface TemplateMatchCandidate {
  template_id: string;
  name: string;
  score: number;
  text_score: number;
  layout_score: number;
  visual_score: number;
  structure_score: number;
  matched_anchors: string[];
  failed_anchors: string[];
  negative_anchor_triggered: boolean;
}

export interface TemplateMatchResult {
  decision: 'auto_applied' | 'suggested' | 'none' | 'manual';
  applied_template_id: string | null;
  applied_template_name: string | null;
  score: number;
  shift: TemplateMatchShift | null;
  candidates: TemplateMatchCandidate[];
}

export interface OcrBarcodeResult {
  format: string;
  value: string;
  page: number;
  bbox: BoundingBox | null;
}

export interface OcrFigureResult {
  id: string;
  page: number;
  bbox: BoundingBox;
  mime_type?: string | null;
  preview_url?: string | null;
  caption?: string | null;
}

export interface OcrDuplicateReference {
  document_id: string | null;
  scan_id?: string | null;
  file_hash: string;
  similarity?: number;
  reason?: 'file_hash' | 'text_fingerprint' | (string & {});
}

export interface OcrResult {
  id: string;
  text: string;
  markdown: string | null;
  average_confidence: number;
  file_hash: string;
  pages: OcrPageResult[];
  quality_report: DocumentQualityReport;
  structured_payload: Record<string, unknown> | null;
  barcodes: OcrBarcodeResult[];
  figures: OcrFigureResult[];
  template_match: TemplateMatchResult | null;
  extracted_fields: Record<string, unknown>;
  trace: ExecutionTrace;
  duplicate_of: OcrDuplicateReference | null;
  warnings: OcrWarning[];
}

export interface CapabilitiesLimits {
  max_file_size_kb: number;
  max_pdf_pages: number;
  max_image_megapixels: number;
}

export interface DriverCapability {
  available: boolean;
  locality: DataLocality;
  requires_consent: boolean;
  unavailable_reason: string | null;
}

export interface AiActionDescriptor {
  key: string;
  label: string;
  default_scope: ContextScope;
  description: string;
}

export interface AiCapabilities {
  enabled: boolean;
  active_provider: string | null;
  allow_freeform_prompts: boolean;
  allow_image_context: boolean;
  pseudonymize_pii_default: boolean;
  privacy_profile: PrivacyProfile | null;
  consent_policy_hash: string | null;
  actions: AiActionDescriptor[];
  providers: string[];
}

export interface TargetSummary {
  key: string;
  label: string;
  can_create: boolean;
}

export interface CapabilitiesPayload {
  default_driver: string;
  default_profile: OcrProfile;
  workspace_store: 'cache' | 'database';
  limits: CapabilitiesLimits;
  drivers: Record<string, DriverCapability>;
  installed_languages: string[];
  profiles: OcrProfile[];
  ai: AiCapabilities;
  targets: TargetSummary[];
}
