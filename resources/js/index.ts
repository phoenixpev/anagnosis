/**
 * @phoenixpev/anagnosis — Public headless entrypoint.
 * Exports TypeScript contracts, client utilities, and headless Vue 3 composables.
 */

export { ANAGNOSIS_VERSION } from './types';

export type {
  AiActionDescriptor,
  AiAssistRequest,
  AiCapabilities,
  AiConsentPayload,
  AiDeltaEventData,
  AiDoneEventData,
  AiErrorEventData,
  AiGroundingEntry,
  AiGroundingEventData,
  AiMetaEventData,
  AiSseEvent,
  AuditAction,
  AuditLogEntry,
  BatchStatus,
  BoundingBox,
  CanvasAnalysisMetrics,
  CanvasWorkerRequest,
  CanvasWorkerResponse,
  CapabilitiesLimits,
  CapabilitiesPayload,
  ContextScope,
  DataLocality,
  DiffHunk,
  DocumentQualityReport,
  DriverCapability,
  ExecutionTrace,
  ExportFormat,
  ExtractionStatus,
  ExtractionStrategy,
  Matrix3x3,
  OcrApiErrorPayload,
  OcrBarcodeResult,
  OcrBlock,
  OcrDuplicateReference,
  OcrFieldSchema,
  OcrFigureResult,
  OcrLine,
  OcrPageResult,
  OcrProfile,
  OcrRelationKind,
  OcrRelationSchema,
  OcrResult,
  OcrTargetSchema,
  OcrTemplateData,
  OcrTemplateDefinition,
  OcrTemplateZone,
  OcrTranslations,
  OcrWarning,
  OcrWord,
  PageSourceType,
  PaginatedResponse,
  ParsedFieldValue,
  PdfTextLayerMode,
  PiiFinding,
  PiiFindingType,
  PixelRect,
  Point2D,
  PrivacyProfile,
  ProvenanceEntry,
  ProvenanceSource,
  QuadPoints,
  ReadingDirection,
  RedactionBox,
  RelationCandidate,
  ResolvedRelationResult,
  RetentionPolicy,
  SavedPrompt,
  ScanProgress,
  ScanResponse,
  ScanStatus,
  TargetCommitRequest,
  TargetCommitResponse,
  TargetDiffEntry,
  TargetSoftWarning,
  TargetSummary,
  TargetValidationRequest,
  TargetValidationResponse,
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

export { analyzeImageData, applyGrayscaleAndContrast } from './workers/canvas.worker';

// Headless Vue 3 composables
export { useOcr } from './composables/useOcr';
export type {
  BrowserWasmScanOptions,
  ReocrRegionResponse,
  UploadScanOptions,
  UseOcrOptions,
  UseOcrReturn,
  UseOcrStatus,
} from './composables/useOcr';

export { useOcrCanvas } from './composables/useOcrCanvas';
export type {
  CanvasHistorySnapshot,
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
  UseOcrAiOptions,
  UseOcrAiReturn,
} from './composables/useOcrAi';
