<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3'
import {
  computed,
  nextTick,
  onMounted,
  onUnmounted,
  shallowRef,
  useTemplateRef,
  watch,
} from 'vue'
import {
  LOCALITY_META,
  getDriverLabel,
  getDriverLocality,
  type DataLocality,
  type DemoAiProviderOption,
  type DemoPageProps,
} from '@/types/demo'

interface NavItem {
  id: string
  label: string
  href: string
  tierLabel: string
  summary: string
}

interface TourStep {
  id: string
  title: string
  href: string
  routeLabel: string
  description: string
  highlight: string
}

const THEME_STORAGE_KEY = 'anagnosis-demo-theme'

const NAV_ITEMS: readonly NavItem[] = [
  {
    id: 'quick-scan',
    label: 'Quick scan',
    href: '/quick-scan',
    tierLabel: 'Tier 1',
    summary: 'Zero-DB scans & notes',
  },
  {
    id: 'vault',
    label: 'Vault',
    href: '/vault',
    tierLabel: 'Tier 2',
    summary: 'Templates & redaction',
  },
  {
    id: 'importer',
    label: 'Importer',
    href: '/importer',
    tierLabel: 'Tier 3',
    summary: 'Model mapping & checks',
  },
  {
    id: 'records',
    label: 'Records',
    href: '/records',
    tierLabel: 'Tier 3',
    summary: 'Committed provenance',
  },
  {
    id: 'batch',
    label: 'Batch',
    href: '/batch',
    tierLabel: 'v1.1',
    summary: 'Multi-file review queue',
  },
  {
    id: 'playground',
    label: 'Playground',
    href: '/playground',
    tierLabel: 'v2.0',
    summary: 'Targets & pipeline trace',
  },
  {
    id: 'audit-logs',
    label: 'Audit logs',
    href: '/audit-logs',
    tierLabel: 'Tier 4',
    summary: 'Privacy & AI ledger',
  },
]

const FIRST_TOUR_STEP: TourStep = {
  id: 'data-flow',
  title: 'Live data-flow bar & zero-egress default',
  href: '/quick-scan',
  routeLabel: 'Quick scan',
  description:
    'The top bar traces every hop a document takes: browser runtime, OCR driver locality, local SQLite storage, and optional AI provider. By default, AI stays off so nothing leaves this machine.',
  highlight: 'Switch OCR drivers or enable the sandbox mock AI provider without restarting.',
}

const TOUR_STEPS: readonly TourStep[] = [
  FIRST_TOUR_STEP,
  {
    id: 'quick-scan',
    title: 'Workspace A: Quick scan & synthetic samples',
    href: '/quick-scan',
    routeLabel: 'Quick scan',
    description:
      'Review the curated synthetic sample library generated locally via GD and pure-PHP PDF tooling. Phase 1 connects upload, pre-processing sliders, canvas redaction, and split-view proofreading.',
    highlight: 'Zero database tables are required for Tier 1 ephemeral scanning.',
  },
  {
    id: 'vault',
    title: 'Workspace B: Vault templates & auto-redaction',
    href: '/vault',
    routeLabel: 'Vault',
    description:
      'Build reusable layout templates with normalized coordinates, anchors, and redaction masks. Matching runs deterministically offline using text, layout, and visual hashes.',
    highlight: 'Sensitive values can be masked before any export or optional AI request.',
  },
  {
    id: 'importer',
    title: 'Workspace C: Structured model mapping',
    href: '/importer',
    routeLabel: 'Importer',
    description:
      'Bind OCR spans to typed target fields and scoped relations with two-phase parsing and validation. Hard errors block saves; soft warnings require explicit acknowledgement.',
    highlight: 'Committed records include click-to-verify provenance and undo tokens.',
  },
  {
    id: 'playground',
    title: 'Workspace D: Playground & live capabilities',
    href: '/playground',
    routeLabel: 'Playground',
    description:
      'Inspect runtime drivers, active profiles, and available AI providers side by side. Later phases layer in template match debugging, pipeline stage snapshots, and live target edits.',
    highlight: 'Locality and consent requirements are declarative metadata, never hidden booleans.',
  },
  {
    id: 'audit-logs',
    title: 'Privacy guardrails & append-only audit logs',
    href: '/audit-logs',
    routeLabel: 'Audit logs',
    description:
      'Every audited action, AI request, consent policy hash, and data locality decision records into an append-only ledger so compliance checks can verify egress boundaries.',
    highlight: 'Use Reset demo at any time to restore the clean seeded baseline.',
  },
]

const page = usePage<DemoPageProps>()

const demoState = computed(() => page.props.demoState)
const capabilities = computed(() => page.props.capabilities)
const authUser = computed(() => page.props.auth.user)
const flash = computed(() => page.props.flash)

const isDark = shallowRef(false)
const mobileNavOpen = shallowRef(false)
const tourOpen = shallowRef(false)
const tourStepIndex = shallowRef(0)
const isUpdatingSettings = shallowRef(false)
const isResetting = shallowRef(false)
const actionError = shallowRef<string | null>(null)
const dismissedFlashKey = shallowRef<string | null>(null)

const tourTriggerRef = useTemplateRef<HTMLButtonElement>('tourTrigger')
const tourDialogRef = useTemplateRef<HTMLDivElement>('tourDialog')
const mobileMenuTriggerRef = useTemplateRef<HTMLButtonElement>('mobileMenuTrigger')
const mobileDrawerRef = useTemplateRef<HTMLDivElement>('mobileDrawer')
const mobileCloseRef = useTemplateRef<HTMLButtonElement>('mobileClose')

const currentPath = computed(() => {
  const withoutHash = page.url.split('#')[0] ?? '/'
  const withoutQuery = withoutHash.split('?')[0] ?? '/'
  if (withoutQuery === '/') {
    return '/quick-scan'
  }
  return withoutQuery.endsWith('/') && withoutQuery.length > 1
    ? withoutQuery.slice(0, -1)
    : withoutQuery
})

const driverLocality = computed<DataLocality>(() =>
  getDriverLocality(demoState.value.ocrDriver),
)

const driverLocalityMeta = computed(() => LOCALITY_META[driverLocality.value])

const driverLabel = computed(() => getDriverLabel(demoState.value.ocrDriver))

const activeAiProvider = computed<DemoAiProviderOption | null>(() => {
  const key = demoState.value.aiProvider
  if (key === null) {
    return null
  }
  return demoState.value.availableAiProviders.find((item) => item.key === key) ?? null
})

const aiNodeBadgeClass = computed(() => {
  const active = activeAiProvider.value
  if (active === null) {
    if (demoState.value.aiProvider !== null) {
      return LOCALITY_META.external.badgeClass
    }
    return LOCALITY_META.browser.badgeClass
  }
  return LOCALITY_META[active.locality].badgeClass
})

const aiNodeSummary = computed(() => {
  if (demoState.value.aiProvider === null) {
    return 'Off — Zero Egress'
  }
  return activeAiProvider.value?.label ?? demoState.value.aiProvider
})

const aiNodeLocalityLabel = computed(() => {
  if (activeAiProvider.value === null) {
    return demoState.value.aiProvider === null ? 'No outbound calls' : 'External'
  }
  return LOCALITY_META[activeAiProvider.value.locality].label
})

const aiRequiresConsent = computed(() => activeAiProvider.value?.requiresConsent === true)

const flashKey = computed(() => `${flash.value.success ?? ''}|${flash.value.error ?? ''}`)

const visibleFlash = computed(() => {
  const hasMessage = Boolean(flash.value.success || flash.value.error)
  if (!hasMessage || dismissedFlashKey.value === flashKey.value) {
    return null
  }
  if (flash.value.error) {
    return { kind: 'error' as const, message: flash.value.error }
  }
  if (flash.value.success) {
    return { kind: 'success' as const, message: flash.value.success }
  }
  return null
})

const activeTourStep = computed<TourStep>(() => {
  return TOUR_STEPS[tourStepIndex.value] ?? FIRST_TOUR_STEP
})

const isFirstTourStep = computed(() => tourStepIndex.value <= 0)
const isLastTourStep = computed(() => tourStepIndex.value >= TOUR_STEPS.length - 1)

const themeButtonLabel = computed(() =>
  isDark.value ? 'Switch to light theme' : 'Switch to dark theme',
)

function isNavActive(href: string): boolean {
  return currentPath.value === href
}

function isProviderDisabled(provider: DemoAiProviderOption): boolean {
  if (!provider.available) {
    return true
  }
  return demoState.value.sandboxMode && provider.key !== 'fake'
}

function providerOptionLabel(provider: DemoAiProviderOption): string {
  const suffixParts: string[] = [LOCALITY_META[provider.locality].label]
  if (provider.requiresConsent) {
    suffixParts.push('consent')
  }
  if (demoState.value.sandboxMode && provider.key !== 'fake') {
    suffixParts.push('sandbox locked')
  } else if (!provider.available) {
    suffixParts.push('unavailable')
  }
  return `${provider.label} (${suffixParts.join(', ')})`
}

function extractFirstError(errors: Record<string, string>): string {
  const first = Object.values(errors)[0]
  return first ?? 'Unable to save demo settings. Try again.'
}

function handleDriverChange(event: Event): void {
  const target = event.currentTarget
  if (!(target instanceof HTMLSelectElement)) {
    return
  }
  const nextDriver = target.value
  actionError.value = null
  isUpdatingSettings.value = true

  router.post(
    '/demo/settings',
    { ocr_driver: nextDriver },
    {
      preserveScroll: true,
      preserveState: true,
      onError: (errors) => {
        target.value = demoState.value.ocrDriver
        actionError.value = extractFirstError(errors)
      },
      onFinish: () => {
        isUpdatingSettings.value = false
      },
    },
  )
}

function handleAiProviderChange(event: Event): void {
  const target = event.currentTarget
  if (!(target instanceof HTMLSelectElement)) {
    return
  }
  const rawValue = target.value
  const nextProvider = rawValue === '' ? null : rawValue
  actionError.value = null
  isUpdatingSettings.value = true

  router.post(
    '/demo/settings',
    { ai_provider: nextProvider },
    {
      preserveScroll: true,
      preserveState: true,
      onError: (errors) => {
        target.value = demoState.value.aiProvider ?? ''
        actionError.value = extractFirstError(errors)
      },
      onFinish: () => {
        isUpdatingSettings.value = false
      },
    },
  )
}

function handleResetDemo(): void {
  actionError.value = null
  isResetting.value = true

  router.post(
    '/demo/reset',
    {},
    {
      preserveScroll: true,
      onError: (errors) => {
        actionError.value = extractFirstError(errors)
      },
      onFinish: () => {
        isResetting.value = false
      },
    },
  )
}

function toggleTheme(): void {
  const next = !isDark.value
  isDark.value = next
  document.documentElement.classList.toggle('dark', next)
  try {
    window.localStorage.setItem(THEME_STORAGE_KEY, next ? 'dark' : 'light')
  } catch {
    // Ignore storage access errors in restricted browser contexts.
  }
}

function openMobileNav(): void {
  mobileNavOpen.value = true
}

function closeMobileNav(restoreFocus = false): void {
  mobileNavOpen.value = false
  if (restoreFocus) {
    void nextTick(() => {
      mobileMenuTriggerRef.value?.focus()
    })
  }
}

function openTour(): void {
  tourStepIndex.value = 0
  tourOpen.value = true
}

function closeTour(): void {
  tourOpen.value = false
  void nextTick(() => {
    tourTriggerRef.value?.focus()
  })
}

function prevTourStep(): void {
  if (tourStepIndex.value > 0) {
    tourStepIndex.value -= 1
  }
}

function nextTourStep(): void {
  if (tourStepIndex.value < TOUR_STEPS.length - 1) {
    tourStepIndex.value += 1
  }
}

function visitTourStep(href: string): void {
  tourOpen.value = false
  router.visit(href)
}

function dismissFlash(): void {
  dismissedFlashKey.value = flashKey.value
}

function dismissActionError(): void {
  actionError.value = null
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

function handleKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    if (tourOpen.value) {
      event.preventDefault()
      closeTour()
      return
    }
    if (mobileNavOpen.value) {
      event.preventDefault()
      closeMobileNav(true)
      return
    }
  }

  if (event.key === 'Tab') {
    const activeDialog = tourOpen.value
      ? tourDialogRef.value
      : mobileNavOpen.value
        ? mobileDrawerRef.value
        : null

    if (activeDialog === null) {
      return
    }

    const focusables = getFocusableElements(activeDialog)
    if (focusables.length === 0) {
      return
    }
    const first = focusables[0]
    const last = focusables[focusables.length - 1]
    if (!first || !last) {
      return
    }
    const active = document.activeElement
    if (event.shiftKey && (active === first || active === activeDialog)) {
      event.preventDefault()
      last.focus()
    } else if (!event.shiftKey && active === last) {
      event.preventDefault()
      first.focus()
    }
  }
}

watch(tourOpen, (opened) => {
  if (opened) {
    void nextTick(() => {
      const dialog = tourDialogRef.value
      if (!dialog) {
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
  }
})

watch(mobileNavOpen, (opened) => {
  if (opened) {
    void nextTick(() => {
      mobileCloseRef.value?.focus()
    })
  }
})

let removeNavigateListener: (() => void) | null = null
let removeSuccessListener: (() => void) | null = null

onMounted(() => {
  isDark.value = document.documentElement.classList.contains('dark')
  window.addEventListener('keydown', handleKeydown)
  removeNavigateListener = router.on('navigate', () => {
    mobileNavOpen.value = false
  })
  removeSuccessListener = router.on('success', () => {
    dismissedFlashKey.value = null
  })
})

onUnmounted(() => {
  window.removeEventListener('keydown', handleKeydown)
  removeNavigateListener?.()
  removeSuccessListener?.()
})
</script>

<template>
  <div data-ocr-root class="min-h-screen bg-(--demo-canvas) text-(--ocr-text) flex flex-col lg:flex-row">
    <a href="#main-content" class="demo-skip-link">Skip to main content</a>

    <!-- Desktop Sidebar Rail -->
    <aside
      aria-label="Primary sidebar"
      class="hidden lg:flex lg:w-64 lg:shrink-0 lg:flex-col lg:sticky lg:top-0 lg:h-screen bg-(--demo-rail) border-r border-(--demo-border)"
    >
      <div class="px-5 py-4 border-b border-(--demo-border)">
        <Link
          href="/quick-scan"
          class="ocr-focus-ring inline-flex items-center gap-3 rounded-lg"
        >
          <span
            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-teal-700 text-white dark:bg-teal-500 dark:text-slate-950"
            aria-hidden="true"
          >
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M4 8V5a1 1 0 0 1 1-1h3" />
              <path d="M16 4h3a1 1 0 0 1 1 1v3" />
              <path d="M20 16v3a1 1 0 0 1-1 1h-3" />
              <path d="M8 20H5a1 1 0 0 1-1-1v-3" />
              <path d="M8 12h8" />
              <path d="M9 8.5h6" />
              <path d="M9 15.5h4" />
            </svg>
          </span>
          <span class="flex flex-col leading-tight">
            <span class="text-sm font-semibold tracking-tight text-slate-900 dark:text-slate-50">
              Anagnosis
            </span>
            <span class="text-xs text-slate-600 dark:text-slate-400">
              Local-first OCR demo
            </span>
          </span>
        </Link>
      </div>

      <nav aria-label="Workspaces" class="flex-1 overflow-y-auto px-3 py-4">
        <p class="px-2.5 pb-2 text-xs font-medium text-slate-600 dark:text-slate-400">
          Workspaces
        </p>
        <ul class="flex flex-col gap-1">
          <li v-for="item in NAV_ITEMS" :key="item.id">
            <Link
              :href="item.href"
              :aria-current="isNavActive(item.href) ? 'page' : undefined"
              class="ocr-focus-ring group flex items-start justify-between gap-2 rounded-lg border-l-2 px-2.5 py-2 text-sm transition-colors"
              :class="
                isNavActive(item.href)
                  ? 'border-teal-700 bg-teal-50 text-teal-950 dark:border-teal-400 dark:bg-teal-950/60 dark:text-teal-100'
                  : 'border-transparent text-slate-700 hover:bg-slate-200/60 hover:text-slate-950 dark:text-slate-300 dark:hover:bg-slate-800/70 dark:hover:text-white'
              "
            >
              <span class="flex flex-col">
                <span class="font-medium leading-snug">{{ item.label }}</span>
                <span
                  class="text-xs leading-snug"
                  :class="
                    isNavActive(item.href)
                      ? 'text-teal-800 dark:text-teal-200/85'
                      : 'text-slate-600 dark:text-slate-400'
                  "
                >
                  {{ item.summary }}
                </span>
              </span>
              <span
                class="shrink-0 rounded px-1.5 py-0.5 text-[11px] font-medium tabular-nums"
                :class="
                  isNavActive(item.href)
                    ? 'bg-teal-100 text-teal-900 dark:bg-teal-400/20 dark:text-teal-200'
                    : 'bg-slate-200/80 text-slate-700 dark:bg-slate-800 dark:text-slate-300'
                "
              >
                {{ item.tierLabel }}
              </span>
            </Link>
          </li>
        </ul>
      </nav>

      <div class="border-t border-(--demo-border) px-4 py-3.5 text-xs">
        <dl class="flex flex-col gap-1.5 text-slate-600 dark:text-slate-400">
          <div class="flex items-center justify-between gap-2">
            <dt>Default profile</dt>
            <dd class="font-mono text-[11px] text-slate-900 dark:text-slate-200">
              {{ capabilities.defaultProfile }}
            </dd>
          </div>
          <div class="flex items-center justify-between gap-2">
            <dt>Sample library</dt>
            <dd class="font-medium tabular-nums text-slate-900 dark:text-slate-200">
              {{ demoState.sampleCount }} files
            </dd>
          </div>
          <div class="flex items-center justify-between gap-2">
            <dt>AI routes</dt>
            <dd class="font-medium text-slate-900 dark:text-slate-200">
              {{ capabilities.aiEnabled ? 'Enabled (gated)' : 'Disabled' }}
            </dd>
          </div>
        </dl>

        <div
          v-if="authUser"
          class="mt-3 pt-3 border-t border-(--demo-border) flex flex-col gap-0.5"
        >
          <span class="font-medium text-slate-900 dark:text-slate-100 truncate">
            {{ authUser.name }}
          </span>
          <span class="font-mono text-[11px] text-slate-600 dark:text-slate-400 truncate">
            {{ authUser.email }}
          </span>
        </div>
      </div>
    </aside>

    <!-- Mobile Navigation Drawer -->
    <Teleport to="body">
      <div
        v-if="mobileNavOpen"
        class="fixed inset-0 z-50 lg:hidden"
        role="dialog"
        aria-modal="true"
        aria-label="Workspace navigation"
      >
        <div
          class="fixed inset-0 bg-slate-950/55"
          aria-hidden="true"
          @click="closeMobileNav(true)"
        />
        <div
          id="demo-mobile-drawer"
          ref="mobileDrawer"
          class="fixed inset-y-0 left-0 flex w-72 max-w-[85vw] flex-col bg-(--demo-rail) border-r border-(--demo-border) shadow-xl"
        >
          <div class="flex items-center justify-between px-4 py-3.5 border-b border-(--demo-border)">
            <span class="text-sm font-semibold text-slate-900 dark:text-slate-50">
              Anagnosis demo
            </span>
            <button
              ref="mobileClose"
              type="button"
              aria-label="Close navigation menu"
              class="ocr-focus-ring inline-flex h-8 w-8 items-center justify-center rounded-md border border-(--demo-border) bg-(--demo-surface) text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
              @click="closeMobileNav(true)"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M18 6 6 18" />
                <path d="m6 6 12 12" />
              </svg>
            </button>
          </div>

          <nav aria-label="Mobile workspaces" class="flex-1 overflow-y-auto px-3 py-4">
            <ul class="flex flex-col gap-1">
              <li v-for="item in NAV_ITEMS" :key="item.id">
                <Link
                  :href="item.href"
                  :aria-current="isNavActive(item.href) ? 'page' : undefined"
                  class="ocr-focus-ring flex items-center justify-between gap-2 rounded-lg border-l-2 px-3 py-2.5 text-sm"
                  :class="
                    isNavActive(item.href)
                      ? 'border-teal-700 bg-teal-50 font-medium text-teal-950 dark:border-teal-400 dark:bg-teal-950/60 dark:text-teal-100'
                      : 'border-transparent text-slate-700 hover:bg-slate-200/70 dark:text-slate-300 dark:hover:bg-slate-800'
                  "
                  @click="closeMobileNav(false)"
                >
                  <span>{{ item.label }}</span>
                  <span class="text-xs text-slate-600 dark:text-slate-400">
                    {{ item.tierLabel }}
                  </span>
                </Link>
              </li>
            </ul>
          </nav>
        </div>
      </div>
    </Teleport>

    <!-- Main Column -->
    <div class="flex min-w-0 flex-1 flex-col">
      <!-- Sticky Top Live Data-Flow Bar & Controls -->
      <header
        class="sticky top-0 z-30 border-b border-(--demo-border) bg-(--demo-topbar-bg) backdrop-blur-sm"
      >
        <div class="flex flex-col gap-2.5 px-4 py-2.5 sm:px-6">
          <!-- Row 1: Mobile Menu + Live Data-Flow Path -->
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex min-w-0 flex-wrap items-center gap-2">
              <button
                ref="mobileMenuTrigger"
                type="button"
                class="ocr-focus-ring inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-(--demo-border) bg-(--demo-surface) text-slate-800 hover:bg-slate-100 lg:hidden dark:text-slate-100 dark:hover:bg-slate-800"
                :aria-expanded="mobileNavOpen"
                aria-controls="demo-mobile-drawer"
                aria-label="Open workspace navigation"
                @click="openMobileNav"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="M4 6h16" />
                  <path d="M4 12h16" />
                  <path d="M4 18h16" />
                </svg>
              </button>

              <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">
                Data flow
              </span>

              <ol
                aria-label="Active data-flow pipeline"
                class="flex flex-wrap items-center gap-1.5 text-xs"
              >
                <!-- OCR Driver Node -->
                <li class="inline-flex items-center gap-1.5">
                  <span
                    class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 font-medium"
                    :class="driverLocalityMeta.badgeClass"
                  >
                    <svg
                      v-if="driverLocality === 'browser'"
                      class="h-3.5 w-3.5 shrink-0"
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      stroke-width="2"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      aria-hidden="true"
                    >
                      <rect width="20" height="14" x="2" y="3" rx="2" />
                      <path d="M8 21h8" />
                      <path d="M12 17v4" />
                    </svg>
                    <svg
                      v-else-if="driverLocality === 'self_hosted'"
                      class="h-3.5 w-3.5 shrink-0"
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      stroke-width="2"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      aria-hidden="true"
                    >
                      <rect width="20" height="8" x="2" y="2" rx="2" />
                      <rect width="20" height="8" x="2" y="14" rx="2" />
                      <path d="M6 6h.01" />
                      <path d="M6 18h.01" />
                    </svg>
                    <svg
                      v-else
                      class="h-3.5 w-3.5 shrink-0"
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      stroke-width="2"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      aria-hidden="true"
                    >
                      <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" />
                    </svg>
                    <span>OCR: {{ driverLabel }}</span>
                    <span class="opacity-80 font-normal">({{ driverLocalityMeta.label }})</span>
                  </span>
                </li>

                <li aria-hidden="true" class="text-slate-400 dark:text-slate-500">
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m9 18 6-6-6-6" />
                  </svg>
                </li>

                <!-- Local SQLite Node -->
                <li class="inline-flex items-center">
                  <span class="inline-flex items-center gap-1 rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-1 font-medium text-slate-700 dark:text-slate-200">
                    <svg class="h-3.5 w-3.5 shrink-0 text-slate-500 dark:text-slate-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                      <ellipse cx="12" cy="5" rx="9" ry="3" />
                      <path d="M3 5v14a9 3 0 0 0 18 0V5" />
                      <path d="M3 12a9 3 0 0 0 18 0" />
                    </svg>
                    <span>Local SQLite</span>
                  </span>
                </li>

                <li aria-hidden="true" class="text-slate-400 dark:text-slate-500">
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m9 18 6-6-6-6" />
                  </svg>
                </li>

                <!-- AI Provider Node -->
                <li class="inline-flex flex-wrap items-center gap-1.5">
                  <span
                    class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 font-medium"
                    :class="aiNodeBadgeClass"
                  >
                    <svg
                      v-if="demoState.aiProvider === null"
                      class="h-3.5 w-3.5 shrink-0"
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
                    <svg
                      v-else
                      class="h-3.5 w-3.5 shrink-0"
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      stroke-width="2"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      aria-hidden="true"
                    >
                      <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z" />
                    </svg>
                    <span>AI: {{ aiNodeSummary }}</span>
                    <span
                      v-if="demoState.aiProvider !== null"
                      class="font-normal opacity-85"
                    >
                      ({{ aiNodeLocalityLabel }})
                    </span>
                  </span>

                  <span
                    v-if="aiRequiresConsent"
                    class="ocr-severity-warning inline-flex items-center gap-1 rounded-md px-2 py-0.5 font-semibold"
                  >
                    <svg class="h-3 w-3 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                      <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                      <path d="M12 9v4" />
                      <path d="M12 17h.01" />
                    </svg>
                    <span>Consent required</span>
                  </span>
                </li>
              </ol>
            </div>

            <span
              v-if="demoState.sandboxMode"
              class="inline-flex shrink-0 items-center gap-1.5 rounded-md border border-dashed border-amber-600/70 bg-amber-50 px-2 py-1 text-xs font-medium text-amber-900 dark:border-amber-400/70 dark:bg-amber-950/60 dark:text-amber-200"
            >
              <svg class="h-3.5 w-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect width="18" height="11" x="3" y="11" rx="2" />
                <path d="M7 11V7a5 5 0 0 1 10 0v4" />
              </svg>
              <span>Sandbox mode</span>
            </span>
          </div>

          <!-- Row 2: Compact Controls -->
          <div class="flex flex-wrap items-center gap-2 border-t border-(--demo-border) pt-2">
            <div class="flex items-center gap-1.5">
              <label
                for="demo-ocr-driver"
                class="text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                OCR driver
              </label>
              <select
                id="demo-ocr-driver"
                :value="demoState.ocrDriver"
                :disabled="isUpdatingSettings"
                class="demo-control-input px-2 py-1 text-xs font-medium"
                @change="handleDriverChange"
              >
                <option
                  v-for="driver in demoState.availableOcrDrivers"
                  :key="driver"
                  :value="driver"
                >
                  {{ getDriverLabel(driver) }}
                </option>
              </select>
            </div>

            <div class="flex items-center gap-1.5">
              <label
                for="demo-ai-provider"
                class="text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                AI provider
              </label>
              <select
                id="demo-ai-provider"
                :value="demoState.aiProvider ?? ''"
                :disabled="isUpdatingSettings"
                class="demo-control-input px-2 py-1 text-xs font-medium"
                @change="handleAiProviderChange"
              >
                <option value="">Off — Zero egress</option>
                <option
                  v-for="provider in demoState.availableAiProviders"
                  :key="provider.key"
                  :value="provider.key"
                  :disabled="isProviderDisabled(provider)"
                >
                  {{ providerOptionLabel(provider) }}
                </option>
              </select>
            </div>

            <div class="ml-auto flex flex-wrap items-center gap-2">
              <button
                type="button"
                :aria-pressed="isDark"
                :aria-label="themeButtonLabel"
                :title="themeButtonLabel"
                class="ocr-focus-ring inline-flex h-8 items-center gap-1.5 rounded-lg border border-(--demo-border) bg-(--demo-surface) px-2.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
                @click="toggleTheme"
              >
                <svg
                  v-if="isDark"
                  class="h-3.5 w-3.5"
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="2"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  aria-hidden="true"
                >
                  <circle cx="12" cy="12" r="4" />
                  <path d="M12 2v2" />
                  <path d="M12 20v2" />
                  <path d="m4.93 4.93 1.41 1.41" />
                  <path d="m17.66 17.66 1.41 1.41" />
                  <path d="M2 12h2" />
                  <path d="M20 12h2" />
                  <path d="m6.34 17.66-1.41 1.41" />
                  <path d="m19.07 4.93-1.41 1.41" />
                </svg>
                <svg
                  v-else
                  class="h-3.5 w-3.5"
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="2"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  aria-hidden="true"
                >
                  <path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z" />
                </svg>
                <span>{{ isDark ? 'Light' : 'Dark' }}</span>
              </button>

              <button
                ref="tourTrigger"
                type="button"
                class="ocr-focus-ring inline-flex h-8 items-center gap-1.5 rounded-lg border border-(--demo-border) bg-(--demo-surface) px-2.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
                @click="openTour"
              >
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <circle cx="12" cy="12" r="10" />
                  <polygon points="16.24 7.76 14.12 14.12 7.76 16.24 9.88 9.88 16.24 7.76" />
                </svg>
                <span>Guided tour</span>
              </button>

              <button
                type="button"
                :disabled="isResetting"
                class="ocr-focus-ring inline-flex h-8 items-center gap-1.5 rounded-lg border border-(--demo-border) bg-(--demo-surface) px-2.5 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:opacity-60 disabled:cursor-not-allowed dark:text-slate-100 dark:hover:bg-slate-800"
                @click="handleResetDemo"
              >
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8" />
                  <path d="M3 3v5h5" />
                </svg>
                <span>{{ isResetting ? 'Resetting...' : 'Reset demo' }}</span>
              </button>
            </div>
          </div>
        </div>
      </header>

      <!-- Live Flash & Action Error Banner -->
      <div
        aria-live="polite"
        aria-atomic="true"
        class="px-4 sm:px-6"
        :class="visibleFlash || actionError ? 'pt-4' : ''"
      >
        <div
          v-if="visibleFlash"
          :role="visibleFlash.kind === 'error' ? 'alert' : 'status'"
          class="flex items-center justify-between gap-3 rounded-lg border px-4 py-2.5 text-sm"
          :class="
            visibleFlash.kind === 'error'
              ? 'border-red-300 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200'
              : 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-200'
          "
        >
          <span>{{ visibleFlash.message }}</span>
          <button
            type="button"
            aria-label="Dismiss notification"
            class="ocr-focus-ring rounded px-2 py-0.5 text-xs font-medium underline underline-offset-2"
            @click="dismissFlash"
          >
            Dismiss
          </button>
        </div>

        <div
          v-if="actionError"
          role="alert"
          class="mt-2 flex items-center justify-between gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-2.5 text-sm text-red-900 dark:border-red-800 dark:bg-red-950/60 dark:text-red-200"
        >
          <span>{{ actionError }}</span>
          <button
            type="button"
            aria-label="Dismiss error"
            class="ocr-focus-ring rounded px-2 py-0.5 text-xs font-medium underline underline-offset-2"
            @click="dismissActionError"
          >
            Dismiss
          </button>
        </div>
      </div>

      <!-- Workspace Canvas -->
      <main id="main-content" tabindex="-1" class="flex-1 px-4 py-6 outline-none sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl">
          <slot />
        </div>
      </main>
    </div>

    <!-- Guided 6-Step Tour Modal -->
    <Teleport to="body">
      <div
        v-if="tourOpen"
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
      >
        <div
          class="fixed inset-0 bg-slate-950/60"
          aria-hidden="true"
          @click="closeTour"
        />
        <div
          ref="tourDialog"
          role="dialog"
          aria-modal="true"
          aria-labelledby="demo-tour-title"
          aria-describedby="demo-tour-description"
          tabindex="-1"
          class="relative z-10 w-full max-w-lg rounded-xl border border-(--demo-border) bg-(--demo-surface) p-6 shadow-2xl outline-none"
        >
          <div class="flex items-start justify-between gap-4">
            <div>
              <p class="text-xs font-medium tabular-nums text-teal-800 dark:text-teal-300">
                Step {{ tourStepIndex + 1 }} of {{ TOUR_STEPS.length }}
              </p>
              <h2
                id="demo-tour-title"
                class="mt-1 text-lg font-semibold tracking-tight text-slate-900 dark:text-slate-50"
              >
                {{ activeTourStep.title }}
              </h2>
            </div>
            <button
              type="button"
              aria-label="Close guided tour"
              class="ocr-focus-ring inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md border border-(--demo-border) bg-(--demo-surface-inset) text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
              @click="closeTour"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M18 6 6 18" />
                <path d="m6 6 12 12" />
              </svg>
            </button>
          </div>

          <p
            id="demo-tour-description"
            class="mt-3 text-sm leading-relaxed text-slate-700 dark:text-slate-300"
          >
            {{ activeTourStep.description }}
          </p>

          <p class="mt-3 rounded-lg border border-(--demo-border) bg-(--demo-surface-inset) px-3.5 py-2.5 text-xs leading-relaxed text-slate-700 dark:text-slate-200">
            {{ activeTourStep.highlight }}
          </p>

          <nav
            class="mt-4 flex items-center gap-1.5"
            aria-label="Tour steps"
          >
            <button
              v-for="(step, idx) in TOUR_STEPS"
              :key="step.id"
              type="button"
              :aria-current="idx === tourStepIndex ? 'step' : undefined"
              :aria-label="`Go to step ${idx + 1}: ${step.title}`"
              class="ocr-focus-ring h-2 flex-1 rounded-full transition-colors"
              :class="
                idx === tourStepIndex
                  ? 'bg-teal-700 dark:bg-teal-400'
                  : 'bg-slate-200 hover:bg-slate-300 dark:bg-slate-700 dark:hover:bg-slate-600'
              "
              @click="tourStepIndex = idx"
            />
          </nav>

          <div class="mt-5 flex flex-wrap items-center justify-between gap-2">
            <button
              type="button"
              class="ocr-focus-ring rounded-lg border border-(--demo-border) px-3 py-1.5 text-xs font-medium text-teal-800 hover:bg-teal-50 dark:text-teal-200 dark:hover:bg-teal-950/60"
              @click="visitTourStep(activeTourStep.href)"
            >
              Open {{ activeTourStep.routeLabel }}
            </button>

            <div class="flex items-center gap-2">
              <button
                type="button"
                :disabled="isFirstTourStep"
                class="ocr-focus-ring rounded-lg border border-(--demo-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:opacity-45 disabled:cursor-not-allowed dark:text-slate-100 dark:hover:bg-slate-800"
                @click="prevTourStep"
              >
                Previous
              </button>
              <button
                v-if="!isLastTourStep"
                type="button"
                class="ocr-focus-ring rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
                @click="nextTourStep"
              >
                Next step
              </button>
              <button
                v-else
                type="button"
                class="ocr-focus-ring rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-slate-950 dark:hover:bg-teal-400"
                @click="closeTour"
              >
                Finish tour
              </button>
            </div>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
