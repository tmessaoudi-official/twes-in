// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, test } from '@playwright/test';
import { wcagViolations } from './axe';
import { aPlace, removed } from './catalogue';
import { runDigits } from './run';
import { inACompany, signIn } from './session';
import { tidiedAfterEach } from './tidy';

const afterCase = tidiedAfterEach();

// docs/SPEC.md § 7, 2026-09-23 slice 8: a sheet of location labels, each with a QR code of its own address, which
// opens count mode at that location.
const CSRF = '0123456789abcdef0123456789abcdef';

test('the label sheet prints one label per location, and a label opens count mode there', async ({
  page,
}) => {
  await signIn(page);
  await inACompany(page, CSRF);
  const code = `LBL-${runDigits()}`;
  const place = await aPlace(page, code, 'Étagère étiquetée');
  afterCase(async () => {
    await removed(page, 'stock_location', place);
  });
  await page.goto('/stock/locations');

  const [sheet] = await Promise.all([
    page.context().waitForEvent('page'),
    page.getByTestId('stock-location-labels').click(),
  ]);
  const label = sheet.getByTestId(`location-label-${code}`);
  await expect(label).toContainText(code);
  await expect(label.locator('svg[role="img"]')).toBeVisible();
  await expect(sheet.getByTestId('location-labels-print')).toBeVisible();
  expect(await wcagViolations(sheet)).toEqual([]);
  // The paper carries the labels and nothing else.
  await sheet.emulateMedia({ media: 'print' });
  await expect(sheet.getByTestId('location-labels-print')).toBeHidden();
  await expect(label).toBeVisible();
  await sheet.close();

  // What the QR code carries: count mode, with that location already chosen. The run's own is not the default one, where
  // a count opens whatever the address names.
  await page.goto(`/stock/locations/${place}`);
  await expect(page.getByTestId('stock-count-location')).toContainText(code);
});
