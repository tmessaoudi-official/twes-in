// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  computed,
  DestroyRef,
  effect,
  inject,
  type Signal,
  signal,
  untracked,
} from '@angular/core';
import type { AbstractControl } from '@angular/forms';
import type { Subscription } from 'rxjs';
import { markOpened, openedOn } from './kept/opened-on';
import { writeSaved } from './kept/saved-writes';
import { UnsavedChanges } from './unsaved-changes';

/**
 * How many fields hold something other than what was last saved (docs/SPEC.md § 7, 2026-09-19 23:18, design review
 * finding 4). The count is what the bar shows beside the save, so it has to mean "unsaved changes" and nothing
 * looser: Angular's own `dirty` says a control was TOUCHED, and a person who types a character and deletes it
 * again has changed nothing.
 *
 * The baseline is what the page last got from the API, not the control's `defaultValue`: a control that is not
 * `nonNullable` keeps `null` there whatever it was built with, so `defaultValue` would count every optional field
 * as changed from the moment the page opened.
 */
export function dirtyCount(current: unknown, saved: unknown): number {
  // A list of chosen ids is one answer, not one per position: ticking a third option changes one field.
  if (isChoices(current) && isChoices(saved)) {
    return current.length === saved.length && current.every((id, i) => id === saved[i]) ? 0 : 1;
  }
  if (Array.isArray(current) || Array.isArray(saved)) {
    const now = Array.isArray(current) ? current : [];
    const was = Array.isArray(saved) ? saved : [];
    let count = 0;
    for (let index = 0; index < Math.max(now.length, was.length); index += 1) {
      count += dirtyCount(now[index], was[index]);
    }
    return count;
  }
  if (isRecord(current) || isRecord(saved)) {
    const now = isRecord(current) ? current : {};
    const was = isRecord(saved) ? saved : {};
    let count = 0;
    for (const field of new Set([...Object.keys(now), ...Object.keys(was)])) {
      count += dirtyCount(now[field], was[field]);
    }
    return count;
  }
  return same(current, saved) ? 0 : 1;
}

/**
 * Puts every field back to what was last saved, and marks the form untouched with it. A record nobody saved yet goes
 * back to what its form opened on, its defaults included.
 */
export function revertToSaved(form: AbstractControl, saved: unknown): void {
  writeSaved(() => form.reset(structuredClone(saved ?? openedOn(form)) as never));
}

/** `''`, `null` and a missing key are the same answer from a form's side: the field says nothing. */
function same(current: unknown, saved: unknown): boolean {
  if (current === saved) return true;
  const blank = (candidate: unknown): boolean =>
    candidate === null || candidate === undefined || candidate === '';
  return blank(current) && blank(saved);
}

function isChoices(candidate: unknown): candidate is readonly string[] {
  return Array.isArray(candidate) && candidate.every((each) => typeof each === 'string');
}

function isRecord(candidate: unknown): candidate is Record<string, unknown> {
  return typeof candidate === 'object' && candidate !== null && !Array.isArray(candidate);
}

/**
 * The saved values of the fields the form shows: one it leaves out (a cost hidden from who may not read it, a field
 * of a module switched off) is nothing a person can have changed, and counting it would hold every way out.
 */
function shownOnly(saved: unknown, current: unknown): unknown {
  if (!isRecord(saved) || !isRecord(current)) return saved;
  return Object.fromEntries(Object.entries(saved).filter(([field]) => field in current));
}

/**
 * The count as a signal, for the bar beside the title. A reactive form is not a signal, so what a person types
 * reaches nothing on its own: this follows `valueChanges` of whichever form is on screen, and re-follows the next
 * one when the page opens another record.
 */
export function unsavedChanges(
  form: Signal<AbstractControl | null>,
  saved: Signal<unknown>,
): Signal<number> {
  const typed = signal(0);
  let subscription: Subscription | null = null;
  // A new record has nothing saved to compare with, so the form's own opening values are what it is measured
  // against: a blank form is not "unsaved changes", and leaving it asks nothing. Taken when the form appears,
  // before anyone has typed in it.
  effect(() => {
    const control = form();
    if (control !== null) untracked(() => markOpened(control));
    subscription?.unsubscribe();
    subscription =
      control?.valueChanges.subscribe(() => typed.update((count) => count + 1)) ?? null;
    untracked(() => typed.update((count) => count + 1));
  });
  inject(DestroyRef).onDestroy(() => subscription?.unsubscribe());

  const count = computed(() => {
    typed();
    const control = form();
    if (control === null) return 0;
    const record = saved();
    const baseline = record ?? openedOn(control);
    const current: unknown = control.getRawValue();
    return dirtyCount(current, shownOnly(baseline, current));
  });
  // Declared here rather than on each page (row 45): a page that counts its unsaved fields at all is guarded
  // against being left, and one added later cannot forget to take part.
  inject(UnsavedChanges).declare(count);

  return count;
}
