// SPDX-License-Identifier: AGPL-3.0-or-later

import type { DescriptorFormGroup } from './form-builder';
import type { FieldValue, FormValues } from './form-types';
import { writeSaved } from './kept/saved-writes';
import { typedText } from './typed-text';

/** A field both people changed: what is typed here, and what the other person saved. */
export interface FieldConflict {
  readonly field: string;
  readonly mine: FieldValue;
  readonly theirs: FieldValue;
}

export interface MergeOutcome {
  /** The fields that took the other person's value, for the form to highlight. */
  readonly updated: readonly string[];
  readonly conflicts: readonly FieldConflict[];
}

/**
 * Brings a form open on a record up to the version another person just saved (docs/SPEC.md § 7, 2026-09-17), field
 * by field against `base`, the saved version the form was built from. A field that still holds its base value was
 * not touched here and takes the new value; a field typed here keeps what was typed, and is a conflict only where
 * the other person changed it too. The caller keeps the new version as its base afterwards.
 */
export function mergeSavedVersion(
  form: DescriptorFormGroup,
  base: FormValues,
  incoming: FormValues,
): MergeOutcome {
  const updated: string[] = [];
  const conflicts: FieldConflict[] = [];
  for (const [field, control] of Object.entries(form.controls)) {
    if (!(field in incoming) || !(field in base)) continue;
    const theirs = incoming[field];
    const before = base[field];
    if (sameText(theirs, before)) continue;
    const mine = control.value;
    if (sameText(mine, before)) {
      writeSaved(() => control.setValue(theirs));
      updated.push(field);
    } else if (!sameText(mine, theirs)) {
      conflicts.push({ field, mine, theirs });
    }
  }
  return { updated, conflicts };
}

/** Whether two values read the same in a field, nothing and an empty text being one answer. */
export function sameText(a: FieldValue | undefined, b: FieldValue | undefined): boolean {
  return String(a ?? '') === String(b ?? '');
}

const DECIMAL = /^(-?)(\d+)(?:\.(\d+))?$/;

/**
 * Whether what is typed is what the API keeps of it: the same value, or the same text but for what `typedText` takes off its ends (spaces, a paste's marks),
 * or the same decimal written at another scale (1350 kept as 1350.000). Compared as written, never as a float, since an
 * amount here holds more digits than a float keeps.
 */
export function keptAs(typed: FieldValue | undefined, saved: FieldValue | undefined): boolean {
  if (sameText(typed, saved)) return true;
  const mine = typedText(String(typed ?? ''));
  const theirs = typedText(String(saved ?? ''));
  return mine === theirs || (decimal(mine) ?? mine) === (decimal(theirs) ?? theirs);
}

/**
 * `keptAs` for what a page compares outside its form, a part shown as one text: a document's lines written as JSON are
 * read value by value, so a price typed 2.50 is the 2.5000 the API keeps; a text that is not JSON is read as one value.
 */
export function partKeptAs(shown: string, saved: string): boolean {
  if (shown === saved) return true;
  const mine = parsed(shown);
  const theirs = parsed(saved);
  if (mine === undefined || theirs === undefined) return keptAs(shown, saved);
  return deeplyKeptAs(mine, theirs);
}

function parsed(text: string): unknown {
  try {
    return JSON.parse(text) as unknown;
  } catch {
    // failure-kept: a text that is no JSON is compared as the text it is.
    return undefined;
  }
}

function deeplyKeptAs(mine: unknown, theirs: unknown): boolean {
  if (Array.isArray(mine) || Array.isArray(theirs)) {
    return (
      Array.isArray(mine) &&
      Array.isArray(theirs) &&
      mine.length === theirs.length &&
      mine.every((value, index) => deeplyKeptAs(value, theirs[index]))
    );
  }
  if (isRecord(mine) || isRecord(theirs)) {
    if (!isRecord(mine) || !isRecord(theirs)) return false;
    const keys = new Set([...Object.keys(mine), ...Object.keys(theirs)]);
    return [...keys].every((key) => deeplyKeptAs(mine[key], theirs[key]));
  }
  return keptAs(leaf(mine), leaf(theirs));
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function leaf(value: unknown): FieldValue | undefined {
  return typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean'
    ? value
    : value === null
      ? null
      : undefined;
}

function decimal(text: string): string | null {
  const parts = DECIMAL.exec(text);
  if (parts === null) return null;
  const whole = parts[2].replace(/^0+(?=\d)/, '');
  // figure-kept: two spellings of one decimal compared, never shown
  const fraction = (parts[3] ?? '').replace(/0+$/, '');
  const written = fraction === '' ? whole : `${whole}.${fraction}`;
  return written === '0' ? '0' : `${parts[1]}${written}`;
}
