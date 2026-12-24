<script setup lang="ts">
import { computed } from 'vue';
import type { DataLocality, PrivacyProfile } from '../types';
import { resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

const {
  privacyProfile = null,
  driverLocality = 'local_server',
  showTooltip = true,
  showConsentHint = true,
  compact = false,
  translations = null,
} = defineProps<{
  privacyProfile?: PrivacyProfile | null;
  driverLocality?: DataLocality;
  showTooltip?: boolean;
  showConsentHint?: boolean;
  compact?: boolean;
  translations?: PartialOcrTranslations | null;
}>();

const t = computed(() => resolveTranslations(translations));

const effectiveLocality = computed<DataLocality>(() => privacyProfile?.locality ?? driverLocality);

const localityClass = computed<string>(() => {
  switch (effectiveLocality.value) {
    case 'browser':
      return 'ocr-locality-browser';
    case 'self_hosted':
      return 'ocr-locality-self-hosted';
    case 'external':
      return 'ocr-locality-external';
    case 'local_server':
    default:
      return 'ocr-locality-local-server';
  }
});

const label = computed<string>(() => {
  switch (effectiveLocality.value) {
    case 'browser':
      return t.value.privacy.browser;
    case 'self_hosted':
      return t.value.privacy.self_hosted;
    case 'external':
      return t.value.privacy.external;
    case 'local_server':
    default:
      return t.value.privacy.local_server;
  }
});

const needsConsent = computed<boolean>(() => privacyProfile?.requires_consent === true);

const tooltipText = computed<string | undefined>(() => {
  if (!showTooltip) {
    return undefined;
  }

  const parts: string[] = [];
  if (effectiveLocality.value === 'browser') {
    parts.push(t.value.privacy.browser_badge);
  } else if (effectiveLocality.value === 'self_hosted') {
    parts.push(t.value.privacy.self_hosted_badge);
  } else if (effectiveLocality.value === 'external') {
    const provider = privacyProfile?.provider_name ?? t.value.privacy.external;
    parts.push(t.value.privacy.external_badge.split(':provider').join(provider));
  } else {
    parts.push(t.value.privacy.offline_badge);
  }

  if (privacyProfile?.provider_name && effectiveLocality.value !== 'external') {
    parts.push(privacyProfile.provider_name);
  }

  if (privacyProfile?.endpoint_region) {
    parts.push(`${t.value.consent.region_label}: ${privacyProfile.endpoint_region}`);
  }

  if (needsConsent.value) {
    parts.push(t.value.privacy.consent_required);
  }

  return parts.join(' — ');
});

const accessibleLabel = computed<string>(() => {
  if (needsConsent.value) {
    return `${label.value} (${t.value.privacy.consent_required})`;
  }

  return label.value;
});
</script>

<template>
  <span
    class="ocr-root ocr-privacy-badge ocr-pill inline-flex items-center gap-1.5 text-xs font-medium"
    :class="[localityClass, compact ? 'ocr-privacy-badge-compact' : '']"
    :title="tooltipText"
    :aria-label="accessibleLabel"
    :data-locality="effectiveLocality"
    :data-requires-consent="needsConsent ? 'true' : 'false'"
    role="status"
  >
    <!-- Browser only: device shield icon -->
    <svg
      v-if="effectiveLocality === 'browser'"
      class="ocr-privacy-icon h-3.5 w-3.5 shrink-0"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      stroke-width="2"
      stroke-linecap="round"
      stroke-linejoin="round"
      aria-hidden="true"
    >
      <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" />
      <path d="m9 12 2 2 4-4" />
    </svg>

    <!-- Local server: lock / server icon -->
    <svg
      v-else-if="effectiveLocality === 'local_server'"
      class="ocr-privacy-icon h-3.5 w-3.5 shrink-0"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      stroke-width="2"
      stroke-linecap="round"
      stroke-linejoin="round"
      aria-hidden="true"
    >
      <rect x="3" y="11" width="18" height="11" rx="2" />
      <path d="M7 11V7a5 5 0 0 1 10 0v4" />
    </svg>

    <!-- Self-hosted AI: private server node icon -->
    <svg
      v-else-if="effectiveLocality === 'self_hosted'"
      class="ocr-privacy-icon h-3.5 w-3.5 shrink-0"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      stroke-width="2"
      stroke-linecap="round"
      stroke-linejoin="round"
      aria-hidden="true"
    >
      <rect x="2" y="3" width="20" height="8" rx="2" />
      <rect x="2" y="13" width="20" height="8" rx="2" />
      <line x1="6" y1="7" x2="6.01" y2="7" />
      <line x1="6" y1="17" x2="6.01" y2="17" />
    </svg>

    <!-- External AI: globe / egress icon -->
    <svg
      v-else
      class="ocr-privacy-icon h-3.5 w-3.5 shrink-0"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      stroke-width="2"
      stroke-linecap="round"
      stroke-linejoin="round"
      aria-hidden="true"
    >
      <circle cx="12" cy="12" r="10" />
      <line x1="2" y1="12" x2="22" y2="12" />
      <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z" />
    </svg>

    <span class="ocr-privacy-label">{{ label }}</span>

    <span
      v-if="showConsentHint && needsConsent && !compact"
      class="ocr-privacy-consent-hint"
    >
      {{ t.privacy.consent_required }}
    </span>
  </span>
</template>

<style scoped>
.ocr-privacy-badge {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  padding: 0.1875rem 0.5625rem;
  border-radius: 9999px;
  font-size: 0.75rem;
  font-weight: 600;
  line-height: 1.125rem;
  letter-spacing: 0.01em;
}

.ocr-privacy-badge-compact {
  padding: 0.125rem 0.4375rem;
  font-size: 0.6875rem;
}

.ocr-privacy-icon {
  width: 0.875rem;
  height: 0.875rem;
  flex-shrink: 0;
}

.ocr-privacy-consent-hint {
  font-weight: 500;
  opacity: 0.9;
  padding-left: 0.375rem;
  border-left: 1px solid currentColor;
}
</style>
