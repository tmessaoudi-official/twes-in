// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, type Page, test, type WebSocketRoute } from '@playwright/test';
import { signIn } from './session';
import { toast } from './toast';
import { runToken } from './run';

// Live data (docs/SPEC.md § 7, 2026-09-17), through the real stack and Centrifugo: two tabs of the same company, one
// adds a customer group and the other shows it without being reloaded, then sees it go when it is deleted.
const CSRF = '0123456789abcdef0123456789abcdef';

test('a change made in one tab reaches a list open in another without a reload', async ({
  browser,
}) => {
  const name = `LIVE ${runToken()}`;
  const writer = await (await browser.newContext()).newPage();
  const watcher = await (await browser.newContext()).newPage();
  await signIn(writer);
  await signIn(watcher);

  // The list must already show a row: a first row into an empty list is shown by the empty state leaving, not
  // highlighted, since an empty read cannot be told from one not made yet.
  const seed = `${name} SEED`;
  await writer.evaluate(
    async ([csrf, group]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const created = await fetch(`/api/companies/${me.company.id}/customer-groups`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', 'csrf-token': csrf },
        body: JSON.stringify({ name: group, description: null }),
      });
      if (!created.ok) throw new Error(`creating ${group} answered ${created.status}`);
    },
    [CSRF, seed] as const,
  );

  await watcher.goto('/customers/groups');
  await expect(watcher.getByTestId(`customer-group-${seed}`)).toBeVisible();
  await expect(watcher.getByTestId('customer-group-add')).toBeVisible();
  // A marker a reload would erase: the row must arrive in this very document.
  await watcher.evaluate(() => ((window as unknown as { liveMarker: boolean }).liveMarker = true));

  await writer.goto('/customers/groups');
  await writer.getByTestId('customer-group-add').click();
  await writer.getByTestId('field-name').fill(name);
  await writer.getByTestId('customer-group-save').click();
  await expect(writer.getByTestId(`customer-group-${name}`)).toBeVisible();

  await expect(watcher.getByTestId(`customer-group-${name}`)).toBeVisible({ timeout: 10_000 });
  await expect(watcher.getByTestId(`customer-group-${name}`)).toHaveClass(/twes-row-new/);

  await writer.evaluate(
    async ([csrf, group]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const base = `/api/companies/${me.company.id}/customer-groups`;
      const groups = (await (await fetch(base)).json()) as { id: string; name: string }[];
      const found = groups.find((row) => row.name === group);
      if (!found) throw new Error(`${group} is not listed`);
      const deleted = await fetch(`/api/companies/${me.company.id}/record-removals`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', 'csrf-token': csrf },
        body: JSON.stringify({ subject: 'customer_group', ids: [found.id] }),
      });
      if (!deleted.ok) throw new Error(`deleting ${group} answered ${deleted.status}`);
    },
    [CSRF, name] as const,
  );

  await expect(watcher.getByTestId(`customer-group-${name}`)).toHaveCount(0, { timeout: 10_000 });
  await writer.evaluate(
    async ([csrf, group]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const base = `/api/companies/${me.company.id}/customer-groups`;
      const groups = (await (await fetch(base)).json()) as { id: string; name: string }[];
      const found = groups.find((row) => row.name === group);
      if (!found) throw new Error(`${group} is not listed`);
      const deleted = await fetch(`/api/companies/${me.company.id}/record-removals`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', 'csrf-token': csrf },
        body: JSON.stringify({ subject: 'customer_group', ids: [found.id] }),
      });
      if (!deleted.ok) throw new Error(`deleting ${group} answered ${deleted.status}`);
    },
    [CSRF, seed] as const,
  );
  expect(
    await watcher.evaluate(() => (window as unknown as { liveMarker?: boolean }).liveMarker),
  ).toBe(true);
});

/**
 * Saves the customer numbered `number` from `page` through the API, changing `changes`, as another person would. Given
 * a tab's name, the save claims to come from that tab, whose page then takes the announcement for its own echo and
 * never hears of it.
 */
async function reviseCustomer(
  page: Page,
  number: string,
  changes: Record<string, unknown>,
  tab?: string,
): Promise<void> {
  await page.evaluate(
    async ([csrf, customerNumber, fields, asTab]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      // The list is paged: the customer is found by its number, then read whole as the single record it is.
      const customerNumbered = async (company: string, wanted: string) => {
        const listed = (await (
          await fetch(`${company}/customers?q=${encodeURIComponent(wanted)}`)
        ).json()) as { member: { id: string; number: string }[] };
        const hit = listed.member.find((row) => row.number === wanted);
        return hit === undefined
          ? undefined
          : ((await (await fetch(`${company}/customers/${hit.id}`)).json()) as {
              id: string;
              number: string;
            });
      };
      const base = `/api/companies/${me.company.id}/customers`;
      const found = await customerNumbered(`/api/companies/${me.company.id}`, customerNumber);
      if (!found) throw new Error(`${customerNumber} is not listed`);
      const { id, ...saved } = found;
      const revised = await fetch(`${base}/${id}`, {
        method: 'PUT',
        headers: {
          'content-type': 'application/json',
          'csrf-token': csrf,
          ...(asTab === undefined ? {} : { 'X-Tab': asTab }),
        },
        body: JSON.stringify({ ...saved, ...fields }),
      });
      if (!revised.ok) throw new Error(`revising ${customerNumber} answered ${revised.status}`);
    },
    [CSRF, number, changes, tab] as const,
  );
}

test('an open customer takes what another person saved, and keeps what is being typed', async ({
  browser,
}) => {
  const run = runToken();
  const number = `LIVE-${run}`;
  const writer = await (await browser.newContext()).newPage();
  const watcher = await (await browser.newContext()).newPage();
  await signIn(writer);
  await signIn(watcher);
  // The watcher's tab is named in memory only; its requests carry the name.
  let watcherTab: string | undefined;
  watcher.on('request', (request) => {
    watcherTab = request.headers()['x-tab'] ?? watcherTab;
  });

  await watcher.goto('/customers/new');
  await watcher.getByTestId('field-number').fill(number);
  await watcher.getByTestId('field-name').fill(`Live ${run}`);
  await watcher.getByTestId('field-identifier__matricule_fiscal').fill('1234567A/B/M/000');
  await watcher.getByTestId('record-save').click();
  await expect(watcher).toHaveURL(/\/customers\/[0-9a-f-]{36}$/);
  await expect(watcher.getByTestId('customer-title')).toContainText(number);
  await watcher.evaluate(() => ((window as unknown as { liveMarker: boolean }).liveMarker = true));

  try {
    // Nothing typed: the saved phone arrives in place, and a toast says the record changed.
    await reviseCustomer(writer, number, { phone: '71000001' });
    await expect(watcher.getByTestId('field-phone')).toHaveValue('71 000 001', {
      timeout: 10_000,
    });
    await expect(toast(watcher)).toContainText('a modifié cette fiche');
    await expect(watcher.getByTestId('record-changed')).toHaveCount(0);

    // Typing the name: the typed name stays, the other field updates, and the name waits for a choice.
    await watcher.getByTestId('field-name').fill(`Mine ${run}`);
    await reviseCustomer(writer, number, { name: `Theirs ${run}`, phone: '71000002' });
    await expect(watcher.getByTestId('field-phone')).toHaveValue('71 000 002', {
      timeout: 10_000,
    });
    await expect(watcher.getByTestId('record-changed')).toBeVisible();
    await expect(watcher.getByTestId('field-name')).toHaveValue(`Mine ${run}`);
    await expect(watcher.getByTestId('field-conflict-name')).toContainText(`Theirs ${run}`);
    await watcher.getByTestId('field-take-theirs-name').click();
    await expect(watcher.getByTestId('field-name')).toHaveValue(`Theirs ${run}`);
    await expect(watcher.getByTestId('field-conflict-name')).toHaveCount(0);

    // The form now stands on the version it merged: a change typed over it is saved, not refused.
    await watcher.getByTestId('field-email').fill(`live-${run.toLowerCase()}@example.tn`);
    await watcher.getByTestId('record-save').click();
    await expect(toast(watcher)).toContainText('Le client a été enregistré.');

    // A save whose announcement never reached this tab: the next save here is refused, what it changed is merged,
    // what is typed stays, and saving again goes through.
    expect(watcherTab).toBeDefined();
    await reviseCustomer(writer, number, { phone: '71000003' }, watcherTab);
    await watcher.getByTestId('field-name').fill(`Again ${run}`);
    await watcher.getByTestId('record-save').click();
    await expect(toast(watcher)).toContainText('Rien n’a été enregistré');
    await expect(watcher.getByTestId('field-phone')).toHaveValue('71 000 003');
    await expect(watcher.getByTestId('field-name')).toHaveValue(`Again ${run}`);
    await watcher.getByTestId('record-save').click();
    await expect(toast(watcher)).toContainText('Le client a été enregistré.');
    await expect(watcher.getByTestId('field-phone')).toHaveValue('71 000 003');

    expect(
      await watcher.evaluate(() => (window as unknown as { liveMarker?: boolean }).liveMarker),
    ).toBe(true);
  } finally {
    await reviseCustomer(writer, number, { isActive: false });
  }
});

/** Adds the customer group `name` from `page` through the API, as another person would. */
async function addGroup(page: Page, name: string): Promise<void> {
  await page.evaluate(
    async ([csrf, group]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const created = await fetch(`/api/companies/${me.company.id}/customer-groups`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', 'csrf-token': csrf },
        body: JSON.stringify({ name: group, description: null }),
      });
      if (!created.ok) throw new Error(`creating ${group} answered ${created.status}`);
    },
    [CSRF, name] as const,
  );
}

/** Deletes the customer groups named `names` from `page` through the API, those already gone left alone. */
async function removeGroups(page: Page, names: readonly string[]): Promise<void> {
  await page.evaluate(
    async ([csrf, groups]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const listed = (await (
        await fetch(`/api/companies/${me.company.id}/customer-groups`)
      ).json()) as { id: string; name: string }[];
      const ids = listed.filter((row) => groups.includes(row.name)).map((row) => row.id);
      if (ids.length === 0) return;
      const deleted = await fetch(`/api/companies/${me.company.id}/record-removals`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', 'csrf-token': csrf },
        body: JSON.stringify({ subject: 'customer_group', ids }),
      });
      if (!deleted.ok) throw new Error(`deleting ${groups.join(', ')} answered ${deleted.status}`);
    },
    [CSRF, names] as const,
  );
}

test('a change made while the connection was away reaches the open list once it is back, the session read once', async ({
  browser,
}) => {
  const name = `LIVE ${runToken()}`;
  const before = `${name} BEFORE`;
  const away = `${name} AWAY`;
  const writer = await (await browser.newContext()).newPage();
  const watching = await browser.newContext();
  // The watcher's realtime connection passes through here, so it can be cut and refused while cut. Routed before the
  // sign-in: the shell connects as soon as the person is signed in.
  let phase: 'up' | 'cut' | 'back' = 'up';
  const connection: { socket?: WebSocketRoute } = {};
  let sessionReads = 0;
  let counting = false;
  await watching.routeWebSocket(/\/connection\/websocket/, (route) => {
    if (phase === 'cut') {
      void route.close({ code: 3000, reason: 'cut by the test' });
      return;
    }
    // The first connection once the cut is lifted: every read of the session from here is the reconnection's.
    if (phase === 'back') counting = true;
    connection.socket = route;
    route.connectToServer();
  });
  const watcher = await watching.newPage();
  watcher.on('request', (request) => {
    if (counting && new URL(request.url()).pathname === '/api/auth/me') sessionReads += 1;
  });
  await signIn(writer);
  await signIn(watcher);

  try {
    await watcher.goto('/customers/groups');
    await expect(watcher.getByTestId('customer-group-add')).toBeVisible();
    await watcher.evaluate(
      () => ((window as unknown as { liveMarker: boolean }).liveMarker = true),
    );

    // The connection is up and hears: a change arrives through it before it is cut, so the next one is a reconnection.
    await addGroup(writer, before);
    await expect(watcher.getByTestId(`customer-group-${before}`)).toBeVisible({ timeout: 10_000 });

    phase = 'cut';
    await connection.socket?.close({ code: 3000, reason: 'cut by the test' });
    await addGroup(writer, away);
    // What was published while the connection was away is never sent again: it can only come from reading again.
    await expect(watcher.getByTestId(`customer-group-${away}`)).toHaveCount(0);

    phase = 'back';
    // The client tries again after a pause that grows with each attempt refused, from half a second: the cut lasts one
    // request, so a second or two, well inside this wait, which leaves the cleanup its time within the test's own.
    await expect(watcher.getByTestId(`customer-group-${away}`)).toBeVisible({ timeout: 15_000 });
    expect(counting).toBe(true);
    expect(
      await watcher.evaluate(() => (window as unknown as { liveMarker?: boolean }).liveMarker),
    ).toBe(true);
    // The session was read once for the connection back, not once by the screens and once more by its own question.
    expect(sessionReads).toBe(1);
  } finally {
    await removeGroups(writer, [before, away]);
  }
});
