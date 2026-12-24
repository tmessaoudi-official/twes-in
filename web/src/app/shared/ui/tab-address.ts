// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, inject, linkedSignal, type Signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { map } from 'rxjs';

/** What a `mat-tab-group` binds: the tab on view, and the one a person chose. */
export interface TabAddress {
  readonly index: Signal<number>;
  readonly choose: (index: number) => void;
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
  const named = toSignal(route.queryParamMap.pipe(map((params) => params.get('tab'))), {
    initialValue: route.snapshot.queryParamMap.get('tab'),
  });
  const chosen = linkedSignal(() => named());
  const index = computed(() => Math.max(0, tabs().indexOf(chosen() ?? '')));
  return {
    index,
    choose: (at) => {
      // The group also says the tab it was put on, which nobody chose.
      if (at === index()) return;
      const key = at === 0 ? null : (tabs()[at] ?? null);
      chosen.set(key);
      void router.navigate([], {
        queryParams: { tab: key },
        queryParamsHandling: 'merge',
        replaceUrl: true,
      });
    },
  };
}
