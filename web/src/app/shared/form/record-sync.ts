// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import type { DescriptorFormGroup } from './form-builder';
import { type FieldConflict, mergeSavedVersion, sameText } from './form-merge';
import type { FormValues } from './form-types';
import { openedOn } from './kept/opened-on';
import { writeSaved } from './kept/saved-writes';

export interface PartsOutcome {
  readonly updated: readonly string[];
  readonly conflicts: readonly FieldConflict[];
  /** The parts whose saved version is now what the page shows: nothing is left to choose there. */
  readonly settled?: readonly string[];
  readonly typing: boolean;
}

export interface ChangedBy {
  readonly id: string;
  readonly name: string | null;
}

/**
 * What an editor knows about the saved version of the record it shows, while another person may save it too
 * (docs/SPEC.md § 7, 2026-09-17). The page tracks the version it built its form from and each version it saves;
 * when another person's version arrives, the fields nobody touched here take it and are highlighted, typed fields
 * are kept, and a field both changed waits for a choice. `receive` answers `updated` when the form was quiet (the
 * page says so with a notice), `editing` when something was being typed (the page shows the banner instead), and
 * `unchanged` when the saved version shows nothing new here.
 */
export class RecordSync {
  protected base: FormValues | null = null;
  private readonly updatedSignal = signal<ReadonlySet<string>>(new Set());
  private readonly conflictsSignal = signal<readonly FieldConflict[]>([]);
  private readonly changedBySignal = signal<ChangedBy | null>(null);

  readonly updated = this.updatedSignal.asReadonly();
  readonly conflicts = this.conflictsSignal.asReadonly();
  /** Who changed the record while something was being typed here; null otherwise. */
  readonly changedBy = this.changedBySignal.asReadonly();

  /** The saved version the form now stands on: the one it was built from, or the one this tab just saved. */
  track(saved: FormValues): void {
    this.base = saved;
    this.updatedSignal.set(new Set());
    this.conflictsSignal.set([]);
    this.changedBySignal.set(null);
  }

  /** `parts` is what the page compared outside the form (its lines): taken, both changed, or being edited. */
  receive(
    form: DescriptorFormGroup,
    incoming: FormValues,
    actor: ChangedBy | null,
    parts: PartsOutcome = { updated: [], conflicts: [], typing: false },
  ): 'updated' | 'editing' | 'unchanged' {
    // A field the form gained while it was open stands on what it opened with, the base having been read before it.
    const base = { ...(openedOn(form) as FormValues | null), ...(this.base ?? incoming) };
    const typing = parts.typing || typedOver(form, base);
    const outcome = mergeSavedVersion(form, base, incoming);
    this.base = incoming;
    for (const field of parts.settled ?? []) this.forget(field);
    this.settle(form);
    const updated = [...outcome.updated, ...parts.updated];
    const arrived = [...outcome.conflicts, ...parts.conflicts];
    if (updated.length === 0 && arrived.length === 0) return 'unchanged';
    this.updatedSignal.set(new Set(updated));
    const pending = this.conflictsSignal().filter(
      (conflict) => !arrived.some((next) => next.field === conflict.field),
    );
    this.conflictsSignal.set([...pending, ...arrived]);
    if (!typing) return 'updated';
    this.changedBySignal.set(actor ?? { id: '', name: null });
    return 'editing';
  }

  takeTheirs(form: DescriptorFormGroup, field: string): void {
    const conflict = this.conflictsSignal().find((candidate) => candidate.field === field);
    if (conflict === undefined) return;
    writeSaved(() => form.controls[field]?.setValue(conflict.theirs));
    this.forget(field);
  }

  keepMine(field: string): void {
    this.forget(field);
  }

  /**
   * Lets go of each conflict whose field now holds the saved value, typed here or corrected there: there is nothing left
   * to choose, and what the conflict quotes may no longer be saved anywhere.
   */
  settle(form: DescriptorFormGroup): void {
    const base = this.base;
    if (base === null) return;
    for (const { field } of this.conflictsSignal()) {
      const control = form.controls[field];
      if (control !== undefined && field in base && sameText(control.value, base[field]))
        this.forget(field);
    }
  }

  /** Whether a field holds something typed here, other than the saved version the form stands on. */
  typedIn(form: DescriptorFormGroup): boolean {
    return this.base !== null && typedOver(form, this.base);
  }

  /** Drops what was typed and shows the saved version as it now stands. */
  reloadSaved(form: DescriptorFormGroup): void {
    const base = this.base;
    if (base === null) return;
    writeSaved(() => {
      for (const [field, control] of Object.entries(form.controls)) {
        if (field in base) control.setValue(base[field]);
      }
    });
    form.markAsPristine();
    this.track(base);
  }

  /** What arrived was this person's own change, its answer lost: nobody else to name, no banner. */
  protected ownChange(): void {
    this.changedBySignal.set(null);
  }

  protected forget(field: string): void {
    // The banner stays until reloaded or saved: it names who changed the record, not only what conflicts.
    this.conflictsSignal.update((conflicts) =>
      conflicts.filter((conflict) => conflict.field !== field),
    );
  }
}

function typedOver(form: DescriptorFormGroup, base: FormValues): boolean {
  return Object.entries(form.controls).some(
    ([field, control]) => field in base && !sameText(control.value, base[field]),
  );
}
