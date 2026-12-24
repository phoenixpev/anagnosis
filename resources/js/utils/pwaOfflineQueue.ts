/**
 * IndexedDB offline upload queue with transparent in-memory fallback for
 * PWA Web Share Target and disconnected mobile captures.
 * Strictly enforces item-count cap, total-byte cap, TTL expiry, and AbortSignal cancellation.
 */

import type { OcrProfile, OfflineQueueFlushResult, OfflineQueueItem } from '../types';
import { isAbortError } from './http';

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
  return [...items].sort((a, b) => a.created_at.localeCompare(b.created_at));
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
        usingFallback = true;
        openPromise = null;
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
        if (closed) {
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
        if (!closed) {
          usingFallback = true;
        }
        openPromise = null;
        resolve(null);
      };

      request.onblocked = () => {
        if (!closed) {
          usingFallback = true;
        }
        openPromise = null;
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
          usingFallback = true;
          resolve(null);
        };
      } catch {
        usingFallback = true;
        resolve(null);
      }
    });
  };

  const putItem = async (item: OfflineQueueItem, deleteIds: readonly string[] = []): Promise<void> => {
    const db = await openDb();
    if (db === null) {
      for (const id of deleteIds) {
        memoryFallback.delete(id);
      }
      memoryFallback.set(item.id, item);
      pruneMemory(0);
      return;
    }

    await new Promise<void>((resolve) => {
      try {
        const tx = db.transaction(storeName, 'readwrite');
        const store = tx.objectStore(storeName);
        for (const id of deleteIds) {
          store.delete(id);
        }
        store.put(item);

        tx.oncomplete = () => {
          for (const id of deleteIds) {
            memoryFallback.delete(id);
          }
          memoryFallback.set(item.id, item);
          resolve();
        };

        tx.onerror = () => {
          usingFallback = true;
          for (const id of deleteIds) {
            memoryFallback.delete(id);
          }
          memoryFallback.set(item.id, item);
          pruneMemory(0);
          resolve();
        };

        tx.onabort = () => {
          usingFallback = true;
          for (const id of deleteIds) {
            memoryFallback.delete(id);
          }
          memoryFallback.set(item.id, item);
          pruneMemory(0);
          resolve();
        };
      } catch {
        usingFallback = true;
        for (const id of deleteIds) {
          memoryFallback.delete(id);
        }
        memoryFallback.set(item.id, item);
        pruneMemory(0);
        resolve();
      }
    });
  };

  const deleteByIds = async (ids: readonly string[]): Promise<void> => {
    if (ids.length === 0) {
      return;
    }

    for (const id of ids) {
      memoryFallback.delete(id);
    }

    const db = await openDb();
    if (db === null) {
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
          usingFallback = true;
          resolve();
        };
        tx.onabort = () => {
          usingFallback = true;
          resolve();
        };
      } catch {
        usingFallback = true;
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
      created_at: new Date(nowMs).toISOString(),
      expires_at: new Date(nowMs + ttlMs).toISOString(),
    };

    const existing = await list();
    const filteredExisting = existing.filter((entry) => entry.id !== item.id);
    const { expiredIds, evictedIds } = computeEvictions(filteredExisting, item.size_bytes);
    await putItem(item, [...expiredIds, ...evictedIds]);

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

    const items = await list();
    return items.find((entry) => entry.id === id) ?? null;
  };

  const remove = async (id: string): Promise<boolean> => {
    if (!id) {
      return false;
    }

    const existing = await get(id);
    await deleteByIds([id]);
    return existing !== null;
  };

  const clear = async (): Promise<void> => {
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
          usingFallback = true;
          resolve();
        };
        tx.onabort = () => {
          usingFallback = true;
          resolve();
        };
      } catch {
        usingFallback = true;
        resolve();
      }
    });
  };

  const flush = async (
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

    const snapshot = await list();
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
        if (internalController.signal.aborted) {
          break;
        }
        if (item.attempts >= maxAttempts) {
          continue;
        }

        const uploadingItem: OfflineQueueItem = {
          ...item,
          status: 'uploading',
          attempts: item.attempts + 1,
          last_error: null,
        };
        await putItem(uploadingItem);

        try {
          await uploader(uploadingItem, internalController.signal);
          if (internalController.signal.aborted) {
            await putItem({ ...item, status: 'pending' });
            break;
          }
          await deleteByIds([item.id]);
          flushedIds.push(item.id);
        } catch (cause) {
          if (internalController.signal.aborted || isAbortError(cause)) {
            await putItem({ ...item, status: 'pending' });
            break;
          }
          const failedItem: OfflineQueueItem = {
            ...uploadingItem,
            status: 'failed',
            last_error: sanitizeErrorMessage(cause),
          };
          await putItem(failedItem);
          failedIds.push(item.id);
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
