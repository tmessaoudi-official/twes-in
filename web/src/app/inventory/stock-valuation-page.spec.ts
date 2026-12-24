// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideQuietFeedback } from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { InventoryFacade } from './inventory-facade';
import type { InventoryError, StockValuation } from './inventory-types';
import { StockValuationPage } from './stock-valuation-page';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      inventory: {
        valuation: { none: 'Aucun stock', unvalued_note: 'Coût inconnu', estimated: 'estimé' },
      },
    });
  }
}

const worth: StockValuation = {
  total: '12000.000',
  estimated: false,
  lines: [
    {
      productId: 'p1',
      productReference: 'ART-001',
      productName: 'Portable',
      unitCode: 'C62',
      unitName: 'Unité',
      quantity: '20.000',
      unitCost: '600.0000',
      value: '12000.000',
      unvaluedQuantity: '0.000',
      estimatedQuantity: '0.000',
    },
    {
      productId: 'p2',
      productReference: 'ART-002',
      productName: 'Souris',
      unitCode: 'C62',
      unitName: 'Unité',
      quantity: '3.000',
      unitCost: null,
      value: '0.000',
      unvaluedQuantity: '3.000',
      estimatedQuantity: '0.000',
    },
  ],
};

// docs/SPEC.md § 7: what the stock is worth, each product at the weighted average of what came in.
describe('StockValuationPage', () => {
  const valuation = signal<StockValuation | null>(worth);
  const readFailed = signal(false);
  const shownError = signal<InventoryError | UnknownRefusal | null>(null);
  const facade = {
    valuation: valuation.asReadonly(),
    error: shownError.asReadonly(),
    readFailed: readFailed.asReadonly(),
    busy: signal(false).asReadonly(),
    loadValuation: vi.fn(),
    exportValuationUrl: vi.fn(
      (companyId: string, format: string) =>
        `/api/companies/${companyId}/exports/stock-valuation.${format}`,
    ),
  };
  let mayRead = true;
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: (permission: string) => mayRead || permission !== 'product.cost.read',
  };
  let fixture: ComponentFixture<StockValuationPage>;
  const q = (id: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${id}"]`);

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(StockValuationPage);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(() => {
    readFailed.set(false);
    shownError.set(null);
    valuation.set(worth);
    mayRead = true;
    facade.loadValuation.mockReset().mockResolvedValue(undefined);
    TestBed.configureTestingModule({
      imports: [StockValuationPage],
      providers: [
        ...provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: InventoryFacade, useValue: facade },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  it('reads the valuation and shows the total and each product at its average cost', async () => {
    await open();

    expect(facade.loadValuation).toHaveBeenCalledWith('c1');
    expect(q('stock-valuation-total')?.textContent).toMatch(/12\D?000/);
    const row = q('stock-valuation-ART-001')?.textContent ?? '';
    expect(row).toContain('Portable');
    expect(row).toMatch(/600/);
    // The quantity as the screen writes a number, the unit by its name; its code is the settings' word.
    expect(row).toMatch(/^ART-001Portable20\s*Unité/);
    expect(row).not.toContain('C62');
    expect(q('stock-valuation-unvalued-note')).not.toBeNull();
    expect(q('stock-valuation-total-estimated')).toBeNull();
    expect(q('stock-valuation-estimated-note')).toBeNull();
    expect(q('stock-valuation-estimated-ART-001')).toBeNull();
    // A table of money is taken out as a file, as every report is, the valuation's own.
    expect(q('stock-valuation-export')).not.toBeNull();
    expect(facade.exportValuationUrl).toHaveBeenCalledWith('c1', 'csv');
  });

  // C-02: what has no recorded cost is valued at the product's cost price now, and the figure says it is an estimate.
  // Audit 2026-10-06, C-7: a receipt or a sale by a teammate changes what the stock is worth.
  it('reads the valuation again when the stock, a product or its unit changes elsewhere', async () => {
    await open();
    for (const kind of ['stock', 'delivery_note', 'invoice', 'product', 'unit']) {
      facade.loadValuation.mockClear();
      await announceSaved(kind, 'x1');
      expect(facade.loadValuation, kind).toHaveBeenCalledWith('c1');
    }
  });

  it('marks an estimated value on its line and on the total', async () => {
    valuation.set({
      ...worth,
      estimated: true,
      lines: [{ ...worth.lines[0]!, estimatedQuantity: '5.000' }, worth.lines[1]!],
    });
    try {
      await open();

      expect(q('stock-valuation-total-estimated')?.textContent).toContain('estimé');
      expect(q('stock-valuation-estimated-note')).not.toBeNull();
      expect(q('stock-valuation-estimated-ART-001')?.textContent).toContain('estimé');
      expect(q('stock-valuation-estimated-ART-002')).toBeNull();
    } finally {
      valuation.set(worth);
    }
  });

  it('asks for nothing and says so when the person may not read what things cost', async () => {
    mayRead = false;
    await open();

    expect(facade.loadValuation).not.toHaveBeenCalled();
    expect(q('stock-valuation-forbidden')).not.toBeNull();
  });

  it('names what the API answered in the list, which says the failure when it has no line to show', async () => {
    valuation.set({ ...worth, lines: [] });
    readFailed.set(true);
    shownError.set({ unknown: 'quota_spent' });
    await open();

    expect(q('stock-valuation-error')).toBeNull();
    expect(q('list-failed')?.textContent).toContain('feedback.unknown_refusal');
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open();
    shownError.set('network');
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(q('stock-valuation-error')).not.toBeNull();
    expect(q('stock-valuation-retry')).toBeNull();

    readFailed.set(true);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    const before = facade.loadValuation.mock.calls.length;
    q('stock-valuation-retry')!.click();

    expect(facade.loadValuation).toHaveBeenCalledTimes(before + 1);
  });
});
