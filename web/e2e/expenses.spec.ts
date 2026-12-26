// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, type Page, test } from '@playwright/test';
import { addressOf } from './address';
import { inACompany, OPERATOR_PASSWORD, signIn } from './session';
import { proveIfHeldBack } from './step-up';
import { choose, expectFacetCount } from './select';
import { wcagViolations } from './axe';
import { toast } from './toast';
import { runToken } from './run';
import { tidiedAfterEach } from './tidy';

const afterCase = tidiedAfterEach();

// G9 through the real stack: in the seeded Tunisian company, the owner files a category, adds an expense under it with
// VAT at 19 %, attaches a receipt and reads it back, records the expense and pays it. One database is shared by the
// whole suite, so the names are unique to the run; the category is deactivated at the end, and the paid expense stays,
// as a paid expense does.
const CSRF = '0123456789abcdef0123456789abcdef';
const PDF = '%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n';

/** Deactivates the run's category. */
async function retire(page: Page, name: string): Promise<void> {
  await page.evaluate(
    async ([csrf, categoryName]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const base = `/api/companies/${me.company.id}`;
      const categories = (await (await fetch(`${base}/expense-categories`)).json()) as {
        id: string;
        name: string;
        parentId: string | null;
        version: number;
      }[];
      const category = categories.find((row) => row.name === categoryName);
      if (category) {
        const revised = await fetch(`${base}/expense-categories/${category.id}`, {
          method: 'PUT',
          headers: { 'content-type': 'application/json', 'csrf-token': csrf },
          body: JSON.stringify({
            name: category.name,
            parentId: category.parentId,
            isActive: false,
            version: category.version,
          }),
        });
        if (!revised.ok) throw new Error(`retiring ${categoryName} answered ${revised.status}`);
      }
    },
    [CSRF, name] as const,
  );
}

/** Deletes a draft the run left behind, saying so if the API refuses. */
async function removeExpense(page: Page, id: string): Promise<void> {
  await page.evaluate(
    async ([csrf, expenseId]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      // Through the bin, as the screen deletes it: an expense has no delete route of its own.
      const gone = await fetch(`/api/companies/${me.company.id}/record-removals`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', 'csrf-token': csrf },
        body: JSON.stringify({ subject: 'expense', ids: [expenseId] }),
      });
      if (!gone.ok && gone.status !== 404) {
        throw new Error(`deleting the expense answered ${gone.status}`);
      }
    },
    [CSRF, id] as const,
  );
}

test('an expense is filed with its VAT and receipt, recorded, then paid', async ({ page }) => {
  // The whole life of an expense, three accessibility scans and the list's filters: more than the default 30 s.
  test.setTimeout(60_000);
  const run = runToken();
  const category = `Carburant ${run}`;
  const description = `Gasoil ${run}`;
  await signIn(page);
  // The operator belongs to several companies once the demo fixtures are loaded, and a sign-in only picks one
  // for a single membership — so the session is put into a company explicitly rather than left on the chooser.
  await inACompany(page, CSRF);
  afterCase(async () => {
    await retire(page, category);
  });
  await page.goto('/expenses/categories');
  await page.getByTestId('expense-category-add').click();
  await page.getByTestId('field-name').fill(category);
  await page.getByTestId('expense-category-save').click();
  // The shared company keeps every run's categories: the list is filtered first, or the new one sorts onto page 2.
  await page.getByTestId('list-filter').fill(category);
  await expect(page.getByTestId(`expense-category-${category}`)).toBeVisible();

  await page.getByTestId('expenses-tab').click();
  await page.getByTestId('expense-add').click();
  await expect(page).toHaveURL(/\/expenses\/new$/);
  await page.getByTestId('field-description').fill(description);
  await page.getByTestId('field-reference').fill(`F-${run}`);
  await page.getByTestId('field-categoryId').click();
  await page.getByRole('option', { name: category }).click();
  // A new expense is typed as the receipt shows it, taxes included: 119 at 19 % is 100 before tax.
  await page.getByTestId('bill-line-0-gross').fill('119');
  // The rate is said once: « TVA 19 % », or « (19 %) » after a name that does not carry it.
  await choose(page, 'bill-line-0-taxes', /19\s%\)?$/);
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('record-save').click();

  await expect(page).toHaveURL(/\/expenses\/[0-9a-f-]{36}$/);
  await expect(page.getByTestId('expense-title')).toContainText(description);
  await expect(page.getByTestId('expense-tax')).toContainText('19');
  await expect(page.getByTestId('expense-gross')).toContainText('119');
  await expect(page.getByTestId('expense-attachments-empty')).toBeVisible();

  await page.getByTestId('expense-attach').setInputFiles({
    name: 'recu.pdf',
    mimeType: 'application/pdf',
    buffer: Buffer.from(PDF),
  });
  const link = page.getByTestId('expense-attachment-open-recu.pdf');
  await expect(link).toBeVisible();
  // Playwright's own request context does not carry the session cookie here: read the file from inside the page.
  const read = await page.evaluate(
    async (href) => {
      const response = await fetch(href);
      return {
        status: response.status,
        type: response.headers.get('content-type'),
        body: await response.text(),
      };
    },
    await addressOf(link),
  );
  expect(read).toEqual({ status: 200, type: 'application/pdf', body: PDF });
  expect(await wcagViolations(page)).toEqual([]);

  await page.getByTestId('record-record').click();
  await page.getByTestId('confirm-run').click();
  await expect(page.getByTestId('expense-fixed')).toBeVisible();
  await expect(page.getByTestId('expense-detach-recu.pdf')).toHaveCount(0);
  await page.getByTestId('field-paymentMethod').click();
  await page.getByRole('option', { name: /esp[eè]ces|cash/i }).click();
  // A withholding over 100 % passes the field's own pattern: the API refuses it, said under the field.
  const rate = page.getByTestId('field-withholdingRate');
  // settled-read: the form is drawn with the rate proposed in it, and nothing writes there after
  const proposed = await rate.inputValue();
  await rate.fill('150');
  await page.getByTestId('expense-pay').click();
  await expect(page.getByTestId('field-error-withholdingRate')).toHaveText(
    'Retenue refusée : un pourcentage de 0 à 100, trois décimales au plus.',
  );
  await expect(rate).toBeFocused();
  await rate.fill(proposed);
  await expect(page.getByTestId('field-error-withholdingRate')).toHaveCount(0);
  await page.getByTestId('expense-pay').click();
  await expect(page.getByTestId('expense-paid')).toBeVisible();
  expect(await wcagViolations(page)).toEqual([]);

  // Demo is Tunisian: the TEJ operation nobody gave is said so, and given afterwards (docs/SPEC.md § 7,
  // 2026-09-26 00:22).
  const tej = page.getByTestId('expense-tej');
  await expect(tej).toHaveAttribute('data-code', '');
  await page.getByTestId('field-withholdingOperationCode').click();
  await page.getByRole('option', { name: /^RS7_000006 — / }).click();
  await page.getByTestId('expense-classify').click();
  await expect(tej).toHaveAttribute('data-code', 'RS7_000006');
  await expect(tej).toContainText('RS7_000006 — ');
  expect(await wcagViolations(page)).toEqual([]);

  // The API pages this list and the shared company outgrows one page, so the row is searched for rather than
  // expected among the newest few.
  await page.goto('/expenses');
  await page.getByTestId('list-filter').fill(description);
  await expect(page.getByTestId('expenses-table')).toContainText(description);
  // Each status chip says how many it would list under that search (docs/SPEC.md § 7, 2026-09-26): this run's
  // expense, found by what it is for, is paid.
  await expectFacetCount(page, 'list-facet-status-paid', '1');
  await expectFacetCount(page, 'list-facet-status-draft', '0');

  // Row 197: several statuses chosen together are OR'd by the API, and a filter the row fails leaves it out.
  const table = page.getByTestId('expenses-table');
  await page.goto(`/expenses?status=draft,paid&q=${encodeURIComponent(description)}`);
  await expect(table).toContainText(description);
  await page.goto(`/expenses?status=draft,recorded&q=${encodeURIComponent(description)}`);
  // The line saying nothing matches quotes the search words, so it is the line that is looked for.
  await expect(page.getByTestId('list-no-match')).toBeVisible();
});

// A supplier's bill as TEJ's own example prints it: 1000 at 19 % with FODEC, 200 at 7 %, and the stamp. Entered as
// printed, each rate's amount taxes included and the stamp apart, its taxes are listed rate by rate, and the supplier's rounding of one of them is kept beside what twes-in
// works out. The draft is deleted at the end, so nothing is left in the shared company.
test('a bill at 19 % with FODEC and at 7 %, with the stamp, is entered as it is printed', async ({
  page,
}) => {
  test.setTimeout(60_000);
  const run = runToken();
  await signIn(page);
  await inACompany(page, CSRF);
  await page.goto('/expenses/new');
  let created: string | null = null;
  afterCase(async () => {
    // A failure partway leaves the draft: it is deleted here, so nothing stays in the shared company.
    if (created !== null) await removeExpense(page, created);
  });
  await page.getByTestId('field-description').fill(`Quincaillerie ${run}`);
  await page.getByTestId('bill-line-0-gross').fill('1201,9');
  await choose(page, 'bill-line-0-taxes', /TVA\s19/);
  await choose(page, 'bill-line-0-taxes', /FODEC/);
  await page.getByTestId('bill-add-line').click();
  await page.getByTestId('bill-line-1-gross').fill('214');
  await choose(page, 'bill-line-1-taxes', /TVA\s7/);
  await page
    .getByTestId('bill-charges')
    .getByRole('checkbox', { name: /timbre|stamp/i })
    .check();
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('record-save').click();

  await expect(page).toHaveURL(/\/expenses\/[0-9a-f-]{36}$/);
  created = page.url().split('/').at(-1) ?? null;
  // 1000 + FODEC 10 + VAT 19 % of 1010 + 200 + VAT 7 % of 200 + the stamp.
  await expect(page.getByTestId('expense-gross')).toContainText('416,900');
  await expect(page.getByTestId('expense-tax-TVA19')).toContainText('191,900');
  await expect(page.getByTestId('expense-tax-FODEC')).toContainText('10,000');
  await expect(page.getByTestId('expense-tax-TVA7')).toContainText('14,000');
  await expect(page.getByTestId('expense-tax-TIMBRE')).toContainText('1,000');

  // The supplier printed a millime more at 7 %: kept, and what twes-in works out is shown beside it.
  await page.getByTestId('bill-printed-TVA7').fill('14,001');
  await page.getByTestId('record-save').click();
  await expect(page.getByTestId('expense-gross')).toContainText('416,901');
  await expect(page.getByTestId('expense-tax-TVA7')).toContainText('14,001');
  await expect(page.getByTestId('expense-tax-TVA7')).toContainText('14,000');
  expect(await wcagViolations(page)).toEqual([]);

  // Asks nothing: the draft goes to « Récemment supprimés », and the toast offers it back.
  await page.getByTestId('record-more').click();
  await page.getByTestId('record-menu-delete').click();
  await expect(page).toHaveURL(/\/expenses$/);
  await expect(toast(page).getByTestId('toast-action')).toBeVisible();
  created = null;
});

// A café receipt shows one total, the stamp in it: 12,900 at 19 % with the stamp is 10 before tax. Saved, the draft opens
// on that net, and is deleted at the end.
test('a receipt is entered by its total, the stamp in it, and its net worked out', async ({
  page,
}) => {
  const run = runToken();
  await signIn(page);
  await inACompany(page, CSRF);
  await page.goto('/expenses/new');
  let created: string | null = null;
  afterCase(async () => {
    if (created !== null) await removeExpense(page, created);
  });
  await page.getByTestId('field-description').fill(`Café ${run}`);
  await page.getByTestId('bill-line-0-gross').fill('12,9');
  await choose(page, 'bill-line-0-taxes', /TVA\s19/);
  await page
    .getByTestId('bill-charges')
    .getByRole('checkbox', { name: /timbre|stamp/i })
    .check();
  await expect(page.getByTestId('bill-line-0-gross-hint')).toContainText('10,000');
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('record-save').click();

  await expect(page).toHaveURL(/\/expenses\/[0-9a-f-]{36}$/);
  created = page.url().split('/').at(-1) ?? null;
  await expect(page.getByTestId('expense-gross')).toContainText('12,900');
  await expect(page.getByTestId('bill-mode')).toHaveAttribute('data-mode', 'net');
  await expect(page.getByTestId('bill-line-0-net')).toHaveValue('10,000');
});

// A refused recording is said on the field it was refused on: a draft is saved without a category, and recorded
// only under one, which the form cannot know before the API answers.
test('a draft recorded without a category says so on its category', async ({ page }) => {
  const run = runToken();
  await signIn(page);
  await inACompany(page, CSRF);
  await page.goto('/expenses/new');
  let created: string | null = null;
  afterCase(async () => {
    if (created !== null) await removeExpense(page, created);
  });
  await page.getByTestId('field-description').fill(`Parking ${run}`);
  await page.getByTestId('bill-line-0-gross').fill('5');
  await page.getByTestId('record-save').click();
  await expect(page).toHaveURL(/\/expenses\/[0-9a-f-]{36}$/);
  created = page.url().split('/').at(-1) ?? null;

  await page.getByTestId('record-record').click();
  await page.getByTestId('confirm-run').click();
  await expect(page.getByTestId('field-error-categoryId')).toContainText(
    'Cette case doit être remplie.',
  );
  await expect(page.getByTestId('field-categoryId')).toBeFocused();
  await expect(page.getByTestId('expense-fixed')).toHaveCount(0);
  expect(await wcagViolations(page)).toEqual([]);
});

// docs/SPEC.md § 7, 2026-09-26: Demo is Tunisian, so the list offers the month's TEJ file. What a past month holds
// depends on the data this database has seen, so either answer is taken — each held to its own shape.
test('the month’s TEJ file is downloaded, or the page says in words what holds the month back', async ({
  page,
}) => {
  await signIn(page);
  await inACompany(page, CSRF);
  await page.goto('/expenses');
  await page.getByTestId('expenses-tej-file').click();
  await expect(page.getByTestId('tej-file-title')).toBeVisible();
  expect(await wcagViolations(page)).toEqual([]);

  const downloaded = page.waitForEvent('download', { timeout: 15_000 }).catch(() => null);
  // The file waits, as every export does, for who is at the screen to prove it again, asked when it is asked for.
  const answered = page.waitForResponse(
    (response) =>
      response.url().includes('/exports/tej.xml') && response.request().method() === 'POST',
  );
  await page.getByTestId('tej-download').click();
  await proveIfHeldBack(page, OPERATOR_PASSWORD, answered);
  const refusal = page.getByTestId('tej-refusal');
  const outcome = await Promise.race([
    downloaded.then((file) => (file === null ? null : { file })),
    refusal.waitFor({ timeout: 15_000 }).then(() => ({ refused: true as const })),
  ]);
  expect(outcome, 'a file or a refusal').not.toBeNull();
  if (outcome !== null && 'file' in outcome && outcome.file !== null) {
    expect(outcome.file.suggestedFilename()).toMatch(/^\d{7}[A-Z]-\d{4}-\d{2}-0\.xml$/);
  } else {
    // Said in the person's language: no raw key, no API message.
    await expect(refusal).not.toContainText('expenses.tej_file');
    await expect(refusal).not.toBeEmpty();
    expect(await wcagViolations(page)).toEqual([]);
  }
});
