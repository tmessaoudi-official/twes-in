// SPDX-License-Identifier: AGPL-3.0-or-later

import { type AbstractControl, FormArray, FormGroup } from '@angular/forms';
import { merge, type Subscription, take } from 'rxjs';
import { firstWrongShown } from '../form/reveal-invalid';

/**
 * What the API refused in one part of a document is often mended in another: a discount above the total by a quantity
 * on the lines, a line's tax by the header's regime. Each part drops its own refusals at its own next change alone, so
 * the save stayed held on what was right by then. Here the first change in any part drops them all, and the next save
 * asks the API again. Made in a field of the page's component, whose element holds the fields.
 */
export class DocumentRefusals {
  private readonly showFirstWrong = firstWrongShown();
  private changes: Subscription | null = null;

  /** `beside` drops what the page says without a control: a picked customer's refusal, the document's taxes'. */
  constructor(
    private readonly parts: () => readonly (AbstractControl | null)[],
    private readonly beside: () => void = () => undefined,
  ) {}

  /** Called once each field says what it was refused for: the cursor goes to the first, until something changes. */
  held(): void {
    this.changes?.unsubscribe();
    this.changes = merge(...this.shown().map((part) => part.valueChanges))
      .pipe(take(1))
      .subscribe(() => this.drop());
    this.showFirstWrong();
  }

  /** Drops what was last refused: a change no part carries (a customer picked), a save kept, « Rétablir ». */
  drop(): void {
    this.changes?.unsubscribe();
    this.changes = null;
    // Each says so to its own part, which drops the rest of what it holds and draws itself again.
    for (const control of this.shown().flatMap(refusedIn)) control.updateValueAndValidity();
    this.beside();
  }

  private shown(): AbstractControl[] {
    return this.parts().filter((part) => part !== null);
  }
}

/** The controls holding a refusal, however deep. */
function refusedIn(control: AbstractControl): AbstractControl[] {
  if (control instanceof FormGroup || control instanceof FormArray)
    return Object.values(control.controls as Record<string, AbstractControl>).flatMap(refusedIn);
  return control.hasError('refused') ? [control] : [];
}
