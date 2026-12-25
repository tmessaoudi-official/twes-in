// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { invitationTokenFor } from './mailpit';
import {
  inACompany,
  OPERATOR_EMAIL,
  OPERATOR_PASSWORD,
  signIn as signInAsOperator,
} from './session';
import { proveIfAsked, sendProving } from './step-up';
import { toast } from './toast';

const CSRF = '0123456789abcdef0123456789abcdef';
const PASSWORD = 'a-long-enough-password';

/**
 * An admin is offered on « Membres » only what the API lets an admin do (hunt N-1): nothing on an owner's row, no role
 * change on their own, and never « propriétaire » to give. The account is one of the run's own, on a session of its
 * own, since the operator's session is shared by every spec.
 */
test('an admin is offered nothing on an owner’s row and never the owner role', async ({
  page,
  request,
}) => {
  const address = `admin-${Date.now()}@twes.local`;
  await signInAsOperator(page);
  await inACompany(page, CSRF);
  await page.getByTestId('nav-settings').click();
  await page.getByTestId('nav-members').click();
  await page.getByTestId('member-email').fill(address);
  await page.getByTestId('member-role').click();
  await page.getByRole('option', { name: /administrateur/i }).click();
  await page.getByTestId('member-add').click();
  await proveIfAsked(page, OPERATOR_PASSWORD, toast(page));
  await expect(toast(page)).toContainText('invitation');
  const invitation = await invitationTokenFor(request, address);

  await page.context().clearCookies();
  await page.goto(`/invitations/${invitation}`);
  await page.getByTestId('invitation-name').fill('Admin Invité');
  await page.getByTestId('invitation-password').fill(PASSWORD);
  await page.getByTestId('invitation-submit').click();
  await expect(page).toHaveURL(/\/login$/);
  await page.getByTestId('email').fill(address);
  await page.getByTestId('login-continue').click();
  await page.getByTestId('password').fill(PASSWORD);
  await page.getByTestId('submit').click();
  await expect(page).toHaveURL(/\/$/);
  await inACompany(page, CSRF);

  await page.getByTestId('nav-settings').click();
  await page.getByTestId('nav-members').click();
  const ownerRow = page.getByTestId(`member-${OPERATOR_EMAIL}`);
  await expect(ownerRow).toBeVisible();
  await expect(
    ownerRow.locator(
      '[data-testid^="row-action-remove-"], [data-testid^="row-action-change-role-"]',
    ),
  ).toHaveCount(0);
  const more = ownerRow.locator('[data-testid^="row-more-"]');
  // settled-read: a row is drawn with its actions, its « ⋮ » among them where it has one
  if ((await more.count()) > 0) {
    await more.click();
    await expect(
      page.locator('[data-testid^="row-menu-remove-"], [data-testid^="row-menu-change-role-"]'),
    ).toHaveCount(0);
    await page.keyboard.press('Escape');
  }

  await page.getByTestId('member-role').click();
  await expect(page.getByRole('option', { name: /administrateur/i })).toBeVisible();
  await expect(page.getByRole('option', { name: /propriétaire/i })).toHaveCount(0);
});

/**
 * A company's own role managing the team without the company's settings (S0.10y): « Membres » offers it the roles the
 * API says it may give, the company's own whose every right its role holds, and nothing it may not. The roles list
 * once answered it 404, and the invitation form offered nothing at all. The roles and the account are the run's own.
 */
test('a manager of the team without the settings is offered the roles it may give', async ({
  page,
  request,
}) => {
  const run = Date.now();
  const address = `team-${run}@twes.local`;
  await signInAsOperator(page);
  await inACompany(page, CSRF);
  const companyId = await page.evaluate(async () => {
    const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
    return me.company.id;
  });
  const role = async (name: string, permissions: string[]): Promise<void> => {
    const made = await sendProving(
      page,
      OPERATOR_PASSWORD,
      'POST',
      `/api/companies/${companyId}/roles`,
      {
        name,
        permissions,
      },
    );
    expect(made.status).toBe(201);
  };
  await role(`equipe-${run}`, ['company.read', 'user.read', 'user.write', 'customer.read']);
  await role(`barista-${run}`, ['customer.read']);
  await role(`caisse-${run}`, ['customer.read', 'invoice.issue']);
  const invited = await sendProving(
    page,
    OPERATOR_PASSWORD,
    'POST',
    `/api/companies/${companyId}/members`,
    {
      email: address,
      role: `equipe-${run}`,
    },
  );
  expect(invited.status).toBe(201);
  const invitation = await invitationTokenFor(request, address);

  await page.context().clearCookies();
  await page.goto(`/invitations/${invitation}`);
  await page.getByTestId('invitation-name').fill('Équipe Invitée');
  await page.getByTestId('invitation-password').fill(PASSWORD);
  await page.getByTestId('invitation-submit').click();
  await expect(page).toHaveURL(/\/login$/);
  await page.getByTestId('email').fill(address);
  await page.getByTestId('login-continue').click();
  await page.getByTestId('password').fill(PASSWORD);
  await page.getByTestId('submit').click();
  await expect(page).toHaveURL(/\/$/);

  await page.getByTestId('nav-settings').click();
  await page.getByTestId('nav-members').click();
  await page.getByTestId('member-role').click();
  await expect(page.getByRole('option', { name: `barista-${run}` })).toBeVisible();
  await expect(page.getByRole('option', { name: `caisse-${run}` })).toHaveCount(0);
  await expect(page.getByRole('option', { name: /administrateur/i })).toHaveCount(0);

  // Demo is shared by every scenario: the member and the three roles made here go, the member first, as a role
  // someone holds is kept.
  await page.keyboard.press('Escape');
  await page.context().clearCookies();
  await signInAsOperator(page);
  await inACompany(page, CSRF);
  const listed = async (what: string): Promise<Record<string, unknown>[]> => {
    const answer = await sendProving(
      page,
      OPERATOR_PASSWORD,
      'GET',
      `/api/companies/${companyId}/${what}`,
    );
    expect(answer.status).toBe(200);
    // A request naming no format may be answered as JSON-LD, its rows under `member`.
    const body = answer.body as Record<string, unknown>[] | { member: Record<string, unknown>[] };
    return Array.isArray(body) ? body : body.member;
  };
  const member = (await listed('members')).find((row) => row['email'] === address);
  expect(member).toBeDefined();
  const removed = await sendProving(
    page,
    OPERATOR_PASSWORD,
    'DELETE',
    `/api/companies/${companyId}/members/${String(member?.['userId'])}`,
  );
  expect(removed.status).toBe(204);
  for (const made of (await listed('roles')).filter((row) =>
    String(row['name']).endsWith(`-${run}`),
  )) {
    const gone = await sendProving(
      page,
      OPERATOR_PASSWORD,
      'DELETE',
      `/api/companies/${companyId}/roles/${String(made['id'])}?version=${String(made['version'])}`,
    );
    expect(gone.status).toBe(204);
  }
  expect((await listed('roles')).filter((row) => String(row['name']).endsWith(`-${run}`))).toEqual(
    [],
  );
});
