<script setup lang="ts">
import { computed, onMounted, shallowRef, useId, watch } from 'vue';
import { useOcrAi } from '../composables/useOcrAi';
import type { AiAssistParams } from '../composables/useOcrAi';
import type {
  AiActionDescriptor,
  AiCapabilities,
  ContextScope,
  PiiFinding,
} from '../types';
import { DEFAULT_OCR_PREFIX } from '../utils/http';
import { resolveTranslations } from '../utils/i18n';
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

const t = computed(() => resolveTranslations(translations));

const ai = useOcrAi(computed(() => scanId), {
  prefix,
  capabilities: capabilities !== undefined ? computed(() => capabilities ?? null) : undefined,
  ocrText: computed(() => ocrText),
  initialPiiFindings: computed(() => piiFindings),
});

const localCapabilities = shallowRef<AiCapabilities | null>(capabilities ?? null);
const promptInput = shallowRef<string>('');
const selectedScope = shallowRef<ContextScope>('text_only');
const pseudonymizeToggle = shallowRef<boolean>(false);
const lastRequestParams = shallowRef<AiAssistParams | null>(null);
const streamStatusAnnouncement = shallowRef<string>('');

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

const registeredActions = computed<AiActionDescriptor[]>(
  () => localCapabilities.value?.actions ?? [],
);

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
  await ai.confirmConsentAndRun(payload);
}

function handleConsentCancel(): void {
  ai.cancelConsent();
}

function handleOpenRedaction(): void {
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

      <OcrPrivacyBadge
        :privacy-profile="ai.privacyProfile.value"
        :translations="translations"
      />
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

    <!-- Mandatory Consent Modal -->
    <OcrAiConsentModal
      :open="ai.consentModalOpen.value"
      :privacy-profile="ai.privacyProfile.value"
      :consent-policy-hash="ai.consentPolicyHash.value"
      :pii-findings="ai.piiFindings.value"
      :payload-preview="activePayloadPreview"
      :payload-bytes="payloadBytes"
      :estimated-tokens="estimatedTokens"
      :estimated-cost="ai.privacyProfile.value?.pricing_hint ?? null"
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
</style>
