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

export type RetentionPolicy = 'ephemeral' | 'redacted_only' | 'retain_days' | 'permanent';

export type TemplateMode = 'standard' | 'per_page' | 'classification_only';

export type ZoneType =
  | 'anchor'
  | 'negative_anchor'
  | 'field'
  | 'repeating_group'
  | 'redaction'
  | 'margin_mask'
  | 'checkbox'
  | 'signature'
  | 'comb_field'
  | 'color_badge'
  | 'barcode';

export type ExtractionStrategy = 'zone' | 'anchor_relative' | 'regex' | 'table';

export type ExtractionStatus =
  | 'draft'
  | 'needs_review'
  | 'needs_clarification'
  | 'pending_approval'
  | 'committed'
  | 'rejected';

export type BatchStatus = 'pending' | 'processing' | 'ready_for_review' | 'completed' | 'failed';

export type AuditAction =
  | 'scan'
  | 'ai_assist'
  | 'template_draft'
  | 'redaction'
  | 'commit'
  | 'undo'
  | 'gdpr_erase'
  | 'gdpr_export';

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

export interface Point2D {
  x: number;
  y: number;
}

export type QuadPoints = [Point2D, Point2D, Point2D, Point2D];

export interface PixelRect {
  x: number;
  y: number;
  w: number;
  h: number;
}

/** Row-major 3x3 projective transformation matrix. */
export type Matrix3x3 = [
  number,
  number,
  number,
  number,
  number,
  number,
  number,
  number,
  number,
];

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

// ---------------------------------------------------------------------------
// Scan HTTP contracts (§3.7B)
// ---------------------------------------------------------------------------

export type ScanStatus = 'pending' | 'queued' | 'processing' | 'completed' | 'failed';

export interface ScanProgress {
  processed_pages: number;
  total_pages: number;
  percent: number;
}

export type PiiFindingType = 'email' | 'iban' | 'payment_card' | 'national_id' | 'phone' | (string & {});

export interface PiiFinding {
  type: PiiFindingType;
  match_preview: string;
  start_offset: number;
  end_offset: number;
  page: number;
  bbox: BoundingBox | null;
  confidence: number;
}

export interface ScanResponse {
  scan_id: string;
  status: ScanStatus;
  progress: ScanProgress;
  requires_password: boolean;
  original_filename: string;
  preview_urls: Record<string, string>;
  redacted_preview_urls: Record<string, string>;
  pii_findings: PiiFinding[];
  result: OcrResult | null;
}

export interface OcrApiErrorPayload {
  code?: string;
  message?: string;
  scan_id?: string;
  required_provider?: string;
  consent_policy_hash?: string;
  estimated_tokens?: number;
  max_context_tokens?: number;
  locked_by?: string;
  errors?: Record<string, string[]>;
  warnings?: Record<string, TargetSoftWarning[]>;
  [key: string]: unknown;
}

// ---------------------------------------------------------------------------
// AI Assist & SSE contracts (§3.7C)
// ---------------------------------------------------------------------------

export interface AiConsentPayload {
  ai_consent_confirmed: boolean;
  ai_consent_provider: string;
  ai_consent_policy_hash: string;
}

export interface AiAssistRequest extends Partial<AiConsentPayload> {
  provider: string | null;
  action_key: string | null;
  prompt: string | null;
  scope: ContextScope;
  selected_text: string | null;
  page_numbers: number[];
  target_key: string | null;
  pseudonymize_pii: boolean;
  stream: boolean;
}

export interface AiGroundingEntry {
  grounded: boolean;
  matched_word_confidence?: number | null;
  badge?: string | null;
}

export interface AiMetaEventData {
  provider: string;
  locality: DataLocality;
  model: string | null;
  pseudonymized_count: number;
  stripped_sensitive_fields: string[];
  estimated_input_tokens: number;
}

export interface AiDeltaEventData {
  text: string;
}

export interface AiGroundingEventData {
  fields: Record<string, AiGroundingEntry>;
}

export interface AiDoneEventData {
  content: string;
  structured_data: Record<string, unknown> | null;
  input_tokens: number | null;
  output_tokens: number | null;
  audit_log_id: string | null;
  diff_hunks?: DiffHunk[];
  estimated_cost_usd?: number | null;
}

export interface AiDiffEventData {
  hunks: DiffHunk[];
}

export interface AiErrorEventData {
  code: string;
  message: string;
}

export type AiSseEvent =
  | { event: 'meta'; data: AiMetaEventData }
  | { event: 'delta'; data: AiDeltaEventData }
  | { event: 'grounding'; data: AiGroundingEventData }
  | { event: 'diff'; data: AiDiffEventData }
  | { event: 'done'; data: AiDoneEventData }
  | { event: 'error'; data: AiErrorEventData };

export interface DiffHunk {
  id: string;
  start_line: number;
  end_line: number;
  original: string;
  proposed: string;
  status: 'pending' | 'accepted' | 'rejected';
  label?: string | null;
  type?: 'equal' | 'insert' | 'delete' | 'replace';
  original_lines?: string[];
  proposed_lines?: string[];
}

export interface SavedPrompt {
  id: string;
  user_id?: string | number;
  label: string;
  prompt: string;
  default_scope: ContextScope;
  created_at?: string | null;
  updated_at?: string | null;
}

// ---------------------------------------------------------------------------
// OcrTarget Schema, Validation & Commit contracts (§3.7D & §3.7E)
// ---------------------------------------------------------------------------

export interface OcrFieldSchema {
  key: string;
  path?: string;
  label: string;
  type: string;
  required: boolean;
  nullable?: boolean;
  sensitive?: boolean;
  pii?: boolean;
  computed?: boolean;
  default?: unknown;
  options?: Record<string, unknown>;
  rules?: string[];
  help?: string | null;
  help_text?: string | null;
  frontend?: Record<string, unknown>;
}

export type OcrRelationKind = 'belongs_to' | 'has_one' | 'has_many' | 'belongs_to_many';

export interface OcrRelationSchema {
  key: string;
  label: string;
  kind: OcrRelationKind;
  required?: boolean;
  nullable?: boolean;
  allow_create?: boolean;
  display_column?: string;
  search_columns?: string[];
  display_field?: string;
  search_fields?: string[];
  fields?: OcrFieldSchema[];
  min_items?: number | null;
  max_items?: number | null;
}

export interface OcrTargetSchema {
  key: string;
  label: string;
  description?: string | null;
  can_create?: boolean;
  can_update?: boolean;
  supports_upsert?: boolean;
  fields: OcrFieldSchema[];
  relations: OcrRelationSchema[];
  computed_keys?: string[];
  computed_fields?: OcrFieldSchema[];
  sensitive_fields?: string[];
  pii_fields?: string[];
  provenance_enabled?: boolean;
  requires_approval?: boolean;
}

export interface RelationCandidate {
  id: string | number;
  label: string;
  match_score: number;
  matched_on: string;
  metadata?: Record<string, unknown>;
}

export interface ResolvedRelationResult {
  selected_id?: string | number | null;
  selected_ids?: Array<string | number>;
  candidates: RelationCandidate[];
  allow_create?: boolean;
}

export interface ParsedFieldValue {
  raw: unknown;
  normalized: unknown;
  parsed_ok: boolean;
  error?: string;
}

export interface TargetSoftWarning {
  code: string;
  message: string;
}

export interface TargetValidationRequest {
  scan_id: string | null;
  existing_model_id: string | number | null;
  values: Record<string, unknown>;
  field_confidences: Record<string, number>;
  manually_verified_fields: string[];
}

export interface TargetValidationResponse {
  valid: boolean;
  requires_warning_acknowledgement: boolean;
  parsed_values: Record<string, ParsedFieldValue>;
  computed_values: Record<string, unknown>;
  resolved_relations: Record<string, ResolvedRelationResult>;
  errors: Record<string, string[]>;
  warnings: Record<string, TargetSoftWarning[]>;
}

export type ProvenanceSource = 'ocr' | 'template' | 'manual' | 'ai';

export interface ProvenanceEntry {
  page: number;
  bbox: BoundingBox | null;
  raw_text: string;
  confidence: number | null;
  source: ProvenanceSource;
  template_version: number | null;
}

export interface TargetCommitRequest extends TargetValidationRequest {
  acknowledge_warnings: boolean;
  provenance: Record<string, ProvenanceEntry>;
  source_scan_ids: string[];
  idempotency_key: string | null;
  duplicate_resolution: null | 'update_existing' | 'skip';
}

export interface TargetDiffEntry {
  before: unknown;
  after: unknown;
}

export interface TargetCommitResponse {
  status: ExtractionStatus;
  model_type: string;
  model_id: string;
  model_summary: string | null;
  diff: Record<string, TargetDiffEntry> | null;
  undo_token: string | null;
  undo_expires_at: string | null;
  extraction_id: string | null;
  chain_of_custody_hash: string | null;
}

export interface UndoCommitResponse {
  undone: boolean;
  model_type?: string;
  model_id?: string;
  mode?: 'create' | 'update';
  message?: string;
}

// ---------------------------------------------------------------------------
// Templates & Portable Template Pack contracts (§3.7G)
// ---------------------------------------------------------------------------

export type TransformType =
  | 'trim'
  | 'uppercase'
  | 'lowercase'
  | 'strip_whitespace'
  | 'digits_only'
  | 'collapse_spaces'
  | 'replace'
  | 'regex_extract'
  | 'strip_prefix'
  | 'strip_suffix'
  | 'split_take';

export interface ZoneTransform {
  type: TransformType;
  characters?: string;
  search?: string;
  replace?: string;
  from?: string;
  to?: string;
  case_insensitive?: boolean;
  pattern?: string;
  group?: number;
  default?: string;
  prefix?: string;
  suffix?: string;
  value?: string;
  delimiter?: string;
  index?: number;
}

export type ZoneDirection = 'right_of' | 'below' | 'left_of' | 'above';

export interface TemplateFallbackRule {
  strategy: ExtractionStrategy;
  bbox?: BoundingBox | null;
  anchor_text?: string;
  direction?: ZoneDirection | null;
  pattern?: string | null;
  capture_group?: number | null;
  max_distance?: number | null;
  transforms?: ZoneTransform[];
}

export interface TemplateTableColumn {
  key: string;
  label?: string;
  bbox?: BoundingBox | null;
  x?: number;
  w?: number;
  transforms?: ZoneTransform[];
}

export interface ZonalReocrConfig {
  psm?: number;
  whitelist?: string;
  blacklist?: string;
  languages?: string[];
  profile?: OcrProfile;
}

export interface TemplateZoneCondition {
  field: string;
  operator: 'equals' | 'not_equals' | 'contains' | 'matches' | 'exists';
  value?: string | number | boolean | null;
}

export interface OcrTemplateZone {
  id: string;
  type: ZoneType;
  key?: string;
  label: string;
  page_target?: number | null;
  bbox: BoundingBox;
  text?: string;
  weight?: number;
  required?: boolean;
  fuzzy_tolerance?: number;
  strategy?: ExtractionStrategy | null;
  anchor_text?: string;
  direction?: ZoneDirection | null;
  pattern?: string | null;
  capture_group?: number | null;
  target_field_path?: string;
  transforms?: ZoneTransform[];
  fallbacks?: TemplateFallbackRule[];
  zonal_reocr?: ZonalReocrConfig | null;
  dual_profile_check?: boolean;
  when?: TemplateZoneCondition | null;
  columns?: TemplateTableColumn[] | null;
  skip_header_rows?: number | null;
  stop_pattern?: string | null;
  max_distance?: number | null;
  options?: Record<string, unknown>;
}

export interface TemplateMarginMask {
  top_pct: number;
  bottom_pct: number;
  left_pct: number;
  right_pct: number;
}

export interface TemplateVisualHashes {
  header_dhash?: string | null;
  full_dhash?: string | null;
}

export interface OcrTemplateDefinition {
  page_aspect_ratio?: number;
  expected_page_count?: number;
  visual_hashes?: TemplateVisualHashes;
  margin_mask?: TemplateMarginMask;
  zones: OcrTemplateZone[];
  [key: string]: unknown;
}

export interface OcrTemplateData {
  id: string | null;
  slug: string;
  name: string;
  description: string | null;
  parent_template_id: string | null;
  target_key: string | null;
  ocr_profile: OcrProfile;
  mode: TemplateMode;
  schema_version: number;
  version: number;
  definition: OcrTemplateDefinition;
  filename_pattern: string | null;
  auto_tags: string[];
  auto_approve_config: Record<string, unknown> | null;
  is_active: boolean;
  match_count: number;
  manual_override_rate: number;
  owner_scope_key: string;
  owner_type: string | null;
  owner_id: string | null;
}

export interface TemplatePackTemplate {
  slug: string;
  name: string;
  description: string | null;
  target_key: string | null;
  ocr_profile: OcrProfile;
  mode: TemplateMode;
  schema_version: number;
  version: number;
  filename_pattern: string | null;
  auto_tags: string[];
  definition: OcrTemplateDefinition;
}

export interface TemplatePack {
  format: 'phoenixpev.anagnosis.template_pack';
  schema_version: 1;
  exported_at: string;
  templates: TemplatePackTemplate[];
}

export interface TemplateSimulationEntry {
  snapshot_id: string;
  label: string;
  before_fields: Record<string, unknown>;
  after_fields: Record<string, unknown>;
  changed_fields: string[];
  score_before: number;
  score_after: number;
}

export interface TemplateSimulationReport {
  template_id: string | null;
  tested_count: number;
  improved_count: number;
  regressed_count: number;
  unchanged_count: number;
  entries: TemplateSimulationEntry[];
  template_slug?: string;
  snapshot_count?: number;
  passed_count?: number;
  failed_count?: number;
  pass_rate?: number;
  counts?: ImpactSimulationCounts;
  snapshots?: ImpactSimulationSnapshot[];
}

// ---------------------------------------------------------------------------
// v1.1 Power Workflows contracts
// ---------------------------------------------------------------------------

export interface ChunkUploadInitRequest {
  filename: string;
  total_size: number;
  total_chunks: number;
  mime_type?: string | null;
  chunk_size?: number | null;
}

export interface ChunkUploadInitResponse {
  upload_id: string;
  chunk_size: number;
  total_chunks: number;
  uploaded_chunks?: number[];
  expires_at?: string | null;
}

export interface ChunkUploadPartResponse {
  upload_id: string;
  chunk_index: number;
  received_bytes: number;
  uploaded_chunks?: number[];
  progress_percent?: number;
}

export interface ChunkUploadProgress {
  upload_id: string | null;
  uploaded_chunks: number;
  total_chunks: number;
  uploaded_bytes: number;
  total_bytes: number;
  percent: number;
}

export interface ReviewerNote {
  id?: string;
  field?: string;
  type?: string;
  user_id?: string | number | null;
  note: string;
  author_id?: string | number | null;
  author_name?: string | null;
  created_at?: string | null;
}

export interface OcrBatchSummary {
  id: string;
  status: BatchStatus;
  total_files: number;
  processed_files: number;
  failed_files: number;
  target_key: string | null;
  metadata: Record<string, unknown> | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface OcrExtractionItem {
  id: string;
  batch_id: string | null;
  document_id: string;
  template_id: string | null;
  target_key: string | null;
  status: ExtractionStatus;
  mapped_payload: Record<string, unknown> | null;
  validation_errors: Record<string, string[]> | null;
  soft_warnings: Record<string, TargetSoftWarning[]> | null;
  reviewer_notes: ReviewerNote[] | null;
  locked_by_user_id: string | number | null;
  locked_by_name?: string | null;
  locked_at: string | null;
  version_lock: number;
  committed_by_user_id: string | number | null;
  committed_by_name?: string | null;
  approved_by_user_id: string | number | null;
  approved_by_name?: string | null;
  can_current_user_approve?: boolean;
  approved_at: string | null;
  committed_model_type?: string | null;
  committed_model_id?: string | number | null;
  original_filename?: string | null;
  average_confidence?: number | null;
  scan?: ScanResponse | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface LockConflictInfo {
  extraction_id: string;
  message: string;
  locked_by: string | null;
  current_version_lock: number | null;
  latest?: OcrExtractionItem | null;
}

export interface BatchHeartbeatResponse {
  extraction_id: string;
  locked_at: string;
  locked_by_user_id: string | number | null;
  version_lock: number;
}

export interface OcrTemplateVariantData {
  id: string;
  template_id: string;
  label: string;
  definition: OcrTemplateDefinition;
  visual_hashes: TemplateVisualHashes | null;
  regression_snapshots: Array<Record<string, unknown>> | null;
  is_active: boolean;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface DriftSuggestedPatch {
  zone_id: string;
  page: number;
  current_bbox: BoundingBox;
  suggested_bbox: BoundingBox;
  delta: {
    dx: number;
    dy: number;
    dw: number;
    dh: number;
  };
  correction_count: number;
}

export interface DriftZoneReport {
  zone_id: string;
  field_key: string;
  page: number;
  samples: number;
  overrides: number;
  override_rate: number;
  drifted: boolean;
  suggested_patch: DriftSuggestedPatch | null;
}

export interface DriftHeatmapEntry {
  zone_id: string;
  field_key: string;
  page: number;
  bbox: BoundingBox;
  intensity: number;
  override_rate: number;
  drifted: boolean;
}

export interface TemplateDriftReport {
  template_id: string | null;
  template_slug: string;
  threshold: number;
  sample_count: number;
  override_count: number;
  overall_override_rate: number;
  drift_detected: boolean;
  drifted_fields: string[];
  zones: DriftZoneReport[];
  heatmap: DriftHeatmapEntry[];
}

export interface ImpactSimulationCounts {
  unchanged: number;
  improved: number;
  regressed: number;
  broken: number;
}

export type ImpactSimulationFieldStatus = 'unchanged' | 'improved' | 'regressed' | 'broken';

export interface ImpactSimulationFieldDiff {
  field: string;
  status: ImpactSimulationFieldStatus;
  baseline: unknown;
  expected: unknown;
  candidate: unknown;
  baseline_confidence: number | null;
  candidate_confidence: number | null;
}

export interface ImpactSimulationSnapshot {
  id: string;
  label: string;
  passed: boolean;
  fields: ImpactSimulationFieldDiff[];
  warnings: OcrWarning[];
}

export interface TriagePageItem {
  page_number: number;
  label?: string | null;
  preview_url?: string | null;
  is_blank_candidate?: boolean;
  skipped?: boolean;
  average_confidence?: number | null;
  ink_coverage_ratio?: number | null;
  orientation_degrees?: number | null;
}

export interface OcrCommandItem {
  id: string;
  label: string;
  description?: string | null;
  category?: string | null;
  shortcut?: string | null;
  keywords?: string[];
  disabled?: boolean;
}

export type OcrFontFamily = 'default' | 'mono' | 'dyslexic';

export interface MapperDraftPayload {
  key: string;
  target_key: string;
  scan_id: string | null;
  values: Record<string, unknown>;
  provenance: Record<string, ProvenanceEntry>;
  field_confidences: Record<string, number>;
  manually_verified_fields: string[];
  updated_at: string;
}

// ---------------------------------------------------------------------------
// v2.0 Advanced Capture & Ecosystem contracts
// ---------------------------------------------------------------------------

export type AiCompareStatus =
  | 'completed'
  | 'consent_required'
  | 'forbidden'
  | 'client_only'
  | 'unavailable'
  | 'error';

export interface AiCompareResultRow {
  provider: string;
  locality: DataLocality | null;
  content: string | null;
  input_tokens: number | null;
  output_tokens: number | null;
  latency_ms: number;
  error: string | null;
  error_code: string | null;
  http_status: number;
  status: AiCompareStatus;
  stripped_sensitive_fields: string[];
  consent_policy_hash: string | null;
}

export type BrowserPromptAvailability =
  | 'available'
  | 'downloadable'
  | 'downloading'
  | 'unavailable'
  | 'unsupported';

export interface BrowserPromptCapabilityDescriptor {
  supported: boolean;
  available: boolean;
  availability: BrowserPromptAvailability;
  api_surface: 'LanguageModel' | 'ai.languageModel' | 'none';
  reason: string | null;
}

export interface BrowserPromptResult {
  content: string;
  api_surface: 'LanguageModel' | 'ai.languageModel';
  latency_ms: number;
}

export type CameraQualityHint = 'sharp' | 'blurry' | 'glare' | 'low_light';

export interface CameraQualityMetrics {
  laplacian_variance: number;
  glare_ratio: number;
  mean_luminance: number;
  is_blurry: boolean;
  has_glare: boolean;
  hints: CameraQualityHint[];
  width: number;
  height: number;
  score: number;
}

export interface CameraCaptureQualityMeta extends CameraQualityMetrics {
  burst_frames_evaluated: number;
  selected_frame_index: number;
  source: 'camera_burst' | 'camera_single' | 'file_fallback';
}

export type OfflineQueueItemStatus = 'pending' | 'uploading' | 'failed';

export interface OfflineQueueItem {
  id: string;
  filename: string;
  mime_type: string;
  size_bytes: number;
  blob: Blob;
  profile?: OcrProfile;
  driver?: string;
  target_key?: string | null;
  metadata?: Record<string, string | number | boolean | null>;
  status: OfflineQueueItemStatus;
  attempts: number;
  last_error: string | null;
  next_retry_at?: string | null;
  queue_seq?: number;
  created_at: string;
  expires_at: string;
}

export interface OfflineQueueFlushResult {
  flushed_ids: string[];
  failed_ids: string[];
  remaining_count: number;
}

export interface StylusPointerSample {
  pressure: number;
  pointer_type: 'mouse' | 'pen' | 'touch' | (string & {});
  tilt_x: number;
  tilt_y: number;
  x: number;
  y: number;
  timestamp_ms: number;
}

export type FourEyesAction = 'request_approval' | 'approve' | 'reject';

export interface FourEyesActionPayload {
  extraction_id: string;
  action: FourEyesAction;
  version_lock: number;
  note?: string | null;
  reason?: string | null;
}

export interface HandoffLinkResponse {
  id: string;
  token?: string;
  url?: string | null;
  qr_url?: string | null;
  upload_url: string | null;
  target_key: string | null;
  max_uploads: number;
  upload_count: number;
  remaining_uploads: number;
  expires_at: string;
  active?: boolean;
}

export interface DropLinkResponse {
  id: string;
  token?: string;
  url?: string | null;
  upload_url: string | null;
  target_key: string | null;
  max_uploads: number;
  upload_count: number;
  remaining_uploads: number;
  expires_at: string;
  active?: boolean;
}

export interface PipelineStageSnapshot {
  stage: string;
  label?: string | null;
  duration_ms: number;
  status?: 'completed' | 'skipped' | 'cached' | 'failed';
  preview_url?: string | null;
  summary?: string | null;
  metrics?: Record<string, string | number | boolean | null>;
}

// ---------------------------------------------------------------------------
// Redaction, Audit & Translations
// ---------------------------------------------------------------------------

export interface RedactionBox {
  id: string;
  page: number;
  bbox: BoundingBox;
  label?: string | null;
  fill_color?: string;
}

export interface AuditLogEntry {
  id: string;
  user_id: string | number | null;
  owner_type: string | null;
  owner_id: string | number | null;
  action: AuditAction;
  driver: string | null;
  ai_provider: string | null;
  data_locality: DataLocality;
  consent_accepted_at: string | null;
  consent_policy_hash: string | null;
  file_hash: string | null;
  payload_scope: ContextScope | string | null;
  estimated_tokens: number | null;
  ip_hash: string | null;
  metadata: Record<string, unknown> | null;
  created_at: string | null;
}

export interface PaginatedResponse<T> {
  data: T[];
  links?:
    | Record<string, string | null>
    | Array<{ url: string | null; label: string; active: boolean }>;
  meta?: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
  current_page?: number;
  last_page?: number;
  per_page?: number;
  total?: number;
}

export interface OcrTranslations {
  title: string;
  privacy: {
    browser: string;
    local_server: string;
    self_hosted: string;
    external: string;
    disabled: string;
    consent_required: string;
    offline_badge: string;
    browser_badge: string;
    self_hosted_badge: string;
    external_badge: string;
  };
  consent: {
    title: string;
    description: string;
    provider_label: string;
    locality_label: string;
    region_label: string;
    policy_label: string;
    payload_preview: string;
    payload_size: string;
    estimated_tokens: string;
    estimated_cost: string;
    pii_warning: string;
    pseudonymize_label: string;
    sensitive_stripped_note: string;
    confirm_checkbox: string;
    confirm_button: string;
    cancel_button: string;
    open_redaction: string;
  };
  errors: {
    ai_disabled: string;
    ai_consent_required: string;
    privacy_boundary_escalation: string;
    ai_context_budget_exceeded: string;
    ai_quota_exceeded: string;
    pdf_password_required: string;
    binary_not_found: string;
    unsupported_format: string;
    file_too_large: string;
    too_many_pages: string;
    redaction_verification_failed: string;
    optimistic_lock_conflict: string;
    warnings_unacknowledged: string;
    scan_failed: string;
    provider_error: string;
  };
  quality: {
    overall_score: string;
    low_dpi: string;
    skewed: string;
    low_contrast: string;
    uneven_lighting: string;
    blurry: string;
    blank_candidate: string;
    oversized_downscaled: string;
    low_confidence: string;
    good: string;
  };
  validation: {
    parse_error: string;
    invalid_date: string;
    invalid_number: string;
    invalid_bbox: string;
    pii_anchor_warning: string;
    schema_drift_field_removed: string;
    math_mismatch: string;
    duplicate_detected: string;
    acknowledge_warnings: string;
    jump_to_next_error: string;
  };
  actions: {
    scan: string;
    cancel: string;
    retry: string;
    discard: string;
    apply: string;
    save: string;
    save_as_template: string;
    commit: string;
    undo: string;
    export: string;
    redact: string;
    reload_latest: string;
    unlock_pdf: string;
    clear_template: string;
  };
  triage?: {
    title: string;
    empty: string;
    collate_duplex: string;
    blank_badge: string;
    skip_page: string;
    include_page: string;
    skipped: string;
    move_left: string;
    move_right: string;
    split_after: string;
  };
  batch?: {
    title: string;
    empty: string;
    loading: string;
    approve_and_next: string;
    delete_and_next: string;
    add_note: string;
    note_field_label: string;
    note_text_label: string;
    notes_title: string;
    no_notes: string;
    lock_active: string;
    conflict_title: string;
    shortcuts_hint: string;
    open_tabs_label: string;
    close_tab: string;
    completed_banner: string;
  };
  palette?: {
    title: string;
    placeholder: string;
    empty: string;
    close: string;
    matches_one: string;
    matches_many: string;
  };
  templates?: {
    variants_title: string;
    variants_empty: string;
    variant_label_placeholder: string;
    create_variant: string;
    delete_variant: string;
    drift_heatmap: string;
    update_zone: string;
    simulator_title: string;
    run_simulation: string;
    simulating: string;
    ai_draft: string;
    ai_drafting: string;
  };
  ai?: {
    diff_title: string;
    accept_hunk: string;
    reject_hunk: string;
    apply_accepted: string;
    saved_prompts: string;
    load_saved_prompts: string;
    save_prompt: string;
    delete_prompt: string;
    prompt_label_placeholder: string;
    token_estimate: string;
    cost_estimate: string;
    unverified_badge: string;
    compare_title?: string;
    compare_button?: string;
    compare_close?: string;
    comparing?: string;
    compare_empty?: string;
    compare_run?: string;
    compare_select_providers?: string;
    compare_browser_ready?: string;
    compare_consent_required?: string;
    compare_client_only?: string;
    compare_unavailable?: string;
    compare_forbidden?: string;
    compare_completed?: string;
    compare_error?: string;
    compare_latency?: string;
    compare_tokens?: string;
    compare_stripped?: string;
    compare_apply?: string;
    compare_review_consent_retry?: string;
    compare_max_providers?: string;
    compare_action_label?: string;
    compare_action_none?: string;
    compare_closed?: string;
    compare_applied?: string;
    compare_no_results?: string;
    compare_completed_one?: string;
    compare_completed_many?: string;
  };
  viewer?: {
    line_strips: string;
    font_label: string;
    font_default: string;
    font_mono: string;
    font_dyslexic: string;
    minimap: string;
    reocr_region: string;
    reocr_active_word: string;
    reocr_hint: string;
    reocr_draw_banner?: string;
    reocr_drawn_badge?: string;
    reocr_drawn_status?: string;
    reocr_cancel_drawing?: string;
    reocr_clear_box?: string;
    dewarp_toggle?: string;
    dewarp_auto_flatten?: string;
    dewarp_auto_book?: string;
    dewarp_perspective?: string;
    dewarp_apply?: string;
    dewarp_reset_corners?: string;
    dewarp_revert?: string;
    dewarp_cancel?: string;
    dewarp_banner?: string;
    dewarp_applied_badge?: string;
    dewarp_working?: string;
  };
  mapper?: {
    open_sheet: string;
    close_sheet: string;
    draft_available: string;
    restore_draft: string;
    discard_draft: string;
  };
  camera?: {
    title: string;
    capture: string;
    capturing: string;
    cancel: string;
    fallback_upload: string;
    flip_camera: string;
    unavailable: string;
    permission_denied: string;
    starting: string;
    quality_sharp: string;
    quality_blurry: string;
    quality_glare: string;
    quality_low_light: string;
    burst_hint: string;
    metrics_sharpness: string;
    metrics_glare: string;
    selected_frame: string;
    retry_camera?: string;
    preview_active?: string;
    preview_label?: string;
    cancelled?: string;
    photo_selected?: string;
  };
  inspector?: {
    title: string;
    debug_only_badge: string;
    locality_label: string;
    driver_label: string;
    engine_label: string;
    cache_label: string;
    cache_hit: string;
    cache_miss: string;
    retries_label: string;
    total_duration: string;
    stages_label: string;
    no_stages: string;
    snapshots_label: string;
    snapshot_toggle: string;
    snapshot_hide: string;
    snapshot_preview_alt: string;
    status_cached?: string;
    status_skipped?: string;
    status_failed?: string;
    status_completed?: string;
    snapshot_collapsed?: string;
    snapshot_expanded?: string;
  };
  voice?: {
    play: string;
    pause: string;
    resume: string;
    stop: string;
    rate_label: string;
    unsupported: string;
    speaking: string;
    paused: string;
    idle: string;
    pause_error?: string;
    resume_error?: string;
    start_error?: string;
    synthesis_error?: string;
  };
  capture?: {
    qr_handoff: string;
    zero_server_image: string;
    zero_server_image_hint: string;
    zero_server_image_browser_notice?: string;
  };
}

export interface ResolvedOcrTranslations extends OcrTranslations {
  triage: NonNullable<OcrTranslations['triage']>;
  batch: NonNullable<OcrTranslations['batch']>;
  palette: NonNullable<OcrTranslations['palette']>;
  templates: NonNullable<OcrTranslations['templates']>;
  ai: Required<NonNullable<OcrTranslations['ai']>>;
  viewer: Required<NonNullable<OcrTranslations['viewer']>>;
  mapper: NonNullable<OcrTranslations['mapper']>;
  camera: Required<NonNullable<OcrTranslations['camera']>>;
  inspector: Required<NonNullable<OcrTranslations['inspector']>>;
  voice: Required<NonNullable<OcrTranslations['voice']>>;
  capture: Required<NonNullable<OcrTranslations['capture']>>;
}

// ---------------------------------------------------------------------------
// Worker message contracts (exported here so package .d.ts always includes them)
// ---------------------------------------------------------------------------

export type WorkerErrorCode =
  | 'worker_not_implemented'
  | 'invalid_request'
  | 'engine_error'
  | 'password_required'
  | 'cancelled';

export type WorkerRequest =
  | {
      type: 'init';
      request_id: string;
      languages: string[];
      worker_path?: string;
      core_path?: string;
      lang_path?: string;
      gzip?: boolean;
      use_indexeddb_cache?: boolean;
    }
  | {
      type: 'recognize';
      request_id: string;
      page_number: number;
      image: ArrayBuffer | Blob | ImageData;
      profile?: OcrProfile;
      languages?: string[];
      width_px?: number;
      height_px?: number;
    }
  | {
      type: 'render_pdf_page';
      request_id: string;
      page_number: number;
      pdf_data: ArrayBuffer;
      scale?: number;
      password?: string;
      pdf_worker_src?: string;
    }
  | {
      type: 'cancel';
      request_id: string;
    }
  | {
      type: 'terminate';
      request_id: string;
    };

export type WorkerResponse =
  | {
      type: 'ready';
      request_id: string;
      languages: string[];
      engine: 'browser_wasm';
      cache_hit?: boolean;
    }
  | {
      type: 'progress';
      request_id: string;
      page_number: number;
      progress: number;
      status: string;
    }
  | {
      type: 'result';
      request_id: string;
      page_number: number;
      page: OcrPageResult;
    }
  | {
      type: 'pdf_page_rendered';
      request_id: string;
      page_number: number;
      total_pages: number;
      width_px: number;
      height_px: number;
      image_blob: Blob;
    }
  | {
      type: 'cancelled';
      request_id: string;
    }
  | {
      type: 'error';
      request_id: string;
      code: WorkerErrorCode;
      message: string;
    };

export type TesseractWorkerRequest = WorkerRequest;
export type TesseractWorkerResponse = WorkerResponse;

export interface CanvasAnalysisMetrics {
  width: number;
  height: number;
  ink_coverage_ratio: number;
  contrast_ratio: number;
  skew_angle_degrees: number;
  otsu_threshold: number;
}

export type CanvasWorkerRequest =
  | {
      type: 'analyze';
      request_id: string;
      image_data: ImageData;
    }
  | {
      type: 'grayscale_contrast';
      request_id: string;
      image_data: ImageData;
      contrast?: number;
    };

export type CanvasWorkerResponse =
  | {
      type: 'analyzed';
      request_id: string;
      metrics: CanvasAnalysisMetrics;
    }
  | {
      type: 'processed';
      request_id: string;
      image_data: ImageData;
    }
  | {
      type: 'error';
      request_id: string;
      message: string;
    };
