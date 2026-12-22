// SPDX-License-Identifier: AGPL-3.0-or-later

import { effect, inject, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { map } from 'rxjs';
import type { ListDescriptor } from './list-types';

/** A row an editor opens, known by its id. */
export interface IdentifiedRow {
  readonly id: string;
}

export interface EditorAddressOptions<R extends IdentifiedRow> {
  /** The rows the list holds, null until it has read them. */
  readonly rows: () => readonly R[] | null;
  /** What the editor holds: a row, a new record, or nothing while it is closed. */
  readonly editing: () => R | 'new' | null;
  /**
   * Opens the editor on a row, as the row's own « Modifier » does; false once the person chose to stay on the one being
   * typed in.
   */
  readonly open: (row: R) => Promise<boolean>;
}

/**
 * An editor a list opens over itself, named in the list's address as `?open=<id>`: the row's name is a link there, so
 * a click opens it as « Modifier » does, a middle click opens it in a tab and a copied address opens it again, as a
 * record list's link opens its page. The address follows what is open: another row
 * opened by its action is named instead, and closing the editor, or adding a record, forgets the row. Call it in the
 * page's injection context; spread what it returns into the list's descriptor.
 */
export function editorOnAddress<R extends IdentifiedRow>(
  options: EditorAddressOptions<R>,
): Required<Pick<ListDescriptor<IdentifiedRow>, 'link' | 'linkQuery'>> {
  const router = inject(Router);
  const route = inject(ActivatedRoute);
  // Read from the page's own route rather than bound as an input, which would need an alias of every page.
  const named = toSignal(
    route.queryParamMap.pipe(map((params) => params.get('open') ?? undefined)),
    {
      initialValue: route.snapshot.queryParamMap.get('open') ?? undefined,
    },
  );
  // The name last acted on, so a list read again never opens the editor a second time, nor one the person moved off.
  let handled: string | undefined;
  const nameInAddress = (editing: R | 'new' | null): void => {
    const id = editing === null || editing === 'new' ? undefined : editing.id;
    if (id === named()) return;
    handled = id;
    void router.navigate([], {
      queryParams: { open: id ?? null },
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
  };

  effect(() => {
    const name = named();
    const rows = options.rows();
    if (name === undefined) {
      handled = undefined;
      return;
    }
    if (name === handled || rows === null) return;
    const row = rows.find((each) => each.id === name);
    // A row the list does not hold (removed, or another company's) opens nothing; a later read finding it opens it.
    if (row === undefined) return;
    handled = name;
    untracked(() => {
      const editing = options.editing();
      if (editing !== null && editing !== 'new' && editing.id === name) return;
      void options.open(row).then((opened) => {
        if (!opened) nameInAddress(options.editing());
      });
    });
  });

  let first = true;
  effect(() => {
    const editing = options.editing();
    // What is open when the page starts is the address's to decide, through the effect above.
    if (first) {
      first = false;
      return;
    }
    untracked(() => nameInAddress(editing));
  });

  return {
    link: () => [],
    linkQuery: (row) => ({ open: row.id }),
  };
}
