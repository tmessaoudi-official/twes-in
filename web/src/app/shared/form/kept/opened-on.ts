// SPDX-License-Identifier: AGPL-3.0-or-later

import type { AbstractControl } from '@angular/forms';

const opened = new WeakMap<AbstractControl, Record<string, unknown>>();

/** Notes what a form holds before anyone types in it: what a record nobody saved yet is measured and put back against. */
export function markOpened(form: AbstractControl): void {
  opened.set(form, structuredClone(form.getRawValue()) as Record<string, unknown>);
}

/**
 * What a form opened on; null for one nobody noted. The very object is handed out, so a default that moves while the
 * form is open (`followDescriptor`) moves here too.
 */
export function openedOn(form: AbstractControl): Record<string, unknown> | null {
  return opened.get(form) ?? null;
}
