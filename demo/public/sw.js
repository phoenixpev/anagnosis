'use strict'

const DB_NAME = 'anagnosis_pwa_offline_queue'
const STORE_NAME = 'uploads'
const DB_VERSION = 1
const MAX_ITEMS = 25
const MAX_TOTAL_BYTES = 50 * 1024 * 1024
const TTL_MS = 7 * 24 * 60 * 60 * 1000
const ALLOWED_MIME_TYPES = new Set(['application/pdf'])

self.addEventListener('install', () => {
  self.skipWaiting()
})

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim())
})

function createItemId() {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `off_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`
}

function isAllowedSharedBlob(entry) {
  if (typeof Blob === 'undefined' || !(entry instanceof Blob)) {
    return false
  }
  if (entry.size <= 0 || entry.size > MAX_TOTAL_BYTES) {
    return false
  }
  const mime = typeof entry.type === 'string' ? entry.type.toLowerCase().trim() : ''
  if (mime === '') {
    return true
  }
  return mime.startsWith('image/') || ALLOWED_MIME_TYPES.has(mime)
}

function openOfflineQueueDb() {
  return new Promise((resolve, reject) => {
    if (typeof indexedDB === 'undefined' || indexedDB === null || typeof indexedDB.open !== 'function') {
      reject(new Error('IndexedDB unavailable'))
      return
    }

    let request
    try {
      request = indexedDB.open(DB_NAME, DB_VERSION)
    } catch (error) {
      reject(error)
      return
    }

    request.onupgradeneeded = () => {
      const db = request.result
      if (!db.objectStoreNames.contains(STORE_NAME)) {
        const store = db.createObjectStore(STORE_NAME, { keyPath: 'id' })
        store.createIndex('created_at', 'created_at', { unique: false })
      }
    }

    request.onsuccess = () => resolve(request.result)
    request.onerror = () => reject(request.error ?? new Error('Failed to open IndexedDB'))
    request.onblocked = () => reject(new Error('IndexedDB open blocked'))
  })
}

async function persistSharedFiles(files) {
  const validFiles = files.filter(isAllowedSharedBlob)
  if (validFiles.length === 0) {
    return
  }

  let db = null
  try {
    db = await openOfflineQueueDb()
    await new Promise((resolve, reject) => {
      const tx = db.transaction(STORE_NAME, 'readwrite')
      const store = tx.objectStore(STORE_NAME)
      const nowMs = Date.now()
      const readAllReq = store.getAll()

      readAllReq.onsuccess = () => {
        const existing = Array.isArray(readAllReq.result) ? readAllReq.result : []
        const active = []

        for (const record of existing) {
          const expiresAtMs = record && typeof record.expires_at === 'string'
            ? Date.parse(record.expires_at)
            : Number.NaN
          if (Number.isFinite(expiresAtMs) && nowMs > expiresAtMs && record.id) {
            store.delete(record.id)
          } else if (record && typeof record.id === 'string') {
            active.push(record)
          }
        }

        active.sort((a, b) => String(a.created_at ?? '').localeCompare(String(b.created_at ?? '')))
        let totalBytes = active.reduce(
          (sum, record) => sum + (typeof record.size_bytes === 'number' ? record.size_bytes : 0),
          0,
        )

        const incomingBytes = validFiles.reduce((sum, blob) => sum + blob.size, 0)
        while (
          active.length > 0 &&
          (active.length + validFiles.length > MAX_ITEMS || totalBytes + incomingBytes > MAX_TOTAL_BYTES)
        ) {
          const oldest = active.shift()
          if (!oldest) {
            break
          }
          store.delete(oldest.id)
          totalBytes = Math.max(0, totalBytes - (typeof oldest.size_bytes === 'number' ? oldest.size_bytes : 0))
        }

        for (let i = 0; i < validFiles.length; i += 1) {
          const blob = validFiles[i]
          const createdMs = nowMs + i
          const filename = typeof blob.name === 'string' && blob.name.trim().length > 0
            ? blob.name.trim()
            : `shared-capture-${createdMs}`

          store.put({
            id: createItemId(),
            filename,
            mime_type: blob.type || 'application/octet-stream',
            size_bytes: blob.size,
            blob,
            target_key: null,
            metadata: { source: 'pwa_share_target' },
            status: 'pending',
            attempts: 0,
            last_error: null,
            created_at: new Date(createdMs).toISOString(),
            expires_at: new Date(createdMs + TTL_MS).toISOString(),
          })
        }
      }

      readAllReq.onerror = () => reject(readAllReq.error ?? new Error('Failed to read queue'))
      tx.oncomplete = () => resolve()
      tx.onerror = () => reject(tx.error ?? new Error('Failed to write shared files'))
      tx.onabort = () => reject(tx.error ?? new Error('Shared file transaction aborted'))
    })
  } catch {
    // Gracefully redirect even if IndexedDB is unavailable or quota is exceeded.
  } finally {
    if (db !== null) {
      db.close()
    }
  }
}

async function handleShareTarget(request) {
  try {
    const formData = await request.formData()
    const files = formData.getAll('files')
    await persistSharedFiles(files)
  } catch {
    // Redirect back to Quick Scan even if multipart parsing fails.
  }

  return Response.redirect(new URL('/quick-scan?shared=1', self.location.origin).href, 303)
}

self.addEventListener('fetch', (event) => {
  const { request } = event
  if (request.method !== 'POST') {
    return
  }

  let url
  try {
    url = new URL(request.url)
  } catch {
    return
  }

  if (url.origin !== self.location.origin || url.pathname !== '/quick-scan') {
    return
  }

  event.respondWith(handleShareTarget(request))
})
