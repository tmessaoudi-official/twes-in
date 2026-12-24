// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, test, type Page } from '@playwright/test';
import { addressOf } from './address';
import { inACompany, OPERATOR_PASSWORD, signIn } from './session';
import { proveByApi } from './step-up';

// Through the real stack: every list that offers its rows as a file does so from the screen (a report and the
// accountant's files are no list, and have their own scenarios), and what its « Exporter ▾ »
// menu's two entries fetch is a real file, read with the session the browser holds (the API sets the cookie
// SameSite=Strict, so the file is asked for and fetched from inside the page, as the menu does). The first column of each
// file is the one its list names first, so a list that exports another list's rows reads as a failure. A file waits
// for the password given again: the read gives it only when the API asks, since the operator's session is every
// spec's and each proof spends one of the account's five attempts in five minutes.
const CSRF = '0123456789abcdef0123456789abcdef';

const LISTS = [
  { path: '/customers', testId: 'customers-export', firstColumn: 'number' },
  { path: '/invoices', testId: 'invoices-export', firstColumn: 'number' },
  { path: '/delivery-notes', testId: 'delivery-notes-export', firstColumn: 'number' },
  { path: '/products', testId: 'products-export', firstColumn: 'reference' },
  { path: '/vendors', testId: 'vendors-export', firstColumn: 'number' },
  { path: '/stock', testId: 'stock-export', firstColumn: 'product_reference' },
  { path: '/stock/movements', testId: 'stock-movements-export', firstColumn: 'date' },
  { path: '/stock/valuation', testId: 'stock-valuation-export', firstColumn: 'product_reference' },
  { path: '/products/categories', testId: 'product-categories-export', firstColumn: 'name' },
  { path: '/expenses', testId: 'expenses-export', firstColumn: 'date' },
  { path: '/company/activity', testId: 'activity-export', firstColumn: 'at' },
] as const;

test.describe('lists as files', () => {
  test.beforeEach(async ({ page }) => {
    await signIn(page);
    await inACompany(page, CSRF);
  });

  for (const list of LISTS) {
    test(`${list.path} offers a CSV and an Excel file that are what the list holds`, async ({
      page,
    }, testInfo) => {
      await page.goto(list.path);
      // Both formats sit in one « Exporter ▾ » menu.
      await page.getByTestId(list.testId).click();
      const csv = page.getByTestId(`${list.testId}-csv`);
      const xlsx = page.getByTestId(`${list.testId}-xlsx`);
      await expect(csv).toBeVisible();
      await expect(xlsx).toBeVisible();
      await page.screenshot({ path: testInfo.outputPath(`${list.testId}.png`) });

      const csvAddress = await addressOf(csv, 'data-address');
      const xlsxAddress = await addressOf(xlsx, 'data-address');
      // An export waits for a proof of who is at the screen, which holds a few minutes once given.
      let files = await madeFiles(page, csvAddress, xlsxAddress);
      if (files === null) {
        await proveByApi(page, OPERATOR_PASSWORD);
        files = await madeFiles(page, csvAddress, xlsxAddress);
      }
      if (files === null) throw new Error('the export was held back again after a proof');

      expect(files.csv.status).toBe(200);
      expect(files.csv.type).toContain('text/csv');
      // A byte order mark leads the file so that Excel reads it as UTF-8.
      expect(files.csv.start.replace(/^\ufeff/, '').split(',')[0]).toBe(list.firstColumn);
      expect(files.xlsx.status).toBe(200);
      expect(files.xlsx.zipped).toBe(true);
    });
  }
});

/** What a file the worker made reads as, fetched with the session the page holds. */
interface MadeFile {
  readonly status: number;
  readonly type: string;
  readonly start: string;
  readonly zipped: boolean;
}

/**
 * Asks for both files as the page does: each address is sent, the worker's job is waited on, then the file it made is
 * fetched from where the answer said. Null when the API holds the request back for a proof of who is at the screen.
 */
async function madeFiles(
  page: Page,
  csvAddress: string,
  xlsxAddress: string,
): Promise<{ csv: MadeFile; xlsx: MadeFile } | null> {
  return page.evaluate(
    async ([csrf, csvFile, xlsxFile]) => {
      const made = async (address: string) => {
        const asked = await fetch(address, {
          method: 'POST',
          headers: { 'csrf-token': csrf, 'idempotency-key': crypto.randomUUID() },
        });
        if (asked.status === 403) return null;
        if (asked.status !== 202) throw new Error(`asking ${address} answered ${asked.status}`);
        const { id, file } = (await asked.json()) as { id: string; file: string };
        const company = /^\/api\/companies\/([^/]+)\//.exec(address)?.[1] ?? '';
        for (let read = 0; ; read++) {
          const job = (await (
            await fetch(`/api/companies/${company}/import-jobs/${id}`)
          ).json()) as {
            status: string;
          };
          if (job.status !== 'queued' && job.status !== 'running') break;
          if (read === 120)
            throw new Error(`the file of ${address} was still being made after a minute`);
          await new Promise((settle) => setTimeout(settle, 500));
        }
        const response = await fetch(file);
        const bytes = new Uint8Array(await response.arrayBuffer());
        return {
          status: response.status,
          type: response.headers.get('content-type') ?? '',
          start: new TextDecoder().decode(bytes.slice(0, 120)),
          zipped: bytes[0] === 0x50 && bytes[1] === 0x4b,
        };
      };
      const csv = await made(csvFile);
      if (csv === null) return null;
      const xlsx = await made(xlsxFile);
      return xlsx === null ? null : { csv, xlsx };
    },
    [CSRF, csvAddress, xlsxAddress] as const,
  );
}
