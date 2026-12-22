// SPDX-License-Identifier: AGPL-3.0-or-later

import { DestroyRef, inject, type WritableSignal } from '@angular/core';
import { LiveChanges } from './live-changes';

/** A record as a picker answers it: which one it is, and what it is called today. */
export interface PickedRecord {
  readonly id: string;
  readonly number: string;
  readonly name: string;
}

export interface PickedNames<T extends PickedRecord> {
  /** The kind a change of such a record is said as. */
  readonly kind: string;
  /** The record the picker holds now, saved or not. */
  readonly picked: WritableSignal<T | null>;
  /** Every row the picker has answered, which undoing a pick reads. */
  readonly known: Map<string, T>;
  /** The record the saved version names, which undoing a pick goes back to. */
  readonly saved: () => string | null | undefined;
  /** The rows of these ids, as the picker answers them; null where they could not be read, which the reader says. */
  readonly read: (ids: readonly string[]) => Promise<readonly T[] | null>;
}

/**
 * Keeps the name a picker shows the one its record goes by, once it is renamed elsewhere: the picker holds a row it read
 * when the record was picked, which nothing else reads again. Its number and name alone move; what the rest of the row
 * decided (a line's discount, a tax) was given to the draft when it was picked, and moves only when someone picks again.
 * Called where a component injects.
 */
export function followPickedNames<T extends PickedRecord>(followed: PickedNames<T>): void {
  const { kind, picked, known, saved, read } = followed;
  inject(LiveChanges).reloadOn(
    [kind],
    async () => {
      const undone = saved();
      const ids = new Set<string>();
      const now = picked();
      if (now !== null) ids.add(now.id);
      if (typeof undone === 'string' && known.has(undone)) ids.add(undone);
      if (ids.size === 0) return;
      for (const { id, number, name } of (await read([...ids])) ?? []) {
        const before = known.get(id);
        if (before !== undefined) known.set(id, { ...before, number, name });
        picked.update((shown) => (shown?.id === id ? { ...shown, number, name } : shown));
      }
    },
    inject(DestroyRef),
  );
}
