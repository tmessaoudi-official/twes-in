// SPDX-License-Identifier: AGPL-3.0-or-later

import { EnvironmentInjector, runInInjectionContext } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import type {
  ActivatedRouteSnapshot,
  CanActivateFn,
  Route,
  RouterStateSnapshot,
} from '@angular/router';
import { TextsParts } from '../i18n/texts-part';
import { withFetchedRoutes } from './fetched-routes';

function routeAt(path: string, among: readonly Route[]): Route | undefined {
  for (const one of among) {
    if (one.path === path) return one;
    const found = routeAt(path, one.children ?? []);
    if (found !== undefined) return found;
  }
  return undefined;
}

/** The texts parts a page's route opens into the root before the page is drawn: one it says without shows its keys. */
export async function textsOpenedBy(path: string, routes: readonly Route[]): Promise<string[]> {
  const opened: string[] = [];
  TestBed.configureTestingModule({
    providers: [
      {
        provide: TextsParts,
        useValue: { open: (name: string) => Promise.resolve(void opened.push(name)) },
      },
    ],
  });
  const found = routeAt(path, await withFetchedRoutes(routes));
  if (found === undefined) throw new Error(`No route at ${path}`);
  // Only the texts' guards are run to their end: another guard needs a session this does not build.
  for (const guard of (found.canActivate ?? []) as CanActivateFn[]) {
    try {
      await runInInjectionContext(TestBed.inject(EnvironmentInjector), () =>
        guard({} as ActivatedRouteSnapshot, {} as RouterStateSnapshot),
      );
    } catch {
      // failure-kept: a guard reading the session, which this test does not build; the texts' guards never throw here.
    }
  }
  return opened;
}
