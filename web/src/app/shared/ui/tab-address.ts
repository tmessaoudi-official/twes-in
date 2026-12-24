// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  afterNextRender,
  computed,
  inject,
  Injector,
  linkedSignal,
  type Signal,
} from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { map } from 'rxjs';

/** What a `mat-tab-group` binds: the tab on view, and the one a person chose. */
export interface TabAddress {
  readonly index: Signal<number>;
  readonly choose: (index: number) => void;
  /**
   * Puts the first tab, the record's, on view, then runs `show`: a save is pressed beside the tabs, whichever is open,
   * while a wrong field and its error are in that one, which off screen is inert and takes no cursor.
   */
  readonly onRecord: (show: () => void) => void;
}

/**
 * A record page's tabs, the one on view named in the address (`?tab=<key>`), so a copied address or a reload opens it
 * again. `tabs` are the keys of the tabs drawn, in their order: some show only once the record is read, or to whoever
 * may read them, so the tab named waits for its own to be drawn, the first being on view until then, and nothing is
 * forgotten meanwhile. The first tab is the page's own address. Call it in the page's injection context.
 */
export function tabOnAddress(tabs: Signal<readonly string[]>): TabAddress {
  const router = inject(Router);
  const route = inject(ActivatedRoute);
  const injector = inject(Injector);
  const named = toSignal(route.queryParamMap.pipe(map((params) => params.get('tab'))), {
    initialValue: route.snapshot.queryParamMap.get('tab'),
  });
  const chosen = linkedSignal(() => named());
  const index = computed(() => Math.max(0, tabs().indexOf(chosen() ?? '')));
  const choose = (at: number): void => {
    // The group also says the tab it was put on, which nobody chose.
    if (at === index()) return;
    const key = at === 0 ? null : (tabs()[at] ?? null);
    chosen.set(key);
    void router.navigate([], {
      queryParams: { tab: key },
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
  };
  return {
    index,
    choose,
    onRecord: (show) => {
      if (index() === 0) {
        show();
        return;
      }
      choose(0);
      afterNextRender(show, { injector });
    },
  };
}
