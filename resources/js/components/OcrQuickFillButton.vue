<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, shallowRef, useId, useTemplateRef, watch } from 'vue';
import { useOcrMapper } from '../composables/useOcrMapper';
import type {
  CapabilitiesPayload,
  OcrProfile,
  ProvenanceEntry,
  ScanResponse,
} from '../types';
import { DEFAULT_OCR_PREFIX } from '../utils/http';
import { resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';
import OcrDropzone from './OcrDropzone.vue';

const {
  target,
  label = 'Scan to fill',
  driver = undefined,
  profile = 'balanced',
  prefix = DEFAULT_OCR_PREFIX,
  capabilities = undefined,
  translations = null,
} = defineProps<{
  target: string;
  label?: string;
  driver?: string;
  profile?: OcrProfile;
  prefix?: string;
  capabilities?: CapabilitiesPayload | null;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  filled: [values: Record<string, unknown>, provenance: Record<string, ProvenanceEntry>];
}>();

const triggerRef = useTemplateRef<HTMLButtonElement>('triggerEl');
const dialogRef = useTemplateRef<HTMLElement>('dialogEl');
const reviewHeadingRef = useTemplateRef<HTMLElement>('reviewHeadingEl');

const titleId = useId();
const descId = useId();
const warnAckId = useId();

const t = computed(() => resolveTranslations(translations));

const open = shallowRef<boolean>(false);
const activeScan = shallowRef<ScanResponse | null>(null);
const warningsAcknowledged = shallowRef<boolean>(false);
const step = shallowRef<'scan' | 'review'>('scan');

const mapper = useOcrMapper(computed(() => target), {
  prefix,
  scanId: computed(() => activeScan.value?.scan_id ?? null),
});

let previouslyFocused: HTMLElement | null = null;
let previousBodyOverflow: string | null = null;
let listenersAttached = false;

const schemaFields = computed(() => mapper.schema.value?.fields ?? []);

const previewRows = computed(() => {
  return schemaFields.value.map((field) => {
    const rawValue = mapper.values.value[field.key];
    const parsed = mapper.parsedValues.value[field.key];
    const fieldErrors = mapper.errors.value[field.key] ?? [];
    const fieldWarnings = mapper.warnings.value[field.key] ?? [];
    return {
      field,
      displayValue:
        rawValue !== undefined && rawValue !== null ? String(rawValue) : '',
      normalizedHint:
        parsed?.parsed_ok && parsed.normalized !== null && parsed.normalized !== undefined
          ? String(parsed.normalized)
          : null,
      errors: fieldErrors,
      warnings: fieldWarnings,
    };
  });
});

function fieldDescribedBy(
  fieldKey: string,
  errors: readonly string[],
  warnings: readonly unknown[],
): string | undefined {
  const ids: string[] = [];
  errors.forEach((_, idx) => ids.push(`qf-err-${titleId}-${fieldKey}-${idx}`));
  warnings.forEach((_, idx) => ids.push(`qf-warn-${titleId}-${fieldKey}-${idx}`));
  return ids.length > 0 ? ids.join(' ') : undefined;
}

const needsWarningAck = computed(
  () => mapper.hasWarnings.value || mapper.requiresWarningAcknowledgement.value,
);

const canApply = computed(
  () =>
    step.value === 'review' &&
    !mapper.isValidating.value &&
    !mapper.hasErrors.value &&
    (!needsWarningAck.value || warningsAcknowledged.value),
);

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
  if (!open.value) {
    return;
  }

  if (event.key === 'Escape') {
    event.preventDefault();
    event.stopPropagation();
    closeModal();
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

function detachEffects(): void {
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

  const targetEl = previouslyFocused ?? triggerRef.value;
  previouslyFocused = null;
  if (targetEl !== null && targetEl.isConnected) {
    targetEl.focus();
  }
}

watch(open, async (isOpen) => {
  if (isOpen && typeof document !== 'undefined') {
    previouslyFocused =
      document.activeElement instanceof HTMLElement ? document.activeElement : triggerRef.value;
    if (!listenersAttached) {
      document.addEventListener('keydown', onKeydown, true);
      listenersAttached = true;
    }
    if (previousBodyOverflow === null) {
      previousBodyOverflow = document.body.style.overflow;
      document.body.style.overflow = 'hidden';
    }
    await nextTick();
    dialogRef.value?.focus();
    return;
  }

  detachEffects();
});

watch(step, async (nextStep) => {
  if (!open.value) {
    return;
  }
  await nextTick();
  if (nextStep === 'review') {
    reviewHeadingRef.value?.focus();
    return;
  }
  const first = getFocusableElements()[0];
  if (first !== undefined) {
    first.focus();
  } else {
    dialogRef.value?.focus();
  }
});

onBeforeUnmount(() => {
  detachEffects();
});

function openModal(): void {
  activeScan.value = null;
  warningsAcknowledged.value = false;
  step.value = 'scan';
  mapper.reset();
  open.value = true;
  void mapper.loadSchema();
}

function closeModal(): void {
  open.value = false;
}

async function handleScanned(scan: ScanResponse): Promise<void> {
  activeScan.value = scan;
  warningsAcknowledged.value = false;

  const extracted = scan.result?.extracted_fields ?? {};
  const nextValues: Record<string, unknown> = { ...extracted };

  // Seed provenance from extracted values if no template provenance exists yet.
  mapper.setValues(nextValues);
  step.value = 'review';

  await mapper.validateAll();
}

function handleFieldChange(fieldKey: string, value: string): void {
  mapper.setFieldValue(fieldKey, value, true);
}

function onFieldInput(fieldKey: string, event: Event): void {
  const el = event.target;
  if (!(el instanceof HTMLInputElement)) {
    return;
  }

  handleFieldChange(fieldKey, el.value);
}

async function handleRevalidate(): Promise<void> {
  await mapper.validateAll();
}

function handleApplyFill(): void {
  if (!canApply.value) {
    return;
  }

  const normalizedValues: Record<string, unknown> = {};
  for (const [key, val] of Object.entries(mapper.values.value)) {
    const parsed = mapper.parsedValues.value[key];
    normalizedValues[key] =
      parsed !== undefined && parsed.parsed_ok ? parsed.normalized : val;
  }

  const provenanceCopy: Record<string, ProvenanceEntry> = {};
  for (const [key, entry] of Object.entries(mapper.provenance.value)) {
    provenanceCopy[key] = { ...entry, bbox: entry.bbox === null ? null : { ...entry.bbox } };
  }

  emit('filled', normalizedValues, provenanceCopy);
  closeModal();
}
</script>

<template>
  <span class="ocr-root ocr-quick-fill-root">
    <button
      ref="triggerEl"
      type="button"
      class="ocr-btn ocr-focus-ring"
      @click="openModal"
    >
      <svg
        class="ocr-qf-icon"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
      >
        <path d="M3 7V5a2 2 0 0 1 2-2h2" />
        <path d="M17 3h2a2 2 0 0 1 2 2v2" />
        <path d="M21 17v2a2 2 0 0 1-2 2h-2" />
        <path d="M7 21H5a2 2 0 0 1-2-2v-2" />
        <line x1="7" y1="12" x2="17" y2="12" />
      </svg>
      <slot>{{ label }}</slot>
    </button>

    <Teleport to="body">
      <div
        v-if="open"
        class="ocr-root ocr-modal-backdrop"
        @click.self="closeModal"
      >
        <div
          ref="dialogEl"
          class="ocr-modal-panel ocr-qf-modal"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          :aria-describedby="descId"
          tabindex="-1"
        >
          <header class="ocr-qf-header">
            <div>
              <h2 :id="titleId" class="ocr-qf-title">{{ label }}</h2>
              <p :id="descId" class="ocr-qf-desc ocr-muted">
                {{ step === 'scan' ? 'Upload a document to extract and validate fields.' : 'Review validated values before filling the form.' }}
              </p>
            </div>
            <button
              type="button"
              class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
              aria-label="Close dialog"
              @click="closeModal"
            >
              Close
            </button>
          </header>

          <div class="ocr-modal-body ocr-qf-body">
            <OcrDropzone
              v-if="step === 'scan'"
              :driver="driver"
              :profile="profile"
              :target-key="target"
              :prefix="prefix"
              :capabilities="capabilities"
              :translations="translations"
              @scanned="handleScanned"
            />

            <div v-else class="ocr-qf-review">
              <h3 ref="reviewHeadingEl" tabindex="-1" class="ocr-sr-only">
                Review extracted fields
              </h3>

              <div v-if="mapper.isValidating.value" class="ocr-qf-loading" role="status">
                Validating extracted fields…
              </div>

              <div
                v-if="mapper.hasErrors.value"
                class="ocr-banner ocr-severity-error"
                role="alert"
              >
                Resolve the highlighted field errors before applying values.
              </div>

              <div
                v-if="needsWarningAck"
                class="ocr-banner ocr-severity-warning ocr-qf-warnings"
              >
                <p class="ocr-qf-warning-title">Review warnings before filling:</p>
                <label :for="warnAckId" class="ocr-qf-ack-row">
                  <input
                    :id="warnAckId"
                    v-model="warningsAcknowledged"
                    type="checkbox"
                    class="ocr-qf-checkbox ocr-focus-ring"
                  />
                  <span>{{ t.validation.acknowledge_warnings }}</span>
                </label>
              </div>

              <p v-if="previewRows.length === 0 && !mapper.isLoadingSchema.value" class="ocr-muted">
                No target fields returned for "{{ target }}".
              </p>

              <div v-else class="ocr-qf-fields">
                <div
                  v-for="row in previewRows"
                  :key="row.field.key"
                  class="ocr-qf-field"
                >
                  <label :for="`qf-${titleId}-${row.field.key}`" class="ocr-label">
                    {{ row.field.label }}
                    <span v-if="row.field.required" class="ocr-qf-required" aria-hidden="true">*</span>
                  </label>
                  <input
                    :id="`qf-${titleId}-${row.field.key}`"
                    type="text"
                    class="ocr-input ocr-focus-ring"
                    :class="{
                      'ocr-input-error': row.errors.length > 0,
                      'ocr-input-warning': row.errors.length === 0 && row.warnings.length > 0,
                    }"
                    :value="row.displayValue"
                    :aria-required="row.field.required ? 'true' : undefined"
                    :aria-invalid="row.errors.length > 0 ? 'true' : undefined"
                    :aria-describedby="fieldDescribedBy(row.field.key, row.errors, row.warnings)"
                    @input="onFieldInput(row.field.key, $event)"
                    @blur="mapper.validateField(row.field.key)"
                  />
                  <p
                    v-if="row.normalizedHint !== null && row.normalizedHint !== row.displayValue"
                    class="ocr-qf-hint ocr-subtle ocr-mono"
                  >
                    Normalized: {{ row.normalizedHint }}
                  </p>
                  <p
                    v-for="(err, idx) in row.errors"
                    :id="`qf-err-${titleId}-${row.field.key}-${idx}`"
                    :key="`e-${idx}`"
                    class="ocr-qf-msg-error"
                  >
                    {{ err }}
                  </p>
                  <p
                    v-for="(warn, idx) in row.warnings"
                    :id="`qf-warn-${titleId}-${row.field.key}-${idx}`"
                    :key="`w-${idx}`"
                    class="ocr-qf-msg-warning"
                  >
                    {{ warn.message }}
                  </p>
                </div>
              </div>
            </div>
          </div>

          <footer class="ocr-qf-footer">
            <button
              v-if="step === 'review'"
              type="button"
              class="ocr-btn ocr-focus-ring"
              @click="step = 'scan'"
            >
              Scan another
            </button>

            <div class="ocr-qf-footer-right">
              <button
                v-if="step === 'review'"
                type="button"
                class="ocr-btn ocr-focus-ring"
                :disabled="mapper.isValidating.value"
                @click="handleRevalidate"
              >
                Re-validate
              </button>
              <button
                type="button"
                class="ocr-btn ocr-btn-ghost ocr-focus-ring"
                @click="closeModal"
              >
                {{ t.actions.cancel }}
              </button>
              <button
                v-if="step === 'review'"
                type="button"
                class="ocr-btn ocr-btn-primary ocr-focus-ring"
                :disabled="!canApply"
                @click="handleApplyFill"
              >
                Fill form
              </button>
            </div>
          </footer>
        </div>
      </div>
    </Teleport>
  </span>
</template>

<style scoped>
.ocr-quick-fill-root {
  display: inline-flex;
}

.ocr-qf-icon {
  width: 1rem;
  height: 1rem;
  flex-shrink: 0;
}

.ocr-qf-modal {
  max-width: 46rem;
}

.ocr-qf-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 1rem 1.25rem;
  border-bottom: 1px solid var(--ocr-border-subtle);
}

.ocr-qf-title {
  margin: 0;
  font-size: 1.0625rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-qf-desc {
  margin: 0.25rem 0 0;
  font-size: 0.8125rem;
}

.ocr-qf-body {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.ocr-qf-review {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.ocr-qf-loading {
  font-size: 0.8125rem;
  color: var(--ocr-text-muted);
}

.ocr-qf-warnings {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.ocr-qf-warning-title {
  margin: 0;
  font-weight: 600;
}

.ocr-qf-ack-row {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  cursor: pointer;
}

.ocr-qf-checkbox {
  width: 1rem;
  height: 1rem;
  accent-color: var(--ocr-accent);
}

.ocr-qf-fields {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
  gap: 0.75rem;
}

.ocr-qf-field {
  display: flex;
  flex-direction: column;
}

.ocr-qf-required {
  color: var(--ocr-error-fg);
  margin-left: 0.125rem;
}

.ocr-qf-hint {
  margin: 0.25rem 0 0;
  font-size: 0.75rem;
}

.ocr-qf-msg-error {
  margin: 0.25rem 0 0;
  font-size: 0.75rem;
  color: var(--ocr-error-fg);
}

.ocr-qf-msg-warning {
  margin: 0.25rem 0 0;
  font-size: 0.75rem;
  color: var(--ocr-warning-fg);
}

.ocr-qf-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.875rem 1.25rem;
  border-top: 1px solid var(--ocr-border-subtle);
  background-color: var(--ocr-surface-muted);
}

.ocr-qf-footer-right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  margin-left: auto;
}
</style>
