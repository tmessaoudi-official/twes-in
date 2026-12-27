// SPDX-License-Identifier: AGPL-3.0-or-later

import { DestroyRef, inject } from '@angular/core';
import type { DescriptorFormGroup } from '../form-builder';
import type { Shown } from '../live-record';

/**
 * A new record's first save, from the page it is typed on. What is typed while that save is on its way would be left
 * behind when the page goes on to the record: the page saves again before it goes, into the record it just made. That
 * second save refused, the page stays on what is typed, and the next press goes to the same record, never making another.
 */
export class FirstSave<R extends { readonly id: string; readonly version: number }> {
  private made: { readonly of: DescriptorFormGroup | null; readonly row: R } | null = null;
  /** The form last sent: another one, started by a move to another company, is another record's. */
  private sentFrom: DescriptorFormGroup | null = null;
  private left = false;

  constructor(
    private readonly form: () => DescriptorFormGroup | null,
    private readonly sync: { typedSince(form: DescriptorFormGroup, sent: Shown): boolean },
  ) {
    inject(DestroyRef).onDestroy(() => (this.left = true));
  }

  /** Makes the record, or revises the one this form made already; null when the API refused. */
  async keep(
    create: () => Promise<R | null>,
    revise: (made: R) => Promise<R | null>,
  ): Promise<R | null> {
    const of = this.form();
    this.sentFrom = of;
    const made = this.made?.of === of ? this.made.row : null;
    const row = await (made === null ? create() : revise(made));
    if (row !== null) this.made = { of, row };
    return row;
  }

  /** Whether the same form, still open, holds something typed since `sent` left, which the record does not hold. */
  typedMeanwhile(sent: Shown): boolean {
    const form = this.form();
    return (
      !this.left && form !== null && form === this.sentFrom && this.sync.typedSince(form, sent)
    );
  }
}
