<script setup lang="ts">
import { computed, nextTick, onMounted, ref, shallowRef, useId, useTemplateRef, watch } from 'vue';
import { useOcrAi } from '../composables/useOcrAi';
import type { AiAssistParams } from '../composables/useOcrAi';
import type {
  AiActionDescriptor,
  AiCapabilities,
  AiCompareResultRow,
  AiConsentPayload,
  ContextScope,
  DiffHunk,
  PiiFinding,
  PrivacyProfile,
  SavedPrompt,
} from '../types';
import { DEFAULT_OCR_PREFIX } from '../utils/http';
import { formatTranslation, resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';
import OcrAiConsentModal from './OcrAiConsentModal.vue';
import OcrPrivacyBadge from './OcrPrivacyBadge.vue';

const {
  scanId,
  ocrText = '',
  selectedText = '',
  piiFindings = [],
  targetKey = null,
  capabilities = undefined,
  savedPrompts = undefined,
  diffHunks = undefined,
  prefix = DEFAULT_OCR_PREFIX,
  activePage = 1,
  translations = null,
} = defineProps<{
  scanId: string | null;
  ocrText?: string;
  selectedText?: string;
  piiFindings?: readonly PiiFinding[];
  targetKey?: string | null;
  capabilities?: AiCapabilities | null;
  savedPrompts?: readonly SavedPrompt[];
  diffHunks?: readonly DiffHunk[];
  prefix?: string;
  activePage?: number;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  'apply-text': [newText: string];
  'apply-fields': [fields: Record<string, unknown>];
  'open-redaction': [];
}>();

const promptId = useId();
const scopeId = useId();
const pseudoId = useId();
const savedPromptSelectId = useId();
const promptLabelId = useId();
const compareTitleId = useId();
const compareDrawerId = useId();
const compareActionSelectId = useId();
const savedPromptSelectRef = useTemplateRef<HTMLSelectElement>('savedPromptSelectEl');
const compareTriggerRef = useTemplateRef<HTMLButtonElement>('compareTriggerEl');

const t = computed(() => resolveTranslations(translations));

const ai = useOcrAi(computed(() => scanId), {
  prefix,
  capabilities: capabilities !== undefined ? computed(() => capabilities ?? null) : undefined,
  ocrText: computed(() => ocrText),
  selectedText: computed(() => selectedText),
  initialPiiFindings: computed(() => piiFindings),
  initialSavedPrompts: savedPrompts !== undefined ? computed(() => savedPrompts) : undefined,
});

const localCapabilities = shallowRef<AiCapabilities | null>(capabilities ?? null);
const promptInput = shallowRef<string>('');
const promptLabelInput = shallowRef<string>('');
const selectedSavedPromptId = shallowRef<string>('');
const selectedScope = shallowRef<ContextScope>('text_only');
const pseudonymizeToggle = shallowRef<boolean>(false);
const lastRequestParams = shallowRef<AiAssistParams | null>(null);
const streamStatusAnnouncement = shallowRef<string>('');
const compareDrawerOpen = shallowRef<boolean>(false);
const selectedCompareProviders = shallowRef<string[]>([]);
const selectedCompareActionKey = shallowRef<string>('');
const compareConsents = ref<Record<string, AiConsentPayload>>({});
type PendingCompareConsentRow = Readonly<
  Pick<AiCompareResultRow, 'provider' | 'locality' | 'consent_policy_hash'>
>;
const pendingCompareConsentRow = shallowRef<PendingCompareConsentRow | null>(null);
let compareActionInitialized = false;

const MAX_COMPARE_PROVIDERS = 5 as const;

watch(
  () => diffHunks,
  (next) => {
    if (next !== undefined) {
      ai.setDiffHunks(next);
    }
  },
  { immediate: true },
);

watch(
  () => ai.isStreaming.value,
  (streaming, wasStreaming) => {
    if (streaming && !wasStreaming) {
      streamStatusAnnouncement.value = 'AI response streaming started.';
    } else if (!streaming && wasStreaming) {
      if (ai.error.value) {
        streamStatusAnnouncement.value = 'AI response stopped with an error.';
      } else if (ai.streamedText.value.length > 0) {
        streamStatusAnnouncement.value = 'AI response draft ready.';
      } else {
        streamStatusAnnouncement.value = 'AI response cancelled.';
      }
    }
  },
);

watch(
  () => capabilities,
  (next) => {
    if (next !== undefined) {
      localCapabilities.value = next;
      ai.setCapabilities(next);
      pseudonymizeToggle.value = next?.pseudonymize_pii_default ?? false;
    }
  },
  { immediate: true },
);

onMounted(() => {
  if (capabilities === undefined) {
    void ai.loadCapabilities().then((loaded) => {
      localCapabilities.value = loaded;
      if (loaded !== null) {
        pseudonymizeToggle.value = loaded.pseudonymize_pii_default;
      }
    });
  }
});

watch(
  () => localCapabilities.value?.providers,
  (providers) => {
    if (!Array.isArray(providers) || providers.length === 0) {
      selectedCompareProviders.value = [];
      return;
    }
    const allowed = new Set(providers);
    const pruned = selectedCompareProviders.value.filter((entry) => allowed.has(entry));
    selectedCompareProviders.value =
      pruned.length > 0 ? pruned.slice(0, MAX_COMPARE_PROVIDERS) : providers.slice(0, MAX_COMPARE_PROVIDERS);
  },
  { immediate: true },
);

watch(
  () => scanId,
  () => {
    pendingCompareConsentRow.value = null;
  },
);

const configuredProviders = computed<string[]>(
  () => localCapabilities.value?.providers ?? [],
);

const showCompareTrigger = computed<boolean>(
  () =>
    configuredProviders.value.length > 1 ||
    ai.comparisonResults.value.length > 0 ||
    ai.isComparing.value,
);

const showCompareDrawer = computed<boolean>(
  () =>
    compareDrawerOpen.value ||
    ai.isComparing.value ||
    ai.comparisonResults.value.length > 0,
);

const registeredActions = computed<AiActionDescriptor[]>(
  () => localCapabilities.value?.actions ?? [],
);

watch(
  registeredActions,
  (actions) => {
    if (actions.length === 0) {
      selectedCompareActionKey.value = '';
      return;
    }
    if (
      selectedCompareActionKey.value !== '' &&
      !actions.some((action) => action.key === selectedCompareActionKey.value)
    ) {
      selectedCompareActionKey.value = actions[0]?.key ?? '';
      return;
    }
    if (!compareActionInitialized) {
      selectedCompareActionKey.value = actions[0]?.key ?? '';
      compareActionInitialized = true;
    }
  },
  { immediate: true },
);

const canRunCompare = computed<boolean>(
  () =>
    !ai.isComparing.value &&
    Boolean(scanId) &&
    selectedCompareProviders.value.length > 0 &&
    selectedCompareProviders.value.length <= MAX_COMPARE_PROVIDERS &&
    !isExcerptEmpty.value &&
    (promptInput.value.trim().length > 0 || selectedCompareActionKey.value !== ''),
);

const consentModalOpen = computed<boolean>(
  () => ai.consentModalOpen.value || pendingCompareConsentRow.value !== null,
);

const consentModalProfile = computed<PrivacyProfile | null>(() => {
  const row = pendingCompareConsentRow.value;
  if (row !== null) {
    return {
      provider_name: row.provider,
      locality: row.locality ?? 'external',
      requires_consent: true,
      endpoint_region: null,
      privacy_policy_url: null,
    };
  }
  return ai.privacyProfile.value;
});

const consentModalPolicyHash = computed<string | null>(() => {
  const row = pendingCompareConsentRow.value;
  if (row !== null) {
    return row.consent_policy_hash;
  }
  return ai.consentPolicyHash.value;
});

const allowFreeform = computed<boolean>(
  () => localCapabilities.value?.allow_freeform_prompts !== false,
);

const allowImageContext = computed<boolean>(
  () => localCapabilities.value?.allow_image_context === true,
);

const activePayloadPreview = computed<string>(() => {
  if (selectedScope.value === 'selected_excerpt') {
    return selectedText;
  }

  return ocrText;
});

const isExcerptEmpty = computed<boolean>(
  () => selectedScope.value === 'selected_excerpt' && selectedText.trim().length === 0,
);

const payloadBytes = computed<number>(() => {
  if (activePayloadPreview.value.length === 0) {
    return 0;
  }

  return new TextEncoder().encode(activePayloadPreview.value).length;
});

const estimatedTokens = computed<number>(() => Math.ceil(payloadBytes.value / 4));

const groundingEntries = computed(() =>
  Object.entries(ai.grounding.value).map(([fieldKey, entry]) => ({
    fieldKey,
    ...entry,
  })),
);

const structuredFields = computed<Record<string, unknown> | null>(() => {
  const raw = ai.lastDone.value?.structured_data;
  if (raw === null || raw === undefined || Object.keys(raw).length === 0) {
    return null;
  }

  return raw;
});

const hasPartialDraft = computed<boolean>(
  () => !ai.isStreaming.value && ai.streamedText.value.length > 0,
);

const acceptedHunkCount = computed<number>(
  () => ai.diffHunks.value.filter((h) => h.status === 'accepted').length,
);

const tokenEstimateLabel = computed<string>(() =>
  formatTranslation(t.value.ai.token_estimate, { tokens: ai.tokenEstimate.value }),
);

const costEstimateLabel = computed<string | null>(() => {
  if (ai.estimatedCostUsd.value <= 0) {
    return null;
  }
  return formatTranslation(t.value.ai.cost_estimate, {
    cost: ai.estimatedCostUsd.value.toFixed(4),
  });
});

function onSavedPromptSelect(event: Event): void {
  const target = event.target;
  if (!(target instanceof HTMLSelectElement)) {
    return;
  }
  selectedSavedPromptId.value = target.value;
  const chosen = ai.savedPrompts.value.find((item) => item.id === target.value);
  if (chosen !== undefined) {
    promptInput.value = chosen.prompt;
    selectedScope.value = chosen.default_scope;
    ai.setScope(chosen.default_scope);
    streamStatusAnnouncement.value = `Loaded saved prompt "${chosen.label}".`;
  }
}

async function handleLoadSavedPrompts(): Promise<void> {
  await ai.loadSavedPrompts();
  streamStatusAnnouncement.value = `Loaded ${ai.savedPrompts.value.length} saved prompt${ai.savedPrompts.value.length === 1 ? '' : 's'}.`;
}

async function handleSavePrompt(): Promise<void> {
  const label = promptLabelInput.value.trim();
  const prompt = promptInput.value.trim();
  if (label.length === 0 || prompt.length === 0) {
    return;
  }
  const saved = await ai.savePrompt({
    label,
    prompt,
    default_scope: selectedScope.value,
  });
  if (saved !== null) {
    selectedSavedPromptId.value = saved.id;
    promptLabelInput.value = '';
    streamStatusAnnouncement.value = `Saved prompt "${saved.label}".`;
  }
}

async function handleDeleteSavedPrompt(): Promise<void> {
  const id = selectedSavedPromptId.value;
  if (!id) {
    return;
  }
  const deleted = await ai.deletePrompt(id);
  if (deleted) {
    selectedSavedPromptId.value = '';
    streamStatusAnnouncement.value = 'Deleted saved prompt.';
    await nextTick();
    savedPromptSelectRef.value?.focus();
  }
}

function handleAcceptHunk(id: string): void {
  ai.acceptHunk(id);
  streamStatusAnnouncement.value = 'Diff change accepted.';
}

function handleRejectHunk(id: string): void {
  ai.rejectHunk(id);
  streamStatusAnnouncement.value = 'Diff change rejected.';
}

function handleApplyAcceptedHunks(): void {
  emit('apply-text', ai.applyAcceptedHunks(ocrText));
  streamStatusAnnouncement.value = 'Applied accepted diff changes.';
}

function onScopeChange(event: Event): void {
  const target = event.target;
  if (!(target instanceof HTMLSelectElement)) {
    return;
  }

  const next = target.value as ContextScope;
  selectedScope.value = next;
  ai.setScope(next);
}

function onPseudonymizeChange(event: Event): void {
  const target = event.target;
  if (!(target instanceof HTMLInputElement)) {
    return;
  }

  pseudonymizeToggle.value = target.checked;
  ai.setPseudonymizePii(target.checked);
}

async function runAction(action: AiActionDescriptor): Promise<void> {
  if (isExcerptEmpty.value) {
    return;
  }

  const params: AiAssistParams = {
    action_key: action.key,
    prompt: null,
    scope: selectedScope.value,
    selected_text: selectedScope.value === 'selected_excerpt' ? selectedText : null,
    page_numbers: [activePage],
    target_key: targetKey,
    pseudonymize_pii: pseudonymizeToggle.value,
    stream: true,
    ocr_text: ocrText,
  };

  lastRequestParams.value = params;
  await ai.requestAssist(params);
}

async function runFreeformPrompt(): Promise<void> {
  const trimmed = promptInput.value.trim();
  if (trimmed.length === 0 || isExcerptEmpty.value) {
    return;
  }

  const params: AiAssistParams = {
    action_key: null,
    prompt: trimmed,
    scope: selectedScope.value,
    selected_text: selectedScope.value === 'selected_excerpt' ? selectedText : null,
    page_numbers: [activePage],
    target_key: targetKey,
    pseudonymize_pii: pseudonymizeToggle.value,
    stream: true,
    ocr_text: ocrText,
  };

  lastRequestParams.value = params;
  await ai.requestAssist(params);
}

async function handleConsentConfirm(payload: { pseudonymizePii: boolean }): Promise<void> {
  pseudonymizeToggle.value = payload.pseudonymizePii;
  const row = pendingCompareConsentRow.value;
  if (row !== null) {
    const policyHash = row.consent_policy_hash;
    pendingCompareConsentRow.value = null;
    if (!policyHash) {
      return;
    }
    const consent: AiConsentPayload = {
      ai_consent_confirmed: true,
      ai_consent_provider: row.provider,
      ai_consent_policy_hash: policyHash,
    };
    compareConsents.value = {
      ...compareConsents.value,
      [row.provider]: consent,
    };
    streamStatusAnnouncement.value = t.value.ai.comparing;
    const rows = await ai.compareProviders(
      [row.provider],
      {
        action_key:
          promptInput.value.trim().length > 0
            ? null
            : (selectedCompareActionKey.value || null),
        prompt: promptInput.value.trim().length > 0 ? promptInput.value.trim() : null,
        scope: selectedScope.value,
        selected_text: selectedScope.value === 'selected_excerpt' ? selectedText : null,
        page_numbers: [activePage],
        target_key: targetKey,
        pseudonymize_pii: payload.pseudonymizePii,
        ocr_text: ocrText,
      },
      { [row.provider]: consent },
      { merge: true },
    );
    announceCompareOutcome(rows);
    return;
  }
  await ai.confirmConsentAndRun(payload);
}

function handleConsentCancel(): void {
  if (pendingCompareConsentRow.value !== null) {
    pendingCompareConsentRow.value = null;
    return;
  }
  ai.cancelConsent();
}

function handleOpenRedaction(): void {
  pendingCompareConsentRow.value = null;
  ai.cancelConsent();
  emit('open-redaction');
}

async function handleRetry(): Promise<void> {
  if (lastRequestParams.value !== null) {
    await ai.requestAssist(lastRequestParams.value);
  }
}

function handleApplyText(): void {
  if (ai.streamedText.value.length > 0) {
    emit('apply-text', ai.streamedText.value);
  }
}

function handleApplyFields(): void {
  if (structuredFields.value !== null) {
    emit('apply-fields', structuredFields.value);
  }
}

function handleDiscardDraft(): void {
  ai.resetStream();
  streamStatusAnnouncement.value = 'AI draft discarded.';
}

function announceCompareOutcome(rows: readonly AiCompareResultRow[]): void {
  if (rows.length === 0) {
    streamStatusAnnouncement.value = t.value.ai.compare_no_results;
    return;
  }
  const template =
    rows.length === 1
      ? t.value.ai.compare_completed_one
      : t.value.ai.compare_completed_many;
  streamStatusAnnouncement.value = formatTranslation(template, { count: rows.length });
}

function openCompareConsentModal(row: PendingCompareConsentRow): void {
  if (!row.consent_policy_hash) {
    return;
  }
  pendingCompareConsentRow.value = row;
}

function onCompareActionChange(event: Event): void {
  const target = event.target;
  if (target instanceof HTMLSelectElement) {
    selectedCompareActionKey.value = target.value;
    compareActionInitialized = true;
  }
}

function toggleCompareDrawer(): void {
  if (showCompareDrawer.value) {
    void closeCompareDrawer();
    return;
  }
  compareDrawerOpen.value = true;
  if (selectedCompareProviders.value.length === 0) {
    selectedCompareProviders.value = configuredProviders.value.slice(0, MAX_COMPARE_PROVIDERS);
  }
}

async function closeCompareDrawer(): Promise<void> {
  compareDrawerOpen.value = false;
  pendingCompareConsentRow.value = null;
  ai.clearComparison();
  streamStatusAnnouncement.value = t.value.ai.compare_closed;
  await nextTick();
  compareTriggerRef.value?.focus();
}

function isProviderSelectedForCompare(providerKey: string): boolean {
  return selectedCompareProviders.value.includes(providerKey);
}

function onCompareProviderToggle(providerKey: string, event: Event): void {
  const target = event.target;
  if (!(target instanceof HTMLInputElement)) {
    return;
  }

  if (target.checked) {
    if (
      !selectedCompareProviders.value.includes(providerKey) &&
      selectedCompareProviders.value.length < MAX_COMPARE_PROVIDERS
    ) {
      selectedCompareProviders.value = [...selectedCompareProviders.value, providerKey];
    }
  } else {
    selectedCompareProviders.value = selectedCompareProviders.value.filter(
      (entry) => entry !== providerKey,
    );
  }
}

async function handleRunCompare(): Promise<void> {
  if (!canRunCompare.value) {
    return;
  }

  compareDrawerOpen.value = true;
  streamStatusAnnouncement.value = t.value.ai.comparing;
  const rows = await ai.compareProviders(
    selectedCompareProviders.value.slice(0, MAX_COMPARE_PROVIDERS),
    {
      action_key:
        promptInput.value.trim().length > 0
          ? null
          : (selectedCompareActionKey.value || null),
      prompt: promptInput.value.trim().length > 0 ? promptInput.value.trim() : null,
      scope: selectedScope.value,
      selected_text: selectedScope.value === 'selected_excerpt' ? selectedText : null,
      page_numbers: [activePage],
      target_key: targetKey,
      pseudonymize_pii: pseudonymizeToggle.value,
      ocr_text: ocrText,
    },
    compareConsents.value,
  );
  announceCompareOutcome(rows);
}

function compareErrorClass(row: Pick<AiCompareResultRow, 'status'>): string {
  return row.status === 'consent_required' || row.status === 'client_only'
    ? 'ocr-severity-warning'
    : 'ocr-severity-error';
}

function compareStatusLabel(row: Pick<AiCompareResultRow, 'status'>): string {
  switch (row.status) {
    case 'completed':
      return t.value.ai.compare_completed;
    case 'consent_required':
      return t.value.ai.compare_consent_required;
    case 'client_only':
      return t.value.ai.compare_client_only;
    case 'forbidden':
      return t.value.ai.compare_forbidden;
    case 'unavailable':
      return t.value.ai.compare_unavailable;
    case 'error':
    default:
      return t.value.ai.compare_error;
  }
}

function compareStatusClass(row: Pick<AiCompareResultRow, 'status'>): string {
  switch (row.status) {
    case 'completed':
      return 'ocr-confidence-high';
    case 'consent_required':
    case 'client_only':
      return 'ocr-severity-warning';
    case 'forbidden':
    case 'unavailable':
    case 'error':
    default:
      return 'ocr-severity-error';
  }
}

function formatCompareLatency(latencyMs: number): string {
  return formatTranslation(t.value.ai.compare_latency, {
    ms: Number.isFinite(latencyMs) ? Math.round(latencyMs) : 0,
  });
}

function formatCompareTokens(
  row: Pick<AiCompareResultRow, 'input_tokens' | 'output_tokens'>,
): string | null {
  if (row.input_tokens === null && row.output_tokens === null) {
    return null;
  }
  return formatTranslation(t.value.ai.compare_tokens, {
    in: row.input_tokens ?? 0,
    out: row.output_tokens ?? 0,
  });
}

function formatStrippedFields(fields: readonly string[]): string {
  return formatTranslation(t.value.ai.compare_stripped, {
    fields: fields.join(', '),
  });
}

function handleApplyCompareContent(content: string | null): void {
  if (content !== null && content.length > 0) {
    emit('apply-text', content);
    streamStatusAnnouncement.value = t.value.ai.compare_applied;
  }
}
</script>

<template>
  <section
    v-if="ai.isAvailable.value"
    class="ocr-root ocr-panel ocr-ai-panel"
    aria-label="AI assistance panel"
  >
    <header class="ocr-ai-header">
      <div class="ocr-ai-heading-group">
        <h3 class="ocr-ai-title">AI Assist</h3>
        <span
          v-if="ai.privacyProfile.value?.provider_name"
          class="ocr-ai-provider ocr-muted"
        >
          {{ ai.privacyProfile.value.provider_name }}
        </span>
      </div>

      <div class="ocr-ai-header-badges">
        <span
          v-if="ai.browserAiAvailable.value"
          class="ocr-pill ocr-locality-browser"
        >
          {{ t.ai.compare_browser_ready }}
        </span>

        <button
          v-if="showCompareTrigger"
          ref="compareTriggerEl"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :class="{ 'ocr-btn-active': showCompareDrawer }"
          :aria-expanded="showCompareDrawer"
          :aria-controls="showCompareDrawer ? compareDrawerId : undefined"
          @click="toggleCompareDrawer"
        >
          {{ t.ai.compare_button }}
        </button>

        <OcrPrivacyBadge
          :privacy-profile="ai.privacyProfile.value"
          :translations="translations"
        />
      </div>
    </header>

    <!-- PII summary bar -->
    <div
      v-if="ai.piiFindings.value.length > 0"
      class="ocr-banner ocr-severity-warning ocr-ai-pii-bar"
    >
      <span class="ocr-tabular">
        {{ ai.piiFindings.value.length }} potential personal data item{{ ai.piiFindings.value.length === 1 ? '' : 's' }} detected.
      </span>
      <button
        type="button"
        class="ocr-btn ocr-btn-sm ocr-focus-ring"
        @click="emit('open-redaction')"
      >
        {{ t.consent.open_redaction }}
      </button>
    </div>

    <!-- Context scope & pseudonymization controls -->
    <div class="ocr-ai-controls">
      <div class="ocr-ai-scope-field">
        <label :for="scopeId" class="ocr-label ocr-ai-inline-label">Context scope</label>
        <select
          :id="scopeId"
          class="ocr-select ocr-ai-select ocr-focus-ring"
          :value="selectedScope"
          :disabled="ai.isStreaming.value"
          @change="onScopeChange"
        >
          <option value="text_only">Text only</option>
          <option value="selected_excerpt">Selected excerpt</option>
          <option value="image_and_text" :disabled="!allowImageContext">
            Image and text{{ allowImageContext ? '' : ' (Disabled by policy)' }}
          </option>
        </select>
      </div>

      <label :for="pseudoId" class="ocr-ai-toggle-label">
        <input
          :id="pseudoId"
          type="checkbox"
          class="ocr-ai-checkbox ocr-focus-ring"
          :checked="pseudonymizeToggle"
          :disabled="ai.isStreaming.value"
          @change="onPseudonymizeChange"
        />
        <span>Pseudonymize PII</span>
      </label>
    </div>

    <p v-if="isExcerptEmpty" class="ocr-banner ocr-banner-info ocr-ai-empty-excerpt">
      Select an excerpt in the document before running AI Assist with "Selected excerpt" scope.
    </p>

    <!-- Registered action chips -->
    <div v-if="registeredActions.length > 0" class="ocr-ai-chips" role="group" aria-label="AI actions">
      <button
        v-for="action in registeredActions"
        :key="action.key"
        type="button"
        class="ocr-btn ocr-btn-sm ocr-focus-ring"
        :title="action.description"
        :disabled="ai.isStreaming.value || !scanId || isExcerptEmpty"
        @click="runAction(action)"
      >
        {{ action.label }}
      </button>
    </div>

    <!-- Freeform prompt input -->
    <form
      v-if="allowFreeform"
      class="ocr-ai-prompt-form"
      @submit.prevent="runFreeformPrompt"
    >
      <!-- Saved prompts bar -->
      <div class="ocr-ai-saved-bar">
        <div class="ocr-ai-saved-select-wrap">
          <label :for="savedPromptSelectId" class="ocr-sr-only">{{ t.ai.saved_prompts }}</label>
          <select
            :id="savedPromptSelectId"
            ref="savedPromptSelectEl"
            class="ocr-select ocr-ai-select ocr-focus-ring"
            :value="selectedSavedPromptId"
            :disabled="ai.isLoadingPrompts.value"
            @change="onSavedPromptSelect"
          >
            <option value="">{{ t.ai.saved_prompts }} ({{ ai.savedPrompts.value.length }})</option>
            <option
              v-for="item in ai.savedPrompts.value"
              :key="item.id"
              :value="item.id"
            >
              {{ item.label }}
            </option>
          </select>
        </div>

        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :disabled="ai.isLoadingPrompts.value"
          @click="handleLoadSavedPrompts"
        >
          {{ t.ai.load_saved_prompts }}
        </button>

        <button
          v-if="selectedSavedPromptId"
          type="button"
          class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
          :disabled="ai.isLoadingPrompts.value"
          @click="handleDeleteSavedPrompt"
        >
          {{ t.ai.delete_prompt }}
        </button>
      </div>

      <label :for="promptId" class="ocr-label">Prompt</label>
      <textarea
        :id="promptId"
        v-model="promptInput"
        rows="2"
        class="ocr-textarea ocr-focus-ring"
        placeholder="Ask to clean OCR errors, summarize, or extract structured notes…"
        :disabled="ai.isStreaming.value"
      />
      <div class="ocr-ai-prompt-actions">
        <button
          type="submit"
          class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
          :disabled="ai.isStreaming.value || promptInput.trim().length === 0 || !scanId || isExcerptEmpty"
        >
          Run prompt
        </button>
        <button
          v-if="ai.isStreaming.value"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          @click="ai.cancelStream()"
        >
          {{ t.actions.cancel }}
        </button>

        <div class="ocr-ai-save-prompt-group">
          <label :for="promptLabelId" class="ocr-sr-only">{{ t.ai.prompt_label_placeholder }}</label>
          <input
            :id="promptLabelId"
            v-model="promptLabelInput"
            type="text"
            class="ocr-input ocr-ai-label-input ocr-focus-ring"
            :placeholder="t.ai.prompt_label_placeholder"
          />
          <button
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            :disabled="ai.isLoadingPrompts.value || promptLabelInput.trim().length === 0 || promptInput.trim().length === 0"
            @click="handleSavePrompt"
          >
            {{ t.ai.save_prompt }}
          </button>
        </div>

        <span v-if="ai.tokenEstimate.value > 0" class="ocr-pill ocr-surface-subtle ocr-tabular">
          {{ tokenEstimateLabel }}
        </span>
        <span v-if="costEstimateLabel" class="ocr-pill ocr-surface-subtle ocr-tabular">
          {{ costEstimateLabel }}
        </span>
      </div>
    </form>

    <!-- Error alert -->
    <div v-if="ai.error.value" class="ocr-banner ocr-severity-error ocr-ai-error" role="alert">
      <span>{{ ai.error.value }}</span>
      <button
        v-if="lastRequestParams !== null"
        type="button"
        class="ocr-btn ocr-btn-sm ocr-focus-ring"
        @click="handleRetry"
      >
        {{ t.actions.retry }}
      </button>
    </div>

    <!-- Transition-only status announcements for screen readers -->
    <p class="ocr-sr-only" aria-live="polite">
      {{ streamStatusAnnouncement }}
    </p>

    <!-- SSE streaming output viewer -->
    <div
      v-if="ai.isStreaming.value || ai.streamedText.value.length > 0"
      class="ocr-panel-muted ocr-ai-output"
    >
      <div class="ocr-ai-output-header">
        <span class="ocr-ai-status">
          <span
            v-if="ai.isStreaming.value"
            class="ocr-ai-stream-dot"
            aria-hidden="true"
          />
          {{ ai.isStreaming.value ? 'Streaming response…' : 'Draft ready' }}
        </span>

        <div class="ocr-ai-output-meta ocr-tabular ocr-subtle">
          <span v-if="ai.lastMeta.value?.pseudonymized_count">
            {{ ai.lastMeta.value.pseudonymized_count }} pseudonymized
          </span>
          <span v-if="ai.lastMeta.value?.estimated_input_tokens">
            ~{{ ai.lastMeta.value.estimated_input_tokens }} tokens
          </span>
        </div>
      </div>

      <pre class="ocr-ai-stream-pre">{{ ai.streamedText.value }}</pre>

      <!-- Grounding badges -->
      <div v-if="groundingEntries.length > 0" class="ocr-ai-grounding">
        <span class="ocr-subtle ocr-ai-grounding-label">Grounding:</span>
        <span
          v-for="entry in groundingEntries"
          :key="entry.fieldKey"
          class="ocr-pill ocr-tabular"
          :class="entry.grounded ? 'ocr-confidence-high' : 'ocr-confidence-medium'"
          :title="entry.grounded ? 'Verified against OCR page words' : t.ai.unverified_badge"
        >
          {{ entry.fieldKey }}:
          {{
            entry.grounded
              ? entry.matched_word_confidence !== null && entry.matched_word_confidence !== undefined
                ? `verified ${Math.round(entry.matched_word_confidence * 100)}%`
                : 'verified'
              : entry.badge ?? 'unverified'
          }}
        </span>
      </div>

      <!-- Apply / Retry / Discard actions -->
      <div class="ocr-ai-output-actions">
        <button
          v-if="ai.isStreaming.value"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          @click="ai.cancelStream()"
        >
          {{ t.actions.cancel }}
        </button>

        <template v-else-if="hasPartialDraft">
          <button
            type="button"
            class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
            @click="handleApplyText"
          >
            Apply Text
          </button>

          <button
            v-if="structuredFields !== null"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            @click="handleApplyFields"
          >
            Apply Fields
          </button>

          <button
            v-if="lastRequestParams !== null"
            type="button"
            class="ocr-btn ocr-btn-sm ocr-focus-ring"
            @click="handleRetry"
          >
            {{ t.actions.retry }}
          </button>

          <button
            type="button"
            class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
            @click="handleDiscardDraft"
          >
            {{ t.actions.discard }}
          </button>
        </template>
      </div>
    </div>

    <!-- Selective diff-hunks accept/reject UI -->
    <div v-if="ai.diffHunks.value.length > 0" class="ocr-panel-muted ocr-ai-diffs" role="region" :aria-label="t.ai.diff_title">
      <div class="ocr-ai-diffs-header">
        <h4 class="ocr-ai-diffs-title">
          {{ t.ai.diff_title }} ({{ ai.diffHunks.value.length }})
        </h4>
        <button
          type="button"
          class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
          :disabled="acceptedHunkCount === 0"
          @click="handleApplyAcceptedHunks"
        >
          {{ t.ai.apply_accepted }} ({{ acceptedHunkCount }})
        </button>
      </div>

      <ul class="ocr-ai-hunk-list">
        <li
          v-for="hunk in ai.diffHunks.value"
          :key="hunk.id"
          class="ocr-ai-hunk"
        >
          <div class="ocr-ai-hunk-meta">
            <span class="ocr-pill ocr-surface-subtle ocr-tabular">
              Lines {{ hunk.start_line }}–{{ hunk.end_line }}
            </span>
            <span v-if="hunk.label" class="ocr-pill ocr-surface-subtle">{{ hunk.label }}</span>
            <span
              class="ocr-pill"
              :class="
                hunk.status === 'accepted'
                  ? 'ocr-confidence-high'
                  : hunk.status === 'rejected'
                    ? 'ocr-severity-error'
                    : 'ocr-confidence-medium'
              "
            >
              {{ hunk.status }}
            </span>
            <div class="ocr-ai-hunk-btns">
              <button
                type="button"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                :class="{ 'ocr-btn-active': hunk.status === 'accepted' }"
                :aria-pressed="hunk.status === 'accepted'"
                :aria-label="`${t.ai.accept_hunk} hunk ${hunk.id}`"
                @click="handleAcceptHunk(hunk.id)"
              >
                {{ t.ai.accept_hunk }}
              </button>
              <button
                type="button"
                class="ocr-btn ocr-btn-sm ocr-focus-ring"
                :class="{ 'ocr-btn-active': hunk.status === 'rejected' }"
                :aria-pressed="hunk.status === 'rejected'"
                :aria-label="`${t.ai.reject_hunk} hunk ${hunk.id}`"
                @click="handleRejectHunk(hunk.id)"
              >
                {{ t.ai.reject_hunk }}
              </button>
            </div>
          </div>

          <pre v-if="hunk.original" class="ocr-ai-hunk-pre ocr-diff-removed">- {{ hunk.original }}</pre>
          <pre v-if="hunk.proposed" class="ocr-ai-hunk-pre ocr-diff-added">+ {{ hunk.proposed }}</pre>
        </li>
      </ul>
    </div>

    <!-- Side-by-side multi-provider comparison drawer -->
    <section
      v-if="showCompareDrawer"
      :id="compareDrawerId"
      class="ocr-panel-muted ocr-ai-compare-drawer"
      :aria-labelledby="compareTitleId"
      @keydown.escape.stop="closeCompareDrawer"
    >
      <div class="ocr-ai-compare-header">
        <h4 :id="compareTitleId" class="ocr-ai-compare-title">
          {{ t.ai.compare_title }}
        </h4>

        <div class="ocr-ai-compare-header-actions">
          <div v-if="registeredActions.length > 0" class="ocr-ai-scope-field">
            <label :for="compareActionSelectId" class="ocr-sr-only">
              {{ t.ai.compare_action_label }}
            </label>
            <select
              :id="compareActionSelectId"
              class="ocr-select ocr-ai-select ocr-focus-ring"
              :value="selectedCompareActionKey"
              :disabled="ai.isComparing.value"
              @change="onCompareActionChange"
            >
              <option value="">{{ t.ai.compare_action_none }}</option>
              <option
                v-for="action in registeredActions"
                :key="`cmp-${action.key}`"
                :value="action.key"
              >
                {{ action.label }}
              </option>
            </select>
          </div>

          <button
            type="button"
            class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
            :disabled="!canRunCompare"
            @click="handleRunCompare"
          >
            {{ ai.isComparing.value ? t.ai.comparing : t.ai.compare_run }}
          </button>

          <button
            type="button"
            class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
            @click="closeCompareDrawer"
          >
            {{ t.ai.compare_close }}
          </button>
        </div>
      </div>

      <fieldset v-if="configuredProviders.length > 0" class="ocr-ai-compare-fieldset">
        <legend class="ocr-sr-only">{{ t.ai.compare_select_providers }}</legend>
        <label
          v-for="providerKey in configuredProviders"
          :key="providerKey"
          class="ocr-ai-compare-option"
        >
          <input
            type="checkbox"
            class="ocr-ai-checkbox ocr-focus-ring"
            :checked="isProviderSelectedForCompare(providerKey)"
            :disabled="
              ai.isComparing.value ||
              (!isProviderSelectedForCompare(providerKey) &&
                selectedCompareProviders.length >= MAX_COMPARE_PROVIDERS)
            "
            @change="onCompareProviderToggle(providerKey, $event)"
          />
          <span class="ocr-mono">{{ providerKey }}</span>
        </label>
      </fieldset>

      <p
        v-if="selectedCompareProviders.length > MAX_COMPARE_PROVIDERS"
        class="ocr-subtle ocr-ai-compare-empty"
      >
        {{ formatTranslation(t.ai.compare_max_providers, { max: MAX_COMPARE_PROVIDERS }) }}
      </p>

      <p
        v-if="!ai.isComparing.value && ai.comparisonResults.value.length === 0"
        class="ocr-muted ocr-ai-compare-empty"
      >
        {{ t.ai.compare_empty }}
      </p>

      <div v-else-if="ai.comparisonResults.value.length > 0" class="ocr-compare-grid">
        <article
          v-for="row in ai.comparisonResults.value"
          :key="row.provider"
          class="ocr-compare-card ocr-ai-compare-card"
        >
          <header class="ocr-ai-compare-card-header">
            <strong class="ocr-mono ocr-ai-compare-provider">{{ row.provider }}</strong>
            <OcrPrivacyBadge
              v-if="row.locality"
              :driver-locality="row.locality"
              :compact="true"
              :translations="translations"
            />
          </header>

          <div class="ocr-ai-compare-meta ocr-tabular">
            <span class="ocr-pill" :class="compareStatusClass(row)">
              {{ compareStatusLabel(row) }}
            </span>
            <span class="ocr-subtle">{{ formatCompareLatency(row.latency_ms) }}</span>
            <span v-if="formatCompareTokens(row)" class="ocr-subtle">
              {{ formatCompareTokens(row) }}
            </span>
          </div>

          <p
            v-if="row.stripped_sensitive_fields.length > 0"
            class="ocr-subtle ocr-ai-compare-stripped"
          >
            {{ formatStrippedFields(row.stripped_sensitive_fields) }}
          </p>

          <pre v-if="row.content !== null" class="ocr-ai-stream-pre">{{ row.content }}</pre>
          <p
            v-else-if="row.error"
            class="ocr-banner ocr-ai-compare-error"
            :class="compareErrorClass(row)"
          >
            {{ row.error }}
          </p>

          <div
            v-if="row.status === 'consent_required' || (row.status === 'completed' && row.content)"
            class="ocr-ai-compare-card-actions"
          >
            <button
              v-if="row.status === 'consent_required'"
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              :disabled="ai.isComparing.value || !row.consent_policy_hash"
              :aria-label="`${t.ai.compare_review_consent_retry} — ${row.provider}`"
              @click="openCompareConsentModal(row)"
            >
              {{ t.ai.compare_review_consent_retry }}
            </button>
            <button
              v-else-if="row.status === 'completed' && row.content"
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              :aria-label="`${t.ai.compare_apply} ${row.provider}`"
              @click="handleApplyCompareContent(row.content)"
            >
              {{ t.ai.compare_apply }}
            </button>
          </div>
        </article>
      </div>
    </section>

    <!-- Mandatory Consent Modal -->
    <OcrAiConsentModal
      :open="consentModalOpen"
      :privacy-profile="consentModalProfile"
      :consent-policy-hash="consentModalPolicyHash"
      :pii-findings="ai.piiFindings.value"
      :payload-preview="activePayloadPreview"
      :payload-bytes="payloadBytes"
      :estimated-tokens="estimatedTokens"
      :estimated-cost="consentModalProfile?.pricing_hint ?? null"
      :stripped-sensitive-fields="ai.lastMeta.value?.stripped_sensitive_fields ?? []"
      :pseudonymize-pii="pseudonymizeToggle"
      :allow-image-scope="allowImageContext"
      :scope="selectedScope"
      :translations="translations"
      @confirm="handleConsentConfirm"
      @cancel="handleConsentCancel"
      @open-redaction="handleOpenRedaction"
    />
  </section>
</template>

<style scoped>
.ocr-ai-panel {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 1rem;
}

.ocr-ai-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-ai-heading-group {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.5rem;
}

.ocr-ai-title {
  margin: 0;
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-ai-provider {
  font-size: 0.75rem;
}

.ocr-ai-pii-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  font-size: 0.8125rem;
}

.ocr-ai-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
}

.ocr-ai-scope-field {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.ocr-ai-inline-label {
  margin: 0;
  white-space: nowrap;
}

.ocr-ai-select {
  width: auto;
  min-height: 1.875rem;
  padding: 0.25rem 0.5rem;
  font-size: 0.8125rem;
}

.ocr-ai-toggle-label {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  font-size: 0.8125rem;
  cursor: pointer;
}

.ocr-ai-checkbox {
  width: 1rem;
  height: 1rem;
  accent-color: var(--ocr-accent);
}

.ocr-ai-empty-excerpt {
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-ai-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
}

.ocr-ai-prompt-form {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.ocr-ai-prompt-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.ocr-ai-error {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  font-size: 0.8125rem;
}

.ocr-ai-output {
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
  padding: 0.75rem;
}

.ocr-ai-output-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  font-size: 0.75rem;
  font-weight: 600;
}

.ocr-ai-status {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
}

.ocr-ai-stream-dot {
  width: 0.5rem;
  height: 0.5rem;
  border-radius: 9999px;
  background-color: var(--ocr-accent);
  animation: ocr-pulse-dot 1s ease-in-out infinite;
}

@keyframes ocr-pulse-dot {
  0%, 100% {
    opacity: 1;
  }
  50% {
    opacity: 0.3;
  }
}

.ocr-ai-output-meta {
  display: flex;
  gap: 0.625rem;
  font-weight: 400;
}

.ocr-ai-stream-pre {
  margin: 0;
  padding: 0.625rem;
  max-height: 14rem;
  overflow: auto;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface);
  font-family: inherit;
  font-size: 0.8125rem;
  line-height: 1.35rem;
  white-space: pre-wrap;
  word-break: break-word;
  color: var(--ocr-text);
}

.ocr-ai-grounding {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
  font-size: 0.75rem;
}

.ocr-ai-grounding-label {
  font-weight: 500;
}

.ocr-ai-output-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-ai-saved-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-ai-saved-select-wrap {
  min-width: 10rem;
}

.ocr-ai-save-prompt-group {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-ai-label-input {
  width: 10rem;
  min-height: 1.75rem;
  padding: 0.1875rem 0.5rem;
  font-size: 0.75rem;
}

.ocr-ai-diffs {
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
  padding: 0.75rem;
}

.ocr-ai-diffs-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-ai-diffs-title {
  margin: 0;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-ai-hunk-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-ai-hunk {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
  padding: 0.5rem;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid var(--ocr-control-border);
  background-color: var(--ocr-surface);
}

.ocr-ai-hunk-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-ai-hunk-btns {
  display: inline-flex;
  gap: 0.25rem;
  margin-left: auto;
}

.ocr-ai-hunk-pre {
  margin: 0;
  padding: 0.375rem 0.5rem;
  border-radius: var(--ocr-radius-sm);
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-size: 0.75rem;
  white-space: pre-wrap;
  word-break: break-word;
}

.ocr-ai-header-badges {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-ai-compare-drawer {
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
  padding: 0.75rem;
}

.ocr-ai-compare-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-ai-compare-title {
  margin: 0;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-ai-compare-header-actions {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-ai-compare-fieldset {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  margin: 0;
  padding: 0;
  border: 0;
}

.ocr-ai-compare-option {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  min-height: 1.75rem;
  padding: 0.1875rem 0.5rem;
  border: 1px solid var(--ocr-control-border);
  border-radius: var(--ocr-radius-sm);
  background-color: var(--ocr-surface);
  font-size: 0.75rem;
  cursor: pointer;
}

.ocr-ai-compare-empty {
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-ai-compare-card {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.625rem;
}

.ocr-ai-compare-card-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.375rem;
}

.ocr-ai-compare-provider {
  font-size: 0.8125rem;
  color: var(--ocr-text);
}

.ocr-ai-compare-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
  font-size: 0.75rem;
}

.ocr-ai-compare-stripped {
  margin: 0;
  font-size: 0.75rem;
}

.ocr-ai-compare-error {
  margin: 0;
  padding: 0.375rem 0.5rem;
  font-size: 0.75rem;
}

.ocr-ai-compare-card-actions {
  display: flex;
  justify-content: flex-end;
}
</style>
