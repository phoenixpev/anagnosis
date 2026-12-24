/**
 * IndexedDB offline upload queue with transparent in-memory fallback for
 * PWA Web Share Target and disconnected mobile captures.
 * Strictly enforces item-count cap, total-byte cap, TTL expiry, and AbortSignal cancellation.
 */

import type { OcrProfile, OfflineQueueFlushResult, OfflineQueueItem } from '../types';
import { isAbortError, OcrApiError } from './http';

export const DEFAULT_OFFLINE_QUEUE_DB_NAME = 'anagnosis_pwa_offline_queue' as const;
export const DEFAULT_OFFLINE_QUEUE_STORE_NAME = 'uploads' as const;
export const DEFAULT_OFFLINE_QUEUE_DB_VERSION = 1 as const;
export const DEFAULT_OFFLINE_QUEUE_MAX_ITEMS = 25 as const;
export const DEFAULT_OFFLINE_QUEUE_MAX_TOTAL_BYTES = 50 * 1024 * 1024;
export const DEFAULT_OFFLINE_QUEUE_TTL_MS = 7 * 24 * 60 * 60 * 1000;
export const DEFAULT_OFFLINE_QUEUE_MAX_ATTEMPTS = 5 as const;

export interface OfflineQueueEnqueueInput {
  id?: string;
  filename: string;
  blob: Blob;
  mime_type?: string;
  profile?: OcrProfile;
  driver?: string;
  target_key?: string | null;
  metadata?: Record<string, string | number | boolean | null>;
}

export interface OfflineQueueOptions {
  dbName?: string;
  storeName?: string;
  version?: number;
  maxItems?: number;
  maxTotalBytes?: number;
  ttlMs?: number;
}

export interface OfflineQueueFlushOptions {
  signal?: AbortSignal;
  maxAttempts?: number;
}

export type OfflineQueueUploader = (
  item: OfflineQueueItem,
  signal: AbortSignal,
) => Promise<void>;

export interface OfflineQueueStore {
  enqueue: (input: OfflineQueueEnqueueInput) => Promise<OfflineQueueItem>;
  get: (id: string) => Promise<OfflineQueueItem | null>;
  list: () => Promise<OfflineQueueItem[]>;
  remove: (id: string) => Promise<boolean>;
  clear: () => Promise<void>;
  flush: (
    uploader: OfflineQueueUploader,
    options?: OfflineQueueFlushOptions,
  ) => Promise<OfflineQueueFlushResult>;
  isUsingFallback: () => boolean;
  close: () => void;
}

function isIndexedDbSupported(): boolean {
  try {
    return (
      typeof indexedDB !== 'undefined' &&
      indexedDB !== null &&
      typeof indexedDB.open === 'function'
    );
  } catch {
    return false;
  }
}

function createItemId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return `off_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
}

function isExpiredItem(item: OfflineQueueItem, nowMs = Date.now()): boolean {
  const expiresAtMs = Date.parse(item.expires_at);
  if (!Number.isFinite(expiresAtMs)) {
    return false;
  }
  return nowMs > expiresAtMs;
}

function isQueueItem(value: unknown): value is OfflineQueueItem {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) {
    return false;
  }
  const candidate = value as Partial<OfflineQueueItem>;
  return (
    typeof candidate.id === 'string' &&
    typeof candidate.filename === 'string' &&
    typeof candidate.size_bytes === 'number' &&
    typeof candidate.created_at === 'string' &&
    typeof candidate.expires_at === 'string' &&
    typeof Blob !== 'undefined' &&
    candidate.blob instanceof Blob
  );
}

function sortOldestFirst(items: OfflineQueueItem[]): OfflineQueueItem[] {
  return [...items].sort((a, b) => {
    const cmp = a.created_at.localeCompare(b.created_at);
    if (cmp !== 0) {
      return cmp;
    }
    return (a.queue_seq ?? 0) - (b.queue_seq ?? 0);
  });
}

function isQuotaExceededError(error: unknown): boolean {
  if (error instanceof DOMException) {
    return error.name === 'QuotaExceededError' || error.name === 'NS_ERROR_DOM_QUOTA_REACHED';
  }
  return (
    typeof error === 'object' &&
    error !== null &&
    'name' in error &&
    ((error as { name?: unknown }).name === 'QuotaExceededError' ||
      (error as { name?: unknown }).name === 'NS_ERROR_DOM_QUOTA_REACHED')
  );
}

function isOfflineOrNetworkError(cause: unknown): boolean {
  if (typeof navigator !== 'undefined' && navigator.onLine === false) {
    return true;
  }
  if (cause instanceof TypeError) {
    return true;
  }
  return cause instanceof DOMException && cause.name === 'NetworkError';
}

function isTerminalClientError(cause: unknown): boolean {
  return (
    cause instanceof OcrApiError &&
    cause.status >= 400 &&
    cause.status < 500 &&
    cause.status !== 408 &&
    cause.status !== 429
  );
}

function isRetryDeferred(item: OfflineQueueItem, nowMs = Date.now()): boolean {
  if (!item.next_retry_at) {
    return false;
  }
  const retryAtMs = Date.parse(item.next_retry_at);
  return Number.isFinite(retryAtMs) && retryAtMs > nowMs;
}

function computeNextRetryAtIso(attempts: number, nowMs = Date.now()): string {
  const baseMs = 2_000;
  const maxMs = 5 * 60 * 1000;
  const expMs = Math.min(maxMs, baseMs * Math.pow(2, Math.max(0, attempts - 1)));
  const jitter = 0.8 + Math.random() * 0.4;
  return new Date(nowMs + Math.round(expMs * jitter)).toISOString();
}

function sanitizeErrorMessage(cause: unknown): string {
  const raw = cause instanceof Error ? cause.message : 'Offline upload failed.';
  return raw.length > 240 ? `${raw.slice(0, 237)}...` : raw;
}

function cloneMetadata(
  metadata: OfflineQueueEnqueueInput['metadata'],
): Record<string, string | number | boolean | null> | undefined {
  if (metadata === undefined) {
    return undefined;
  }
  const copy: Record<string, string | number | boolean | null> = {};
  for (const [key, value] of Object.entries(metadata)) {
    copy[key] = value;
  }
  return copy;
}

export function createOfflineQueue(options: OfflineQueueOptions = {}): OfflineQueueStore {
  const dbName = options.dbName ?? DEFAULT_OFFLINE_QUEUE_DB_NAME;
  const storeName = options.storeName ?? DEFAULT_OFFLINE_QUEUE_STORE_NAME;
  const version = options.version ?? DEFAULT_OFFLINE_QUEUE_DB_VERSION;
  const maxItems = Math.max(1, Math.floor(options.maxItems ?? DEFAULT_OFFLINE_QUEUE_MAX_ITEMS));
  const maxTotalBytes = Math.max(
    1,
    Math.floor(options.maxTotalBytes ?? DEFAULT_OFFLINE_QUEUE_MAX_TOTAL_BYTES),
  );
  const ttlMs = Math.max(1, options.ttlMs ?? DEFAULT_OFFLINE_QUEUE_TTL_MS);

  const memoryFallback = new Map<string, OfflineQueueItem>();
  let usingFallback = !isIndexedDbSupported();
  let dbInstance: IDBDatabase | null = null;
  let openPromise: Promise<IDBDatabase | null> | null = null;
  let closed = false;
  let enqueueSeq = 0;
  let clearEpoch = 0;
  let activeFlush: Promise<OfflineQueueFlushResult> | null = null;
  const deletedDuringFlush = new Set<string>();

  const fallbackToMemory = (): void => {
    if (dbInstance !== null) {
      try {
        dbInstance.close();
      } catch {
        // Ignore close errors while transitioning to in-memory fallback.
      }
      dbInstance = null;
    }
    openPromise = null;
    if (!closed) {
      usingFallback = true;
    }
  };

  const computeEvictions = (
    items: OfflineQueueItem[],
    incomingBytes: number,
  ): { expiredIds: string[]; evictedIds: string[]; kept: OfflineQueueItem[] } => {
    const nowMs = Date.now();
    const expiredIds: string[] = [];
    const active: OfflineQueueItem[] = [];

    for (const item of items) {
      if (isExpiredItem(item, nowMs)) {
        expiredIds.push(item.id);
      } else {
        active.push(item);
      }
    }

    const sorted = sortOldestFirst(active);
    let totalBytes = sorted.reduce((sum, entry) => sum + entry.size_bytes, 0);
    const evictedIds: string[] = [];

    while (
      sorted.length > 0 &&
      (sorted.length >= maxItems || totalBytes + incomingBytes > maxTotalBytes)
    ) {
      const oldest = sorted.shift();
      if (oldest === undefined) {
        break;
      }
      evictedIds.push(oldest.id);
      totalBytes = Math.max(0, totalBytes - oldest.size_bytes);
    }

    return { expiredIds, evictedIds, kept: sorted };
  };

  const pruneMemory = (incomingBytes = 0): void => {
    const { expiredIds, evictedIds } = computeEvictions(
      Array.from(memoryFallback.values()),
      incomingBytes,
    );
    for (const id of expiredIds) {
      memoryFallback.delete(id);
    }
    if (incomingBytes > 0) {
      for (const id of evictedIds) {
        memoryFallback.delete(id);
      }
    } else {
      const sorted = sortOldestFirst(Array.from(memoryFallback.values()));
      let totalBytes = sorted.reduce((sum, entry) => sum + entry.size_bytes, 0);
      while (sorted.length > maxItems || totalBytes > maxTotalBytes) {
        const oldest = sorted.shift();
        if (oldest === undefined) {
          break;
        }
        memoryFallback.delete(oldest.id);
        totalBytes = Math.max(0, totalBytes - oldest.size_bytes);
      }
    }
  };

  const openDb = (): Promise<IDBDatabase | null> => {
    if (usingFallback || closed) {
      return Promise.resolve(null);
    }
    if (dbInstance !== null) {
      return Promise.resolve(dbInstance);
    }
    if (openPromise !== null) {
      return openPromise;
    }

    openPromise = new Promise<IDBDatabase | null>((resolve) => {
      let request: IDBOpenDBRequest;
      try {
        request = indexedDB.open(dbName, version);
      } catch {
        fallbackToMemory();
        resolve(null);
        return;
      }

      request.onupgradeneeded = () => {
        const db = request.result;
        if (!db.objectStoreNames.contains(storeName)) {
          const store = db.createObjectStore(storeName, { keyPath: 'id' });
          store.createIndex('created_at', 'created_at', { unique: false });
        }
      };

      request.onsuccess = () => {
        const db = request.result;
        if (closed || usingFallback) {
          db.close();
          openPromise = null;
          resolve(null);
          return;
        }
        db.onversionchange = () => {
          db.close();
          if (dbInstance === db) {
            dbInstance = null;
          }
        };
        dbInstance = db;
        openPromise = null;
        resolve(db);
      };

      request.onerror = () => {
        fallbackToMemory();
        resolve(null);
      };

      request.onblocked = () => {
        fallbackToMemory();
        resolve(null);
      };
    });

    return openPromise;
  };

  const readAllFromDb = async (db: IDBDatabase): Promise<OfflineQueueItem[] | null> => {
    return await new Promise<OfflineQueueItem[] | null>((resolve) => {
      try {
        const tx = db.transaction(storeName, 'readonly');
        const store = tx.objectStore(storeName);
        const req = store.getAll();

        req.onsuccess = () => {
          const rawList: unknown[] = Array.isArray(req.result) ? req.result : [];
          const items: OfflineQueueItem[] = [];
          for (const raw of rawList) {
            if (isQueueItem(raw)) {
              items.push(raw);
            }
          }
          resolve(items);
        };

        req.onerror = () => {
          fallbackToMemory();
          resolve(null);
        };
      } catch {
        fallbackToMemory();
        resolve(null);
      }
    });
  };

  const evictOldestInDb = (db: IDBDatabase, excludeId: string): Promise<boolean> => {
    return new Promise<boolean>((resolve) => {
      let deletedCount = 0;
      try {
        const tx = db.transaction(storeName, 'readwrite');
        const store = tx.objectStore(storeName);
        const req = store.getAll();

        req.onsuccess = () => {
          const rawList: unknown[] = Array.isArray(req.result) ? req.result : [];
          const items: OfflineQueueItem[] = [];
          for (const raw of rawList) {
            if (isQueueItem(raw) && raw.id !== excludeId) {
              items.push(raw);
            }
          }

          const nowMs = Date.now();
          const expiredIds: string[] = [];
          const active: OfflineQueueItem[] = [];
          for (const entry of items) {
            if (isExpiredItem(entry, nowMs)) {
              expiredIds.push(entry.id);
            } else {
              active.push(entry);
            }
          }

          if (expiredIds.length > 0) {
            for (const id of expiredIds) {
              store.delete(id);
            }
            deletedCount = expiredIds.length;
            return;
          }

          const oldest = sortOldestFirst(active)[0];
          if (oldest !== undefined) {
            store.delete(oldest.id);
            deletedCount = 1;
          }
        };

        tx.oncomplete = () => resolve(deletedCount > 0);
        tx.onerror = () => resolve(false);
        tx.onabort = () => resolve(false);
      } catch {
        resolve(false);
      }
    });
  };

  const enqueueAtomicInDb = (
    db: IDBDatabase,
    item: OfflineQueueItem,
    allowQuotaRetry: boolean,
  ): Promise<void> => {
    return new Promise<void>((resolve, reject) => {
      let txError: unknown = null;
      let settled = false;

      const handleFailure = (err: unknown): void => {
        if (settled) {
          return;
        }
        if (isQuotaExceededError(err)) {
          settled = true;
          if (!allowQuotaRetry) {
            reject(err);
            return;
          }
          void (async () => {
            const evicted = await evictOldestInDb(db, item.id);
            if (!evicted) {
              reject(err);
              return;
            }
            try {
              await enqueueAtomicInDb(db, item, false);
              resolve();
            } catch (retryErr) {
              reject(retryErr);
            }
          })();
          return;
        }
        settled = true;
        fallbackToMemory();
        memoryFallback.set(item.id, item);
        pruneMemory(0);
        resolve();
      };

      try {
        const tx = db.transaction(storeName, 'readwrite');
        const store = tx.objectStore(storeName);
        const getAllReq = store.getAll();

        getAllReq.onsuccess = () => {
          const rawList: unknown[] = Array.isArray(getAllReq.result) ? getAllReq.result : [];
          const existing: OfflineQueueItem[] = [];
          for (const raw of rawList) {
            if (isQueueItem(raw) && raw.id !== item.id) {
              existing.push(raw);
            }
          }
          const { expiredIds, evictedIds } = computeEvictions(existing, item.size_bytes);
          for (const id of expiredIds) {
            store.delete(id);
          }
          for (const id of evictedIds) {
            store.delete(id);
          }
          store.put(item);
        };

        getAllReq.onerror = () => {
          txError = getAllReq.error ?? txError;
        };

        tx.oncomplete = () => {
          if (settled) {
            return;
          }
          settled = true;
          resolve();
        };

        tx.onerror = () => {
          txError = tx.error ?? txError;
        };

        tx.onabort = () => {
          handleFailure(tx.error ?? txError);
        };
      } catch (cause) {
        handleFailure(cause);
      }
    });
  };

  const putItem = async (
    item: OfflineQueueItem,
    deleteIds: readonly string[] = [],
    onlyIfExists = false,
    allowQuotaRetry = true,
  ): Promise<boolean> => {
    const db = await openDb();
    if (db === null) {
      if (onlyIfExists && !memoryFallback.has(item.id)) {
        return false;
      }
      for (const id of deleteIds) {
        memoryFallback.delete(id);
      }
      memoryFallback.set(item.id, item);
      pruneMemory(0);
      return true;
    }

    return await new Promise<boolean>((resolve, reject) => {
      let txError: unknown = null;
      let existed = true;
      let settled = false;

      const handleFailure = (err: unknown): void => {
        if (settled) {
          return;
        }
        if (isQuotaExceededError(err)) {
          settled = true;
          if (!allowQuotaRetry) {
            reject(err);
            return;
          }
          void (async () => {
            const evicted = await evictOldestInDb(db, item.id);
            if (!evicted) {
              reject(err);
              return;
            }
            try {
              const saved = await putItem(item, deleteIds, onlyIfExists, false);
              resolve(saved);
            } catch (retryErr) {
              reject(retryErr);
            }
          })();
          return;
        }
        settled = true;
        fallbackToMemory();
        if (onlyIfExists && !memoryFallback.has(item.id)) {
          resolve(false);
          return;
        }
        for (const id of deleteIds) {
          memoryFallback.delete(id);
        }
        memoryFallback.set(item.id, item);
        pruneMemory(0);
        resolve(true);
      };

      try {
        const tx = db.transaction(storeName, 'readwrite');
        const store = tx.objectStore(storeName);

        for (const id of deleteIds) {
          store.delete(id);
        }

        if (onlyIfExists) {
          const checkReq = store.get(item.id);
          checkReq.onsuccess = () => {
            if (isQueueItem(checkReq.result)) {
              store.put(item);
            } else {
              existed = false;
            }
          };
          checkReq.onerror = () => {
            txError = checkReq.error ?? txError;
          };
        } else {
          store.put(item);
        }

        tx.oncomplete = () => {
          if (settled) {
            return;
          }
          settled = true;
          resolve(existed);
        };

        tx.onerror = () => {
          txError = tx.error ?? txError;
        };

        tx.onabort = () => {
          handleFailure(tx.error ?? txError);
        };
      } catch (cause) {
        handleFailure(cause);
      }
    });
  };

  const deleteByIds = async (ids: readonly string[]): Promise<void> => {
    if (ids.length === 0) {
      return;
    }

    const db = await openDb();
    if (db === null) {
      for (const id of ids) {
        memoryFallback.delete(id);
      }
      return;
    }

    await new Promise<void>((resolve) => {
      try {
        const tx = db.transaction(storeName, 'readwrite');
        const store = tx.objectStore(storeName);
        for (const id of ids) {
          store.delete(id);
        }

        tx.oncomplete = () => resolve();
        tx.onerror = () => {
          fallbackToMemory();
          resolve();
        };
        tx.onabort = () => {
          fallbackToMemory();
          resolve();
        };
      } catch {
        fallbackToMemory();
        resolve();
      }
    });
  };

  const list = async (): Promise<OfflineQueueItem[]> => {
    const db = await openDb();
    if (db === null) {
      pruneMemory(0);
      return sortOldestFirst(Array.from(memoryFallback.values()));
    }

    const rawItems = await readAllFromDb(db);
    if (rawItems === null) {
      pruneMemory(0);
      return sortOldestFirst(Array.from(memoryFallback.values()));
    }

    const nowMs = Date.now();
    const expiredIds: string[] = [];
    const active: OfflineQueueItem[] = [];

    for (const item of rawItems) {
      if (isExpiredItem(item, nowMs)) {
        expiredIds.push(item.id);
      } else {
        active.push(item);
      }
    }

    if (expiredIds.length > 0) {
      await deleteByIds(expiredIds);
    }

    const sorted = sortOldestFirst(active);
    let totalBytes = sorted.reduce((sum, entry) => sum + entry.size_bytes, 0);
    const evictedIds: string[] = [];
    while (sorted.length > maxItems || totalBytes > maxTotalBytes) {
      const oldest = sorted.shift();
      if (oldest === undefined) {
        break;
      }
      evictedIds.push(oldest.id);
      totalBytes = Math.max(0, totalBytes - oldest.size_bytes);
    }
    if (evictedIds.length > 0) {
      await deleteByIds(evictedIds);
    }

    return sorted;
  };

  const enqueue = async (input: OfflineQueueEnqueueInput): Promise<OfflineQueueItem> => {
    const sizeBytes = Math.max(0, input.blob.size);
    if (sizeBytes > maxTotalBytes) {
      throw new RangeError(
        `Offline queue item (${sizeBytes} bytes) exceeds maximum queue capacity (${maxTotalBytes} bytes).`,
      );
    }

    const nowMs = Date.now();
    enqueueSeq += 1;
    const item: OfflineQueueItem = {
      id: input.id && input.id.trim().length > 0 ? input.id.trim() : createItemId(),
      filename: input.filename.trim() || 'capture.jpg',
      mime_type: input.mime_type ?? (input.blob.type || 'application/octet-stream'),
      size_bytes: sizeBytes,
      blob: input.blob,
      profile: input.profile,
      driver: input.driver,
      target_key: input.target_key ?? null,
      metadata: cloneMetadata(input.metadata),
      status: 'pending',
      attempts: 0,
      last_error: null,
      next_retry_at: null,
      queue_seq: enqueueSeq,
      created_at: new Date(nowMs).toISOString(),
      expires_at: new Date(nowMs + ttlMs).toISOString(),
    };

    const db = await openDb();
    if (db === null) {
      const existing = Array.from(memoryFallback.values()).filter((entry) => entry.id !== item.id);
      const { expiredIds, evictedIds } = computeEvictions(existing, item.size_bytes);
      for (const id of expiredIds) {
        memoryFallback.delete(id);
      }
      for (const id of evictedIds) {
        memoryFallback.delete(id);
      }
      memoryFallback.set(item.id, item);
      pruneMemory(0);
      return item;
    }

    await enqueueAtomicInDb(db, item, true);
    return item;
  };

  const get = async (id: string): Promise<OfflineQueueItem | null> => {
    if (!id) {
      return null;
    }

    const db = await openDb();
    if (db === null) {
      pruneMemory(0);
      const found = memoryFallback.get(id);
      return found ?? null;
    }

    const found = await new Promise<OfflineQueueItem | null | undefined>((resolve) => {
      try {
        const tx = db.transaction(storeName, 'readonly');
        const store = tx.objectStore(storeName);
        const req = store.get(id);

        req.onsuccess = () => {
          const raw: unknown = req.result;
          if (isQueueItem(raw)) {
            resolve(raw);
            return;
          }
          resolve(null);
        };

        req.onerror = () => {
          fallbackToMemory();
          resolve(undefined);
        };
      } catch {
        fallbackToMemory();
        resolve(undefined);
      }
    });

    if (found === undefined) {
      pruneMemory(0);
      return memoryFallback.get(id) ?? null;
    }

    if (found === null) {
      return null;
    }

    if (isExpiredItem(found)) {
      await deleteByIds([id]);
      return null;
    }

    return found;
  };

  const remove = async (id: string): Promise<boolean> => {
    if (!id) {
      return false;
    }

    if (activeFlush !== null) {
      deletedDuringFlush.add(id);
    }

    const existing = await get(id);
    await deleteByIds([id]);
    return existing !== null;
  };

  const clear = async (): Promise<void> => {
    clearEpoch += 1;
    deletedDuringFlush.clear();
    memoryFallback.clear();

    const db = await openDb();
    if (db === null) {
      return;
    }

    await new Promise<void>((resolve) => {
      try {
        const tx = db.transaction(storeName, 'readwrite');
        const store = tx.objectStore(storeName);
        store.clear();

        tx.oncomplete = () => resolve();
        tx.onerror = () => {
          fallbackToMemory();
          resolve();
        };
        tx.onabort = () => {
          fallbackToMemory();
          resolve();
        };
      } catch {
        fallbackToMemory();
        resolve();
      }
    });
  };

  const runFlush = async (
    uploader: OfflineQueueUploader,
    flushOptions: OfflineQueueFlushOptions = {},
  ): Promise<OfflineQueueFlushResult> => {
    const maxAttempts = Math.max(
      1,
      Math.floor(flushOptions.maxAttempts ?? DEFAULT_OFFLINE_QUEUE_MAX_ATTEMPTS),
    );
    const callerSignal = flushOptions.signal;
    const flushedIds: string[] = [];
    const failedIds: string[] = [];
    const startClearEpoch = clearEpoch;
    deletedDuringFlush.clear();

    const isItemInvalidated = (id: string): boolean =>
      clearEpoch !== startClearEpoch || deletedDuringFlush.has(id);

    const snapshot = await list();
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
      return {
        flushed_ids: [],
        failed_ids: [],
        remaining_count: snapshot.length,
      };
    }

    const internalController = new AbortController();
    const onCallerAbort = (): void => {
      internalController.abort(callerSignal?.reason);
    };

    if (callerSignal !== undefined) {
      if (callerSignal.aborted) {
        return {
          flushed_ids: [],
          failed_ids: [],
          remaining_count: snapshot.length,
        };
      }
      callerSignal.addEventListener('abort', onCallerAbort, { once: true });
    }

    try {
      for (const item of snapshot) {
        if (internalController.signal.aborted || clearEpoch !== startClearEpoch) {
          break;
        }
        if (isItemInvalidated(item.id)) {
          continue;
        }
        if (item.attempts >= maxAttempts) {
          continue;
        }
        if (isRetryDeferred(item)) {
          continue;
        }

        const nextAttempts = item.attempts + 1;
        const uploadingItem: OfflineQueueItem = {
          ...item,
          status: 'uploading',
          attempts: nextAttempts,
          last_error: null,
        };
        const markedUploading = await putItem(uploadingItem, [], true);
        if (!markedUploading || isItemInvalidated(item.id)) {
          continue;
        }

        try {
          await uploader(uploadingItem, internalController.signal);
          if (isItemInvalidated(item.id)) {
            continue;
          }
          if (internalController.signal.aborted) {
            await putItem({ ...item, status: 'pending' }, [], true);
            break;
          }
          await deleteByIds([item.id]);
          flushedIds.push(item.id);
        } catch (cause) {
          if (isItemInvalidated(item.id)) {
            continue;
          }
          if (internalController.signal.aborted || isAbortError(cause)) {
            await putItem({ ...item, status: 'pending' }, [], true);
            break;
          }
          const terminal = isTerminalClientError(cause);
          const networkError = isOfflineOrNetworkError(cause);
          const failedItem: OfflineQueueItem = {
            ...uploadingItem,
            status: 'failed',
            attempts: terminal ? maxAttempts : nextAttempts,
            next_retry_at:
              terminal || nextAttempts >= maxAttempts
                ? null
                : computeNextRetryAtIso(nextAttempts),
            last_error: sanitizeErrorMessage(cause),
          };
          await putItem(failedItem, [], true);
          failedIds.push(item.id);
          if (networkError) {
            break;
          }
        }
      }
    } finally {
      callerSignal?.removeEventListener('abort', onCallerAbort);
    }

    const remaining = await list();
    return {
      flushed_ids: flushedIds,
      failed_ids: failedIds,
      remaining_count: remaining.length,
    };
  };

  const flush = async (
    uploader: OfflineQueueUploader,
    flushOptions: OfflineQueueFlushOptions = {},
  ): Promise<OfflineQueueFlushResult> => {
    if (activeFlush !== null) {
      return await activeFlush;
    }
    const promise = runFlush(uploader, flushOptions);
    activeFlush = promise;
    try {
      return await promise;
    } finally {
      if (activeFlush === promise) {
        activeFlush = null;
      }
    }
  };

  const close = (): void => {
    closed = true;
    if (dbInstance !== null) {
      dbInstance.close();
      dbInstance = null;
    }
    openPromise = null;
  };

  return {
    enqueue,
    get,
    list,
    remove,
    clear,
    flush,
    isUsingFallback: () => usingFallback,
    close,
  };
}

let defaultQueue: OfflineQueueStore | null = null;

export function getDefaultOfflineQueue(): OfflineQueueStore {
  if (defaultQueue === null) {
    defaultQueue = createOfflineQueue();
  }
  return defaultQueue;
}

export function enqueueOfflineCapture(input: OfflineQueueEnqueueInput): Promise<OfflineQueueItem> {
  return getDefaultOfflineQueue().enqueue(input);
}

export function listOfflineCaptures(): Promise<OfflineQueueItem[]> {
  return getDefaultOfflineQueue().list();
}

export function flushOfflineCaptures(
  uploader: OfflineQueueUploader,
  options?: OfflineQueueFlushOptions,
): Promise<OfflineQueueFlushResult> {
  return getDefaultOfflineQueue().flush(uploader, options);
}

export function removeOfflineCapture(id: string): Promise<boolean> {
  return getDefaultOfflineQueue().remove(id);
}

export function clearOfflineCaptures(): Promise<void> {
  return getDefaultOfflineQueue().clear();
}
