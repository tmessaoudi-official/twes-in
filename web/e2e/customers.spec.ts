// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, type Page, test } from '@playwright/test';
import { inACompany, signIn } from './session';
import { toast } from './toast';
import { wcagViolations } from './axe';
import { rowAction, rowMenuItem } from './rows';
import { runDigits, runToken } from './run';

// G4 through the real stack: in the seeded Tunisian company, the owner creates a customer group, gives it its own
// payment terms, files a business customer in it and finds the terms inherited on the customer, then adds a contact.
// One database is shared by the whole suite, so the names are unique to the run and the customer, which nothing else
// names, is deleted before the group is, which forgets its terms.
const CSRF = '0123456789abcdef0123456789abcdef';
const TERMS = 'field-document__payment_terms_days';

/** Deletes the run's customer, its contacts and defaults with it, then the group it was filed in. */
async function retire(page: Page, number: string, groupName: string): Promise<void> {
  await page.evaluate(
    async ([csrf, customerNumber, group]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      // The list is paged: the customer is found by its number among those its search answers.
      const customerNumbered = async (company: string, wanted: string) => {
        const listed = (await (
          await fetch(`${company}/customers?q=${encodeURIComponent(wanted)}`)
        ).json()) as { member: { id: string; number: string }[] };
        return listed.member.find((row) => row.number === wanted);
      };
      const base = `/api/companies/${me.company.id}`;
      const customer = await customerNumbered(base, customerNumber);
      if (customer) {
        const deleted = await fetch(`${base}/record-removals`, {
          method: 'POST',
          headers: { 'content-type': 'application/json', 'csrf-token': csrf },
          body: JSON.stringify({ subject: 'customer', ids: [customer.id] }),
        });
        if (!deleted.ok) throw new Error(`deleting ${customerNumber} answered ${deleted.status}`);
      }
      const groups = (await (await fetch(`${base}/customer-groups`)).json()) as {
        id: string;
        name: string;
      }[];
      const found = groups.find((row) => row.name === group);
      if (found) {
        const deleted = await fetch(`${base}/record-removals`, {
          method: 'POST',
          headers: { 'content-type': 'application/json', 'csrf-token': csrf },
          body: JSON.stringify({ subject: 'customer_group', ids: [found.id] }),
        });
        if (!deleted.ok) throw new Error(`deleting ${group} answered ${deleted.status}`);
      }
    },
    [CSRF, number, groupName] as const,
  );
}

test("a customer in a group inherits the group's payment terms and gets a contact", async ({
  page,
}) => {
  const run = runDigits();
  const groupName = `E2E ${run}`;
  const number = `E2E-${run}`;
  // The list is read for its group, a low column: on a laptop, with the name and city beside it, it gives way for
  // width. A wide window shows it.
  await page.setViewportSize({ width: 1600, height: 900 });
  await signIn(page);
  await inACompany(page, CSRF);
  try {
    await page.goto('/customers/groups');
    await page.getByTestId('customer-group-add').click();
    await page.getByTestId('field-name').fill(groupName);
    await page.getByTestId('customer-group-save').click();
    await expect(page.getByTestId(`customer-group-${groupName}`)).toBeVisible();

    await rowAction(page, `customer-group-${groupName}`, 'edit').click();
    await expect(page.getByTestId(TERMS)).toBeVisible();
    await page.getByTestId(TERMS).fill('45');
    await page.getByTestId('party-defaults-save').click();
    await expect(toast(page)).toContainText('Les valeurs par défaut ont été enregistrées.');

    await page.goto('/customers/new');
    await page.getByTestId('field-number').fill(number);
    await page.getByTestId('field-name').fill(`Carthage Conseil ${run}`);
    await page.getByTestId('field-identifier__matricule_fiscal').fill('1234567A/B/M/000');
    await page.getByTestId('field-customerGroupId').click();
    await page.getByRole('option', { name: groupName }).click();
    expect(await wcagViolations(page)).toEqual([]);
    await page.getByTestId('record-save').click();

    await expect(page).toHaveURL(/\/customers\/[0-9a-f-]{36}$/);
    await expect(page.getByTestId('customer-title')).toContainText(number);

    // The record splits into tabs (design review finding 4), so its defaults and its contacts are each one click away.
    await page.getByRole('tab', { name: 'Valeurs par défaut' }).click();
    await expect(page.getByTestId(TERMS)).toHaveValue('45');

    await page.getByRole('tab', { name: 'Contacts' }).click();
    await page.getByTestId('contact-add').click();
    await page.getByTestId('field-firstName').fill('Leila');
    await page.getByTestId('field-lastName').fill('Ben Salah');
    await page.getByTestId('contact-save').click();
    await expect(page.getByTestId('contacts-table')).toContainText('Leila Ben Salah');
    expect(await wcagViolations(page)).toEqual([]);

    // Deleted from its row's « ⋮ », it goes to the bin with nothing asked, and « Annuler » puts it back.
    const contactMenus = page.getByTestId('contacts-table').locator('[data-testid^="row-more-"]');
    await contactMenus.click();
    await rowMenuItem(page, 'remove').click();
    await expect(toast(page)).toContainText('« Leila Ben Salah » est supprimé.');
    await expect(contactMenus).toHaveCount(0);
    await toast(page).getByRole('button', { name: 'Annuler' }).click();
    await expect(page.getByTestId('contacts-table')).toContainText('Leila Ben Salah');

    await page.goto('/customers');
    // Filtered: the shared company holds more customers than a page, and this one may sort onto the next.
    await page.getByTestId('list-filter').fill(number);
    await expect(page.getByTestId(`customer-${number}`)).toContainText(groupName);
    // The API searched it, and the address keeps the search: a reload opens the same list.
    await expect(page).toHaveURL(new RegExp(`[?&]q=${number}`));
    await page.reload();
    await expect(page.getByTestId('list-filter')).toHaveValue(number);
    await expect(page.getByTestId(`customer-${number}`)).toBeVisible();

    // Row 197: two kinds OR'd, AND'd with a tax regime and the search, each answered by the API.
    await page.goto(`/customers?q=${number}&kind=company,individual&regime=standard`);
    await expect(page.getByTestId(`customer-${number}`)).toBeVisible();
    await page.goto(`/customers?q=${number}&regime=exempt`);
    await expect(page.getByTestId('list-no-match')).toBeVisible();
  } finally {
    await retire(page, number, groupName);
  }
});

// docs/SPEC.md § 7, 2026-09-26, row 139: a customer just created offers its next step, a new invoice naming them.
test('an e-mail the browser takes and the API refuses is said under the field, in the words a file is refused with', async ({
  page,
}) => {
  const run = runToken();
  const number = `E2E-${run}`;
  await signIn(page);
  await inACompany(page, CSRF);
  try {
    await page.goto('/customers/new');
    await page.getByTestId('field-number').fill(number);
    await page.getByTestId('field-name').fill(`Refus ${run}`);
    await page.getByTestId('field-identifier__matricule_fiscal').fill('1234567A/B/M/000');
    // An address with no dot in its domain: the one e-mail rule refuses it on the screen, as the API would.
    await page.getByTestId('field-email').fill('compta@carthage');
    await page.getByTestId('record-save').click();

    await expect(page.getByTestId('field-error-email')).toHaveText(
      'Une adresse e-mail s’écrit nom@domaine.extension (exemple : compta@exemple.tn). Vérifiez l’arobase et le point.',
    );
    await expect(page.getByTestId('field-email')).toBeFocused();
    await expect(page).toHaveURL(/\/customers\/new$/);

    await page.getByTestId('field-email').fill('compta@carthage.tn');
    await expect(page.getByTestId('field-error-email')).toHaveCount(0);
  } finally {
    await retire(page, number, `no group ${run}`);
  }
});

test('« Facturer ce client » from a customer just created opens a new invoice for them', async ({
  page,
}) => {
  const run = runToken();
  const number = `E2E-${run}`;
  const name = `Tunis Conseil ${run}`;
  await signIn(page);
  await inACompany(page, CSRF);
  try {
    await page.goto('/customers/new');
    await page.getByTestId('field-number').fill(number);
    await page.getByTestId('field-name').fill(name);
    await page.getByTestId('field-identifier__matricule_fiscal').fill('1234567A/B/M/000');
    await page.getByTestId('record-save').click();
    await expect(page).toHaveURL(/\/customers\/[0-9a-f-]{36}$/);

    const next = toast(page).getByTestId('toast-action');
    await expect(next).toHaveText('Facturer ce client');
    await next.click();
    // The address names the customer once, then forgets it: a reload is an ordinary new invoice.
    await expect(page).toHaveURL(/\/invoices\/new$/);
    await expect(page.getByTestId('invoice-customer')).toHaveValue(new RegExp(name));
  } finally {
    await retire(page, number, `no group ${run}`);
  }
});

// An address holding a filter value the API refuses (kept from before, or typed by hand) names that filter by its label,
// and « Effacer ce filtre » takes out that one alone, the other filters kept: the API names the parameter as it reads
// it (`taxRegime`), the list the filter a person set (« Régime fiscal »).
test('a refused filter of the address is named, and cleared alone', async ({ page }) => {
  await signIn(page);
  await inACompany(page, CSRF);
  await page.goto('/customers?kind=company&regime=nowhere');

  await expect(page.getByTestId('list-failed')).toHaveText(
    'Le filtre « Régime fiscal » de l’adresse de cette page n’est plus valable.',
  );
  await expect(page.getByTestId('list-filter-refused-clear')).toHaveText('Effacer tout');
  await page.getByTestId('list-filter-refused-clear-one').click();

  await expect(page).not.toHaveURL(/regime=/);
  await expect(page).toHaveURL(/kind=company/);
  await expect(page.getByTestId('list-failed')).toHaveCount(0);
});

// Closing or reloading the tab is not a navigation the app can guard: the browser's own question holds it, and only
// while something is unsaved (docs/SPEC.md § 7, 2026-09-21 18:20). `signIn` answers it by leaving.
test('a reload asks the browser’s question while a new customer is half typed, and not once nothing is', async ({
  page,
}) => {
  await signIn(page);
  await inACompany(page, CSRF);
  await page.goto('/customers/new');
  const asked: string[] = [];
  page.on('dialog', (dialog) => asked.push(dialog.type()));

  await page.getByTestId('field-name').fill('Half typed');
  await page.reload();
  await expect(page.getByTestId('field-name')).toHaveValue('');
  expect(asked).toEqual(['beforeunload']);

  await page.reload();
  await expect(page.getByTestId('field-name')).toBeVisible();
  expect(asked).toEqual(['beforeunload']);
});
