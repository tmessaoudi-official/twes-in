// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, type Page, test } from '@playwright/test';
import { wcagViolations } from './axe';
import { aCustomer, BILLED_IN_TUNIS } from './catalogue';
import { runDigits } from './run';
import { choose } from './select';
import { inACompany, signIn } from './session';
import { toast } from './toast';
import { tidiedAfterEach } from './tidy';

const afterCase = tidiedAfterEach();

// FC#32 through the real stack: a customer's regime change reaching a draft still to be issued says so before the save,
// with the dialog's own texts part (opened by the service, never by the route), and never chooses for the person:
// keeping the form saves nothing, saving saves. The customer and the draft are the run's own, tidied afterwards.
const CSRF = '0123456789abcdef0123456789abcdef';

interface Made {
  customer: string;
  invoice: string;
}

/** A standard-regime customer and one draft invoice whose line carries the 19 % VAT, through the API. */
async function aCustomerWithATaxedDraft(page: Page, number: string): Promise<Made> {
  const customer = await aCustomer(page, number, BILLED_IN_TUNIS);
  const invoice = await page.evaluate(
    async ([csrf, customerId]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const base = `/api/companies/${me.company.id}`;
      const send = async (path: string, body: unknown): Promise<{ id: string }> => {
        const response = await fetch(`${base}${path}`, {
          method: 'POST',
          headers: { 'content-type': 'application/json', 'csrf-token': csrf },
          body: JSON.stringify(body),
        });
        if (!response.ok) throw new Error(`POST ${path} answered ${response.status}`);
        return (await response.json()) as { id: string };
      };
      const taxes = (await (await fetch(`${base}/tax-components`)).json()) as {
        id: string;
        code: string;
      }[];
      const vat = taxes.find((tax) => tax.code === 'TVA19');
      if (vat === undefined) throw new Error('the seeded company has no TVA19');
      const options = (await (await fetch(`${base}/invoice-options`)).json()) as {
        units: { id: string; code: string }[];
      };
      const unit = options.units.find((each) => each.code === 'C62') ?? options.units[0];
      const drafted = await send('/invoices', {
        customerId,
        establishmentId: null,
        lines: [
          {
            description: 'Conseil',
            quantity: '1',
            unitId: unit?.id,
            unitPriceNet: '100',
            discountRate: null,
            taxComponentIds: [vat.id],
          },
        ],
      });
      return drafted.id;
    },
    [CSRF, customer] as const,
  );
  return { customer, invoice };
}

/** The customer's regime as the API holds it. */
async function regimeOf(page: Page, customer: string): Promise<string> {
  return page.evaluate(async (id) => {
    const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
    const read = (await (
      await fetch(`/api/companies/${me.company.id}/customers/${id}`)
    ).json()) as {
      taxRegime: string;
    };
    return read.taxRegime;
  }, customer);
}

/** Cancels the run's draft and deactivates its customer. */
async function tidy(page: Page, made: Made): Promise<void> {
  const statuses = await page.evaluate(
    async ([csrf, ids]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const base = `/api/companies/${me.company.id}`;
      const headers = { 'content-type': 'application/json', 'csrf-token': csrf };
      const cancelled = await fetch(`${base}/invoices/${ids.invoice}/cancel`, {
        method: 'POST',
        headers,
        body: 'null',
      });
      // The write shape has no id: a body naming one is refused, and JSON leaves out what is undefined.
      const fields = (await (await fetch(`${base}/customers/${ids.customer}`)).json()) as Record<
        string,
        unknown
      >;
      const retired = await fetch(`${base}/customers/${ids.customer}`, {
        method: 'PUT',
        headers,
        body: JSON.stringify({ ...fields, id: undefined, isActive: false }),
      });
      return [cancelled.status, retired.status];
    },
    [CSRF, made] as const,
  );
  expect(statuses).toEqual([200, 200]);
}

test('a customer moved to a regime refusing what their draft carries is told first, and keeping saves nothing', async ({
  page,
}) => {
  await signIn(page);
  await inACompany(page, CSRF);
  const made = await aCustomerWithATaxedDraft(page, `REACH-${runDigits()}`);
  afterCase(async () => {
    await tidy(page, made);
  });
  await page.goto(`/customers/${made.customer}`);
  await choose(page, 'field-taxRegime', /exon/i);
  await page.getByTestId('record-save').click();

  const dialog = page.getByRole('dialog');
  await expect(dialog).toContainText('Changer le régime fiscal du client');
  await expect(page.getByTestId('change-reach-uses')).toContainText('1 brouillon de facture');
  await expect(page.getByTestId('change-reach-kind')).toContainText('Corrigeable');
  expect(await wcagViolations(page)).toEqual([]);
  await page.screenshot({
    path: test.info().outputPath('change-reach-customer-regime.png'),
    animations: 'disabled',
  });

  // Keeping the form is the first answer: nothing is saved, and what was typed stays to save later.
  await page.getByTestId('change-reach-keep').click();
  await expect(dialog).toHaveCount(0);
  expect(await regimeOf(page, made.customer)).toBe('standard');

  await page.getByTestId('record-save').click();
  await expect(page.getByTestId('change-reach-uses')).toContainText('1 brouillon de facture');
  const saved = page.waitForResponse(
    (response) =>
      response.request().method() === 'PUT' &&
      new URL(response.url()).pathname.endsWith(`/customers/${made.customer}`),
  );
  await page.getByTestId('change-reach-save').click();
  expect((await saved).ok()).toBe(true);
  await expect(toast(page)).toContainText('Le client a été enregistré.');
  expect(await regimeOf(page, made.customer)).toBe('exempt');
});
