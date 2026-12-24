/**
 * Headless AI assist composable enforcing PrivacyProfile consent gating,
 * deterministic policy-hash verification, client-side PII scanning,
 * and native `fetch()` + `ReadableStream` SSE streaming (no `useStream`).
 */

import {
  computed,
  getCurrentScope,
  onScopeDispose,
  readonly,
  ref,
  shallowRef,
  toValue,
  watch,
} from 'vue';
import type { ComputedRef, DeepReadonly, MaybeRef, Ref } from 'vue';
import type {
  AiAssistRequest,
  AiCapabilities,
  AiDoneEventData,
  AiGroundingEntry,
  AiMetaEventData,
  CapabilitiesPayload,
  ContextScope,
  DiffHunk,
  PiiFinding,
  PrivacyProfile,
  SavedPrompt,
} from '../types';
import {
  DEFAULT_OCR_PREFIX,
  isAbortError,
  joinOcrUrl,
  OcrApiError,
  ocrFetchJson,
} from '../utils/http';
import { scanPii } from '../utils/piiScanner';
import { parseAiSseEvent, streamSsePost } from '../utils/sseClient';

export interface AiAssistParams {
  provider?: string | null;
  action_key?: string | null;
  prompt?: string | null;
  scope?: ContextScope;
  selected_text?: string | null;
  page_numbers?: number[];
  target_key?: string | null;
  pseudonymize_pii?: boolean;
  stream?: boolean;
  ocr_text?: string;
}

export interface UseOcrAiOptions {
  prefix?: string;
  capabilities?: MaybeRef<AiCapabilities | null>;
  ocrText?: MaybeRef<string>;
  initialPiiFindings?: MaybeRef<readonly PiiFinding[]>;
  defaultScope?: ContextScope;
}

export interface UseOcrAiReturn {
  isAvailable: ComputedRef<boolean>;
  privacyProfile: ComputedRef<PrivacyProfile | null>;
  consentPolicyHash: ComputedRef<string | null>;
  requiresConsent: ComputedRef<boolean>;
  scope: Readonly<Ref<ContextScope>>;
  pseudonymizePii: Readonly<Ref<boolean>>;
  piiFindings: DeepReadonly<Ref<PiiFinding[]>>;
  isStreaming: Readonly<Ref<boolean>>;
  streamedText: Readonly<Ref<string>>;
  grounding: DeepReadonly<Ref<Record<string, AiGroundingEntry>>>;
  consentModalOpen: Readonly<Ref<boolean>>;
  diffHunks: DeepReadonly<Ref<DiffHunk[]>>;
  savedPrompts: DeepReadonly<Ref<SavedPrompt[]>>;
  lastMeta: DeepReadonly<Ref<AiMetaEventData | null>>;
  lastDone: DeepReadonly<Ref<AiDoneEventData | null>>;
  error: Readonly<Ref<string | null>>;
  setCapabilities: (next: AiCapabilities | null) => void;
  loadCapabilities: () => Promise<AiCapabilities | null>;
  setScope: (nextScope: ContextScope) => void;
  setPseudonymizePii: (enabled: boolean) => void;
  requestAssist: (params: AiAssistParams) => Promise<boolean>;
  confirmConsentAndRun: (overrides?: { pseudonymizePii?: boolean }) => Promise<boolean>;
  cancelConsent: () => void;
  cancelStream: () => void;
  resetStream: () => void;
  acceptHunk: (id: string) => void;
  rejectHunk: (id: string) => void;
}

function buildPolicyConfirmationKey(provider: string | null, policyHash: string | null): string {
  return `${provider ?? ''}::${policyHash ?? ''}`;
}

export function useOcrAi(
  scanId: MaybeRef<string | null>,
  options: UseOcrAiOptions = {},
): UseOcrAiReturn {
  const prefix = options.prefix ?? DEFAULT_OCR_PREFIX;

  const localCapabilities = shallowRef<AiCapabilities | null>(
    options.capabilities !== undefined ? (toValue(options.capabilities) ?? null) : null,
  );
  const serverPolicyHashOverride = shallowRef<string | null>(null);
  const scope = shallowRef<ContextScope>(options.defaultScope ?? 'text_only');
  const pseudonymizePii = shallowRef<boolean>(
    localCapabilities.value?.pseudonymize_pii_default ?? false,
  );
  const piiFindings = ref<PiiFinding[]>(
    options.initialPiiFindings !== undefined ? [...(toValue(options.initialPiiFindings) ?? [])] : [],
  );
  const isStreaming = shallowRef<boolean>(false);
  const streamedText = shallowRef<string>('');
  const grounding = ref<Record<string, AiGroundingEntry>>({});
  const consentModalOpen = shallowRef<boolean>(false);
  const diffHunks = ref<DiffHunk[]>([]);
  const savedPrompts = ref<SavedPrompt[]>([]);
  const lastMeta = shallowRef<AiMetaEventData | null>(null);
  const lastDone = shallowRef<AiDoneEventData | null>(null);
  const error = shallowRef<string | null>(null);

  const activeCapabilities = computed<AiCapabilities | null>(() => localCapabilities.value);
  const isAvailable = computed<boolean>(() => activeCapabilities.value?.enabled === true);
  const privacyProfile = computed<PrivacyProfile | null>(
    () => activeCapabilities.value?.privacy_profile ?? null,
  );
  const consentPolicyHash = computed<string | null>(
    () => serverPolicyHashOverride.value ?? activeCapabilities.value?.consent_policy_hash ?? null,
  );
  const requiresConsent = computed<boolean>(
    () => privacyProfile.value?.requires_consent === true,
  );

  // Explicit consent is tracked strictly in memory per (provider, consent_policy_hash).
  const confirmedPolicyKeys = new Set<string>();
  let pendingParams: AiAssistParams | null = null;
  let activeController: AbortController | null = null;
  let streamSeq = 0;

  if (options.capabilities !== undefined) {
    watch(
      () => toValue(options.capabilities),
      (next) => {
        localCapabilities.value = next ?? null;
        serverPolicyHashOverride.value = null;
        if (next !== null && next !== undefined) {
          pseudonymizePii.value = next.pseudonymize_pii_default;
        }
      },
      { immediate: true },
    );
  }

  if (options.initialPiiFindings !== undefined) {
    watch(
      () => toValue(options.initialPiiFindings),
      (next) => {
        if (next !== undefined) {
          piiFindings.value = [...next];
        }
      },
      { immediate: true },
    );
  }

  const refreshPiiForParams = (params: AiAssistParams): void => {
    const textCandidate =
      params.scope === 'selected_excerpt' && params.selected_text
        ? params.selected_text
        : (params.ocr_text ?? (options.ocrText !== undefined ? toValue(options.ocrText) : undefined));

    if (typeof textCandidate === 'string' && textCandidate.length > 0) {
      piiFindings.value = scanPii(textCandidate);
    }
  };

  const setCapabilities = (next: AiCapabilities | null): void => {
    localCapabilities.value = next;
    serverPolicyHashOverride.value = null;
    if (next !== null) {
      pseudonymizePii.value = next.pseudonymize_pii_default;
    }
  };

  const loadCapabilities = async (): Promise<AiCapabilities | null> => {
    try {
      const { data } = await ocrFetchJson<CapabilitiesPayload>(
        joinOcrUrl(prefix, '/capabilities'),
        { method: 'GET' },
      );
      setCapabilities(data.ai);
      return data.ai;
    } catch (cause) {
      error.value = cause instanceof Error ? cause.message : 'Failed to load AI capabilities.';
      return null;
    }
  };

  const setScope = (nextScope: ContextScope): void => {
    scope.value = nextScope;
  };

  const setPseudonymizePii = (enabled: boolean): void => {
    pseudonymizePii.value = enabled;
  };

  const executeStream = async (params: AiAssistParams, confirmed: boolean): Promise<boolean> => {
    const activeScanId = toValue(scanId);
    if (!activeScanId) {
      error.value = 'No active scan is available for AI assistance.';
      return false;
    }

    activeController?.abort();
    const seq = ++streamSeq;
    const controller = new AbortController();
    activeController = controller;

    const effectiveProvider =
      params.provider ?? activeCapabilities.value?.active_provider ?? null;
    const effectivePolicyHash = consentPolicyHash.value;
    const effectiveScope = params.scope ?? scope.value;
    const effectivePseudonymize = params.pseudonymize_pii ?? pseudonymizePii.value;

    const requestBody: AiAssistRequest = {
      provider: effectiveProvider,
      action_key: params.action_key ?? null,
      prompt: params.prompt ?? null,
      scope: effectiveScope,
      selected_text: params.selected_text ?? null,
      page_numbers: params.page_numbers ?? [1],
      target_key: params.target_key ?? null,
      pseudonymize_pii: effectivePseudonymize,
      stream: params.stream ?? true,
    };

    if (confirmed && effectiveProvider !== null && effectivePolicyHash !== null) {
      requestBody.ai_consent_confirmed = true;
      requestBody.ai_consent_provider = effectiveProvider;
      requestBody.ai_consent_policy_hash = effectivePolicyHash;
    }

    isStreaming.value = true;
    streamedText.value = '';
    grounding.value = {};
    lastMeta.value = null;
    lastDone.value = null;
    error.value = null;

    try {
      await streamSsePost(
        joinOcrUrl(prefix, `/scans/${encodeURIComponent(activeScanId)}/ai/assist`),
        requestBody,
        {
          signal: controller.signal,
          parseEvent: (message) => parseAiSseEvent(message.event, message.data),
          onEvent: (event) => {
            if (seq !== streamSeq) {
              return;
            }

            switch (event.event) {
              case 'meta':
                lastMeta.value = event.data;
                return;
              case 'delta':
                streamedText.value += event.data.text;
                return;
              case 'grounding':
                grounding.value = { ...grounding.value, ...event.data.fields };
                return;
              case 'done':
                lastDone.value = event.data;
                if (streamedText.value.length === 0 && typeof event.data.content === 'string') {
                  streamedText.value = event.data.content;
                }
                return;
              case 'error':
                error.value = event.data.message;
                return;
            }
          },
        },
      );

      return error.value === null;
    } catch (cause) {
      // Preserve partial streamed text non-destructively when cancelled mid-flight (§6).
      if (isAbortError(cause) || seq !== streamSeq) {
        return false;
      }

      if (cause instanceof OcrApiError && cause.status === 428) {
        const requiredProvider =
          typeof cause.payload?.required_provider === 'string'
            ? cause.payload.required_provider
            : effectiveProvider;
        const freshHash =
          typeof cause.payload?.consent_policy_hash === 'string'
            ? cause.payload.consent_policy_hash
            : consentPolicyHash.value;

        confirmedPolicyKeys.delete(buildPolicyConfirmationKey(requiredProvider, effectivePolicyHash));
        if (freshHash !== null) {
          serverPolicyHashOverride.value = freshHash;
        }
        pendingParams = { ...params, provider: requiredProvider ?? params.provider };
        consentModalOpen.value = true;
        error.value = cause.message;
        return false;
      }

      error.value = cause instanceof Error ? cause.message : 'AI assistance request failed.';
      return false;
    } finally {
      if (activeController === controller) {
        activeController = null;
      }
      if (seq === streamSeq) {
        isStreaming.value = false;
      }
    }
  };

  const requestAssist = async (params: AiAssistParams): Promise<boolean> => {
    if (!isAvailable.value) {
      error.value = 'AI assistance is currently disabled.';
      return false;
    }

    refreshPiiForParams(params);

    const effectiveProvider =
      params.provider ?? activeCapabilities.value?.active_provider ?? null;
    const confirmationKey = buildPolicyConfirmationKey(effectiveProvider, consentPolicyHash.value);

    if (requiresConsent.value && !confirmedPolicyKeys.has(confirmationKey)) {
      pendingParams = { ...params, provider: effectiveProvider };
      consentModalOpen.value = true;
      return false;
    }

    return await executeStream(params, requiresConsent.value);
  };

  const confirmConsentAndRun = async (
    overrides: { pseudonymizePii?: boolean } = {},
  ): Promise<boolean> => {
    if (overrides.pseudonymizePii !== undefined) {
      pseudonymizePii.value = overrides.pseudonymizePii;
    }

    const paramsToRun = pendingParams;
    const effectiveProvider =
      paramsToRun?.provider ?? activeCapabilities.value?.active_provider ?? null;
    const policyHash = consentPolicyHash.value;

    if (effectiveProvider === null || policyHash === null) {
      error.value = 'Missing AI provider consent policy details.';
      return false;
    }

    confirmedPolicyKeys.add(buildPolicyConfirmationKey(effectiveProvider, policyHash));
    consentModalOpen.value = false;
    pendingParams = null;

    if (paramsToRun === null) {
      return true;
    }

    return await executeStream(
      {
        ...paramsToRun,
        pseudonymize_pii: overrides.pseudonymizePii ?? paramsToRun.pseudonymize_pii ?? pseudonymizePii.value,
      },
      true,
    );
  };

  const cancelConsent = (): void => {
    consentModalOpen.value = false;
    pendingParams = null;
  };

  const cancelStream = (): void => {
    streamSeq += 1;
    if (activeController !== null) {
      activeController.abort();
      activeController = null;
    }
    isStreaming.value = false;
  };

  const resetStream = (): void => {
    cancelStream();
    streamedText.value = '';
    grounding.value = {};
    diffHunks.value = [];
    lastMeta.value = null;
    lastDone.value = null;
    error.value = null;
  };

  watch(
    () => toValue(scanId),
    () => {
      resetStream();
      cancelConsent();
    },
  );

  const acceptHunk = (id: string): void => {
    diffHunks.value = diffHunks.value.map((hunk) =>
      hunk.id === id ? { ...hunk, status: 'accepted' } : hunk,
    );
  };

  const rejectHunk = (id: string): void => {
    diffHunks.value = diffHunks.value.map((hunk) =>
      hunk.id === id ? { ...hunk, status: 'rejected' } : hunk,
    );
  };

  if (getCurrentScope()) {
    onScopeDispose(() => {
      cancelStream();
      pendingParams = null;
    });
  }

  return {
    isAvailable,
    privacyProfile,
    consentPolicyHash,
    requiresConsent,
    scope: readonly(scope),
    pseudonymizePii: readonly(pseudonymizePii),
    piiFindings: readonly(piiFindings),
    isStreaming: readonly(isStreaming),
    streamedText: readonly(streamedText),
    grounding: readonly(grounding),
    consentModalOpen: readonly(consentModalOpen),
    diffHunks: readonly(diffHunks),
    savedPrompts: readonly(savedPrompts),
    lastMeta: readonly(lastMeta),
    lastDone: readonly(lastDone),
    error: readonly(error),
    setCapabilities,
    loadCapabilities,
    setScope,
    setPseudonymizePii,
    requestAssist,
    confirmConsentAndRun,
    cancelConsent,
    cancelStream,
    resetStream,
    acceptHunk,
    rejectHunk,
  };
}
