<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3'
import { OcrCommandPalette, OcrPrivacyBadge } from '@phoenixpev/anagnosis/components'
import type { OcrCommandItem, PrivacyProfile } from '@phoenixpev/anagnosis'
import {
  computed,
  nextTick,
  onMounted,
  onUnmounted,
  shallowRef,
  useTemplateRef,
  watch,
} from 'vue'
import GuidedTour from '@/Components/GuidedTour.vue'
import {
  getDriverLabel,
  getDriverLocality,
  LOCALITY_META,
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

const THEME_STORAGE_KEY = 'anagnosis-demo-theme'

const NAV_ITEMS: readonly NavItem[] = [
  {
    id: 'simple',
    label: 'Simple flow',
    href: '/simple',
    tierLabel: 'Start',
    summary: '3-step upload & map',
  },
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

const page = usePage<DemoPageProps>()

const demoState = computed(() => page.props.demoState)
const capabilities = computed(() => page.props.capabilities)
const authUser = computed(() => page.props.auth.user)
const flash = computed(() => page.props.flash)

const isDark = shallowRef(false)
const mobileNavOpen = shallowRef(false)
const tourOpen = shallowRef(false)
const paletteOpen = shallowRef(false)
const pendingTourOpen = shallowRef(false)
const pendingPaletteOpen = shallowRef(false)
const isUpdatingSettings = shallowRef(false)
const confirmingReset = shallowRef(false)
const isResetting = shallowRef(false)
const actionError = shallowRef<string | null>(null)
const dismissedFlashKey = shallowRef<string | null>(null)

const tourTriggerRef = useTemplateRef<HTMLButtonElement>('tourTrigger')
const mobileMenuTriggerRef = useTemplateRef<HTMLButtonElement>('mobileMenuTrigger')
const mobileDrawerRef = useTemplateRef<HTMLDivElement>('mobileDrawer')
const mobileCloseRef = useTemplateRef<HTMLButtonElement>('mobileClose')
const resetContainerRef = useTemplateRef<HTMLDivElement>('resetContainer')
const resetTriggerRef = useTemplateRef<HTMLButtonElement>('resetTrigger')
const resetConfirmRef = useTemplateRef<HTMLButtonElement>('resetConfirm')

let previousBodyOverflow: string | null = null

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

const driverLabel = computed(() => getDriverLabel(demoState.value.ocrDriver))

const activeAiProvider = computed<DemoAiProviderOption | null>(() => {
  const key = demoState.value.aiProvider
  if (key === null) {
    return null
  }
  return demoState.value.availableAiProviders.find((item) => item.key === key) ?? null
})

const activeDriverPrivacyProfile = computed<PrivacyProfile>(() => ({
  provider_name: driverLabel.value,
  locality: driverLocality.value,
  requires_consent: false,
  endpoint_region: driverLocality.value === 'browser' ? 'In-browser' : 'Local server',
  privacy_policy_url: null,
}))

const activeAiPrivacyProfile = computed<PrivacyProfile | null>(() => {
  const active = activeAiProvider.value
  if (active === null) {
    return null
  }
  return {
    provider_name: active.label,
    locality: active.locality,
    requires_consent: active.requiresConsent,
    endpoint_region: active.key === 'fake' ? 'Local Mock Sandbox' : null,
    privacy_policy_url: null,
  }
})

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

const themeButtonClasses = computed(() =>
  isDark.value
    ? 'border-teal-700 bg-teal-50 text-teal-950 hover:bg-teal-100 dark:border-teal-400 dark:bg-teal-950/70 dark:text-teal-100 dark:hover:bg-teal-900/70'
    : 'border-(--demo-control-border) bg-(--demo-surface) text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800',
)

const COMMAND_ROUTES: Readonly<Record<string, string>> = {
  'nav-quick-scan': '/',
  'nav-vault': '/vault',
  'nav-importer': '/importer',
  'nav-records': '/records',
  'nav-batch': '/batch',
  'nav-playground': '/playground',
  'nav-audit-logs': '/audit-logs',
}

const commandItems = computed<OcrCommandItem[]>(() => [
  {
    id: 'nav-quick-scan',
    label: 'Go to Quick scan',
    description: 'Zero-DB scans & notes (/)',
    category: 'Navigation',
    keywords: ['home', 'quick', 'scan', 'receipt', '/'],
  },
  {
    id: 'nav-vault',
    label: 'Go to Vault',
    description: 'Templates, packs & redaction (/vault)',
    category: 'Navigation',
    keywords: ['vault', 'templates', 'redaction', 'pdf'],
  },
  {
    id: 'nav-importer',
    label: 'Go to Importer',
    description: 'Model mapping, triage & checks (/importer)',
    category: 'Navigation',
    keywords: ['importer', 'invoice', 'mapper', 'triage'],
  },
  {
    id: 'nav-records',
    label: 'Go to Records',
    description: 'Committed provenance (/records)',
    category: 'Navigation',
    keywords: ['records', 'invoices', 'provenance'],
  },
  {
    id: 'nav-batch',
    label: 'Go to Batch',
    description: 'Multi-file review queue (/batch)',
    category: 'Navigation',
    keywords: ['batch', 'queue', 'inbox', 'review'],
  },
  {
    id: 'nav-playground',
    label: 'Go to Playground',
    description: 'Template match debugger & capabilities (/playground)',
    category: 'Navigation',
    keywords: ['playground', 'debugger', 'match', 'pipeline'],
  },
  {
    id: 'nav-audit-logs',
    label: 'Go to Audit logs',
    description: 'Privacy & AI ledger (/audit-logs)',
    category: 'Navigation',
    keywords: ['audit', 'logs', 'privacy', 'ledger'],
  },
  {
    id: 'action-toggle-theme',
    label: isDark.value ? 'Switch to light theme' : 'Switch to dark theme',
    description: 'Toggle light and dark color scheme',
    category: 'Appearance',
    keywords: ['theme', 'dark', 'light', 'mode'],
  },
  {
    id: 'action-open-tour',
    label: 'Open guided tour',
    description: 'Step through local-first OCR workflows',
    category: 'Help',
    keywords: ['tour', 'guide', 'walkthrough', 'help'],
  },
])

function isBlockedByAnotherModal(): boolean {
  if (tourOpen.value) {
    return true
  }
  if (typeof document === 'undefined') {
    return false
  }
  const dialogs = document.querySelectorAll('[aria-modal="true"]')
  for (const dialog of dialogs) {
    if (mobileDrawerRef.value !== null && dialog.contains(mobileDrawerRef.value)) {
      continue
    }
    if (dialog.closest('.ocr-cmd-backdrop') !== null) {
      continue
    }
    return true
  }
  return false
}

function openCommandPalette(): void {
  if (isBlockedByAnotherModal()) {
    return
  }
  if (mobileNavOpen.value) {
    pendingPaletteOpen.value = true
    closeMobileNav(false)
    return
  }
  paletteOpen.value = true
}

function handlePaletteOpenChange(nextOpen: boolean): void {
  if (!nextOpen) {
    paletteOpen.value = false
    return
  }
  openCommandPalette()
}

function handlePaletteShortcutGuard(event: KeyboardEvent): void {
  if (
    (event.metaKey || event.ctrlKey) &&
    !event.altKey &&
    event.key.toLowerCase() === 'k' &&
    !paletteOpen.value &&
    isBlockedByAnotherModal()
  ) {
    event.preventDefault()
    event.stopPropagation()
  }
}

function handlePaletteClose(): void {
  paletteOpen.value = false
  if (pendingTourOpen.value) {
    pendingTourOpen.value = false
    void nextTick(() => {
      tourOpen.value = true
    })
  }
}

function handleCommandExecute(commandId: string): void {
  const targetRoute = COMMAND_ROUTES[commandId]
  if (targetRoute !== undefined) {
    pendingTourOpen.value = false
    router.visit(targetRoute)
    return
  }

  if (commandId === 'action-toggle-theme') {
    toggleTheme()
    return
  }

  if (commandId === 'action-open-tour') {
    // Wait until the command palette closes and restores focus before opening the tour modal.
    pendingTourOpen.value = true
  }
}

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

function requestResetConfirmation(): void {
  confirmingReset.value = true
  void nextTick(() => {
    resetConfirmRef.value?.focus()
  })
}

function cancelResetConfirmation(restoreFocus = false): void {
  confirmingReset.value = false
  if (restoreFocus) {
    void nextTick(() => {
      resetTriggerRef.value?.focus()
    })
  }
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
        confirmingReset.value = false
        void nextTick(() => {
          resetTriggerRef.value?.focus()
        })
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
  tourOpen.value = true
}

function handleTourClose(): void {
  tourOpen.value = false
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

function lockMobileBodyScroll(): void {
  if (typeof document !== 'undefined' && previousBodyOverflow === null) {
    previousBodyOverflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'
  }
}

function restoreMobileBodyScroll(): void {
  if (typeof document !== 'undefined' && previousBodyOverflow !== null) {
    document.body.style.overflow = previousBodyOverflow
    previousBodyOverflow = null
  }
}

function handleKeydown(event: KeyboardEvent): void {
  if (tourOpen.value || paletteOpen.value) {
    return
  }

  if (!mobileNavOpen.value) {
    if (
      event.key === 'Escape' &&
      !event.defaultPrevented &&
      confirmingReset.value &&
      resetContainerRef.value?.contains(document.activeElement)
    ) {
      event.preventDefault()
      cancelResetConfirmation(true)
    }
    return
  }

  if (event.key === 'Escape') {
    event.preventDefault()
    closeMobileNav(true)
    return
  }

  if (event.key === 'Tab') {
    const activeDialog = mobileDrawerRef.value
    if (activeDialog === null) {
      return
    }

    const focusables = getFocusableElements(activeDialog)
    if (focusables.length === 0) {
      event.preventDefault()
      activeDialog.focus()
      return
    }
    const first = focusables[0]
    const last = focusables[focusables.length - 1]
    if (!first || !last) {
      return
    }
    const active = document.activeElement
    const isOutside = !(active instanceof Node) || !activeDialog.contains(active)
    if (event.shiftKey) {
      if (active === first || active === activeDialog || isOutside) {
        event.preventDefault()
        last.focus()
      }
      return
    }
    if (active === last || isOutside) {
      event.preventDefault()
      first.focus()
    }
  }
}

watch(mobileNavOpen, (opened) => {
  if (opened) {
    lockMobileBodyScroll()
    void nextTick(() => {
      if (mobileCloseRef.value) {
        mobileCloseRef.value.focus()
      } else {
        mobileDrawerRef.value?.focus()
      }
    })
  } else {
    restoreMobileBodyScroll()
    if (pendingPaletteOpen.value) {
      pendingPaletteOpen.value = false
      void nextTick(() => {
        if (!mobileNavOpen.value && !isBlockedByAnotherModal()) {
          mobileMenuTriggerRef.value?.focus()
          paletteOpen.value = true
        }
      })
    }
  }
})

let removeNavigateListener: (() => void) | null = null
let removeSuccessListener: (() => void) | null = null
let desktopMediaQuery: MediaQueryList | null = null

function handleDesktopMediaChange(event: MediaQueryListEvent): void {
  if (event.matches && mobileNavOpen.value) {
    closeMobileNav(false)
  }
}

onMounted(() => {
  isDark.value = document.documentElement.classList.contains('dark')
  document.addEventListener('keydown', handlePaletteShortcutGuard, true)
  window.addEventListener('keydown', handleKeydown)
  if (typeof window.matchMedia === 'function') {
    desktopMediaQuery = window.matchMedia('(min-width: 1024px)')
    desktopMediaQuery.addEventListener('change', handleDesktopMediaChange)
  }
  removeNavigateListener = router.on('navigate', () => {
    pendingPaletteOpen.value = false
    mobileNavOpen.value = false
    paletteOpen.value = false
    pendingTourOpen.value = false
    confirmingReset.value = false
  })
  removeSuccessListener = router.on('success', () => {
    dismissedFlashKey.value = null
  })
})

onUnmounted(() => {
  pendingPaletteOpen.value = false
  document.removeEventListener('keydown', handlePaletteShortcutGuard, true)
  window.removeEventListener('keydown', handleKeydown)
  desktopMediaQuery?.removeEventListener('change', handleDesktopMediaChange)
  desktopMediaQuery = null
  restoreMobileBodyScroll()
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
          tabindex="-1"
          class="fixed inset-y-0 left-0 flex w-72 max-w-[85vw] flex-col bg-(--demo-rail) border-r border-(--demo-border) shadow-xl outline-none"
        >
          <div class="flex items-center justify-between px-4 py-3.5 border-b border-(--demo-border)">
            <span class="text-sm font-semibold text-slate-900 dark:text-slate-50">
              Anagnosis demo
            </span>
            <button
              ref="mobileClose"
              type="button"
              aria-label="Close navigation menu"
              class="ocr-focus-ring inline-flex h-8 w-8 items-center justify-center rounded-md border border-(--demo-control-border) bg-(--demo-surface) text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
              @click="closeMobileNav(true)"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M18 6 6 18" />
                <path d="m6 6 12 12" />
              </svg>
            </button>
          </div>

          <nav aria-label="Mobile workspaces" class="flex-1 overflow-y-auto overscroll-contain px-3 py-4">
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
      <!-- Top Live Data-Flow Bar & Controls (sticky only on desktop viewports) -->
      <header
        class="relative z-30 lg:sticky lg:top-0 border-b border-(--demo-border) bg-(--demo-topbar-bg) backdrop-blur-sm"
      >
        <div class="flex flex-col gap-2.5 px-4 py-2.5 sm:px-6">
          <!-- Row 1: Mobile Menu + Live Data-Flow Path -->
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex min-w-0 flex-wrap items-center gap-2">
              <button
                ref="mobileMenuTrigger"
                type="button"
                class="ocr-focus-ring inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) text-slate-800 hover:bg-slate-100 lg:hidden dark:text-slate-100 dark:hover:bg-slate-800"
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
                  <OcrPrivacyBadge
                    :privacy-profile="activeDriverPrivacyProfile"
                    :driver-locality="driverLocality"
                    :compact="true"
                  />
                  <span class="text-xs font-medium text-slate-700 dark:text-slate-200">
                    {{ driverLabel }}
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
                    v-if="demoState.aiProvider === null"
                    class="ocr-locality-browser inline-flex items-center gap-1.5 rounded-md px-2 py-1 font-medium"
                  >
                    <svg class="h-3.5 w-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                      <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" />
                      <path d="m9 12 2 2 4-4" />
                    </svg>
                    <span>AI: Off — Zero Egress</span>
                  </span>
                  <template v-else>
                    <OcrPrivacyBadge
                      :privacy-profile="activeAiPrivacyProfile"
                      :driver-locality="activeAiProvider?.locality ?? 'external'"
                      :compact="true"
                    />
                    <span class="text-xs font-medium text-slate-700 dark:text-slate-200">
                      {{ activeAiProvider?.label ?? demoState.aiProvider }}
                    </span>
                  </template>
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
                aria-haspopup="dialog"
                :aria-expanded="paletteOpen"
                class="ocr-focus-ring inline-flex h-8 items-center gap-1.5 rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-2.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
                @click="openCommandPalette"
              >
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <circle cx="11" cy="11" r="8" />
                  <path d="m21 21-4.3-4.3" />
                </svg>
                <span>Search commands</span>
                <kbd class="hidden rounded border border-(--demo-control-border) bg-(--demo-surface-inset) px-1 py-0.5 font-mono text-[10px] leading-none text-slate-700 sm:inline-block dark:text-slate-200">
                  ⌘K
                </kbd>
              </button>

              <button
                type="button"
                :aria-pressed="isDark"
                aria-label="Dark theme"
                title="Dark theme"
                class="ocr-focus-ring inline-flex h-8 items-center gap-1.5 rounded-lg border px-2.5 text-xs font-medium"
                :class="themeButtonClasses"
                @click="toggleTheme"
              >
                <svg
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
                <span>Dark theme</span>
              </button>

              <button
                ref="tourTrigger"
                type="button"
                class="ocr-focus-ring inline-flex h-8 items-center gap-1.5 rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-2.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
                @click="openTour"
              >
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <circle cx="12" cy="12" r="10" />
                  <polygon points="16.24 7.76 14.12 14.12 7.76 16.24 9.88 9.88 16.24 7.76" />
                </svg>
                <span>Guided tour</span>
              </button>

              <div ref="resetContainer" class="inline-flex items-center gap-1.5">
                <template v-if="confirmingReset">
                  <button
                    ref="resetConfirm"
                    type="button"
                    :disabled="isResetting"
                    class="ocr-focus-ring inline-flex h-8 items-center rounded-lg bg-red-700 px-2.5 text-xs font-semibold text-white hover:bg-red-800 disabled:opacity-60 disabled:cursor-not-allowed"
                    @click="handleResetDemo"
                  >
                    {{ isResetting ? 'Resetting...' : 'Confirm reset' }}
                  </button>
                  <button
                    type="button"
                    :disabled="isResetting"
                    class="ocr-focus-ring inline-flex h-8 items-center rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-2 text-xs font-medium text-slate-700 hover:bg-slate-100 disabled:opacity-60 dark:text-slate-200 dark:hover:bg-slate-800"
                    @click="cancelResetConfirmation(true)"
                  >
                    Cancel
                  </button>
                </template>
                <button
                  v-else
                  ref="resetTrigger"
                  type="button"
                  :disabled="isResetting"
                  class="ocr-focus-ring inline-flex h-8 items-center gap-1.5 rounded-lg border border-(--demo-control-border) bg-(--demo-surface) px-2.5 text-xs font-medium text-slate-800 hover:bg-slate-100 disabled:opacity-60 disabled:cursor-not-allowed dark:text-slate-100 dark:hover:bg-slate-800"
                  @click="requestResetConfirmation"
                >
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8" />
                    <path d="M3 3v5h5" />
                  </svg>
                  <span>Reset demo</span>
                </button>
              </div>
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

    <!-- Global Command Palette (Cmd+K / Ctrl+K) -->
    <OcrCommandPalette
      :open="paletteOpen"
      :commands="commandItems"
      @update:open="handlePaletteOpenChange"
      @close="handlePaletteClose"
      @execute="handleCommandExecute"
    />

    <!-- Guided 6-Step Tour Modal -->
    <GuidedTour
      :open="tourOpen"
      :trigger-el="tourTriggerRef"
      @close="handleTourClose"
    />
  </div>
</template>
