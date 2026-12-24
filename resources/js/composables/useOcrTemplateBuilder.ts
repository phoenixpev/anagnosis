/**
 * Headless deterministic template builder composable with zone CRUD,
 * ReDoS-guarded regex testing, client-side PII anchor warnings via `piiScanner`,
 * save, regression simulation, and portable Template Pack import/export.
 */

import {
  computed,
  getCurrentScope,
  onScopeDispose,
  readonly,
  ref,
  shallowRef,
  toValue,
} from 'vue';
import type { ComputedRef, DeepReadonly, MaybeRef, Ref } from 'vue';
import type {
  BoundingBox,
  OcrProfile,
  OcrTemplateData,
  OcrTemplateDefinition,
  OcrTemplateZone,
  OcrWord,
  PiiFinding,
  TemplateMode,
  TemplatePack,
  TemplatePackTemplate,
  TemplateSimulationReport,
  TransformType,
  ZoneDirection,
  ZoneType,
} from '../types';
import { bboxIntersection, clampBbox } from '../utils/geometry';
import {
  DEFAULT_OCR_PREFIX,
  isAbortError,
  joinOcrUrl,
  ocrFetch,
  ocrFetchJson,
} from '../utils/http';
import { scanPii } from '../utils/piiScanner';

export const TEMPLATE_REGEX_MAX_LENGTH = 256 as const;
export const TEMPLATE_PACK_FORMAT = 'phoenixpev.anagnosis.template_pack' as const;

export interface RegexSafetyResult {
  safe: boolean;
  reason: string | null;
}

export interface RegexTestResult {
  matches: string[];
  matchedWords: OcrWord[];
  error: string | null;
}

export interface ZonePiiWarning {
  zone_id: string;
  label: string;
  findings: PiiFinding[];
}

export interface ImportPackResult {
  ok: boolean;
  pack: TemplatePack | null;
  errors: string[];
}

export interface UseOcrTemplateBuilderOptions {
  prefix?: string;
  words?: MaybeRef<readonly OcrWord[]>;
  activePage?: MaybeRef<number>;
}

export interface UseOcrTemplateBuilderReturn {
  template: DeepReadonly<Ref<OcrTemplateData>>;
  zones: ComputedRef<readonly OcrTemplateZone[]>;
  selectedZoneId: Readonly<Ref<string | null>>;
  piiWarnings: ComputedRef<ZonePiiWarning[]>;
  simulationReport: DeepReadonly<Ref<TemplateSimulationReport | null>>;
  isSaving: Readonly<Ref<boolean>>;
  isSimulating: Readonly<Ref<boolean>>;
  error: Readonly<Ref<string | null>>;
  setTemplate: (next: OcrTemplateData) => void;
  reset: () => void;
  updateMeta: (
    patch: Partial<
      Pick<
        OcrTemplateData,
        'slug' | 'name' | 'description' | 'target_key' | 'ocr_profile' | 'mode' | 'filename_pattern' | 'auto_tags' | 'is_active'
      >
    >,
  ) => void;
  selectZone: (id: string | null) => void;
  addZone: (zone: OcrTemplateZone) => OcrTemplateZone;
  updateZone: (id: string, patch: Partial<OcrTemplateZone>) => void;
  removeZone: (id: string) => void;
  testFieldRegex: (zoneId: string, words: readonly OcrWord[]) => RegexTestResult;
  save: () => Promise<OcrTemplateData | null>;
  simulate: (draft?: OcrTemplateDefinition) => Promise<TemplateSimulationReport | null>;
  exportPack: () => TemplatePack;
  importPack: (raw: string | unknown) => ImportPackResult;
}

const VALID_ZONE_TYPES = new Set<ZoneType>([
  'anchor',
  'negative_anchor',
  'field',
  'repeating_group',
  'redaction',
  'margin_mask',
  'checkbox',
  'signature',
  'comb_field',
  'color_badge',
  'barcode',
]);

const VALID_PROFILES = new Set<OcrProfile>([
  'fast_draft',
  'balanced',
  'mobile_photo',
  'thermal_receipt',
  'book_page',
  'screenshot',
  'archival_high_accuracy',
]);

const VALID_MODES = new Set<TemplateMode>(['standard', 'per_page', 'classification_only']);

const VALID_DIRECTIONS: ReadonlySet<string> = new Set<ZoneDirection>([
  'right_of',
  'below',
  'left_of',
  'above',
]);

const VALID_TRANSFORM_TYPES: ReadonlySet<string> = new Set<TransformType>([
  'trim',
  'uppercase',
  'lowercase',
  'strip_whitespace',
  'digits_only',
  'collapse_spaces',
  'replace',
  'regex_extract',
  'strip_prefix',
  'strip_suffix',
  'split_take',
]);

const ALLOWED_ZONE_KEYS = new Set([
  'id',
  'type',
  'key',
  'label',
  'page_target',
  'bbox',
  'text',
  'weight',
  'required',
  'fuzzy_tolerance',
  'strategy',
  'anchor_text',
  'direction',
  'pattern',
  'capture_group',
  'target_field_path',
  'transforms',
  'fallbacks',
  'zonal_reocr',
  'dual_profile_check',
  'when',
  'columns',
  'skip_header_rows',
  'stop_pattern',
  'max_distance',
  'options',
]);

const FORBIDDEN_PACK_KEYS = new Set([
  'image',
  'image_data',
  'base64',
  'data_url',
  'script',
  'code',
  'eval',
  'function',
  'handler',
  'php',
  'js',
]);

function createEmptyTemplate(): OcrTemplateData {
  return {
    id: null,
    slug: '',
    name: '',
    description: null,
    parent_template_id: null,
    target_key: null,
    ocr_profile: 'balanced',
    mode: 'standard',
    schema_version: 1,
    version: 1,
    definition: {
      zones: [],
    },
    filename_pattern: null,
    auto_tags: [],
    auto_approve_config: null,
    is_active: true,
    match_count: 0,
    manual_override_rate: 0,
    owner_scope_key: 'global',
    owner_type: null,
    owner_id: null,
  };
}

function cloneTemplate(data: OcrTemplateData): OcrTemplateData {
  return {
    ...data,
    auto_tags: [...data.auto_tags],
    auto_approve_config:
      data.auto_approve_config === null ? null : { ...data.auto_approve_config },
    definition: {
      ...data.definition,
      margin_mask:
        data.definition.margin_mask === undefined
          ? undefined
          : { ...data.definition.margin_mask },
      visual_hashes:
        data.definition.visual_hashes === undefined
          ? undefined
          : { ...data.definition.visual_hashes },
      zones: (data.definition.zones ?? []).map((zone) => ({
        ...zone,
        bbox: { ...zone.bbox },
        transforms: zone.transforms?.map((t) => ({ ...t })),
        fallbacks: zone.fallbacks?.map((f) => ({
          ...f,
          bbox: f.bbox != null ? { ...f.bbox } : f.bbox,
          transforms: f.transforms?.map((t) => ({ ...t })),
        })),
        columns:
          zone.columns == null
            ? zone.columns
            : zone.columns.map((c) => ({
                ...c,
                bbox: c.bbox != null ? { ...c.bbox } : c.bbox,
                transforms: c.transforms?.map((t) => ({ ...t })),
              })),
      })),
    },
  };
}

function splitTopLevelAlternation(body: string): string[] {
  const branches: string[] = [];
  let start = 0;
  let nestedDepth = 0;

  for (let i = 0; i < body.length; i += 1) {
    const ch = body[i];
    if (ch === '\\') {
      i += 1;
      continue;
    }
    if (ch === '[') {
      while (i + 1 < body.length) {
        i += 1;
        if (body[i] === '\\') {
          i += 1;
          continue;
        }
        if (body[i] === ']') {
          break;
        }
      }
      continue;
    }
    if (ch === '(') {
      nestedDepth += 1;
    } else if (ch === ')' && nestedDepth > 0) {
      nestedDepth -= 1;
    } else if (ch === '|' && nestedDepth === 0) {
      branches.push(body.slice(start, i));
      start = i + 1;
    }
  }

  branches.push(body.slice(start));
  return branches;
}

function stripNonCapturingPrefix(body: string): string {
  if (body.startsWith('?:') || body.startsWith('?>')) {
    return body.slice(2);
  }
  const namedMatch = /^\?<[^>]+>/.exec(body);
  if (namedMatch !== null) {
    return body.slice(namedMatch[0].length);
  }
  return body;
}

function extractLeadingCharClass(branch: string): { wildcard: boolean; chars: Set<string>; shorthand: string | null; literal: string } | null {
  if (branch.length === 0) {
    return null;
  }

  if (branch[0] === '.') {
    return { wildcard: true, chars: new Set(), shorthand: null, literal: '' };
  }

  if (branch[0] === '\\' && branch.length >= 2) {
    const esc = branch[1] ?? '';
    if (esc === 'w' || esc === 'd' || esc === 's' || esc === 'W' || esc === 'D' || esc === 'S') {
      return { wildcard: false, chars: new Set(), shorthand: esc, literal: '' };
    }
    return { wildcard: false, chars: new Set([esc]), shorthand: null, literal: esc };
  }

  if (branch[0] === '[') {
    const chars = new Set<string>();
    let i = 1;
    let negated = false;
    if (branch[i] === '^') {
      negated = true;
      i += 1;
    }
    if (negated) {
      return { wildcard: true, chars: new Set(), shorthand: null, literal: '' };
    }
    while (i < branch.length && branch[i] !== ']') {
      const ch = branch[i];
      if (ch === '\\' && i + 1 < branch.length) {
        const esc = branch[i + 1] ?? '';
        if (esc === 'w' || esc === 'd' || esc === 's' || esc === 'W' || esc === 'D' || esc === 'S') {
          return { wildcard: false, chars: new Set(), shorthand: esc, literal: '' };
        }
        chars.add(esc);
        i += 2;
        continue;
      }
      if (branch[i + 1] === '-' && i + 2 < branch.length && branch[i + 2] !== ']') {
        const startCode = branch.charCodeAt(i);
        const endCode = branch.charCodeAt(i + 2);
        const limit = Math.min(endCode, startCode + 128);
        for (let code = startCode; code <= limit; code += 1) {
          chars.add(String.fromCharCode(code));
        }
        i += 3;
        continue;
      }
      if (ch !== undefined) {
        chars.add(ch);
      }
      i += 1;
    }
    return { wildcard: false, chars, shorthand: null, literal: '' };
  }

  const first = branch[0] ?? '';
  if (first === '(' || first === '^' || first === '$') {
    return { wildcard: true, chars: new Set(), shorthand: null, literal: '' };
  }

  return { wildcard: false, chars: new Set([first]), shorthand: null, literal: first };
}

function shorthandOverlapsChar(shorthand: string, ch: string): boolean {
  if (shorthand === 'd') return /[0-9]/.test(ch);
  if (shorthand === 'w') return /[A-Za-z0-9_]/.test(ch);
  if (shorthand === 's') return /\s/.test(ch);
  if (shorthand === 'D') return !/[0-9]/.test(ch);
  if (shorthand === 'W') return !/[A-Za-z0-9_]/.test(ch);
  if (shorthand === 'S') return !/\s/.test(ch);
  return false;
}

function shorthandsOverlap(a: string, b: string): boolean {
  if (a === b) return true;
  const pair = [a, b].sort().join('');
  if (pair === 'dD' || pair === 'sS' || pair === 'wW') return false;
  if (pair === 'ds' || pair === 'sw') return false;
  return true;
}

function isPlainLiteral(branch: string): boolean {
  return !/[\\.[()+*?{^$]/.test(branch);
}

function alternationBranchesOverlap(branches: readonly string[]): boolean {
  for (let i = 0; i < branches.length; i += 1) {
    const a = branches[i] ?? '';
    if (a.length === 0) {
      return true;
    }

    for (let j = i + 1; j < branches.length; j += 1) {
      const b = branches[j] ?? '';
      if (b.length === 0 || a === b) {
        return true;
      }

      if (isPlainLiteral(a) && isPlainLiteral(b)) {
        if (a.startsWith(b) || b.startsWith(a)) {
          return true;
        }
        continue;
      }

      const leadA = extractLeadingCharClass(a);
      const leadB = extractLeadingCharClass(b);
      if (leadA === null || leadB === null || leadA.wildcard || leadB.wildcard) {
        return true;
      }

      if (leadA.shorthand !== null && leadB.shorthand !== null) {
        if (shorthandsOverlap(leadA.shorthand, leadB.shorthand)) {
          return true;
        }
        continue;
      }

      if (leadA.shorthand !== null) {
        for (const ch of leadB.chars) {
          if (shorthandOverlapsChar(leadA.shorthand, ch)) {
            return true;
          }
        }
        continue;
      }

      if (leadB.shorthand !== null) {
        for (const ch of leadA.chars) {
          if (shorthandOverlapsChar(leadB.shorthand, ch)) {
            return true;
          }
        }
        continue;
      }

      for (const ch of leadA.chars) {
        if (leadB.chars.has(ch)) {
          return true;
        }
      }
    }
  }

  return false;
}

/**
 * Guards user-supplied template regexes against catastrophic backtracking (ReDoS)
 * and enforces the canonical 256-character limit from spec §3.7G.
 */
export function checkRegexSafety(pattern: string): RegexSafetyResult {
  if (pattern.length === 0) {
    return { safe: false, reason: 'Regex pattern cannot be empty.' };
  }

  if (pattern.length > TEMPLATE_REGEX_MAX_LENGTH) {
    return {
      safe: false,
      reason: `Regex exceeds maximum allowed length of ${TEMPLATE_REGEX_MAX_LENGTH} characters.`,
    };
  }

  // Reject backreferences that can trigger exponential matching.
  if (/\\[1-9]/.test(pattern)) {
    return { safe: false, reason: 'Backreferences are not permitted in template regexes.' };
  }

  // Detect nested quantifiers and overlapping quantified alternations (e.g. `(a+)+`, `(a|aa)+`, `([a-z]*){2,}`).
  let depth = 0;
  const groupHasQuantifier: boolean[] = [];
  const groupStartIndex: number[] = [];

  for (let i = 0; i < pattern.length; i += 1) {
    const ch = pattern[i];
    if (ch === '\\') {
      i += 1;
      continue;
    }

    if (ch === '[') {
      while (i + 1 < pattern.length) {
        i += 1;
        if (pattern[i] === '\\') {
          i += 1;
          continue;
        }
        if (pattern[i] === ']') {
          break;
        }
      }
      continue;
    }

    if (ch === '(') {
      depth += 1;
      groupHasQuantifier[depth] = false;
      groupStartIndex[depth] = i;
      continue;
    }

    if (ch === '+' || ch === '*') {
      if (depth > 0) {
        groupHasQuantifier[depth] = true;
      }
      continue;
    }

    if (ch === '{') {
      const rest = pattern.slice(i);
      const braceMatch = /^\{(\d+)(?:,(\d*))?\}/.exec(rest);
      if (braceMatch !== null) {
        const minRepeat = Number.parseInt(braceMatch[1] ?? '0', 10);
        const maxStr = braceMatch[2];
        const maxRepeat =
          maxStr === undefined ? minRepeat : maxStr === '' ? Number.POSITIVE_INFINITY : Number.parseInt(maxStr, 10);

        if (minRepeat > 100 || (Number.isFinite(maxRepeat) && maxRepeat > 100)) {
          return { safe: false, reason: 'Regex repetition quantifier exceeds safe limit (100).' };
        }

        if (depth > 0 && minRepeat !== maxRepeat) {
          groupHasQuantifier[depth] = true;
        }
        i += braceMatch[0].length - 1;
      }
      continue;
    }

    if (ch === ')' && depth > 0) {
      const innerQuantified = groupHasQuantifier[depth] === true;
      const openIdx = groupStartIndex[depth] ?? 0;
      groupHasQuantifier[depth] = false;
      groupStartIndex[depth] = 0;
      depth -= 1;

      const nextCh = pattern[i + 1];
      const braceOuter = nextCh === '{' ? /^\{\d+(?:,\d*)?\}/.exec(pattern.slice(i + 1)) : null;
      const hasOuterQuantifier = nextCh === '+' || nextCh === '*' || braceOuter !== null;

      if (hasOuterQuantifier) {
        if (innerQuantified) {
          return {
            safe: false,
            reason: 'Nested quantifiers are rejected to prevent ReDoS backtracking.',
          };
        }

        const rawBody = stripNonCapturingPrefix(pattern.slice(openIdx + 1, i));
        const branches = splitTopLevelAlternation(rawBody);
        if (branches.length > 1 && alternationBranchesOverlap(branches)) {
          return {
            safe: false,
            reason: 'Overlapping alternation inside a quantified group is rejected to prevent ReDoS backtracking.',
          };
        }
      }

      if (hasOuterQuantifier && depth > 0) {
        groupHasQuantifier[depth] = true;
      }
    }
  }

  try {
    new RegExp(pattern, 'u');
  } catch (cause) {
    return {
      safe: false,
      reason: cause instanceof Error ? cause.message : 'Invalid regular expression syntax.',
    };
  }

  return { safe: true, reason: null };
}

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isNormalizedBbox(value: unknown): value is BoundingBox {
  if (!isPlainRecord(value)) {
    return false;
  }

  const x = value['x'];
  const y = value['y'];
  const w = value['w'];
  const h = value['h'];

  return (
    typeof x === 'number' &&
    typeof y === 'number' &&
    typeof w === 'number' &&
    typeof h === 'number' &&
    Number.isFinite(x) &&
    Number.isFinite(y) &&
    Number.isFinite(w) &&
    Number.isFinite(h) &&
    x >= 0 &&
    x <= 1 &&
    y >= 0 &&
    y <= 1 &&
    w >= 0 &&
    w <= 1 &&
    h >= 0 &&
    h <= 1 &&
    x + w <= 1.0001 &&
    y + h <= 1.0001
  );
}

function findForbiddenKeys(value: unknown, path: string, errors: string[]): void {
  if (Array.isArray(value)) {
    value.forEach((item, index) => findForbiddenKeys(item, `${path}[${index}]`, errors));
    return;
  }

  if (!isPlainRecord(value)) {
    return;
  }

  for (const [key, nested] of Object.entries(value)) {
    const lowerKey = key.toLowerCase();
    if (FORBIDDEN_PACK_KEYS.has(lowerKey)) {
      errors.push(`Forbidden key "${path}.${key}" is not allowed in a portable Template Pack.`);
    } else if (typeof nested === 'string' && /^data:image\//i.test(nested.trim())) {
      errors.push(`Embedded image data URL at "${path}.${key}" is not allowed in a Template Pack.`);
    } else {
      findForbiddenKeys(nested, `${path}.${key}`, errors);
    }
  }
}

function isUnitIntervalNumber(value: unknown): value is number {
  return typeof value === 'number' && Number.isFinite(value) && value >= 0 && value <= 1;
}

function validateTransformsList(transforms: unknown, path: string, errors: string[]): void {
  if (!Array.isArray(transforms)) {
    errors.push(`${path} must be a list of transform objects.`);
    return;
  }

  transforms.forEach((transform, index) => {
    if (!isPlainRecord(transform)) {
      errors.push(`${path}[${index}] must be an object.`);
      return;
    }

    const type = transform['type'];
    if (typeof type !== 'string' || !VALID_TRANSFORM_TYPES.has(type)) {
      errors.push(`${path}[${index}].type must be an allowlisted transform type.`);
      return;
    }

    if (type === 'regex_extract') {
      const pattern = transform['pattern'];
      if (typeof pattern !== 'string') {
        errors.push(`${path}[${index}].pattern must be a string.`);
      } else {
        const safety = checkRegexSafety(pattern);
        if (!safety.safe) {
          errors.push(`${path}[${index}].pattern is unsafe: ${safety.reason}`);
        }
      }
    }
  });
}

function validateColumnsList(columns: unknown, path: string, errors: string[]): void {
  if (!Array.isArray(columns)) {
    errors.push(`${path} must be a list of column objects.`);
    return;
  }

  columns.forEach((column, index) => {
    if (!isPlainRecord(column)) {
      errors.push(`${path}[${index}] must be an object.`);
      return;
    }

    const key = column['key'];
    if (typeof key !== 'string' || key.trim().length === 0) {
      errors.push(`${path}[${index}].key must be a non-empty string.`);
    }

    if ('bbox' in column && column['bbox'] !== null && column['bbox'] !== undefined) {
      if (!isNormalizedBbox(column['bbox'])) {
        errors.push(`${path}[${index}].bbox must be normalized within [0, 1].`);
      }
    } else {
      const x = column['x'];
      const w = column['w'];
      if (!isUnitIntervalNumber(x)) {
        errors.push(`${path}[${index}].x must be a finite number in [0.0, 1.0].`);
      }
      if (!isUnitIntervalNumber(w)) {
        errors.push(`${path}[${index}].w must be a finite number in [0.0, 1.0].`);
      }
      if (isUnitIntervalNumber(x) && isUnitIntervalNumber(w) && x + w > 1.0001) {
        errors.push(`${path}[${index}] horizontal span x + w must not exceed 1.0.`);
      }
    }

    if ('transforms' in column && column['transforms'] !== undefined) {
      validateTransformsList(column['transforms'], `${path}[${index}].transforms`, errors);
    }
  });
}

function zoneMatchesPage(zone: OcrTemplateZone, pageNumber: number): boolean {
  if (zone.page_target === null || zone.page_target === undefined) {
    return true;
  }
  return zone.page_target === pageNumber;
}

export function useOcrTemplateBuilder(
  initial?: OcrTemplateData | null,
  options: UseOcrTemplateBuilderOptions = {},
): UseOcrTemplateBuilderReturn {
  const prefix = options.prefix ?? DEFAULT_OCR_PREFIX;

  const template = ref<OcrTemplateData>(
    initial !== undefined && initial !== null ? cloneTemplate(initial) : createEmptyTemplate(),
  );
  const selectedZoneId = shallowRef<string | null>(null);
  const simulationReport = shallowRef<TemplateSimulationReport | null>(null);
  const isSaving = shallowRef<boolean>(false);
  const isSimulating = shallowRef<boolean>(false);
  const error = shallowRef<string | null>(null);

  const zones = computed<readonly OcrTemplateZone[]>(() => template.value.definition.zones ?? []);

  const piiWarnings = computed<ZonePiiWarning[]>(() => {
    const warnings: ZonePiiWarning[] = [];
    const words = toValue(options.words) ?? [];
    const activePage = toValue(options.activePage) ?? 1;

    for (const zone of zones.value) {
      if (zone.type !== 'anchor' && zone.type !== 'negative_anchor') {
        continue;
      }

      const findings: PiiFinding[] = [];
      if (typeof zone.text === 'string' && zone.text.trim().length > 0) {
        findings.push(...scanPii(zone.text, activePage));
      }

      if (words.length > 0 && zoneMatchesPage(zone, activePage)) {
        const overlappingText = words
          .filter((word) => bboxIntersection(zone.bbox, word.bbox) !== null)
          .map((word) => word.text)
          .join(' ');

        if (overlappingText.length > 0) {
          const regionFindings = scanPii(overlappingText, activePage);
          for (const finding of regionFindings) {
            const alreadyPresent = findings.some(
              (existing) =>
                existing.type === finding.type &&
                existing.match_preview === finding.match_preview,
            );
            if (!alreadyPresent) {
              findings.push(finding);
            }
          }
        }
      }

      if (findings.length > 0) {
        warnings.push({
          zone_id: zone.id,
          label: zone.label,
          findings,
        });
      }
    }

    return warnings;
  });

  let saveController: AbortController | null = null;
  let simulateController: AbortController | null = null;

  const abortRequests = (): void => {
    saveController?.abort();
    saveController = null;
    simulateController?.abort();
    simulateController = null;
  };

  const reset = (): void => {
    abortRequests();
    template.value = createEmptyTemplate();
    selectedZoneId.value = null;
    simulationReport.value = null;
    isSaving.value = false;
    isSimulating.value = false;
    error.value = null;
  };

  const setTemplate = (next: OcrTemplateData): void => {
    template.value = cloneTemplate(next);
    if (
      selectedZoneId.value !== null &&
      !(next.definition.zones ?? []).some((z) => z.id === selectedZoneId.value)
    ) {
      selectedZoneId.value = null;
    }
  };

  const updateMeta = (
    patch: Partial<
      Pick<
        OcrTemplateData,
        'slug' | 'name' | 'description' | 'target_key' | 'ocr_profile' | 'mode' | 'filename_pattern' | 'auto_tags' | 'is_active'
      >
    >,
  ): void => {
    template.value = {
      ...template.value,
      ...patch,
      auto_tags: patch.auto_tags !== undefined ? [...patch.auto_tags] : template.value.auto_tags,
    };
  };

  const selectZone = (id: string | null): void => {
    selectedZoneId.value = id;
  };

  const addZone = (zone: OcrTemplateZone): OcrTemplateZone => {
    const normalizedZone: OcrTemplateZone = {
      ...zone,
      bbox: clampBbox(zone.bbox),
    };

    template.value = {
      ...template.value,
      definition: {
        ...template.value.definition,
        zones: [...(template.value.definition.zones ?? []), normalizedZone],
      },
    };
    selectedZoneId.value = normalizedZone.id;
    return normalizedZone;
  };

  const updateZone = (id: string, patch: Partial<OcrTemplateZone>): void => {
    const currentZones = template.value.definition.zones ?? [];
    template.value = {
      ...template.value,
      definition: {
        ...template.value.definition,
        zones: currentZones.map((zone) => {
          if (zone.id !== id) {
            return zone;
          }
          return {
            ...zone,
            ...patch,
            bbox: patch.bbox !== undefined ? clampBbox(patch.bbox) : zone.bbox,
          };
        }),
      },
    };
  };

  const removeZone = (id: string): void => {
    const currentZones = template.value.definition.zones ?? [];
    template.value = {
      ...template.value,
      definition: {
        ...template.value.definition,
        zones: currentZones.filter((zone) => zone.id !== id),
      },
    };

    if (selectedZoneId.value === id) {
      selectedZoneId.value = null;
    }
  };

  const testFieldRegex = (zoneId: string, words: readonly OcrWord[]): RegexTestResult => {
    const zone = zones.value.find((item) => item.id === zoneId);
    if (zone === undefined) {
      return { matches: [], matchedWords: [], error: `Zone "${zoneId}" not found.` };
    }

    const pattern = zone.pattern ?? '';
    const safety = checkRegexSafety(pattern);
    if (!safety.safe) {
      return { matches: [], matchedWords: [], error: safety.reason };
    }

    const regionWords = words.filter((word) => bboxIntersection(zone.bbox, word.bbox) !== null);
    const haystackWords = regionWords.length > 0 ? regionWords : words;

    const spans: Array<{ word: OcrWord; start: number; end: number }> = [];
    let text = '';
    for (const word of haystackWords) {
      if (text.length > 0) {
        text += ' ';
      }
      const start = text.length;
      text += word.text;
      spans.push({ word, start, end: text.length });
    }

    try {
      const regex = new RegExp(pattern, 'gu');
      const matches: string[] = [];
      const matchedWordSet = new Set<OcrWord>();
      const MAX_MATCHES = 100;

      for (const match of text.matchAll(regex)) {
        const value = match[1] ?? match[0] ?? '';
        const matchStart = match.index ?? 0;
        const matchEnd = matchStart + (match[0]?.length ?? 0);

        matches.push(value);
        for (const span of spans) {
          if (span.start < matchEnd && span.end > matchStart) {
            matchedWordSet.add(span.word);
          }
        }

        if (matches.length >= MAX_MATCHES) {
          break;
        }
      }

      return {
        matches,
        matchedWords: Array.from(matchedWordSet),
        error: null,
      };
    } catch (cause) {
      return {
        matches: [],
        matchedWords: [],
        error: cause instanceof Error ? cause.message : 'Regex execution failed.',
      };
    }
  };

  const save = async (): Promise<OcrTemplateData | null> => {
    saveController?.abort();
    const controller = new AbortController();
    saveController = controller;
    isSaving.value = true;
    error.value = null;

    const current = template.value;
    const currentId = current.id;
    const isUpdate = currentId !== null && currentId !== '';
    const url = isUpdate
      ? joinOcrUrl(prefix, `/templates/${encodeURIComponent(currentId)}`)
      : joinOcrUrl(prefix, '/templates');

    try {
      const { data } = await ocrFetchJson<OcrTemplateData>(url, {
        method: isUpdate ? 'PUT' : 'POST',
        signal: controller.signal,
        body: JSON.stringify({
          slug: current.slug,
          name: current.name,
          description: current.description,
          parent_template_id: current.parent_template_id,
          target_key: current.target_key,
          ocr_profile: current.ocr_profile,
          mode: current.mode,
          schema_version: current.schema_version,
          definition: current.definition,
          filename_pattern: current.filename_pattern,
          auto_tags: current.auto_tags,
          auto_approve_config: current.auto_approve_config,
          is_active: current.is_active,
        }),
      });

      template.value = cloneTemplate(data);
      return data;
    } catch (cause) {
      if (isAbortError(cause)) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Failed to save template.';
      return null;
    } finally {
      if (saveController === controller) {
        saveController = null;
        isSaving.value = false;
      }
    }
  };

  const simulate = async (
    draft?: OcrTemplateDefinition,
  ): Promise<TemplateSimulationReport | null> => {
    const id = template.value.id;
    if (!id) {
      error.value = 'Save the template before running a regression simulation.';
      return null;
    }

    simulateController?.abort();
    const controller = new AbortController();
    simulateController = controller;
    isSimulating.value = true;
    error.value = null;

    try {
      const response = await ocrFetch(
        joinOcrUrl(prefix, `/templates/${encodeURIComponent(id)}/simulate`),
        {
          method: 'POST',
          signal: controller.signal,
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            definition: draft ?? template.value.definition,
          }),
        },
      );

      const report = (await response.json()) as TemplateSimulationReport;
      simulationReport.value = report;
      return report;
    } catch (cause) {
      if (isAbortError(cause)) {
        return null;
      }
      error.value = cause instanceof Error ? cause.message : 'Template simulation failed.';
      return null;
    } finally {
      if (simulateController === controller) {
        simulateController = null;
        isSimulating.value = false;
      }
    }
  };

  const exportPack = (): TemplatePack => {
    const current = cloneTemplate(template.value);
    const packedTemplate: TemplatePackTemplate = {
      slug: current.slug,
      name: current.name,
      description: current.description,
      target_key: current.target_key,
      ocr_profile: current.ocr_profile,
      mode: current.mode,
      schema_version: current.schema_version,
      version: current.version,
      filename_pattern: current.filename_pattern,
      auto_tags: current.auto_tags,
      definition: current.definition,
    };

    return {
      format: TEMPLATE_PACK_FORMAT,
      schema_version: 1,
      exported_at: new Date().toISOString(),
      templates: [packedTemplate],
    };
  };

  const importPack = (raw: string | unknown): ImportPackResult => {
    const errors: string[] = [];
    let parsed: unknown = raw;

    if (typeof raw === 'string') {
      try {
        parsed = JSON.parse(raw);
      } catch (cause) {
        return {
          ok: false,
          pack: null,
          errors: [cause instanceof Error ? cause.message : 'Invalid JSON in Template Pack.'],
        };
      }
    }

    if (!isPlainRecord(parsed)) {
      return { ok: false, pack: null, errors: ['Template Pack must be a JSON object.'] };
    }

    if (parsed['format'] !== TEMPLATE_PACK_FORMAT) {
      errors.push(`Expected format "${TEMPLATE_PACK_FORMAT}".`);
    }

    if (parsed['schema_version'] !== 1) {
      errors.push('Unsupported Template Pack schema_version (expected 1).');
    }

    findForbiddenKeys(parsed, 'pack', errors);

    const templatesRaw = parsed['templates'];
    if (!Array.isArray(templatesRaw) || templatesRaw.length === 0) {
      errors.push('Template Pack must include a non-empty "templates" array.');
      return { ok: false, pack: null, errors };
    }

    templatesRaw.forEach((tpl, tplIndex) => {
      if (!isPlainRecord(tpl)) {
        errors.push(`templates[${tplIndex}] must be an object.`);
        return;
      }

      if (typeof tpl['slug'] !== 'string' || tpl['slug'].trim().length === 0) {
        errors.push(`templates[${tplIndex}].slug is required.`);
      }

      if (typeof tpl['name'] !== 'string' || tpl['name'].trim().length === 0) {
        errors.push(`templates[${tplIndex}].name is required.`);
      }

      if (typeof tpl['ocr_profile'] === 'string' && !VALID_PROFILES.has(tpl['ocr_profile'] as OcrProfile)) {
        errors.push(`templates[${tplIndex}].ocr_profile "${tpl['ocr_profile']}" is not allowed.`);
      }

      if (typeof tpl['mode'] === 'string' && !VALID_MODES.has(tpl['mode'] as TemplateMode)) {
        errors.push(`templates[${tplIndex}].mode "${tpl['mode']}" is not allowed.`);
      }

      const definition = tpl['definition'];
      if (!isPlainRecord(definition) || !Array.isArray(definition['zones'])) {
        errors.push(`templates[${tplIndex}].definition.zones must be an array.`);
        return;
      }

      definition['zones'].forEach((zone, zoneIndex) => {
        if (!isPlainRecord(zone)) {
          errors.push(`templates[${tplIndex}].definition.zones[${zoneIndex}] must be an object.`);
          return;
        }

        for (const key of Object.keys(zone)) {
          if (!ALLOWED_ZONE_KEYS.has(key)) {
            errors.push(
              `templates[${tplIndex}].definition.zones[${zoneIndex}] contains unexpected key "${key}".`,
            );
          }
        }

        if (typeof zone['type'] !== 'string' || !VALID_ZONE_TYPES.has(zone['type'] as ZoneType)) {
          errors.push(`templates[${tplIndex}].definition.zones[${zoneIndex}].type is invalid.`);
        }

        const pageTarget = zone['page_target'];
        if (
          pageTarget !== undefined &&
          pageTarget !== null &&
          (typeof pageTarget !== 'number' || !Number.isInteger(pageTarget) || pageTarget < 1)
        ) {
          errors.push(
            `templates[${tplIndex}].definition.zones[${zoneIndex}].page_target must be a positive integer or null.`,
          );
        }

        if (!isNormalizedBbox(zone['bbox'])) {
          errors.push(
            `templates[${tplIndex}].definition.zones[${zoneIndex}].bbox must be normalized within [0, 1].`,
          );
        }

        const direction = zone['direction'];
        if (direction !== undefined && direction !== null) {
          if (typeof direction !== 'string' || !VALID_DIRECTIONS.has(direction)) {
            errors.push(
              `templates[${tplIndex}].definition.zones[${zoneIndex}].direction must be one of: right_of, below, left_of, above.`,
            );
          }
        }

        const pattern = zone['pattern'];
        if (pattern !== undefined && pattern !== null) {
          if (typeof pattern !== 'string') {
            errors.push(
              `templates[${tplIndex}].definition.zones[${zoneIndex}].pattern must be a string.`,
            );
          } else {
            const safety = checkRegexSafety(pattern);
            if (!safety.safe) {
              errors.push(
                `templates[${tplIndex}].definition.zones[${zoneIndex}].pattern is unsafe: ${safety.reason}`,
              );
            }
          }
        }

        const stopPattern = zone['stop_pattern'];
        if (stopPattern !== undefined && stopPattern !== null) {
          if (typeof stopPattern !== 'string') {
            errors.push(
              `templates[${tplIndex}].definition.zones[${zoneIndex}].stop_pattern must be a string.`,
            );
          } else {
            const safety = checkRegexSafety(stopPattern);
            if (!safety.safe) {
              errors.push(
                `templates[${tplIndex}].definition.zones[${zoneIndex}].stop_pattern is unsafe: ${safety.reason}`,
              );
            }
          }
        }

        if ('transforms' in zone && zone['transforms'] !== undefined) {
          validateTransformsList(
            zone['transforms'],
            `templates[${tplIndex}].definition.zones[${zoneIndex}].transforms`,
            errors,
          );
        }

        if (zone['columns'] !== undefined && zone['columns'] !== null) {
          validateColumnsList(
            zone['columns'],
            `templates[${tplIndex}].definition.zones[${zoneIndex}].columns`,
            errors,
          );
        }
      });
    });

    if (errors.length > 0) {
      return { ok: false, pack: null, errors };
    }

    const validPack = parsed as unknown as TemplatePack;
    const first = validPack.templates[0];
    if (first !== undefined) {
      template.value = cloneTemplate({
        id: null,
        slug: first.slug,
        name: first.name,
        description: first.description ?? null,
        parent_template_id: null,
        target_key: first.target_key ?? null,
        ocr_profile: first.ocr_profile ?? 'balanced',
        mode: first.mode ?? 'standard',
        schema_version: first.schema_version ?? 1,
        version: first.version ?? 1,
        definition: first.definition,
        filename_pattern: first.filename_pattern ?? null,
        auto_tags: Array.isArray(first.auto_tags) ? [...first.auto_tags] : [],
        auto_approve_config: null,
        is_active: true,
        match_count: 0,
        manual_override_rate: 0,
        owner_scope_key: 'global',
        owner_type: null,
        owner_id: null,
      });
    }

    return { ok: true, pack: validPack, errors: [] };
  };

  if (getCurrentScope()) {
    onScopeDispose(() => {
      abortRequests();
    });
  }

  return {
    template: readonly(template),
    zones,
    selectedZoneId: readonly(selectedZoneId),
    piiWarnings,
    simulationReport: readonly(simulationReport),
    isSaving: readonly(isSaving),
    isSimulating: readonly(isSimulating),
    error: readonly(error),
    setTemplate,
    reset,
    updateMeta,
    selectZone,
    addZone,
    updateZone,
    removeZone,
    testFieldRegex,
    save,
    simulate,
    exportPack,
    importPack,
  };
}
