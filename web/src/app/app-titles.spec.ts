// SPDX-License-Identifier: AGPL-3.0-or-later
import { type Route } from '@angular/router';
import en from '../../public/i18n/en.json';
import fr from '../../public/i18n/fr.json';
import { routes } from './app.routes';
import { unsavedGuard } from './shared/form/unsaved-changes';
import { withFetchedRoutes } from './shared/testing/fetched-routes';

/**
 * Every route that draws a page, with its full path: a layout route (the shell, the settings area) only frames them. A
 * page with no title of its own takes the one of the route it sits below, as the router does.
 */
function pages(
  list: readonly Route[],
  prefix = '',
  above?: Route,
): { path: string; route: Route }[] {
  return list.flatMap((each) => {
    const route = { ...each, title: each.title ?? above?.title };
    const path = [prefix, route.path ?? ''].filter((part) => part !== '').join('/');
    if (route.children !== undefined) return pages(route.children, path, route);
    return route.loadComponent !== undefined || route.component !== undefined
      ? [{ path: `/${path}`, route }]
      : [];
  });
}

function text(file: unknown, key: string): unknown {
  return key
    .split('.')
    .reduce<unknown>(
      (node, part) =>
        typeof node === 'object' && node !== null
          ? (node as Record<string, unknown>)[part]
          : undefined,
      file,
    );
}

describe('page titles', () => {
  let all: { path: string; route: Route }[] = [];
  beforeAll(async () => {
    all = pages(await withFetchedRoutes(routes));
  });

  it('finds the pages', () => {
    expect(all.length).toBeGreaterThan(60);
  });

  it('asks before leaving what is typed on a settings page, declared in a file of its own', () => {
    const settings = all.filter(({ path }) =>
      /^\/(company|members|fiscal|settings)(\/|$)/.test(path),
    );
    expect(settings.length).toBeGreaterThan(18);
    expect(
      settings
        .filter(({ route }) => !(route.canDeactivate ?? []).includes(unsavedGuard))
        .map(({ path }) => path),
    ).toEqual([]);
  });

  it('gives every page a title, so no two tabs read the same', () => {
    expect(
      all.filter(({ route }) => typeof route.title !== 'string').map(({ path }) => path),
    ).toEqual([]);
  });

  it('writes every title out in French and English', () => {
    const untranslated = all
      .map(({ path, route }) => ({ path, key: route.title as string }))
      .filter(({ key }) => typeof text(fr, key) !== 'string' || typeof text(en, key) !== 'string');

    expect(untranslated).toEqual([]);
  });
});
