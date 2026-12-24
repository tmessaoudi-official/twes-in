// SPDX-License-Identifier: AGPL-3.0-or-later

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../../auth/auth-facade';
import { FormatFacade } from '../../shared/i18n/format-facade';
import { ScanOffers } from '../../shared/scan/scan-offers';
import { Session } from '../../shared/session/session';
import { ProductScanCard, type ProductScanCardData } from './product-scan-card';
import { ProductsApi, ProductsRefused } from '../products-api';
import type { ProductScan } from '../products-types';
import { figuresIn } from '../../shared/testing/format';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

const pack: ProductScan = {
  productId: 'p1',
  reference: 'ART-001',
  name: 'Pâte à tartiner',
  isActive: true,
  code: '13017620422000',
  role: 'pack',
  quantity: 12,
  lot: 'LOT-7',
  useBy: '2027-05-31',
  serial: null,
  unitPriceNet: '12.500',
  unitPriceGross: '14.875',
  priceGross: '14.875',
  mainPhotoId: null,
};

describe('ProductScanCard', () => {
  const close = vi.fn();
  const scan = vi.fn();
  const products = vi.fn();
  const modules = new Set(['products', 'inventory']);
  const permissions = new Set(['product.read', 'stock.read']);
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasModule: (module: string) => modules.has(module),
    hasPermission: (permission: string) => permissions.has(permission),
  };
  let fixture: ComponentFixture<ProductScanCard>;
  let navigate: ReturnType<typeof vi.spyOn>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function open(
    code = ']C10113017620422000',
    onView: ProductScanCardData['onView'] = null,
  ): Promise<void> {
    TestBed.overrideProvider(MAT_DIALOG_DATA, { useValue: { code, onView } });
    fixture = TestBed.createComponent(ProductScanCard);
    navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  function press(key: string): void {
    q('product-scan-card')!.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));
    fixture.detectChanges();
  }

  beforeEach(() => {
    close.mockReset();
    scan.mockReset().mockResolvedValue(pack);
    products.mockReset().mockResolvedValue({ rows: [], total: 0 });
    modules.clear();
    ['products', 'inventory'].forEach((module) => modules.add(module));
    permissions.clear();
    ['product.read', 'stock.read'].forEach((permission) => permissions.add(permission));
    TestBed.configureTestingModule({
      imports: [ProductScanCard],
      providers: [
        provideRouter([]),
        provideTranslateService(),
        provideTranslateLoader(StaticLoader),
        { provide: MAT_DIALOG_DATA, useValue: { code: '' } },
        { provide: MatDialogRef, useValue: { close } },
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useValue: auth },
        { provide: ProductsApi, useValue: { scan, products } },
        { provide: FormatFacade, useValue: { ...figuresIn(), day: (value: string) => value } },
      ],
    });
  });

  it('shows what the scan names: the product, the pack it counts and what the GS1 scan carried', async () => {
    await open();

    expect(scan).toHaveBeenCalledWith('c1', ']C10113017620422000');
    const card = q('product-scan-card')!.textContent ?? '';
    expect(card).toContain('ART-001');
    expect(card).toContain('Pâte à tartiner');
    expect(q('product-scan-enters')?.textContent).toContain('products.scan.enters');
    expect(q('product-scan-lot')?.textContent).toContain('LOT-7');
    expect(q('product-scan-use-by')?.textContent).toContain('2027-05-31');
    expect(q('product-scan-serial')).toBeNull();
    expect(q('product-scan-retired')).toBeNull();
  });

  it('shows no picture for a product without a photo', async () => {
    await open();

    expect(q('product-scan-photo')).toBeNull();
  });

  it('shows the product’s main photo beside its name', async () => {
    scan.mockResolvedValue({ ...pack, mainPhotoId: 'ph1' });
    await open();

    expect(q('product-scan-photo')?.querySelector('img')?.getAttribute('src')).toBe(
      '/api/companies/c1/products/p1/photos/ph1/content?size=small',
    );
  });

  it('opens the product with Enter, its codes with C and its movements with M', async () => {
    await open();

    press('Enter');
    expect(navigate).toHaveBeenLastCalledWith('/products/p1');
    press('c');
    expect(navigate).toHaveBeenLastCalledWith('/products/p1?tab=codes');
    press('M');
    expect(navigate).toHaveBeenLastCalledWith('/stock/movements?productId=p1');
    expect(close).toHaveBeenCalledTimes(3);
  });

  it('offers no movements to somebody who may not read the stock', async () => {
    permissions.delete('stock.read');
    await open();

    expect(q('product-scan-action-movements')).toBeNull();
    press('m');
    expect(navigate).not.toHaveBeenCalled();
    expect(q('product-scan-action-sheet')).not.toBeNull();
  });

  it('says a retired product is retired', async () => {
    scan.mockResolvedValue({ ...pack, isActive: false });
    await open();

    expect(q('product-scan-retired')?.textContent).toContain('products.scan.retired');
  });

  it('says no product answers to the code, and Enter searches the catalogue for it', async () => {
    scan.mockResolvedValue(null);
    await open('ABC 12');

    expect(q('product-scan-none')?.textContent).toContain('products.scan.none');
    expect(q('product-scan-card')!.textContent).toContain('ABC 12');
    press('Enter');
    expect(navigate).toHaveBeenLastCalledWith('/products?q=ABC%2012');
  });

  it('says the lookup failed rather than that nothing matched', async () => {
    scan.mockRejectedValue(new ProductsRefused('network'));
    await open();

    expect(q('product-scan-failed')?.textContent).toContain('products.errors.network');
    expect(q('product-scan-none')).toBeNull();
  });

  it('looks the code up again on « Réessayer »', async () => {
    scan.mockRejectedValueOnce(new ProductsRefused('network'));
    await open();
    expect(q('product-scan-failed')).not.toBeNull();

    q('product-scan-retry')!.click();
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(scan).toHaveBeenCalledTimes(2);
    expect(q('product-scan-failed')).toBeNull();
  });

  it('starts an invoice, a delivery note or a quote with the product scanned, for somebody who may write them', async () => {
    ['invoices', 'delivery_notes', 'quotes'].forEach((module) => modules.add(module));
    ['invoice.write', 'delivery_note.write', 'quote.write'].forEach((permission) =>
      permissions.add(permission),
    );
    await open();

    press('i');
    expect(navigate).toHaveBeenLastCalledWith('/invoices/new?scan=%5DC10113017620422000');
    press('l');
    expect(navigate).toHaveBeenLastCalledWith('/delivery-notes/new?scan=%5DC10113017620422000');
    press('d');
    expect(navigate).toHaveBeenLastCalledWith('/quotes/new?scan=%5DC10113017620422000');
  });

  it('offers no new document without its module or the right to write it', async () => {
    modules.add('invoices');
    permissions.add('delivery_note.write');
    permissions.add('quote.write');
    await open();

    expect(q('product-scan-action-invoice')).toBeNull();
    expect(q('product-scan-action-delivery_note')).toBeNull();
    expect(q('product-scan-action-quote')).toBeNull();
  });

  it('offers no new document for a product no longer sold', async () => {
    modules.add('invoices');
    permissions.add('invoice.write');
    scan.mockResolvedValue({ ...pack, isActive: false });
    await open();

    expect(q('product-scan-action-invoice')).toBeNull();
    expect(q('product-scan-action-sheet')).not.toBeNull();
  });

  it('offers to create the product a code nobody holds names, first, or to add the code to one', async () => {
    permissions.add('product.write');
    scan.mockResolvedValue(null);
    products.mockResolvedValue({
      rows: [{ id: 'p9', reference: 'VIS-6', name: 'Vis 6x40' }],
      total: 1,
    });
    await open('ABC 12');

    press('Enter');
    expect(navigate).toHaveBeenLastCalledWith('/products/new?barcode=ABC%2012');

    press('a');
    await fixture.whenStable();
    fixture.detectChanges();
    const input = q('product-scan-attach') as HTMLInputElement;
    expect(input).not.toBeNull();
    // The picker takes the keyboard at once: the next keys are the product's words.
    expect(document.activeElement).toBe(input);
    // Letters typed into the picker are the search, not the card's keys.
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'r', bubbles: true }));
    expect(navigate).toHaveBeenCalledTimes(1);
    input.dispatchEvent(new Event('focusin'));
    await fixture.whenStable();
    fixture.detectChanges();
    const option = Array.from(document.body.querySelectorAll<HTMLElement>('mat-option')).find(
      (each) => each.textContent?.includes('Vis 6x40'),
    );
    option!.click();
    await fixture.whenStable();

    expect(products).toHaveBeenCalledWith('c1', expect.objectContaining({ isActive: true }));
    expect(navigate).toHaveBeenLastCalledWith('/products/p9?tab=codes&add=ABC%2012');
  });

  it('offers neither to create nor to add a code to somebody who may not write the products', async () => {
    scan.mockResolvedValue(null);
    await open('ABC 12');

    expect(q('product-scan-action-create')).toBeNull();
    expect(q('product-scan-action-attach')).toBeNull();
    expect(q('product-scan-action-search')).not.toBeNull();
  });

  it('offers a paired phone its product, its customer price and its choices, and does the one tapped', async () => {
    await open('13017620422000');
    const offer = await TestBed.inject(ScanOffers).next('13017620422000', 0);

    expect(offer?.message).toBe('scan.phone.found');
    expect(offer?.params).toEqual({ name: 'Pâte à tartiner' });
    // What the customer pays, taxes included, as every other screen echoes it: the net price read out was a wrong one.
    expect(offer?.product).toEqual({ name: 'Pâte à tartiner', unitPrice: '14.875' });
    expect(offer?.choices.map((choice) => choice.id)).toEqual(['sheet', 'codes', 'movements']);
    expect(offer?.choices[0].label).toBe('products.scan.actions.sheet');

    offer?.choose('codes');

    expect(close).toHaveBeenCalled();
    expect(navigate).toHaveBeenCalledWith('/products/p1?tab=codes');
  });

  it('offers a paired phone nothing once closed before the code was looked up', async () => {
    let answer: (found: ProductScan) => void = () => undefined;
    scan.mockReturnValue(new Promise((resolve) => (answer = resolve)));
    await open();
    const offered = vi.spyOn(TestBed.inject(ScanOffers), 'offer');

    fixture.destroy();
    answer(pack);
    await new Promise((resolve) => setTimeout(resolve));

    expect(offered).not.toHaveBeenCalled();
  });

  it('offers a code nobody holds as unknown, and withdraws the offer when it closes', async () => {
    scan.mockResolvedValue(null);
    await open('999');
    const offers = TestBed.inject(ScanOffers);

    expect((await offers.next('999', 0))?.message).toBe('scan.phone.unknown');

    fixture.destroy();
    vi.useFakeTimers();
    const late = offers.next('999', 10);
    vi.advanceTimersByTime(10);
    vi.useRealTimers();
    expect(await late).toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-25 10:13: a scan while a product is on view offers the code to that product first.
  describe('while a product is on view', () => {
    const onView = { id: 'p7', reference: 'ART-007' };

    it('offers a code nobody holds to that product first, listed on its codes and saved from there', async () => {
      scan.mockResolvedValue(null);
      permissions.add('product.write');
      await open('3760001', onView);

      expect(
        [...fixture.nativeElement.querySelectorAll('[data-testid^="product-scan-action-"]')].map(
          (button) => (button as HTMLElement).dataset['testid'],
        ),
      ).toEqual([
        'product-scan-action-here',
        'product-scan-action-create',
        'product-scan-action-attach',
        'product-scan-action-search',
      ]);
      press('Enter');
      expect(close).toHaveBeenCalled();
      expect(navigate).toHaveBeenCalledWith('/products/p7?tab=codes&add=3760001');
    });

    it('offers a paired phone the same choice, its label naming the product', async () => {
      scan.mockResolvedValue(null);
      permissions.add('product.write');
      await open('3760001', onView);
      const offer = await TestBed.inject(ScanOffers).next('3760001', 0);

      expect(offer?.choices[0]).toEqual({ id: 'here', label: 'products.scan.actions.here' });
      expect(offer?.params).toEqual({ code: '3760001', reference: 'ART-007' });
    });

    it('offers nothing to that product to somebody who may not write the products', async () => {
      scan.mockResolvedValue(null);
      await open('3760001', onView);

      expect(q('product-scan-action-here')).toBeNull();
    });

    it('names the product that holds a code already, and moves nothing: its sheet comes first', async () => {
      permissions.add('product.write');
      await open('13017620422000', onView);

      expect(q('product-scan-held-elsewhere')?.textContent).toContain(
        'products.scan.held_elsewhere',
      );
      expect(q('product-scan-action-here')).toBeNull();
      press('Enter');
      expect(navigate).toHaveBeenCalledWith('/products/p1');
    });

    it('says a code is already on the product on view', async () => {
      permissions.add('product.write');
      await open('13017620422000', { id: 'p1', reference: 'ART-001' });

      expect(q('product-scan-held-here')).not.toBeNull();
      expect(q('product-scan-held-elsewhere')).toBeNull();
    });
  });
});
