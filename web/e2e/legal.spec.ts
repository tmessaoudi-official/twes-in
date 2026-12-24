// SPDX-License-Identifier: AGPL-3.0-or-later
import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { wcagViolations } from './axe';
import { landed } from './landed';
import { NOTICE_CLOSED, OPERATOR_EMAIL, OPERATOR_PASSWORD, signIn } from './session';
import { proveIfHeldBack } from './step-up';
import { toast } from './toast';

// The copyright and legal links close every page, signed out or in, centred, inside the page so they scroll with it;
// each link opens its text over the page, and each text is also a page of its own, open to anyone.

test('the legal line closes the sign-in page, centred, and opens each text over the page', async ({
  page,
}) => {
  await page.goto('/login');
  const line = page.getByTestId('legal-footer');
  await expect(line).toBeVisible();
  await expect(line.getByTestId('legal-copyright')).toContainText(`© ${new Date().getFullYear()}`);
  await expect(line.getByRole('link')).toHaveCount(10);
  // Centred under the page, whatever the page puts beside it (the API status on sign-in).
  const [middle, width] = await line.evaluate((nav) => {
    const boxes = [...nav.children].map((child) => child.getBoundingClientRect());
    const left = Math.min(...boxes.map((box) => box.left));
    const right = Math.max(...boxes.map((box) => box.right));
    return [(left + right) / 2, document.documentElement.clientWidth];
  });
  expect(Math.abs(middle - width / 2)).toBeLessThan(2);

  // A text opens over the page, which stays where it was; it is also a page of its own, to share or open in a tab.
  await page.getByTestId('email').fill('typed@before.reading');
  await line.getByTestId('legal-link-mentions').click();
  const panel = page.getByRole('dialog');
  await expect(panel.getByTestId('legal-title')).toHaveText('Mentions légales');
  await expect(page).toHaveURL(/\/login$/);
  expect(await wcagViolations(page)).toEqual([]);
  await panel.getByTestId('legal-close').click();
  await expect(panel).toHaveCount(0);
  await expect(page.getByTestId('email')).toHaveValue('typed@before.reading');
  await expect(line.getByTestId('legal-licence')).toHaveAttribute('href', '/legal/source');

  // Opened directly, the page shows the text the API seeded (docs/SPEC.md § 8 row 148), a draft until validated, in
  // the interface's language or another; its « Retour » leads home, which sends a signed-out visitor to sign in.
  await page.goto('/legal/cookies');
  await expect(page.getByTestId('legal-title')).toHaveText('Cookies');
  await expect(page.getByTestId('legal-body')).toContainText('un seul cookie');
  await expect(page.getByTestId('legal-draft')).toBeVisible();
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('legal-language').click();
  await page.getByTestId('legal-language-ar').click();
  await expect(page.getByTestId('legal-body')).toHaveAttribute('dir', 'rtl');
  await expect(page.getByTestId('legal-body')).toHaveAttribute('lang', 'ar');
  expect(await wcagViolations(page)).toEqual([]);
  await page.getByTestId('legal-back').click();
  await expect(page).toHaveURL(/\/login$/);
});

// docs/SPEC.md § 7, 2026-10-07 14:28 and 14:31: each part's build, its hash on hover, the whole line copied on a click.
test('the legal line ends on the builds that answer, which a click copies for support', async ({
  page,
  context,
}) => {
  await context.grantPermissions(['clipboard-read', 'clipboard-write']);
  const served = await page.request.get('/version.json');
  const web = (await served.json()) as { version: string; commit: string };
  // nginx serves the images (CI, make up-images) and must keep no copy; the live dev server sets no caching of its own.
  if ((served.headers()['server'] ?? '').startsWith('nginx')) {
    expect(served.headers()['cache-control']).toBe('no-store');
  }
  const health = (await (await page.request.get('/api/health')).json()) as {
    build: { version: string | null; commit: string | null; mode: string };
    deployment: string | null;
  };
  // The Makefile and CI build every image with its version: an empty one here means the wiring broke.
  expect(web.version).toMatch(/^\d{4}\.\d{2}\.\d{2}\.\d+(-dirty)?$/);
  expect(health.build.version).toMatch(/^\d{4}\.\d{2}\.\d{2}\.\d+(-dirty)?$/);

  await page.goto('/login');
  const line = page.getByTestId('build-line');
  await expect(line.getByTestId('build-web')).toContainText(`Web ${web.version}`);
  await expect(line.getByTestId('build-api')).toContainText(`API ${health.build.version}`);
  if (health.deployment === null || health.deployment === 'prod') {
    await expect(line.getByTestId('build-deployment')).toHaveCount(0);
  } else {
    await expect(line.getByTestId('build-deployment')).toHaveText(`[${health.deployment}]`);
  }

  // The hashes come on hover, and on focus from the keyboard: the link before the line, then Tab.
  await line.hover();
  await expect(page.locator('.mat-mdc-tooltip-panel')).toContainText(
    `Web ${web.commit} · API ${health.build.commit}`,
  );
  await page.mouse.move(0, 0);
  await expect(page.locator('.mat-mdc-tooltip-panel')).toHaveCount(0);
  await page.getByTestId('legal-footer').getByRole('link').last().focus();
  await page.keyboard.press('Tab');
  await expect(line).toBeFocused();
  await expect(page.locator('.mat-mdc-tooltip-panel')).toContainText(`Web ${web.commit}`);
  expect(await wcagViolations(page)).toEqual([]);
  await line.click();
  await expect(toast(page)).toContainText(/copiée|copied/);
  const copied = await page.evaluate(() => navigator.clipboard.readText());
  expect(copied).toContain(`Web ${web.version} (${web.commit})`);
  expect(copied).toContain(`API ${health.build.version} (${health.build.commit})`);
});

// docs/SPEC.md § 7, 2026-10-07 14:24: a new web build is offered as a reload, never forced; a new API only moves the line.
test('a page learns a new web build is out when it comes back into view, and reloads only when asked', async ({
  page,
}) => {
  let release = false;
  await page.route('/version.json', async (route) => {
    const response = await route.fetch();
    const body = (await response.json()) as { version: string; commit: string };
    await route.fulfill({
      response,
      json: release ? { version: `${body.version}9`, commit: 'f00dfeed' } : body,
    });
  });
  await page.goto('/login');
  await expect(page.getByTestId('build-web')).toBeVisible();
  await page.getByTestId('email').fill('typed@before.reload');
  await expect(page.getByTestId('new-version')).toHaveCount(0);

  release = true;
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  await expect(page.getByTestId('new-version')).toBeVisible();
  await expect(page.getByTestId('email')).toHaveValue('typed@before.reload');
  expect(await wcagViolations(page)).toEqual([]);

  await page.getByTestId('new-version-reload').click();
  await expect(page.getByTestId('build-web')).toContainText('9');
  await expect(page.getByTestId('new-version')).toHaveCount(0);
});

test('the legal line closes a signed-in page, after its content, and a settings page beside its list', async ({
  page,
}) => {
  await signIn(page);
  const line = page.locator('main').getByTestId('legal-footer');
  await expect(line).toBeVisible();
  // It is the page's last thing, below what the page shows, not a bar pinned over it. Both boxes are read in one
  // moment, once the home has drawn its panels: read apart, a page still growing moves one between the two reads.
  await expect(page.getByTestId('greeting')).toBeVisible();
  const [mainBottom, lineBottom, contentBottom] = await page.evaluate(() => {
    const main = document.querySelector('main')!;
    const line = main.querySelector('[data-testid="legal-footer"]')!;
    const others = [...main.children].filter((child) => child.tagName !== 'APP-LEGAL-FOOTER');
    return [
      main.getBoundingClientRect().bottom,
      line.getBoundingClientRect().bottom,
      Math.max(...others.map((child) => child.getBoundingClientRect().bottom)),
    ];
  });
  expect(lineBottom).toBeLessThanOrEqual(mainBottom + 1);
  expect(lineBottom).toBeGreaterThan(contentBottom);
  expect(await wcagViolations(page)).toEqual([]);

  await page.goto('/members');
  await expect(page.getByTestId('settings-page').getByTestId('legal-footer')).toBeVisible();
  await expect(page.getByTestId('legal-footer')).toHaveCount(1);
});

test.describe('a first visit', () => {
  // A truly fresh browser: nothing stored, the notice never closed (row 149).
  test.use({ storageState: { cookies: [], origins: [] } });

  test('says what is stored at the foot of the page, over nothing, and stays closed once closed', async ({
    page,
  }) => {
    await page.goto('/login');
    const notice = page.getByTestId('cookie-notice');
    await expect(notice).toBeVisible();
    // Held at the foot of the window while the page is read…
    const viewport = page.viewportSize()!;
    expect(
      Math.abs(
        (await notice.boundingBox())!.y + (await notice.boundingBox())!.height - viewport.height,
      ),
    ).toBeLessThan(2);
    // …and, scrolled to the end, below the page's last line rather than over it.
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    const [lineBottom, noticeTop] = await page.evaluate(() => [
      document.querySelector('[data-testid="legal-footer"]')!.getBoundingClientRect().bottom,
      document.querySelector('[data-testid="cookie-notice"]')!.getBoundingClientRect().top,
    ]);
    expect(lineBottom).toBeLessThanOrEqual(noticeTop + 1);
    expect(await wcagViolations(page)).toEqual([]);

    // The app works while it is open: its link opens the Cookies text over the page.
    await notice.getByTestId('cookie-notice-more').click();
    const panel = page.getByRole('dialog');
    await expect(panel.getByTestId('stored-row').first()).toContainText('__Host-twes_session');
    await expect(page).toHaveURL(/\/login$/);
    await panel.getByTestId('legal-close').click();

    await page.getByTestId('cookie-notice-close').click();
    await expect(notice).toHaveCount(0);
    await page.reload();
    await expect(page.getByTestId('email')).toBeVisible();
    await expect(page.getByTestId('cookie-notice')).toHaveCount(0);
  });
});

test.describe('on a page shorter than the window', () => {
  // The home is about 1 500 px tall: a 2 400 px window leaves room below it.
  test.use({ viewport: { width: 1440, height: 2400 } });

  test('the legal line and the notice close the panel at its foot, not mid-screen', async ({
    page,
  }) => {
    // Audit 2026-10-06 V-8: both stopped under the content with the empty panel below them.
    await signIn(page);
    await page.evaluate((key) => localStorage.removeItem(key), NOTICE_CLOSED);
    await page.reload();
    await expect(page.getByTestId('greeting')).toBeVisible();
    await expect(page.getByTestId('cookie-notice')).toBeVisible();
    await expect
      .poll(() =>
        page.evaluate(() => {
          const panel = document.querySelector('mat-sidenav-content')!;
          const line = document.querySelector('main [data-testid="legal-footer"]')!;
          const notice = document.querySelector('[data-testid="cookie-notice"]')!;
          return [
            Math.round(
              panel.getBoundingClientRect().bottom - notice.getBoundingClientRect().bottom,
            ),
            Math.round(notice.getBoundingClientRect().top - line.getBoundingClientRect().bottom),
          ];
        }),
      )
      // The notice on the panel's foot, the legal line right above it (main's own bottom padding between them).
      .toEqual([0, expect.any(Number)]);
    const gap = await page.evaluate(() => {
      const line = document.querySelector('main [data-testid="legal-footer"]')!;
      const notice = document.querySelector('[data-testid="cookie-notice"]')!;
      return notice.getBoundingClientRect().top - line.getBoundingClientRect().bottom;
    });
    expect(gap).toBeGreaterThanOrEqual(0);
    expect(gap).toBeLessThanOrEqual(40);
  });
});

test.describe('on a phone', { tag: '@phone' }, () => {
  test.use({ viewport: { width: 390, height: 844 } });

  test('the notice stands on the bottom bar, never under it', async ({ page }) => {
    await signIn(page);
    await page.evaluate((key) => localStorage.removeItem(key), NOTICE_CLOSED);
    await page.reload();
    const notice = page.getByTestId('cookie-notice');
    await expect(notice).toBeVisible();
    await expect(page.getByTestId('bottom-bar')).toBeVisible();
    // The bar's height reaches the notice from a ResizeObserver, a frame after the bar is drawn.
    await expect
      .poll(() =>
        page.evaluate(() => {
          const notice = document.querySelector('[data-testid="cookie-notice"]')!;
          const bar = document.querySelector('[data-testid="bottom-bar"]')!;
          return Math.round(
            bar.getBoundingClientRect().top - notice.getBoundingClientRect().bottom,
          );
        }),
      )
      .toBe(0);
  });

  test('a stacked table cell reads its value as one text, never spread across the cell', async ({
    page,
  }) => {
    await signIn(page);
    await page.goto('/platform/legal');
    const cells = page.locator('[data-testid^="legal-others-"]');
    await expect(cells.first()).toBeVisible();
    // A labelled cell laid out as flex made every word run and every language name an item of its own, spread
    // between the label and the cell's end: « 2 à    English    et    العربية ». Pieces sharing a line sit one
    // space apart.
    // settled-read: every row is drawn at once from one answer, the first shown above: the read is of their layout
    const spread = await cells.evaluateAll((all) => {
      const pieces = (cell: Element): DOMRect[][] =>
        [...cell.childNodes]
          .filter(
            (node) =>
              (node.nodeType === Node.TEXT_NODE || node.nodeType === Node.ELEMENT_NODE) &&
              (node.textContent ?? '').trim() !== '',
          )
          .map((node) => {
            const range = document.createRange();
            range.selectNodeContents(node);
            return [...range.getClientRects()];
          });
      return all.flatMap((cell) => {
        const runs = pieces(cell);
        return runs.slice(1).flatMap((run, index) => {
          const before = runs[index].at(-1)!;
          const after = run[0];
          return Math.abs(before.top - after.top) < 3 && after.left - before.right > 8
            ? [`${cell.getAttribute('data-testid')}: ${Math.round(after.left - before.right)} px`]
            : [];
        });
      });
    });
    await expect(cells.locator('bdi').first()).toBeAttached();
    expect(spread).toEqual([]);
  });
});

test('stores in the browser nothing the Cookies page does not declare', async ({
  page,
  context,
}) => {
  // The declaration the gate checks the code against, read as the page reads it; this checks the running browser.
  const declared = [
    ...readFileSync('src/app/shared/legal/stored-items.ts', 'utf8').matchAll(/name: '([^']+)'/g),
  ].map(([, name]) => new RegExp(`^${name.replace(/\./g, '\\.').replace(/<[^>]+>/g, '.+')}$`));
  expect(declared.length).toBeGreaterThanOrEqual(6);

  await signIn(page);
  for (const path of ['/', '/invoices', '/members', '/account']) {
    await page.goto(path);
    await expect(page.locator('main h1').first()).toBeVisible();
    await landed(page, path);
  }
  const cookies = (await context.cookies()).map((cookie) => cookie.name);
  const keys = await page.evaluate(() => [
    ...Object.keys(localStorage),
    ...Object.keys(sessionStorage),
  ]);
  expect(cookies).toContain('__Host-twes_session');
  expect(keys).toContain(NOTICE_CLOSED);
  // Symfony's profiler (SecurityDataCollector) links a request to its authentication with these two, where it collects:
  // development only (docs/SPEC.md § 7, 2026-09-19), so production never sets them and the Cookies page does not list
  // them. Exempted by exact name, so any other cookie still reds here.
  const profiler = new Set(['main_auth_profile_token', 'main_deauth_profile_token']);
  const undeclared = [...cookies.filter((name) => !profiler.has(name)), ...keys].filter(
    (name) => !declared.some((rule) => rule.test(name)),
  );
  expect(undeclared).toEqual([]);
});

// docs/SPEC.md § 8 row 148: the operator publishes a page, which anyone then reads, marked a draft until validated.
// It writes Security in Arabic, which no other scenario reads; each run's text carries its own mark, so the latest
// version is always this run's, whatever an earlier run left (versions are only ever added).
test('the operator publishes a legal page, which a visitor reads as a draft until it is validated', async ({
  page,
  browser,
}) => {
  test.setTimeout(90_000);
  await signIn(page);
  // Every platform write waits for the operator's recent proof (docs/SPEC.md § 7), given only when asked: every
  // attempt counts against the operator's five in five minutes.
  await page.goto('/platform/legal');
  // The table shows one language at a time, the screen's first: Arabic is chosen above it.
  await page.getByTestId('legal-overview-language').click();
  await page.getByTestId('legal-overview-language-ar').click();
  await page.getByTestId('legal-cell-security-ar').click();
  await expect(page.getByTestId('legal-editor-body')).toHaveAttribute('dir', 'rtl');
  const mark = `نسخة ${Date.now()}`;
  await page.getByTestId('legal-editor-body').fill(`## الأمان\n\n${mark}`);
  await page.getByTestId('legal-preview-toggle').click();
  await expect(page.getByTestId('legal-body').locator('h2')).toHaveText('الأمان');
  const published = page.waitForResponse(
    (response) => response.url().endsWith('/versions') && response.request().method() === 'POST',
  );
  await page.getByTestId('legal-publish').click();
  await proveIfHeldBack(page, OPERATOR_PASSWORD, published);
  // The page ships a seeded draft, so the table's cell reads a draft either way: the history says whose it is.
  await expect(page.getByTestId('legal-version').first()).toContainText(OPERATOR_EMAIL);
  await expect(page.getByTestId('legal-validate')).toBeVisible();
  expect(await wcagViolations(page)).toEqual([]);

  const visitor = await browser.newContext();
  const reader = await visitor.newPage();
  await reader.goto('/legal/security');
  await reader.getByTestId('legal-language').click();
  await reader.getByTestId('legal-language-ar').click();
  await expect(reader.getByTestId('legal-body')).toContainText(mark);
  await expect(reader.getByTestId('legal-draft')).toBeVisible();

  const validated = page.waitForResponse(
    (response) => response.url().endsWith('/validate') && response.request().method() === 'POST',
  );
  await page.getByTestId('legal-validate').click();
  await proveIfHeldBack(page, OPERATOR_PASSWORD, validated);
  await expect(page.getByTestId('legal-validate')).toHaveCount(0);
  await reader.reload();
  await reader.getByTestId('legal-language').click();
  await reader.getByTestId('legal-language-ar').click();
  await expect(reader.getByTestId('legal-body')).toContainText(mark);
  await expect(reader.getByTestId('legal-draft')).toHaveCount(0);
  await visitor.close();
});

// docs/SPEC.md § 8 row 148: security.txt (RFC 9116) is written from the contact the operator fills in, at the fixed
// address the web server maps to the API. Each run gives its own address, so the file read is this run's.
test('the security contact the operator fills in is published in security.txt', async ({
  page,
}) => {
  await signIn(page);
  // Every platform write waits for the operator's recent proof (docs/SPEC.md § 7), given only when asked: every
  // attempt counts against the operator's five in five minutes.
  await page.goto('/platform/legal');
  const address = `security+${Date.now()}@twes.test`;
  await page.getByTestId('legal-identity-security.email').fill(address);
  const saved = page.waitForResponse(
    (response) =>
      // A form's keys are saved together, in one request.
      new URL(response.url()).pathname === '/api/platform/settings' &&
      response.request().method() === 'PUT',
  );
  await page.getByTestId('legal-identity-save').click();
  await proveIfHeldBack(page, OPERATOR_PASSWORD, saved);
  // The toast, not the button: the button is disabled while the save is still in flight, too.
  await expect(toast(page)).toBeVisible();

  const answer = await page.request.get('/.well-known/security.txt');
  expect(answer.status()).toBe(200);
  expect(answer.headers()['content-type']).toBe('text/plain; charset=utf-8');
  const text = await answer.text();
  expect(text).toContain(`Contact: mailto:${address}\n`);
  expect(text).toMatch(/^Expires: \d{4}-\d{2}-\d{2}T00:00:00Z$/m);
});

test.describe('signed out on a phone', { tag: '@phone' }, () => {
  test.use({ viewport: { width: 390, height: 844 }, storageState: { cookies: [], origins: [] } });

  test('the brand sits under the language and scheme row, its arrow clear of it', async ({
    page,
  }) => {
    // Audit 2026-10-06 V-23 (e): the arrow over the « i » rose into the row of the language and scheme menus.
    for (const path of ['/login', '/legal/mentions']) {
      await page.goto(path);
      await expect(page.getByTestId('brand-tagline')).toBeVisible();
      const [toolbarBottom, arrowTop] = await page.evaluate(() => {
        const arrow = document.querySelector('.twes-wordmark-arrow')!;
        return [
          document.querySelector('.twes-auth-toolbar')!.getBoundingClientRect().bottom,
          arrow.getBoundingClientRect().top + parseFloat(getComputedStyle(arrow, '::after').top),
        ];
      });
      expect(arrowTop, path).toBeGreaterThanOrEqual(toolbarBottom + 4);
    }
  });
});
