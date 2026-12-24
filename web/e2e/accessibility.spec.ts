// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, type Page, test } from '@playwright/test';
import { forgetPresentationChoices } from './presentation';
import { inACompany, signIn as signInAsOperator } from './session';
import { axeAtRest, wcagViolations } from './axe';
import { sidewaysOverflow } from './overflow';
import { chooseLanguage } from './language';

// The design system's quality bar: axe's WCAG 2.1 A and AA rules hold on the screens listed below, in both colour
// schemes, the shell works at phone width, and the Content Security Policy is never violated while it is used. A screen
// is held here by a row of `WALK`, or by a scan in its own feature's scenario: one in neither is held by nothing.

const CSRF = '0123456789abcdef0123456789abcdef';

async function signIn(page: Page): Promise<void> {
  await signInAsOperator(page);
  // The scheme a scenario checks must be the default, not a choice a previous scenario left in the database.
  await forgetPresentationChoices(page);
}

async function expectAccessible(page: Page, screen: string): Promise<void> {
  expect(await wcagViolations(page), screen).toEqual([]);
}

test('the login page is accessible', async ({ page }) => {
  await page.goto('/login');
  await expect(page.getByTestId('email')).toBeVisible();
  await expectAccessible(page, 'login');
});

test('a scan reads an icon as an icon even when its font arrives late', async ({ page }) => {
  // axe decides whether a font draws icons from the first three it measures and keeps that answer for the rest of
  // the scan: measured before the icon font has arrived, every icon button on the screen reads as its name in words
  // and fails label-content-name-mismatch (a loaded machine, every shell button at once). The font is held back
  // here past its block period, so a scan that does not wait for it fails the same way every time.
  test.setTimeout(90_000);
  await page.route('**/material-symbols-outlined*.woff2', async (route) => {
    await new Promise((resolve) => setTimeout(resolve, 8_000));
    await route.continue();
  });
  await signIn(page);
  await page.goto('/customers');
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
  const violations = await wcagViolations(page);
  expect(
    violations.filter((violation) => violation.startsWith('label-content-name-mismatch')),
  ).toEqual([]);
});

test('the shell, the home page and the members page are accessible in light and dark', async ({
  page,
}) => {
  await signIn(page);
  await expect(page.getByTestId('greeting')).toBeVisible();
  await expectAccessible(page, 'home, light');

  await page.getByTestId('nav-settings').click();
  await page.getByTestId('nav-members').click();
  await expect(page.getByTestId('members-title')).toBeVisible();
  await expectAccessible(page, 'members, light');

  // Signed in, the scheme is in the member's menu (docs/SPEC.md § 7, 2026-09-25 17:22).
  await page.getByTestId('user-menu').click();
  await page.getByTestId('account-scheme-dark').click();
  await expect(page.locator('html')).toHaveClass(/theme-dark/);
  // axe must read the page, not the scheme menu's closing animation over it.
  await expect(page.locator('.mat-mdc-menu-panel')).toHaveCount(0);
  await expectAccessible(page, 'members, dark');
});

test('the shell keeps its content in landmarks, each named once', async ({ page }) => {
  const expectLandmarks = async (screen: string) => {
    const results = await (
      await axeAtRest(page)
    )
      .withRules(['region', 'landmark-unique', 'duplicate-id-aria'])
      .analyze();
    expect(
      results.violations.map(
        (violation) =>
          `${violation.id}: ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`,
      ),
      screen,
    ).toEqual([]);
  };

  await signIn(page);
  await expect(page.getByTestId('greeting')).toBeVisible();
  await expectLandmarks('home');

  // The settings area adds a second navigation beside the sidebar's.
  await page.getByTestId('nav-settings').click();
  await expect(page.getByTestId('settings-nav')).toBeVisible();
  await expectLandmarks('settings');
});

test(
  "at phone width the full navigation is a drawer behind the bottom bar's Plus button",
  { tag: '@phone' },
  async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await signIn(page);
    await page.goto('/members');
    await expect(page.getByTestId('members-title')).toBeVisible();
    // The settings navigation is one row above the page, not a column that pushes it off the screen.
    expect((await page.getByTestId('members-title').boundingBox())?.y ?? Infinity).toBeLessThan(
      300,
    );
    expect(await sidewaysOverflow(page)).toBeLessThanOrEqual(0);

    await expect(page.getByTestId('nav-home')).toBeHidden();
    await page.getByTestId('menu-toggle').click();
    await page.getByTestId('nav-home').click();
    await expect(page).toHaveURL(/\/$/);
    await expect(page.getByTestId('nav-home')).toBeHidden();
  },
);

test('the language switch translates the shell and the page', async ({ page }) => {
  await signIn(page);
  await expect(page.getByTestId('nav-home')).toContainText('Accueil');

  await chooseLanguage(page, 'en');

  await expect(page.getByTestId('nav-home')).toContainText('Home');
  await expect(page.getByTestId('greeting')).toContainText('Hello');
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');
});

// Screens whose own scenario makes no accessibility assertion, or makes its last one before reaching them. One walk
// covers them here, in both colour schemes, so that a screen added is a row in this table rather than an assertion
// nobody remembers to write.
const WALK: readonly (readonly [string, RegExp])[] = [
  ['/invoices', /\/invoices$/],
  ['/invoices/new', /\/invoices\/new$/],
  ['/company', /\/company$/],
  ['/customers', /\/customers$/],
  ['/customers/groups', /\/customers\/groups$/],
  ['/products', /\/products$/],
  ['/delivery-notes', /\/delivery-notes$/],
  ['/expenses', /\/expenses$/],
  ['/expenses/categories', /\/expenses\/categories$/],
  ['/fiscal/taxes', /\/fiscal\/taxes$/],
  ['/fiscal/units', /\/fiscal\/units$/],
  ['/settings', /\/settings$/],
  ['/imports/customers', /\/imports\/customers$/],
  ['/stock/valuation', /\/stock\/valuation$/],
  ['/accounting-export', /\/accounting-export$/],
  ['/company/roles', /\/company\/roles$/],
  ['/company/closing', /\/company\/closing$/],
  ['/company/support-access', /\/company\/support-access$/],
  ['/company/subscription', /\/company\/subscription$/],
];

async function walk(page: Page, scheme: string): Promise<void> {
  for (const [route, url] of WALK) {
    await page.goto(route);
    // Without this, a guard that redirected would have axe read the home page once per route and pass.
    await expect(page, `${route} (${scheme})`).toHaveURL(url);
    // ThemeFacade's effect writes the colour tokens and THEN toggles the class, in that order and in one
    // pass, so the class being on is proof the tokens are too. What can still undo it is ApiSettings.load(),
    // which clears known values to an empty map whenever the scope is re-evaluated: until the chain answers
    // again, the declared default is in force and the page falls back to light. Assert the scheme on every
    // route rather than once, or a late route is read half-reverted and reports a contrast violation that
    // belongs to the transition, not to the screen.
    await expect(page.locator('html'), `${route} is still ${scheme}`).toHaveClass(
      scheme === 'dark' ? /theme-dark/ : /^((?!theme-dark).)*$/,
    );
    await expect(page.getByRole('heading').first(), `${route} (${scheme})`).toBeVisible();
    // Again once the page has drawn: the URL above can match before a module guard sends the person home, and the
    // home page's heading would then be the one found (§ 8 row 10: an invoices module left off passed this way).
    await expect(page, `${route} (${scheme}), still there once drawn`).toHaveURL(url);
    // Nothing is excluded in dark any more: a tab label read 1.08:1, 3.2:1 or 14.42:1 because it was still fading from
    // the light scheme's colour when axe read it, which ThemeFacade now prevents (§ 8 row 28).
    const violations = await wcagViolations(page);
    // A control that shows no words must say what it does when pointed at (§ 7, 2026-09-16 review): its tooltip,
    // which the appLabel directive draws from its accessible name. The static gate covers Material icon buttons;
    // this reads every control actually on screen.
    const unexplained = await page.evaluate(() =>
      [
        ...document.querySelectorAll<HTMLElement>(
          'main button, main a[href], header button, header a[href]',
        ),
      ]
        .filter((control) => control.offsetParent !== null)
        .filter((control) => {
          const words = control.cloneNode(true) as HTMLElement;
          words
            .querySelectorAll('mat-icon, [aria-hidden="true"], .material-symbols-outlined')
            .forEach((icon) => icon.remove());
          return (
            (words.textContent ?? '').trim() === '' &&
            !control.classList.contains('mat-mdc-tooltip-trigger')
          );
        })
        .map((control) => control.getAttribute('data-testid') ?? control.outerHTML.slice(0, 80)),
    );
    expect
      .soft(unexplained, `${route}, ${scheme}: controls with no words and no tooltip`)
      .toEqual([]);
    // Soft, deliberately: a hard assertion stops the walk at the first bad screen and hides every screen
    // after it, so one violation would read as one screen's problem when it may be several. The run reports
    // them all and still fails.
    expect.soft(violations, `${route}, ${scheme}`).toEqual([]);
  }
}

// One analysis per screen does not fit the 30s default, and the failure is deceptive rather than loud: the test is torn
// down mid-analysis, axe reports "Test ended", and whatever it had collected so far surfaces as a violation on whichever
// screen the clock happened to reach. That wandered across four different screens before it was diagnosed, each time
// looking like a real contrast defect on a real page. Measured: about 2 s a screen alone, twice that beside other workers.
const WALK_TIMEOUT = WALK.length * 8_000;

test('every screen of the walk is accessible in the light scheme', async ({ page }) => {
  test.setTimeout(WALK_TIMEOUT);
  // A table that silently lost its rows would pass while checking nothing.
  expect(WALK.length).toBeGreaterThanOrEqual(19);
  await signIn(page);
  await inACompany(page, CSRF);
  await walk(page, 'light');
});

test('every screen of the walk is accessible in the dark scheme', async ({ page }) => {
  test.setTimeout(WALK_TIMEOUT);
  await signIn(page);
  await inACompany(page, CSRF);
  await page.goto('/');
  // The scheme is a stored setting written optimistically: ApiSettings.set() keeps the choice in state and
  // fires the PUT without awaiting it. Its load() — which runs whenever the scope is re-evaluated — starts
  // by clearing known values to an empty map before the chain answers, so a navigation early enough falls
  // back to the declared default and the page reverts to light mid-walk. That reads as an intermittent
  // contrast violation on whichever screen happened to paint during the gap. Await the write first.
  const stored = page.waitForResponse(
    (response) =>
      /\/settings\/presentation\.scheme$/.test(response.url()) &&
      response.request().method() !== 'GET',
  );
  // Signed in, the scheme is in the member's menu (docs/SPEC.md § 7, 2026-09-25 17:22).
  await page.getByTestId('user-menu').click();
  await page.getByTestId('account-scheme-dark').click();
  expect((await stored).status()).toBe(200);
  await expect(page.locator('html')).toHaveClass(/theme-dark/);
  // axe must read the page, not the scheme menu's closing animation over it.
  await expect(page.locator('.mat-mdc-menu-panel')).toHaveCount(0);
  await walk(page, 'dark');
  // And it must still be dark at the end, or the screens above were not all read in dark.
  await expect(page.locator('html'), 'the scheme held for the whole dark walk').toHaveClass(
    /theme-dark/,
  );

  // Put the scheme back. This walk is the test that MUST end where it started, because it is the only one
  // asserting the scheme on every route — but it is not the only one that changes it: the members walk and
  // the CSP test below both toggle to dark and leave it there, so after a full run of this file the stored
  // scheme is dark, which the next scenario of this file forgets as it signs in and another file's does not.
  // Inline, after every assertion, rather than in a file-wide `afterEach` — an afterEach would also run after
  // the signed-out tests, where `/api/auth/me` answers `authentication_required` with no `company` key at
  // all, and `forgetPresentationChoices` guards `me.company === null`, which `undefined` passes straight
  // through into `me.company.id`.
  await forgetPresentationChoices(page);
});

// The company switcher is deliberately NOT here: `company-switcher.html` renders it only when
// `companies().length > 1`, and the seeded operator belongs to one company, so the control does not exist on
// this fixture. Asserting it would be asserting a screen the suite cannot reach. company.spec.ts, which opens a
// second company, scans it open.
test('the notification centre is accessible', async ({ page }) => {
  await signIn(page);
  // The shell must have painted before the bell is there to click: signIn lands on the home page, whose
  // greeting is the last thing it renders.
  await expect(page.getByTestId('greeting')).toBeVisible();

  await page.getByTestId('notification-bell').click();
  await expect(page.locator('.notification-panel')).toBeVisible();
  await expectAccessible(page, 'notification centre');
});

test('using the shell raises no Content Security Policy violation', async ({ page }) => {
  const violations: string[] = [];
  page.on('console', (message) => {
    if (/content security policy/i.test(message.text())) {
      violations.push(message.text());
    }
  });

  await signIn(page);
  await page.getByTestId('nav-settings').click();
  await page.getByTestId('nav-members').click();
  // Signed in, the scheme is in the member's menu (docs/SPEC.md § 7, 2026-09-25 17:22).
  await page.getByTestId('user-menu').click();
  await page.getByTestId('account-scheme-dark').click();
  await page.reload();
  await expect(page.getByTestId('members-title')).toBeVisible();

  expect(violations).toEqual([]);
});

test('Ctrl K opens the command palette, which is accessible and takes the person where they typed', async ({
  page,
}) => {
  await signIn(page);
  await expect(page.getByTestId('greeting')).toBeVisible();

  await page.keyboard.press('Control+k');
  const input = page.getByTestId('command-input');
  await expect(input).toBeFocused();
  await expect(page.getByTestId('command-goto-home')).toBeVisible();
  await expectAccessible(page, 'command palette');

  await input.fill('nouveau client');
  await expect(page.getByRole('option')).toHaveCount(1);
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/customers\/new$/);
  await expect(page.getByTestId('command-palette')).toHaveCount(0);

  // The button in the top bar opens it too, and Escape closes it where it was.
  await page.getByTestId('command-open').click();
  await expect(input).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(page.getByTestId('command-palette')).toHaveCount(0);
  await expect(page).toHaveURL(/\/customers\/new$/);
});

test('Automatique follows the device until a scheme is chosen, and the sign-in page remembers the choice', async ({
  page,
}) => {
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.goto('/login');
  await expect(page.getByTestId('email')).toBeVisible();
  await expect(page.locator('html')).toHaveClass(/theme-dark/);
  await expect(page.getByTestId('scheme-menu')).toHaveAttribute('aria-label', /Automatique/);

  await page.getByTestId('scheme-menu').click();
  await expect(page.getByTestId('scheme-auto')).toHaveAttribute('aria-checked', 'true');
  await page.getByTestId('scheme-light').click();
  await expect(page.locator('html')).not.toHaveClass(/theme-dark/);

  await page.reload();
  await expect(page.getByTestId('email')).toBeVisible();
  await expect(page.locator('html'), 'a chosen scheme outlives the page').not.toHaveClass(
    /theme-dark/,
  );

  await page.getByTestId('scheme-menu').click();
  await page.getByTestId('scheme-auto').click();
  await expect(page.locator('html')).toHaveClass(/theme-dark/);
  await page.emulateMedia({ colorScheme: 'light' });
  await expect(page.locator('html'), 'and follows the device as it changes').not.toHaveClass(
    /theme-dark/,
  );
  await expectAccessible(page, 'login, scheme menu closed');
});

test('the sign-in page speaks the language chosen on it, after a reload too', async ({ page }) => {
  await page.goto('/login');
  await page.getByTestId('language-menu').click();
  await expect(page.getByTestId('language-fr')).toHaveAttribute('aria-selected', 'true');
  // Each language named in itself, with its name in the screen's language under it.
  await expect(page.getByTestId('language-en')).toContainText('English');
  await expect(page.getByTestId('language-en')).toContainText('Anglais');
  await page.getByTestId('language-en').click();
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');

  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');
  await expect(page.getByTestId('language-menu')).toHaveAttribute(
    'aria-label',
    // Ending with the code the button shows (WCAG 2.5.3).
    /^Language: English, EN$/,
  );
});

test('every page names itself in its tab, and moving to another page puts focus on its heading', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await signIn(page);
  await expect(page).toHaveTitle('Accueil · twes-in');

  await page.getByTestId('nav-customers').click();
  await expect(page).toHaveTitle('Clients · twes-in');
  await expect(page.locator('#main-content h1').first()).toBeFocused();

  await page.getByTestId('nav-invoices').click();
  await expect(page).toHaveTitle('Factures · twes-in');
  await expect(page.locator('#main-content h1').first()).toBeFocused();
});

// A floated label is drawn at three quarters of a box a third wider than its field (Material's own sizing), so on a
// phone a long one reached past the field: the platform page scrolled sideways by 44 px, and its delays' labels were
// cut mid-word (« … le soit défini »).
test(
  'at phone width a field’s label never widens the page, and the platform’s delays read in full',
  { tag: '@phone' },
  async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await signIn(page);
    await page.goto('/platform');
    const delays = page.getByTestId('platform-delays');
    await expect(delays.locator('input')).not.toHaveCount(0);
    expect(await sidewaysOverflow(page)).toBeLessThanOrEqual(0);
    await expect(delays.locator('mat-form-field')).not.toHaveCount(0);
    const cut = await delays.locator('mat-form-field').evaluateAll((fields) =>
      fields
        .map((field) => ({
          text: field.querySelector('mat-label')?.textContent?.trim() ?? '',
          label: field.querySelector('.mdc-floating-label')?.getBoundingClientRect(),
          words: field.querySelector('mat-label')?.getBoundingClientRect(),
        }))
        .filter(
          ({ label, words }) =>
            label === undefined || words === undefined || words.right > label.right + 1,
        )
        .map(({ text }) => text),
    );
    expect(cut).toEqual([]);
    // Any label, however long, stays inside its field: the page keeps the window's width.
    await delays
      .locator('mat-label')
      .first()
      .evaluate(
        (label) => (label.textContent = 'Un libellé bien trop long pour un téléphone '.repeat(4)),
      );
    await page.evaluate(
      () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))),
    );
    expect(await sidewaysOverflow(page)).toBeLessThanOrEqual(0);
  },
);

// Every feature's tabs swipe sideways and keep the open one in view (`PageTabs`); the platform's alone drew Material's
// chevrons, and on a phone its open tab could sit past the window's edge.
test(
  'at phone width the platform’s tabs swipe like every other page’s, the open one in view',
  { tag: '@phone' },
  async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await signIn(page);
    await page.goto('/platform?tab=demand');
    await expect(page.getByTestId('platform-tab-demand')).toHaveAttribute('aria-selected', 'true');
    await expect(page.locator('.mat-mdc-tab-header-pagination:visible')).toHaveCount(0);
    await expect(page.getByTestId('platform-tab-demand')).toBeInViewport({ ratio: 0.95 });
    await page.getByTestId('platform-tab-overview').evaluate((tab) => tab.scrollIntoView());
    await page.getByTestId('platform-tab-overview').click();
    await expect(page.getByTestId('platform-tab-overview')).toBeInViewport({ ratio: 0.95 });
  },
);
