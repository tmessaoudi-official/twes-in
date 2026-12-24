// SPDX-License-Identifier: AGPL-3.0-or-later

import { ComponentFixture, TestBed } from '@angular/core/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { InventoryFacade } from '../inventory/inventory-facade';
import { ProductsApi } from '../products/products-api';
import type { ProductSubstituteRow } from '../products/products-types';
import { FormatFacade } from '../shared/i18n/format-facade';
import { figuresIn } from '../shared/testing/format';
import { LineSubstitutes } from './delivery-note-line-substitutes';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      delivery_notes: {
        lines: {
          substitutes: { short: 'Seulement {{quantity}}', use: '{{reference}} ({{quantity}})' },
        },
      },
    });
  }
}

const sub = (reference: string, isActive = true): ProductSubstituteRow => ({
  id: `id-${reference}`,
  reference,
  name: reference,
  isActive,
  unitPriceNet: '1.0000',
  onHand: null,
});

// docs/SPEC.md § 7: a line whose product is short offers the substitutes that have what it asks.
describe('LineSubstitutes', () => {
  const api = { substitutes: vi.fn() };
  const inventory = { onHand: vi.fn() };
  let fixture: ComponentFixture<LineSubstitutes>;
  const q = (id: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${id}"]`);

  async function open(
    quantity: string,
    totals: Record<string, string> | null,
    rows = [sub('B'), sub('C')],
    units?: Record<string, string>,
  ) {
    api.substitutes.mockResolvedValue(rows);
    // The facade answers nothing where the stock cannot be read, and leaves out a product whose stock is not kept.
    inventory.onHand.mockResolvedValue(
      Object.entries(totals ?? {}).map(([productId, onHand]) => ({
        productId,
        unitId: units?.[productId] ?? 'u1',
        onHand,
      })),
    );
    fixture = TestBed.createComponent(LineSubstitutes);
    fixture.componentRef.setInput('companyId', 'c1');
    fixture.componentRef.setInput('establishmentId', 'e1');
    fixture.componentRef.setInput('productId', 'p1');
    fixture.componentRef.setInput('quantity', quantity);
    fixture.componentRef.setInput('unitId', 'u1');
    fixture.detectChanges();
    // The effect starts the load; its promises are the component's own, which whenStable does not wait for.
    for (let turn = 0; turn < 10; turn++) await Promise.resolve();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(() => {
    api.substitutes.mockReset();
    inventory.onHand.mockReset();
    TestBed.configureTestingModule({
      imports: [LineSubstitutes],
      providers: [
        provideTranslateService({ lang: 'fr', loader: provideTranslateLoader(StaticLoader) }),
        { provide: ProductsApi, useValue: api },
        { provide: InventoryFacade, useValue: inventory },
        { provide: FormatFacade, useValue: figuresIn() },
      ],
    });
  });

  it('offers only the active substitutes that have the quantity asked, when the product is short', async () => {
    await open('5', { p1: '2.000', 'id-B': '9.000', 'id-C': '3.000' });

    expect(q('line-substitute-B')).not.toBeNull();
    expect(q('line-substitute-C')).toBeNull();
    expect(inventory.onHand).toHaveBeenCalledWith('c1', 'e1', ['p1', 'id-B', 'id-C']);
    const swapped: string[] = [];
    fixture.componentInstance.swap.subscribe((id) => swapped.push(id));
    (q('line-substitute-B') as HTMLButtonElement).click();
    expect(swapped).toEqual(['id-B']);
  });

  it('writes what is left as the screen writes a quantity, never with the API’s point', async () => {
    await open('2.5', { p1: '1.500', 'id-B': '9.250' });

    expect(q('line-substitutes')?.textContent).toContain('Seulement 1,5');
    expect(q('line-substitute-B')?.textContent).toContain('B (9,25)');
  });

  it('offers nothing when the product has enough, or when stock cannot be read', async () => {
    await open('5', { p1: '5.000', 'id-B': '9.000' });
    expect(q('line-substitutes')).toBeNull();

    await open('5', null);
    expect(q('line-substitutes')).toBeNull();

    // The line's product keeps no stock: it is never short, whatever its substitutes hold.
    await open('5', { 'id-B': '9.000' });
    expect(q('line-substitutes')).toBeNull();
  });

  // No unit converts into another: 12 pieces are neither more nor less than 5 cartons.
  it.each([
    ['the product', 'p1', []],
    ['one substitute', 'id-B', ['line-substitute-C']],
  ])(
    'compares no quantity in two units, where the stock of %s counts in another',
    async (_, id, offered) => {
      await open('12', { p1: '5.000', 'id-B': '40.000', 'id-C': '40.000' }, undefined, {
        [id]: 'carton',
      });

      const shown = [
        ...fixture.nativeElement.querySelectorAll('[data-testid^="line-substitute-"]'),
      ];
      expect(shown.map((one: HTMLElement) => one.dataset['testid'])).toEqual(offered);
    },
  );

  it('offers nothing for an inactive substitute or one nothing is known of', async () => {
    await open('5', { p1: '0.000', 'id-B': '9.000' }, [sub('B', false), sub('D')]);

    expect(q('line-substitutes')).toBeNull();
  });
});
