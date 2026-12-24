// SPDX-License-Identifier: AGPL-3.0-or-later

import type { Route, Routes } from '@angular/router';

/** The routes as a person meets them: those a part of the application declares in a file of its own read in their place. */
export async function withFetchedRoutes(routes: readonly Route[]): Promise<Route[]> {
  return Promise.all(
    routes.map(async (route) => {
      const children =
        route.children ??
        (route.loadChildren === undefined ? undefined : ((await route.loadChildren()) as Routes));
      return children === undefined
        ? route
        : { ...route, children: await withFetchedRoutes(children) };
    }),
  );
}
