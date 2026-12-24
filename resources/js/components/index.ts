/**
 * @phoenixpev/anagnosis/components — Styled Vue 3 components entrypoint.
 * Exports all 16 Tailwind v4 SFCs backed by semantic `--ocr-*` design tokens.
 */

export const ANAGNOSIS_COMPONENTS_READY = true as const;

export { default as OcrDropzone } from './OcrDropzone.vue';
export { default as OcrQuickFillButton } from './OcrQuickFillButton.vue';
export { default as OcrPreprocessCanvas } from './OcrPreprocessCanvas.vue';
export { default as OcrResultSplitView } from './OcrResultSplitView.vue';
export { default as OcrSourceViewer } from './OcrSourceViewer.vue';
export { default as OcrTemplateBuilder } from './OcrTemplateBuilder.vue';
export { default as OcrTemplateMatchBanner } from './OcrTemplateMatchBanner.vue';
export { default as OcrModelMapper } from './OcrModelMapper.vue';
export { default as OcrPrivacyBadge } from './OcrPrivacyBadge.vue';
export { default as OcrAiAssistPanel } from './OcrAiAssistPanel.vue';
export { default as OcrAiConsentModal } from './OcrAiConsentModal.vue';
export { default as OcrPageTriageBar } from './OcrPageTriageBar.vue';
export { default as OcrBatchInbox } from './OcrBatchInbox.vue';
export { default as OcrCommandPalette } from './OcrCommandPalette.vue';
export { default as OcrMobileCameraCapture } from './OcrMobileCameraCapture.vue';
export { default as OcrPipelineInspector } from './OcrPipelineInspector.vue';

export type {
  AiCapabilities,
  AiCompareResultRow,
  AiCompareStatus,
  BatchHeartbeatResponse,
  BoundingBox,
  CameraCaptureQualityMeta,
  CameraQualityHint,
  CameraQualityMetrics,
  CapabilitiesPayload,
  ChunkUploadProgress,
  ContextScope,
  DataLocality,
  DiffHunk,
  DocumentQualityReport,
  DriftHeatmapEntry,
  DriftSuggestedPatch,
  DriftZoneReport,
  DropLinkResponse,
  ExecutionTrace,
  ExportFormat,
  FourEyesAction,
  FourEyesActionPayload,
  HandoffLinkResponse,
  LockConflictInfo,
  MapperDraftPayload,
  OcrBatchSummary,
  OcrBlock,
  OcrCommandItem,
  OcrExtractionItem,
  OcrFontFamily,
  OcrLine,
  OcrPageResult,
  OcrProfile,
  OcrResult,
  OcrTargetSchema,
  OcrTemplateData,
  OcrTemplateVariantData,
  OcrWarning,
  OcrWord,
  OfflineQueueItem,
  PageSourceType,
  PdfTextLayerMode,
  PiiFinding,
  PipelineStageSnapshot,
  PrivacyProfile,
  ProvenanceEntry,
  QuadPoints,
  RedactionBox,
  ReviewerNote,
  SavedPrompt,
  ScanResponse,
  StylusPointerSample,
  TargetCommitResponse,
  TargetValidationResponse,
  TemplateDriftReport,
  TemplateMatchResult,
  TemplateSimulationReport,
  TriagePageItem,
} from '../types';

export type { PartialOcrTranslations } from '../utils/i18n';
export type { ServerRedactionResponse } from '../composables/useOcrRedaction';
