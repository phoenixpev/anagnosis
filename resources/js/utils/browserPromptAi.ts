/**
 * Runtime feature detection and on-device completion helper for browser Prompt APIs
 * (`globalThis.LanguageModel` and legacy `globalThis.ai.languageModel`).
 * Strictly typed with ambient interface guards — zero `any` and zero outbound egress.
 */

import type {
  BrowserPromptAvailability,
  BrowserPromptCapabilityDescriptor,
  BrowserPromptResult,
} from '../types';

export interface BrowserPromptSession {
  prompt: (input: string, options?: { signal?: AbortSignal }) => Promise<string>;
  destroy?: () => void;
}

export interface BrowserPromptCreateOptions {
  signal?: AbortSignal;
  systemPrompt?: string;
  initialPrompts?: ReadonlyArray<{ role: 'system' | 'user' | 'assistant'; content: string }>;
  temperature?: number;
  topK?: number;
}

export interface BrowserPromptModelFactory {
  availability?: () => Promise<unknown>;
  capabilities?: () => Promise<unknown>;
  create: (options?: BrowserPromptCreateOptions) => Promise<BrowserPromptSession>;
}

export interface BrowserPromptOptions {
  signal?: AbortSignal;
  systemPrompt?: string;
  temperature?: number;
  topK?: number;
}

interface ResolvedFactory {
  surface: 'LanguageModel' | 'ai.languageModel';
  factory: BrowserPromptModelFactory;
}

function isObject(value: unknown): value is object {
  return typeof value === 'object' && value !== null;
}

function getOwnOrInheritedProperty(target: object, key: string): unknown {
  try {
    return Reflect.get(target, key);
  } catch {
    return undefined;
  }
}

function isModelFactory(value: unknown): value is BrowserPromptModelFactory {
  if (!isObject(value)) {
    return false;
  }

  return typeof getOwnOrInheritedProperty(value, 'create') === 'function';
}

function toSafeFactory(raw: object): BrowserPromptModelFactory {
  const availabilityProp = getOwnOrInheritedProperty(raw, 'availability');
  const capabilitiesProp = getOwnOrInheritedProperty(raw, 'capabilities');
  const createProp = getOwnOrInheritedProperty(raw, 'create');

  const createFn = createProp as (options?: BrowserPromptCreateOptions) => Promise<unknown>;
  const availabilityFn =
    typeof availabilityProp === 'function'
      ? (availabilityProp as () => Promise<unknown>)
      : undefined;
  const capabilitiesFn =
    typeof capabilitiesProp === 'function'
      ? (capabilitiesProp as () => Promise<unknown>)
      : undefined;

  return {
    availability: availabilityFn !== undefined ? () => availabilityFn.call(raw) : undefined,
    capabilities: capabilitiesFn !== undefined ? () => capabilitiesFn.call(raw) : undefined,
    create: async (options?: BrowserPromptCreateOptions): Promise<BrowserPromptSession> => {
      const created = await createFn.call(raw, options);
      if (!isObject(created) || typeof getOwnOrInheritedProperty(created, 'prompt') !== 'function') {
        throw new Error('Browser Prompt API returned an invalid session instance.');
      }

      const promptProp = getOwnOrInheritedProperty(created, 'prompt') as (
        input: string,
        opts?: { signal?: AbortSignal },
      ) => Promise<unknown>;
      const destroyProp = getOwnOrInheritedProperty(created, 'destroy');

      return {
        prompt: async (input: string, opts?: { signal?: AbortSignal }): Promise<string> => {
          const response = await promptProp.call(created, input, opts);
          if (typeof response !== 'string') {
            throw new Error('Browser Prompt API returned a non-text response.');
          }
          return response;
        },
        destroy:
          typeof destroyProp === 'function'
            ? () => {
                (destroyProp as () => void).call(created);
              }
            : undefined,
      };
    },
  };
}

function resolveFactory(): ResolvedFactory | null {
  if (typeof globalThis === 'undefined' || !isObject(globalThis)) {
    return null;
  }

  const modernCandidate = getOwnOrInheritedProperty(globalThis, 'LanguageModel');
  if (isModelFactory(modernCandidate)) {
    return {
      surface: 'LanguageModel',
      factory: toSafeFactory(modernCandidate),
    };
  }

  const aiCandidate = getOwnOrInheritedProperty(globalThis, 'ai');
  if (isObject(aiCandidate)) {
    const legacyCandidate = getOwnOrInheritedProperty(aiCandidate, 'languageModel');
    if (isModelFactory(legacyCandidate)) {
      return {
        surface: 'ai.languageModel',
        factory: toSafeFactory(legacyCandidate),
      };
    }
  }

  return null;
}

function normalizeAvailability(raw: unknown): BrowserPromptAvailability {
  if (typeof raw !== 'string') {
    return 'unavailable';
  }

  const normalized = raw.trim().toLowerCase();
  switch (normalized) {
    case 'available':
    case 'readily':
      return 'available';
    case 'downloadable':
    case 'after-download':
      return 'downloadable';
    case 'downloading':
      return 'downloading';
    case 'no':
    case 'unavailable':
    default:
      return 'unavailable';
  }
}

function createAbortError(message = 'On-device prompt aborted.'): Error {
  if (typeof DOMException === 'function') {
    return new DOMException(message, 'AbortError');
  }
  const error = new Error(message);
  error.name = 'AbortError';
  return error;
}

export function isBrowserPromptAiPresent(): boolean {
  return resolveFactory() !== null;
}

export async function detectBrowserPromptAi(): Promise<BrowserPromptCapabilityDescriptor> {
  const resolved = resolveFactory();
  if (resolved === null) {
    return {
      supported: false,
      available: false,
      availability: 'unsupported',
      api_surface: 'none',
      reason: 'This browser does not expose an on-device Prompt API.',
    };
  }

  try {
    let availability: BrowserPromptAvailability = 'unavailable';

    if (resolved.factory.availability !== undefined) {
      const rawAvailability = await resolved.factory.availability();
      availability = normalizeAvailability(rawAvailability);
    } else if (resolved.factory.capabilities !== undefined) {
      const rawCaps = await resolved.factory.capabilities();
      if (isObject(rawCaps)) {
        availability = normalizeAvailability(getOwnOrInheritedProperty(rawCaps, 'available'));
      }
    } else {
      availability = 'available';
    }

    const reason =
      availability === 'available'
        ? null
        : availability === 'downloadable'
          ? 'The on-device language model can be downloaded by the browser before use.'
          : availability === 'downloading'
            ? 'The on-device language model is currently downloading.'
            : 'The on-device language model is unavailable on this device.';

    return {
      supported: true,
      available: availability === 'available',
      availability,
      api_surface: resolved.surface,
      reason,
    };
  } catch (cause) {
    return {
      supported: true,
      available: false,
      availability: 'unavailable',
      api_surface: resolved.surface,
      reason:
        cause instanceof Error && cause.message.length > 0
          ? cause.message
          : 'Failed to inspect browser Prompt API availability.',
    };
  }
}

export async function completePromptOnDevice(
  prompt: string,
  options: BrowserPromptOptions = {},
): Promise<BrowserPromptResult> {
  const trimmedPrompt = prompt.trim();
  if (trimmedPrompt.length === 0) {
    throw new Error('Prompt text cannot be empty.');
  }

  if (options.signal?.aborted) {
    throw createAbortError();
  }

  const resolved = resolveFactory();
  if (resolved === null) {
    throw new Error('Browser on-device Prompt API is not available in this environment.');
  }

  const capability = await detectBrowserPromptAi();
  if (!capability.available) {
    throw new Error(capability.reason ?? 'Browser on-device language model is unavailable.');
  }

  if (options.signal?.aborted) {
    throw createAbortError();
  }

  const createOptions: BrowserPromptCreateOptions = {};
  if (options.signal !== undefined) {
    createOptions.signal = options.signal;
  }
  if (typeof options.systemPrompt === 'string' && options.systemPrompt.trim().length > 0) {
    const trimmedSystem = options.systemPrompt.trim();
    if (resolved.surface === 'LanguageModel') {
      createOptions.initialPrompts = [{ role: 'system', content: trimmedSystem }];
    } else {
      createOptions.systemPrompt = trimmedSystem;
    }
  }
  if (typeof options.temperature === 'number' && Number.isFinite(options.temperature)) {
    createOptions.temperature = options.temperature;
  }
  if (typeof options.topK === 'number' && Number.isFinite(options.topK)) {
    createOptions.topK = Math.max(1, Math.round(options.topK));
  }

  const startedAt =
    typeof performance !== 'undefined' && typeof performance.now === 'function'
      ? performance.now()
      : Date.now();

  const session = await resolved.factory.create(createOptions);
  const onAbort = (): void => {
    try {
      session.destroy?.();
    } catch {
      // Ignore cleanup errors on abort.
    }
  };

  if (options.signal !== undefined) {
    if (options.signal.aborted) {
      onAbort();
      throw createAbortError();
    }
    options.signal.addEventListener('abort', onAbort, { once: true });
  }

  try {
    const content = await session.prompt(
      trimmedPrompt,
      options.signal !== undefined ? { signal: options.signal } : undefined,
    );

    if (options.signal?.aborted) {
      throw createAbortError();
    }

    const finishedAt =
      typeof performance !== 'undefined' && typeof performance.now === 'function'
        ? performance.now()
        : Date.now();

    return {
      content,
      api_surface: resolved.surface,
      latency_ms: Math.max(0, Number((finishedAt - startedAt).toFixed(2))),
    };
  } finally {
    options.signal?.removeEventListener('abort', onAbort);
    try {
      session.destroy?.();
    } catch {
      // Ignore session teardown errors.
    }
  }
}
