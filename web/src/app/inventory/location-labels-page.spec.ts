// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, DOCUMENT, signal } from '@angular/core';
import { type ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthFacade } from '../auth/auth-facade';
import { InventoryFacade } from './inventory-facade';
import type { StockLocationRow } from './inventory-types';
import { codeSize, LocationLabelsPage } from './location-labels-page';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

const site: StockLocationRow = {
  id: '0192a0b1-0000-7000-8000-000000000001',
  establishmentId: 'e1',
  parentId: null,
  kind: 'site',
  code: '000',
  name: 'Siège',
  isDefault: true,
  childCount: 1,
  movementCount: 0,
  drawnOnFloorId: null,
  version: 1,
};
const rack: StockLocationRow = {
  ...site,
  id: '0192a0b1-0000-7000-8000-000000000002',
  parentId: site.id,
  kind: 'rack',
  code: 'R1',
  name: 'Rayonnage 1',
  isDefault: false,
  childCount: 0,
};

describe('LocationLabelsPage', () => {
  const locations = signal<readonly StockLocationRow[]>([]);
  const readFailed = signal(false);
  const facade = {
    locations: locations.asReadonly(),
    readFailed: readFailed.asReadonly(),
    error: computed(() => (readFailed() ? 'network' : null)),
    loadStockContext: vi.fn(),
  };
  const phoneAddress = signal<string | null>(null);
  const auth = {
    me: () => ({
      user: { id: 'u1' },
      company: { id: 'c1', name: 'Acme' },
      phoneAddress: phoneAddress(),
    }),
  };
  const print = vi.fn();
  let fixture: ComponentFixture<LocationLabelsPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  beforeEach(async () => {
    phoneAddress.set(null);
    facade.loadStockContext.mockReset().mockResolvedValue(undefined);
    locations.set([site, rack]);
    readFailed.set(false);
    print.mockReset();
    TestBed.configureTestingModule({
      imports: [LocationLabelsPage],
      providers: [
        provideRouter([]),
        provideTranslateService(),
        provideTranslateLoader(StaticLoader),
        { provide: InventoryFacade, useValue: facade },
        { provide: AuthFacade, useValue: auth },
      ],
    });
    const view = TestBed.inject(DOCUMENT).defaultView!;
    vi.spyOn(view, 'print').mockImplementation(print);
    fixture = TestBed.createComponent(LocationLabelsPage);
    locations.set([]);
    fixture.detectChanges();
    // Its read is still on its way: nothing is said of what it will find.
    expect(q('location-labels-empty')).toBeNull();
    locations.set([site, rack]);
    await fixture.whenStable();
    fixture.detectChanges();
  });

  it('prints one label per location: its code, its path, and a QR code of its own address', () => {
    expect(facade.loadStockContext).toHaveBeenCalledWith('c1');
    const label = q(`location-label-${rack.code}`);
    expect(label?.textContent).toContain('R1');
    expect(label?.textContent).toContain('000 › R1 — Rayonnage 1');
    const qr = label?.querySelector('svg[role="img"]');
    expect(qr).not.toBeNull();
    expect(q(`location-label-${site.code}`)).not.toBeNull();

    // With no address given for phones, this app's own, which count mode recognises.
    const origin = TestBed.inject(DOCUMENT).location.origin;
    const address = () =>
      (fixture.componentInstance as unknown as { address(id: string): string }).address(rack.id);
    expect(address()).toBe(`${origin}/stock/locations/${rack.id}`);

    // This spec's page is on localhost, which a phone would look for on itself: the installation names the one to print.
    phoneAddress.set('https://192.168.1.20');
    expect(address()).toBe(`https://192.168.1.20/stock/locations/${rack.id}`);
  });

  it('prints on asking, with the button left off the paper', () => {
    const button = q('location-labels-print');
    expect(button?.closest('.print\\:hidden')).not.toBeNull();
    button!.click();
    expect(print).toHaveBeenCalled();
  });

  it('leads back to the locations, with the link left off the paper', () => {
    // Audit 2026-10-06 V-22: the sheet had no way back.
    const back = q('location-labels-back');
    expect(back?.getAttribute('href')).toBe('/stock/locations');
    expect(back?.closest('.print\\:hidden')).not.toBeNull();
  });

  it('says a failed read with its retry, never that there is no location', async () => {
    const empty = 'location-labels-empty';
    const page = fixture.componentInstance as unknown as { readAgain(): Promise<void> };
    const settle = async (): Promise<void> => {
      await fixture.whenStable();
      fixture.detectChanges();
    };
    locations.set([]);
    readFailed.set(true);
    await page.readAgain();
    await settle();
    expect(q(empty)).toBeNull();
    expect(q('location-labels-error')).not.toBeNull();

    facade.loadStockContext.mockClear().mockImplementation(async () => readFailed.set(false));
    q('location-labels-retry')!.click();
    await settle();
    expect(facade.loadStockContext).toHaveBeenCalledExactlyOnceWith('c1');
    expect(q('location-labels-error')).toBeNull();
    expect(q(empty)).not.toBeNull();
  });

  it('keeps a code on one line, smaller as it grows, never broken at its hyphen', () => {
    // « RAYON / -A »: the code wrapped at its hyphen beside the QR code (audit V-22).
    const code = q(`location-label-${rack.code}`)?.querySelector(
      '[data-testid="location-label-code"]',
    );
    expect(code?.classList.contains('whitespace-nowrap')).toBe(true);
    expect(code?.classList.contains('break-all')).toBe(false);
    expect(codeSize('R1')).toContain('text-4xl');
    expect(codeSize('RAYON-A-12')).toContain('text-3xl');
    expect(codeSize('ENTREPOT-NORD-1')).toContain('text-2xl');
    expect(codeSize('ENTREPOT-NORD-ALLEE-12')).toBe('text-xl break-all');
  });
});
