// SPDX-License-Identifier: AGPL-3.0-or-later

import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter, type Route, Router } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { routes } from './app.routes';

@Component({ template: '' })
class Page {}

/** The application's own addresses, each page an empty one and no guard asked, saying which routes files are fetched. */
function addresses(list: readonly Route[], fetched: () => void): Route[] {
  return list.map(({ path, pathMatch, redirectTo, loadComponent, children, loadChildren }) => ({
    path,
    ...(pathMatch === undefined ? {} : { pathMatch }),
    ...(redirectTo === undefined ? {} : { redirectTo }),
    // The layouts draw their children in an outlet the empty page has not, so only the pages are drawn.
    ...(loadComponent !== undefined && children === undefined && loadChildren === undefined
      ? { component: Page }
      : {}),
    ...(children === undefined ? {} : { children: addresses(children, fetched) }),
    ...(loadChildren === undefined
      ? {}
      : {
          loadChildren: async () => {
            fetched();
            return addresses((await loadChildren()) as Route[], fetched);
          },
        }),
  })) as Route[];
}

describe('the application’s addresses', () => {
  const fetched = vi.fn();

  beforeEach(() => {
    fetched.mockReset();
    TestBed.configureTestingModule({ providers: [provideRouter(addresses(routes, fetched))] });
  });

  async function open(address: string): Promise<string> {
    await (await RouterTestingHarness.create()).navigateByUrl(address);
    return TestBed.inject(Router).url;
  }

  it.each(['/company', '/company/roles', '/members', '/settings', '/company/coming/devices'])(
    'opens %s, its routes fetched with it',
    async (address) => {
      expect(await open(address)).toBe(address);
      expect(fetched).toHaveBeenCalledOnce();
    },
  );

  it.each(['/', '/customers/new', '/invoices/recurring', '/legal/terms'])(
    'opens %s without the settings’ routes',
    async (address) => {
      expect(await open(address)).toBe(address);
      expect(fetched).not.toHaveBeenCalled();
    },
  );

  it('sends an address nothing answers home', async () => {
    expect(await open('/nowhere')).toBe('/');
  });
});
