<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, shallowRef, useId, useTemplateRef, watch } from 'vue';
import type { DeepReadonly } from 'vue';
import { useOcr } from '../composables/useOcr';
import type {
  CapabilitiesPayload,
  DataLocality,
  DriverCapability,
  OcrProfile,
  ScanResponse,
} from '../types';
import { DEFAULT_OCR_PREFIX } from '../utils/http';
import { resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';
import OcrPrivacyBadge from './OcrPrivacyBadge.vue';

const {
  modelValue = [],
  multiple = false,
  driver = undefined,
  profile = 'balanced',
  targetKey = undefined,
  accept = 'image/*,application/pdf,.heic,.heif,.tiff,.tif',
  showQrHandoff = false,
  zeroServerImageDefault = undefined,
  prefix = DEFAULT_OCR_PREFIX,
  capabilities = undefined,
  translations = null,
} = defineProps<{
  modelValue?: File[];
  multiple?: boolean;
  driver?: string;
  profile?: OcrProfile;
  targetKey?: string;
  accept?: string;
  showQrHandoff?: boolean;
  zeroServerImageDefault?: boolean;
  prefix?: string;
  capabilities?: CapabilitiesPayload | null;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  'update:modelValue': [files: File[]];
  scanned: [scan: ScanResponse];
  error: [message: string];
  'password-required': [scanId: string];
  /** @deprecated Alias for `create-handoff` kept for backwards compatibility. */
  'qr-handoff': [];
  'create-handoff': [];
}>();

const fileInputRef = useTemplateRef<HTMLInputElement>('fileInputEl');
const passwordInputRef = useTemplateRef<HTMLInputElement>('passwordInputEl');

const driverSelectId = useId();
const profileSelectId = useId();
const passwordInputId = useId();
const fileInputId = useId();
const zeroServerImageId = useId();
const zeroServerImageHintId = useId();
const statusLiveId = useId();

const t = computed(() => resolveTranslations(translations));

const ocr = useOcr({
  prefix,
  driver,
  profile,
  targetKey,
});

const effectiveCapabilities = computed<DeepReadonly<CapabilitiesPayload> | null>(
  () => capabilities ?? ocr.capabilities.value,
);

const selectedDriver = shallowRef<string>(driver ?? '');
const selectedProfile = shallowRef<OcrProfile>(profile);
const isDragActive = shallowRef<boolean>(false);
const pdfPassword = shallowRef<string>('');
const selectedFiles = shallowRef<File[]>([...modelValue]);
const activeDragDepth = shallowRef<number>(0);
const zeroServerImage = shallowRef<boolean>(zeroServerImageDefault ?? false);

watch(
  () => zeroServerImageDefault,
  (next) => {
    if (next !== undefined) {
      zeroServerImage.value = next;
    }
  },
);

watch(
  () => modelValue,
  (next) => {
    selectedFiles.value = [...next];
  },
);

watch(
  () => driver,
  (next) => {
    if (next !== undefined && next !== '') {
      selectedDriver.value = next;
    }
  },
);

watch(
  () => profile,
  (next) => {
    selectedProfile.value = next;
  },
);

const PROFILE_LABELS: Readonly<Record<OcrProfile, string>> = {
  fast_draft: 'Fast Draft',
  balanced: 'Balanced',
  mobile_photo: 'Mobile Photo',
  thermal_receipt: 'Thermal Paper',
  book_page: 'Book Page',
  screenshot: 'Screenshot',
  archival_high_accuracy: 'Archival High Accuracy',
};

const DRIVER_LABELS: Readonly<Record<string, string>> = {
  tesseract: 'Tesseract (Local Server)',
  pdf_native: 'PDF Native Text',
  browser_wasm: 'Browser WASM (On-Device)',
  fixture: 'Fixture (Synthetic Local)',
  remote_http: 'Remote HTTP Sidecar',
  apple_vision: 'Apple Vision (Local)',
};

interface DriverOptionEntry {
  key: string;
  label: string;
  available: boolean;
  locality: DataLocality;
  requires_consent: boolean;
  unavailable_reason: string | null;
}

const driverOptions = computed<DriverOptionEntry[]>(() => {
  const map: Record<string, Readonly<DriverCapability>> = {
    ...(effectiveCapabilities.value?.drivers ?? {}),
  };

  if (map['browser_wasm'] === undefined) {
    map['browser_wasm'] = {
      available: true,
      locality: 'browser',
      requires_consent: false,
      unavailable_reason: null,
    };
  }

  return Object.entries(map).map(([key, info]) => ({
    key,
    label: DRIVER_LABELS[key] ?? key,
    available: info.available,
    locality: info.locality,
    requires_consent: info.requires_consent,
    unavailable_reason: info.unavailable_reason,
  }));
});

const unavailableDrivers = computed<DriverOptionEntry[]>(() =>
  driverOptions.value.filter((opt) => !opt.available && opt.unavailable_reason),
);

const profileOptions = computed<OcrProfile[]>(() => {
  const fromCaps = effectiveCapabilities.value?.profiles;
  if (fromCaps !== undefined && fromCaps.length > 0) {
    return [...fromCaps];
  }

  return [
    'fast_draft',
    'balanced',
    'mobile_photo',
    'thermal_receipt',
    'book_page',
    'screenshot',
    'archival_high_accuracy',
  ];
});

const resolvedDriver = computed<string>(() => {
  if (selectedDriver.value !== '') {
    return selectedDriver.value;
  }

  const defaultKey = effectiveCapabilities.value?.default_driver;
  if (defaultKey !== undefined) {
    const match = driverOptions.value.find((opt) => opt.key === defaultKey && opt.available);
    if (match !== undefined) {
      return match.key;
    }
  }

  const firstAvailable = driverOptions.value.find((opt) => opt.available);
  return firstAvailable?.key ?? 'browser_wasm';
});

const driverModel = computed<string>({
  get: () => resolvedDriver.value,
  set: (next) => {
    selectedDriver.value = next;
  },
});

const activeDriverEntry = computed<DriverOptionEntry | null>(
  () => driverOptions.value.find((opt) => opt.key === resolvedDriver.value) ?? null,
);

const effectiveScanDriver = computed<string>(() =>
  zeroServerImage.value ? 'browser_wasm' : resolvedDriver.value,
);

const effectiveLocality = computed<DataLocality>(() =>
  zeroServerImage.value ? 'browser' : (activeDriverEntry.value?.locality ?? 'local_server'),
);

const showZeroServerDriverNotice = computed<boolean>(
  () => zeroServerImage.value && resolvedDriver.value !== 'browser_wasm',
);

const progressPercent = computed<number | null>(() => {
  const raw = ocr.progress.value?.percent;
  if (raw === undefined || !Number.isFinite(raw)) {
    return null;
  }

  return Math.min(100, Math.max(0, Math.round(raw)));
});

const statusText = computed<string>(() => {
  switch (ocr.status.value) {
    case 'uploading':
      return 'Uploading document…';
    case 'queued':
      return 'Queued for processing…';
    case 'processing': {
      const p = ocr.progress.value;
      if (p !== null && p.total_pages > 0) {
        return `Processing page ${Math.min(p.processed_pages + 1, p.total_pages)} of ${p.total_pages} (${progressPercent.value ?? 0}%)`;
      }
      return 'Processing document…';
    }
    case 'password_required':
      return t.value.errors.pdf_password_required;
    case 'completed':
      return 'Scan complete.';
    case 'cancelled':
      return 'Scan cancelled.';
    case 'failed':
      return ocr.error.value ?? t.value.errors.scan_failed;
    case 'idle':
    default:
      return '';
  }
});

const liveAnnouncementText = computed<string>(() => {
  if (
    ocr.isScanning.value ||
    ocr.status.value === 'completed' ||
    ocr.status.value === 'cancelled'
  ) {
    return statusText.value;
  }

  return '';
});

watch(
  () => ocr.requiresPassword.value,
  async (needed) => {
    if (needed) {
      emit('password-required', ocr.passwordRequiredScanId.value ?? '');
      await nextTick();
      passwordInputRef.value?.focus();
    }
  },
);

watch(
  () => ocr.error.value,
  (message) => {
    if (message !== null && ocr.status.value === 'failed') {
      emit('error', message);
    }
  },
);

onMounted(() => {
  if (capabilities === undefined) {
    void ocr.refreshCapabilities().then((caps) => {
      if (
        caps !== null &&
        selectedDriver.value === '' &&
        caps.drivers[caps.default_driver]?.available === true
      ) {
        selectedDriver.value = caps.default_driver;
      }
    });
  } else if (
    capabilities !== null &&
    selectedDriver.value === '' &&
    capabilities.drivers[capabilities.default_driver]?.available === true
  ) {
    selectedDriver.value = capabilities.default_driver;
  }
});

onBeforeUnmount(() => {
  pdfPassword.value = '';
  ocr.cancel();
});

function formatFileSize(bytes: number): string {
  if (bytes < 1024) {
    return `${bytes} B`;
  }

  if (bytes < 1024 * 1024) {
    return `${(bytes / 1024).toFixed(1)} KB`;
  }

  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

function openFilePicker(): void {
  fileInputRef.value?.click();
}

function updateFileSelection(files: File[]): void {
  const next = multiple ? files : files.slice(0, 1);
  selectedFiles.value = next;
  emit('update:modelValue', next);
}

async function runScan(files: File[]): Promise<void> {
  if (files.length === 0) {
    return;
  }

  const targetDriver = effectiveScanDriver.value;
  const response = await ocr.upload(files, {
    driver: targetDriver,
    profile: selectedProfile.value,
    targetKey,
    zeroServerImage: zeroServerImageDefault !== undefined ? zeroServerImage.value : undefined,
    syncToServer: targetDriver === 'browser_wasm' ? false : undefined,
  });

  if (response !== null && response.status === 'completed' && !response.requires_password) {
    emit('scanned', response);
  }
}

function onFileInputChange(event: Event): void {
  const input = event.target;
  if (!(input instanceof HTMLInputElement) || input.files === null) {
    return;
  }

  const picked = Array.from(input.files);
  input.value = '';
  if (picked.length === 0) {
    return;
  }

  const next = multiple ? [...selectedFiles.value, ...picked] : picked.slice(0, 1);
  updateFileSelection(next);
  void runScan(next);
}

function onDragEnter(): void {
  if (ocr.isScanning.value) {
    return;
  }
  activeDragDepth.value += 1;
  isDragActive.value = true;
}

function onDragOver(event: DragEvent): void {
  if (event.dataTransfer !== null) {
    event.dataTransfer.dropEffect = ocr.isScanning.value ? 'none' : 'copy';
  }
}

function onDragLeave(): void {
  activeDragDepth.value = Math.max(0, activeDragDepth.value - 1);
  if (activeDragDepth.value === 0) {
    isDragActive.value = false;
  }
}

function onDrop(event: DragEvent): void {
  activeDragDepth.value = 0;
  isDragActive.value = false;

  if (ocr.isScanning.value) {
    return;
  }

  const files = event.dataTransfer?.files;
  if (!files || files.length === 0) {
    return;
  }

  const dropped = Array.from(files);
  const next = multiple ? [...selectedFiles.value, ...dropped] : dropped.slice(0, 1);
  updateFileSelection(next);
  void runScan(next);
}

function removeFile(index: number): void {
  const next = selectedFiles.value.filter((_, idx) => idx !== index);
  updateFileSelection(next);
}

async function handleUnlockSubmit(): Promise<void> {
  const secret = pdfPassword.value;
  // Clear transient password immediately from reactive state before awaiting network IO.
  pdfPassword.value = '';

  if (secret.length === 0) {
    return;
  }

  const response = await ocr.submitPassword(secret);
  if (response !== null && response.status === 'completed' && !response.requires_password) {
    emit('scanned', response);
  }
}

function handleCancel(): void {
  pdfPassword.value = '';
  ocr.cancel();
}

function handleRetry(): void {
  if (selectedFiles.value.length > 0) {
    void runScan(selectedFiles.value);
  }
}

function handleQrHandoff(): void {
  emit('qr-handoff');
  emit('create-handoff');
}

function onZeroServerImageChange(event: Event): void {
  const target = event.target;
  if (target instanceof HTMLInputElement) {
    zeroServerImage.value = target.checked;
  }
}
</script>

<template>
  <section class="ocr-root ocr-panel ocr-dropzone-shell" aria-label="Document upload and scan">
    <!-- Toolbar: Driver, Profile, Privacy Badge -->
    <div class="ocr-dropzone-toolbar">
      <div class="ocr-dropzone-field">
        <label :for="driverSelectId" class="ocr-label ocr-dropzone-label">OCR driver</label>
        <select
          :id="driverSelectId"
          v-model="driverModel"
          class="ocr-select ocr-focus-ring"
          :disabled="ocr.isScanning.value"
        >
          <option
            v-for="opt in driverOptions"
            :key="opt.key"
            :value="opt.key"
            :disabled="!opt.available"
            :title="opt.unavailable_reason ?? undefined"
          >
            {{ opt.label }}{{ opt.available ? '' : ' (Unavailable)' }}
          </option>
        </select>
      </div>

      <div class="ocr-dropzone-field">
        <label :for="profileSelectId" class="ocr-label ocr-dropzone-label">Profile</label>
        <select
          :id="profileSelectId"
          v-model="selectedProfile"
          class="ocr-select ocr-focus-ring"
          :disabled="ocr.isScanning.value"
        >
          <option v-for="prof in profileOptions" :key="prof" :value="prof">
            {{ PROFILE_LABELS[prof] ?? prof }}
          </option>
        </select>
      </div>

      <div class="ocr-dropzone-badge-slot">
        <OcrPrivacyBadge
          :driver-locality="effectiveLocality"
          :translations="translations"
        />
      </div>
    </div>

    <!-- Optional zero-server-image mode toggle (rendered only when explicitly opted in) -->
    <div v-if="zeroServerImageDefault !== undefined" class="ocr-dropzone-privacy-toggle">
      <label :for="zeroServerImageId" class="ocr-dropzone-toggle-label">
        <input
          :id="zeroServerImageId"
          type="checkbox"
          class="ocr-dropzone-checkbox ocr-focus-ring"
          :checked="zeroServerImage"
          :aria-describedby="zeroServerImageHintId"
          :disabled="ocr.isScanning.value"
          @change="onZeroServerImageChange"
        />
        <span>{{ t.capture.zero_server_image }}</span>
      </label>
      <span :id="zeroServerImageHintId" class="ocr-subtle ocr-dropzone-toggle-hint">
        {{ t.capture.zero_server_image_hint }}
      </span>
    </div>

    <p
      v-if="showZeroServerDriverNotice"
      class="ocr-banner ocr-banner-info ocr-dropzone-zero-server-notice"
      role="status"
    >
      {{ t.capture.zero_server_image_browser_notice }}
    </p>

    <!-- Unavailable driver hints (accessible equivalent of option tooltips) -->
    <ul v-if="unavailableDrivers.length > 0" class="ocr-dropzone-hints ocr-subtle">
      <li v-for="opt in unavailableDrivers" :key="`unavail-${opt.key}`">
        <strong>{{ opt.label }}:</strong> {{ opt.unavailable_reason }}
      </li>
    </ul>

    <!-- Drop surface -->
    <div
      class="ocr-dropzone-area"
      :class="{ 'ocr-dropzone-area-active': isDragActive }"
      @dragenter.prevent="onDragEnter"
      @dragover.prevent="onDragOver"
      @dragleave.prevent="onDragLeave"
      @drop.prevent="onDrop"
    >
      <input
        :id="fileInputId"
        ref="fileInputEl"
        type="file"
        class="ocr-sr-only"
        tabindex="-1"
        aria-hidden="true"
        :accept="accept"
        :multiple="multiple"
        :disabled="ocr.isScanning.value"
        @change="onFileInputChange"
      />

      <slot
        :open-picker="openFilePicker"
        :is-scanning="ocr.isScanning.value"
        :files="selectedFiles"
      >
        <svg
          class="ocr-dropzone-icon"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="1.75"
          stroke-linecap="round"
          stroke-linejoin="round"
          aria-hidden="true"
        >
          <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
          <polyline points="17 8 12 3 7 8" />
          <line x1="12" y1="3" x2="12" y2="15" />
        </svg>

        <slot v-if="selectedFiles.length === 0" name="empty">
          <p class="ocr-dropzone-heading">Drop a document here, or choose a file</p>
          <p class="ocr-dropzone-hint ocr-muted">
            PNG, JPEG, WebP, TIFF, HEIC, or PDF{{ multiple ? ' (multiple files supported)' : '' }}
          </p>
        </slot>

        <p v-else class="ocr-dropzone-heading ocr-tabular">
          {{ selectedFiles.length }} {{ selectedFiles.length === 1 ? 'file' : 'files' }} selected
        </p>

        <div class="ocr-dropzone-actions">
          <button
            type="button"
            class="ocr-btn ocr-btn-primary ocr-focus-ring"
            :disabled="ocr.isScanning.value"
            @click="openFilePicker"
          >
            Choose {{ multiple ? 'files' : 'file' }}
          </button>

          <button
            v-if="showQrHandoff"
            type="button"
            class="ocr-btn ocr-focus-ring"
            :disabled="ocr.isScanning.value"
            @click="handleQrHandoff"
          >
            {{ t.capture.qr_handoff }}
          </button>

          <slot name="actions" :open-picker="openFilePicker" :is-scanning="ocr.isScanning.value" />
        </div>
      </slot>
    </div>

    <!-- Selected files list -->
    <ul v-if="selectedFiles.length > 0" class="ocr-dropzone-files">
      <li
        v-for="(file, idx) in selectedFiles"
        :key="`${file.name}-${file.size}-${idx}`"
        class="ocr-panel-muted ocr-dropzone-file-row"
      >
        <span class="ocr-dropzone-file-name">{{ file.name }}</span>
        <span class="ocr-dropzone-file-size ocr-subtle ocr-tabular">{{ formatFileSize(file.size) }}</span>
        <button
          type="button"
          class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
          :disabled="ocr.isScanning.value"
          :aria-label="`Remove ${file.name}`"
          @click="removeFile(idx)"
        >
          Remove
        </button>
      </li>
    </ul>

    <!-- Progress + Cancel -->
    <div
      v-if="ocr.isScanning.value"
      class="ocr-dropzone-progress"
    >
      <div class="ocr-dropzone-progress-header">
        <span class="ocr-dropzone-status-text ocr-tabular">{{ statusText }}</span>
        <button
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          @click="handleCancel"
        >
          {{ t.actions.cancel }}
        </button>
      </div>
      <div
        class="ocr-progress-track"
        role="progressbar"
        :aria-valuenow="progressPercent ?? undefined"
        aria-valuemin="0"
        aria-valuemax="100"
        :aria-label="statusText"
      >
        <div
          class="ocr-progress-bar"
          :class="progressPercent === null || progressPercent === 0 ? 'ocr-progress-indeterminate' : ''"
          :style="progressPercent !== null && progressPercent > 0 ? { width: `${progressPercent}%` } : undefined"
        />
      </div>
    </div>

    <!-- Inline encrypted PDF password prompt -->
    <form
      v-if="ocr.requiresPassword.value"
      class="ocr-banner ocr-severity-warning ocr-dropzone-password"
      @submit.prevent="handleUnlockSubmit"
    >
      <label :for="passwordInputId" class="ocr-label ocr-dropzone-password-label">
        {{ t.errors.pdf_password_required }} Enter password to continue.
      </label>
      <div class="ocr-dropzone-password-row">
        <input
          :id="passwordInputId"
          ref="passwordInputEl"
          v-model="pdfPassword"
          type="password"
          autocomplete="off"
          class="ocr-input ocr-focus-ring"
          placeholder="PDF password"
        />
        <button
          type="submit"
          class="ocr-btn ocr-btn-primary ocr-focus-ring"
          :disabled="pdfPassword.length === 0"
        >
          {{ t.actions.unlock_pdf }}
        </button>
        <button
          type="button"
          class="ocr-btn ocr-focus-ring"
          @click="handleCancel"
        >
          {{ t.actions.cancel }}
        </button>
      </div>
    </form>

    <!-- Error state -->
    <div
      v-if="ocr.status.value === 'failed' && ocr.error.value"
      class="ocr-banner ocr-severity-error ocr-dropzone-error"
      role="alert"
    >
      <span>{{ ocr.error.value }}</span>
      <button
        v-if="selectedFiles.length > 0"
        type="button"
        class="ocr-btn ocr-btn-sm ocr-focus-ring"
        @click="handleRetry"
      >
        {{ t.actions.retry }}
      </button>
    </div>

    <p
      :id="statusLiveId"
      class="ocr-sr-only"
      aria-live="polite"
      aria-atomic="true"
    >
      {{ liveAnnouncementText }}
    </p>
  </section>
</template>

<style scoped>
.ocr-dropzone-shell {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 1rem;
}

.ocr-dropzone-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: 0.75rem;
}

.ocr-dropzone-field {
  min-width: 11rem;
  flex: 1;
}

.ocr-dropzone-label {
  margin-bottom: 0.25rem;
}

.ocr-dropzone-badge-slot {
  display: flex;
  align-items: center;
  min-height: 2rem;
}

.ocr-dropzone-hints {
  margin: 0;
  padding-left: 1.125rem;
  font-size: 0.75rem;
  line-height: 1.125rem;
}

.ocr-dropzone-area {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
  padding: 1.75rem 1rem;
  text-align: center;
  border: 2px dashed var(--ocr-border);
  border-radius: var(--ocr-radius-md);
  background-color: var(--ocr-surface-muted);
  transition: border-color var(--ocr-transition-fast) var(--ocr-ease-standard),
    background-color var(--ocr-transition-fast) var(--ocr-ease-standard);
}

.ocr-dropzone-area-active {
  border-color: var(--ocr-accent);
  background-color: var(--ocr-accent-soft);
}

.ocr-dropzone-icon {
  width: 2rem;
  height: 2rem;
  color: var(--ocr-text-muted);
}

.ocr-dropzone-heading {
  margin: 0;
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-dropzone-hint {
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-dropzone-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 0.5rem;
  margin-top: 0.375rem;
}

.ocr-dropzone-files {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
  list-style: none;
  margin: 0;
  padding: 0;
}

.ocr-dropzone-file-row {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.375rem 0.625rem;
  font-size: 0.8125rem;
}

.ocr-dropzone-file-name {
  min-width: 0;
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;
}

.ocr-dropzone-file-size {
  flex-shrink: 0;
  font-size: 0.75rem;
}

.ocr-dropzone-progress {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.ocr-dropzone-progress-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-dropzone-status-text {
  font-size: 0.8125rem;
  font-weight: 500;
  color: var(--ocr-text);
}

.ocr-dropzone-password {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-dropzone-password-label {
  color: var(--ocr-warning-fg);
  margin: 0;
  font-weight: 600;
}

.ocr-dropzone-password-row {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.ocr-dropzone-password-row .ocr-input {
  flex: 1;
  min-width: 10rem;
}

.ocr-dropzone-error {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-dropzone-privacy-toggle {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.375rem 0.625rem;
  border: 1px solid var(--ocr-control-border);
  border-radius: var(--ocr-radius-sm);
  background-color: var(--ocr-surface-muted);
}

.ocr-dropzone-toggle-label {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  min-height: 1.75rem;
  font-size: 0.8125rem;
  font-weight: 500;
  color: var(--ocr-text);
  cursor: pointer;
}

.ocr-dropzone-checkbox {
  width: 1rem;
  height: 1rem;
  accent-color: var(--ocr-accent);
}

.ocr-dropzone-toggle-hint {
  font-size: 0.75rem;
}

.ocr-dropzone-zero-server-notice {
  margin: 0;
  font-size: 0.8125rem;
}
</style>
