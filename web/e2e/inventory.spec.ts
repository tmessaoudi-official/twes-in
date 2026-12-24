// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, type Locator, type Page, test } from '@playwright/test';
import { inACompany, signIn } from './session';
import { toast } from './toast';
import { wcagViolations } from './axe';
import {
  aCustomer,
  aPlace,
  aProduct,
  BILLED_IN_TUNIS,
  forget,
  receivedAt,
  removed,
  retireCustomer,
  stockKept,
} from './catalogue';
import { rowAction } from './rows';
import { runDigits, runToken } from './run';
import { tidiedAfterEach } from './tidy';

const afterCase = tidiedAfterEach();

// G10 inventory through the real stack: in the seeded company, a product made for the run keeps stock; the owner
// files a location under the default one of the company's default establishment, receives ten pieces there, a
// delivery note of three validated through the API takes them out of that default location, and cancelling it puts
// them back. One database is shared by the whole suite and movements are never deleted, so the product, the customer
// and the location are unique to the run and retired afterwards.
const CSRF = '0123456789abcdef0123456789abcdef';
/** The smallest PNG there is, one transparent pixel: what a photo of a loss is, as far as the API can tell. */
const ONE_PIXEL_PNG =
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

interface Fixture {
  productId: string;
  customerId: string;
  establishment: { id: string; code: string; name: string };
}

/** A piece-counted product whose stock is kept, and a customer to deliver it to, through the API. */
async function prepare(page: Page, reference: string, customerNumber: string): Promise<Fixture> {
  const productId = await aProduct(page, reference);
  await stockKept(page, productId, true);
  const customerId = await aCustomer(page, customerNumber, BILLED_IN_TUNIS);
  const establishment = await page.evaluate(async () => {
    const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
    const options = (await (
      await fetch(`/api/companies/${me.company.id}/delivery-note-options`)
    ).json()) as {
      establishments: { id: string; code: string; name: string; isDefault: boolean }[];
    };
    const main = options.establishments.find((row) => row.isDefault);
    if (!main) throw new Error('the company has no default establishment');
    return { id: main.id, code: main.code, name: main.name };
  });
  return { productId, customerId, establishment };
}

/** A validated delivery note of three pieces of the product, from the default establishment; its id. */
async function deliver(page: Page, fixture: Fixture): Promise<string> {
  return page.evaluate(
    async ([csrf, { productId, customerId, establishment }]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const base = `/api/companies/${me.company.id}`;
      const options = (await (await fetch(`${base}/product-options`)).json()) as {
        units: { id: string; code: string }[];
      };
      const created = await fetch(`${base}/delivery-notes`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', 'csrf-token': csrf },
        body: JSON.stringify({
          customerId,
          establishmentId: establishment.id,
          lines: [
            {
              productId,
              description: 'Cartons',
              quantity: '3',
              unitId: options.units.find((row) => row.code === 'C62')?.id,
              unitPriceNet: '10',
              taxComponentIds: [],
            },
          ],
        }),
      });
      if (!created.ok) throw new Error(`drafting the note answered ${created.status}`);
      const { id } = (await created.json()) as { id: string };
      const validated = await fetch(`${base}/delivery-notes/${id}/validate`, {
        method: 'POST',
        headers: { 'csrf-token': csrf },
      });
      if (!validated.ok) throw new Error(`validating the note answered ${validated.status}`);
      return id;
    },
    [CSRF, fixture] as const,
  );
}

async function cancel(page: Page, noteId: string): Promise<void> {
  await page.evaluate(
    async ([csrf, id]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const response = await fetch(`/api/companies/${me.company.id}/delivery-notes/${id}/cancel`, {
        method: 'POST',
        headers: { 'csrf-token': csrf },
      });
      if (!response.ok) throw new Error(`cancelling the note answered ${response.status}`);
    },
    [CSRF, noteId] as const,
  );
}

/**
 * Waits until the product has this many movements: the worker moves the stock once a note's validation or cancellation is
 * committed (the outbox), so a page read straight after the answer could still show the stock before it.
 */
async function movementsReach(page: Page, productId: string, count: number): Promise<void> {
  await page.evaluate(
    async ([id, wanted]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      for (const until = Date.now() + 15_000; Date.now() < until;) {
        const listed = await fetch(
          `/api/companies/${me.company.id}/stock-movements?productId[]=${id}`,
        );
        if (!listed.ok) throw new Error(`the movements list answered ${listed.status}`);
        if (((await listed.json()) as { member: unknown[] }).member.length >= wanted) return;
        await new Promise((resolve) => setTimeout(resolve, 250));
      }
      throw new Error(`the product never reached ${wanted} movements`);
    },
    [productId, count] as const,
  );
}

/** Deactivates the run's product and customer, forgets its stock setting, and deletes its location, empty, if it has one. */
async function retire(page: Page, fixture: Fixture, locationCode: string | null): Promise<void> {
  await stockKept(page, fixture.productId, false);
  await forget(page, [fixture.productId]);
  await retireCustomer(page, fixture.customerId);
  if (locationCode === null) return;
  const locationId = await page.evaluate(async (code) => {
    const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
    const listed = await fetch(`/api/companies/${me.company.id}/stock-locations`);
    if (!listed.ok) throw new Error(`the locations list answered ${listed.status}`);
    const locations = (await listed.json()) as { id: string; code: string }[];
    return locations.find((row) => row.code === code)?.id ?? null;
  }, locationCode);
  if (locationId !== null) await removed(page, 'stock_location', locationId);
}

/** The quantity column of a stock row: reference, product, location, quantity, unit. */
// By its column, not its position: a column added before it (the lot, 2026-09-23) moved every position after it.
const quantity = (row: Locator): Locator => row.locator('[data-column="quantity"]');

test('a delivery shared over two places lands whole at both', async ({ page }) => {
  const run = runToken();
  const reference = `E2E-SPL-${run}`;
  const customerNumber = `E2E-SPL-${run}`;
  const locationCode = `E2E-${run}`;
  await signIn(page);
  await inACompany(page, CSRF);
  const fixture = await prepare(page, reference, customerNumber);
  const { code, name } = fixture.establishment;
  const defaultLocation = `${code} — ${name}`;
  afterCase(async () => {
    // The shelf is not deleted: a location that has seen a movement is kept (409), and this one has seen one.
    await retire(page, fixture, null);
  });
  await page.goto('/stock/locations');
  await expect(page.getByTestId(`stock-location-${code}`)).toBeVisible();
  await page.getByTestId('stock-location-add').click();
  await page.getByTestId('field-establishmentId').click();
  await page.getByRole('option', { name: defaultLocation, exact: true }).click();
  await page.getByTestId('field-code').fill(locationCode);
  await page.getByTestId('field-name').fill('Réserve e2e');
  await page.getByTestId('stock-location-save').click();
  const shelf = `${code} › ${locationCode} — Réserve e2e`;
  await expect(page.getByTestId(`stock-location-${locationCode}`)).toContainText(shelf);

  await page.goto('/stock');
  await page.getByTestId('stock-receive').click();
  await page.getByTestId('field-productId').fill(reference);
  await page.getByRole('option', { name: `${reference} · Vis ${reference}` }).click();
  await page.getByTestId('field-quantity').fill('10');
  await page.getByTestId('stock-split').click();

  // The place of the form is gone, the rows say where; nothing can be saved while some is left to place.
  await expect(page.getByTestId('field-locationId')).toHaveCount(0);
  await page.getByTestId('placement-0-quantity').fill('6');
  await expect(page.getByTestId('placement-status')).toContainText('Il reste 4 à placer');
  await page.getByTestId('stock-movement-save').click();
  await expect(page.getByTestId('placement-refused')).toBeVisible();

  await page.getByTestId('placement-1-location').click();
  await page.getByRole('option', { name: shelf, exact: true }).click();
  await page.getByTestId('placement-1-quantity').fill('4');
  await expect(page.getByTestId('placement-status')).toContainText('Tout est placé');
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('stock-movement-save').click();
  await expect(toast(page)).toContainText('Le mouvement a été enregistré.');

  await page.getByTestId('list-filter').fill(reference);
  await expect(quantity(page.getByTestId(`stock-${reference}-${code}`))).toHaveText('6');
  await expect(quantity(page.getByTestId(`stock-${reference}-${locationCode}`))).toHaveText('4');
});

// The valuation follows the goods: moved to another place, they are worth what they were received at.
test('goods moved to another place leave the first, and the valuation counts them at their cost', async ({
  page,
}) => {
  const run = runDigits();
  const reference = `E2E-MOV-${run}`;
  const shelf = `MOV-${run}`;
  await signIn(page);
  await inACompany(page, CSRF);
  const ids: string[] = [];
  afterCase(async () => {
    if (ids[0] !== undefined) await stockKept(page, ids[0], false);
    await forget(page, ids);
  });
  ids.push(await aProduct(page, reference));
  await stockKept(page, ids[0], true);
  // Where `receivedAt` receives: the company's first place.
  const first = await page.evaluate(async () => {
    const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
    const listed = await fetch(`/api/companies/${me.company.id}/stock-locations`);
    if (!listed.ok) throw new Error(`listing the places answered ${listed.status}`);
    return ((await listed.json()) as { code: string; name: string }[])[0];
  });
  // Kept after the run, as every place a movement names.
  await aPlace(page, shelf, 'Réserve déplacée');
  await receivedAt(page, ids[0], '2.5');

  await page.goto('/stock');
  await page.getByTestId('stock-move').click();
  await page.getByTestId('field-productId').fill(reference);
  await page.getByRole('option', { name: `${reference} · Vis ${reference}` }).click();
  await page.getByTestId('field-locationId').click();
  await page.getByRole('option', { name: `${first.code} — ${first.name}` }).click();
  await page.getByTestId('field-toLocationId').click();
  await page.getByRole('option', { name: `${shelf} — Réserve déplacée` }).click();
  await page.getByTestId('field-quantity').fill('1');
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('stock-movement-save').click();
  await expect(toast(page)).toContainText('Le mouvement a été enregistré.');

  await page.goto(`/stock?product=${ids[0]}`);
  await expect(quantity(page.getByTestId(`stock-${reference}-${shelf}`))).toHaveText('1');
  await expect(quantity(page.getByTestId(`stock-${reference}-${first.code}`))).toHaveText('0');

  await page.goto('/stock/valuation');
  await page.getByTestId('list-filter').fill(reference);
  const valued = page.getByTestId(`stock-valuation-${reference}`);
  await expect(valued.locator('[data-column="quantity"]')).toHaveText(/^\s*1\s/);
  await expect(valued.locator('[data-column="value"]')).toHaveText('2,500');
  expect(await wcagViolations(page)).toEqual([]);
});

test('stock received at a location leaves with a validated delivery note and returns when it is cancelled', async ({
  page,
}) => {
  // A whole delivery cycle, two accessibility scans and the history's filters: more than the default 30 s.
  test.setTimeout(60_000);
  // The history's product reads « E2E-STK-… — Vis E2E-STK-… » whole, and on a laptop the source then gives way
  // for width: a wide window shows it.
  await page.setViewportSize({ width: 1600, height: 900 });
  const run = runDigits();
  const reference = `E2E-STK-${run}`;
  const customerNumber = `E2E-STK-${run}`;
  const locationCode = `E2E-${run}`;
  await signIn(page);
  await inACompany(page, CSRF);
  const fixture = await prepare(page, reference, customerNumber);
  const { code, name } = fixture.establishment;
  const defaultLocation = `${code} — ${name}`;
  afterCase(async () => {
    await retire(page, fixture, locationCode);
  });
  await page.goto('/stock/locations');
  await expect(page.getByTestId(`stock-location-${code}`)).toBeVisible();
  await page.getByTestId('stock-location-add').click();
  await page.getByTestId('field-establishmentId').click();
  await page.getByRole('option', { name: defaultLocation, exact: true }).click();
  await page.getByTestId('field-code').fill(locationCode);
  await page.getByTestId('field-name').fill('Réserve e2e');
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('stock-location-save').click();
  await expect(page.getByTestId(`stock-location-${locationCode}`)).toContainText(
    `${code} › ${locationCode} — Réserve e2e`,
  );
  expect(await wcagViolations(page)).toEqual([]);

  await page.goto('/stock');
  await page.getByTestId('stock-receive').click();
  // Typed, not scrolled to: the picker answers the few that match, and only goods whose stock is kept.
  await page.getByTestId('field-productId').fill(reference);
  await page.getByRole('option', { name: `${reference} · Vis ${reference}` }).click();
  await page.getByTestId('field-locationId').click();
  await page.getByRole('option', { name: defaultLocation, exact: true }).click();
  await page.getByTestId('field-quantity').fill('10');
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('stock-movement-save').click();
  await expect(toast(page)).toContainText('Le mouvement a été enregistré.');
  const row = page.getByTestId(`stock-${reference}-${code}`);
  // The API pages this list and the shared company outgrows one page, so the row is searched for; the search is
  // the list's own and does not survive a reload, so it is made again after each one.
  const find = async (): Promise<void> => {
    await page.getByTestId('list-filter').fill(reference);
    await expect(row).toBeVisible();
  };
  await find();
  await expect(quantity(row)).toHaveText('10');
  expect(await wcagViolations(page)).toEqual([]);

  const noteId = await deliver(page, fixture);
  await movementsReach(page, fixture.productId, 2);
  await page.reload();
  await find();
  await expect(quantity(row)).toHaveText('7');

  await cancel(page, noteId);
  await movementsReach(page, fixture.productId, 3);
  await page.reload();
  await find();
  await expect(quantity(row)).toHaveText('10');

  // A loss takes goods out under a reason, which the movements then say.
  await page.getByTestId('stock-loss').click();
  await page.getByTestId('field-productId').fill(reference);
  await page.getByRole('option', { name: `${reference} · Vis ${reference}` }).click();
  await page.getByTestId('field-locationId').click();
  await page.getByRole('option', { name: defaultLocation, exact: true }).click();
  await page.getByTestId('field-quantity').fill('2');
  await page.getByTestId('field-reason').click();
  await page.getByRole('option', { name: 'Cassée', exact: true }).click();
  await page.getByTestId('field-note').fill('Tombé du comptoir');
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('stock-movement-save').click();
  await expect(toast(page)).toContainText('Le mouvement a été enregistré.');
  await page.reload();
  await find();
  await expect(quantity(row)).toHaveText('8');

  await rowAction(page, `stock-${reference}-${code}`, 'movements').click();
  await expect(page).toHaveURL(new RegExp(`/stock/movements\\?productId=${fixture.productId}$`));
  const movements = page.getByTestId('stock-movements-table');
  await expect(movements.getByRole('row')).toHaveCount(5);
  await expect(movements).toContainText(/Bon de livraison|Delivery note/);
  await expect(page.getByTestId('movement-reason')).toContainText('Cassée');
  await expect(page.getByTestId('movement-note')).toContainText('Tombé du comptoir');
  expect(await wcagViolations(page)).toEqual([]);

  // Row 74 (b): the loss keeps the photo of what broke, opened from its row, and a file attached by mistake comes off.
  await page.locator('[data-testid^="row-action-loss-files-"]').click();
  await expect(page.getByTestId('loss-files-none')).toBeVisible();
  await page.getByTestId('loss-files-add').setInputFiles({
    name: 'carton.png',
    mimeType: 'image/png',
    buffer: Buffer.from(ONE_PIXEL_PNG, 'base64'),
  });
  await expect(toast(page)).toContainText('« carton.png » est joint à la perte.');
  await expect(page.getByTestId('loss-file-open-carton.png')).toHaveAttribute(
    'href',
    /\/stock-movements\/[0-9a-f-]+\/attachments\/[0-9a-f-]+\/content$/,
  );
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('loss-files-close').click();
  // The closed dialog leaves only once its animation ends: reopened before that, two dialogs hold the same buttons.
  await expect(page.getByTestId('loss-files-close')).toHaveCount(0);
  await expect(page.getByTestId('movement-files')).toContainText('1 fichier joint');
  await page.locator('[data-testid^="row-action-loss-files-"]').click();
  await page.getByTestId('loss-file-remove-carton.png').click();
  await expect(page.getByTestId('loss-files-none')).toBeVisible();
  // Row 253: « Annuler » on the toast puts it back where it was; taken off again, it stays off.
  await expect(toast(page)).toContainText('« carton.png » est retiré.');
  await toast(page).getByRole('button', { name: 'Annuler' }).click();
  await expect(toast(page)).toContainText('« carton.png » est remis à la perte.');
  await expect(page.getByTestId('loss-file-open-carton.png')).toBeVisible();
  await page.getByTestId('loss-file-remove-carton.png').click();
  await expect(page.getByTestId('loss-files-none')).toBeVisible();
  await page.getByTestId('loss-files-close').click();
  await expect(page.getByTestId('movement-files')).toHaveCount(0);

  // Row 197: the product the address names combines with the list's own filters, each answered by the API.
  await page.goto(`/stock/movements?productId=${fixture.productId}&reason=broken`);
  await expect(movements.getByRole('row')).toHaveCount(2);
  await expect(page.getByTestId('movement-reason')).toContainText('Cassée');
  // The loss, and the delivery note's departure and its return when it was cancelled.
  await page.goto(`/stock/movements?productId=${fixture.productId}&source=loss,delivery_note`);
  await expect(movements.getByRole('row')).toHaveCount(4);

  // And the stock list's: one product, nothing below zero, then something that cannot be (row 197).
  const stock = page.getByTestId('stock-table');
  await page.goto(`/stock?product=${fixture.productId}&negative=no`);
  await expect(stock.getByRole('row')).toHaveCount(2);
  await expect(quantity(row)).toHaveText('8');
  await page.goto(`/stock?product=${fixture.productId}&negative=yes`);
  await expect(page.getByTestId('list-no-match')).toBeVisible();
});
