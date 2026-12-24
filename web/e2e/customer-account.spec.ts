// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, test } from '@playwright/test';
import { aCustomer, BILLED_IN_TUNIS, retireCustomer } from './catalogue';
import { inACompany, signIn } from './session';
import { tidiedAfterEach } from './tidy';

const afterCase = tidiedAfterEach();

// The customer's running account through the real stack: a new customer owes nothing, nothing is late, and the
// account stands above the statement it agrees with. The customer is deactivated afterwards (customers are never
// deleted), as the shared database outlives the run.
const CSRF = '0123456789abcdef0123456789abcdef';

test("a customer's account stands above their statement: what is due, what is late, the net balance", async ({
  page,
}) => {
  await signIn(page);
  await inACompany(page, CSRF);
  const id = await aCustomer(page, `ACC-${Date.now()}`, BILLED_IN_TUNIS);
  afterCase(async () => {
    await retireCustomer(page, id);
  });
  await page.goto(`/customers/${id}`);
  await page.getByRole('tab', { name: 'Relevé' }).click();

  const account = page.getByTestId('customer-account');
  await expect(account.getByRole('heading', { name: 'Compte du client' })).toBeVisible();
  await expect(account.getByTestId('account-balance')).toContainText('0,000');
  await expect(account.getByTestId('account-overdue')).toContainText('0,000');
  await expect(account.getByTestId('account-overdue-detail')).toHaveCount(0);
  await expect(account.getByTestId('account-owed')).toContainText('0,000');
  await expect(page.getByTestId('statement-closing')).toContainText('0,000');
});
