/**
 * Client-side heuristic PII scanner mirroring PHP `Phoenixpev\Anagnosis\Support\PiiDetector`.
 * Always masks detected values in `match_preview` so raw personal data is never exposed.
 */

import type { OcrWord, PiiFinding, PiiFindingType } from '../types';
import { bboxUnion } from './geometry';

const IBAN_LENGTHS: Readonly<Record<string, number>> = {
  AD: 24,
  AE: 23,
  AL: 28,
  AT: 20,
  AZ: 28,
  BA: 20,
  BE: 16,
  BG: 22,
  BH: 22,
  BR: 29,
  BY: 28,
  CH: 21,
  CR: 22,
  CY: 28,
  CZ: 24,
  DE: 22,
  DK: 18,
  DO: 28,
  EE: 20,
  ES: 24,
  FI: 18,
  FO: 18,
  FR: 27,
  GB: 22,
  GE: 22,
  GI: 23,
  GL: 18,
  GR: 27,
  GT: 28,
  HR: 21,
  HU: 28,
  IE: 22,
  IL: 23,
  IQ: 23,
  IS: 26,
  IT: 27,
  JO: 30,
  KW: 30,
  KZ: 20,
  LB: 28,
  LC: 32,
  LI: 21,
  LT: 20,
  LU: 20,
  LV: 21,
  MC: 27,
  MD: 24,
  ME: 22,
  MK: 19,
  MR: 27,
  MT: 31,
  MU: 30,
  NL: 18,
  NO: 15,
  PK: 24,
  PL: 28,
  PS: 29,
  PT: 25,
  QA: 29,
  RO: 24,
  RS: 22,
  SA: 24,
  SE: 24,
  SI: 19,
  SK: 24,
  SM: 27,
  TN: 24,
  TR: 26,
  UA: 29,
  VA: 22,
  VG: 24,
  XK: 20,
};

type Span = readonly [number, number];

interface RegexMatchEntry {
  text: string;
  start: number;
  end: number;
}

function matchAllSpans(pattern: RegExp, text: string): RegexMatchEntry[] {
  const flags = pattern.flags.includes('g') ? pattern.flags : `${pattern.flags}g`;
  const globalRegex = new RegExp(pattern.source, flags);
  const results: RegexMatchEntry[] = [];

  for (const match of text.matchAll(globalRegex)) {
    const matchedText = match[0];
    const start = match.index;
    if (matchedText === undefined || start === undefined || matchedText.length === 0) {
      continue;
    }

    results.push({
      text: matchedText,
      start,
      end: start + matchedText.length,
    });
  }

  return results;
}

function overlaps(start: number, end: number, occupied: readonly Span[]): boolean {
  for (const [occStart, occEnd] of occupied) {
    if (start < occEnd && end > occStart) {
      return true;
    }
  }

  return false;
}

function looksLikeDate(candidate: string): boolean {
  return /^\d{4}[ \-.]\d{2}[ \-.]\d{2}$/.test(candidate) || /^\d{1,2}[ \-.]\d{1,2}[ \-.]\d{2,4}$/.test(candidate);
}

function maskEmail(email: string): string {
  const atIndex = email.indexOf('@');
  if (atIndex === -1) {
    return '***';
  }

  const local = email.slice(0, atIndex);
  const domain = email.slice(atIndex + 1);
  const firstChar = Array.from(local)[0] ?? '';

  return `${firstChar}***@${domain}`;
}

function maskIban(iban: string): string {
  const normalized = iban.replace(/[\s-]+/g, '').toUpperCase();
  if (normalized.length <= 8) {
    return '****';
  }

  return `${normalized.slice(0, 4)}****${normalized.slice(-4)}`;
}

function maskPaymentCard(card: string): string {
  const digits = card.replace(/\D+/g, '');
  if (digits.length < 4) {
    return '****';
  }

  return `**** **** **** ${digits.slice(-4)}`;
}

function maskNationalId(value: string): string {
  if (/^\d{3}-\d{2}-\d{4}$/.test(value)) {
    return `***-**-${value.slice(-4)}`;
  }

  const compact = value.replace(/\s+/g, '').toUpperCase();
  if (compact.length >= 3) {
    return `${compact.slice(0, 2)}****${compact.slice(-1)}`;
  }

  return '****';
}

function maskPhone(phone: string): string {
  const digits = phone.replace(/\D+/g, '');
  const suffix = digits.length >= 3 ? digits.slice(-3) : '***';

  if (phone.startsWith('+')) {
    return `+${digits.slice(0, 2)}***${suffix}`;
  }

  return `***-***-${suffix}`;
}

export function maskPii(type: PiiFindingType, value: string): string {
  const trimmed = value.trim();

  switch (type) {
    case 'email':
      return maskEmail(trimmed);
    case 'iban':
      return maskIban(trimmed);
    case 'payment_card':
      return maskPaymentCard(trimmed);
    case 'national_id':
      return maskNationalId(trimmed);
    case 'phone':
      return maskPhone(trimmed);
    default:
      return '***';
  }
}

function normalizeIbanCandidate(candidate: string): string | null {
  const normalized = candidate.replace(/[\s-]+/g, '').toUpperCase();
  if (!/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/.test(normalized)) {
    return null;
  }

  const country = normalized.slice(0, 2);
  const expectedLength = IBAN_LENGTHS[country];
  if (expectedLength === undefined || normalized.length !== expectedLength) {
    return null;
  }

  return normalized;
}

export function isValidIban(candidate: string): boolean {
  const normalized = normalizeIbanCandidate(candidate);
  if (normalized === null) {
    return false;
  }

  const rearranged = normalized.slice(4) + normalized.slice(0, 4);
  let remainder = 0;

  for (let i = 0; i < rearranged.length; i += 1) {
    const code = rearranged.charCodeAt(i);
    if (code >= 65 && code <= 90) {
      const expanded = code - 55;
      remainder = (remainder * 100 + expanded) % 97;
    } else if (code >= 48 && code <= 57) {
      remainder = (remainder * 10 + (code - 48)) % 97;
    } else {
      return false;
    }
  }

  return remainder === 1;
}

export function isValidLuhn(candidate: string): boolean {
  const digits = candidate.replace(/[\s-]+/g, '');
  if (!/^\d{13,19}$/.test(digits)) {
    return false;
  }

  // Reject trivial repeated-digit strings such as 0000000000000.
  if (/^(\d)\1+$/.test(digits)) {
    return false;
  }

  let sum = 0;
  let shouldDouble = false;

  for (let i = digits.length - 1; i >= 0; i -= 1) {
    const charCode = digits.charCodeAt(i);
    let digit = charCode - 48;

    if (shouldDouble) {
      digit *= 2;
      if (digit > 9) {
        digit -= 9;
      }
    }

    sum += digit;
    shouldDouble = !shouldDouble;
  }

  return sum % 10 === 0;
}

function collectIbans(
  text: string,
  page: number,
  findings: PiiFinding[],
  occupied: Span[],
  rejectedIbanSpans: Span[],
): void {
  const pattern = /\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){2,7}(?:[ ]?[A-Z0-9]{1,4})?\b/g;

  for (const entry of matchAllSpans(pattern, text)) {
    if (overlaps(entry.start, entry.end, occupied)) {
      continue;
    }

    if (!isValidIban(entry.text)) {
      // Reserve structurally valid IBAN spans that fail mod-97 so collectPhones
      // does not misclassify their trailing digit groups as phone numbers.
      if (normalizeIbanCandidate(entry.text) !== null) {
        rejectedIbanSpans.push([entry.start, entry.end]);
      }
      continue;
    }

    occupied.push([entry.start, entry.end]);
    findings.push({
      type: 'iban',
      match_preview: maskIban(entry.text),
      start_offset: entry.start,
      end_offset: entry.end,
      page,
      bbox: null,
      confidence: 0.99,
    });
  }
}

function collectPaymentCards(
  text: string,
  page: number,
  findings: PiiFinding[],
  occupied: Span[],
): void {
  const pattern = /(?<!\d)(?:\d{4}[ -]){3}\d{1,7}(?!\d)|(?<!\d)\d{4}[ -]\d{6}[ -]\d{4,5}(?!\d)|(?<!\d)\d{13,19}(?!\d)/g;

  for (const entry of matchAllSpans(pattern, text)) {
    if (!isValidLuhn(entry.text) || overlaps(entry.start, entry.end, occupied)) {
      continue;
    }

    occupied.push([entry.start, entry.end]);
    findings.push({
      type: 'payment_card',
      match_preview: maskPaymentCard(entry.text),
      start_offset: entry.start,
      end_offset: entry.end,
      page,
      bbox: null,
      confidence: 0.98,
    });
  }
}

function collectEmails(text: string, page: number, findings: PiiFinding[], occupied: Span[]): void {
  const pattern = /\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,24}\b/g;

  for (const entry of matchAllSpans(pattern, text)) {
    if (overlaps(entry.start, entry.end, occupied)) {
      continue;
    }

    occupied.push([entry.start, entry.end]);
    findings.push({
      type: 'email',
      match_preview: maskEmail(entry.text),
      start_offset: entry.start,
      end_offset: entry.end,
      page,
      bbox: null,
      confidence: 0.99,
    });
  }
}

function collectNationalIds(
  text: string,
  page: number,
  findings: PiiFinding[],
  occupied: Span[],
): void {
  const specs: ReadonlyArray<{ pattern: RegExp; confidence: number }> = [
    {
      // US Social Security Number format excluding reserved/invalid prefixes.
      pattern: /(?<!\d)(?!000|666|9\d{2})\d{3}-(?!00)\d{2}-(?!0000)\d{4}(?!\d)/g,
      confidence: 0.96,
    },
    {
      // UK National Insurance Number format excluding invalid prefixes.
      pattern: /\b(?!BG|GB|NK|KN|TN|NT|ZZ)[A-CEGHJ-PR-TW-Z][A-CEGHJ-NPR-TW-Z][ ]?\d{2}[ ]?\d{2}[ ]?\d{2}[ ]?[A-D]\b/gi,
      confidence: 0.95,
    },
  ];

  for (const spec of specs) {
    for (const entry of matchAllSpans(spec.pattern, text)) {
      if (overlaps(entry.start, entry.end, occupied)) {
        continue;
      }

      occupied.push([entry.start, entry.end]);
      findings.push({
        type: 'national_id',
        match_preview: maskNationalId(entry.text),
        start_offset: entry.start,
        end_offset: entry.end,
        page,
        bbox: null,
        confidence: spec.confidence,
      });
    }
  }
}

function collectPhones(
  text: string,
  page: number,
  findings: PiiFinding[],
  occupied: Span[],
  rejectedIbanSpans: readonly Span[],
): void {
  const pattern =
    /(?<![\dA-Za-z])(?:\+\d{1,3}[ \-.]?(?:\(\d{1,4}\)[ \-.]?)?|\(\d{2,5}\)[ \-.]?|\d{2,5}[ \-.])\d{2,5}(?:[ \-.]\d{2,5}){1,3}(?![\dA-Za-z])/g;

  for (const entry of matchAllSpans(pattern, text)) {
    const trimmed = entry.text.trim();
    if (trimmed === '' || looksLikeDate(trimmed)) {
      continue;
    }

    const digitsOnly = trimmed.replace(/\D+/g, '');
    const digitCount = digitsOnly.length;

    if (digitCount < 7 || digitCount > 15) {
      continue;
    }

    // Require either a leading '+' / parentheses or >= 10 digits for bare separator strings.
    if (!trimmed.startsWith('+') && !trimmed.includes('(') && digitCount < 10) {
      continue;
    }

    if (
      overlaps(entry.start, entry.end, occupied) ||
      overlaps(entry.start, entry.end, rejectedIbanSpans)
    ) {
      continue;
    }

    occupied.push([entry.start, entry.end]);
    findings.push({
      type: 'phone',
      match_preview: maskPhone(trimmed),
      start_offset: entry.start,
      end_offset: entry.end,
      page,
      bbox: null,
      confidence: trimmed.startsWith('+') ? 0.92 : 0.82,
    });
  }
}

export function scanPii(text: string, page = 1): PiiFinding[] {
  if (text === '') {
    return [];
  }

  const findings: PiiFinding[] = [];
  const occupied: Span[] = [];
  const rejectedIbanSpans: Span[] = [];

  // Higher-specificity detectors run first so overlapping matches deduplicate deterministically.
  collectIbans(text, page, findings, occupied, rejectedIbanSpans);
  collectPaymentCards(text, page, findings, occupied);
  collectEmails(text, page, findings, occupied);
  collectNationalIds(text, page, findings, occupied);
  collectPhones(text, page, findings, occupied, rejectedIbanSpans);

  findings.sort((a, b) => a.start_offset - b.start_offset);

  return findings;
}

export function scanWordsForPii(words: readonly OcrWord[], page = 1): PiiFinding[] {
  if (words.length === 0) {
    return [];
  }

  const wordSpans: Array<{ word: OcrWord; start: number; end: number }> = [];
  let combined = '';

  for (const word of words) {
    if (combined.length > 0) {
      combined += ' ';
    }

    const start = combined.length;
    combined += word.text;
    wordSpans.push({ word, start, end: combined.length });
  }

  const findings = scanPii(combined, page);

  return findings.map((finding) => {
    const overlappingBoxes = wordSpans
      .filter((span) => span.start < finding.end_offset && span.end > finding.start_offset)
      .map((span) => span.word.bbox);

    return {
      ...finding,
      bbox: bboxUnion(overlappingBoxes),
    };
  });
}
