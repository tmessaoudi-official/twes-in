// SPDX-License-Identifier: AGPL-3.0-or-later
import type { Page } from '@playwright/test';

const STEPS = 12;
const FRAME = 16;

/**
 * One finger laid at `from` and drawn up the screen by `distance`, through Chrome's DevTools protocol: the browser
 * decides what scrolls, as it does under a real finger, which `scrollTo` and the wheel both leave out. The page needs a
 * context with `hasTouch`.
 */
export async function swipeUp(
  page: Page,
  from: { x: number; y: number },
  distance: number,
): Promise<void> {
  const devtools = await page.context().newCDPSession(page);
  await devtools.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [from] });
  for (let step = 1; step <= STEPS; step += 1) {
    await devtools.send('Input.dispatchTouchEvent', {
      type: 'touchMove',
      touchPoints: [{ x: from.x, y: from.y - (distance * step) / STEPS }],
    });
    await page.waitForTimeout(FRAME);
  }
  await devtools.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await devtools.detach();
}
