/**
 * Headless Web Speech API (`speechSynthesis`) read-aloud composable with
 * synchronized word-by-word highlighting, playback-rate control, and safe
 * cleanup on `onScopeDispose()`.
 */

import {
  computed,
  getCurrentScope,
  onScopeDispose,
  readonly,
  shallowRef,
} from 'vue';
import type { ComputedRef, Ref } from 'vue';
import type { OcrWord } from '../types';
import { formatTranslation, resolveTranslations } from '../utils/i18n';
import type { PartialOcrTranslations } from '../utils/i18n';

export const DEFAULT_VOICE_RATE = 1.0 as const;
export const MIN_VOICE_RATE = 0.5 as const;
export const MAX_VOICE_RATE = 2.5 as const;

export interface UseOcrVoiceProofreadOptions {
  rate?: number;
  lang?: string;
  pitch?: number;
  volume?: number;
  translations?: PartialOcrTranslations | null;
}

export interface UseOcrVoiceProofreadReturn {
  isSupported: ComputedRef<boolean>;
  isSpeaking: Readonly<Ref<boolean>>;
  isPaused: Readonly<Ref<boolean>>;
  activeWordIndex: Readonly<Ref<number | null>>;
  rate: Readonly<Ref<number>>;
  error: Readonly<Ref<string | null>>;
  setRate: (nextRate: number) => void;
  play: (words: readonly (string | OcrWord)[], startIndex?: number) => boolean;
  pause: () => void;
  resume: () => void;
  stop: () => void;
}

interface WordSpan {
  index: number;
  start: number;
  end: number;
}

function clampRate(value: number): number {
  if (!Number.isFinite(value)) {
    return DEFAULT_VOICE_RATE;
  }
  return Math.min(MAX_VOICE_RATE, Math.max(MIN_VOICE_RATE, Number(value.toFixed(2))));
}

function clampUnit(value: number | undefined, fallback: number): number {
  if (value === undefined || !Number.isFinite(value)) {
    return fallback;
  }
  return Math.min(1, Math.max(0, value));
}

function clampPitch(value: number | undefined): number {
  if (value === undefined || !Number.isFinite(value)) {
    return 1;
  }
  return Math.min(2, Math.max(0, value));
}

function getSpeechSynthesis(): SpeechSynthesis | null {
  if (typeof window === 'undefined') {
    return null;
  }

  try {
    if ('speechSynthesis' in window && Boolean(window.speechSynthesis)) {
      return window.speechSynthesis;
    }
  } catch {
    return null;
  }

  return null;
}

function checkSpeechSupport(): boolean {
  return (
    getSpeechSynthesis() !== null &&
    typeof SpeechSynthesisUtterance !== 'undefined'
  );
}

function extractWordText(entry: string | OcrWord): string {
  return (typeof entry === 'string' ? entry : entry.text).trim();
}

function buildUtterancePayload(
  words: readonly (string | OcrWord)[],
  startIndex: number,
): { text: string; spans: WordSpan[] } {
  const safeStart = Math.max(0, Math.min(words.length, Math.floor(startIndex)));
  const parts: string[] = [];
  const spans: WordSpan[] = [];
  let cursor = 0;

  for (let i = safeStart; i < words.length; i += 1) {
    const entry = words[i];
    if (entry === undefined) {
      continue;
    }
    const token = extractWordText(entry);
    if (token.length === 0) {
      continue;
    }

    if (parts.length > 0) {
      cursor += 1;
    }
    const start = cursor;
    const end = start + token.length;
    parts.push(token);
    spans.push({ index: i, start, end });
    cursor = end;
  }

  return {
    text: parts.join(' '),
    spans,
  };
}

function findWordIndexForChar(spans: readonly WordSpan[], charIndex: number): number | null {
  if (spans.length === 0) {
    return null;
  }

  let low = 0;
  let high = spans.length - 1;

  while (low <= high) {
    const mid = (low + high) >> 1;
    const span = spans[mid];
    if (span === undefined) {
      break;
    }

    if (charIndex < span.start) {
      high = mid - 1;
    } else if (charIndex >= span.end) {
      low = mid + 1;
    } else {
      return span.index;
    }
  }

  // Handle boundary firing on the space right before the next word.
  const clampedIdx = Math.min(spans.length - 1, Math.max(0, low));
  return spans[clampedIdx]?.index ?? null;
}

export function useOcrVoiceProofread(
  options: UseOcrVoiceProofreadOptions = {},
): UseOcrVoiceProofreadReturn {
  const t = resolveTranslations(options.translations);
  const isSpeaking = shallowRef<boolean>(false);
  const isPaused = shallowRef<boolean>(false);
  const activeWordIndex = shallowRef<number | null>(null);
  const rate = shallowRef<number>(clampRate(options.rate ?? DEFAULT_VOICE_RATE));
  const error = shallowRef<string | null>(null);

  const isSupported = computed<boolean>(() => checkSpeechSupport());

  let playbackSeq = 0;
  let activeUtterance: SpeechSynthesisUtterance | null = null;
  let activeWords: readonly (string | OcrWord)[] = [];
  let rateDirtyWhilePaused = false;

  const detachUtteranceHandlers = (utterance: SpeechSynthesisUtterance | null): void => {
    if (utterance === null) {
      return;
    }
    utterance.onstart = null;
    utterance.onboundary = null;
    utterance.onpause = null;
    utterance.onresume = null;
    utterance.onend = null;
    utterance.onerror = null;
  };

  const resetPlaybackState = (clearWords = true): void => {
    detachUtteranceHandlers(activeUtterance);
    activeUtterance = null;
    isSpeaking.value = false;
    isPaused.value = false;
    activeWordIndex.value = null;
    if (clearWords) {
      activeWords = [];
      rateDirtyWhilePaused = false;
    }
  };

  const stop = (): void => {
    playbackSeq += 1;
    const synth = getSpeechSynthesis();
    resetPlaybackState(true);

    if (synth !== null) {
      try {
        synth.cancel();
      } catch {
        // Ignore synthesis cancellation errors in restricted browsers.
      }
    }
  };

  const pause = (): void => {
    if (!isSpeaking.value || isPaused.value) {
      return;
    }
    const synth = getSpeechSynthesis();
    if (synth === null) {
      return;
    }

    try {
      synth.pause();
      isPaused.value = true;
    } catch (cause) {
      error.value = cause instanceof Error ? cause.message : t.voice.pause_error;
    }
  };

  const play = (words: readonly (string | OcrWord)[], startIndex = 0): boolean => {
    error.value = null;
    const synth = getSpeechSynthesis();
    if (synth === null || typeof SpeechSynthesisUtterance === 'undefined') {
      error.value = t.voice.unsupported;
      return false;
    }

    const { text, spans } = buildUtterancePayload(words, startIndex);
    if (text.length === 0 || spans.length === 0) {
      stop();
      return false;
    }

    activeWords = [...words];
    rateDirtyWhilePaused = false;
    playbackSeq += 1;
    const seq = playbackSeq;
    detachUtteranceHandlers(activeUtterance);
    activeUtterance = null;

    try {
      synth.cancel();
    } catch {
      // Ignore cancel failures before starting a new utterance.
    }

    const utterance = new SpeechSynthesisUtterance(text);
    utterance.rate = rate.value;
    utterance.pitch = clampPitch(options.pitch);
    utterance.volume = clampUnit(options.volume, 1);
    if (typeof options.lang === 'string' && options.lang.trim().length > 0) {
      utterance.lang = options.lang.trim();
    }

    utterance.onstart = () => {
      if (seq !== playbackSeq) {
        return;
      }
      isSpeaking.value = true;
      isPaused.value = false;
      activeWordIndex.value = spans[0]?.index ?? null;
    };

    utterance.onboundary = (event: SpeechSynthesisEvent) => {
      if (seq !== playbackSeq) {
        return;
      }
      const eventName: unknown = event.name;
      if (eventName === 'word' || eventName === '' || eventName === undefined) {
        const mappedIndex = findWordIndexForChar(spans, event.charIndex);
        if (mappedIndex !== null) {
          activeWordIndex.value = mappedIndex;
        }
      }
    };

    utterance.onpause = () => {
      if (seq !== playbackSeq) {
        return;
      }
      isPaused.value = true;
    };

    utterance.onresume = () => {
      if (seq !== playbackSeq) {
        return;
      }
      isPaused.value = false;
    };

    utterance.onend = () => {
      if (seq !== playbackSeq) {
        return;
      }
      resetPlaybackState(true);
    };

    utterance.onerror = (event: SpeechSynthesisErrorEvent) => {
      if (seq !== playbackSeq) {
        return;
      }
      const errCode = event.error;
      if (errCode !== 'canceled' && errCode !== 'interrupted') {
        error.value = formatTranslation(t.voice.synthesis_error, { code: errCode || 'unknown' });
      }
      resetPlaybackState(true);
    };

    activeUtterance = utterance;
    isSpeaking.value = true;
    isPaused.value = false;
    activeWordIndex.value = spans[0]?.index ?? null;

    try {
      synth.speak(utterance);
      return true;
    } catch (cause) {
      resetPlaybackState(true);
      error.value = cause instanceof Error ? cause.message : t.voice.start_error;
      return false;
    }
  };

  const setRate = (nextRate: number): void => {
    const previousRate = rate.value;
    const clamped = clampRate(nextRate);
    rate.value = clamped;
    if (clamped === previousRate || !isSpeaking.value || activeWords.length === 0) {
      return;
    }
    if (isPaused.value) {
      rateDirtyWhilePaused = true;
      return;
    }
    play(activeWords, activeWordIndex.value ?? 0);
  };

  const resume = (): void => {
    if (!isSpeaking.value || !isPaused.value) {
      return;
    }
    if (rateDirtyWhilePaused && activeWords.length > 0) {
      play(activeWords, activeWordIndex.value ?? 0);
      return;
    }
    const synth = getSpeechSynthesis();
    if (synth === null) {
      return;
    }

    try {
      synth.resume();
      isPaused.value = false;
    } catch (cause) {
      error.value = cause instanceof Error ? cause.message : t.voice.resume_error;
    }
  };

  if (getCurrentScope() !== undefined) {
    onScopeDispose(stop);
  }

  return {
    isSupported,
    isSpeaking: readonly(isSpeaking),
    isPaused: readonly(isPaused),
    activeWordIndex: readonly(activeWordIndex),
    rate: readonly(rate),
    error: readonly(error),
    setRate,
    play,
    pause,
    resume,
    stop,
  };
}
