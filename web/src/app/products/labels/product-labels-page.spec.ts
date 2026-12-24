// SPDX-License-Identifier: AGPL-3.0-or-later

import { DOCUMENT } from '@angular/core';
import { type ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { FormatFacade } from '../../shared/i18n/format-facade';
import { Session } from '../../shared/session/session';
import { ProductLabelsPage } from './product-labels-page';
import { ProductsApi, ProductsRefused } from '../products-api';
import type { LabelledProduct } from '../products-types';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

// As the labels endpoint answers it: every code the product holds, each at what a customer pays for it.
const product: LabelledProduct = {
  productId: 'p1',
  reference: 'VIS-6X40',
  name: 'Vis 6x40',
  codes: [
    { role: 'supplier', code: 'FOURN-1', quantity: 1, priceGross: '1.190' },
    { role: 'unit', code: '4006381333931', quantity: 1, priceGross: '1.190' },
    { role: 'pack', code: '14006381333938', quantity: 12, priceGross: '14.280' },
  ],
};

describe('ProductLabelsPage', () => {
  const api = { labels: vi.fn() };
  const print = vi.fn();
  let fixture: ComponentFixture<ProductLabelsPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const all = (testId: string): HTMLElement[] => [
    ...fixture.nativeElement.querySelectorAll(`[data-testid="${testId}"]`),
  ];

  async function open(inputs: Record<string, string> = {}): Promise<void> {
    fixture = TestBed.createComponent(ProductLabelsPage);
    fixture.componentRef.setInput('productId', 'p1');
    for (const [name, value] of Object.entries(inputs)) fixture.componentRef.setInput(name, value);
    fixture.detectChanges();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  beforeEach(() => {
    api.labels.mockReset().mockResolvedValue([product]);
    print.mockReset();
    TestBed.configureTestingModule({
      imports: [ProductLabelsPage],
      providers: [
        provideRouter([]),
        provideTranslateService(),
        provideTranslateLoader(StaticLoader),
        { provide: ProductsApi, useValue: api },
        {
          provide: Session,
          useValue: { me: () => ({ user: { id: 'u1' }, company: { id: 'c1', currency: 'TND' } }) },
        },
        { provide: FormatFacade, useValue: { amount: (value: string) => `~${value}` } },
      ],
    });
    vi.spyOn(TestBed.inject(DOCUMENT).defaultView!, 'print').mockImplementation(print);
  });

  it("prints the product's unit code by default: its name, reference, shelf price and the barcode", async () => {
    await open();
    expect(api.labels).toHaveBeenCalledWith('c1', ['p1']);
    const [label] = all('product-label');
    expect(label.textContent).toContain('Vis 6x40');
    expect(label.textContent).toContain('VIS-6X40');
    expect(label.textContent).toContain('~1.190 TND');
    expect(label.textContent).toContain('4006381333931');
    expect(label.querySelector('svg[role="img"]')?.getAttribute('aria-label')).toBe(
      '4006381333931',
    );
    expect(all('product-label')).toHaveLength(1);
  });

  it('never shows the label of a product for the one its address names now', async () => {
    await open();
    let late: (products: LabelledProduct[]) => void = () => undefined;
    api.labels.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
    fixture.componentRef.setInput('productId', 'p2');
    fixture.detectChanges();
    expect(all('product-label')).toHaveLength(0);

    api.labels.mockResolvedValueOnce([{ ...product, productId: 'p3', name: 'Boulon' }]);
    fixture.componentRef.setInput('productId', 'p3');
    fixture.detectChanges();
    await fixture.whenStable();
    late([{ ...product, productId: 'p2', name: 'Écrou' }]);
    await fixture.whenStable();
    fixture.detectChanges();
    expect(all('product-label')[0]?.textContent).toContain('Boulon');
  });

  it('prints the code asked for, a pack at the price of the pack', async () => {
    await open({ code: '14006381333938' });
    const [label] = all('product-label');
    expect(label.textContent).toContain('~14.280 TND');
    expect(label.querySelector('svg[role="img"]')?.getAttribute('aria-label')).toBe(
      '14006381333938',
    );
  });

  it('prints a label without a price where none could be totalled, never the word null', async () => {
    api.labels.mockResolvedValue([
      { ...product, codes: product.codes.map((code) => ({ ...code, priceGross: null })) },
    ]);
    await open();

    expect(all('product-label')[0]!.textContent).toContain('4006381333931');
    expect(all('product-label')[0]!.textContent).not.toMatch(/null|TND/);
  });

  it('lists every code of the product and prints a label for each one ticked, each at its own price', async () => {
    await open();
    expect(all('product-label')).toHaveLength(1);
    expect(q('product-labels-codes')?.textContent).toContain('FOURN-1');
    expect(q('product-labels-codes')?.textContent).toContain('14006381333938');

    const input = (code: string) =>
      q(`product-labels-code-${code}`)!.querySelector('input') as HTMLInputElement;
    expect(input('4006381333931').checked).toBe(true);
    expect(input('14006381333938').checked).toBe(false);

    input('14006381333938').click();
    fixture.detectChanges();
    const labels = all('product-label');
    expect(labels).toHaveLength(2);
    expect(labels[0].textContent).toContain('4006381333931');
    expect(labels[0].textContent).toContain('~1.190 TND');
    expect(labels[1].textContent).toContain('14006381333938');
    expect(labels[1].textContent).toContain('~14.280 TND');
    // The pack says how many pieces it stands for; the unit label says nothing of the kind.
    expect(labels[1].textContent).toContain('products.labels.pack_of');
    expect(labels[0].textContent).not.toContain('products.labels.pack_of');

    // Copies multiply every ticked code, and unticking the first leaves the second alone.
    const copies = q('product-labels-copies') as HTMLInputElement;
    copies.value = '2';
    copies.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    expect(all('product-label')).toHaveLength(4);
    input('4006381333931').click();
    fixture.detectChanges();
    expect(all('product-label')).toHaveLength(2);
    expect(all('product-label')[0].textContent).toContain('14006381333938');

    input('14006381333938').click();
    fixture.detectChanges();
    expect(all('product-label')).toHaveLength(0);
    expect(q('product-labels-none-ticked')).not.toBeNull();
    expect((q('product-labels-print') as HTMLButtonElement).disabled).toBe(true);
  });

  it('prints as many copies as asked, and prints on asking with the controls left off the paper', async () => {
    await open();
    const copies = q('product-labels-copies') as HTMLInputElement;
    copies.value = '3';
    copies.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    expect(all('product-label')).toHaveLength(3);

    expect(q('product-labels-controls')?.classList.contains('print:hidden')).toBe(true);
    q('product-labels-print')!.click();
    expect(print).toHaveBeenCalled();
  });

  it('prints the reference of loose goods with no code of their own, which a scan finds', async () => {
    api.labels.mockResolvedValue([
      {
        ...product,
        codes: [
          { role: 'supplier', code: 'FOURN-1', quantity: 1, priceGross: '1.190' },
          { role: 'unit', code: 'VIS-6X40', quantity: 1, priceGross: '1.190' },
        ],
      },
    ]);
    await open();
    const labels = all('product-label');
    expect(labels).toHaveLength(1);
    expect(labels[0].querySelector('svg[role="img"]')?.getAttribute('aria-label')).toBe('VIS-6X40');
    expect(labels[0].textContent).toContain('~1.190 TND');
    expect(q('product-labels-none-ticked')).toBeNull();
  });

  it('says why the label could not be read, and reads it again on « Réessayer »', async () => {
    api.labels.mockRejectedValueOnce(new ProductsRefused('network'));
    await open();
    expect(q('product-labels-error')?.textContent).toContain('products.errors.network');
    expect(all('product-label')).toHaveLength(0);

    q('product-labels-retry')!.click();
    fixture.detectChanges();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();

    expect(api.labels).toHaveBeenCalledTimes(2);
    expect(q('product-labels-error')).toBeNull();
    expect(all('product-label')).toHaveLength(1);
  });

  it('says the product is not found when the answer holds none, off the paper', async () => {
    api.labels.mockResolvedValue([]);
    await open();

    const said = q('product-labels-error');
    expect(said?.textContent).toContain('products.errors.not_found');
    expect(said?.closest('.print\\:hidden')).not.toBeNull();
    // Reading again would find it no more.
    expect(q('product-labels-retry')).toBeNull();
  });

  it('leads back to the product, with the link left off the paper', async () => {
    // Audit 2026-10-06 V-22: the sheet had no way back.
    await open();
    const back = q('product-labels-back');
    expect(back?.getAttribute('href')).toBe('/products/p1');
    expect(back?.closest('.print\\:hidden')).not.toBeNull();
  });
});
