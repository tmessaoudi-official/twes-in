// SPDX-License-Identifier: AGPL-3.0-or-later

import { CUSTOMERS_LIST } from './customers/customer-forms';
import { DELIVERY_NOTES_LIST } from './delivery-notes/delivery-note-forms';
import { DELIVERY_NOTE_STATUSES } from './delivery-notes/delivery-notes-types';
import { EXPENSES_LIST } from './expenses/expense-forms';
import type { ExpenseStatus } from './expenses/expenses-types';
import { invoiceListRows, INVOICES_LIST } from './invoices/invoice-forms';
import type { InvoiceRow } from './invoices/invoices-types';
import { companiesListOf } from './platform/platform-forms';
import { PRODUCTS_LIST } from './products/product-forms';
import { purchasesList } from './purchases/purchase-order-forms';
import { PURCHASE_ORDER_STATUSES } from './purchases/purchases-types';
import { quoteListRows, QUOTES_LIST } from './quotes/quote-forms';
import { type QuoteRow, QUOTE_STATUSES } from './quotes/quotes-types';
import type { ListDescriptor } from './shared/list/list-types';
import { VENDORS_LIST } from './vendors/vendor-forms';

/**
 * A status a list shows is one its status filter offers: a badge worked out rather than stored (« En retard »,
 * « Expiré », « Facturé », « Refusée ») that the filter does not know is a status a person reads on a row and cannot
 * ask for. Each list is given every status its records hold, with everything that turns a badge raised and lowered.
 */

type Fields = Readonly<Record<string, unknown>>;

interface Listed {
  readonly name: string;
  readonly descriptor: ListDescriptor<never>;
  readonly rows: readonly Fields[];
}

const EXPENSE_STORED: readonly ExpenseStatus[] = ['draft', 'recorded', 'paid'];
const INVOICE_STORED = ['draft', 'issued', 'partially_paid', 'paid', 'cancelled'];
const COMPANY_STORED = ['pending', 'active', 'suspended', 'closed'];
const TODAY = '2026-10-15';

/** A row for each status, once for each way its flags may stand. */
function rowsOf(statuses: readonly string[], raised: Fields, lowered: Fields): Fields[] {
  return statuses.flatMap((status) => [
    { status, ...raised },
    { status, ...lowered },
  ]);
}

const ACTIVE: readonly Fields[] = [{ isActive: true }, { isActive: false }];

const LISTS: readonly Listed[] = [
  {
    name: 'expenses',
    descriptor: EXPENSES_LIST as ListDescriptor<never>,
    rows: rowsOf(EXPENSE_STORED, { late: true }, { late: false }),
  },
  {
    name: 'purchases',
    descriptor: purchasesList(false) as ListDescriptor<never>,
    rows: rowsOf(PURCHASE_ORDER_STATUSES, { late: true }, { late: false }),
  },
  {
    name: 'quotes',
    descriptor: QUOTES_LIST as ListDescriptor<never>,
    rows: quoteListRows(
      rowsOf(
        QUOTE_STATUSES,
        { expired: true, invoiced: true },
        { expired: false, invoiced: false },
      ) as unknown as QuoteRow[],
    ) as unknown as Fields[],
  },
  {
    name: 'invoices',
    descriptor: INVOICES_LIST as ListDescriptor<never>,
    rows: invoiceListRows(
      rowsOf(
        INVOICE_STORED,
        { type: 'invoice', dueDate: '2026-10-01' },
        { type: 'invoice', dueDate: '2026-10-31' },
      ) as unknown as InvoiceRow[],
      TODAY,
    ) as unknown as Fields[],
  },
  {
    name: 'delivery notes',
    descriptor: DELIVERY_NOTES_LIST as ListDescriptor<never>,
    rows: DELIVERY_NOTE_STATUSES.map((status) => ({ status })),
  },
  {
    name: 'platform companies',
    descriptor: companiesListOf(['TN'], 'fr') as ListDescriptor<never>,
    rows: rowsOf(COMPANY_STORED, { opened: true }, { opened: false }),
  },
  { name: 'customers', descriptor: CUSTOMERS_LIST as ListDescriptor<never>, rows: ACTIVE },
  { name: 'products', descriptor: PRODUCTS_LIST as ListDescriptor<never>, rows: ACTIVE },
  { name: 'vendors', descriptor: VENDORS_LIST as ListDescriptor<never>, rows: ACTIVE },
];

describe('the statuses every list shows', () => {
  it.each(LISTS)('are each one the $name list filters by', ({ descriptor, rows }) => {
    const column = descriptor.columns.find((each) => each.id === 'status');
    const facet = descriptor.filters?.find((each) => each.id === 'status');
    const offered = facet?.options.map((option) => option.value) ?? [];
    const shown = rows.map((row) => column?.value(row as never));

    expect(shown.length).toBeGreaterThan(0);
    expect([...new Set(shown)].filter((status) => !offered.includes(String(status)))).toEqual([]);
    // The filter reads a row as the column writes it, so a row found is one showing what was asked.
    expect(rows.map((row) => facet?.value(row as never))).toEqual(shown);
  });

  it('are worked out rather than stored on the lists this holds', () => {
    const shown = (name: string) => {
      const list = LISTS.find((each) => each.name === name);
      const column = list?.descriptor.columns.find((each) => each.id === 'status');
      return list?.rows.map((row) => column?.value(row as never));
    };
    expect(shown('expenses')).toContain('late');
    expect(shown('purchases')).toContain('late');
    expect(shown('quotes')).toEqual(expect.arrayContaining(['expired', 'invoiced']));
    expect(shown('invoices')).toContain('overdue');
    expect(shown('platform companies')).toContain('refused');
  });
});
