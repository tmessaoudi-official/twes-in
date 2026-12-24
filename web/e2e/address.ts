// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, type Locator } from '@playwright/test';

/** Where a link leads, or a download asks for its file: read once it says so, not as the page is still being drawn. */
export async function addressOf(link: Locator, attribute = 'href'): Promise<string> {
  await expect(link).toHaveAttribute(attribute, /./);
  return (await link.getAttribute(attribute)) ?? '';
}
