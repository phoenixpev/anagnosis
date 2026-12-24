/// <reference types="vite/client" />

import type {
  DemoAuth,
  DemoCapabilities,
  DemoFlash,
  DemoState,
} from './types/demo'

declare module '@inertiajs/core' {
  export interface PageProps {
    auth?: DemoAuth
    demoState?: DemoState
    capabilities?: DemoCapabilities
    flash?: DemoFlash
  }
}
