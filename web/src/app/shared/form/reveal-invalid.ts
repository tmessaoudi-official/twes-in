// SPDX-License-Identifier: AGPL-3.0-or-later

import { ElementRef, inject, Injector } from '@angular/core';
import type { AbstractControl } from '@angular/forms';
import { onceDrawn } from '../a11y/once-drawn';

/**
 * What a person types in, by how it is drawn: the first of them a wrong value is in takes the cursor. A field Angular
 * draws no class on says it is wrong through `data-wrong`: a picker, which carries no control, and one refused for what
 * its line holds beside it (more than its delivery note leaves, a discount above the line).
 */
export const INVALID_FIELDS: readonly string[] = [
  'input.ng-invalid',
  'textarea.ng-invalid',
  'select.ng-invalid',
  'mat-select.ng-invalid',
  // The app's own select carries the class on itself, and the cursor on the button inside.
  'app-select.ng-invalid [role="combobox"]',
  // As Material's checkbox does, whose box is the input inside.
  'mat-checkbox.ng-invalid input',
  'mat-radio-group.ng-invalid input',
  'mat-slide-toggle.ng-invalid button',
  // The colour typed, and the number beside its country.
  'app-colour-field.ng-invalid input',
  'app-phone-field.ng-invalid input',
  'app-pick-field[data-wrong] input',
  'input[data-wrong]',
  'textarea[data-wrong]',
];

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
    host.querySelector<HTMLElement>(INVALID_FIELDS.join(', '));
  first?.focus();
  return true;
}

/**
 * For a form that says the API's refusals under its fields itself: called in the injection context, it answers what
 * puts the cursor in the first of them, as `revealInvalid` does for what is wrong before the save. It waits for the
 * render, which marks the field and gives back the button the save held.
 */
export function firstWrongShown(): () => void {
  const host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  const injector = inject(Injector);
  return () =>
    onceDrawn(injector, () => host.querySelector<HTMLElement>(INVALID_FIELDS.join(', '))?.focus());
}
