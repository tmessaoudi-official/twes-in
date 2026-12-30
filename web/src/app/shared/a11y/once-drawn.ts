// SPDX-License-Identifier: AGPL-3.0-or-later

import { afterNextRender, DestroyRef, type Injector } from '@angular/core';

/**
 * Runs once what just changed is drawn, a cursor to put in a field most of the time. For what follows an answer waited
 * for: the page may have been left meanwhile, and Angular throws when a destroyed view is asked for its next render.
 */
export function onceDrawn(injector: Injector, run: () => void): void {
  if (!injector.get(DestroyRef).destroyed) afterNextRender(run, { injector });
}
