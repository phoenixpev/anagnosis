<script setup lang="ts">
import { computed, shallowRef, useId } from 'vue';
import type {
  DataLocality,
  OcrTemplateData,
  PrivacyProfile,
  TemplateMatchCandidate,
  TemplateMatchResult,
} from '../types';
import { resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';
import OcrPrivacyBadge from './OcrPrivacyBadge.vue';

const {
  match,
  templates = [],
  privacyProfile = null,
  driverLocality = 'local_server',
  translations = null,
} = defineProps<{
  match: TemplateMatchResult | null;
  templates?: readonly OcrTemplateData[];
  privacyProfile?: PrivacyProfile | null;
  driverLocality?: DataLocality;
  translations?: PartialOcrTranslations | null;
}>();

const emit = defineEmits<{
  'change-template': [templateId: string];
  'clear-template': [];
  'update-zone': [];
}>();

const switcherId = useId();
const breakdownId = useId();
const detailsExpanded = shallowRef<boolean>(false);

const t = computed(() => resolveTranslations(translations));

const decision = computed<'auto_applied' | 'suggested' | 'none' | 'manual'>(
  () => match?.decision ?? 'none',
);

const topCandidate = computed<TemplateMatchCandidate | null>(() => {
  if (!match || match.candidates.length === 0) {
    return null;
  }

  if (match.applied_template_id !== null) {
    const matched = match.candidates.find((c) => c.template_id === match.applied_template_id);
    if (matched !== undefined) {
      return matched;
    }
  }

  return match.candidates[0] ?? null;
});

const selectedTemplateId = computed<string>(
  () => match?.applied_template_id ?? '',
);

const formattedShift = computed<string | null>(() => {
  const shift = match?.shift;
  if (shift === null || shift === undefined) {
    return null;
  }

  const fmt = (n: number): string => `${n >= 0 ? '+' : ''}${n.toFixed(3)}`;
  return `dx ${fmt(shift.dx)}, dy ${fmt(shift.dy)}`;
});

const bannerClasses = computed<string>(() => {
  if (decision.value === 'auto_applied' || decision.value === 'manual') {
    return 'ocr-match-banner-applied';
  }

  if (decision.value === 'suggested') {
    return 'ocr-severity-warning';
  }

  return 'ocr-panel-muted';
});

const scorePercent = computed<number>(() => Math.round((match?.score ?? topCandidate.value?.score ?? 0) * 100));

function formatPct(value: number): string {
  return `${Math.round(value * 100)}%`;
}

function onTemplateSelect(event: Event): void {
  const target = event.target;
  if (!(target instanceof HTMLSelectElement)) {
    return;
  }

  const value = target.value;
  if (value === '') {
    emit('clear-template');
    return;
  }

  emit('change-template', value);
}

function applyCandidate(candidate: TemplateMatchCandidate): void {
  emit('change-template', candidate.template_id);
}
</script>

<template>
  <section
    class="ocr-root ocr-banner ocr-match-banner"
    :class="bannerClasses"
    aria-label="Template match status"
    :data-decision="decision"
  >
    <div class="ocr-match-row">
      <div class="ocr-match-lead">
        <!-- Applied icon -->
        <svg
          v-if="decision === 'auto_applied' || decision === 'manual'"
          class="ocr-match-icon"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
          aria-hidden="true"
        >
          <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14" />
          <polyline points="22 4 12 14.01 9 11.01" />
        </svg>

        <!-- Suggested icon -->
        <svg
          v-else-if="decision === 'suggested'"
          class="ocr-match-icon"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
          aria-hidden="true"
        >
          <circle cx="12" cy="12" r="10" />
          <line x1="12" y1="8" x2="12" y2="12" />
          <line x1="12" y1="16" x2="12.01" y2="16" />
        </svg>

        <!-- None icon -->
        <svg
          v-else
          class="ocr-match-icon"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
          aria-hidden="true"
        >
          <rect x="3" y="3" width="18" height="18" rx="2" />
          <line x1="3" y1="9" x2="21" y2="9" />
          <line x1="9" y1="21" x2="9" y2="9" />
        </svg>

        <div class="ocr-match-summary">
          <div class="ocr-match-headline">
            <strong v-if="decision === 'auto_applied'">
              Template auto-applied: {{ match?.applied_template_name ?? 'Untitled' }}
            </strong>
            <strong v-else-if="decision === 'manual'">
              Template applied: {{ match?.applied_template_name ?? 'Untitled' }}
            </strong>
            <strong v-else-if="decision === 'suggested'">
              Suggested template: {{ topCandidate?.name ?? 'Candidate' }}
            </strong>
            <strong v-else>
              No template matched
            </strong>

            <span
              v-if="decision !== 'none'"
              class="ocr-pill ocr-match-score ocr-tabular"
            >
              {{ scorePercent }}% match
            </span>

            <span
              v-if="formattedShift"
              class="ocr-pill ocr-surface-subtle ocr-mono ocr-tabular"
              title="Detected layout translation shift"
            >
              {{ formattedShift }}
            </span>

            <OcrPrivacyBadge
              :privacy-profile="privacyProfile"
              :driver-locality="driverLocality"
              :compact="true"
              :show-consent-hint="false"
              :translations="translations"
            />
          </div>

          <p v-if="decision === 'none'" class="ocr-match-sub ocr-muted">
            Select a template manually or continue mapping without a template.
          </p>
        </div>
      </div>

      <div class="ocr-match-controls">
        <button
          v-if="decision === 'suggested' && topCandidate"
          type="button"
          class="ocr-btn ocr-btn-primary ocr-btn-sm ocr-focus-ring"
          @click="applyCandidate(topCandidate)"
        >
          {{ t.actions.apply }}
        </button>

        <button
          v-if="topCandidate"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          :aria-expanded="detailsExpanded"
          :aria-controls="breakdownId"
          @click="detailsExpanded = !detailsExpanded"
        >
          Score details
        </button>

        <div v-if="templates.length > 0" class="ocr-match-switcher">
          <label :for="switcherId" class="ocr-sr-only">Switch template</label>
          <select
            :id="switcherId"
            class="ocr-select ocr-match-select ocr-focus-ring"
            :value="selectedTemplateId"
            @change="onTemplateSelect"
          >
            <option value="">No template</option>
            <option
              v-for="tpl in templates"
              :key="tpl.id ?? tpl.slug"
              :value="tpl.id ?? tpl.slug"
            >
              {{ tpl.name }}
            </option>
          </select>
        </div>

        <button
          v-if="decision !== 'none'"
          type="button"
          class="ocr-btn ocr-btn-ghost ocr-btn-sm ocr-focus-ring"
          @click="emit('clear-template')"
        >
          {{ t.actions.clear_template }}
        </button>
      </div>
    </div>

    <!-- Expandable score breakdown -->
    <div
      v-if="topCandidate && detailsExpanded"
      :id="breakdownId"
      class="ocr-match-breakdown"
    >
      <dl class="ocr-match-metrics ocr-tabular">
        <div>
          <dt class="ocr-subtle">Text</dt>
          <dd>{{ formatPct(topCandidate.text_score) }}</dd>
        </div>
        <div>
          <dt class="ocr-subtle">Layout</dt>
          <dd>{{ formatPct(topCandidate.layout_score) }}</dd>
        </div>
        <div>
          <dt class="ocr-subtle">Visual</dt>
          <dd>{{ formatPct(topCandidate.visual_score) }}</dd>
        </div>
        <div>
          <dt class="ocr-subtle">Structure</dt>
          <dd>{{ formatPct(topCandidate.structure_score) }}</dd>
        </div>
      </dl>

      <div class="ocr-match-anchors">
        <div v-if="topCandidate.matched_anchors.length > 0" class="ocr-match-anchor-group">
          <span class="ocr-subtle">Matched anchors:</span>
          <span
            v-for="anchor in topCandidate.matched_anchors"
            :key="`m-${anchor}`"
            class="ocr-pill ocr-confidence-high"
          >
            {{ anchor }}
          </span>
        </div>

        <div v-if="topCandidate.failed_anchors.length > 0" class="ocr-match-anchor-group">
          <span class="ocr-subtle">Missing anchors:</span>
          <span
            v-for="anchor in topCandidate.failed_anchors"
            :key="`f-${anchor}`"
            class="ocr-pill ocr-confidence-low"
          >
            {{ anchor }}
          </span>
        </div>

        <p v-if="topCandidate.negative_anchor_triggered" class="ocr-match-neg-flag">
          Negative anchor triggered — match penalized.
        </p>
      </div>

      <div v-if="match && match.candidates.length > 1" class="ocr-match-other">
        <span class="ocr-subtle">Other candidates:</span>
        <button
          v-for="candidate in match.candidates.slice(1, 5)"
          :key="candidate.template_id"
          type="button"
          class="ocr-btn ocr-btn-sm ocr-focus-ring"
          @click="applyCandidate(candidate)"
        >
          {{ candidate.name }} ({{ formatPct(candidate.score) }})
        </button>
      </div>
    </div>
  </section>
</template>

<style scoped>
.ocr-match-banner {
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
}

.ocr-match-banner-applied {
  background-color: var(--ocr-confidence-high-bg);
  color: var(--ocr-confidence-high-fg);
  border: 1px solid var(--ocr-confidence-high-border);
}

.ocr-match-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
}

.ocr-match-lead {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
  min-width: 0;
  flex: 1;
}

.ocr-match-icon {
  width: 1.125rem;
  height: 1.125rem;
  flex-shrink: 0;
  margin-top: 0.125rem;
}

.ocr-match-summary {
  min-width: 0;
}

.ocr-match-headline {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.875rem;
}

.ocr-match-score {
  background-color: var(--ocr-surface);
  color: var(--ocr-text);
  border: 1px solid var(--ocr-border);
}

.ocr-match-sub {
  margin: 0.1875rem 0 0;
  font-size: 0.8125rem;
}

.ocr-match-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-match-switcher {
  min-width: 9rem;
}

.ocr-match-select {
  min-height: 1.75rem;
  padding: 0.1875rem 0.5rem;
  font-size: 0.75rem;
}

.ocr-match-breakdown {
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
  padding-top: 0.625rem;
  border-top: 1px solid var(--ocr-border-subtle);
}

.ocr-match-metrics {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(5.5rem, 1fr));
  gap: 0.5rem;
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-match-metrics dd {
  margin: 0.125rem 0 0;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-match-anchors {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
  font-size: 0.75rem;
}

.ocr-match-anchor-group {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-match-neg-flag {
  margin: 0;
  color: var(--ocr-error-fg);
  font-weight: 600;
}

.ocr-match-other {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
  font-size: 0.75rem;
}
</style>
