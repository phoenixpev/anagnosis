/**
 * @phoenixpev/anagnosis — Public headless entrypoint.
 * Exports TypeScript contracts, client utilities, and headless Vue 3 composables.
 */

export { ANAGNOSIS_VERSION } from './types';

export type {
  AiActionDescriptor,
  AiAssistRequest,
  AiCapabilities,
  AiCompareResultRow,
  AiCompareStatus,
  AiConsentPayload,
  AiDeltaEventData,
  AiDiffEventData,
  AiDoneEventData,
  AiErrorEventData,
  AiGroundingEntry,
  AiGroundingEventData,
  AiMetaEventData,
  AiSseEvent,
  AuditAction,
  AuditLogEntry,
  BatchHeartbeatResponse,
  BatchStatus,
  BoundingBox,
  BrowserPromptAvailability,
  BrowserPromptCapabilityDescriptor,
  BrowserPromptResult,
  CameraCaptureQualityMeta,
  CameraQualityHint,
  CameraQualityMetrics,
  CanvasAnalysisMetrics,
  CanvasWorkerRequest,
  CanvasWorkerResponse,
  CapabilitiesLimits,
  CapabilitiesPayload,
  ChunkUploadInitRequest,
  ChunkUploadInitResponse,
  ChunkUploadPartResponse,
  ChunkUploadProgress,
  ContextScope,
  DataLocality,
  DiffHunk,
  DocumentQualityReport,
  DriftHeatmapEntry,
  DriftSuggestedPatch,
  DriftZoneReport,
  DriverCapability,
  DropLinkResponse,
  ExecutionTrace,
  ExportFormat,
  ExtractionStatus,
  ExtractionStrategy,
  FourEyesAction,
  FourEyesActionPayload,
  HandoffLinkResponse,
  ImpactSimulationCounts,
  ImpactSimulationFieldDiff,
  ImpactSimulationFieldStatus,
  ImpactSimulationSnapshot,
  LockConflictInfo,
  MapperDraftPayload,
  Matrix3x3,
  OcrApiErrorPayload,
  OcrBarcodeResult,
  OcrBatchSummary,
  OcrBlock,
  OcrCommandItem,
  OcrDuplicateReference,
  OcrExtractionItem,
  OcrFieldSchema,
  OcrFigureResult,
  OcrFontFamily,
  OcrLine,
  OcrPageResult,
  OcrProfile,
  OcrRelationKind,
  OcrRelationSchema,
  OcrResult,
  OcrTargetSchema,
  OcrTemplateData,
  OcrTemplateDefinition,
  OcrTemplateVariantData,
  OcrTemplateZone,
  OcrTranslations,
  OcrWarning,
  OcrWord,
  OfflineQueueFlushResult,
  OfflineQueueItem,
  OfflineQueueItemStatus,
  PageSourceType,
  PaginatedResponse,
  ParsedFieldValue,
  PdfTextLayerMode,
  PiiFinding,
  PiiFindingType,
  PipelineStageSnapshot,
  PixelRect,
  Point2D,
  PrivacyProfile,
  ProvenanceEntry,
  ProvenanceSource,
  QuadPoints,
  ReadingDirection,
  RedactionBox,
  RelationCandidate,
  ResolvedOcrTranslations,
  ResolvedRelationResult,
  RetentionPolicy,
  ReviewerNote,
  SavedPrompt,
  ScanProgress,
  ScanResponse,
  ScanStatus,
  StylusPointerSample,
  TargetCommitRequest,
  TargetCommitResponse,
  TargetDiffEntry,
  TargetSoftWarning,
  TargetSummary,
  TargetValidationRequest,
  TargetValidationResponse,
  TemplateDriftReport,
  TemplateFallbackRule,
  TemplateMarginMask,
  TemplateMatchCandidate,
  TemplateMatchResult,
  TemplateMatchShift,
  TemplateMode,
  TemplatePack,
  TemplatePackTemplate,
  TemplateSimulationEntry,
  TemplateSimulationReport,
  TemplateTableColumn,
  TemplateVisualHashes,
  TemplateZoneCondition,
  TesseractWorkerRequest,
  TesseractWorkerResponse,
  TransformType,
  TriagePageItem,
  UndoCommitResponse,
  WorkerErrorCode,
  WorkerRequest,
  WorkerResponse,
  ZonalReocrConfig,
  ZoneDirection,
  ZoneTransform,
  ZoneType,
} from './types';

// Utilities
export {
  DEFAULT_OCR_PREFIX,
  OcrApiError,
  buildCsrfHeaders,
  getCsrfTokens,
  isAbortError,
  isErrorPayload,
  joinOcrUrl,
  ocrFetch,
  ocrFetchJson,
  parseErrorPayload,
} from './utils/http';
export type { OcrFetchOptions, OcrJsonResponse } from './utils/http';

export {
  DEFAULT_OCR_TRANSLATIONS,
  formatTranslation,
  resolveTranslations,
} from './utils/i18n';
export type { PartialOcrTranslations } from './utils/i18n';

export {
  isValidIban,
  isValidLuhn,
  maskPii,
  scanPii,
  scanWordsForPii,
} from './utils/piiScanner';

export {
  parseAiSseEvent,
  parseSseChunk,
  streamSsePost,
} from './utils/sseClient';
export type { ParsedSseChunk, RawSseMessage, SsePostOptions } from './utils/sseClient';

export {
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
} from './utils/geometry';
export type { SnapToWordsResult } from './utils/geometry';

export {
  computeRedactedPixelRect,
  estimateInkHullRect,
  flattenCanvasWithoutExif,
} from './utils/canvasRedactor';
export type { FlattenRedactionOptions, RedactionImageSource } from './utils/canvasRedactor';

export {
  autoDewarpBookPage,
  autoFlattenDocument,
  detectDocumentSheet,
  dewarpImageFromUrl,
  estimateBookCurvatureField,
  isIdentityQuad,
  warpImagePerspective,
} from './utils/dewarp';
export type {
  AutoDewarpOptions,
  AutoDewarpResult,
  AutoFlattenMethod,
  AutoFlattenOptions,
  AutoFlattenResult,
  BookCurvatureBand,
  BookCurvatureField,
  BookCurvatureFieldOptions,
  CoonsSheet,
  DewarpFromUrlOptions,
  DewarpFromUrlResult,
  PerspectiveWarpOptions,
  PerspectiveWarpResult,
} from './utils/dewarp';

export {
  renderPdfToPreviewUrls,
  revokePreviewUrls,
} from './utils/pdfPreview';
export type {
  RenderPdfPreviewOptions,
  RenderPdfPreviewResult,
} from './utils/pdfPreview';

export {
  DEFAULT_DRAFT_DB_NAME,
  DEFAULT_DRAFT_DB_VERSION,
  DEFAULT_DRAFT_MAX_ENTRIES,
  DEFAULT_DRAFT_STORE_NAME,
  DEFAULT_DRAFT_TTL_MS,
  clearDrafts,
  createDraftStore,
  deleteDraft,
  getDefaultDraftStore,
  isIndexedDbAvailable,
  loadDraft,
  saveDraft,
} from './utils/indexedDbDrafts';
export type {
  DraftEnvelope,
  DraftStore,
  IndexedDbDraftStoreOptions,
} from './utils/indexedDbDrafts';

export {
  DEFAULT_CHUNK_MAX_RETRIES,
  DEFAULT_CHUNK_RETRY_BASE_MS,
  DEFAULT_CHUNK_SIZE_BYTES,
  abortChunkUpload,
  completeChunkUpload,
  initChunkUpload,
  uploadChunkPart,
  uploadFileInChunks,
} from './utils/chunkUploader';
export type {
  ChunkRequestOptions,
  ChunkUploadCompleteResult,
  ChunkUploadOptions,
} from './utils/chunkUploader';

export {
  completePromptOnDevice,
  detectBrowserPromptAi,
  isBrowserPromptAiPresent,
} from './utils/browserPromptAi';
export type {
  BrowserPromptCreateOptions,
  BrowserPromptModelFactory,
  BrowserPromptOptions,
  BrowserPromptSession,
} from './utils/browserPromptAi';

export {
  DEFAULT_BLUR_VARIANCE_THRESHOLD,
  DEFAULT_GLARE_LUMINANCE_THRESHOLD,
  DEFAULT_GLARE_RATIO_THRESHOLD,
  DEFAULT_LOW_LIGHT_THRESHOLD,
  estimateGlareRatio,
  estimateLaplacianVariance,
  estimateMeanLuminance,
  evaluateCameraQuality,
  selectSharpestFrame,
} from './utils/cameraQuality';
export type {
  CameraQualityOptions,
  SharpestFrameSelection,
} from './utils/cameraQuality';

export {
  DEFAULT_OFFLINE_QUEUE_DB_NAME,
  DEFAULT_OFFLINE_QUEUE_DB_VERSION,
  DEFAULT_OFFLINE_QUEUE_MAX_ATTEMPTS,
  DEFAULT_OFFLINE_QUEUE_MAX_ITEMS,
  DEFAULT_OFFLINE_QUEUE_MAX_TOTAL_BYTES,
  DEFAULT_OFFLINE_QUEUE_STORE_NAME,
  DEFAULT_OFFLINE_QUEUE_TTL_MS,
  clearOfflineCaptures,
  createOfflineQueue,
  enqueueOfflineCapture,
  flushOfflineCaptures,
  getDefaultOfflineQueue,
  listOfflineCaptures,
  removeOfflineCapture,
} from './utils/pwaOfflineQueue';
export type {
  OfflineQueueEnqueueInput,
  OfflineQueueFlushOptions,
  OfflineQueueOptions,
  OfflineQueueStore,
  OfflineQueueUploader,
} from './utils/pwaOfflineQueue';

export { analyzeImageData, applyGrayscaleAndContrast } from './workers/canvas.worker';

// Headless Vue 3 composables
export { useOcr } from './composables/useOcr';
export type {
  BrowserWasmScanOptions,
  ReocrRegionResponse,
  UploadChunkedOptions,
  UploadScanOptions,
  UseOcrOptions,
  UseOcrReturn,
  UseOcrStatus,
} from './composables/useOcr';

export {
  DEFAULT_HEARTBEAT_INTERVAL_MS,
  useOcrBatchInbox,
} from './composables/useOcrBatchInbox';
export type {
  ApproveExtractionOverrides,
  UseOcrBatchInboxOptions,
  UseOcrBatchInboxReturn,
} from './composables/useOcrBatchInbox';

export { useOcrCanvas } from './composables/useOcrCanvas';
export type {
  CanvasHistorySnapshot,
  PointerSampleInput,
  UseOcrCanvasOptions,
  UseOcrCanvasReturn,
} from './composables/useOcrCanvas';

export { useOcrMapper } from './composables/useOcrMapper';
export type {
  BindMode,
  BindableBoxInput,
  UseOcrMapperOptions,
  UseOcrMapperReturn,
} from './composables/useOcrMapper';

export {
  TEMPLATE_PACK_FORMAT,
  TEMPLATE_REGEX_MAX_LENGTH,
  checkRegexSafety,
  useOcrTemplateBuilder,
} from './composables/useOcrTemplateBuilder';
export type {
  ImportPackResult,
  RegexSafetyResult,
  RegexTestResult,
  UseOcrTemplateBuilderOptions,
  UseOcrTemplateBuilderReturn,
  ZonePiiWarning,
} from './composables/useOcrTemplateBuilder';

export { useOcrRedaction } from './composables/useOcrRedaction';
export type {
  AddRedactionBoxOptions,
  RedactionBoxesByPage,
  ServerRedactionResponse,
  UseOcrRedactionOptions,
  UseOcrRedactionReturn,
} from './composables/useOcrRedaction';

export { useOcrAi } from './composables/useOcrAi';
export type {
  AiAssistParams,
  SavePromptInput,
  UseOcrAiOptions,
  UseOcrAiReturn,
} from './composables/useOcrAi';

export {
  DEFAULT_VOICE_RATE,
  MAX_VOICE_RATE,
  MIN_VOICE_RATE,
  useOcrVoiceProofread,
} from './composables/useOcrVoiceProofread';
export type {
  UseOcrVoiceProofreadOptions,
  UseOcrVoiceProofreadReturn,
} from './composables/useOcrVoiceProofread';
