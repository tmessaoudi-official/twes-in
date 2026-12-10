// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ActivityApi } from './activity/activity-api';
import { activityList, activitySearch } from './activity/activity-list';
import { CUSTOMERS_LIST, customerSearch } from './customers/customer-forms';
import { CustomersApi } from './customers/customers-api';
import { DELIVERY_NOTES_LIST, deliveryNoteSearch } from './delivery-notes/delivery-note-forms';
import { DeliveryNotesApi } from './delivery-notes/delivery-notes-api';
import { EXPENSES_LIST, expenseSearch } from './expenses/expense-forms';
import { ExpensesApi } from './expenses/expenses-api';
import { InventoryApi } from './inventory/inventory-api';
import {
  MOVEMENTS_LIST,
  movementSearch,
  STOCK_LIST,
  stockSearch,
} from './inventory/inventory-forms';
import { INVOICES_LIST, invoiceSearch } from './invoices/invoice-forms';
import { InvoicesApi } from './invoices/invoices-api';
import { PortfolioApi } from './invoices/portfolio/portfolio-api';
import { PORTFOLIO_LIST, portfolioSearch } from './invoices/portfolio/portfolio-forms';
import { PlatformApi } from './platform/platform-api';
import {
  ACCOUNTS_LIST,
  accountSearch,
  companiesListOf,
  companySearch,
} from './platform/platform-forms';
import { productSearch, productsList } from './products/product-forms';
import { ProductsApi } from './products/products-api';
import { PRODUCT_CHECK_REASONS } from './products/products-types';
import { purchaseOrderSearch, purchasesList } from './purchases/purchase-order-forms';
import { PurchasesApi } from './purchases/purchases-api';
import { QUOTES_LIST, quoteSearch } from './quotes/quote-forms';
import { QuotesApi } from './quotes/quotes-api';
import { TextCatalogueApi } from './texts/text-catalogue-api';
import { textSearch, textsListOf } from './texts/texts-list';
import { VENDORS_LIST, vendorSearch } from './vendors/vendor-forms';
import { VendorsApi } from './vendors/vendors-api';
import { joinValues, rangeKey, refusedFilterOf } from './shared/list/list-filters';
import type { ListDescriptor, ListQuery } from './shared/list/list-types';

/**
 * Every list the API pages sends each of its filters under a name the list reads back: a read the API refuses for a
 * filter names the parameter as the API reads it (`taxRegime[0]`), and the list names the filter a person set from it
 * (`refusedFilterOf`, through the filter's `asked`, else its id). Each list's query holds every filter set; every
 * parameter its read sends, but the page, the search and the sort, must name one of its filters. A filter may be sent
 * under another name for another option (the texts' « changed » facet sends `changed` or `forms`), so every option of
 * every facet is read in turn, and the names it adds must name that facet.
 */

const AN_ID = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
const ANOTHER_ID = '1b2c3d4e-5f6a-4b7c-8d9e-0f1a2b3c4d5e';
const BESIDES = ['page', 'itemsPerPage', 'q', 'order'];

interface Paged {
  readonly name: string;
  readonly descriptor: ListDescriptor<never>;
  readonly read: (query: ListQuery) => Promise<unknown>;
}

const LISTS: readonly Paged[] = [
  {
    name: 'activity',
    // As the page builds it for the widest reader: the address column has no filter, but every column is read.
    descriptor: activityList(true) as ListDescriptor<never>,
    read: (query) => TestBed.inject(ActivityApi).entries('c1', activitySearch(query)),
  },
  {
    name: 'customers',
    descriptor: CUSTOMERS_LIST as ListDescriptor<never>,
    read: (query) => TestBed.inject(CustomersApi).customers('c1', customerSearch(query)),
  },
  {
    name: 'delivery notes',
    descriptor: DELIVERY_NOTES_LIST as ListDescriptor<never>,
    read: (query) => TestBed.inject(DeliveryNotesApi).notes('c1', deliveryNoteSearch(query)),
  },
  {
    name: 'expenses',
    descriptor: EXPENSES_LIST as ListDescriptor<never>,
    read: (query) => TestBed.inject(ExpensesApi).expenses('c1', expenseSearch(query)),
  },
  {
    name: 'stock movements',
    descriptor: MOVEMENTS_LIST as ListDescriptor<never>,
    read: (query) => TestBed.inject(InventoryApi).movements('c1', movementSearch(query)),
  },
  {
    name: 'stock',
    descriptor: STOCK_LIST as ListDescriptor<never>,
    read: (query) => TestBed.inject(InventoryApi).levels('c1', stockSearch(query)),
  },
  {
    name: 'invoices',
    descriptor: INVOICES_LIST as ListDescriptor<never>,
    read: (query) => TestBed.inject(InvoicesApi).invoices('c1', invoiceSearch(query)),
  },
  {
    name: 'portfolio',
    descriptor: PORTFOLIO_LIST as ListDescriptor<never>,
    read: (query) => TestBed.inject(PortfolioApi).portfolio('c1', portfolioSearch(query)),
  },
  {
    name: 'platform companies',
    descriptor: companiesListOf(['TN', 'FR'], 'fr') as ListDescriptor<never>,
    read: (query) => TestBed.inject(PlatformApi).companies(companySearch(query)),
  },
  {
    name: 'platform accounts',
    descriptor: ACCOUNTS_LIST as ListDescriptor<never>,
    read: (query) => TestBed.inject(PlatformApi).accounts(accountSearch(query)),
  },
  {
    name: 'products',
    // As the page builds it: « À vérifier »'s two filters, every reason offered.
    descriptor: productsList([], PRODUCT_CHECK_REASONS) as ListDescriptor<never>,
    read: (query) =>
      TestBed.inject(ProductsApi).products('c1', productSearch(query, PRODUCT_CHECK_REASONS)),
  },
  {
    name: 'purchases',
    descriptor: purchasesList(false) as ListDescriptor<never>,
    read: (query) => TestBed.inject(PurchasesApi).orders('c1', purchaseOrderSearch(query)),
  },
  {
    name: 'quotes',
    descriptor: QUOTES_LIST as ListDescriptor<never>,
    read: (query) => TestBed.inject(QuotesApi).quotes('c1', quoteSearch(query)),
  },
  {
    name: 'texts',
    descriptor: textsListOf(false) as ListDescriptor<never>,
    read: (query) =>
      TestBed.inject(TextCatalogueApi).page(
        { kind: 'company', companyId: 'c1' },
        'fr',
        textSearch(query),
      ),
  },
  {
    name: 'vendors',
    descriptor: VENDORS_LIST as ListDescriptor<never>,
    read: (query) => TestBed.inject(VendorsApi).vendors('c1', vendorSearch(query)),
  },
];

/**
 * The values a facet is read with: each of its options, or an id for a facet the page fills in (the company's customer
 * groups, its establishments), whose read keeps only an id and would send nothing for any other word.
 */
function valuesOf(facet: { readonly options: readonly { readonly value: string }[] }): string[] {
  return facet.options.length > 0 ? facet.options.map((option) => option.value) : [AN_ID];
}

/** A query holding every filter the list declares: each facet its first value, each interval both ends, each picker an id. */
function everyFilterSet(descriptor: ListDescriptor<never>): ListQuery {
  const filters: Record<string, string> = {};
  for (const facet of descriptor.filters ?? []) filters[facet.id] = valuesOf(facet)[0];
  for (const range of descriptor.ranges ?? []) {
    if (range.kind === 'day') {
      filters[rangeKey(range.id, 'from')] = '2026-01-01';
      filters[rangeKey(range.id, 'to')] = '2026-01-31';
    } else {
      filters[rangeKey(range.id, 'min')] = '1';
      filters[rangeKey(range.id, 'max')] = '2';
    }
  }
  for (const pick of descriptor.picks ?? []) filters[pick.id] = AN_ID;
  return { query: '', filters, sort: null, pageIndex: 0, pageSize: 25 };
}

/** Every filter set, but the facet named: left out (null), or set to the value given. */
function withFacet(
  descriptor: ListDescriptor<never>,
  facet: string,
  value: string | null,
): ListQuery {
  const query = everyFilterSet(descriptor);
  const filters = { ...query.filters };
  if (value === null) delete filters[facet];
  else filters[facet] = value;
  return { ...query, filters };
}

/** The parameters a read sent, as a refusal names them: without an entry's index or an interval's end. */
function sentNames(params: readonly string[]): string[] {
  return [...new Set(params.map((key) => key.split(/[[.]/)[0]))].filter(
    (name) => !BESIDES.includes(name),
  );
}

/** An interval's two ends, as a query keeps them after its id: `from` and `to` for days, `min` and `max` for amounts. */
function endsOf(kind: string): readonly ('from' | 'to' | 'min' | 'max')[] {
  return kind === 'day' ? ['from', 'to'] : ['min', 'max'];
}

describe('the filters every paged list sends', () => {
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  /** The parameters one read of the list sends for the query, each whole (`issueDate[to]`), its answer an empty page. */
  async function paramsSent(list: Paged, query: ListQuery): Promise<string[]> {
    const pending = list.read(query).catch(() => undefined);
    const [request] = http.match(() => true);
    const sent = request.request.params.keys();
    request.flush({ member: [], totalItems: 0 });
    await pending;
    return sent;
  }

  /** What one read of the list sends for the query, each value of each parameter as `name=value`. */
  async function pairsSent(list: Paged, query: ListQuery): Promise<string[]> {
    const pending = list.read(query).catch(() => undefined);
    const [request] = http.match(() => true);
    const params = request.request.params;
    const sent = params
      .keys()
      .flatMap((key) => (params.getAll(key) ?? []).map((value) => `${key}=${value}`));
    request.flush({ member: [], totalItems: 0 });
    await pending;
    return sent;
  }

  /** The names one read of the list sends for the query. */
  async function namesSent(list: Paged, query: ListQuery): Promise<string[]> {
    return sentNames(await paramsSent(list, query));
  }

  it.each(LISTS)(
    'are each named so the $name list can say which one the API refused',
    async (list) => {
      const sent = await namesSent(list, everyFilterSet(list.descriptor));

      expect(sent.length).toBeGreaterThan(0);
      expect(sent.filter((name) => refusedFilterOf(list.descriptor, [name]) === null)).toEqual([]);
    },
  );

  it.each(LISTS)(
    'send each option of a $name facet under a name that facet answers to',
    async (list) => {
      const unheld: string[] = [];
      for (const facet of list.descriptor.filters ?? []) {
        const without = await namesSent(list, withFacet(list.descriptor, facet.id, null));
        for (const value of valuesOf(facet)) {
          const sent = await namesSent(list, withFacet(list.descriptor, facet.id, value));
          const added = sent.filter((name) => !without.includes(name));
          const where = `${facet.id}=${value}`;
          if (added.length === 0) unheld.push(`${where} sends nothing`);
          for (const name of added) {
            const named = refusedFilterOf(list.descriptor, [name]);
            if (named === null) unheld.push(`${where} sends ${name}, which names no filter`);
            else if (!(facet.id in named.clear))
              unheld.push(
                `${where} sends ${name}, which names ${Object.keys(named.clear).join(', ')}`,
              );
          }
        }
      }

      expect(unheld).toEqual([]);
    },
  );

  it.each(LISTS)(
    'send each interval and picker of the $name list under a name it answers to',
    async (list) => {
      const every = everyFilterSet(list.descriptor);
      const sent = await namesSent(list, every);
      const filters = [
        ...(list.descriptor.ranges ?? []).map((range) => ({
          id: range.id,
          keys: Object.keys(every.filters).filter((key) => key.startsWith(`${range.id}.`)),
        })),
        ...(list.descriptor.picks ?? []).map((pick) => ({ id: pick.id, keys: [pick.id] })),
      ];
      const unheld: string[] = [];
      for (const filter of filters) {
        const left = Object.fromEntries(
          Object.entries(every.filters).filter(([key]) => !filter.keys.includes(key)),
        );
        const without = await namesSent(list, { ...every, filters: left });
        const added = sent.filter((name) => !without.includes(name));
        if (added.length === 0) unheld.push(`${filter.id} sends nothing`);
        for (const name of added) {
          const clear = Object.keys(refusedFilterOf(list.descriptor, [name])?.clear ?? {});
          if (!filter.keys.every((key) => clear.includes(key)))
            unheld.push(
              `${filter.id} sends ${name}, which names ${clear.join(', ') || 'no filter'}`,
            );
        }
      }

      expect(unheld).toEqual([]);
    },
  );

  /**
   * Leaving both ends of an interval out together hides a read that drops one, or sends one under the other's name:
   * each end is left out on its own here, and the parameter that goes with it must be that end, whole.
   */
  it.each(LISTS)(
    'send each end of a $name interval on its own, under the name the API reads for that end',
    async (list) => {
      const every = everyFilterSet(list.descriptor);
      const sent = await paramsSent(list, every);
      const unheld: string[] = [];
      for (const range of list.descriptor.ranges ?? []) {
        for (const end of endsOf(range.kind)) {
          const key = rangeKey(range.id, end);
          const expected = (range.asked ?? [range.id]).map((name) => `${name}[${end}]`);
          const left = Object.fromEntries(
            Object.entries(every.filters).filter(([filter]) => filter !== key),
          );
          const without = await paramsSent(list, { ...every, filters: left });
          const dropped = sent.filter((param) => !without.includes(param));
          if (dropped.length === 0) unheld.push(`${key} sends nothing`);
          for (const param of dropped)
            if (!expected.includes(param))
              unheld.push(`${key} sends ${param}, where the API reads ${expected.join(' or ')}`);
        }
      }

      expect(unheld).toEqual([]);
    },
  );

  /**
   * The table sets one value per facet and one id per picker, while a reader sends one parameter per value: a read
   * sending only the first, or the last, of several passes the cases above. Every option of a facet taking several is
   * set at once here (two ids where the page fills the options in, and for every picker), and the read must send what
   * each value sends alone, each once.
   */
  it.each(LISTS)(
    'send every one of several values a $name facet or picker holds, each once',
    async (list) => {
      const every = everyFilterSet(list.descriptor);
      const several = [
        ...(list.descriptor.filters ?? [])
          .filter((facet) => facet.multiple === true)
          .map((facet) => ({
            id: facet.id,
            options: facet.options.length > 0,
            values:
              facet.options.length > 0
                ? facet.options.map((option) => option.value)
                : [AN_ID, ANOTHER_ID],
          })),
        ...(list.descriptor.picks ?? []).map((pick) => ({
          id: pick.id,
          options: false,
          values: [AN_ID, ANOTHER_ID],
        })),
      ].filter((filter) => filter.values.length > 1);
      const unheld: string[] = [];
      for (const filter of several) {
        const set = (values: readonly string[] | null): ListQuery => {
          const filters = { ...every.filters };
          if (values === null) delete filters[filter.id];
          else filters[filter.id] = joinValues(values);
          return { ...every, filters };
        };
        const without = await pairsSent(list, set(null));
        const added = async (values: readonly string[]): Promise<string[]> =>
          (await pairsSent(list, set(values))).filter((pair) => !without.includes(pair));
        const alone = new Map<string, string[]>();
        for (const value of filter.values) {
          const sent = await added([value]);
          if (sent.length === 0) unheld.push(`${filter.id}=${value} sends nothing`);
          alone.set(value, sent);
        }
        // Every option chosen may read as no filter: all but one is then what several values look like. A facet of two
        // has no such middle, and is let go only when each value goes out as one value (a yes or no sent as a boolean),
        // never a list (`kind[]`), which must carry both.
        let values = filter.values;
        let all = await added(values);
        if (all.length === 0 && filter.options) {
          if (values.length > 2) {
            values = values.slice(0, -1);
            all = await added(values);
          } else if (
            values.every((value) =>
              (alone.get(value) ?? []).every((pair) => !pair.split('=')[0].endsWith('[]')),
            )
          )
            continue;
        }
        const where = `${filter.id}=${values.join(',')}`;
        const asked = new Set(values.flatMap((value) => alone.get(value) ?? []));
        const missing = [...asked].filter((pair) => !all.includes(pair));
        if (missing.length > 0) unheld.push(`${where} leaves out ${missing.join(', ')}`);
        const twice = all.filter((pair, index) => all.indexOf(pair) !== index);
        if (twice.length > 0) unheld.push(`${where} sends ${twice.join(', ')} twice`);
        const unasked = all.filter((pair) => !asked.has(pair));
        if (unasked.length > 0)
          unheld.push(`${where} sends ${unasked.join(', ')}, which no value alone sends`);
      }

      expect(unheld).toEqual([]);
    },
  );
});
