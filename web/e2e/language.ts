// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, type Page } from '@playwright/test';

/**
 * Chooses the interface language as a signed-in person does: the account menu's « Langue » opens the language
 * dropdown in a dialog, and a choice there applies at once. Waits for the document to speak it, and for the choice to
 * be saved: the page speaks it before the save is answered, and a test putting the language back while the save is
 * still on its way had it land after, leaving every later test of the run in that language.
 */
export async function chooseLanguage(page: Page, tag: string): Promise<void> {
  await page.getByTestId('user-menu').click();
  await page.getByTestId('account-menu-language').click();
  const dropdown = page.getByTestId('language-dialog');
  // The dialog moves focus only once it has opened: a click before then would be followed by that move.
  await expect(dropdown).toBeFocused();
  await dropdown.click();
  // The language in force chosen again changes nothing, so nothing is saved. Read with the choices open, once the
  // account's own language has come over the one the page opened in.
  // settled-read: the option the dropdown holds is the language in force
  const inForce = await page.getByTestId(`language-dialog-${tag}`).getAttribute('aria-selected');
  const saved =
    inForce === 'true'
      ? null
      : page.waitForResponse(
          (response) =>
            response.request().method() === 'PUT' &&
            new URL(response.url()).pathname.endsWith('/settings/presentation.language'),
        );
  await page.getByTestId(`language-dialog-${tag}`).click();
  await expect(page.locator('html')).toHaveAttribute('lang', tag);
  if (saved !== null) expect((await saved).ok()).toBe(true);
}
