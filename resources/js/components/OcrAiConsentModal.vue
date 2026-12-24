<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, shallowRef, useId, useTemplateRef, watch } from 'vue';
import type { ContextScope, PiiFinding, PrivacyProfile } from '../types';
import { formatTranslation, resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';
import OcrPrivacyBadge from './OcrPrivacyBadge.vue';

const {
  open,
  privacyProfile,
  consentPolicyHash = null,
  piiFindings = [],
  payloadPreview = '',
  payloadBytes = 0,
  estimatedTokens = null,
  estimatedCost = null,
  strippedSensitiveFields = [],
  pseudonymizePii = false,
  allowImageScope = false,
  scope = 'text_only',
  translations = null,
} = defineProps<{
  open: boolean;
  privacyProfile: PrivacyProfile | null;
  consentPolicyHash?: string | null;
  piiFindings?: readonly PiiFinding[];
  payloadPreview?: string;
  payloadBytes?: number;
  estimatedTokens?: number | null;
  estimatedCost?: string | null;
  strippedSensitiveFields?: readonly string[];
  pseudonymizePii?: boolean;
  allowImageScope?: boolean;
  scope?: ContextScope;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  confirm: [payload: { pseudonymizePii: boolean }];
  cancel: [];
  'open-redaction': [];
}>();

const dialogRef = useTemplateRef<HTMLElement>('dialogEl');
const confirmCheckboxRef = useTemplateRef<HTMLInputElement>('confirmCheckboxEl');

const titleId = useId();
const descId = useId();
const inspectorId = useId();
const confirmCheckboxId = useId();
const pseudonymizeId = useId();

const t = computed(() => resolveTranslations(translations));

const confirmed = shallowRef<boolean>(false);
const localPseudonymize = shallowRef<boolean>(pseudonymizePii);
const inspectorExpanded = shallowRef<boolean>(false);

let previouslyFocused: HTMLElement | null = null;
let previousBodyOverflow: string | null = null;
let listenersAttached = false;

const providerDisplayName = computed<string>(
  () => privacyProfile?.provider_name ?? t.value.privacy.external,
);

const descriptionText = computed<string>(() =>
  formatTranslation(t.value.consent.description, { provider: providerDisplayName.value }),
);

const confirmLabelText = computed<string>(() =>
  formatTranslation(t.value.consent.confirm_checkbox, { provider: providerDisplayName.value }),
);

const computedPayloadBytes = computed<number>(() => {
  if (payloadBytes > 0) {
    return payloadBytes;
  }

  if (payloadPreview.length === 0) {
    return 0;
  }

  return new TextEncoder().encode(payloadPreview).length;
});

const payloadSizeText = computed<string>(() =>
  formatTranslation(t.value.consent.payload_size, {
    bytes: computedPayloadBytes.value.toLocaleString(),
  }),
);

const estimatedTokensText = computed<string | null>(() => {
  if (estimatedTokens === null || !Number.isFinite(estimatedTokens)) {
    return null;
  }

  return formatTranslation(t.value.consent.estimated_tokens, {
    tokens: Math.max(0, Math.round(estimatedTokens)).toLocaleString(),
  });
});

const estimatedCostText = computed<string | null>(() => {
  if (estimatedCost === null || estimatedCost === '') {
    return null;
  }

  return formatTranslation(t.value.consent.estimated_cost, {
    cost: estimatedCost,
  });
});

const piiWarningText = computed<string>(() =>
  formatTranslation(t.value.consent.pii_warning, {
    count: piiFindings.length,
  }),
);

const safePrivacyPolicyUrl = computed<string | null>(() => {
  const raw = privacyProfile?.privacy_policy_url;
  if (!raw) {
    return null;
  }

  const trimmed = raw.trim();
  if (
    trimmed.startsWith('https://') ||
    trimmed.startsWith('http://') ||
    (trimmed.startsWith('/') && !trimmed.startsWith('//'))
  ) {
    return trimmed;
  }

  return null;
});

const shortPolicyHash = computed<string | null>(() => {
  if (!consentPolicyHash) {
    return null;
  }

  return consentPolicyHash.length > 16
    ? `${consentPolicyHash.slice(0, 12)}…${consentPolicyHash.slice(-6)}`
    : consentPolicyHash;
});

function getFocusableElements(): HTMLElement[] {
  const container = dialogRef.value;
  if (container === null) {
    return [];
  }

  const selector = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
  ].join(', ');

  return Array.from(container.querySelectorAll<HTMLElement>(selector)).filter(
    (el) => !el.hasAttribute('hidden') && el.getAttribute('aria-hidden') !== 'true',
  );
}

function onKeydown(event: KeyboardEvent): void {
  if (!open) {
    return;
  }

  if (event.key === 'Escape') {
    event.preventDefault();
    event.stopPropagation();
    emit('cancel');
    return;
  }

  if (event.key === 'Tab') {
    const focusables = getFocusableElements();
    if (focusables.length === 0) {
      event.preventDefault();
      dialogRef.value?.focus();
      return;
    }

    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    const active = document.activeElement as HTMLElement | null;

    if (event.shiftKey) {
      if (active === first || active === dialogRef.value || active === null || !dialogRef.value?.contains(active)) {
        event.preventDefault();
        last?.focus();
      }
      return;
    }

    if (active === last || active === null || !dialogRef.value?.contains(active)) {
      event.preventDefault();
      first?.focus();
    }
  }
}

function attachModalEffects(): void {
  if (typeof document === 'undefined') {
    return;
  }

  if (!listenersAttached) {
    document.addEventListener('keydown', onKeydown, true);
    listenersAttached = true;
  }

  if (previousBodyOverflow === null) {
    previousBodyOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
  }
}

function detachModalEffects(restoreFocus: boolean): void {
  if (typeof document === 'undefined') {
    return;
  }

  if (listenersAttached) {
    document.removeEventListener('keydown', onKeydown, true);
    listenersAttached = false;
  }

  if (previousBodyOverflow !== null) {
    document.body.style.overflow = previousBodyOverflow;
    previousBodyOverflow = null;
  }

  if (restoreFocus && previouslyFocused !== null) {
    const target = previouslyFocused;
    previouslyFocused = null;
    if (target.isConnected) {
      target.focus();
    }
  }
}

watch(
  () => pseudonymizePii,
  (next) => {
    localPseudonymize.value = next;
  },
);

watch(
  () => open,
  async (isOpen) => {
    if (isOpen) {
      previouslyFocused =
        typeof document !== 'undefined' && document.activeElement instanceof HTMLElement
          ? document.activeElement
          : null;
      // Consent checkbox must always start unchecked every time the modal opens.
      confirmed.value = false;
      localPseudonymize.value = pseudonymizePii;
      inspectorExpanded.value = false;
      attachModalEffects();
      await nextTick();
      dialogRef.value?.focus();
      return;
    }

    detachModalEffects(true);
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  detachModalEffects(true);
});

function handleConfirm(): void {
  if (!confirmed.value) {
    confirmCheckboxRef.value?.focus();
    return;
  }

  emit('confirm', { pseudonymizePii: localPseudonymize.value });
}

function handleCancel(): void {
  emit('cancel');
}

function handleOpenRedaction(): void {
  emit('open-redaction');
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="open"
      class="ocr-root ocr-modal-backdrop"
      @click.self="handleCancel"
    >
      <div
        ref="dialogEl"
        class="ocr-modal-panel"
        role="dialog"
        aria-modal="true"
        :aria-labelledby="titleId"
        :aria-describedby="descId"
        tabindex="-1"
      >
        <header class="ocr-consent-header">
          <div class="ocr-consent-title-group">
            <h2 :id="titleId" class="ocr-consent-title">
              {{ t.consent.title }}
            </h2>
            <p :id="descId" class="ocr-consent-description">
              {{ descriptionText }}
            </p>
          </div>
          <OcrPrivacyBadge
            :privacy-profile="privacyProfile"
            :show-consent-hint="false"
            :translations="translations"
          />
        </header>

        <div class="ocr-modal-body ocr-consent-body">
          <!-- Personal data warning -->
          <div
            v-if="piiFindings.length > 0"
            class="ocr-banner ocr-severity-error ocr-consent-pii-alert"
            role="alert"
          >
            <div class="ocr-consent-alert-row">
              <svg
                class="ocr-consent-alert-icon"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
              >
                <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
                <line x1="12" y1="9" x2="12" y2="13" />
                <line x1="12" y1="17" x2="12.01" y2="17" />
              </svg>
              <span>{{ piiWarningText }}</span>
            </div>
            <ul class="ocr-consent-chip-list">
              <li
                v-for="(finding, idx) in piiFindings.slice(0, 8)"
                :key="`${finding.type}-${finding.start_offset}-${idx}`"
                class="ocr-consent-pii-chip ocr-tabular"
              >
                <span class="ocr-consent-pii-type">{{ finding.type }}:</span>
                <span>{{ finding.match_preview }}</span>
              </li>
              <li
                v-if="piiFindings.length > 8"
                class="ocr-consent-pii-chip ocr-tabular"
              >
                +{{ piiFindings.length - 8 }} more
              </li>
            </ul>
          </div>

          <!-- Image context disclosure -->
          <div
            v-if="allowImageScope && scope === 'image_and_text'"
            class="ocr-banner ocr-severity-warning"
          >
            Page image pixels are included in this request scope. Redact sensitive regions before sending.
          </div>

          <!-- Provider & locality metadata -->
          <dl class="ocr-panel-muted ocr-consent-meta">
            <div class="ocr-consent-meta-item">
              <dt class="ocr-consent-meta-label">{{ t.consent.provider_label }}</dt>
              <dd class="ocr-consent-meta-value">{{ providerDisplayName }}</dd>
            </div>
            <div class="ocr-consent-meta-item">
              <dt class="ocr-consent-meta-label">{{ t.consent.region_label }}</dt>
              <dd class="ocr-consent-meta-value">{{ privacyProfile?.endpoint_region ?? 'Not specified' }}</dd>
            </div>
            <div v-if="shortPolicyHash" class="ocr-consent-meta-item">
              <dt class="ocr-consent-meta-label">Policy hash</dt>
              <dd class="ocr-consent-meta-value ocr-mono" :title="consentPolicyHash ?? undefined">
                {{ shortPolicyHash }}
              </dd>
            </div>
            <div v-if="safePrivacyPolicyUrl" class="ocr-consent-meta-item">
              <dt class="ocr-consent-meta-label">{{ t.consent.policy_label }}</dt>
              <dd class="ocr-consent-meta-value">
                <a
                  :href="safePrivacyPolicyUrl"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="ocr-consent-policy-link ocr-focus-ring"
                >
                  View privacy policy<span class="ocr-sr-only"> (opens in a new tab)</span>
                </a>
              </dd>
            </div>
          </dl>

          <!-- Stripped sensitive fields summary -->
          <div class="ocr-banner ocr-banner-info ocr-consent-stripped">
            <p class="ocr-consent-stripped-note">{{ t.consent.sensitive_stripped_note }}</p>
            <div v-if="strippedSensitiveFields.length > 0" class="ocr-consent-chip-list">
              <span
                v-for="fieldKey in strippedSensitiveFields"
                :key="fieldKey"
                class="ocr-pill ocr-surface-subtle ocr-mono"
              >
                {{ fieldKey }}
              </span>
            </div>
          </div>

          <!-- Expandable Payload Inspector -->
          <div class="ocr-consent-inspector">
            <button
              type="button"
              class="ocr-btn ocr-consent-inspector-toggle ocr-focus-ring"
              :aria-expanded="inspectorExpanded"
              :aria-controls="inspectorId"
              @click="inspectorExpanded = !inspectorExpanded"
            >
              <span>{{ t.consent.payload_preview }}</span>
              <span class="ocr-consent-inspector-stats ocr-tabular">
                {{ payloadSizeText }}
                <template v-if="estimatedTokensText"> · {{ estimatedTokensText }}</template>
                <template v-if="estimatedCostText"> · {{ estimatedCostText }}</template>
              </span>
              <svg
                class="ocr-consent-chevron"
                :class="inspectorExpanded ? 'ocr-consent-chevron-open' : ''"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
              >
                <polyline points="6 9 12 15 18 9" />
              </svg>
            </button>

            <div
              v-show="inspectorExpanded"
              :id="inspectorId"
              class="ocr-consent-inspector-panel"
            >
              <dl class="ocr-consent-inspector-metrics ocr-tabular">
                <div>
                  <dt class="ocr-subtle">Bytes</dt>
                  <dd>{{ computedPayloadBytes.toLocaleString() }}</dd>
                </div>
                <div>
                  <dt class="ocr-subtle">PII findings</dt>
                  <dd>{{ piiFindings.length }}</dd>
                </div>
                <div>
                  <dt class="ocr-subtle">Stripped fields</dt>
                  <dd>{{ strippedSensitiveFields.length }}</dd>
                </div>
                <div v-if="estimatedTokens !== null">
                  <dt class="ocr-subtle">Est. tokens</dt>
                  <dd>{{ Math.max(0, Math.round(estimatedTokens)).toLocaleString() }}</dd>
                </div>
              </dl>

              <pre v-if="payloadPreview" class="ocr-consent-payload-pre ocr-mono">{{ payloadPreview }}</pre>
              <p v-else class="ocr-consent-payload-empty ocr-subtle">
                No text payload preview is attached to this request.
              </p>
            </div>
          </div>

          <!-- Pseudonymization toggle -->
          <div class="ocr-consent-toggle-row">
            <label :for="pseudonymizeId" class="ocr-consent-check-label">
              <input
                :id="pseudonymizeId"
                v-model="localPseudonymize"
                type="checkbox"
                class="ocr-consent-checkbox ocr-focus-ring"
              />
              <span>{{ t.consent.pseudonymize_label }}</span>
            </label>
          </div>

          <!-- Explicit unchecked-by-default confirmation checkbox -->
          <div class="ocr-panel-muted ocr-consent-confirm-box">
            <label :for="confirmCheckboxId" class="ocr-consent-confirm-label">
              <input
                ref="confirmCheckboxEl"
                :id="confirmCheckboxId"
                v-model="confirmed"
                type="checkbox"
                class="ocr-consent-checkbox ocr-focus-ring"
              />
              <span>{{ confirmLabelText }}</span>
            </label>
          </div>
        </div>

        <footer class="ocr-consent-footer">
          <button
            type="button"
            class="ocr-btn ocr-focus-ring"
            @click="handleOpenRedaction"
          >
            {{ t.consent.open_redaction }}
          </button>

          <div class="ocr-consent-footer-actions">
            <button
              type="button"
              class="ocr-btn ocr-btn-ghost ocr-focus-ring"
              @click="handleCancel"
            >
              {{ t.consent.cancel_button }}
            </button>
            <button
              type="button"
              class="ocr-btn ocr-btn-primary ocr-focus-ring"
              :disabled="!confirmed"
              @click="handleConfirm"
            >
              {{ t.consent.confirm_button }}
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.ocr-consent-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 1rem 1.25rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
}

.ocr-consent-title-group {
  min-width: 0;
  flex: 1;
}

.ocr-consent-title {
  margin: 0;
  font-size: 1.0625rem;
  font-weight: 600;
  line-height: 1.375rem;
  color: var(--ocr-text);
}

.ocr-consent-description {
  margin: 0.25rem 0 0;
  font-size: 0.875rem;
  color: var(--ocr-text-muted);
}

.ocr-consent-body {
  display: flex;
  flex-direction: column;
  gap: 0.875rem;
}

.ocr-consent-pii-alert {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-consent-alert-row {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
  font-weight: 600;
}

.ocr-consent-alert-icon {
  width: 1.125rem;
  height: 1.125rem;
  flex-shrink: 0;
  margin-top: 0.125rem;
}

.ocr-consent-chip-list {
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
  list-style: none;
  margin: 0;
  padding: 0;
}

.ocr-consent-pii-chip {
  padding: 0.125rem 0.5rem;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid var(--ocr-error-border);
  background-color: var(--ocr-surface);
  color: var(--ocr-error-fg);
  font-size: 0.75rem;
}

.ocr-consent-pii-type {
  font-weight: 600;
  margin-right: 0.25rem;
}

.ocr-consent-meta {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr));
  gap: 0.625rem 1rem;
  margin: 0;
  padding: 0.75rem 0.875rem;
}

.ocr-consent-meta-item {
  min-width: 0;
}

.ocr-consent-meta-label {
  font-size: 0.75rem;
  font-weight: 500;
  color: var(--ocr-text-subtle);
}

.ocr-consent-meta-value {
  margin: 0.125rem 0 0;
  font-size: 0.875rem;
  font-weight: 500;
  color: var(--ocr-text);
  overflow-wrap: anywhere;
}

.ocr-consent-policy-link {
  color: var(--ocr-accent);
  text-decoration: underline;
  border-radius: 2px;
}

.ocr-consent-stripped {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-consent-stripped-note {
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-consent-inspector {
  border: 1px solid var(--ocr-border);
  border-radius: var(--ocr-radius-md);
  overflow: hidden;
}

.ocr-consent-inspector-toggle {
  width: 100%;
  justify-content: space-between;
  border: 0;
  border-radius: 0;
  padding: 0.625rem 0.875rem;
  background-color: var(--ocr-surface-muted);
}

.ocr-consent-inspector-stats {
  margin-left: auto;
  margin-right: 0.5rem;
  font-size: 0.75rem;
  font-weight: 400;
  color: var(--ocr-text-muted);
}

.ocr-consent-chevron {
  width: 1rem;
  height: 1rem;
  flex-shrink: 0;
  transition: transform var(--ocr-transition-fast) var(--ocr-ease-standard);
}

.ocr-consent-chevron-open {
  transform: rotate(180deg);
}

.ocr-consent-inspector-panel {
  border-top: 1px solid var(--ocr-border-subtle);
  padding: 0.75rem 0.875rem;
  background-color: var(--ocr-surface);
}

.ocr-consent-inspector-metrics {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(6.5rem, 1fr));
  gap: 0.5rem;
  margin: 0 0 0.625rem;
  font-size: 0.75rem;
}

.ocr-consent-inspector-metrics dd {
  margin: 0.125rem 0 0;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-consent-payload-pre {
  margin: 0;
  padding: 0.625rem 0.75rem;
  max-height: 12rem;
  overflow: auto;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-subtle);
  font-size: 0.75rem;
  line-height: 1.2rem;
  white-space: pre-wrap;
  word-break: break-word;
  color: var(--ocr-text);
}

.ocr-consent-payload-empty {
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-consent-toggle-row {
  display: flex;
  align-items: center;
}

.ocr-consent-confirm-box {
  padding: 0.75rem 0.875rem;
  border-color: var(--ocr-border-strong);
}

.ocr-consent-checkbox {
  width: 1.125rem;
  height: 1.125rem;
  margin: 0.125rem 0 0;
  flex-shrink: 0;
  accent-color: var(--ocr-accent);
  cursor: pointer;
}

.ocr-consent-check-label {
  display: inline-flex;
  align-items: center;
  gap: 0.625rem;
  min-height: 1.5rem;
  font-size: 0.875rem;
  color: var(--ocr-text);
  cursor: pointer;
}

.ocr-consent-confirm-label {
  display: flex;
  align-items: flex-start;
  gap: 0.625rem;
  min-height: 1.5rem;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--ocr-text);
  cursor: pointer;
}

.ocr-consent-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.875rem 1.25rem;
  border-top: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-consent-footer-actions {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin-left: auto;
}
</style>
