// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, type Page } from '@playwright/test';

/**
 * A walk measures the screen it asked for. A route whose module is off, or whose guard refuses, sends the person
 * elsewhere, where a title and icons are drawn too: the walk would measure that page under the first one's name. Asked
 * once the page has drawn, since the address still reads as asked until the guards have run.
 */
export async function landed(page: Page, path: string): Promise<void> {
  await expect(page, `${path} is the page drawn`).toHaveURL(
    (url) => url.pathname === path || url.pathname.startsWith(`${path}/`),
  );
}
