// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import type { ProviderToken, Signal, Type } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ActivityApi } from './activity/activity-api';
import { ActivityFacade } from './activity/activity-facade';
import { AuthFacade } from './auth/auth-facade';
import { CustomFieldsFacade } from './company/custom-fields-facade';
import { CustomerAccountFacade } from './customers/customer-account-facade';
import { CustomerStatementFacade } from './customers/customer-statement-facade';
import { CustomersApi } from './customers/customers-api';
import { CustomersFacade } from './customers/customers-facade';
import { PartySettings } from './customers/party-settings-facade';
import { DeliveryNotesApi } from './delivery-notes/delivery-notes-api';
import { DeliveryNotesFacade } from './delivery-notes/delivery-notes-facade';
import { ExpensesApi } from './expenses/expenses-api';
import { ExpensesFacade } from './expenses/expenses-facade';
import { InventoryApi } from './inventory/inventory-api';
import { InventoryFacade } from './inventory/inventory-facade';
import { InstrumentsApi } from './invoices/instruments/instruments-api';
import { InstrumentsFacade } from './invoices/instruments/instruments-facade';
import { InvoicesApi } from './invoices/invoices-api';
import { InvoicesFacade } from './invoices/invoices-facade';
import { PortfolioApi } from './invoices/portfolio/portfolio-api';
import { PortfolioFacade } from './invoices/portfolio/portfolio-facade';
import { PlatformApi } from './platform/platform-api';
import { PlatformFacade } from './platform/platform-facade';
import { PlatformLegalApi } from './platform/platform-legal-api';
import { PlatformLegalFacade } from './platform/platform-legal-facade';
import { PriceListsApi } from './price-lists/price-lists-api';
import { ArticleSettings } from './products/articles/article-settings-facade';
import { ProductHomes } from './products/homes/product-homes-facade';
import { ProductReorderPoints } from './products/homes/product-reorder-points-facade';
import { ProductPhotosApi } from './products/photos/product-photos-api';
import { ProductPhotos } from './products/photos/product-photos-facade';
import { ProductCostHistory } from './products/pricing/product-cost-history-facade';
import { ProductsApi } from './products/products-api';
import { ProductsFacade } from './products/products-facade';
import { ProductSubstitutes } from './products/substitutes/product-substitutes-facade';
import { PurchasesApi } from './purchases/purchases-api';
import { PurchasesFacade } from './purchases/purchases-facade';
import { QuotesApi } from './quotes/quotes-api';
import { QuotesFacade } from './quotes/quotes-facade';
import { ReportsApi } from './reports/reports-api';
import { ReportsFacade } from './reports/reports-facade';
import { CustomFieldsApi } from './shared/custom-fields/custom-fields-api';
import { Feedback } from './shared/feedback/feedback';
import { Session } from './shared/session/session';
import { SettingsApi } from './shared/settings/settings-api';
import { SettingsFacade } from './shared/settings/settings-facade';
import { TextCatalogueApi } from './texts/text-catalogue-api';
import { TextsFacade } from './texts/texts-facade';
import { VendorPurchases } from './vendors/vendor-purchases-facade';
import { VendorsApi } from './vendors/vendors-api';
import { VendorsFacade } from './vendors/vendors-facade';
import { WatchApi } from './watch/watch-api';
import { WatchFacade } from './watch/watch-facade';

/**
 * Answers come back in the order the line leaves them, never in the order they were asked: every facade shows what was
 * asked for last (`LatestRequest`), of the record still open (`OpenSubject`), and says nothing of a failure overtaken.
 * The lint rule `twes/answers-in-order` refuses a facade writing a signal once it waited for something; here every
 * search, record and subject is asked twice and answered the other way round.
 */

/** What any facade says of its reads, under whichever name. */
interface Says {
  readonly error?: Signal<unknown>;
  readonly readFailed?: Signal<unknown>;
  readonly failed?: Signal<unknown>;
}

interface Asked<F> {
  readonly name: string;
  readonly facade: Type<F>;
  readonly api: readonly ProviderToken<unknown>[];
  /** What each call of the adapters answers, from what it was asked. */
  readonly answers: Readonly<Record<string, (...asked: never[]) => unknown>>;
  /** Asks for `a` or `b`: a search's words, a record's id, a subject. */
  readonly ask: (facade: F, which: string) => Promise<unknown>;
  /** Which one is on screen: `a`, `b`, or anything else for none. */
  readonly shown: (facade: F) => unknown;
}

interface Written<F> extends Asked<F> {
  /** Writes on `which`, what an « Annuler » pressed after leaving it, or a save still on its way, does. */
  readonly write: (facade: F, which: string) => Promise<unknown>;
}

const asked = <F>(one: Asked<F>): Asked<Says> => one as unknown as Asked<Says>;
const written = <F>(one: Written<F>): Written<Says> => one as unknown as Written<Says>;

/** Ids of its own for a record, and what a page of a search holds: one row named after its words. */
const row = (id: string) => ({ id, number: id, version: 1 });
const nothing = () => [];
const search = (q: string) => ({ q, page: 1, itemsPerPage: 25 }) as never;
const page = (_company: string, { q }: { q: string }) => ({ rows: [row(q)], total: q.length });
const counts = (_company: string, { q }: { q: string }) => ({ all: q });
const record = (_company: string, id: string) => row(id);
const several = (_company: string, id: string) => [row(id)];
const first = (rows: readonly unknown[]) => (rows[0] as { id: string } | undefined)?.id;

/** Every adapter's calls, each answered or lost only when the case says so. */
class Line {
  private asking = '';
  private waiting: {
    readonly by: string;
    readonly answer: () => void;
    readonly lose: () => void;
  }[] = [];

  constructor(private readonly answers: Asked<Says>['answers']) {}

  adapter(): object {
    return new Proxy(
      {},
      {
        get: (_, name) => {
          if (typeof name !== 'string' || name === 'then' || name.startsWith('ng'))
            return undefined;
          return (...given: never[]) =>
            new Promise((resolve, reject) => {
              const answer = this.answers[name];
              this.waiting.push({
                by: this.asking,
                answer: () =>
                  answer === undefined
                    ? reject(new Error(`This case says nothing of what ${name} answers.`))
                    : resolve(answer(...given)),
                lose: () => reject(new HttpErrorResponse({ status: 0 })),
              });
            });
        },
      },
    );
  }

  /** Runs `ask`, whose calls are then known as `by`. */
  as<T>(by: string, ask: () => T): T {
    this.asking = by;
    return ask();
  }

  answered(by: string): Promise<void> {
    return this.settle(by, 'answer');
  }

  lost(by: string): Promise<void> {
    return this.settle(by, 'lose');
  }

  /** Settles what `by` waits for, and whatever it asks once answered. */
  private async settle(by: string, how: 'answer' | 'lose'): Promise<void> {
    for (;;) {
      const mine = this.waiting.filter((call) => call.by === by);
      if (mine.length === 0) return;
      this.waiting = this.waiting.filter((call) => call.by !== by);
      this.asking = by;
      mine.forEach((call) => call[how]());
      await new Promise((resolve) => setTimeout(resolve));
    }
  }
}

function opened(one: Asked<Says>): { facade: Says; line: Line } {
  const line = new Line(one.answers);
  TestBed.configureTestingModule({
    providers: [
      one.facade,
      ...one.api.map((token) => ({ provide: token, useValue: line.adapter() })),
      { provide: AuthFacade, useValue: { refresh: async () => undefined } },
      { provide: Session, useExisting: AuthFacade },
      { provide: SettingsFacade, useValue: { refresh: () => undefined } },
      { provide: Feedback, useValue: {} },
    ],
  });
  return { facade: TestBed.inject(one.facade), line };
}

function saysNothing(facade: Says): void {
  expect(facade.error?.() ?? null).toBeNull();
  expect(facade.readFailed?.()).not.toBe(true);
  expect(facade.failed?.()).not.toBe(true);
}

const products = [ProductsApi, CustomFieldsApi, SettingsApi, InventoryApi, VendorsApi] as const;
const customers = [CustomersApi, CustomFieldsApi] as const;

const SEARCHES: readonly Asked<Says>[] = [
  asked({
    name: 'the journal',
    facade: ActivityFacade,
    api: [ActivityApi],
    answers: { entries: page },
    ask: (facade, q) => facade.loadPage('c1', search(q)),
    shown: (facade) => first(facade.rows()),
  }),
  asked({
    name: 'the customers',
    facade: CustomersFacade,
    api: customers,
    answers: { customers: page },
    ask: (facade, q) => facade.loadPage('c1', search(q)),
    shown: (facade) => first(facade.customers()),
  }),
  asked({
    name: 'the delivery notes',
    facade: DeliveryNotesFacade,
    api: [DeliveryNotesApi, PriceListsApi],
    answers: { notes: page },
    ask: (facade, q) => facade.loadPage('c1', search(q)),
    shown: (facade) => first(facade.notes()),
  }),
  asked({
    name: 'the delivery notes’ chips',
    facade: DeliveryNotesFacade,
    api: [DeliveryNotesApi, PriceListsApi],
    answers: { statusCounts: counts },
    ask: (facade, q) => facade.loadStatusCounts('c1', search(q)),
    shown: (facade) => facade.statusCounts()?.all,
  }),
  asked({
    name: 'the expenses',
    facade: ExpensesFacade,
    api: [ExpensesApi],
    answers: { expenses: page },
    ask: (facade, q) => facade.loadPage('c1', search(q)),
    shown: (facade) => first(facade.expenses()),
  }),
  asked({
    name: 'the expenses’ chips',
    facade: ExpensesFacade,
    api: [ExpensesApi],
    answers: { statusCounts: counts },
    ask: (facade, q) => facade.loadStatusCounts('c1', search(q)),
    shown: (facade) => facade.statusCounts()?.all,
  }),
  asked({
    name: 'the stock',
    facade: InventoryFacade,
    api: [InventoryApi],
    answers: { levels: page },
    ask: (facade, q) => facade.loadStock('c1', search(q)),
    shown: (facade) => first(facade.levels()),
  }),
  asked({
    name: 'the movements',
    facade: InventoryFacade,
    api: [InventoryApi],
    answers: { movements: page },
    ask: (facade, q) => facade.loadMovements('c1', search(q)),
    shown: (facade) => first(facade.movements()),
  }),
  asked({
    name: 'the invoices',
    facade: InvoicesFacade,
    api: [InvoicesApi],
    answers: { invoices: page },
    ask: (facade, q) => facade.loadPage('c1', search(q)),
    shown: (facade) => first(facade.invoices()),
  }),
  asked({
    name: 'the invoices’ chips',
    facade: InvoicesFacade,
    api: [InvoicesApi],
    answers: { statusCounts: counts },
    ask: (facade, q) => facade.loadStatusCounts('c1', search(q)),
    shown: (facade) => facade.statusCounts()?.all,
  }),
  asked({
    name: 'the cheques',
    facade: PortfolioFacade,
    api: [PortfolioApi],
    answers: { portfolio: page },
    ask: (facade, q) => facade.loadPage('c1', search(q)),
    shown: (facade) => first(facade.rows()),
  }),
  asked({
    name: 'the platform’s companies',
    facade: PlatformFacade,
    api: [PlatformApi],
    answers: { companies: (asked: { q: string }) => page('', asked) },
    ask: (facade, q) => facade.loadCompanies(search(q)),
    shown: (facade) => first(facade.companies()),
  }),
  asked({
    name: 'the platform’s accounts',
    facade: PlatformFacade,
    api: [PlatformApi],
    answers: { accounts: (asked: { q: string }) => page('', asked) },
    ask: (facade, q) => facade.loadAccounts(search(q)),
    shown: (facade) => first(facade.accounts()),
  }),
  asked({
    name: 'the products',
    facade: ProductsFacade,
    api: products,
    answers: { products: page },
    ask: (facade, q) => facade.loadPage('c1', search(q)),
    shown: (facade) => first(facade.products()),
  }),
  asked({
    name: 'the purchase orders',
    facade: PurchasesFacade,
    api: [PurchasesApi],
    answers: { orders: page },
    ask: (facade, q) => facade.loadPage('c1', search(q)),
    shown: (facade) => first(facade.orders()),
  }),
  asked({
    name: 'the purchase orders’ chips',
    facade: PurchasesFacade,
    api: [PurchasesApi],
    answers: { statusCounts: counts },
    ask: (facade, q) => facade.loadStatusCounts('c1', search(q)),
    shown: (facade) => facade.statusCounts()?.all,
  }),
  asked({
    name: 'the quotes',
    facade: QuotesFacade,
    api: [QuotesApi],
    answers: { quotes: page },
    ask: (facade, q) => facade.loadPage('c1', search(q)),
    shown: (facade) => first(facade.quotes()),
  }),
  asked({
    name: 'the quotes’ chips',
    facade: QuotesFacade,
    api: [QuotesApi],
    answers: { statusCounts: counts },
    ask: (facade, q) => facade.loadStatusCounts('c1', search(q)),
    shown: (facade) => facade.statusCounts()?.all,
  }),
  asked({
    name: 'the texts',
    facade: TextsFacade,
    api: [TextCatalogueApi],
    answers: { page: (_level: never, _language: string, asked: { q: string }) => page('', asked) },
    ask: (facade, q) => facade.load({ kind: 'installation' }, 'fr', search(q)),
    shown: (facade) => first(facade.rows()),
  }),
  asked({
    name: 'the vendors',
    facade: VendorsFacade,
    api: [VendorsApi],
    answers: { vendors: page },
    ask: (facade, q) => facade.loadPage('c1', search(q)),
    shown: (facade) => first(facade.vendors()),
  }),
];

const customerPage = {
  facade: CustomersFacade,
  api: customers,
  answers: {
    options: () => ({}),
    groups: nothing,
    list: nothing,
    customer: record,
    contacts: several,
    addContact: () => row('new'),
    reviseCustomer: record,
  },
  ask: (facade: CustomersFacade, id: string) => facade.loadCustomer('c1', id),
};
const quotePage = {
  facade: QuotesFacade,
  api: [QuotesApi],
  answers: {
    options: () => ({}),
    quote: record,
    attachments: several,
    attach: () => undefined,
    revise: record,
    correctReceiver: record,
  },
  ask: (facade: QuotesFacade, id: string) => facade.loadQuote('c1', id),
};
const expensePage = {
  facade: ExpensesFacade,
  api: [ExpensesApi],
  answers: {
    options: () => ({}),
    expense: record,
    attachments: several,
    attach: () => undefined,
    reviseExpense: record,
    correctVendor: record,
  },
  ask: (facade: ExpensesFacade, id: string) => facade.loadExpense('c1', id),
};

/** Written on one, then answered once another is open. */
const RECORDS: readonly Written<Says>[] = [
  written({
    ...customerPage,
    name: 'a customer',
    shown: (facade) => facade.customer()?.id,
    write: (facade, id) => facade.reviseCustomer('c1', id, {} as never, 1),
  }),
  written({
    ...customerPage,
    name: 'a customer’s contacts',
    shown: (facade) => first(facade.contacts()),
    write: (facade, id) => facade.addContact('c1', id, {} as never),
  }),
  written({
    name: 'a delivery note',
    facade: DeliveryNotesFacade,
    api: [DeliveryNotesApi, PriceListsApi],
    answers: { options: () => ({}), note: record, correctReceiver: record },
    ask: (facade, id) => facade.loadNote('c1', id),
    shown: (facade) => facade.note()?.id,
    write: (facade, id) => facade.correctReceiver('c1', id, null),
  }),
  written({
    ...expensePage,
    name: 'an expense',
    shown: (facade) => facade.expense()?.id,
    write: (facade, id) => facade.reviseExpense('c1', id, {} as never, 1),
  }),
  written({
    ...expensePage,
    name: 'a paid expense’s vendor',
    shown: (facade) => facade.expense()?.id,
    write: (facade, id) => facade.correctVendor('c1', id, 'v2'),
  }),
  written({
    ...expensePage,
    name: 'an expense’s files',
    shown: (facade) => first(facade.attachments()),
    write: (facade, id) => facade.attach('c1', id, new File(['x'], 'bill.pdf')),
  }),
  written({
    name: 'an invoice',
    facade: InvoicesFacade,
    api: [InvoicesApi],
    answers: { options: () => ({}), invoice: record, correctReceiver: record },
    ask: (facade, id) => facade.loadInvoice('c1', id),
    shown: (facade) => facade.invoice()?.id,
    write: (facade, id) => facade.correctReceiver('c1', id, null),
  }),
  written({
    name: 'an invoice paid',
    facade: InvoicesFacade,
    api: [InvoicesApi],
    answers: { options: () => ({}), invoice: record, recordPayment: () => undefined },
    ask: (facade, id) => facade.loadInvoice('c1', id),
    shown: (facade) => facade.invoice()?.id,
    write: (facade, id) => facade.recordPayment('c1', id, {} as never),
  }),
  written({
    name: 'a product',
    facade: ProductsFacade,
    api: products,
    answers: {
      options: () => ({}),
      categories: nothing,
      list: nothing,
      product: record,
      reviseProduct: record,
    },
    ask: (facade, id) => facade.loadProduct('c1', id),
    shown: (facade) => facade.product()?.id,
    write: (facade, id) => facade.reviseProduct('c1', id, {} as never, 1),
  }),
  written({
    name: 'a purchase order',
    facade: PurchasesFacade,
    api: [PurchasesApi],
    answers: { order: record, correctReceiver: record },
    ask: (facade, id) => facade.loadOrder('c1', id),
    shown: (facade) => facade.order()?.id,
    write: (facade, id) => facade.correctReceiver('c1', id, 'r1', null),
  }),
  written({
    ...quotePage,
    name: 'a quote',
    shown: (facade) => facade.quote()?.id,
    write: (facade, id) => facade.correctReceiver('c1', id, null),
  }),
  written({
    ...quotePage,
    name: 'a quote’s files',
    shown: (facade) => first(facade.attachments()),
    write: (facade, id) => facade.attach('c1', id, new File(['x'], 'signed.pdf')),
  }),
  written({
    name: 'a vendor',
    facade: VendorsFacade,
    api: [VendorsApi],
    answers: { options: () => ({}), vendor: record, reviseVendor: record },
    ask: (facade, id) => facade.loadVendor('c1', id),
    shown: (facade) => facade.vendor()?.id,
    write: (facade, id) => facade.reviseVendor('c1', id, {} as never, 1),
  }),
];

const chainOf = (_company: string, _chain: string, subject: Record<string, string>) =>
  Object.values(subject).map(row);

/** Drawn without asking whose it is: nothing of the one left may stay while the next is read, or when it cannot be. */
const WRITTEN_SUBJECTS: readonly Written<Says>[] = [
  written({
    name: 'the fields of a kind of record',
    facade: CustomFieldsFacade,
    api: [CustomFieldsApi],
    answers: { list: several, create: () => ({}) },
    ask: (facade, kind) => facade.load('c1', kind as never),
    shown: (facade) => first(facade.fields()),
    write: (facade, kind) => facade.create('c1', { entity: kind } as never),
  }),
  written({
    name: 'a customer’s settings',
    facade: PartySettings,
    api: [SettingsApi],
    answers: { chain: chainOf, changeAll: () => undefined },
    ask: (facade, id) => facade.load('c1', { customerId: id }),
    shown: (facade) => first(facade.rows()),
    write: (facade, id) => facade.save('c1', { customerId: id }, []),
  }),
  written({
    name: 'a category’s settings',
    facade: ArticleSettings,
    api: [SettingsApi],
    answers: { chain: chainOf, changeAll: () => undefined },
    ask: (facade, id) => facade.load('c1', { categoryId: id } as never),
    shown: (facade) => first(facade.rows()),
    write: (facade, id) => facade.save('c1', { categoryId: id } as never, []),
  }),
  written({
    name: 'an invoice’s cheques',
    facade: InstrumentsFacade,
    api: [InstrumentsApi],
    answers: { list: several, receive: () => ({}) },
    ask: (facade, id) => facade.load('c1', id),
    shown: (facade) => first(facade.items() ?? []),
    write: (facade, id) => facade.receive('c1', id, {} as never),
  }),
  written({
    name: 'a company’s subscription, on the platform',
    facade: PlatformFacade,
    api: [PlatformApi],
    answers: { subscription: row, setSubscription: (id: string) => row(id) },
    ask: (facade, id) => facade.openSubscription(id),
    shown: (facade) => (facade.subscription() as { id?: string } | null)?.id,
    write: (facade, id) => facade.saveSubscription(id, {} as never, 1),
  }),
  written({
    name: 'a product’s homes',
    facade: ProductHomes,
    api: products,
    answers: {
      homes: (_company: string, id: string) => [
        { establishmentId: 'e1', locationId: id, position: 0 },
      ],
      locations: nothing,
      replaceHomes: () => 2,
    },
    ask: (facade, id) => facade.load('c1', id),
    shown: (facade) => facade.homes()[0]?.locationId,
    write: (facade, id) =>
      facade.move('c1', id, { establishmentId: 'e1', locationId: id } as never, 1, 1),
  }),
  written({
    name: 'a product’s reorder points',
    facade: ProductReorderPoints,
    api: products,
    answers: { reorderPoints: several, setReorderPoint: () => 2 },
    ask: (facade, id) => facade.load('c1', id),
    shown: (facade) => first(facade.rows()),
    write: (facade, id) => facade.set('c1', id, 'e1', '5', 1),
  }),
  written({
    name: 'a product’s photos',
    facade: ProductPhotos,
    api: [ProductPhotosApi],
    answers: { list: several, restore: () => undefined },
    ask: (facade, id) => facade.load('c1', id),
    shown: (facade) => first(facade.photos()),
    write: (facade, id) => facade.restore('c1', id, 'ph1'),
  }),
  written({
    name: 'a legal page',
    facade: PlatformLegalFacade,
    api: [PlatformLegalApi],
    answers: {
      versions: (slug: string) => [row(slug)],
      overview: nothing,
      write: () => undefined,
    },
    ask: (facade, slug) => facade.open(slug as never, 'fr' as never),
    shown: (facade) => first(facade.versions()),
    write: (facade) => facade.write('…'),
  }),
];

const READ_SUBJECTS: readonly Asked<Says>[] = [
  asked({
    name: 'a customer’s statement',
    facade: CustomerStatementFacade,
    api: customers,
    answers: { statement: record },
    ask: (facade, id) => facade.load('c1', id, {}),
    shown: (facade) => (facade.statement() as { id?: string } | null)?.id,
  }),
  asked({
    name: 'a customer’s account',
    facade: CustomerAccountFacade,
    api: customers,
    answers: { account: record },
    ask: (facade, id) => facade.load('c1', id),
    shown: (facade) => (facade.account() as { id?: string } | null)?.id,
  }),
  asked({
    name: 'a product’s cost history',
    facade: ProductCostHistory,
    api: products,
    answers: { costHistory: several },
    ask: (facade, id) => facade.load('c1', id),
    shown: (facade) => first(facade.rows()),
  }),
  asked({
    name: 'a product’s substitutes',
    facade: ProductSubstitutes,
    api: products,
    answers: { substitutes: several, stockTotals: () => new Map() },
    ask: (facade, id) => facade.load('c1', id),
    shown: (facade) => first(facade.rows()),
  }),
  asked({
    name: 'a vendor’s purchases',
    facade: VendorPurchases,
    api: [VendorsApi],
    answers: { purchases: (_company: string, id: string) => ({ rows: [row(id)], total: 1 }) },
    ask: (facade, id) => facade.load('c1', id),
    shown: (facade) => first(facade.rows()),
  }),
  asked({
    name: 'a subject to watch',
    facade: WatchFacade,
    api: [WatchApi],
    answers: { rows: (_company: string, kind: string) => ({ rows: [row(kind)], total: 1 }) },
    ask: (facade, kind) => facade.loadRows('c1', kind, 0, 25),
    shown: (facade) => {
      const state = facade.rows();
      return state.status === 'ready'
        ? first(state.page.rows)
        : state.status === 'gone'
          ? state
          : undefined;
    },
  }),
  asked({
    name: 'a report',
    facade: ReportsFacade,
    api: [ReportsApi],
    answers: { report: record },
    ask: (facade, key) => facade.loadReport('c1', key, {} as never),
    shown: (facade) => {
      const state = facade.report();
      return state.status === 'ready' ? (state.result as unknown as { id: string }).id : undefined;
    },
  }),
];

const SUBJECTS = [...WRITTEN_SUBJECTS, ...READ_SUBJECTS];
const EVERY = [...SEARCHES, ...RECORDS, ...SUBJECTS];

describe('answers that come back in another order than asked', () => {
  it.each(EVERY)('$name: the one asked last is shown', async (one) => {
    const { facade, line } = opened(one);
    const a = line.as('a', () => one.ask(facade, 'a'));
    const b = line.as('b', () => one.ask(facade, 'b'));

    await line.answered('b');
    expect(one.shown(facade)).toBe('b');
    await line.answered('a');
    await Promise.all([a, b]);

    expect(one.shown(facade)).toBe('b');
    saysNothing(facade);
  });

  it.each(EVERY)('$name: a failure overtaken is said nowhere', async (one) => {
    const { facade, line } = opened(one);
    const a = line.as('a', () => one.ask(facade, 'a'));
    const b = line.as('b', () => one.ask(facade, 'b'));

    await line.answered('b');
    await line.lost('a');
    await Promise.all([a, b]);

    expect(one.shown(facade)).toBe('b');
    saysNothing(facade);
  });

  it.each(SUBJECTS)('$name: nothing of the one left stays on screen', async (one) => {
    const { facade, line } = opened(one);
    const a = line.as('a', () => one.ask(facade, 'a'));
    await line.answered('a');
    expect(one.shown(facade)).toBe('a');

    const b = line.as('b', () => one.ask(facade, 'b'));
    expect(one.shown(facade)).toBeUndefined();
    await line.lost('b');
    await Promise.all([a, b]);
    expect(one.shown(facade)).toBeUndefined();
  });

  it.each([...RECORDS, ...WRITTEN_SUBJECTS])(
    '$name: a write answered once another is open changes nothing on it',
    async (one) => {
      const { facade, line } = opened(one);
      const a = line.as('a', () => one.ask(facade, 'a'));
      await line.answered('a');
      const writing = line.as('write', () => one.write(facade, 'a'));
      const b = line.as('b', () => one.ask(facade, 'b'));
      await line.answered('b');

      await line.answered('write');
      await Promise.all([a, b, writing]);

      expect(one.shown(facade)).toBe('b');
      saysNothing(facade);
    },
  );
});
