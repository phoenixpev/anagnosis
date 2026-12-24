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
  AiCompareResultRow,
  AiConsentPayload,
  AiDoneEventData,
  AiGroundingEntry,
  AiMetaEventData,
  BrowserPromptCapabilityDescriptor,
  CapabilitiesPayload,
  ContextScope,
  DiffHunk,
  PiiFinding,
  PrivacyProfile,
  SavedPrompt,
} from '../types';
import {
  completePromptOnDevice,
  detectBrowserPromptAi,
  isBrowserPromptAiPresent,
} from '../utils/browserPromptAi';
import {
  DEFAULT_OCR_PREFIX,
  isAbortError,
  joinOcrUrl,
  OcrApiError,
  ocrFetchJson,
} from '../utils/http';
import { maskPii, scanPii } from '../utils/piiScanner';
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

export interface SavePromptInput {
  label: string;
  prompt: string;
  default_scope?: ContextScope;
}

export interface UseOcrAiOptions {
  prefix?: string;
  capabilities?: MaybeRef<AiCapabilities | null>;
  ocrText?: MaybeRef<string>;
  selectedText?: MaybeRef<string>;
  initialPiiFindings?: MaybeRef<readonly PiiFinding[]>;
  initialSavedPrompts?: MaybeRef<readonly SavedPrompt[]>;
  defaultScope?: ContextScope;
  inputCostPerMillionUsd?: number;
  outputCostPerMillionUsd?: number;
  estimatedOutputTokens?: number;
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
  isLoadingPrompts: Readonly<Ref<boolean>>;
  tokenEstimate: ComputedRef<number>;
  estimatedCostUsd: ComputedRef<number>;
  browserAiAvailable: Readonly<Ref<boolean>>;
  comparisonResults: DeepReadonly<Ref<AiCompareResultRow[]>>;
  isComparing: Readonly<Ref<boolean>>;
  lastMeta: DeepReadonly<Ref<AiMetaEventData | null>>;
  lastDone: DeepReadonly<Ref<AiDoneEventData | null>>;
  error: Readonly<Ref<string | null>>;
  setCapabilities: (next: AiCapabilities | null) => void;
  loadCapabilities: () => Promise<AiCapabilities | null>;
  checkBrowserAi: () => Promise<BrowserPromptCapabilityDescriptor>;
  compareProviders: (
    providers: readonly string[],
    params?: AiAssistParams,
    consentByProvider?: Readonly<Record<string, AiConsentPayload>>,
    compareOptions?: { merge?: boolean },
  ) => Promise<AiCompareResultRow[]>;
  clearComparison: () => void;
  setScope: (nextScope: ContextScope) => void;
  setPseudonymizePii: (enabled: boolean) => void;
  requestAssist: (params: AiAssistParams) => Promise<boolean>;
  confirmConsentAndRun: (overrides?: { pseudonymizePii?: boolean }) => Promise<boolean>;
  cancelConsent: () => void;
  cancelStream: () => void;
  resetStream: () => void;
  acceptHunk: (id: string) => void;
  rejectHunk: (id: string) => void;
  setDiffHunks: (hunks: readonly DiffHunk[]) => void;
  applyAcceptedHunks: (original: string) => string;
  loadSavedPrompts: () => Promise<SavedPrompt[]>;
  savePrompt: (input: SavePromptInput) => Promise<SavedPrompt | null>;
  deletePrompt: (id: string) => Promise<boolean>;
}

const DEFAULT_COST_PER_MILLION_USD: Readonly<Record<string, { input: number; output: number }>> = {
  openai: { input: 0.4, output: 1.6 },
  anthropic: { input: 3.0, output: 15.0 },
  gemini: { input: 0.3, output: 2.5 },
  ollama: { input: 0, output: 0 },
  browser: { input: 0, output: 0 },
  fake: { input: 0, output: 0 },
};

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function estimateUtf8Tokens(text: string): number {
  if (text.length === 0) {
    return 0;
  }
  return Math.ceil(new TextEncoder().encode(text).length / 4);
}

function pseudonymizeLocalText(text: string): string {
  const findings = scanPii(text);
  if (findings.length === 0) {
    return text;
  }

  let output = text;
  // Replace from end to start so earlier character offsets remain valid.
  for (let i = findings.length - 1; i >= 0; i -= 1) {
    const finding = findings[i];
    if (finding === undefined) {
      continue;
    }
    const rawSlice = output.slice(finding.start_offset, finding.end_offset);
    const masked = maskPii(finding.type, rawSlice);
    output = `${output.slice(0, finding.start_offset)}${masked}${output.slice(finding.end_offset)}`;
  }

  return output;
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
  const savedPrompts = ref<SavedPrompt[]>(
    options.initialSavedPrompts !== undefined ? [...(toValue(options.initialSavedPrompts) ?? [])] : [],
  );
  const isLoadingPrompts = shallowRef<boolean>(false);
  const browserAiAvailable = shallowRef<boolean>(false);
  const comparisonResults = ref<AiCompareResultRow[]>([]);
  const isComparing = shallowRef<boolean>(false);
  const lastMeta = shallowRef<AiMetaEventData | null>(null);
  const lastMetaScope = shallowRef<ContextScope | null>(null);
  const activeSelectedText = shallowRef<string | null>(null);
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

  const tokenEstimate = computed<number>(() => {
    const rawText =
      scope.value === 'selected_excerpt'
        ? options.selectedText !== undefined
          ? toValue(options.selectedText)
          : (activeSelectedText.value ?? '')
        : options.ocrText !== undefined
          ? toValue(options.ocrText)
          : '';
    const localEstimate = estimateUtf8Tokens(rawText);
    if (localEstimate > 0) {
      return localEstimate;
    }
    if (lastMetaScope.value === null || lastMetaScope.value === scope.value) {
      return lastMeta.value?.estimated_input_tokens ?? 0;
    }
    return 0;
  });

  const estimatedCostUsd = computed<number>(() => {
    const serverCost = lastDone.value?.estimated_cost_usd;
    if (typeof serverCost === 'number' && Number.isFinite(serverCost)) {
      return serverCost;
    }

    const providerKey = (activeCapabilities.value?.active_provider ?? lastMeta.value?.provider ?? '').toLowerCase();
    const fallbackRate = DEFAULT_COST_PER_MILLION_USD[providerKey] ?? { input: 0, output: 0 };
    const inputRate = options.inputCostPerMillionUsd ?? fallbackRate.input;
    const outputRate = options.outputCostPerMillionUsd ?? fallbackRate.output;
    const inputTokens = lastDone.value?.input_tokens ?? tokenEstimate.value;
    const outputTokens = lastDone.value?.output_tokens ?? options.estimatedOutputTokens ?? 0;

    const cost = ((Math.max(0, inputTokens) * Math.max(0, inputRate)) + (Math.max(0, outputTokens) * Math.max(0, outputRate))) / 1_000_000;
    return Number(cost.toFixed(6));
  });

  // Explicit consent is tracked strictly in memory per (provider, consent_policy_hash).
  const confirmedPolicyKeys = new Set<string>();
  const confirmedHashByProvider = new Map<string, string>();
  let pendingParams: AiAssistParams | null = null;
  let activeController: AbortController | null = null;
  let capabilitiesController: AbortController | null = null;
  let compareController: AbortController | null = null;
  let promptsLoadController: AbortController | null = null;
  const promptMutationControllers = new Set<AbortController>();
  let streamSeq = 0;
  let capabilitiesSeq = 0;
  let compareSeq = 0;
  let promptsSeq = 0;
  let activePromptRequests = 0;
  let disposed = false;

  const checkBrowserAi = async (): Promise<BrowserPromptCapabilityDescriptor> => {
    const descriptor = await detectBrowserPromptAi();
    if (!disposed) {
      browserAiAvailable.value = descriptor.available;
    }
    return descriptor;
  };

  if (isBrowserPromptAiPresent()) {
    void checkBrowserAi();
  }

  const beginPromptRequest = (): void => {
    activePromptRequests += 1;
    isLoadingPrompts.value = true;
  };

  const endPromptRequest = (): void => {
    activePromptRequests = Math.max(0, activePromptRequests - 1);
    if (activePromptRequests === 0) {
      isLoadingPrompts.value = false;
    }
  };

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

  if (options.initialSavedPrompts !== undefined) {
    watch(
      () => toValue(options.initialSavedPrompts),
      (next) => {
        if (next !== undefined) {
          savedPrompts.value = [...next];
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

  const applyCapabilities = (next: AiCapabilities | null): void => {
    localCapabilities.value = next;
    serverPolicyHashOverride.value = null;
    if (next !== null) {
      pseudonymizePii.value = next.pseudonymize_pii_default;
    }
  };

  const setCapabilities = (next: AiCapabilities | null): void => {
    capabilitiesSeq += 1;
    capabilitiesController?.abort();
    capabilitiesController = null;
    applyCapabilities(next);
  };

  const loadCapabilities = async (): Promise<AiCapabilities | null> => {
    capabilitiesController?.abort();
    const seq = ++capabilitiesSeq;
    const controller = new AbortController();
    capabilitiesController = controller;

    try {
      const { data } = await ocrFetchJson<CapabilitiesPayload>(
        joinOcrUrl(prefix, '/capabilities'),
        { method: 'GET', signal: controller.signal },
      );
      if (disposed || seq !== capabilitiesSeq) {
        return null;
      }
      applyCapabilities(data.ai);
      return data.ai;
    } catch (cause) {
      if (isAbortError(cause) || disposed || seq !== capabilitiesSeq) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to load AI capabilities.';
      return null;
    } finally {
      if (capabilitiesController === controller) {
        capabilitiesController = null;
      }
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
    diffHunks.value = [];
    lastMeta.value = null;
    lastMetaScope.value = null;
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
                lastMetaScope.value = effectiveScope;
                lastMeta.value = event.data;
                return;
              case 'delta':
                streamedText.value += event.data.text;
                return;
              case 'grounding':
                grounding.value = { ...grounding.value, ...event.data.fields };
                return;
              case 'diff':
                diffHunks.value = event.data.hunks.map((hunk) => ({ ...hunk }));
                return;
              case 'done':
                lastDone.value = event.data;
                if (Array.isArray(event.data.diff_hunks) && event.data.diff_hunks.length > 0) {
                  diffHunks.value = event.data.diff_hunks.map((hunk) => ({ ...hunk }));
                }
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
        if (requiredProvider !== null && confirmedHashByProvider.get(requiredProvider) === effectivePolicyHash) {
          confirmedHashByProvider.delete(requiredProvider);
        }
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

    if (params.selected_text !== undefined) {
      activeSelectedText.value = params.selected_text ?? null;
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
    confirmedHashByProvider.set(effectiveProvider, policyHash);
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

  const clearComparison = (): void => {
    compareSeq += 1;
    compareController?.abort();
    compareController = null;
    isComparing.value = false;
    comparisonResults.value = [];
  };

  const compareProviders = async (
    providers: readonly string[],
    params: AiAssistParams = {},
    consentByProvider: Readonly<Record<string, AiConsentPayload>> = {},
    compareOptions: { merge?: boolean } = {},
  ): Promise<AiCompareResultRow[]> => {
    const activeScanId = toValue(scanId);
    if (!activeScanId) {
      error.value = 'No active scan is available for provider comparison.';
      return [];
    }

    const seen = new Set<string>();
    const normalizedProviders: string[] = [];
    for (const provider of providers) {
      const trimmed = provider.trim();
      if (trimmed.length > 0 && !seen.has(trimmed)) {
        seen.add(trimmed);
        normalizedProviders.push(trimmed);
      }
    }

    const cappedProviders = normalizedProviders.slice(0, 5);
    if (cappedProviders.length === 0) {
      error.value = 'Select at least one AI provider to compare.';
      return [];
    }

    const effectiveConsents: Record<string, AiConsentPayload> = {};
    for (const provider of cappedProviders) {
      const explicit = consentByProvider[provider];
      if (explicit !== undefined) {
        effectiveConsents[provider] = explicit;
        if (explicit.ai_consent_confirmed && explicit.ai_consent_policy_hash.length > 0) {
          const consentProvider = explicit.ai_consent_provider || provider;
          confirmedPolicyKeys.add(
            buildPolicyConfirmationKey(consentProvider, explicit.ai_consent_policy_hash),
          );
          confirmedHashByProvider.set(consentProvider, explicit.ai_consent_policy_hash);
        }
        continue;
      }

      const cachedHash = confirmedHashByProvider.get(provider);
      if (
        cachedHash !== undefined &&
        confirmedPolicyKeys.has(buildPolicyConfirmationKey(provider, cachedHash))
      ) {
        effectiveConsents[provider] = {
          ai_consent_confirmed: true,
          ai_consent_provider: provider,
          ai_consent_policy_hash: cachedHash,
        };
      }
    }

    compareController?.abort();
    const seq = ++compareSeq;
    const controller = new AbortController();
    compareController = controller;
    isComparing.value = true;
    error.value = null;

    const effectiveScope = params.scope ?? scope.value;
    const effectivePseudonymize = params.pseudonymize_pii ?? pseudonymizePii.value;
    const selectedExcerpt =
      params.selected_text ??
      (options.selectedText !== undefined ? toValue(options.selectedText) : null);

    try {
      const { data } = await ocrFetchJson<
        AiCompareResultRow[] | { results?: AiCompareResultRow[]; data?: AiCompareResultRow[] }
      >(joinOcrUrl(prefix, `/scans/${encodeURIComponent(activeScanId)}/ai/compare`), {
        method: 'POST',
        signal: controller.signal,
        body: JSON.stringify({
          providers: cappedProviders,
          action_key: params.action_key ?? null,
          prompt: params.prompt ?? null,
          scope: effectiveScope,
          selected_text: effectiveScope === 'selected_excerpt' ? selectedExcerpt : null,
          page_numbers: params.page_numbers ?? [1],
          target_key: params.target_key ?? null,
          pseudonymize_pii: effectivePseudonymize,
          consent_by_provider: effectiveConsents,
        }),
      });

      if (disposed || seq !== compareSeq) {
        return [];
      }

      const rawRows: AiCompareResultRow[] = Array.isArray(data)
        ? data
        : Array.isArray(data.results)
          ? data.results
          : Array.isArray(data.data)
            ? data.data
            : [];

      const enrichedRows: AiCompareResultRow[] = [];
      for (const row of rawRows) {
        if (row.status === 'consent_required') {
          const sentConsent = effectiveConsents[row.provider];
          if (sentConsent !== undefined) {
            confirmedPolicyKeys.delete(
              buildPolicyConfirmationKey(row.provider, sentConsent.ai_consent_policy_hash),
            );
            if (confirmedHashByProvider.get(row.provider) === sentConsent.ai_consent_policy_hash) {
              confirmedHashByProvider.delete(row.provider);
            }
          }
        }

        if (
          row.provider === 'browser' &&
          row.status === 'client_only' &&
          isBrowserPromptAiPresent()
        ) {
          let isBrowserReady = browserAiAvailable.value;
          if (!isBrowserReady) {
            const descriptor = await checkBrowserAi();
            if (disposed || seq !== compareSeq) {
              return [];
            }
            isBrowserReady = descriptor.available;
          }

          if (isBrowserReady) {
            const contextText =
              effectiveScope === 'selected_excerpt'
                ? (selectedExcerpt ?? '')
                : (params.ocr_text ?? (options.ocrText !== undefined ? toValue(options.ocrText) : ''));
            const safeContext = effectivePseudonymize
              ? pseudonymizeLocalText(contextText)
              : contextText;
            const composedPrompt = [params.prompt?.trim() ?? '', safeContext]
              .filter((part) => part.length > 0)
              .join('\n\n');

            if (composedPrompt.length > 0) {
              try {
                const localResult = await completePromptOnDevice(composedPrompt, {
                  signal: controller.signal,
                });
                if (disposed || seq !== compareSeq) {
                  return [];
                }
                const inputTokens = estimateUtf8Tokens(composedPrompt);
                const outputTokens = estimateUtf8Tokens(localResult.content);
                enrichedRows.push({
                  ...row,
                  locality: 'browser',
                  content: localResult.content,
                  input_tokens: inputTokens,
                  output_tokens: outputTokens,
                  latency_ms: localResult.latency_ms,
                  error: null,
                  error_code: null,
                  http_status: 200,
                  status: 'completed',
                });
                continue;
              } catch (localCause) {
                if (isAbortError(localCause) || disposed || seq !== compareSeq) {
                  return [];
                }
                enrichedRows.push({
                  ...row,
                  status: 'error',
                  error:
                    localCause instanceof Error
                      ? localCause.message
                      : 'On-device browser prompt execution failed.',
                });
                continue;
              }
            }
          }
        }

        enrichedRows.push(row);
      }

      if (compareOptions.merge === true && comparisonResults.value.length > 0) {
        const merged = [...comparisonResults.value];
        for (const row of enrichedRows) {
          const existingIndex = merged.findIndex((entry) => entry.provider === row.provider);
          if (existingIndex === -1) {
            merged.push(row);
          } else {
            merged[existingIndex] = row;
          }
        }
        comparisonResults.value = merged;
        return merged;
      }

      comparisonResults.value = enrichedRows;
      return enrichedRows;
    } catch (cause) {
      if (isAbortError(cause) || disposed || seq !== compareSeq) {
        return [];
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to compare AI providers.';
      return [];
    } finally {
      if (compareController === controller) {
        compareController = null;
      }
      if (seq === compareSeq) {
        isComparing.value = false;
      }
    }
  };

  const resetStream = (): void => {
    cancelStream();
    clearComparison();
    streamedText.value = '';
    grounding.value = {};
    diffHunks.value = [];
    lastMeta.value = null;
    lastMetaScope.value = null;
    activeSelectedText.value = null;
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

  const setDiffHunks = (hunks: readonly DiffHunk[]): void => {
    diffHunks.value = hunks.map((hunk) => ({ ...hunk }));
  };

  const applyAcceptedHunks = (original: string): string => {
    const hunks = diffHunks.value;
    if (hunks.length === 0) {
      return original;
    }

    const originalLines = original === '' ? [] : original.replace(/\r\n|\r/g, '\n').split('\n');
    const sorted = hunks
      .map((hunk, position) => ({ hunk, position }))
      .sort((a, b) => (a.hunk.start_line - b.hunk.start_line) || (a.position - b.position));

    const result: string[] = [];
    let cursor = 0;

    for (const { hunk } of sorted) {
      const startIdx = Math.max(0, hunk.start_line - 1);
      if (startIdx > cursor) {
        result.push(...originalLines.slice(cursor, startIdx));
        cursor = startIdx;
      }

      const origLines =
        hunk.original_lines !== undefined
          ? hunk.original_lines
          : hunk.original === ''
            ? []
            : hunk.original.replace(/\r\n|\r/g, '\n').split('\n');
      const propLines =
        hunk.proposed_lines !== undefined
          ? hunk.proposed_lines
          : hunk.proposed === ''
            ? []
            : hunk.proposed.replace(/\r\n|\r/g, '\n').split('\n');

      if (hunk.type === 'equal') {
        result.push(...origLines);
      } else if (hunk.status === 'accepted') {
        result.push(...propLines);
      } else {
        result.push(...origLines);
      }

      cursor = Math.max(cursor, startIdx + origLines.length);
    }

    if (cursor < originalLines.length) {
      result.push(...originalLines.slice(cursor));
    }

    return result.join('\n');
  };

  const loadSavedPrompts = async (): Promise<SavedPrompt[]> => {
    promptsLoadController?.abort();
    const seq = ++promptsSeq;
    const controller = new AbortController();
    promptsLoadController = controller;
    beginPromptRequest();
    error.value = null;

    try {
      const { data } = await ocrFetchJson<unknown>(joinOcrUrl(prefix, '/ai/prompts'), {
        method: 'GET',
        signal: controller.signal,
      });

      if (disposed || seq !== promptsSeq) {
        return savedPrompts.value;
      }

      const list: SavedPrompt[] = Array.isArray(data)
        ? (data as SavedPrompt[])
        : isPlainRecord(data) && Array.isArray(data['prompts'])
          ? (data['prompts'] as SavedPrompt[])
          : isPlainRecord(data) && Array.isArray(data['data'])
            ? (data['data'] as SavedPrompt[])
            : [];

      savedPrompts.value = list;
      return list;
    } catch (cause) {
      if (isAbortError(cause) || disposed || seq !== promptsSeq) {
        return savedPrompts.value;
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to load saved prompts.';
      return savedPrompts.value;
    } finally {
      if (promptsLoadController === controller) {
        promptsLoadController = null;
      }
      endPromptRequest();
    }
  };

  const savePrompt = async (input: SavePromptInput): Promise<SavedPrompt | null> => {
    const label = input.label.trim();
    const prompt = input.prompt.trim();
    if (label.length === 0 || prompt.length === 0) {
      error.value = 'Prompt label and text are required.';
      return null;
    }

    const controller = new AbortController();
    promptMutationControllers.add(controller);
    beginPromptRequest();
    error.value = null;

    try {
      const { data } = await ocrFetchJson<SavedPrompt | { prompt?: SavedPrompt }>(
        joinOcrUrl(prefix, '/ai/prompts'),
        {
          method: 'POST',
          signal: controller.signal,
          body: JSON.stringify({
            label,
            prompt,
            default_scope: input.default_scope ?? scope.value,
          }),
        },
      );

      if (disposed || controller.signal.aborted) {
        return null;
      }

      promptsSeq += 1;
      promptsLoadController?.abort();
      promptsLoadController = null;

      const saved: SavedPrompt =
        isPlainRecord(data) && isPlainRecord(data['prompt'])
          ? (data['prompt'] as unknown as SavedPrompt)
          : (data as SavedPrompt);

      savedPrompts.value = [
        saved,
        ...savedPrompts.value.filter((item) => item.id !== saved.id),
      ];
      return saved;
    } catch (cause) {
      if (isAbortError(cause) || disposed) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to save prompt.';
      return null;
    } finally {
      promptMutationControllers.delete(controller);
      endPromptRequest();
    }
  };

  const deletePrompt = async (id: string): Promise<boolean> => {
    if (!id) {
      return false;
    }

    const controller = new AbortController();
    promptMutationControllers.add(controller);
    beginPromptRequest();
    error.value = null;

    try {
      await ocrFetchJson<unknown>(joinOcrUrl(prefix, `/ai/prompts/${encodeURIComponent(id)}`), {
        method: 'DELETE',
        signal: controller.signal,
      });

      if (disposed || controller.signal.aborted) {
        return false;
      }

      promptsSeq += 1;
      promptsLoadController?.abort();
      promptsLoadController = null;

      savedPrompts.value = savedPrompts.value.filter((item) => item.id !== id);
      return true;
    } catch (cause) {
      if (isAbortError(cause) || disposed) {
        return false;
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to delete prompt.';
      return false;
    } finally {
      promptMutationControllers.delete(controller);
      endPromptRequest();
    }
  };

  if (getCurrentScope()) {
    onScopeDispose(() => {
      disposed = true;
      cancelStream();
      compareSeq += 1;
      compareController?.abort();
      compareController = null;
      capabilitiesSeq += 1;
      capabilitiesController?.abort();
      capabilitiesController = null;
      promptsSeq += 1;
      promptsLoadController?.abort();
      promptsLoadController = null;
      for (const controller of promptMutationControllers) {
        controller.abort();
      }
      promptMutationControllers.clear();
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
    isLoadingPrompts: readonly(isLoadingPrompts),
    tokenEstimate,
    estimatedCostUsd,
    browserAiAvailable: readonly(browserAiAvailable),
    comparisonResults: readonly(comparisonResults),
    isComparing: readonly(isComparing),
    lastMeta: readonly(lastMeta),
    lastDone: readonly(lastDone),
    error: readonly(error),
    setCapabilities,
    loadCapabilities,
    checkBrowserAi,
    compareProviders,
    clearComparison,
    setScope,
    setPseudonymizePii,
    requestAssist,
    confirmConsentAndRun,
    cancelConsent,
    cancelStream,
    resetStream,
    acceptHunk,
    rejectHunk,
    setDiffHunks,
    applyAcceptedHunks,
    loadSavedPrompts,
    savePrompt,
    deletePrompt,
  };
}
