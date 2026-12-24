// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, test } from '@playwright/test';
import { removed } from './catalogue';
import { runDigits } from './run';
import {
  CODES_OPERATOR_EMAIL,
  OPERATOR_PASSWORD,
  OPERATOR_TOTP_SECRET,
  signInWithCode,
} from './session';
import { toast } from './toast';
import { freshTotp } from './totp';

// A session that lapses while a form holds unsaved work asks before it forgets anything: signing in again over the
// page keeps what was typed, and the save that the lapsed session refused goes through (row S5.6).
test('a session that lapses over unsaved work signs in again over the page, nothing typed lost', async ({
  page,
}) => {
  // Two codes, each waiting for a step nobody spent.
  test.setTimeout(120_000);
  // A session of its own: ending it here ends no other scenario's.
  await signInWithCode(page, CODES_OPERATOR_EMAIL);
  const run = runDigits();
  const name = `Reprise de session ${run}`;
  await page.goto('/customers/new');
  await page.getByTestId('field-number').fill(`E2E-AGAIN-${run}`);
  await page.getByTestId('field-name').fill(name);
  // A business customer in Tunisia carries its matricule fiscal.
  await page.getByTestId('field-identifier__matricule_fiscal').fill('1234567A/B/M/000');

  // The server forgets nothing; the browser loses the session's cookie, as an expired session reads to the API.
  await page.context().clearCookies();
  await page.getByTestId('record-save').click();

  await expect(page.getByTestId('again-unsaved')).toBeVisible();
  await page.getByTestId('again-sign-in').click();
  await expect(page.getByTestId('again-email')).toHaveText(CODES_OPERATOR_EMAIL);
  await expect(page.getByTestId('again-password')).toBeFocused();
  await page.getByTestId('again-password').fill(OPERATOR_PASSWORD);
  const code = page.getByTestId('again-code');
  // settled-read: the form is drawn with the proofs already known to be asked, the code's field among them or not
  if (!(await code.isVisible())) {
    // The step-up of this account asks no code: the sign-in says it owes one once the password is right.
    await page.getByTestId('again-confirm').click();
    await expect(code).toBeFocused();
  }
  await page.waitForTimeout(30_000 - (Date.now() % 30_000) + 1_000);
  await code.fill(await freshTotp(OPERATOR_TOTP_SECRET));
  await page.getByTestId('again-confirm').click();

  await expect(toast(page)).toContainText('ce que vous aviez saisi est toujours là');
  await expect(page).toHaveURL(/\/customers\/new$/);
  await expect(page.getByTestId('field-name')).toHaveValue(name);
  await page.getByTestId('record-save').click();
  await expect(page).toHaveURL(/\/customers\/[0-9a-f-]{36}$/);

  // Nothing names the run's customer: it leaves the shared company.
  await removed(page, 'customer', new URL(page.url()).pathname.split('/').at(-1) ?? '');
});
