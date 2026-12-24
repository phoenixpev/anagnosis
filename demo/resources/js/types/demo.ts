export type DataLocality = 'browser' | 'local_server' | 'self_hosted' | 'external'

export interface DemoUser {
  id: number
  name: string
  email: string
}

export interface DemoAuth {
  user: DemoUser | null
}

export interface DemoAiProviderOption {
  key: string
  label: string
  locality: DataLocality
  requiresConsent: boolean
  available: boolean
}

export interface DemoSampleItem {
  id: string
  filename: string
  title: string
  category: string
  mimeType: string
  description: string
}

export interface DemoState {
  ocrDriver: string
  availableOcrDrivers: string[]
  aiProvider: string | null
  availableAiProviders: DemoAiProviderOption[]
  sandboxMode: boolean
  sampleCount: number
  samples: DemoSampleItem[]
}

export interface DemoCapabilities {
  defaultDriver: string
  defaultProfile: string
  aiEnabled: boolean
  aiDefault: string | null
}

export interface DemoFlash {
  success: string | null
  error: string | null
}

export interface DemoPageProps {
  [key: string]: unknown
  auth: DemoAuth
  demoState: DemoState
  capabilities: DemoCapabilities
  flash: DemoFlash
}

export interface LocalityMeta {
  label: string
  badgeClass: string
  dotClass: string
}

export const LOCALITY_META: Record<DataLocality, LocalityMeta> = {
  browser: {
    label: 'Browser',
    badgeClass: 'ocr-locality-browser',
    dotClass: 'bg-emerald-600 dark:bg-emerald-400',
  },
  local_server: {
    label: 'Local server',
    badgeClass: 'ocr-locality-local-server',
    dotClass: 'bg-blue-700 dark:bg-blue-400',
  },
  self_hosted: {
    label: 'Self-hosted',
    badgeClass: 'ocr-locality-self-hosted',
    dotClass: 'bg-violet-700 dark:bg-violet-400',
  },
  external: {
    label: 'External',
    badgeClass: 'ocr-locality-external',
    dotClass: 'bg-orange-700 dark:bg-orange-400',
  },
}

const DRIVER_LABELS: Record<string, string> = {
  fixture: 'Fixture (offline)',
  browser_wasm: 'Browser WASM',
  tesseract: 'Tesseract (server)',
  pdf_native: 'PDF native',
  remote_http: 'Remote HTTP',
  apple_vision: 'Apple Vision',
}

export function getDriverLabel(driver: string): string {
  return DRIVER_LABELS[driver] ?? driver
}

export function getDriverLocality(driver: string): DataLocality {
  if (driver === 'browser_wasm') {
    return 'browser'
  }
  if (driver === 'remote_http') {
    return 'self_hosted'
  }
  return 'local_server'
}
