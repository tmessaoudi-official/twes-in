// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, test } from '@playwright/test';
import { wcagViolations } from './axe';
import { aProduct, forget } from './catalogue';
import { inACompany, signIn } from './session';
import { runToken } from './run';
import { tidiedAfterEach } from './tidy';

const afterCase = tidiedAfterEach();

// docs/SPEC.md § 7, 2026-09-26 23:04: « Journal d'activité », in Paramètres › Équipe, says who did what to which record
// and opens the record from its line.
const CSRF = '0123456789abcdef0123456789abcdef';

test('a product just created is in the activity journal, said in words, and opens from its line', async ({
  page,
}) => {
  const reference = `JOURNAL-${runToken()}`;
  await signIn(page);
  await inACompany(page, CSRF);
  const ids: string[] = [];
  afterCase(async () => {
    await forget(page, ids);
  });
  ids.push(await aProduct(page, reference));

  await page.goto('/company/activity?kind=product');
  await expect(page.getByTestId('activity-title')).toBeVisible();
  // Its line is found by the record it opens, since other runs create products in the same company.
  const record = page.locator(`[data-testid="activity-record"][href="/products/${ids[0]}"]`);
  await expect(record).toHaveCount(1);
  await expect(
    page.getByTestId('activity-table').getByRole('row').filter({ has: record }),
  ).toContainText('a créé le produit');
  expect(await wcagViolations(page)).toEqual([]);

  await record.click();
  await expect(page).toHaveURL(new RegExp(`/products/${ids[0]}$`));

  // The product's own « Historique » says the same, and leads back to the journal narrowed to it.
  await page.getByRole('tab', { name: 'Historique', exact: true }).click();
  await expect(page.getByTestId('record-history-entry').first()).toContainText('a créé le produit');
  await page.getByTestId('record-history-all').click();
  await expect(page.getByTestId('activity-one-record')).toBeVisible();
  await expect(page.locator('[data-testid="activity-record"]')).toHaveCount(1);
});

test('the journal is reached from the team settings', async ({ page }) => {
  await signIn(page);
  await inACompany(page, CSRF);
  await page.goto('/members');

  await page.getByTestId('nav-activity').click();

  await expect(page).toHaveURL(/\/company\/activity/);
  await expect(page.getByTestId('activity-title')).toHaveText('Journal d’activité');
});
