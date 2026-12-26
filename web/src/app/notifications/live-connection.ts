// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, DestroyRef, effect, inject, untracked } from '@angular/core';
import { AuthFacade } from '../auth/auth-facade';
import { NotificationsFacade } from './notifications-facade';

/**
 * Keeps this tab's one realtime connection open as long as the component calling it is on screen and somebody is
 * signed in, opening another when the company moves. The shell's bell calls it for every page inside the shell; a page
 * outside it calls it for itself, without the notification centre it does not show (`centre: false`).
 */
export function keepConnected({ centre }: { readonly centre: boolean }): void {
  const auth = inject(AuthFacade);
  const facade = inject(NotificationsFacade);
  // Signed out reads as null, apart from a session with no company: a sign-out would otherwise reconnect and refresh
  // on a session the API has just ended, and their 401s read as a session that expired on its own.
  // A company not proved yet is heard once it is: its channel is in the token issued after the proof. An account that
  // must set a second factor up is refused the token until it has, and would ask for it again and again.
  const companyId = computed(() => {
    const me = auth.me();
    if (me === null || auth.needsEnrolment()) return null;
    return `${me.company?.id ?? ''}|${(me.companyProof ?? null) === null ? 'proved' : 'asked'}`;
  });
  effect(() => {
    const signedIn = companyId() !== null;
    untracked(() => {
      if (!signedIn) {
        facade.disconnect();
        return;
      }
      facade.connect({ centre });
      if (centre) void facade.refresh();
    });
  });
  inject(DestroyRef).onDestroy(() => facade.disconnect());
}
