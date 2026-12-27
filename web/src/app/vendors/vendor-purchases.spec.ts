// SPDX-License-Identifier: AGPL-3.0-or-later

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { TextsParts } from '../shared/i18n/texts-part';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { VendorPurchasesSection } from './vendor-purchases';
import { VENDOR_PURCHASES_PAGE } from './vendor-purchases-facade';
import { VendorsApi } from './vendors-api';
import type { VendorPurchaseRow } from './vendors-types';
import { announceSaved } from '../shared/testing/live';
import { provideQuietFeedback } from '../shared/testing/feedback';
import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { RouteGates } from '../shell/permission-guard';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      purchase_history: {
        undated: 'date inconnue',
        invoice: 'facture {{number}}',
        quantity: 'quantité {{quantity}}',
        none: 'Aucun achat',
        more: 'Afficher plus',
        count: '{{count}} lignes',
      },
    });
  }
}

const line = (
  id: string,
  day: string | null,
  invoice: string | null,
  quantity: string | null,
): VendorPurchaseRow => ({
  id,
  productId: `p-${id}`,
  productReference: `REF-${id}`,
  productName: `Produit ${id}`,
  day,
  invoice,
  quantity,
  unitCost: '1.6882',
});

// A vendor's « Achats »: what was bought from it, the newest day first, the undated last, a page at a time.
describe('VendorPurchasesSection', () => {
  const api = { purchases: vi.fn() };
  const texts = { open: vi.fn() };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: () => true,
    hasModule: () => true,
  };
  let fixture: ComponentFixture<VendorPurchasesSection>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  // whenStable() does not wait for the mocked API's answer: a turn of the task queue lets the read finish.
  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(VendorPurchasesSection);
    fixture.componentRef.setInput('companyId', 'c1');
    fixture.componentRef.setInput('vendorId', 'v1');
    await settle();
  }

  beforeEach(() => {
    api.purchases.mockReset();
    texts.open.mockReset().mockResolvedValue(undefined);
    TestBed.configureTestingModule({
      imports: [VendorPurchasesSection],
      providers: [
        ...provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideTranslateService({ lang: 'fr', loader: provideTranslateLoader(StaticLoader) }),
        provideRouter([]),
        { provide: VendorsApi, useValue: api },
        { provide: TextsParts, useValue: texts },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  it('lists each line with its product, cost, day, invoice and quantity, the undated said so', async () => {
    api.purchases.mockResolvedValue({
      rows: [line('b2', '2024-02-03', 'FA-12', '72.000'), line('b1', null, null, null)],
      total: 2,
    });
    await open();

    expect(texts.open).toHaveBeenCalledWith('purchase-history');
    expect(api.purchases).toHaveBeenCalledWith('c1', 'v1', 1, VENDOR_PURCHASES_PAGE);
    expect(q('vendor-purchases-count')?.textContent).toContain('2 lignes');
    const dated = q('vendor-purchase-b2')?.textContent ?? '';
    expect(dated).toContain('REF-b2');
    expect(dated).toContain('Produit b2');
    expect(dated).toMatch(/1\D6882/);
    expect(dated).toContain('facture FA-12');
    expect(dated).toContain('quantité 72');
    expect(q('vendor-purchase-b2-product')?.getAttribute('href')).toBe('/products/p-b2');
    const undated = q('vendor-purchase-b1')?.textContent ?? '';
    expect(undated).toContain('date inconnue');
    expect(undated).not.toContain('facture');
    // Everything is on screen: nothing more to show.
    expect(q('vendor-purchases-more')).toBeNull();
  });

  it('names a product without a link for whoever may not open it', async () => {
    vi.spyOn(TestBed.inject(RouteGates), 'opens').mockImplementation(
      ([page]) => page !== '/products',
    );
    api.purchases.mockResolvedValue({ rows: [line('b1', null, null, null)], total: 1 });
    await open();

    expect(q('vendor-purchase-b1')?.textContent).toContain('Produit b1');
    expect(q('vendor-purchase-b1')?.querySelector('a')).toBeNull();
  });

  // Only an import of past purchases, its undo or its restore moves the lines; each names its product as it is called
  // today, and a vendor merged into this one brings its own.
  it.each(['import_run', 'vendor', 'product'])(
    'reads the lines again when %s changes elsewhere',
    async (kind) => {
      api.purchases.mockResolvedValue({ rows: [], total: 0 });
      await open();
      api.purchases.mockClear();

      await announceSaved(kind, 'x1');

      expect(api.purchases).toHaveBeenCalledWith('c1', 'v1', 1, VENDOR_PURCHASES_PAGE);
    },
  );

  it('reads nothing again when an order changes, which is never a line of this list', async () => {
    api.purchases.mockResolvedValue({ rows: [], total: 0 });
    await open();
    api.purchases.mockClear();

    await announceSaved('purchase_order', 'x1');

    expect(api.purchases).not.toHaveBeenCalled();
  });

  it('adds the next page under the lines shown when asked, until every line is there', async () => {
    api.purchases
      .mockResolvedValueOnce({ rows: [line('b3', '2025-01-01', null, null)], total: 2 })
      .mockResolvedValueOnce({ rows: [line('b1', null, null, null)], total: 2 });
    await open();

    q('vendor-purchases-more')?.click();
    await settle();

    expect(api.purchases).toHaveBeenLastCalledWith('c1', 'v1', 2, VENDOR_PURCHASES_PAGE);
    expect(q('vendor-purchase-b3')).not.toBeNull();
    expect(q('vendor-purchase-b1')).not.toBeNull();
    expect(q('vendor-purchases-more')).toBeNull();
  });

  it('keeps every line shown when a change elsewhere reads them again', async () => {
    api.purchases.mockImplementation(async (_company: string, _vendor: string, page: number) => ({
      rows: [line(`b${page}`, '2025-01-01', null, null)],
      total: 3,
    }));
    await open();
    q('vendor-purchases-more')!.click();
    await settle();

    await announceSaved('import_run', 'x1');
    await settle();

    expect(q('vendor-purchase-b1')).not.toBeNull();
    expect(q('vendor-purchase-b2')).not.toBeNull();
    expect(q('vendor-purchases-more')).not.toBeNull();
  });

  it('draws the lines read again, not a page asked before them that answers after', async () => {
    let late: (page: unknown) => void = () => undefined;
    api.purchases.mockResolvedValueOnce({
      rows: [line('b1', '2025-01-01', null, null)],
      total: 2,
    });
    await open();
    api.purchases.mockImplementationOnce(() => new Promise((resolve) => (late = resolve)));
    q('vendor-purchases-more')!.click();
    api.purchases.mockResolvedValue({
      rows: [line('b0', '2025-02-01', null, null)],
      total: 3,
    });
    await announceSaved('import_run', 'x1');

    late({ rows: [line('b2', null, null, null)], total: 2 });
    await settle();

    expect(q('vendor-purchase-b0')).not.toBeNull();
    expect(q('vendor-purchase-b2')).toBeNull();
    expect(q('vendor-purchases-count')?.textContent).toContain('3 lignes');
  });

  it('says so when nothing was bought from the vendor', async () => {
    api.purchases.mockResolvedValue({ rows: [], total: 0 });
    await open();

    expect(q('vendor-purchases-none')).not.toBeNull();
    expect(q('vendor-purchases-count')).toBeNull();
  });

  it('says the purchases could not be read, and reads them again on « Réessayer »', async () => {
    api.purchases
      .mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }))
      .mockResolvedValue({ rows: [], total: 0 });
    await open();
    expect(q('vendor-purchases-error')).not.toBeNull();

    q('vendor-purchases-retry')!.click();
    await settle();

    expect(api.purchases).toHaveBeenCalledTimes(2);
    expect(q('vendor-purchases-error')).toBeNull();
  });
});
