// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, type Locator, type Page } from '@playwright/test';

/** A row holding a record: the line that says a list is loading or empty is a row of the table too. */
export const RECORD_ROW = 'tr.mat-mdc-row:not(.mat-mdc-no-data-row)';

/**
 * Waits until the list has answered: its rows, or the line that says there are none. A row's absence is asserted after
 * this, never on a page just opened: a list still loading holds no row either. One that could not be read never answers.
 */
export async function listAnswered(page: Page, message?: string): Promise<void> {
  await expect
    .poll(
      () =>
        page.evaluate(
          (recordRow) =>
            document.querySelector(recordRow) !== null ||
            (document.querySelector('tr.mat-mdc-no-data-row') !== null &&
              document.querySelector(
                '[data-testid="list-loading"], [data-testid="list-failed-state"]',
              ) === null),
          RECORD_ROW,
        ),
      { message },
    )
    .toBe(true);
}

/**
 * A row's own action. The trailing cell keys each control on the row's identifier, which for a real record is a
 * uuid nothing here knows — so an action is found inside its row, by the test id the screen already names the row
 * with, rather than by an address a test would have to guess.
 */
export function rowAction(page: Page, row: string, action: string): Locator {
  return page.getByTestId(row).locator(`[data-testid^="row-action-${action}-"]`);
}

/** The "⋮" of a row, which holds what is rare or destructive. */
export function rowMore(page: Page, row: string): Locator {
  return page.getByTestId(row).locator('[data-testid^="row-more-"]');
}

/** An entry of that menu, which Material draws in an overlay off the body rather than inside the row. */
export function rowMenuItem(page: Page, action: string): Locator {
  return page.locator(`[data-testid^="row-menu-${action}-"]`);
}

/** Runs a row's action, a button when the list shows it as one, else from the row's « ⋮ »: which it is depends on room. */
export async function runRowAction(page: Page, row: Locator, action: string): Promise<void> {
  const button = row.locator(`[data-testid^="row-action-${action}-"]`);
  const more = row.locator('[data-testid^="row-more-"]');
  await expect(button.or(more).first()).toBeVisible();
  if ((await button.count()) > 0) {
    await button.click();
    return;
  }
  await more.click();
  await page.locator(`[data-testid^="row-menu-${action}-"]`).click();
}
