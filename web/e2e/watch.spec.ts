// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, type Page, test } from '@playwright/test';
import { wcagViolations } from './axe';
import { aProduct, forget, stockKept } from './catalogue';
import { listAnswered } from './rows';
import { inACompany, signIn } from './session';
import { runToken } from './run';
import { tidiedAfterEach } from './tidy';

const afterCase = tidiedAfterEach();

// docs/SPEC.md § 7, 2026-09-24 12:10: « À surveiller », an overview of subjects and one paged table per subject, and its count on the home.
const CSRF = '0123456789abcdef0123456789abcdef';

/** Sets the product's reorder point in every establishment, or clears it (clearing a cleared one is no error). */
async function reorderPoint(page: Page, productId: string, quantity: string | null): Promise<void> {
  await page.evaluate(
    async ([csrf, id, point]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const base = `/api/companies/${me.company.id}/products/${id}/reorder-points`;
      const rows = (await (
        await fetch(base, { headers: { Accept: 'application/json' } })
      ).json()) as { establishmentId: string }[];
      for (const row of rows) {
        // Each point set moves the product's version, which the next one names: read it just before.
        const { version } = (await (
          await fetch(`/api/companies/${me.company.id}/products/${id}`, {
            headers: { Accept: 'application/json' },
          })
        ).json()) as { version: number };
        const answered = await fetch(`${base}/${row.establishmentId}`, {
          method: point === null ? 'DELETE' : 'PUT',
          headers: { 'content-type': 'application/json', 'csrf-token': csrf },
          body: point === null ? undefined : JSON.stringify({ quantity: point, version }),
        });
        if (!answered.ok) throw new Error(`the reorder point answered ${answered.status}`);
      }
    },
    [CSRF, productId, quantity] as const,
  );
}

test('a product at its reorder point shows on « À surveiller », counted on the home, and leaves once cleared', async ({
  page,
}) => {
  const reference = `WATCH-${runToken()}`;
  await signIn(page);
  await inACompany(page, CSRF);
  const ids: string[] = [];
  afterCase(async () => {
    if (ids[0] !== undefined) await reorderPoint(page, ids[0], null);
    await forget(page, ids);
  });
  ids.push(await aProduct(page, reference));
  await stockKept(page, ids[0], true);
  await reorderPoint(page, ids[0], '1');

  await page.goto('/');
  await expect(page.getByTestId('home-watch')).toContainText('À surveiller :');
  await page.getByTestId('home-watch').getByRole('link').click();

  // The overview names the subject with its count; the table behind it holds the product.
  await expect(page).toHaveURL(/\/watch$/);
  const card = page.getByTestId('watch-subject-stock.reorder_point');
  await expect(card).toBeVisible();
  expect(await wcagViolations(page)).toEqual([]);
  await card.click();

  await expect(page).toHaveURL(/\/watch\/stock\.reorder_point$/);
  const row = page.getByTestId('watch-table').getByRole('row').filter({ hasText: reference });
  await expect(row).toHaveCount(1);
  // Read by column, so the figure checked is the point's and on hand's, not a digit of the reference (audit C2-3).
  // Each in what the product is counted in.
  await expect(row.locator('[data-column="point"]')).toHaveText(/^1 \S+$/);
  await expect(row.locator('[data-column="onHand"]')).toHaveText(/^0 \S+$/);
  expect(await wcagViolations(page)).toEqual([]);

  await row.getByRole('link').first().click();
  await expect(page).toHaveURL(new RegExp(`/products/${ids[0]}$`));

  // Once cleared, the product leaves the table.
  await reorderPoint(page, ids[0], null);
  await page.goto('/watch/stock.reorder_point');
  await expect(page.getByTestId('watch-table')).toBeVisible();
  await listAnswered(page);
  await expect(
    page.getByTestId('watch-table').getByRole('row').filter({ hasText: reference }),
  ).toHaveCount(0);
});
