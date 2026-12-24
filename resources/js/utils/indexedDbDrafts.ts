/**
 * Safe IndexedDB auto-save draft store with transparent in-memory fallback
 * when `indexedDB` is unavailable (SSR, private mode, restricted sandboxes, or quota errors).
 */

export const DEFAULT_DRAFT_DB_NAME = 'anagnosis_ocr_drafts' as const;
export const DEFAULT_DRAFT_STORE_NAME = 'drafts' as const;
export const DEFAULT_DRAFT_DB_VERSION = 1 as const;
export const DEFAULT_DRAFT_MAX_ENTRIES = 50 as const;
export const DEFAULT_DRAFT_TTL_MS = 7 * 24 * 60 * 60 * 1000;

export interface DraftEnvelope<T> {
  key: string;
  data: T;
  updated_at: string;
}

export interface IndexedDbDraftStoreOptions {
  dbName?: string;
  storeName?: string;
  version?: number;
  maxEntries?: number;
  ttlMs?: number;
}

export interface DraftStore {
  get: <T>(key: string) => Promise<T | null>;
  set: <T>(key: string, value: T) => Promise<void>;
  delete: (key: string) => Promise<void>;
  list: (prefix?: string) => Promise<string[]>;
  clear: () => Promise<void>;
  isUsingFallback: () => boolean;
  close: () => void;
}

export function isIndexedDbAvailable(): boolean {
  try {
    return typeof indexedDB !== 'undefined' && indexedDB !== null && typeof indexedDB.open === 'function';
  } catch {
    return false;
  }
}

function clonePlainValue<T>(value: T): T {
  if (value === null || typeof value !== 'object') {
    return value;
  }

  try {
    return JSON.parse(JSON.stringify(value)) as T;
  } catch {
    if (Array.isArray(value)) {
      return value.map((item) => clonePlainValue(item)) as unknown as T;
    }
    const copy: Record<string, unknown> = {};
    for (const [k, v] of Object.entries(value as Record<string, unknown>)) {
      if (typeof v !== 'function' && typeof v !== 'symbol' && v !== undefined) {
        copy[k] = clonePlainValue(v);
      }
    }
    return copy as T;
  }
}

function isEnvelope(value: unknown): value is DraftEnvelope<unknown> {
  return (
    typeof value === 'object' &&
    value !== null &&
    !Array.isArray(value) &&
    typeof (value as { key?: unknown }).key === 'string' &&
    'data' in value &&
    typeof (value as { updated_at?: unknown }).updated_at === 'string'
  );
}

function isExpired(updatedAt: string, ttlMs: number): boolean {
  if (ttlMs <= 0 || !Number.isFinite(ttlMs)) {
    return false;
  }
  const timestamp = Date.parse(updatedAt);
  if (!Number.isFinite(timestamp)) {
    return false;
  }
  return Date.now() - timestamp > ttlMs;
}

export function createDraftStore(options: IndexedDbDraftStoreOptions = {}): DraftStore {
  const dbName = options.dbName ?? DEFAULT_DRAFT_DB_NAME;
  const storeName = options.storeName ?? DEFAULT_DRAFT_STORE_NAME;
  const version = options.version ?? DEFAULT_DRAFT_DB_VERSION;
  const maxEntries = Math.max(1, options.maxEntries ?? DEFAULT_DRAFT_MAX_ENTRIES);
  const ttlMs = options.ttlMs ?? DEFAULT_DRAFT_TTL_MS;

  const memoryFallback = new Map<string, DraftEnvelope<unknown>>();
  let usingFallback = !isIndexedDbAvailable();
  let dbInstance: IDBDatabase | null = null;
  let openPromise: Promise<IDBDatabase | null> | null = null;
  let closed = false;

  const pruneMemory = (): void => {
    for (const [key, entry] of memoryFallback.entries()) {
      if (isExpired(entry.updated_at, ttlMs)) {
        memoryFallback.delete(key);
      }
    }

    if (memoryFallback.size <= maxEntries) {
      return;
    }

    const sorted = Array.from(memoryFallback.entries()).sort((a, b) =>
      a[1].updated_at.localeCompare(b[1].updated_at),
    );
    const excess = sorted.length - maxEntries;
    for (let i = 0; i < excess; i += 1) {
      const target = sorted[i];
      if (target !== undefined) {
        memoryFallback.delete(target[0]);
      }
    }
  };

  const pruneStoreInTx = (store: IDBObjectStore): void => {
    if (!store.indexNames.contains('updated_at')) {
      return;
    }

    const index = store.index('updated_at');
    const cursorReq = index.openCursor(null, 'prev');
    let kept = 0;

    cursorReq.onsuccess = () => {
      const cursor = cursorReq.result;
      if (cursor === null) {
        return;
      }

      const raw: unknown = cursor.value;
      if (!isEnvelope(raw) || isExpired(raw.updated_at, ttlMs)) {
        cursor.delete();
      } else if (kept >= maxEntries) {
        cursor.delete();
      } else {
        kept += 1;
      }

      cursor.continue();
    };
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
          const store = db.createObjectStore(storeName, { keyPath: 'key' });
          store.createIndex('updated_at', 'updated_at', { unique: false });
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

  const get = async <T>(key: string): Promise<T | null> => {
    if (!key) {
      return null;
    }

    const db = await openDb();
    if (db === null) {
      pruneMemory();
      const entry = memoryFallback.get(key);
      if (entry === undefined || isExpired(entry.updated_at, ttlMs)) {
        memoryFallback.delete(key);
        return null;
      }
      return clonePlainValue(entry.data as T);
    }

    return await new Promise<T | null>((resolve) => {
      try {
        const tx = db.transaction(storeName, 'readonly');
        const store = tx.objectStore(storeName);
        const req = store.get(key);

        req.onsuccess = () => {
          const raw: unknown = req.result;
          if (!isEnvelope(raw) || isExpired(raw.updated_at, ttlMs)) {
            if (isEnvelope(raw)) {
              void remove(key);
            }
            resolve(null);
            return;
          }
          resolve(clonePlainValue(raw.data as T));
        };

        req.onerror = () => {
          usingFallback = true;
          const fallback = memoryFallback.get(key);
          resolve(fallback !== undefined ? clonePlainValue(fallback.data as T) : null);
        };
      } catch {
        usingFallback = true;
        const fallback = memoryFallback.get(key);
        resolve(fallback !== undefined ? clonePlainValue(fallback.data as T) : null);
      }
    });
  };

  const set = async <T>(key: string, value: T): Promise<void> => {
    if (!key) {
      return;
    }

    const envelope: DraftEnvelope<T> = {
      key,
      data: clonePlainValue(value),
      updated_at: new Date().toISOString(),
    };

    const db = await openDb();
    if (db === null) {
      memoryFallback.set(key, envelope);
      pruneMemory();
      return;
    }

    await new Promise<void>((resolve) => {
      try {
        const tx = db.transaction(storeName, 'readwrite');
        const store = tx.objectStore(storeName);
        store.put(envelope);
        pruneStoreInTx(store);

        tx.oncomplete = () => {
          memoryFallback.set(key, envelope);
          pruneMemory();
          resolve();
        };

        tx.onerror = () => {
          usingFallback = true;
          memoryFallback.set(key, envelope);
          pruneMemory();
          resolve();
        };

        tx.onabort = () => {
          usingFallback = true;
          memoryFallback.set(key, envelope);
          pruneMemory();
          resolve();
        };
      } catch {
        usingFallback = true;
        memoryFallback.set(key, envelope);
        pruneMemory();
        resolve();
      }
    });
  };

  const remove = async (key: string): Promise<void> => {
    if (!key) {
      return;
    }

    memoryFallback.delete(key);

    const db = await openDb();
    if (db === null) {
      return;
    }

    await new Promise<void>((resolve) => {
      try {
        const tx = db.transaction(storeName, 'readwrite');
        const store = tx.objectStore(storeName);
        store.delete(key);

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

  const list = async (prefix?: string): Promise<string[]> => {
    const filter = (keys: string[]): string[] =>
      prefix === undefined || prefix === '' ? keys : keys.filter((k) => k.startsWith(prefix));

    const db = await openDb();
    if (db === null) {
      pruneMemory();
      return filter(Array.from(memoryFallback.keys()));
    }

    return await new Promise<string[]>((resolve) => {
      try {
        const tx = db.transaction(storeName, 'readonly');
        const store = tx.objectStore(storeName);
        const req = store.getAll();

        req.onsuccess = () => {
          const rawItems: unknown[] = Array.isArray(req.result) ? req.result : [];
          const keys: string[] = [];
          for (const item of rawItems) {
            if (isEnvelope(item) && !isExpired(item.updated_at, ttlMs)) {
              keys.push(item.key);
            }
          }
          resolve(filter(keys));
        };

        req.onerror = () => {
          usingFallback = true;
          pruneMemory();
          resolve(filter(Array.from(memoryFallback.keys())));
        };
      } catch {
        usingFallback = true;
        pruneMemory();
        resolve(filter(Array.from(memoryFallback.keys())));
      }
    });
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

  const close = (): void => {
    closed = true;
    if (dbInstance !== null) {
      dbInstance.close();
      dbInstance = null;
    }
    openPromise = null;
  };

  return {
    get,
    set,
    delete: remove,
    list,
    clear,
    isUsingFallback: () => usingFallback,
    close,
  };
}

let defaultStore: DraftStore | null = null;

export function getDefaultDraftStore(): DraftStore {
  if (defaultStore === null) {
    defaultStore = createDraftStore();
  }
  return defaultStore;
}

export function saveDraft<T>(key: string, value: T): Promise<void> {
  return getDefaultDraftStore().set(key, value);
}

export function loadDraft<T>(key: string): Promise<T | null> {
  return getDefaultDraftStore().get<T>(key);
}

export function deleteDraft(key: string): Promise<void> {
  return getDefaultDraftStore().delete(key);
}

export function clearDrafts(): Promise<void> {
  return getDefaultDraftStore().clear();
}
