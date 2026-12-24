// SPDX-License-Identifier: AGPL-3.0-or-later

import { EnvironmentInjector, runInInjectionContext } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import type {
  ActivatedRouteSnapshot,
  CanActivateFn,
  Route,
  RouterStateSnapshot,
} from '@angular/router';
import { routes } from '../../app.routes';
import { TextsParts } from '../../shared/i18n/texts-part';
import { withFetchedRoutes } from '../../shared/testing/fetched-routes';
import { COMPANY_CLOSING_TEXTS } from './company-closing-texts';

/**
 * The closing's words are a part of their own, opened into the root: every page drawing them opens them on its route,
 * or it shows keys. The awaiting page offers « Fermer l'entreprise », the profile draws the closing's section, and
 * /company/closing is the closed periods' page.
 */
describe('the routes drawing the closing’s words', () => {
  function route(path: string, among: readonly Route[]): Route | undefined {
    for (const one of among) {
      if (one.path === path) return one;
      const found = route(path, one.children ?? []);
      if (found !== undefined) return found;
    }
    return undefined;
  }

  it.each(['awaiting-approval', 'company/profile', 'company/closing'])(
    '%s opens them',
    async (path) => {
      const opened: string[] = [];
      TestBed.configureTestingModule({
        providers: [
          {
            provide: TextsParts,
            useValue: { open: (name: string) => Promise.resolve(void opened.splice(0, 0, name)) },
          },
        ],
      });
      const found = route(path, await withFetchedRoutes(routes));
      expect(found, path).toBeDefined();
      // Only the texts' guards are run to their end: another guard needs a session this case does not build.
      for (const guard of (found?.canActivate ?? []) as CanActivateFn[]) {
        try {
          await runInInjectionContext(TestBed.inject(EnvironmentInjector), () =>
            guard({} as ActivatedRouteSnapshot, {} as RouterStateSnapshot),
          );
        } catch {
          // A guard reading the session.
        }
      }
      expect(opened).toContain(COMPANY_CLOSING_TEXTS);
    },
  );
});
