<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { computed, nextTick, onBeforeUnmount, shallowRef, useTemplateRef, watch } from 'vue'

interface TourStep {
  id: string
  title: string
  category: string
  href: string
  linkLabel: string
  description: string
  keyPoint: string
  secondaryHref?: string
  secondaryLabel?: string
}

const FIRST_STEP: TourStep = {
  id: 'local-first-ocr',
  title: 'Local-first OCR',
  category: 'Tier 1 — Zero database tables',
  href: '/quick-scan',
  linkLabel: 'Open Quick scan',
  description:
    'Documents stay on your device or local server by default. Pick any synthetic sample or drop your own image or PDF to inspect extracted words, bounding boxes, and confidence scores without an API key.',
  keyPoint:
    'Switch between Fixture, Browser WASM, PDF native, and server Tesseract drivers from the top bar at any time.',
}

const TOUR_STEPS: readonly TourStep[] = [
  FIRST_STEP,
  {
    id: 'preprocess-redact',
    title: 'Pre-process & redact',
    category: 'Tier 1 — Client canvas safety',
    href: '/quick-scan',
    linkLabel: 'Try canvas tools',
    description:
      'Straighten tilted captures with four-point dewarp handles, compare before and after profiles with the curtain slider, and brush redaction masks that flatten pixels before exporting or sharing.',
    keyPoint:
      'Redaction runs before any optional AI call so sensitive text never leaves the browser or server.',
  },
  {
    id: 'ai-consent',
    title: 'Opt-in AI & consent modal',
    category: 'Tier 4 — Explicit egress gate',
    href: '/quick-scan',
    linkLabel: 'Open AI assist',
    description:
      'AI assistance stays completely unmounted while the provider is off. Enabling the sandbox mock provider reveals the assist panel, where outbound calls are blocked behind a consent dialog and server-side SHA-256 policy hash check.',
    keyPoint:
      'Inspect exact outbound bytes, detected PII warnings, and optional pseudonymization before confirming.',
  },
  {
    id: 'templates-automatch',
    title: 'Saved templates & offline auto-match',
    category: 'Tier 2 — Deterministic reuse',
    href: '/vault',
    linkLabel: 'Open Vault',
    description:
      'Draw normalized [0.0–1.0] anchor, field, and redaction zones once. Future documents match locally using anchor text, layout geometry, and visual hashing with shift compensation and zero AI cost.',
    keyPoint:
      'Export and import portable JSON Template Packs without embedding raw images or executable code.',
  },
  {
    id: 'model-mapping',
    title: 'Model mapping & validation',
    category: 'Tier 3 — Backend authority',
    href: '/importer',
    linkLabel: 'Open Importer',
    description:
      'Click OCR words to bind fields, search scoped relations, and run two-phase parsing and validation. Hard errors such as invalid dates block commits while soft warnings like math mismatches require explicit acknowledgement.',
    keyPoint:
      'Transactional saves return an immediate undo token and record field-level provenance coordinates.',
  },
  {
    id: 'provenance-audit',
    title: 'Provenance & audit logs',
    category: 'Tier 3 & Tier 4 — Verification',
    href: '/audit-logs',
    linkLabel: 'Open Audit logs',
    secondaryHref: '/records',
    secondaryLabel: 'View Records',
    description:
      'Verify every saved invoice field back to its exact highlighted rectangle in Records, and inspect every recorded action, locality badge, consent timestamp, token count, and SHA-256 file hash in Audit logs.',
    keyPoint:
      'Use Reset demo in the header whenever you want to restore the clean seeded baseline.',
  },
]

const { open, triggerEl = null } = defineProps<{
  open: boolean
  triggerEl?: HTMLElement | null
}>()

const emit = defineEmits<{
  close: []
}>()

const dialogRef = useTemplateRef<HTMLDivElement>('dialogEl')
const stepIndex = shallowRef(0)
const stepAnnouncement = shallowRef('')
const stepButtonRefs = new Map<number, HTMLButtonElement>()

let previousBodyOverflow: string | null = null
let listenersAttached = false

const activeStep = computed<TourStep>(() => TOUR_STEPS[stepIndex.value] ?? FIRST_STEP)
const isFirstStep = computed(() => stepIndex.value <= 0)
const isLastStep = computed(() => stepIndex.value >= TOUR_STEPS.length - 1)

function shortStepTitle(step: TourStep): string {
  return step.title.split(' ')[0] ?? step.title
}

function setStepButtonRef(index: number, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    stepButtonRefs.set(index, el)
  } else {
    stepButtonRefs.delete(index)
  }
}

function focusActiveStepButton(): void {
  void nextTick(() => {
    stepButtonRefs.get(stepIndex.value)?.focus()
  })
}

function getFocusableElements(container: HTMLElement): HTMLElement[] {
  const selector = [
    'a[href]',
    'button:not([disabled])',
    'select:not([disabled])',
    'input:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
  ].join(',')

  return Array.from(container.querySelectorAll<HTMLElement>(selector)).filter(
    (element) => element.offsetParent !== null,
  )
}

function restoreBodyScroll(): void {
  if (typeof document !== 'undefined' && previousBodyOverflow !== null) {
    document.body.style.overflow = previousBodyOverflow
    previousBodyOverflow = null
  }
}

function detachListeners(): void {
  if (typeof document !== 'undefined' && listenersAttached) {
    document.removeEventListener('keydown', handleKeydown, true)
    listenersAttached = false
  }
  restoreBodyScroll()
}

function closeTour(restoreFocus = true): void {
  detachListeners()
  emit('close')
  if (restoreFocus && triggerEl !== null) {
    void nextTick(() => {
      triggerEl.focus()
    })
  }
}

function prevStep(): void {
  if (stepIndex.value > 0) {
    stepIndex.value -= 1
  }
}

function nextStep(): void {
  if (stepIndex.value < TOUR_STEPS.length - 1) {
    stepIndex.value += 1
  }
}

function goToStep(index: number): void {
  if (index >= 0 && index < TOUR_STEPS.length) {
    stepIndex.value = index
  }
}

function handleNavigateClick(): void {
  closeTour(false)
}

function handleKeydown(event: KeyboardEvent): void {
  if (!open) {
    return
  }

  if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation()
    closeTour(true)
    return
  }

  if (event.key === 'ArrowRight' && !isLastStep.value) {
    const active = document.activeElement
    if (active instanceof HTMLButtonElement && active.closest('[data-tour-steps]') !== null) {
      event.preventDefault()
      nextStep()
      focusActiveStepButton()
      return
    }
  }

  if (event.key === 'ArrowLeft' && !isFirstStep.value) {
    const active = document.activeElement
    if (active instanceof HTMLButtonElement && active.closest('[data-tour-steps]') !== null) {
      event.preventDefault()
      prevStep()
      focusActiveStepButton()
      return
    }
  }

  if (event.key === 'Tab') {
    const dialog = dialogRef.value
    if (dialog === null) {
      return
    }

    const focusables = getFocusableElements(dialog)
    if (focusables.length === 0) {
      event.preventDefault()
      dialog.focus()
      return
    }

    const first = focusables[0]
    const last = focusables[focusables.length - 1]
    if (!first || !last) {
      return
    }

    const active = document.activeElement
    if (event.shiftKey) {
      if (active === first || active === dialog || !(active instanceof Node) || !dialog.contains(active)) {
        event.preventDefault()
        last.focus()
      }
      return
    }

    if (active === last || !(active instanceof Node) || !dialog.contains(active)) {
      event.preventDefault()
      first.focus()
    }
  }
}

watch(stepIndex, (idx) => {
  if (!open) {
    return
  }
  const step = TOUR_STEPS[idx] ?? FIRST_STEP
  stepAnnouncement.value = `Step ${idx + 1} of ${TOUR_STEPS.length}: ${step.title}`
})

watch(
  () => open,
  (isOpen) => {
    if (typeof document === 'undefined') {
      return
    }

    if (isOpen) {
      stepIndex.value = 0
      stepAnnouncement.value = ''
      if (previousBodyOverflow === null) {
        previousBodyOverflow = document.body.style.overflow
        document.body.style.overflow = 'hidden'
      }
      if (!listenersAttached) {
        document.addEventListener('keydown', handleKeydown, true)
        listenersAttached = true
      }
      void nextTick(() => {
        const dialog = dialogRef.value
        if (dialog === null) {
          return
        }
        const focusables = getFocusableElements(dialog)
        const first = focusables[0]
        if (first) {
          first.focus()
        } else {
          dialog.focus()
        }
      })
    } else {
      stepAnnouncement.value = ''
      detachListeners()
    }
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  stepButtonRefs.clear()
  detachListeners()
})
</script>

<template>
  <Teleport to="body">
    <div
      v-if="open"
      class="fixed inset-0 z-50 flex items-center justify-center p-4"
    >
      <div
        class="fixed inset-0 bg-slate-950/60 backdrop-blur-[1px]"
        aria-hidden="true"
        @click="closeTour(true)"
      />

      <div
        ref="dialogEl"
        role="dialog"
        aria-modal="true"
        aria-labelledby="demo-guided-tour-title"
        aria-describedby="demo-guided-tour-description"
        tabindex="-1"
        class="relative z-10 w-full max-w-xl max-h-[calc(100dvh-2rem)] overflow-y-auto overscroll-contain rounded-xl border border-(--demo-border) bg-(--demo-surface) p-6 shadow-2xl outline-none"
      >
        <p class="sr-only" aria-live="polite" aria-atomic="true">
          {{ stepAnnouncement }}
        </p>

        <div class="flex items-start justify-between gap-4">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2 text-xs">
              <span class="font-semibold tabular-nums text-teal-800 dark:text-teal-300">
                Step {{ stepIndex + 1 }} of {{ TOUR_STEPS.length }}
              </span>
              <span class="rounded border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 font-medium text-slate-700 dark:text-slate-300">
                {{ activeStep.category }}
              </span>
            </div>
            <h2
              id="demo-guided-tour-title"
              class="mt-2 text-lg font-semibold tracking-tight text-slate-900 dark:text-slate-50"
            >
              {{ activeStep.title }}
            </h2>
          </div>

          <button
            type="button"
            aria-label="Close guided tour"
            class="ocr-focus-ring inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md border border-(--demo-control-border) bg-(--demo-surface-inset) text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
            @click="closeTour(true)"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M18 6 6 18" />
              <path d="m6 6 12 12" />
            </svg>
          </button>
        </div>

        <p
          id="demo-guided-tour-description"
          class="mt-3 text-sm leading-relaxed text-slate-700 dark:text-slate-300"
        >
          {{ activeStep.description }}
        </p>

        <p class="mt-3 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-3.5 py-2.5 text-xs leading-relaxed text-slate-700 dark:text-slate-200">
          {{ activeStep.keyPoint }}
        </p>

        <!-- Stepper list -->
        <nav
          data-tour-steps
          class="mt-5 grid grid-cols-3 gap-1.5 sm:grid-cols-6"
          aria-label="Guided tour steps"
        >
          <button
            v-for="(step, idx) in TOUR_STEPS"
            :key="step.id"
            :ref="(el) => setStepButtonRef(idx, el)"
            type="button"
            :aria-current="idx === stepIndex ? 'step' : undefined"
            :aria-label="`${idx + 1}. ${step.title}`"
            :title="`${idx + 1}. ${step.title}`"
            class="ocr-focus-ring flex flex-col gap-1 rounded-md px-1.5 py-1.5 text-left transition-colors"
            :class="
              idx === stepIndex
                ? 'bg-teal-50 text-teal-900 dark:bg-teal-950/70 dark:text-teal-200'
                : 'text-slate-600 hover:bg-slate-100 dark:text-slate-400 dark:hover:bg-slate-800/80'
            "
            @click="goToStep(idx)"
          >
            <span
              class="h-1.5 w-full rounded-full"
              :class="
                idx === stepIndex
                  ? 'bg-teal-700 dark:bg-teal-400'
                  : idx < stepIndex
                    ? 'bg-teal-700/45 dark:bg-teal-400/45'
                    : 'bg-slate-200 dark:bg-slate-700'
              "
            />
            <span class="truncate text-[11px] font-medium tabular-nums">
              {{ idx + 1 }}. {{ shortStepTitle(step) }}
            </span>
          </button>
        </nav>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-2 border-t border-(--demo-border) pt-4">
          <div class="flex flex-wrap items-center gap-2">
            <Link
              :href="activeStep.href"
              class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-teal-800 hover:bg-teal-50 dark:text-teal-200 dark:hover:bg-teal-950/60"
              @click="handleNavigateClick"
            >
              {{ activeStep.linkLabel }}
            </Link>
            <Link
              v-if="activeStep.secondaryHref && activeStep.secondaryLabel"
              :href="activeStep.secondaryHref"
              class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
              @click="handleNavigateClick"
            >
              {{ activeStep.secondaryLabel }}
            </Link>
          </div>

          <div class="flex items-center gap-2">
            <button
              type="button"
              :disabled="isFirstStep"
              class="ocr-focus-ring rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-45 dark:text-slate-100 dark:hover:bg-slate-800"
              @click="prevStep"
            >
              Previous
            </button>
            <button
              v-if="!isLastStep"
              type="button"
              class="ocr-focus-ring rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
              @click="nextStep"
            >
              Next step
            </button>
            <button
              v-else
              type="button"
              class="ocr-focus-ring rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
              @click="closeTour(true)"
            >
              Finish tour
            </button>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>
