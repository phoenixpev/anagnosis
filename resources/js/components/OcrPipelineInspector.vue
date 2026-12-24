<script setup lang="ts">
import { computed, ref, shallowRef, useId, useSlots, watch } from 'vue';
import type { ExecutionTrace, PipelineStageSnapshot } from '../types';
import { formatTranslation, resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';
import OcrPrivacyBadge from './OcrPrivacyBadge.vue';

const {
  trace,
  stageSnapshots = [],
  debugEnabled = false,
  translations = null,
} = defineProps<{
  trace: ExecutionTrace | null | undefined;
  stageSnapshots?: readonly PipelineStageSnapshot[];
  debugEnabled?: boolean;
  translations?: PartialOcrTranslations | null;
}>();

const slots = useSlots();
const titleId = useId();
const expandedStages = ref<string[]>([]);
const announcement = shallowRef<string>('');

const t = computed(() => resolveTranslations(translations));

const hasDebugSlot = computed<boolean>(() => Boolean(slots['debug']));
const isVisible = computed<boolean>(() => debugEnabled === true && Boolean(trace));

watch(
  () => trace,
  () => {
    expandedStages.value = [];
    announcement.value = '';
  },
);

interface WaterfallRow {
  key: string;
  label: string;
  durationMs: number;
  startPct: number;
  widthPct: number;
  sharePct: number;
  status: 'completed' | 'skipped' | 'cached' | 'failed';
  statusLabel: string;
  barClass: string;
}

function sanitizeDuration(raw: number): number {
  if (!Number.isFinite(raw) || raw < 0) {
    return 0;
  }
  return Number(raw.toFixed(2));
}

function formatDuration(ms: number): string {
  if (ms >= 1000) {
    return `${(ms / 1000).toFixed(2)} s`;
  }
  return `${ms.toFixed(ms < 10 && ms % 1 !== 0 ? 1 : 0)} ms`;
}

function isSafePreviewUrl(raw: string | null | undefined): string | null {
  if (!raw) {
    return null;
  }
  const trimmed = raw.trim();
  if (
    trimmed.startsWith('https://') ||
    trimmed.startsWith('http://') ||
    trimmed.startsWith('blob:') ||
    trimmed.startsWith('data:image/') ||
    (trimmed.startsWith('/') && !trimmed.startsWith('//'))
  ) {
    return trimmed;
  }
  return null;
}

function resolveStatusClass(status: WaterfallRow['status']): string {
  switch (status) {
    case 'cached':
      return 'ocr-waterfall-bar-cached';
    case 'skipped':
      return 'ocr-waterfall-bar-skipped';
    case 'failed':
      return 'ocr-waterfall-bar-failed';
    case 'completed':
    default:
      return 'ocr-waterfall-bar-completed';
  }
}

function resolveStatusLabel(status: WaterfallRow['status']): string {
  switch (status) {
    case 'cached':
      return t.value.inspector.status_cached;
    case 'skipped':
      return t.value.inspector.status_skipped;
    case 'failed':
      return t.value.inspector.status_failed;
    case 'completed':
    default:
      return t.value.inspector.status_completed;
  }
}

const snapshotMap = computed<Map<string, PipelineStageSnapshot>>(() => {
  const map = new Map<string, PipelineStageSnapshot>();
  for (const snap of stageSnapshots) {
    map.set(snap.stage, snap);
  }
  return map;
});

const totalDurationMs = computed<number>(() => {
  if (!trace) {
    return 0;
  }
  let sum = 0;
  for (const value of Object.values(trace.stage_timings_ms)) {
    sum += sanitizeDuration(value);
  }
  return Number(sum.toFixed(2));
});

const waterfallRows = computed<WaterfallRow[]>(() => {
  if (!trace) {
    return [];
  }

  const entries = Object.entries(trace.stage_timings_ms);
  const total = totalDurationMs.value;
  let offset = 0;
  const rows: WaterfallRow[] = [];

  for (const [stageKey, rawDuration] of entries) {
    const durationMs = sanitizeDuration(rawDuration);
    const snapshot = snapshotMap.value.get(stageKey);
    const status: WaterfallRow['status'] =
      snapshot?.status ?? (trace.cache_hit && durationMs === 0 ? 'cached' : 'completed');

    const startPct = total > 0 ? Math.min(100, (offset / total) * 100) : 0;
    const rawWidthPct = total > 0 ? (durationMs / total) * 100 : 0;
    const widthPct = durationMs > 0 ? Math.max(2, Math.min(100 - startPct, rawWidthPct)) : 0;
    const sharePct = total > 0 ? Math.round((durationMs / total) * 100) : 0;

    rows.push({
      key: stageKey,
      label: snapshot?.label && snapshot.label.trim().length > 0 ? snapshot.label : stageKey,
      durationMs,
      startPct: Number(startPct.toFixed(2)),
      widthPct: Number(widthPct.toFixed(2)),
      sharePct,
      status,
      statusLabel: resolveStatusLabel(status),
      barClass: resolveStatusClass(status),
    });

    offset += durationMs;
  }

  return rows;
});

interface PreparedSnapshot {
  key: string;
  title: string;
  durationText: string;
  status: WaterfallRow['status'];
  statusLabel: string;
  summary: string | null;
  previewUrl: string | null;
  previewAlt: string;
  metricEntries: Array<{ key: string; value: string }>;
  panelId: string;
}

const preparedSnapshots = computed<PreparedSnapshot[]>(() =>
  stageSnapshots.map((snap, index) => {
    const status: WaterfallRow['status'] = snap.status ?? 'completed';
    const label = snap.label && snap.label.trim().length > 0 ? snap.label : snap.stage;
    const metricEntries =
      snap.metrics !== undefined
        ? Object.entries(snap.metrics).map(([k, v]) => ({
            key: k,
            value: v === null ? '—' : String(v),
          }))
        : [];

    return {
      key: `${snap.stage}-${index}`,
      title: label,
      durationText: formatDuration(sanitizeDuration(snap.duration_ms)),
      status,
      statusLabel: resolveStatusLabel(status),
      summary: snap.summary ?? null,
      previewUrl: isSafePreviewUrl(snap.preview_url),
      previewAlt: formatTranslation(t.value.inspector.snapshot_preview_alt, { stage: label }),
      metricEntries,
      panelId: `${titleId}-snapshot-${index}`,
    };
  }),
);

function isSnapshotExpanded(stageKey: string): boolean {
  return expandedStages.value.includes(stageKey);
}

function toggleSnapshot(stageKey: string, title: string): void {
  if (isSnapshotExpanded(stageKey)) {
    expandedStages.value = expandedStages.value.filter((entry) => entry !== stageKey);
    announcement.value = formatTranslation(t.value.inspector.snapshot_collapsed, { stage: title });
  } else {
    expandedStages.value = [...expandedStages.value, stageKey];
    announcement.value = formatTranslation(t.value.inspector.snapshot_expanded, { stage: title });
  }
}
</script>

<template>
  <section
    v-if="isVisible && trace"
    class="ocr-root ocr-panel ocr-inspector-panel"
    :aria-labelledby="titleId"
  >
    <header class="ocr-inspector-header">
      <div class="ocr-inspector-title-group">
        <h3 :id="titleId" class="ocr-inspector-title">{{ t.inspector.title }}</h3>
        <span class="ocr-pill ocr-severity-warning ocr-inspector-debug-pill">
          {{ t.inspector.debug_only_badge }}
        </span>
      </div>

      <OcrPrivacyBadge
        :driver-locality="trace.data_locality"
        :compact="true"
        :translations="translations"
      />
    </header>

    <!-- Engine / driver / cache / retry metadata -->
    <dl class="ocr-inspector-meta">
      <div class="ocr-panel-muted ocr-inspector-meta-cell">
        <dt class="ocr-inspector-meta-label ocr-subtle">{{ t.inspector.engine_label }}</dt>
        <dd class="ocr-inspector-meta-value ocr-mono">{{ trace.engine }}</dd>
      </div>

      <div class="ocr-panel-muted ocr-inspector-meta-cell">
        <dt class="ocr-inspector-meta-label ocr-subtle">{{ t.inspector.driver_label }}</dt>
        <dd class="ocr-inspector-meta-value ocr-mono">{{ trace.driver }}</dd>
      </div>

      <div class="ocr-panel-muted ocr-inspector-meta-cell">
        <dt class="ocr-inspector-meta-label ocr-subtle">{{ t.inspector.cache_label }}</dt>
        <dd class="ocr-inspector-meta-value">
          <span
            class="ocr-pill"
            :class="trace.cache_hit ? 'ocr-confidence-high' : 'ocr-surface-subtle'"
          >
            {{ trace.cache_hit ? t.inspector.cache_hit : t.inspector.cache_miss }}
          </span>
        </dd>
      </div>

      <div class="ocr-panel-muted ocr-inspector-meta-cell">
        <dt class="ocr-inspector-meta-label ocr-subtle">{{ t.inspector.retries_label }}</dt>
        <dd class="ocr-inspector-meta-value ocr-tabular">{{ trace.retry_count }}</dd>
      </div>

      <div class="ocr-panel-muted ocr-inspector-meta-cell">
        <dt class="ocr-inspector-meta-label ocr-subtle">{{ t.inspector.total_duration }}</dt>
        <dd class="ocr-inspector-meta-value ocr-tabular">{{ formatDuration(totalDurationMs) }}</dd>
      </div>
    </dl>

    <!-- Waterfall stage timings -->
    <div class="ocr-inspector-section">
      <h4 class="ocr-inspector-subtitle">{{ t.inspector.stages_label }}</h4>

      <p v-if="waterfallRows.length === 0" class="ocr-muted ocr-inspector-empty">
        {{ t.inspector.no_stages }}
      </p>

      <ol v-else class="ocr-waterfall-list">
        <li
          v-for="row in waterfallRows"
          :key="row.key"
          class="ocr-waterfall-row"
        >
          <div class="ocr-waterfall-meta">
            <span class="ocr-waterfall-name ocr-mono">{{ row.label }}</span>
            <span class="ocr-pill ocr-surface-subtle ocr-waterfall-status">{{ row.statusLabel }}</span>
            <span class="ocr-waterfall-duration ocr-tabular ocr-subtle">
              {{ formatDuration(row.durationMs) }} ({{ row.sharePct }}%)
            </span>
          </div>

          <div
            class="ocr-waterfall-track"
            role="presentation"
          >
            <div
              class="ocr-waterfall-bar"
              :class="row.barClass"
              :style="{ marginLeft: `${row.startPct}%`, width: `${row.widthPct}%` }"
            />
          </div>
        </li>
      </ol>
    </div>

    <!-- Expandable stage snapshots -->
    <div v-if="preparedSnapshots.length > 0" class="ocr-inspector-section">
      <h4 class="ocr-inspector-subtitle">{{ t.inspector.snapshots_label }}</h4>

      <ul class="ocr-snapshot-list">
        <li
          v-for="snap in preparedSnapshots"
          :key="snap.key"
          class="ocr-snapshot-item"
        >
          <div class="ocr-snapshot-header">
            <div class="ocr-snapshot-title-group">
              <span class="ocr-mono ocr-snapshot-name">{{ snap.title }}</span>
              <span class="ocr-pill ocr-surface-subtle">{{ snap.statusLabel }}</span>
              <span class="ocr-tabular ocr-subtle ocr-snapshot-duration">{{ snap.durationText }}</span>
            </div>

            <button
              type="button"
              class="ocr-btn ocr-btn-sm ocr-focus-ring"
              :aria-expanded="isSnapshotExpanded(snap.key)"
              :aria-controls="isSnapshotExpanded(snap.key) ? snap.panelId : undefined"
              @click="toggleSnapshot(snap.key, snap.title)"
            >
              {{ isSnapshotExpanded(snap.key) ? t.inspector.snapshot_hide : t.inspector.snapshot_toggle }}<span class="ocr-sr-only"> — {{ snap.title }}</span>
            </button>
          </div>

          <div
            v-if="isSnapshotExpanded(snap.key)"
            :id="snap.panelId"
            class="ocr-snapshot-body"
          >
            <p v-if="snap.summary" class="ocr-snapshot-summary ocr-muted">
              {{ snap.summary }}
            </p>

            <dl v-if="snap.metricEntries.length > 0" class="ocr-snapshot-metrics">
              <div
                v-for="metric in snap.metricEntries"
                :key="metric.key"
                class="ocr-snapshot-metric-row"
              >
                <dt class="ocr-subtle ocr-mono">{{ metric.key }}</dt>
                <dd class="ocr-tabular">{{ metric.value }}</dd>
              </div>
            </dl>

            <img
              v-if="snap.previewUrl"
              :src="snap.previewUrl"
              :alt="snap.previewAlt"
              class="ocr-snapshot-preview"
            />
          </div>
        </li>
      </ul>
    </div>

    <div v-if="hasDebugSlot" class="ocr-inspector-slot">
      <slot name="debug" :trace="trace" :stage-snapshots="stageSnapshots" />
    </div>

    <!-- Persistent live region for snapshot toggles -->
    <p class="ocr-sr-only" aria-live="polite" aria-atomic="true">
      {{ announcement }}
    </p>
  </section>
</template>

<style scoped>
.ocr-inspector-panel {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 1rem;
}

.ocr-inspector-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-inspector-title-group {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.ocr-inspector-title {
  margin: 0;
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-inspector-debug-pill {
  font-size: 0.6875rem;
}

.ocr-inspector-meta {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(8.5rem, 1fr));
  gap: 0.5rem;
  margin: 0;
}

.ocr-inspector-meta-cell {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  padding: 0.5rem 0.625rem;
}

.ocr-inspector-meta-label {
  font-size: 0.6875rem;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.03em;
}

.ocr-inspector-meta-value {
  margin: 0;
  font-size: 0.8125rem;
  font-weight: 500;
  color: var(--ocr-text);
}

.ocr-inspector-section {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-inspector-subtitle {
  margin: 0;
  font-size: 0.8125rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-inspector-empty {
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-waterfall-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-waterfall-row {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}

.ocr-waterfall-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
  font-size: 0.75rem;
}

.ocr-waterfall-name {
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-waterfall-status {
  font-size: 0.6875rem;
}

.ocr-waterfall-duration {
  margin-left: auto;
}

.ocr-waterfall-track {
  width: 100%;
  height: 0.75rem;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid var(--ocr-control-border);
  background-color: var(--ocr-waterfall-track);
  overflow: hidden;
}

.ocr-waterfall-bar {
  height: 100%;
  border-radius: 0.125rem;
  transition: width var(--ocr-transition-fast) var(--ocr-ease-standard);
}

.ocr-waterfall-bar-completed {
  background-color: var(--ocr-waterfall-bar);
  border-right: 2px solid var(--ocr-waterfall-bar-border);
}

.ocr-waterfall-bar-cached {
  background-color: var(--ocr-waterfall-bar-cached);
  background-image: repeating-linear-gradient(
    -45deg,
    transparent,
    transparent 4px,
    rgba(255, 255, 255, 0.28) 4px,
    rgba(255, 255, 255, 0.28) 6px
  );
  border-right: 2px solid var(--ocr-waterfall-bar-cached-border);
}

.ocr-waterfall-bar-skipped {
  background-color: var(--ocr-waterfall-bar-skipped);
  background-image: repeating-linear-gradient(
    90deg,
    transparent,
    transparent 4px,
    rgba(255, 255, 255, 0.35) 4px,
    rgba(255, 255, 255, 0.35) 6px
  );
}

.ocr-waterfall-bar-failed {
  background-color: var(--ocr-waterfall-bar-failed);
  background-image: repeating-linear-gradient(
    45deg,
    transparent,
    transparent 3px,
    rgba(255, 255, 255, 0.3) 3px,
    rgba(255, 255, 255, 0.3) 6px
  );
}

.ocr-snapshot-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ocr-snapshot-item {
  border: 1px solid var(--ocr-control-border);
  border-radius: var(--ocr-radius-sm);
  background-color: var(--ocr-surface-muted);
  padding: 0.5rem 0.625rem;
}

.ocr-snapshot-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-snapshot-title-group {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
}

.ocr-snapshot-name {
  font-size: 0.8125rem;
  font-weight: 600;
  color: var(--ocr-text);
}

.ocr-snapshot-duration {
  font-size: 0.75rem;
}

.ocr-snapshot-body {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin-top: 0.5rem;
  padding-top: 0.5rem;
  border-top: 1px solid var(--ocr-border-subtle);
}

.ocr-snapshot-summary {
  margin: 0;
  font-size: 0.8125rem;
}

.ocr-snapshot-metrics {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr));
  gap: 0.25rem 0.75rem;
  margin: 0;
  font-size: 0.75rem;
}

.ocr-snapshot-metric-row {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 0.5rem;
}

.ocr-snapshot-preview {
  max-width: 100%;
  max-height: 12rem;
  object-fit: contain;
  border-radius: var(--ocr-radius-sm);
  border: 1px solid var(--ocr-control-border);
  background-color: var(--ocr-surface);
}

.ocr-inspector-slot {
  padding-top: 0.5rem;
  border-top: 1px solid var(--ocr-border-subtle);
}
</style>
