// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { tabOnAddress } from './tab-address';

@Component({ changeDetection: ChangeDetectionStrategy.OnPush, template: '' })
class RecordPage {
  readonly drawn = signal<readonly string[]>(['record']);
  readonly tabs = tabOnAddress(this.drawn);
}

async function at(url: string) {
  TestBed.configureTestingModule({
    providers: [provideRouter([{ path: 'record', component: RecordPage }])],
  });
  const harness = await RouterTestingHarness.create();
  return { page: await harness.navigateByUrl(url, RecordPage), router: TestBed.inject(Router) };
}

describe('tabOnAddress, a record page whose tab is in its address', () => {
  it('waits for the tab named to be drawn, the first being on view until then', async () => {
    const { page, router } = await at('/record?tab=history');
    expect(page.tabs.index()).toBe(0);
    // The group says the tab it was put on: nobody chose it, and the one named is still waited for.
    page.tabs.choose(0);

    page.drawn.set(['record', 'contacts', 'history']);
    expect(page.tabs.index()).toBe(2);
    await Promise.resolve();
    expect(router.url).toBe('/record?tab=history');
  });

  it('names the tab chosen beside what the address says already, and the first by the page’s own address', async () => {
    const { page, router } = await at('/record?from=list');
    page.drawn.set(['record', 'contacts']);

    page.tabs.choose(1);
    expect(page.tabs.index()).toBe(1);
    await vi.waitFor(() => expect(router.url).toBe('/record?from=list&tab=contacts'));
    page.tabs.choose(0);
    await vi.waitFor(() => expect(router.url).toBe('/record?from=list'));
  });

  it('puts the record’s tab on view before what is wrong in it is shown, and at once when it is already there', async () => {
    const { page, router } = await at('/record?tab=contacts');
    page.drawn.set(['record', 'contacts']);
    const seen: number[] = [];

    page.tabs.onRecord(() => seen.push(page.tabs.index()));
    await vi.waitFor(() => expect(seen).toEqual([0]));
    await vi.waitFor(() => expect(router.url).toBe('/record'));

    page.tabs.onRecord(() => seen.push(page.tabs.index()));
    expect(seen).toEqual([0, 0]);
  });

  it('follows its address, and keeps the tab on view as others are drawn before it', async () => {
    const { page, router } = await at('/record?tab=contacts');
    page.drawn.set(['record', 'contacts']);
    expect(page.tabs.index()).toBe(1);
    page.drawn.set(['record', 'defaults', 'contacts']);
    expect(page.tabs.index()).toBe(2);

    await router.navigateByUrl('/record?tab=defaults');
    expect(page.tabs.index()).toBe(1);
    await router.navigateByUrl('/record?tab=unknown');
    expect(page.tabs.index()).toBe(0);
  });
});
