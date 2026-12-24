// SPDX-License-Identifier: AGPL-3.0-or-later
import { expect, test } from '@playwright/test';
import { aProduct, forget, gtin, withCodes } from './catalogue';
import { inACompany, signIn } from './session';
import { runToken } from './run';
import { tidiedAfterEach } from './tidy';

const afterCase = tidiedAfterEach();

// A wedge scanner's burst is told from a hand by the time between its keys. A page busy while the keys arrive handles
// them late and far apart, so the shell must time each key by when it arrived (`KeyboardEvent.timeStamp`, which
// Chromium stamps on arrival), never by when it was handled: measured under a 12x CPU throttle, keys sent back to back
// behind a 15 ms listener arrived under a millisecond apart and were handled 20 to 32 ms apart, past the 30 ms the
// app allows by default.
// `scan.ts` plays a burst inside the page with its times set by hand; this one sends real keys through the browser.
const CSRF = '0123456789abcdef0123456789abcdef';
const code = gtin(`201${String(Date.now() % 1_000_000_000).padStart(9, '0')}`);

test('a scan read while the page is busy and the processor slow still reads as one scan', async ({
  page,
  browserName,
}) => {
  test.skip(
    browserName !== 'chromium',
    'the processor is slowed and the keys sent through Chromium alone',
  );
  const run = runToken();
  await signIn(page);
  await inACompany(page, CSRF);
  const ids: string[] = [];
  afterCase(async () => {
    await forget(page, ids);
  });
  ids.push(await aProduct(page, `BUSY-${run}`));
  await withCodes(page, ids[0], [code]);

  await page.goto('/products');
  await expect(page.getByTestId('list-filter')).toBeVisible();
  await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
  // Every key costs the page 40 ms before the shell hears it, as a heavy screen's own listener would.
  await page.evaluate(() =>
    window.addEventListener(
      'keydown',
      () => {
        const until = performance.now() + 40;
        while (performance.now() < until) {
          // Busy on purpose: the next key waits in the browser's queue meanwhile.
        }
      },
      { capture: true },
    ),
  );

  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Emulation.setCPUThrottlingRate', { rate: 12 });
  // Before what was made is taken away, which the slowed page would take twelve times as long to do.
  afterCase(async () => {
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
  });
  // Sent back to back without waiting for each, as a scanner types: the browser queues them while the page works.
  const sends: Promise<unknown>[] = [];
  for (const key of [...code, 'Enter']) {
    const enter = key === 'Enter';
    const named = {
      key,
      code: enter ? 'Enter' : `Digit${key}`,
      windowsVirtualKeyCode: enter ? 13 : key.charCodeAt(0),
    };
    sends.push(
      cdp.send('Input.dispatchKeyEvent', {
        type: 'keyDown',
        ...named,
        text: enter ? '\r' : key,
      }),
    );
    sends.push(cdp.send('Input.dispatchKeyEvent', { type: 'keyUp', ...named }));
  }
  await Promise.all(sends);
  await expect(page.getByTestId('product-scan-card')).toContainText(`BUSY-${run}`, {
    timeout: 20_000,
  });
});
