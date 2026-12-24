import '../css/app.css'
import type { DefineComponent } from 'vue'
import { createApp, h } from 'vue'
import { createInertiaApp } from '@inertiajs/vue3'

interface InertiaPageModule {
  default: DefineComponent
}

const THEME_STORAGE_KEY = 'anagnosis-demo-theme'

function hydrateTheme(): void {
  try {
    const stored = window.localStorage.getItem(THEME_STORAGE_KEY)
    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches
    const isDark = stored === 'dark' || (stored === null && prefersDark)
    document.documentElement.classList.toggle('dark', isDark)
  } catch {
    // Ignore storage access errors in restricted browser contexts.
  }
}

hydrateTheme()

const pages = import.meta.glob<InertiaPageModule>('./Pages/**/*.vue')

void createInertiaApp({
  title: (title) => (title ? `${title} - Anagnosis Demo` : 'Anagnosis Demo'),
  resolve: async (name) => {
    const loader = pages[`./Pages/${name}.vue`]
    if (!loader) {
      throw new Error(`Inertia page not found: ./Pages/${name}.vue`)
    }
    const pageModule = await loader()
    return pageModule.default
  },
  setup({ el, App, props, plugin }) {
    createApp({ render: () => h(App, props) })
      .use(plugin)
      .mount(el)
  },
  progress: {
    color: '#0f766e',
  },
})

if (
  typeof window !== 'undefined' &&
  typeof navigator !== 'undefined' &&
  'serviceWorker' in navigator &&
  window.isSecureContext
) {
  window.addEventListener(
    'load',
    () => {
      void navigator.serviceWorker.register('/sw.js').catch(() => undefined)
    },
    { once: true },
  )
}
