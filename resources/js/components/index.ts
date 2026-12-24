/**
 * @phoenixpev/anagnosis/components — Styled Vue 3 components entrypoint.
 * Exports all 14 Tailwind v4 SFCs backed by semantic `--ocr-*` design tokens.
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

export type {
  AiCapabilities,
  BatchHeartbeatResponse,
  BoundingBox,
  CapabilitiesPayload,
  ChunkUploadProgress,
  ContextScope,
  DataLocality,
  DiffHunk,
  DocumentQualityReport,
  DriftHeatmapEntry,
  DriftSuggestedPatch,
  DriftZoneReport,
  ExecutionTrace,
  ExportFormat,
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
  PageSourceType,
  PdfTextLayerMode,
  PiiFinding,
  PrivacyProfile,
  ProvenanceEntry,
  QuadPoints,
  RedactionBox,
  ReviewerNote,
  SavedPrompt,
  ScanResponse,
  TargetCommitResponse,
  TargetValidationResponse,
  TemplateDriftReport,
  TemplateMatchResult,
  TemplateSimulationReport,
  TriagePageItem,
} from '../types';

export type { PartialOcrTranslations } from '../utils/i18n';
export type { ServerRedactionResponse } from '../composables/useOcrRedaction';
