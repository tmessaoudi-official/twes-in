// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideTranslateService, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../../auth/auth-facade';
import { TextsParts } from '../../shared/i18n/texts-part';
import { LiveChanges } from '../../shared/realtime/live-changes';
import { Session } from '../../shared/session/session';
import { BrowserStorageSettings } from '../../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../../shared/settings/settings-facade';
import { InventoryApi } from '../inventory-api';
import { StockHome } from './stock-home';

const TEXTS = {
  home: {
    stock: {
      title: 'Stock',
      value: 'Valeur du stock',
      see: 'Voir',
      value_caption: 'au coût moyen de ce qui est entré',
      value_estimated: 'dont une part estimée',
      negative: '{{count}} sous zéro',
      expired: '{{count}} périmés',
      clear: 'Ni stock sous zéro ni lot périmé.',
    },
  },
  feedback: {
    retry: 'Réessayer',
    panel_failed: 'Le panneau {{panel}} n’a pas pu être lu.',
    unknown_refusal: 'L’API a répondu {{code}}.',
    retry_panel: 'Réessayer : {{panel}}',
  },
  nav: { stock: 'Stock' },
};

describe('StockHome', () => {
  const costs = signal(false);
  const reloadOn = vi.fn();
  const open = vi.fn();
  const levels = vi.fn();
  const valuation = vi.fn();

  beforeEach(() => {
    costs.set(false);
    reloadOn.mockReset();
    open.mockReset().mockResolvedValue(undefined);
    levels
      .mockReset()
      .mockImplementation(async (_company: string, search: { negative: string | null }) => ({
        rows: [],
        total: search.negative === 'yes' ? 2 : 0,
      }));
    valuation.mockReset().mockResolvedValue({ total: '12000.500', estimated: true, lines: [] });
    TestBed.configureTestingModule({
      imports: [StockHome],
      providers: [
        provideRouter([]),
        provideTranslateService({ lang: 'fr' }),
        {
          provide: AuthFacade,
          useValue: {
            me: signal({
              user: { id: 'u1' },
              company: { id: 'c1', currency: 'TND', countryCode: 'TN' },
            }).asReadonly(),
            hasPermission: (permission: string) => costs() && permission === 'product.cost.read',
          },
        },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: LiveChanges, useValue: { reloadOn, onReconnected: vi.fn() } },
        { provide: TextsParts, useValue: { open } },
        { provide: InventoryApi, useValue: { levels, valuation } },
      ],
    });
    TestBed.inject(TranslateService).setTranslation('fr', TEXTS);
  });

  async function render() {
    const fixture = TestBed.createComponent(StockHome);
    await fixture.whenStable();
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    return {
      fixture,
      el,
      find: (id: string) => el.querySelector<HTMLElement>(`[data-testid="${id}"]`),
    };
  }

  it('opens the home’s texts and reads the stock again when a teammate moves it or the session changes', async () => {
    await render();
    expect(open).toHaveBeenCalledWith('home');
    const kinds = reloadOn.mock.calls[0]?.[0] as string[];
    for (const kind of [
      'stock',
      'delivery_note',
      'invoice',
      'product',
      'role',
      'membership',
      'module',
    ]) {
      expect(kinds).toContain(kind);
    }
  });

  it('takes the stock’s worth away the moment the right to read costs is, before any reload', async () => {
    costs.set(true);
    const { fixture, find } = await render();
    expect(find('home-stock')?.querySelector('[data-part="figure"]')).not.toBeNull();

    costs.set(false);
    fixture.detectChanges();

    expect(find('home-stock')?.querySelector('[data-part="figure"]')).toBeNull();
    expect(find('home-stock')?.querySelector('[data-part="label"]')?.textContent?.trim()).toBe(
      'Stock',
    );
    expect(find('home-stock')?.querySelector('[data-part="see"]')?.getAttribute('href')).toBe(
      '/stock',
    );
  });

  it('never asks what the stock is worth without the right to read costs, and shows what is wrong in it', async () => {
    const { find } = await render();

    expect(valuation).not.toHaveBeenCalled();
    expect(find('home-stock')?.querySelector('[data-part="label"]')?.textContent?.trim()).toBe(
      'Stock',
    );
    expect(find('home-stock')?.querySelector('[data-part="figure"]')).toBeNull();
    const negative = find('home-stock-negative');
    expect(negative?.textContent?.trim()).toBe('2 sous zéro');
    expect(negative?.getAttribute('href')).toBe('/stock?negative=yes');
    expect(find('home-stock-expired')).toBeNull();
  });

  it('shows what the stock is worth to a reader of costs, said to be partly estimated, and leads to the valuation', async () => {
    costs.set(true);
    const { find } = await render();

    expect(valuation).toHaveBeenCalledWith('c1');
    const tile = find('home-stock')!;
    expect(tile.querySelector('[data-part="label"]')?.textContent?.trim()).toBe('Valeur du stock');
    expect(tile.querySelector('[data-part="figure"]')?.textContent).toContain('TND');
    expect(tile.querySelector('[data-part="caption"]')?.textContent?.trim()).toBe(
      'dont une part estimée',
    );
    expect(tile.querySelector('[data-part="see"]')?.getAttribute('href')).toBe('/stock/valuation');
  });

  it('says the stock is clear when nothing is below zero or expired', async () => {
    levels.mockResolvedValue({ rows: [], total: 0 });
    const { find } = await render();

    expect(find('home-stock')?.querySelector('[data-part="blank"]')?.textContent?.trim()).toBe(
      'Ni stock sous zéro ni lot périmé.',
    );
  });

  it('says the stock could not be read, naming what the API answered, rather than drawing nothing', async () => {
    levels.mockRejectedValue(
      new HttpErrorResponse({ status: 409, error: { error: 'quota_spent' } }),
    );
    const { find } = await render();

    expect(find('home-stock-error')?.getAttribute('role')).toBe('alert');
    expect(find('home-stock-error')?.textContent).toContain('Le panneau Stock n’a pas pu être lu.');
    expect(find('home-stock-error')?.textContent).toContain('L’API a répondu quota_spent.');
    expect(find('home-stock-retry')?.getAttribute('aria-label')).toBe('Réessayer : Stock');
    expect(find('home-stock')).toBeNull();
  });

  it('offers to read the stock again where it says it could not, and shows it once read', async () => {
    levels.mockRejectedValue(new HttpErrorResponse({ status: 0 }));
    const { fixture, find } = await render();
    levels.mockReset().mockResolvedValue({ rows: [], total: 0 });

    const retry = find('home-stock-retry');
    expect(retry?.textContent?.trim()).toBe('Réessayer');
    retry?.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(levels).toHaveBeenCalledWith('c1', expect.objectContaining({ negative: 'yes' }));
    expect(find('home-stock-error')).toBeNull();
    expect(find('home-stock')).not.toBeNull();
  });

  it('says in the root’s words that the panel could not be read when its own texts did not come, and opens them again', async () => {
    open.mockRejectedValue(new HttpErrorResponse({ status: 0 }));
    const { fixture, el, find } = await render();

    expect(find('home-stock-error')?.getAttribute('role')).toBe('alert');
    expect(el.textContent).toContain('Le panneau Stock n’a pas pu être lu.');
    expect(el.textContent).not.toContain('home.stock.');

    open.mockReset().mockResolvedValue(undefined);
    find('home-stock-retry')?.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(open).toHaveBeenCalledWith('home');
    expect(find('home-stock-error')).toBeNull();
    expect(find('home-stock')).not.toBeNull();
  });
});
