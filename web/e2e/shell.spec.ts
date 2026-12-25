// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, type Page, test } from '@playwright/test';
import { choiceSaved } from './presentation';
import { inACompany, signIn } from './session';
import { wcagViolations } from './axe';
import { sidewaysOverflow } from './overflow';
import { expectHolds, pickOption } from './select';
import { chooseLanguage } from './language';
import { swipeUp } from './finger';
import { tidiedAfterEach } from './tidy';

const afterCase = tidiedAfterEach();

// The sidebar's desktop state through the real stack: the [ key turns it into a rail of named icons, the choice is
// the person's presentation setting and outlives a reload. One database is shared by the whole suite, so the
// operator's own choice is forgotten before and after.
const CSRF = '0123456789abcdef0123456789abcdef';
const SIDEBAR = 'presentation.sidebar';
const SHOW_COMING = 'presentation.show-coming';
const SHORTCUTS = 'presentation.shortcuts';
const FOLDED = 'presentation.folded-sections';
const SETTINGS_LIST = 'presentation.settings-list';

async function forgetSidebar(page: Page): Promise<void> {
  await forget(page, SIDEBAR);
}

async function forget(page: Page, setting: string): Promise<void> {
  const status = await page.evaluate(
    async ([csrf, key]) => {
      const me = (await (await fetch('/api/auth/me')).json()) as { company: { id: string } };
      const response = await fetch(`/api/companies/${me.company.id}/settings/${key}?level=user`, {
        method: 'DELETE',
        headers: { 'csrf-token': csrf },
      });
      return response.status;
    },
    [CSRF, setting],
  );
  expect(status).toBe(204);
}

test('the [ key collapses the sidebar to a rail of named icons, which outlives a reload', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  await forgetSidebar(page);
  afterCase(async () => {
    await forgetSidebar(page);
  });
  await page.reload();
  const nav = page.getByTestId('shell-nav');
  await expect(nav).toHaveAttribute('data-sidebar', 'expanded');

  const saved = page.waitForResponse(
    (response) =>
      response.url().includes(`/settings/${SIDEBAR}`) && response.request().method() === 'PUT',
  );
  await page.keyboard.press('BracketLeft');
  await expect(nav).toHaveAttribute('data-sidebar', 'rail');
  expect((await saved).ok()).toBe(true);
  await expect(page.getByTestId('nav-home')).toHaveAccessibleName(/Accueil/);
  // The page takes back the width the sidebar gave up.
  await expect
    .poll(async () => (await page.locator('#main-content').boundingBox())?.x ?? Infinity)
    .toBeLessThan(200);

  await page.reload();
  await expect(nav).toHaveAttribute('data-sidebar', 'rail');
  // Saved before the cleanup forgets it, or the save lands after and the next scenario opens on it.
  const expanded = choiceSaved(page, SIDEBAR);
  await page.getByTestId('sidebar-toggle').click();
  await expect(nav).toHaveAttribute('data-sidebar', 'expanded');
  await expanded;
});

test('the rail stays as tall as the window, so its foot is on screen however long the page', async ({
  page,
}) => {
  // The shell's container used to grow with its content: a home taller than the window pushed the rail's foot — the
  // account menu, the fold toggle — below the fold, where only scrolling the whole page reached it (two-factor.spec
  // timed out on it once « Premiers pas » lengthened the home). The page scrolls inside the content instead.
  await page.setViewportSize({ width: 1280, height: 500 });
  await signIn(page);
  await expect(page.getByTestId('greeting')).toBeVisible();
  for (const control of ['user-menu', 'sidebar-toggle']) {
    const box = await page.getByTestId(control).first().boundingBox();
    expect(box, control).not.toBeNull();
    expect((box?.y ?? Infinity) + (box?.height ?? 0), `${control} on screen`).toBeLessThanOrEqual(
      500,
    );
  }
  const panel = await page.locator('mat-sidenav-content').boundingBox();
  expect(
    (panel?.y ?? Infinity) + (panel?.height ?? 0),
    'the page panel ends inside the window',
  ).toBeLessThanOrEqual(500);
  // The account menu is taller than a 500 px window: Material caps its panel at the window and scrolls it, so the
  // last entry is reached inside the window rather than past the page's end.
  await page.getByTestId('user-menu').first().click();
  const logout = page.getByTestId('logout');
  await logout.scrollIntoViewIfNeeded();
  await expect(logout).toBeInViewport();
  await page.keyboard.press('Escape');
});

test('Escape closes « Créer » and leaves the sidebar where it is', async ({ page }) => {
  // The focus goes back to « Créer » inside the sidebar, where a second Escape used to hide the whole navigation with
  // nothing on screen to bring it back.
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  const create = page.getByTestId('create-open').first();
  await create.click();
  await expect(page.locator('.mat-mdc-menu-panel')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.locator('.mat-mdc-menu-panel')).toHaveCount(0);
  await expect(create).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(page.locator('mat-sidenav')).toHaveClass(/mat-drawer-opened/);
  await expect(page.getByTestId('nav-home')).toBeInViewport();
});

test(
  'the navigation follows the window: a rail of icons on a tablet, a bottom bar on a phone',
  { tag: '@phone' },
  async ({ page }) => {
    await page.setViewportSize({ width: 900, height: 800 });
    await signIn(page);
    const nav = page.getByTestId('shell-nav');
    await expect(nav).toHaveAttribute('data-window', 'medium');
    await expect(nav).toHaveAttribute('data-sidebar', 'rail');
    await expect(page.getByTestId('sidebar-toggle')).toHaveCount(0);
    await expect(page.getByTestId('bottom-bar')).toHaveCount(0);

    await page.setViewportSize({ width: 390, height: 844 });
    const bar = page.getByTestId('bottom-bar');
    await expect(bar).toBeVisible();
    await expect(page.getByTestId('bottom-nav-home')).toHaveAttribute('aria-current', 'page');
    const box = await bar.boundingBox();
    expect(box && box.y + box.height).toBeCloseTo(844, 0);
    // Measured once the layout has settled: straight after the resize the rail is still leaving and the page reads
    // 28 px too wide for a moment (CI 4ddf531c's last frame). A width that stays too wide still fails.
    await expect.poll(() => sidewaysOverflow(page)).toBeLessThanOrEqual(0);
  },
);

test(
  'on the phone bar every icon stands centred over its word, in a pill 32 px tall',
  { tag: '@phone' },
  async ({ page }) => {
    // A tab is a link and « Créer » or « Plus » a button: only the buttons centred their glyph, so three icons stood
    // left of their words.
    await page.setViewportSize({ width: 390, height: 844 });
    await signIn(page);
    const bar = page.getByTestId('bottom-bar');
    await expect(bar).toBeVisible();
    // settled-read: the bar is drawn whole from the nav manifest, shown above: the read is of its items as laid out
    const tabs = await bar.locator(':scope > a, :scope > button').evaluateAll((items) =>
      items.map((item) => {
        const pill = item.querySelector('.mat-icon')!.getBoundingClientRect();
        const range = document.createRange();
        range.selectNodeContents(item.querySelector('.mat-icon')!);
        const glyph = range.getBoundingClientRect();
        const word = item.querySelector('span')!.getBoundingClientRect();
        return {
          name: item.textContent?.trim() ?? '',
          glyph: glyph.x + glyph.width / 2,
          pill: pill.x + pill.width / 2,
          word: word.x + word.width / 2,
          height: pill.height,
          glyphMiddle: glyph.y + glyph.height / 2,
          pillMiddle: pill.y + pill.height / 2,
        };
      }),
    );
    expect(tabs.length).toBeGreaterThanOrEqual(4);
    for (const tab of tabs) {
      expect(Math.abs(tab.glyph - tab.pill), `${tab.name}: glyph in its pill`).toBeLessThanOrEqual(
        1,
      );
      expect(Math.abs(tab.pill - tab.word), `${tab.name}: pill over its word`).toBeLessThanOrEqual(
        1,
      );
      expect(
        Math.abs(tab.glyphMiddle - tab.pillMiddle),
        `${tab.name}: glyph mid-height`,
      ).toBeLessThanOrEqual(1);
      expect(tab.height, `${tab.name}: pill height`).toBeCloseTo(32, 0);
    }
  },
);

test(
  'on a phone the settings list stands alone, a setting opens without it, and the way back returns to it',
  { tag: '@phone' },
  async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await signIn(page);
    // One way in, and on a phone the drawer IS "Plus": no gear in the bar, nothing in the account menu either
    // (design review finding 8).
    await expect(page.getByTestId('settings-gear')).toHaveCount(0);
    await page.getByTestId('user-menu').click();
    await expect(page.getByTestId('account-settings')).toHaveCount(0);
    await page.keyboard.press('Escape');
    await page.getByTestId('menu-toggle').click();
    await page.getByTestId('nav-settings').click();
    await expect(page).toHaveURL(/\/company$/);
    const nav = page.getByTestId('settings-nav');
    await expect(nav).toBeVisible();
    await expect(page.getByTestId('settings-index')).toBeHidden();

    await page.getByTestId('settings-filter').fill('membres');
    await expect(page.getByTestId('nav-company-profile')).toHaveCount(0);
    await page.getByTestId('nav-members').click();
    await expect(page.getByTestId('members-title')).toBeVisible();
    await expect(nav).toBeHidden();
    expect(await sidewaysOverflow(page)).toBeLessThanOrEqual(0);

    await page.getByTestId('settings-back').click();
    await expect(page).toHaveURL(/\/company$/);
    await expect(nav).toBeVisible();

    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(page.getByTestId('settings-back')).toBeHidden();
    await expect(page.getByTestId('settings-index')).toBeVisible();
  },
);

// A finger, not a wheel or a scripted scroll, which would both move the page: since Chrome 144 a box holding its scroll
// (`overscroll-behavior: contain`) holds it with nothing to scroll of its own too, and the settings list, as long as its
// entries on a phone, swallowed every swipe that began on one: half the settings were out of reach.
test(
  'a finger scrolls the settings list to its last entry, on a phone and on a small tablet',
  { tag: '@phone' },
  async ({ browser, browserName }) => {
    test.skip(
      browserName !== 'chromium',
      'a finger is played through Chrome’s own DevTools protocol',
    );
    const context = await browser.newContext({
      viewport: { width: 412, height: 780 },
      hasTouch: true,
      isMobile: true,
    });
    const page = await context.newPage();
    await signIn(page);
    const panel = page.locator('.twes-shell-content');
    const scrolled = () => panel.evaluate((el) => el.scrollTop);
    for (const { width, height } of [
      { width: 412, height: 780 },
      { width: 820, height: 600 },
    ]) {
      await page.setViewportSize({ width, height });
      await page.goto('/company');
      const entries = page.getByTestId('settings-groups').getByRole('link');
      await expect(entries.last()).toBeAttached();
      await expect(entries.last()).not.toBeInViewport();
      expect(await scrolled()).toBe(0);
      const box = await page.getByTestId('nav-company-profile').boundingBox();
      if (box === null) throw new Error('the first setting is not drawn');
      const from = { x: box.x + box.width / 2, y: height * 0.7 };
      for (let swipe = 0; swipe < 12; swipe += 1) await swipeUp(page, from, height * 0.5);
      await expect.poll(scrolled, `the page moved at ${width} px`).toBeGreaterThan(0);
      await expect(entries.last()).toBeInViewport();
    }
    await context.close();
  },
);

test('the rail and the top bar keep every control clear of the next, down to the narrowest labelled window', async ({
  page,
}) => {
  await signIn(page);
  // The seeded operator's short name and company leave room a long one would not; CI met the overlap with both long.
  for (const width of [1200, 1280, 1600, 900]) {
    await page.setViewportSize({ width, height: 800 });
    await expect(page.getByTestId('user-menu')).toBeVisible();
    // A control another one covers cannot be clicked: the account button once lay over the gear at 1280 px (CI, row 37).
    const boxes = await page.evaluate(() =>
      [
        ...document.querySelectorAll<HTMLElement>(
          '.twes-shell-bar button, .twes-shell-bar a, .twes-rail > button, .twes-rail-foot > button',
        ),
      ]
        .filter((control) => control.offsetParent !== null)
        .map((control) => {
          const box = control.getBoundingClientRect();
          return {
            id: control.getAttribute('data-testid') ?? control.textContent?.trim() ?? '?',
            left: box.left,
            right: box.right,
            top: box.top,
            bottom: box.bottom,
          };
        }),
    );
    const overlaps = boxes.flatMap((a, i) =>
      boxes
        .slice(i + 1)
        .filter(
          (b) =>
            a.left < b.right - 1 &&
            b.left < a.right - 1 &&
            a.top < b.bottom - 1 &&
            b.top < a.bottom - 1,
        )
        .map((b) => `${a.id} × ${b.id}`),
    );
    expect(overlaps, `${width} px`).toEqual([]);
    await expect
      .poll(() => sidewaysOverflow(page), { message: `${width} px` })
      .toBeLessThanOrEqual(0);
  }
});

// docs/SPEC.md § 7, 2026-09-25 19:01: the vision's entries not built yet show, marked, open one page saying what they
// will do, and « Masquer ce qui arrive » takes them out of the menus for this person.
test('an entry not built yet says what it will do, and hiding what is coming takes it out of the rail', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  await forget(page, SHOW_COMING);
  afterCase(async () => {
    await forget(page, SHOW_COMING);
  });
  await page.reload();
  const register = page.getByTestId('nav-register');
  await expect(register.getByTestId('soon')).toBeVisible();
  await register.click();
  await expect(page).toHaveURL(/\/coming\/register$/);
  await expect(page.getByTestId('coming-heading')).toBeVisible();
  await expect(page.getByTestId('coming-meanwhile').locator('a')).toHaveAttribute(
    'href',
    '/invoices/new',
  );
  // Whether the roadmap schedules it, never which row: a customer reads this page.
  await expect(page.getByTestId('coming-roadmap')).toHaveText('Planifié');
  // Row 150: every planned module of the API's catalogue is in the menu, in the section where it will live.
  await page.getByTestId('nav-works').click();
  await expect(page).toHaveURL(/\/coming\/works$/);
  await expect(page.getByTestId('coming-version')).toBeVisible();
  await page.goto('/coming/portal');
  await expect(page.getByTestId('coming-roadmap')).toHaveText('Pas encore planifié');
  await page.goto('/coming/works');

  const hidden = choiceSaved(page, 'presentation.show-coming', 'false');
  await page.getByTestId('coming-hide').click();
  await expect(page).toHaveURL(/\/$/);
  await expect(page.getByTestId('nav-register')).toHaveCount(0);
  await hidden;
  await page.reload();
  await expect(page.getByTestId('nav-home')).toBeVisible();
  await expect(page.getByTestId('nav-register')).toHaveCount(0);
  await expect(page.getByTestId('nav-works')).toHaveCount(0);
});

// docs/SPEC.md § 7, 2026-09-26 11:17, row 151: beside a settings page the list stays where it is while the page scrolls,
// and folds to an 80 px rail with ], which outlives a reload; its search icon unfolds it with the filter focused.
test('the Paramètres list stays put while a page scrolls, and folds to a rail with ] until unfolded', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  await inACompany(page, CSRF);
  await forget(page, SETTINGS_LIST);
  afterCase(async () => {
    await forget(page, SETTINGS_LIST);
  });
  await page.goto('/settings');
  const list = page.getByTestId('settings-nav');
  const content = page.getByTestId('settings-page');
  await expect(page.getByTestId('settings-coming')).toBeVisible();
  const before = await list.boundingBox();
  // The page is longer than the window, and it is the page that scrolls, not the panel around both.
  expect(await content.evaluate((el) => el.scrollHeight > el.clientHeight)).toBe(true);
  await content.evaluate((el) => el.scrollTo(0, el.scrollHeight));
  await expect(page.getByTestId('settings-coming')).toBeInViewport();
  const after = await list.boundingBox();
  expect(after?.y).toBe(before?.y);
  expect(after?.height).toBe(before?.height);
  // Full height under the top bar: the list ends where the panel does, its foot on screen.
  await expect(page.getByTestId('settings-list-fold')).toBeInViewport();
  // Nothing inside the page reaches past it to stretch the panel: a hidden text or a check mark placed against the
  // panel made it as long as the page, and the wheel at the page's end then carried the list off screen.
  const panel = page.locator('.twes-shell-content');
  expect(await panel.evaluate((el) => el.scrollHeight - el.clientHeight)).toBeLessThanOrEqual(1);
  const area = await content.boundingBox();
  await page.mouse.move(
    (area?.x ?? 0) + (area?.width ?? 0) / 2,
    (area?.y ?? 0) + (area?.height ?? 0) / 2,
  );
  for (let turn = 0; turn < 10; turn += 1) await page.mouse.wheel(0, 600);
  await expect.poll(() => panel.evaluate((el) => el.scrollTop)).toBe(0);
  await expect(page.getByTestId('settings-list-fold')).toBeInViewport();

  // Out of any field, where a bare key is the shell's.
  await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
  await page.keyboard.press(']');
  await expect(list).toHaveAttribute('data-list', 'rail');
  expect(Math.round((await list.boundingBox())?.width ?? 0)).toBe(80);
  expect(await wcagViolations(page)).toEqual([]);

  await page.reload();
  await expect(page.getByTestId('settings-nav')).toHaveAttribute('data-list', 'rail');
  await page.getByTestId('settings-search').click();
  await expect(page.getByTestId('settings-nav')).toHaveAttribute('data-list', 'expanded');
  await expect(page.getByTestId('settings-filter')).toBeFocused();
});

// docs/SPEC.md § 7, 2026-09-26 22:54, row 153: the folded rail never scrolls as a whole. A wheel over the gear slid it
// up by 364 px, its company and « Créer » off the screen, because each folded entry's hidden name measured against the
// whole drawer; and the folded gear sat 14 px left of every other icon.
test('the folded rail stays put under a wheel, and its gear sits in line with the other icons', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  await inACompany(page, CSRF);
  await page.goto('/members');
  const rail = page.getByTestId('shell-nav');
  const gear = rail.getByTestId('nav-settings');
  await expect(gear).toBeVisible();
  const head = await page.getByTestId('rail-company').boundingBox();

  const box = (await gear.boundingBox())!;
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  for (let turn = 0; turn < 8; turn++) await page.mouse.wheel(0, 300);
  await expect
    .poll(() => page.evaluate(() => document.querySelector('mat-sidenav')!.scrollTop))
    .toBe(0);
  expect((await page.getByTestId('rail-company').boundingBox())?.y).toBe(head?.y);

  // Every folded icon on one vertical line: the gear's centre is the home icon's.
  const centre = (id: string) =>
    rail
      .getByTestId(id)
      .locator('mat-icon')
      .first()
      .evaluate((icon) => {
        const r = icon.getBoundingClientRect();
        return Math.round(r.left + r.width / 2);
      });
  expect(await centre('nav-settings')).toBe(await centre('nav-home'));
});

// docs/SPEC.md § 7, 2026-09-26 12:05, row 152: a section folds from its heading, the fold outlives a reload, and the
// section holding the page on view opens whatever was folded.
test('a menu section folds from its heading, stays folded after a reload, and opens for its own page', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  await inACompany(page, CSRF);
  await forget(page, FOLDED);
  afterCase(async () => {
    await forget(page, FOLDED);
  });
  await page.goto('/');
  const fold = page.getByTestId('nav-fold-manage');
  await expect(fold).toHaveAttribute('aria-expanded', 'true');
  await expect(page.getByTestId('nav-watch')).toBeVisible();

  await fold.click();
  await expect(fold).toHaveAttribute('aria-expanded', 'false');
  await expect(page.getByTestId('nav-watch')).toBeHidden();
  await expect(page.getByTestId('nav-invoices')).toBeVisible();
  expect(await wcagViolations(page)).toEqual([]);

  await page.reload();
  await expect(page.getByTestId('nav-fold-manage')).toHaveAttribute('aria-expanded', 'false');
  await expect(page.getByTestId('nav-watch')).toBeHidden();

  await page.goto('/watch');
  await expect(page.getByTestId('nav-fold-manage')).toHaveAttribute('aria-expanded', 'true');
  await expect(page.getByTestId('nav-watch')).toBeVisible();
  await expect(page.getByTestId('nav-watch')).toHaveAttribute('aria-current', 'page');
});

// docs/SPEC.md § 7, 2026-09-25 19:01: « Mon compte » from the member's menu, where « Montrer ce qui arrive » is set.
test('« Mon compte » opens from the member’s menu and turns what is coming off', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  await forget(page, SHOW_COMING);
  afterCase(async () => {
    await forget(page, SHOW_COMING);
  });
  await page.reload();
  await expect(page.getByTestId('nav-register')).toBeVisible();
  await page.getByTestId('user-menu').click();
  await page.getByTestId('account-page-link').click();
  await expect(page).toHaveURL(/\/account$/);
  await expect(page.getByRole('tab')).toHaveCount(4);

  await page.getByRole('tab', { name: /Préférences/ }).click();
  await expect(page).toHaveURL(/\/account\?tab=preferences$/);
  // The menu changes before the API has kept the choice: wait for the save, or the cleanup below runs first and
  // the save lands after it, leaving what is coming hidden for every later scenario of the run.
  const saved = page.waitForResponse(
    (response) =>
      response.url().includes('/settings/presentation.show-coming') &&
      response.request().method() === 'PUT',
  );
  await page.getByTestId('account-show-coming').getByRole('switch').click();
  expect((await saved).status()).toBe(200);
  await expect(page.getByTestId('nav-register')).toHaveCount(0);
});

// docs/SPEC.md § 7, 2026-09-24 22:51, row 125: each person gives the shell's keys their own, and restores the ruled ones.
test('a person gives « Créer » a key of their own in Préférences, which outlives a reload, and restores C', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  await inACompany(page, CSRF);
  await forget(page, SHORTCUTS);
  afterCase(async () => {
    await forget(page, SHORTCUTS);
  });
  await page.goto('/account?tab=preferences');
  const field = page.getByTestId('account-key-create');
  await expect(field).toHaveValue('C');
  // A key a page uses is refused with its reason, and the field goes back to the key kept.
  await field.fill('s');
  await expect(page.getByTestId('account-key-create-error')).toBeVisible();
  await expect(field).toHaveValue('C');
  await field.fill('k');
  await expect(page.getByTestId('account-key-create-error')).toHaveCount(0);
  await expect(field).toHaveValue('K');
  expect(await wcagViolations(page)).toEqual([]);

  // The API keeps it: after a reload, K opens « Créer » and the rail says K.
  await page.goto('/');
  await page.reload();
  await expect(page.getByTestId('greeting')).toBeVisible();
  await expect(page.getByTestId('create-open').locator('kbd')).toHaveAttribute('data-glyph', 'K');
  await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
  await page.keyboard.press('k');
  await expect(page.locator('[data-testid^="create-new-"]').first()).toBeVisible();
  await page.keyboard.press('Escape');

  await page.goto('/account?tab=preferences');
  await page.getByTestId('account-keys-restore').click();
  await expect(field).toHaveValue('C');
  await expect(page.getByTestId('account-keys-restore')).toHaveCount(0);
});

// docs/SPEC.md § 7, 2026-09-25 12:45, row 130: a date and a number format of one's own, kept by the API.
test('a person chooses how days and figures read in Préférences, which outlives a reload', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  await inACompany(page, CSRF);
  await forget(page, 'presentation.date-format');
  await forget(page, 'presentation.number-format');
  afterCase(async () => {
    await forget(page, 'presentation.date-format');
    await forget(page, 'presentation.number-format');
  });
  await page.goto('/account?tab=preferences');
  const preview = page.getByTestId('account-format-preview');
  await expectHolds(page, 'account-date-format', 'account-date-format-option-auto');
  await expect(preview).toContainText(/\d{2}\/\d{2}\/\d{4}/);

  await pickOption(page, 'account-date-format', 'account-date-format-option-ymd');
  await pickOption(page, 'account-number-format', 'account-number-format-option-comma-dot');
  await expect(preview).toContainText(/\d{4}-\d{2}-\d{2}/);
  await expect(preview).toContainText('1,234.56');
  expect(await wcagViolations(page)).toEqual([]);

  await page.reload();
  await expectHolds(page, 'account-number-format', 'account-number-format-option-comma-dot');
  await expect(preview).toContainText(/\d{4}-\d{2}-\d{2}/);
  await expect(preview).toContainText('1,234.56');
});

// What belongs to the device in hand, the scanner’s beep and its gap test, is on « Cet appareil », not in Préférences.
test('« Cet appareil » holds the scan’s beep and the scanner test, and Préférences no longer does', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  await inACompany(page, CSRF);
  await page.goto('/account?tab=preferences');
  await expect(page.getByTestId('account-show-coming')).toBeVisible();
  await expect(page.getByTestId('account-scanner')).toHaveCount(0);

  await page.getByRole('tab', { name: 'Cet appareil' }).click();
  await expect(page).toHaveURL(/\/account\?tab=device$/);
  await expect(page.getByTestId('account-scan-feedback')).toBeVisible();
  await expect(page.getByTestId('account-scanner-test')).toBeVisible();
  expect(await wcagViolations(page)).toEqual([]);
});

// « Mon compte »'s texts come with the page, not in the file every page waits for (shared/i18n/texts-part.ts).
test('« Mon compte » brings its own texts, never shows a key, and follows a language switch', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  const fetched: string[] = [];
  page.on('request', (request) => {
    const path = new URL(request.url()).pathname;
    if (path.startsWith('/i18n/')) fetched.push(path);
  });
  await signIn(page);
  await forget(page, 'presentation.language');
  afterCase(async () => {
    await forget(page, 'presentation.language');
  });
  await page.goto('/');
  await expect(page.getByTestId('greeting')).toBeVisible();
  expect(fetched.filter((path) => path.startsWith('/i18n/account/'))).toEqual([]);

  await page.goto('/account?tab=preferences');
  await expect(page.getByRole('tab', { name: /Préférences/ })).toBeVisible();
  expect(fetched).toContain('/i18n/account/fr.json');
  await expect(page.locator('main')).not.toContainText(/\baccount\.[a-z_]/);

  await chooseLanguage(page, 'en');
  await expect(page.getByRole('tab', { name: /Preferences/ })).toBeVisible();
  await expect(page.getByTestId('account-show-coming')).toContainText('Show what is coming');
  expect(fetched).toContain('/i18n/account/en.json');
  await expect(page.locator('main')).not.toContainText(/\baccount\.[a-z_]/);
});

test.describe('a document scrolled under the top bar', () => {
  test.use({ viewport: { width: 1280, height: 560 } });

  test('keeps its header in view below the top bar, with no field label drawn over it', async ({
    page,
  }) => {
    // Audit 2026-10-06 V-29: the header stuck at the panel's top, under the shell's bar, and the select labels
    // (z-index 10) were drawn over what showed of it.
    await signIn(page);
    await inACompany(page, CSRF);
    await page.goto('/invoices/new');
    await expect(page.getByTestId('invoice-title')).toBeVisible();
    // The title draws before the form, which waits for the company's data: scrolled any earlier, the page has nothing
    // to scroll, and the header stays at its place in the flow.
    await expect(page.locator('app-select').first()).toBeVisible();
    await page.evaluate(() => {
      const panel = document.querySelector('mat-sidenav-content')!;
      panel.scrollTop = panel.scrollHeight;
    });
    await expect
      .poll(() =>
        page.evaluate(() => {
          const bar = document
            .querySelector('.twes-shell-content > header')!
            .getBoundingClientRect();
          const header = document.querySelector('.twes-document-header')!.getBoundingClientRect();
          const title = document.querySelector('[data-testid="invoice-title"]')!;
          const box = title.getBoundingClientRect();
          const hit = document.elementFromPoint(box.left + 4, box.top + box.height / 2);
          // Every select's label, wherever the scroll left it: any of them passes under the header in turn.
          const over = [...document.querySelectorAll('app-select > span[id]')];
          return {
            below: Math.round(header.top - bar.bottom),
            titleShown: hit !== null && title.contains(hit),
            // A label lets the pointer through, so no hit test finds it: what paints it over the header is a z-index
            // at least the header's, in the panel they share.
            labelsOver: over.filter(
              (label) =>
                Number(getComputedStyle(label).zIndex) >=
                Number(getComputedStyle(document.querySelector('.twes-document-header')!).zIndex),
            ).length,
          };
        }),
      )
      .toEqual({ below: 0, titleShown: true, labelsOver: 0 });
  });
});
