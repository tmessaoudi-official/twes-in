// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, inject, type Signal, untracked } from '@angular/core';
import type { DescriptorFormGroup } from './form-builder';
import { unsavedChanges } from './dirty-count';
import { UnsavedChanges } from './unsaved-changes';
import { openedOn } from './kept/opened-on';
import type { FormValues } from './form-types';
import { type LiveRecord, liveRecord, type LiveRecordOptions } from './live-record';

/** A row a list holds, which an editor opened inside that list revises. */
export interface VersionedRow {
  readonly id: string;
  /** The version read, which a revision sends back. */
  readonly version: number;
}

/** The id an editor's form is kept by (`keptForm`): the row's, `'new'` while one is added, null while none is open. */
export function editedId(editing: { readonly id: string } | 'new' | null): string | null {
  return editing === null || editing === 'new' ? editing : editing.id;
}

export interface ListRecordOptions<R extends VersionedRow> {
  /** The API's audit entity type the rows are saved under (`unit`, `tax_component`…). */
  readonly kind: string;
  /** The row being revised; `'new'` while one is being added, null while no form is open. */
  readonly editing: () => R | 'new' | null;
  /** The rows as the list holds them now. */
  readonly rows: () => readonly R[];
  readonly form: () => DescriptorFormGroup | null;
  /** Reads the list again. */
  readonly reload: () => Promise<unknown>;
  /** A row as the form's values. */
  readonly values: (row: R) => FormValues;
  /** As liveRecord's: for rows listed on another record's page. */
  readonly deletedSays?: LiveRecordOptions['deletedSays'];
  /** How much is typed and not saved beside the form, in another one the editor holds (the row's own defaults). */
  readonly beside?: () => number;
}

/** A list's editor as liveRecord keeps it, with what is typed in it and not saved. */
export type ListRecord = LiveRecord & {
  /** How many fields hold something other than the row as the list holds it, or than the blank form of a new one. */
  readonly changes: Signal<number>;
  /**
   * Runs what takes the editor off its row, such as another row opened over it, once the person agreed to lose what is
   * typed in it and beside it; with nothing typed it runs at once. Answers whether it ran.
   */
  readonly leaving: (go: () => void) => Promise<boolean>;
  /** The same for « Annuler », which gives up the form itself: only what is typed beside it is asked about. */
  readonly closing: (go: () => void) => Promise<boolean>;
};

/**
 * liveRecord for an editor opened inside a list. The record is the row the list holds now, found by the id of the
 * row that was opened: the row kept when it was opened never changes, so another person's save, read again by the
 * list, would never reach the form through it. A save sends the version the form stands on. Its form is a
 * `keptForm` of the row's `editedId`. Call it in the page's injection context.
 *
 * It counts what is typed and not saved here rather than on each page: an editor opened in a list holds unsaved work
 * as a record page does, so leaving or reloading asks first, and a list added later cannot forget to take part.
 */
export function listRecord<R extends VersionedRow>(options: ListRecordOptions<R>): ListRecord {
  const saved = computed(() => {
    const editing = options.editing();
    if (editing === null || editing === 'new') return null;
    return options.rows().find((row) => row.id === editing.id) ?? null;
  });
  const record = liveRecord({
    kind: options.kind,
    id: () => saved()?.id ?? null,
    form: options.form,
    reload: options.reload,
    saved: () => {
      const row = saved();
      return row === null ? null : options.values(row);
    },
    version: () => saved()?.version ?? null,
    deletedSays: options.deletedSays,
  });
  const changes = unsavedChanges(
    computed(options.form),
    computed(() => {
      const row = saved();
      if (row !== null) return options.values(row);
      // A new row is measured against its form as it opened.
      const form = options.form();
      return form === null ? null : openedOn(form);
    }),
  );
  const unsaved = inject(UnsavedChanges);
  const beside = options.beside ?? (() => 0);
  // The editor holds the other form too: saved, it stays open while something is typed there.
  const closeSaved = record.closeSaved.bind(record);
  record.closeSaved = (form, sent, close) =>
    closeSaved(form, sent, () => {
      if (beside() === 0) close();
    });
  return Object.assign(record, {
    changes,
    leaving: (go: () => void) => unsaved.leaving(untracked(changes) + untracked(beside), go),
    closing: (go: () => void) => unsaved.leaving(untracked(beside), go),
  });
}
