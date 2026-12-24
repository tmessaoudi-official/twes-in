// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { type ComponentFixture, TestBed } from '@angular/core/testing';
import { provideTranslateService } from '@ngx-translate/core';
import { FormatFacade } from '../shared/i18n/format-facade';
import { DrawnWidths } from '../shared/testing/drawn-widths';
import { figuresIn } from '../shared/testing/format';
import { WINDOW_CLASS, type WindowClass } from '../shared/ui/window-class';
import { PurchaseOrderLinesRead } from './purchase-order-lines-read';
import type { PurchaseOrderLine } from './purchases-types';

const screws: PurchaseOrderLine = {
  id: 'l1',
  productId: 'p1',
  productReference: 'VIS-6',
  productTracking: null,
  description: 'Vis 6 mm',
  quantity: '100.000',
  unitId: 'u1',
  unitCode: 'C62',
  unitName: 'Pièce',
  unitPriceNet: '0.1200',
  net: '12.000',
  vendorCode: 'SUD-VIS6',
  received: '40.000',
  outstanding: '60.000',
  receivable: '60.000',
};

describe('PurchaseOrderLinesRead', () => {
  let widths: DrawnWidths;
  beforeEach(() => (widths = new DrawnWidths()));
  afterEach(() => widths.remove());
  const windowClass = signal<WindowClass>('expanded');
  let fixture: ComponentFixture<PurchaseOrderLinesRead>;

  const q = (testId: string): HTMLElement | null =>
    (fixture.nativeElement as HTMLElement).querySelector(`[data-testid="${testId}"]`);
  const text = (testId: string): string =>
    q(testId)?.textContent?.replace(/\s+/g, ' ').trim() ?? '';

  async function show(seesCost: boolean): Promise<void> {
    fixture = TestBed.createComponent(PurchaseOrderLinesRead);
    fixture.componentRef.setInput('lines', [screws]);
    fixture.componentRef.setInput('currencyScale', 3);
    fixture.componentRef.setInput('seesCost', seesCost);
    await fixture.whenStable();
  }

  beforeEach(() => {
    windowClass.set('expanded');
    TestBed.configureTestingModule({
      providers: [
        provideTranslateService(),
        { provide: WINDOW_CLASS, useValue: windowClass },
        { provide: FormatFacade, useValue: figuresIn() },
      ],
    });
  });

  it('is a table where all of it shows', async () => {
    widths.set({ box: 900, content: 900 });
    await show(true);

    expect(q('purchase-order-lines-read')?.querySelector('table')).not.toBeNull();
    expect(q('purchase-order-line-0')?.tagName).toBe('TR');
    expect(text('purchase-order-line-0-net')).toMatch(/^12[,.]000$/);
  });

  it.each([
    ['a phone', 'compact', { box: 360, content: 360 }],
    ['a page the table would be cut on', 'expanded', { box: 600, content: 760 }],
  ] as const)(
    'reads each line as a row on %s, its net beside what was ordered',
    async (_where, window, drawn) => {
      windowClass.set(window);
      widths.set(drawn);
      await show(true);

      expect(q('purchase-order-lines-read')?.querySelector('table')).toBeNull();
      expect(q('purchase-order-line-0')?.tagName).toBe('LI');
      expect(text('purchase-order-line-0')).toContain('VIS-6');
      expect(text('purchase-order-line-0')).toContain('Vis 6 mm');
      expect(text('purchase-order-line-0-vendor-code')).toContain('SUD-VIS6');
      expect(text('purchase-order-line-0-net')).toMatch(/^12[,.]000$/);
      expect(text('purchase-order-line-0')).toMatch(/100 Pièce × 0[,.]120/);
      expect(text('purchase-order-line-0-received')).toBe('40');
      expect(text('purchase-order-line-0-outstanding')).toBe('60');
    },
  );

  it.each(['compact', 'expanded'] as const)(
    'says no cost to whoever may not read costs, on a %s window',
    async (window) => {
      windowClass.set(window);
      await show(false);

      expect(q('purchase-order-line-0-price')).toBeNull();
      expect(q('purchase-order-line-0-net')).toBeNull();
      expect(text('purchase-order-line-0')).not.toContain('×');
    },
  );
});
