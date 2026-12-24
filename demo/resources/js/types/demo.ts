import type {
  AuditAction,
  ContextScope,
  DataLocality,
  OcrTemplateData,
  ProvenanceEntry,
} from '@phoenixpev/anagnosis'

export type { DataLocality }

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

export type DemoTemplateItem = OcrTemplateData

export interface DemoInvoiceVendor {
  id: number | string
  name: string
  slug?: string | null
  email?: string | null
  tax_ref?: string | null
  country_code?: string | null
}

export interface DemoInvoiceAddress {
  id?: number | string
  line1?: string | null
  line2?: string | null
  city?: string | null
  postal_code?: string | null
  country_code?: string | null
}

export interface DemoInvoiceItem {
  id?: number | string
  description: string
  quantity: string | number
  unit_price: string | number
  line_total: string | number
  sort_order?: number
}

export interface DemoInvoiceTag {
  id: number | string
  name: string
  slug?: string | null
  color?: string | null
}

export interface DemoProvenanceEnvelope {
  fields: Record<string, ProvenanceEntry> | []
  source_scan_ids?: string[]
  target_key?: string | null
  chain_of_custody_hash?: string | null
}

export interface DemoInvoiceRecord {
  id: number | string
  user_id?: number | string | null
  vendor_id?: number | string | null
  invoice_number: string
  issued_at: string | null
  due_at: string | null
  currency: string
  subtotal: string | number | null
  tax_amount: string | number | null
  total_amount: string | number
  tax_ref?: string | null
  status: string
  notes?: string | null
  ocr_provenance: DemoProvenanceEnvelope | Record<string, ProvenanceEntry> | null
  preview_url?: string | null
  source_scan_id?: string | null
  vendor?: DemoInvoiceVendor | null
  address?: DemoInvoiceAddress | null
  items?: DemoInvoiceItem[]
  tags?: DemoInvoiceTag[]
  created_at?: string | null
  updated_at?: string | null
}

export interface DemoAuditLogRow {
  id: string | number
  user_id?: string | number | null
  owner_type?: string | null
  owner_id?: string | number | null
  action: AuditAction | (string & {})
  driver: string | null
  ai_provider: string | null
  data_locality: DataLocality
  consent_accepted_at: string | null
  consent_policy_hash: string | null
  file_hash: string | null
  payload_scope: ContextScope | (string & {}) | null
  estimated_tokens: number | null
  ip_hash?: string | null
  metadata?: Record<string, unknown> | null
  created_at: string | null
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
