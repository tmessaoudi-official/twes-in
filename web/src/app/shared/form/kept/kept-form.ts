// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, linkedSignal, type Signal, untracked } from '@angular/core';
import { buildFormGroup, type DescriptorFormGroup, followDescriptor } from '../form-builder';
import type { FormDescriptor, FormValues } from '../form-types';

export interface KeptFormOptions {
  /** The record the form is of: its id, `'new'` for one nobody saved yet, null while there is nothing to show. */
  readonly id: () => string | null;
  /** What starts the form anew on the same record, such as its status: a draft and what was issued are not one form. */
  readonly state?: () => string;
  readonly descriptor: () => FormDescriptor | null;
  /** What a form opens on: the record as saved, or the defaults of a new one; null while they are not read. */
  readonly values: () => FormValues | null;
}

/** The same where there is always a form to show, such as a card of settings. */
export interface KeptFormAlways extends KeptFormOptions {
  readonly id: () => string;
  readonly descriptor: () => FormDescriptor;
  readonly values: () => FormValues;
}

/**
 * The form of a page or an editor, which stays the one being typed in for as long as it is the same record's. What it
 * offers may move meanwhile (a list of choices read again, a label, a field the company just added): the form follows
 * its descriptor where it stands, so nothing typed, no focus and no unsaved count is lost. Only another record, or the
 * same one in another state, starts a new form.
 */
export function keptForm(options: KeptFormAlways): Signal<DescriptorFormGroup>;
export function keptForm(options: KeptFormOptions): Signal<DescriptorFormGroup | null>;
export function keptForm(options: KeptFormOptions): Signal<DescriptorFormGroup | null> {
  const of = computed(() => {
    const id = options.id();
    return id === null ? null : `${id}|${options.state?.() ?? ''}`;
  });
  return linkedSignal<
    { of: string | null; descriptor: FormDescriptor | null },
    DescriptorFormGroup | null
  >({
    source: () => ({ of: of(), descriptor: options.descriptor() }),
    computation: ({ of, descriptor }, previous) =>
      // The form follows its descriptor here and not in an effect, so it is never drawn with fields it does not hold.
      untracked(() => {
        if (of === null || descriptor === null) return null;
        const values = options.values();
        if (values === null) return null;
        const open = previous?.source.of === of ? previous.value : null;
        // The one place a form is built as signals move, for another record or state alone.
        // eslint-disable-next-line no-restricted-syntax
        if (open === null || open === undefined) return buildFormGroup(descriptor, values);
        followDescriptor(open, descriptor, values, options.id() === 'new');
        return open;
      }),
  }).asReadonly();
}
