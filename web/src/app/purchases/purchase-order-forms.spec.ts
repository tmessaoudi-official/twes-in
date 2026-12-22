// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  PURCHASES_LIST,
  lineGroup,
  purchasesList,
  linesArray,
  purchaseOrderInput,
  purchaseOrderSearch,
  purchaseOrderValues,
  refusedPlace,
  showSaved,
  shownOrderStatus,
} from './purchase-order-forms';
import type { PurchaseOrderLine, PurchaseOrderRow } from './purchases-types';

const VENDOR = '0199e5b4-1c2d-7a00-8000-000000000001';

const line: PurchaseOrderLine = {
  id: 'l1',
  productId: 'p1',
  productReference: 'VIS-6',
  productTracking: 'none',
  description: 'Vis 6 mm',
  quantity: '12.500',
  unitId: 'u1',
  unitCode: 'KGM',
  unitName: 'kilogramme',
  unitPriceNet: '2.5000',
  net: '31.250',
  vendorCode: null,
  received: '0.000',
  outstanding: '12.500',
  receivable: '12.500',
};

const order: PurchaseOrderRow = {
  id: 'o1',
  version: 2,
  offersCancel: true,
  number: null,
  status: 'draft',
  vendorId: 'v1',
  vendorName: 'Sotumag',
  recordedVendorNumber: null,
  establishmentId: null,
  issueDate: null,
  expectedOn: '2026-10-25',
  late: false,
  remarksPrinted: 'Livrer le matin',
  notesInternal: null,
  lines: [line],
  totalNet: '31.250',
  currencyScale: 3,
  receipts: [],
  receivers: null,
  receiverRule: null,
  printable: true,
};

describe('purchase order forms', () => {
  it('shows an awaited order the API says is late as late, and nothing else', () => {
    expect(shownOrderStatus({ ...order, status: 'sent', late: true })).toBe('late');
    expect(shownOrderStatus({ ...order, status: 'partly_received', late: true })).toBe('late');
    expect(shownOrderStatus({ ...order, status: 'sent', late: false })).toBe('sent');
    // Received, closed, cancelled or a draft, nothing is awaited, whatever its expected day.
    for (const status of ['draft', 'received', 'closed', 'cancelled'] as const) {
      expect(shownOrderStatus({ ...order, status, late: true })).toBe(status);
    }
  });

  it('shows what an order comes to only to a reader of costs, as the API answers it to nobody else', () => {
    // The API withholds an order's totals from whoever lacks product.cost.read: the column and the phone card's amount
    // would stand empty on every row.
    const plain = purchasesList(false);
    expect(plain.columns.map((column) => column.id)).not.toContain('totalNet');
    expect(plain.cardAmount).toBeUndefined();
    const costs = purchasesList(true);
    expect(costs.columns.find((column) => column.id === 'totalNet')).toMatchObject({
      priority: 'high',
    });
    expect(costs.cardAmount).toEqual(['totalNet']);
    expect(costs.columns.map((column) => column.id)).toEqual(
      PURCHASES_LIST.columns.map((column) => column.id),
    );
  });

  it('lists who received each order last, wrapping, and leaves the cell empty where nobody was named', () => {
    const column = PURCHASES_LIST.columns.find((each) => each.id === 'receivers');
    expect(column).toMatchObject({ priority: 'low', wraps: true });
    const named = { ...order, receivers: 'Sami Ben Ali, Le chauffeur' };
    expect(column?.value(named)).toBe('Sami Ben Ali, Le chauffeur');
    expect(column?.shown?.(named)).toBe(true);
    expect(column?.value(order)).toBe('');
    expect(column?.shown?.(order)).toBe(false);
  });

  it('asks the API for the statuses, vendors, days and order the list shows', () => {
    expect(
      purchaseOrderSearch({
        pageIndex: 1,
        pageSize: 50,
        query: 'vis',
        filters: { status: 'sent,late,unknown', vendor: `${VENDOR},not-an-id` },
        sort: { column: 'vendor', direction: 'asc' },
      }),
    ).toMatchObject({
      page: 2,
      itemsPerPage: 50,
      q: 'vis',
      status: ['sent', 'late'],
      vendorIds: [VENDOR],
      order: { key: 'vendor', direction: 'asc' },
    });
  });

  it('starts a new order for the vendor it was opened for, and an existing one as it was saved', () => {
    expect(purchaseOrderValues(null, 'v9')).toEqual({
      vendorId: 'v9',
      expectedOn: '',
      remarksPrinted: '',
      notesInternal: '',
    });
    expect(purchaseOrderValues(order, 'v9')).toMatchObject({
      vendorId: 'v1',
      expectedOn: '2026-10-25',
      remarksPrinted: 'Livrer le matin',
    });
  });

  it('opens a new order on one empty line and a saved one on its lines, as typed', () => {
    expect(linesArray(null).getRawValue()).toEqual([
      { productId: '', description: '', quantity: '', unitPriceNet: '' },
    ]);
    expect(linesArray([line]).getRawValue()).toEqual([
      { productId: 'p1', description: 'Vis 6 mm', quantity: '12.5', unitPriceNet: '2.5' },
    ]);
  });

  it('refuses a line with no product, or a quantity finer than the API keeps', () => {
    const group = lineGroup(null);
    expect(group.valid).toBe(false);
    group.setValue({ productId: 'p1', description: '', quantity: '1.2345', unitPriceNet: '' });
    expect(group.controls.quantity.hasError('pattern')).toBe(true);
    group.controls.quantity.setValue('1.234');
    expect(group.valid).toBe(true);
    group.controls.unitPriceNet.setValue('0.12345');
    expect(group.controls.unitPriceNet.hasError('pattern')).toBe(true);
  });

  it('sends a price only for whoever may read costs, so the API keeps the one set before', () => {
    const lines = linesArray([line]);
    const values = purchaseOrderValues(order);

    expect(purchaseOrderInput(values, lines, true).lines).toEqual([
      { id: 'l1', productId: 'p1', description: 'Vis 6 mm', quantity: '12.5', unitPriceNet: '2.5' },
    ]);
    expect(purchaseOrderInput(values, lines, false)).toEqual({
      vendorId: 'v1',
      establishmentId: null,
      expectedOn: '2026-10-25',
      remarksPrinted: 'Livrer le matin',
      notesInternal: null,
      lines: [
        {
          id: 'l1',
          productId: 'p1',
          description: 'Vis 6 mm',
          quantity: '12.5',
          unitPriceNet: null,
        },
      ],
    });
  });

  it('names each saved line by the id it was read with, and a new one by none', () => {
    // Whoever may not read costs is shown no price: the API keeps each line's own by the line's id, whichever is removed.
    const lines = linesArray([line, { ...line, id: 'l2', quantity: '3.000' }]);
    lines.removeAt(0);
    lines.push(lineGroup(null));
    const sent = (): (string | undefined)[] =>
      purchaseOrderInput(purchaseOrderValues(order), lines, false).lines.map((each) => each.id);
    expect(sent()).toEqual(['l2', undefined]);
    expect(lines.getRawValue()[0]).not.toHaveProperty('id');

    showSaved(lines, [
      { ...line, id: 'l3', quantity: '3.000' },
      { ...line, id: 'l4' },
    ]);
    expect(sent()).toEqual(['l3', 'l4']);
    expect(lines.getRawValue().map((each) => each.quantity)).toEqual(['3', '12.5']);
  });

  it('places a refusal on its line and field', () => {
    expect(refusedPlace('lines[2].quantity')).toEqual({ line: 2, field: 'quantity' });
    expect(refusedPlace('lines[0]')).toEqual({ line: 0, field: 'line' });
    expect(refusedPlace('vendorId')).toEqual({ line: null, field: 'vendorId' });
  });
});
