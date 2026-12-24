// SPDX-License-Identifier: AGPL-3.0-or-later

import type { AbstractControl } from '@angular/forms';

/** What a person types in: the first of them a wrong value is in takes the cursor. */
const INVALID_FIELD = [
  'input.ng-invalid',
  'textarea.ng-invalid',
  'select.ng-invalid',
  'mat-select.ng-invalid',
  // The app's own select carries the class on itself, and the cursor on the button inside.
  'app-select.ng-invalid [role="combobox"]',
  // As Material's checkbox does, whose box is the input inside.
  'mat-checkbox.ng-invalid input',
].join(', ');

/**
 * A form written by hand refuses the way a descriptor form does (`DescriptorForm`): its button stays active, and
 * pressing it while a value is wrong shows every field's error under it and puts the cursor in the first one, where a
 * greyed-out button said nothing of what to change. Several groups (a record and its lines) are said together. A field
 * the screen holds without a control (a document's customer, picked rather than typed) is named by `missing`, the
 * selector of its input, when it is wrong: it leads the form, so it takes the cursor first. Returns whether something
 * was wrong, so the caller stops there.
 */
export function revealInvalid(
  controls: AbstractControl | readonly AbstractControl[],
  host: HTMLElement,
  missing: string | null = null,
): boolean {
  const wrong = (Array.isArray(controls) ? controls : [controls]).filter(
    (control: AbstractControl) => control.invalid,
  );
  if (wrong.length === 0 && missing === null) return false;
  // eslint-disable-next-line no-restricted-syntax -- the canon itself: the cursor goes to the first one below
  for (const control of wrong) control.markAllAsTouched();
  const first =
    (missing === null ? null : host.querySelector<HTMLElement>(missing)) ??
    host.querySelector<HTMLElement>(INVALID_FIELD);
  first?.focus();
  return true;
}
