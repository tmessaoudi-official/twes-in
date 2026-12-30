// SPDX-License-Identifier: AGPL-3.0-or-later

import { FormatFacade } from '../shared/i18n/format-facade';
import { RecordDeletes } from '../shared/records/record-deletes';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { formatDay, todayIn } from '../shared/i18n/format';
import { TextsApi } from '../shared/i18n/texts-api';
import { Session } from '../shared/session/session';
import { ThemeFacade } from '../shared/theme/theme-facade';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { InvoiceActions } from './invoice-actions';
import { InvoicePage } from './invoice-page';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { FileSaver } from '../shared/files/save-file';
import { InvoicesFacade } from './invoices-facade';
import { ShortSales } from '../inventory/short-sale-dialog';
import { type ChargeLeftOutReason, type PreviewBody } from '../shared/documents/document-figures';
import { InventoryFacade } from '../inventory/inventory-facade';
import { ProductScans } from '../products/scan/product-scans';
import { ScanBus } from '../shared/scan/scan-bus';
import { ScreenActions } from '../shared/actions/screen-actions';
import { CustomerDisplay } from '../shared/customer-display/customer-display';
import { RecurringApi, RecurringRefused } from '../recurring/recurring-api';
import type {
  CustomerOption,
  InvoiceOptions,
  InvoiceRow,
  InvoicesError,
  ProductOption,
} from './invoices-types';
import type { PickAsked } from '../shared/form/pick-api';
import { TYPING_PAUSE } from '../shared/time/typing-pause';
import {
  effectsSaid,
  effectToasts,
  failureToasts,
  noticeToasts,
  offeredNext,
  provideQuietFeedback,
  successToasts,
} from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { LiveChanges } from '../shared/realtime/live-changes';
import type { ReceiverContact } from '../shared/receivers/receiver';
import { RouteGates } from '../shell/permission-guard';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      import: {
        rejections: {
          lines_required: 'Ajoutez au moins une ligne.',
          invalid_value: 'Valeur refusée.',
          returned_goods_only: 'Cette ligne ne remet aucun article.',
          credited_line_gone: 'La ligne créditée n’existe plus.',
          payment_kept_credited: 'La facture « {{reference}} » garde ses paiements.',
          stock_short: '{{name}} : il en faut {{wanted}}, le stock en compte {{on_hand}}.',
          quantity_decimals: '« {{unit}} » se compte en nombres entiers.',
          customer_deactivated: 'Le client « {{number}} » est désactivé.',
          tax_on_line: '{{tax}} se compte sur chaque ligne.',
          invalid_payment_terms: 'Délai de paiement refusé : de 0 à {{max}} jours.',
          tax_twice: '{{tax}} est choisie deux fois.',
          above_due: 'Un paiement couvre au plus ce qui reste à payer, {{amount}}.',
          receiver_off: 'Ce document ne remet aucune marchandise.',
          invoice_not_cancellable: 'Le document « {{reference}} » est émis.',
          invoice_no_longer_draft:
            'Le document « {{reference}} » est émis : seul un brouillon se modifie.',
        },
      },
      invoices: {
        errors: { invalid: 'Refusé.' },
        statuses: { draft: 'Brouillon', issued: 'Émise', overdue: 'En retard', paid: 'Soldée' },
        types: { credit_note: 'Avoir' },
        credit_note_draft_title: 'Avoir en brouillon',
        actions: {
          issue_without_exemption: 'sans mention\u00a0: {{taxes}}',
          issue_message_numbered: 'N° {{number}} · {{total}} · {{customer}}',
          issue_message_numbered_both: 'N° {{number}} · biens et services',
          issue_message_numbered_services: 'N° {{number}} · services',
          issue_message_numbered_unsaid: 'N° {{number}} · nature à choisir',
          issue_credit_note_message_numbered: 'Avoir N° {{number}} · {{total}} · {{customer}}',
        },
        credit_note: { reason_shown: 'Motif : {{reason}}' },
        fixed: { issued: 'Émis, il se corrige par un avoir.' },
        due: { left: 'Reste à encaisser', paid_of: '{{paid}} payés sur {{total}}' },
        totals: {
          tax: '{{code}} {{rate}} % · base {{base}}',
          tax_named: '{{name}} · base {{base}}',
          withholding: 'Retenue {{code}} {{rate}} %',
        },
      },
    });
  }
}

const options: InvoiceOptions = {
  currency: 'TND',
  currencyScale: 3,
  operationCategory: false,
  lineDiscountAmountEntry: 'per_line' as const,
  establishments: [{ id: 'e1', code: 'SIEGE', name: 'Siège', isDefault: true, isActive: true }],
  retiredUnits: [],
  retiredTaxes: [],
  units: [{ id: 'u1', code: 'C62', name: 'Unité', decimals: 0 }],
  taxes: [
    {
      id: 't1',
      code: 'TVA19',
      name: 'TVA 19 %',
      kind: 'percentage_line',
      family: 'vat',
      rate: '19',
      amount: null,
      threshold: null,
      isDefault: false,
    },
    {
      id: 's1',
      code: 'TIMBRE',
      name: 'Timbre fiscal',
      kind: 'fixed_document',
      family: 'stamp',
      rate: null,
      amount: '1.000',
      threshold: null,
      isDefault: true,
    },
    {
      id: 'w1',
      code: 'RS1',
      name: 'Retenue à la source 1 %',
      kind: 'withholding_total',
      family: 'withholding',
      rate: '1',
      amount: null,
      threshold: '1000.000',
      isDefault: false,
    },
  ],
};
/** What the pickers answer; the page is never handed either list whole. */
const customers: CustomerOption[] = [
  {
    id: 'k1',
    number: 'CLI-1',
    name: 'Carthage',
    excludedFamilies: [],
    defaultDiscountRate: null,
    defaultTaxComponentIds: [],
  },
  {
    id: 'k2',
    number: 'CLI-2',
    name: 'Méditerranée',
    excludedFamilies: [],
    defaultDiscountRate: '5',
    defaultTaxComponentIds: ['w1'],
  },
  {
    id: 'k3',
    number: 'CLI-3',
    name: 'Ambassade',
    excludedFamilies: ['vat', 'stamp'],
    defaultDiscountRate: null,
    defaultTaxComponentIds: [],
  },
];
const products: ProductOption[] = [
  {
    id: 'p1',
    reference: 'ART-1',
    name: 'Conception',
    unitId: 'u1',
    unitPriceNet: '1800.0000',
    defaultTaxComponentIds: ['t1'],
    tracking: 'none',
    active: true,
    mainPhotoId: 'ph1',
  },
];

const draft: InvoiceRow = {
  id: 'i1',
  version: 1,
  offersCancel: true,
  type: 'invoice',
  correctsInvoiceId: null,
  creditNoteReason: null,
  deposit: false,
  takesGoodsBack: false,
  quoteId: null,
  deliveryNotes: [],
  deliveredBy: [],
  delivery: 'none',
  deliveries: [],
  number: null,
  status: 'draft',
  customerId: 'k1',
  recordedCustomerName: null,
  customerName: 'Carthage',
  establishmentId: 'e1',
  issueDate: null,
  dueDate: null,
  supplyDate: null,
  paymentTermsDays: null,
  customerReference: null,
  notesPrinted: null,
  notesInternal: null,
  receivedBy: null,
  receiverRule: 'optional',
  discountAmount: null,
  operationCategory: null,
  purchaseAttestationNumber: null,
  purchaseAttestationDate: null,
  vatOnDebits: null,
  documentTaxComponentIds: ['s1'],
  lines: [
    {
      productId: 'p1',
      description: 'Conception',
      quantity: '1.000',
      unitId: 'u1',
      unitPriceNet: '1800.0000',
      discountRate: null,
      discountAmount: null,
      taxComponentIds: ['t1'],
      sourceDeliveryNoteLineId: null,
      sourceLeft: null,
      productReference: 'ART-1',
      productName: 'Conception',
      productTracking: 'none',
      lotCode: null,
      returned: false,
      takesGoodsBack: false,
      deductsInvoiceId: null,
      section: null,
      creditedLineId: null,
      givesDiscountBack: false,
      leftWithLineId: null,
      alreadyOut: false,
      alreadyOutQuantity: null,
      leftWithInvoice: null,
      net: '1800.000',
    },
  ],
  subtotalNet: '1800.000',
  documentDiscount: '0.000',
  savings: null,
  totalNet: '1800.000',
  taxes: [{ code: 'TVA19', rate: '19.000', base: '1800.000', amount: '342.000' }],
  totalTax: '342.000',
  fixedTaxes: [{ code: 'TIMBRE', amount: '1.000' }],
  total: '2143.000',
  withholdings: [{ code: 'RS1', rate: '1.000', base: '2143.000', amount: '21.430' }],
  netToPay: '2121.570',
  amountDue: '2121.570',
  amountPaid: '0.000',
  amountCredited: '0.000',
  payments: [],
};
const issued: InvoiceRow = {
  ...draft,
  number: 'FAC-2026-00045',
  status: 'partially_paid',
  recordedCustomerName: 'Carthage SA',
  issueDate: '2026-09-10',
  dueDate: '2999-10-10',
  amountPaid: '1000.000',
  amountDue: '1121.570',
  payments: [
    {
      id: 'y1',
      date: '2026-09-12',
      amount: '1000.000',
      method: 'transfer',
      reference: 'VIR 882104',
      notes: null,
      fromCredit: false,
    },
  ],
};

describe('InvoicePage', () => {
  const error = signal<InvoicesError | null>(null);
  const readFailed = signal(false);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const shortSales = { confirmed: vi.fn<(said: readonly FieldRefusal[]) => Promise<boolean>>() };
  const invoice = signal<InvoiceRow | null>(null);
  const optionsShown = signal<InvoiceOptions | null>(options);
  const facade = {
    options: optionsShown.asReadonly(),
    invoice: invoice.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: refusals.asReadonly(),
    loadInvoice: vi.fn(),
    nextNumber: vi.fn(),
    pickCustomers: vi.fn(async (_companyId: string, asked: PickAsked) =>
      'ids' in asked ? customers.filter((each) => asked.ids.includes(each.id)) : customers,
    ),
    // The open document's customer, read as the picker's rows are; null is a failed read.
    readCustomers: vi.fn(
      async (companyId: string, ids: readonly string[]): Promise<CustomerOption[] | null> =>
        facade.pickCustomers(companyId, { ids }),
    ),
    productPrice: vi.fn(),
    receivers: vi.fn<(companyId: string, customerId: string) => Promise<ReceiverContact[]>>(
      async () => [],
    ),
    pickProducts: vi.fn(async (_companyId: string, asked: PickAsked) =>
      'ids' in asked ? products.filter((each) => asked.ids.includes(each.id)) : products,
    ),
    create: vi.fn(),
    revise: vi.fn(),
    reviseAndIssue: vi.fn(),
    cancel: vi.fn(),
    creditNote: vi.fn(),
    duplicate: vi.fn(),
    recordPayment: vi.fn(),
    customerCredit: vi.fn(),
    applyCredit: vi.fn(),
    overpay: vi.fn(),
    deletePayment: vi.fn(),
    preview: vi.fn(),
    clearError: vi.fn(),
    pdfUrl: (companyId: string, id: string) => `/api/companies/${companyId}/invoices/${id}/pdf`,
    pdfCopyUrl: (companyId: string, id: string, kind: string) =>
      `/api/companies/${companyId}/invoices/${id}/pdf/${kind}`,
    facturX: vi.fn(),
  };
  const saver = { save: vi.fn() };
  /** The e-invoice formats the company's preset writes, which say whether Factur-X is written for it at all; none in most cases. */
  let formats: string[] = [];
  let currency = 'TND';
  const scans = { piecesPerScan: vi.fn(), named: vi.fn() };
  const inventory = { onHand: vi.fn(), failedMoves: vi.fn() };
  const display = {
    show: vi.fn(),
    total: vi.fn(),
    reprice: vi.fn(),
    clear: vi.fn(),
    openWindow: vi.fn(),
  };
  const recurring = { create: vi.fn() };
  const granted = new Set<string>();
  const modulesOn = new Set<string>();
  const deletes = { remove: vi.fn() };
  const auth = {
    me: () => ({
      user: { id: 'u1' },
      company: {
        id: 'c1',
        name: 'Acme',
        timezone: 'Africa/Tunis',
        countryCode: 'TN',
        eInvoicingFormats: formats,
        currency,
      },
      plannedModules: [
        { key: 'mailing', planned: 'v1' },
        { key: 'whatsapp', planned: 'v1' },
      ],
    }),
    hasPermission: (permission: string) => granted.has(permission),
    grantedByRole: (permission: string) => granted.has(permission),
    hasModule: (module: string) => modulesOn.has(module),
  };
  let fixture: ComponentFixture<InvoicePage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  // A menu and a dialog open in the CDK overlay, which hangs off the body rather than the component.
  const over = (testId: string): HTMLElement | null =>
    document.body.querySelector(
      `.cdk-overlay-container [data-testid="${testId}"]`,
    ) as HTMLElement | null;
  const text = (testId: string): string => (q(testId)?.textContent ?? '').replace(/\s+/g, ' ');
  /** What a multiple Select shows as chosen: the chips of its trigger. */
  const chosen = (testId: string): (string | undefined)[] =>
    Array.from(q(testId)?.querySelectorAll('[data-chip]') ?? []).map((chip) =>
      chip.textContent?.trim(),
    );

  /** What a multiple Select offers: opened, its options' test ids read, closed. Nothing when it is not there. */
  async function offered(testId: string): Promise<string[]> {
    const trigger = q(testId);
    if (trigger === null) return [];
    trigger.click();
    await settle();
    const listbox = document.body.querySelector('[role="listbox"]');
    const ids = Array.from(listbox?.querySelectorAll('[role="option"]') ?? []).map(
      (option) => option.getAttribute('data-testid') ?? '',
    );
    listbox?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await settle();
    return ids;
  }

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  /** « Émettre » saves and reads before it asks, in promises of its own that Angular does not count. */
  async function asked(): Promise<void> {
    await settle();
    await new Promise((resolve) => setTimeout(resolve));
    await settle();
  }

  function type(testId: string, value: string): void {
    typeIn(q(testId) as HTMLInputElement, value);
  }

  function typeIn(input: HTMLInputElement, value: string): void {
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  /**
   * Picks a row in a picker. Nothing is typed: the field asks the API once as it opens, on no words at all, so what
   * a person sees before typing is already there — which is exactly what the screen does.
   */
  async function pick(testId: string, label: string): Promise<void> {
    (q(testId) as HTMLInputElement).dispatchEvent(new Event('focusin'));
    await settle();
    const option = Array.from(document.body.querySelectorAll<HTMLElement>('mat-option')).find(
      (each) => each.textContent?.trim() === label,
    );
    expect(option, label).toBeDefined();
    option!.click();
    await settle();
  }

  const revertAction = () =>
    TestBed.inject(ScreenActions)
      .actions()
      .find((each) => each.id === 'revert');

  async function open(invoiceId: string | undefined): Promise<void> {
    fixture = TestBed.createComponent(InvoicePage);
    if (invoiceId !== undefined) {
      fixture.componentRef.setInput('invoiceId', invoiceId);
    }
    await settle();
    // The customer an open document names is resolved by id, one turn after the document itself. Flushing the
    // microtasks is enough and costs nothing: a second whenStable() per open makes this suite time out.
    await Promise.resolve();
    await Promise.resolve();
    fixture.detectChanges();
  }

  function arrange(): void {
    deletes.remove.mockReset().mockResolvedValue(true);
    error.set(null);
    readFailed.set(false);
    refusals.set([]);
    invoice.set(null);
    granted.clear();
    modulesOn.clear();
    formats = [];
    currency = 'TND';
    facade.facturX.mockReset();
    saver.save.mockReset();
    facade.productPrice.mockReset().mockResolvedValue(null);
    facade.receivers.mockReset().mockResolvedValue([]);
    [
      'invoice.read',
      'invoice.write',
      'invoice.remove',
      'invoice.issue',
      'invoice.credit',
      'payment.write',
      'payment.remove',
      'customer.read',
    ].forEach((each) => granted.add(each));
    facade.loadInvoice.mockReset().mockResolvedValue(undefined);
    facade.nextNumber.mockReset().mockResolvedValue(null);
    optionsShown.set(options);
    facade.pickCustomers.mockClear();
    facade.pickProducts.mockClear();
    scans.piecesPerScan.mockReset().mockResolvedValue(null);
    inventory.onHand.mockReset().mockResolvedValue([]);
    inventory.failedMoves.mockReset().mockResolvedValue([]);
    scans.named.mockReset().mockResolvedValue(null);
    Object.values(display).forEach((each) => each.mockReset());
    recurring.create.mockReset().mockResolvedValue({ id: 'r1' });
    facade.create.mockReset().mockResolvedValue({ ...draft, id: 'i9' });
    facade.revise.mockReset().mockResolvedValue(draft);
    facade.reviseAndIssue.mockReset().mockResolvedValue(issued);
    shortSales.confirmed.mockReset().mockResolvedValue(false);
    facade.cancel.mockReset().mockResolvedValue({ ...draft, status: 'cancelled' });
    facade.creditNote.mockReset();
    facade.duplicate.mockReset();
    facade.recordPayment.mockReset().mockResolvedValue({ kept: true });
    facade.customerCredit.mockReset().mockResolvedValue('0.000');
    facade.applyCredit.mockReset().mockResolvedValue(true);
    facade.overpay.mockReset().mockResolvedValue({ kept: true });
    facade.deletePayment.mockReset().mockResolvedValue(true);
    facade.preview.mockReset().mockResolvedValue(null);
    TestBed.configureTestingModule({
      imports: [InvoicePage],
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
        { provide: InvoicesFacade, useValue: facade },
        { provide: ShortSales, useValue: shortSales },
        { provide: ProductScans, useValue: scans },
        { provide: InventoryFacade, useValue: inventory },
        { provide: CustomerDisplay, useValue: display },
        { provide: RecurringApi, useValue: recurring },
        {
          provide: TextsApi,
          useValue: { part: () => Promise.resolve({}), overrides: () => Promise.resolve({}) },
        },
        { provide: AuthFacade, useValue: auth },
        { provide: RecordDeletes, useValue: deletes },
        { provide: FileSaver, useValue: saver },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: TYPING_PAUSE, useValue: 0 },
      ],
    });
  }

  // The page's first render on a fresh worker costs several cases' time, and under a loaded machine it outran the first
  // case's five seconds: it is paid here, once, under the hook's own limit.
  beforeAll(async () => {
    arrange();
    invoice.set(draft);
    await open('i1');
    fixture.destroy();
    TestBed.resetTestingModule();
  });

  beforeEach(arrange);

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  // docs/SPEC.md § 7, 2026-09-19 21:55: a page names nothing it has not loaded.
  it('titles an invoice still loading as nothing, never as a new one', async () => {
    await open('i1');

    const title = q('invoice-title');
    expect(title?.textContent?.trim()).toBe('');
    expect(title?.getAttribute('aria-hidden')).toBe('true');
  });

  it('titles the page for a new invoice as new', async () => {
    await open(undefined);

    expect(q('invoice-title')?.textContent).toContain('invoices.new_title');
    expect(q('invoice-title')?.getAttribute('aria-hidden')).toBeNull();
  });

  // An open document's customer is read after the document: a save pressed before it lands waits for it.
  it('saves a draft pressed before its customer is read once it is, never asking for one', async () => {
    let customerRead: () => void = () => undefined;
    const usual = facade.pickCustomers.getMockImplementation()!;
    onTestFinished(() => void facade.pickCustomers.mockImplementation(usual));
    facade.pickCustomers.mockImplementation(async (_companyId: string, asked: PickAsked) => {
      if (!('ids' in asked)) return customers;
      await new Promise<void>((resolve) => (customerRead = resolve));
      return customers.filter((each) => asked.ids.includes(each.id));
    });
    invoice.set(draft);
    await open('i1');

    q('document-action-save')!.click();
    await settle();
    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).not.toHaveBeenCalled();
    expect(q('invoice-customer-error')).toBeNull();

    customerRead();
    await vi.waitFor(() => expect(facade.revise).toHaveBeenCalledTimes(1));
    expect(facade.revise.mock.calls[0]![2]).toEqual(expect.objectContaining({ customerId: 'k1' }));
    await settle();
    expect(facade.revise).toHaveBeenCalledTimes(1);
    expect(q('invoice-customer-error')).toBeNull();
  });

  // A failed read is said as one, never as a document naming nobody, and the customer can be read again.
  it('says the customer it names could not be read, saves nothing until it is read again, then saves', async () => {
    facade.readCustomers.mockResolvedValueOnce(null);
    invoice.set(draft);
    await open('i1');

    expect(q('invoice-customer-unread')?.textContent).toContain('documents.customer_unread');
    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).not.toHaveBeenCalled();
    expect(q('invoice-customer-error')).toBeNull();
    expect(document.activeElement).toBe(q('invoice-customer-reread'));

    q('invoice-customer-reread')!.click();
    await vi.waitFor(() => expect(q('invoice-customer-unread')).toBeNull());
    q('document-action-save')!.click();
    await vi.waitFor(() => expect(facade.revise).toHaveBeenCalledTimes(1));
    expect(facade.revise.mock.calls[0]![2]).toEqual(expect.objectContaining({ customerId: 'k1' }));
  });

  // The page is reused from one document to the next: a customer read for the first may answer over the second.
  it('shows the customer of the document open, never one read late for the document left', async () => {
    let late: (rows: CustomerOption[]) => void = () => undefined;
    facade.readCustomers.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
    invoice.set(draft);
    await open('i1');

    facade.readCustomers.mockResolvedValueOnce([{ ...customers[0], id: 'k7', name: 'Hannibal' }]);
    invoice.set({ ...draft, id: 'i2', customerId: 'k7' });
    fixture.componentRef.setInput('invoiceId', 'i2');
    await settle();
    late([customers[0]]);
    await settle();

    expect((q('invoice-customer') as HTMLInputElement).value).toContain('Hannibal');
  });

  it('names nobody while the customer of the document just opened is read, then says it could not be', async () => {
    invoice.set(draft);
    await open('i1');
    let unread: (rows: null) => void = () => undefined;
    facade.readCustomers.mockReturnValueOnce(new Promise((resolve) => (unread = resolve)));
    invoice.set({ ...draft, id: 'i2', customerId: 'k7' });
    fixture.componentRef.setInput('invoiceId', 'i2');
    await settle();
    expect((q('invoice-customer') as HTMLInputElement).value).toBe('');

    unread(null);
    await vi.waitFor(() => expect(q('invoice-customer-unread')).not.toBeNull());
    expect((q('invoice-customer') as HTMLInputElement).value).toBe('');
  });

  // A refused save shows every error and puts the cursor where the first one is, the customer first, then the lines.
  it('puts the cursor in the first field a save finds wrong: the customer, then a line', async () => {
    await open(undefined);
    q('document-action-save')!.click();
    await settle();
    expect(document.activeElement?.id).toBe('invoice-customer-input');

    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    await pick('line-0-product', 'ART-1 · Conception');
    type('line-0-quantity', '');
    // What is typed is drawn before the next press, as it is in a page.
    await settle();
    q('document-action-save')!.click();
    await settle();
    expect(facade.create).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(q('line-0-quantity'));
    expect(q('line-0-quantity-error')).not.toBeNull();
  });

  it('asks the purchase attestation once a customer whose regime asks one is chosen, keeping what was typed, and sends it', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    const usual = facade.pickCustomers.getMockImplementation()!;
    onTestFinished(() => void facade.pickCustomers.mockImplementation(usual));
    const suspended: CustomerOption = {
      ...customers[0]!,
      id: 'k9',
      number: 'CLI-9',
      name: 'Export Sfax',
      asksPurchaseAttestation: true,
    };
    facade.pickCustomers.mockImplementation(async (_companyId: string, asked: PickAsked) =>
      [...customers, suspended].filter((each) => !('ids' in asked) || asked.ids.includes(each.id)),
    );
    await open(undefined);
    await pick('invoice-customer', 'CLI-1 · Carthage');
    expect(q('field-purchaseAttestationNumber')).toBeNull();
    type('field-customerReference', 'BC-9');
    await settle();

    await pick('invoice-customer', 'CLI-9 · Export Sfax');
    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-9');
    type('field-purchaseAttestationNumber', 'AT-2026/41');
    type('field-purchaseAttestationDate', '02/11/2026');
    await pick('line-0-product', 'ART-1 · Conception');
    await settle();
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        customerId: 'k9',
        customerReference: 'BC-9',
        purchaseAttestationNumber: 'AT-2026/41',
        purchaseAttestationDate: '2026-11-02',
      }),
    );
  });

  it('asks for the customer under the heading of its own section', async () => {
    await open(undefined);
    q('document-action-save')!.click();
    await settle();

    const section = q('invoice-customer')?.closest('fieldset');
    expect(section?.querySelector('.twes-form-section-title')?.textContent).toContain(
      'invoices.sections.parties',
    );
    expect(q('invoice-customer-error')?.closest('fieldset')).toBe(section);
    expect(q('invoice-customer')?.getAttribute('aria-invalid')).toBe('true');
  });

  it('saves what was typed while the first save was on its way into the record it made, before opening it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    await pick('line-0-product', 'ART-1 · Conception');
    facade.create.mockImplementationOnce(async () => {
      type('line-0-quantity', '7');
      return { ...draft, id: 'i9', version: 4 };
    });
    facade.revise.mockResolvedValue({ ...draft, id: 'i9', version: 4 });
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/invoices', 'i9'], { replaceUrl: true }),
    );
    expect(facade.revise).toHaveBeenCalledWith(
      'c1',
      'i9',
      expect.objectContaining({ lines: [expect.objectContaining({ quantity: '7' })] }),
      4,
    );
    expect(facade.revise.mock.invocationCallOrder[0]).toBeLessThan(
      navigate.mock.invocationCallOrder.at(-1)!,
    );
  });

  it('drafts an invoice for a customer, with the document taxes it would be charged, then opens it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    expect(facade.loadInvoice).toHaveBeenCalledWith('c1', null);
    expect(q('document-action-issue')).toBeNull();

    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    expect(chosen('document-taxes')).toEqual(
      expect.arrayContaining(['Timbre fiscal', 'Retenue à la source 1 %']),
    );
    await pick('line-0-product', 'ART-1 · Conception');
    expect((q('line-0-discount') as HTMLInputElement).value).toBe('5');
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        customerId: 'k2',
        establishmentId: 'e1',
        documentTaxComponentIds: ['s1', 'w1'],
        lines: [
          {
            productId: 'p1',
            description: 'Conception',
            quantity: '1',
            unitId: 'u1',
            unitPriceNet: '1800.000',
            discountRate: '5',
            discountAmount: null,
            taxComponentIds: ['t1'],
            sourceDeliveryNoteLineId: null,
            lotCode: null,
            returned: false,
            deductsInvoiceId: null,
            section: null,
            creditedLineId: null,
            leftWithLineId: null,
            alreadyOut: false,
          },
        ],
      }),
    );
    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/invoices', 'i9'], { replaceUrl: true }),
    );
    expect(successToasts()).toContain('invoices.saved');
  });

  // docs/SPEC.md § 7, 2026-09-26, row 139: « Facturer ce client » from a customer just created.
  it('drafts an invoice for the customer its address names, then forgets the address', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    fixture = TestBed.createComponent(InvoicePage);
    fixture.componentRef.setInput('billTo', 'k2');
    await settle();
    await vi.waitFor(() => expect(chosen('document-taxes')).toContain('Timbre fiscal'));
    expect((q('invoice-customer') as HTMLInputElement).value).toContain('Méditerranée');
    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({ queryParams: { billTo: null } }),
    );

    await pick('line-0-product', 'ART-1 · Conception');
    q('document-action-save')!.click();
    await settle();
    expect(facade.create).toHaveBeenCalledWith('c1', expect.objectContaining({ customerId: 'k2' }));
  });

  it('shows each product’s main photo beside its words in a line’s picker', async () => {
    await open(undefined);
    (q('line-0-product') as HTMLInputElement).dispatchEvent(new Event('focusin'));
    await settle();

    const option = document.body.querySelector('[data-testid="line-0-product-option-p1"]');
    expect(option?.querySelector('img')?.getAttribute('src')).toBe(
      '/api/companies/c1/products/p1/photos/ph1/content?size=small',
    );
    expect(option?.textContent?.trim()).toBe('ART-1 · Conception');
  });

  it('puts on a line the pieces a scanned pack holds, and leaves a unit scan to the quantity typed', async () => {
    await open(undefined);
    const field = q('line-0-product') as HTMLInputElement;
    const scanInto = async (code: string) => {
      field.dispatchEvent(new Event('focusin'));
      for (let at = 1; at <= code.length; at += 1) typeIn(field, code.slice(0, at));
      field.dispatchEvent(
        new KeyboardEvent('keydown', {
          key: 'Enter',
          keyCode: 13,
          bubbles: true,
          cancelable: true,
        }),
      );
      await settle();
      await vi.waitFor(() => expect(scans.piecesPerScan).toHaveBeenCalled());
      await settle();
    };

    scans.piecesPerScan.mockResolvedValue(12);
    await scanInto('13017620422000');
    expect(scans.piecesPerScan).toHaveBeenCalledWith('13017620422000', 'p1');
    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('12');
    expect((q('line-0-description') as HTMLInputElement).value).toBe('Conception');
  });

  it('prices a line for the pieces of the pack scanned into it, not for the one it started with', async () => {
    modulesOn.add('price_lists');
    facade.productPrice.mockImplementation(
      async (_company: string, _product: string, _customer: string | null, quantity: string) => ({
        unitPriceNet: quantity === '12' ? '8.0000' : '10.0000',
        priceListName: 'Gros',
      }),
    );
    await open(undefined);
    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    scans.piecesPerScan.mockResolvedValue(12);
    const field = q('line-0-product') as HTMLInputElement;
    field.dispatchEvent(new Event('focusin'));
    for (const at of [...'13017620422000'].keys()) typeIn(field, '13017620422000'.slice(0, at + 1));
    field.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', keyCode: 13, bubbles: true, cancelable: true }),
    );
    await vi.waitFor(async () => {
      await settle();
      expect((q('line-0-quantity') as HTMLInputElement).value).toBe('12');
    });
    await settle();

    expect((q('line-0-price') as HTMLInputElement).value).toBe('8,000');
  });

  it('leaves the quantity typed on a line when the code scanned into it is a single piece', async () => {
    await open(undefined);
    type('line-0-quantity', '3');
    const field = q('line-0-product') as HTMLInputElement;
    field.dispatchEvent(new Event('focusin'));
    for (const at of [...'3017620422003'].keys()) typeIn(field, '3017620422003'.slice(0, at + 1));
    field.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', keyCode: 13, bubbles: true, cancelable: true }),
    );
    await settle();
    await vi.waitFor(() => expect(scans.piecesPerScan).toHaveBeenCalledWith('3017620422003', 'p1'));
    await settle();

    expect((q('line-0-description') as HTMLInputElement).value).toBe('Conception');
    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('3');
  });

  describe('price lists', () => {
    it('starts a line at the price of the customer’s list and says which list set it', async () => {
      modulesOn.add('price_lists');
      facade.productPrice.mockResolvedValue({ unitPriceNet: '1700.0000', priceListName: 'Gros' });
      await open(undefined);
      await pick('invoice-customer', 'CLI-2 · Méditerranée');
      await pick('line-0-product', 'ART-1 · Conception');

      expect(facade.productPrice).toHaveBeenCalledWith('c1', 'p1', 'k2', '1');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1700,000');
      expect(q('line-0-price-list')?.textContent).toContain('invoices.lines.price_list');
    });

    it('prices the lines again for another customer, who may have another list', async () => {
      modulesOn.add('price_lists');
      facade.productPrice
        .mockResolvedValueOnce({ unitPriceNet: '1700.0000', priceListName: 'Gros' })
        .mockResolvedValueOnce({ unitPriceNet: '1800.0000', priceListName: null });
      await open(undefined);
      await pick('invoice-customer', 'CLI-2 · Méditerranée');
      await pick('line-0-product', 'ART-1 · Conception');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1700,000');

      await pick('invoice-customer', 'CLI-1 · Carthage');
      await settle();

      expect(facade.productPrice).toHaveBeenLastCalledWith('c1', 'p1', 'k1', '1');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1800,000');
      expect(q('line-0-price-list')).toBeNull();
    });

    it('asks again for the new quantity, whose break may price it lower', async () => {
      modulesOn.add('price_lists');
      facade.productPrice
        .mockResolvedValueOnce({ unitPriceNet: '1700.0000', priceListName: 'Gros' })
        .mockResolvedValueOnce({ unitPriceNet: '1500.0000', priceListName: 'Gros' });
      await open(undefined);
      await pick('invoice-customer', 'CLI-2 · Méditerranée');
      await pick('line-0-product', 'ART-1 · Conception');

      type('line-0-quantity', '10');
      (q('line-0-quantity') as HTMLInputElement).dispatchEvent(new Event('blur'));
      await settle();

      expect(facade.productPrice).toHaveBeenLastCalledWith('c1', 'p1', 'k2', '10');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1500,000');
    });

    // Audit 2026-10-06, G-4: a wrong price on a fiscal document is the expensive failure, so a price the list could not
    // be asked for is marked, and an earlier quantity's answer arriving late never prices a later quantity.
    it('marks the price as not checked when the customer’s list could not be read', async () => {
      modulesOn.add('price_lists');
      facade.productPrice.mockResolvedValue(null);
      await open(undefined);
      await pick('invoice-customer', 'CLI-2 · Méditerranée');
      await pick('line-0-product', 'ART-1 · Conception');

      expect(q('line-0-price-unchecked')?.textContent).toContain('invoices.lines.price_unchecked');
      expect(q('line-0-price-list')).toBeNull();

      facade.productPrice.mockResolvedValue({ unitPriceNet: '1700.0000', priceListName: 'Gros' });
      type('line-0-quantity', '2');
      (q('line-0-quantity') as HTMLInputElement).dispatchEvent(new Event('blur'));
      await settle();
      expect(q('line-0-price-unchecked')).toBeNull();
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1700,000');
    });

    it('keeps the answer for the latest quantity when an earlier one answers after it', async () => {
      modulesOn.add('price_lists');
      facade.productPrice.mockResolvedValueOnce({
        unitPriceNet: '1700.0000',
        priceListName: 'Gros',
      });
      await open(undefined);
      await pick('invoice-customer', 'CLI-2 · Méditerranée');
      await pick('line-0-product', 'ART-1 · Conception');
      let answerTen!: (price: unknown) => void;
      facade.productPrice
        .mockReturnValueOnce(new Promise((resolve) => (answerTen = resolve)))
        .mockResolvedValueOnce({ unitPriceNet: '1200.0000', priceListName: 'Gros' });

      type('line-0-quantity', '10');
      (q('line-0-quantity') as HTMLInputElement).dispatchEvent(new Event('blur'));
      type('line-0-quantity', '100');
      (q('line-0-quantity') as HTMLInputElement).dispatchEvent(new Event('blur'));
      await settle();
      answerTen({ unitPriceNet: '1500.0000', priceListName: 'Gros' });
      await settle();

      expect((q('line-0-price') as HTMLInputElement).value).toBe('1200,000');
    });

    it('leaves a price the person typed alone', async () => {
      modulesOn.add('price_lists');
      facade.productPrice.mockResolvedValueOnce({
        unitPriceNet: '1700.0000',
        priceListName: 'Gros',
      });
      await open(undefined);
      await pick('invoice-customer', 'CLI-2 · Méditerranée');
      await pick('line-0-product', 'ART-1 · Conception');
      type('line-0-price', '1234');
      facade.productPrice.mockResolvedValue({ unitPriceNet: '1500.0000', priceListName: 'Gros' });

      type('line-0-quantity', '10');
      (q('line-0-quantity') as HTMLInputElement).dispatchEvent(new Event('blur'));
      await settle();

      expect((q('line-0-price') as HTMLInputElement).value).toBe('1234');
    });

    it('keeps the shelf price, and asks nothing, where the company has no price lists', async () => {
      await open(undefined);
      await pick('line-0-product', 'ART-1 · Conception');

      expect(facade.productPrice).not.toHaveBeenCalled();
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1800,000');
    });

    it('keeps the shelf price where the list gives none', async () => {
      modulesOn.add('price_lists');
      await open(undefined);
      await pick('line-0-product', 'ART-1 · Conception');

      expect((q('line-0-price') as HTMLInputElement).value).toBe('1800,000');
      expect(q('line-0-price-list')).toBeNull();
    });
  });

  // docs/SPEC.md § 7, 2026-09-19 21:55: a line's figures show the French decimal comma and take a comma or a point.
  it('shows a line’s figures with a decimal comma, and sends a typed comma as a point', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    await pick('line-0-product', 'ART-1 · Conception');
    expect((q('line-0-price') as HTMLInputElement).value).toBe('1800,000');

    type('line-0-quantity', '2,000');
    type('line-0-price', '1800,5');
    type('line-0-discount', '7,5');
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        lines: [
          expect.objectContaining({
            quantity: '2.000',
            unitPriceNet: '1800.5',
            discountRate: '7.5',
          }),
        ],
      }),
    );
  });

  it('gives lines whose discount nobody typed the discount of the customer chosen', async () => {
    invoice.set(draft);
    await open('i1');
    q('line-add')!.click();
    await settle();
    type('line-1-discount', '12');
    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    expect((q('line-0-discount') as HTMLInputElement).value).toBe('5');
    expect((q('line-1-discount') as HTMLInputElement).value).toBe('12');
  });

  it('keeps a discount saved on a line when the draft goes to another customer, and replaces the one its customer gave', async () => {
    const line = draft.lines[0]!;
    invoice.set({
      ...draft,
      customerId: 'k2',
      lines: [
        { ...line, discountRate: '15.000' },
        { ...line, discountRate: '5.000' },
        { ...line, discountRate: null },
      ],
    });
    await open('i1');
    q('line-add')!.click();
    await settle();
    const discounts = () =>
      [0, 1, 2, 3].map((index) => (q(`line-${index}-discount`) as HTMLInputElement).value);
    expect(discounts()).toEqual(['15', '5', '', '5']);

    await pick('invoice-customer', 'CLI-1 · Carthage');

    expect(discounts()).toEqual(['15', '', '', '']);
  });

  it('discounts a line by an amount, which the customer’s rate never replaces, and no more than the line', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    await pick('invoice-customer', 'CLI-1 · Carthage');
    await pick('line-0-product', 'ART-1 · Conception');
    expect(q('line-0-discount-kind')?.textContent?.trim()).toBe('%');
    const label = (): string | undefined =>
      q('line-0-discount')
        ?.closest('mat-form-field')
        ?.querySelector('mat-label')
        ?.textContent?.trim();
    expect(label()).toBe('invoices.lines.discount_in_rate');

    q('line-0-discount-kind')!.focus();
    q('line-0-discount-kind')!.click();
    await settle();
    expect(q('line-0-discount-kind')?.textContent?.trim()).toBe('TND');
    expect((q('line-0-discount') as HTMLInputElement).value).toBe('');
    // The pressed button is replaced, so the field takes the focus back, named by its new unit.
    expect(document.activeElement).toBe(q('line-0-discount'));
    expect(label()).toBe('invoices.lines.discount_in_amount');
    type('line-0-discount', '1800,001');
    (q('line-0-discount') as HTMLInputElement).dispatchEvent(new Event('blur'));
    await settle();
    expect(q('line-0-discount-error')?.textContent).toContain(
      'invoices.lines.errors.discount_above_line',
    );
    expect(q('line-0-discount')?.getAttribute('aria-describedby')?.split(' ')).toContain(
      q('line-0-discount-error')!.id,
    );
    q('line-0-description')!.focus();
    q('document-action-save')!.click();
    await settle();
    expect(facade.create).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(q('line-0-discount'));
    expect(q('line-0-discount')?.getAttribute('aria-invalid')).toBe('true');

    type('line-0-discount', '250,5');
    await settle();
    expect(q('line-0-discount-error')).toBeNull();
    // A customer discounting by 5 % gives the line, which no rate discounts any more, nothing more.
    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    expect((q('line-0-discount') as HTMLInputElement).value).toBe('250,5');
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        lines: [expect.objectContaining({ discountRate: null, discountAmount: '250.5' })],
      }),
    );
  });

  it('takes a line’s discount per unit where the company types it so, and sends the whole line’s', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    optionsShown.set({ ...options, lineDiscountAmountEntry: 'per_unit' });
    await open(undefined);
    await pick('invoice-customer', 'CLI-1 · Carthage');
    await pick('line-0-product', 'ART-1 · Conception');
    type('line-0-quantity', '4');
    q('line-0-discount-kind')!.click();
    await settle();
    const label = (): string | undefined =>
      q('line-0-discount')
        ?.closest('mat-form-field')
        ?.querySelector('mat-label')
        ?.textContent?.trim();
    expect(label()).toBe('invoices.lines.discount_in_unit_amount');
    expect(q('line-0-discount-line')).toBeNull();

    type('line-0-discount', '1,5');
    await settle();
    // What the line takes off is said under what each unit does, as it is stored and printed.
    expect(q('line-0-discount-line')?.textContent).toContain('invoices.lines.discount_on_line');
    expect(q('line-0-discount-line')?.querySelector('bdi')?.textContent).toMatch(/6[.,]000\s+TND/);
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        lines: [expect.objectContaining({ discountRate: null, discountAmount: '6.000' })],
      }),
    );
  });

  it('says under a line what is on hand where the invoice is made, and when it would leave too few', async () => {
    modulesOn.add('inventory');
    granted.add('stock.read');
    inventory.onHand.mockResolvedValue([{ productId: 'p1', unitId: 'u1', onHand: '5.000' }]);
    await open(undefined);
    expect(q('line-0-stock')).toBeNull();
    await pick('line-0-product', 'ART-1 · Conception');
    await settle();

    expect(inventory.onHand).toHaveBeenLastCalledWith('c1', 'e1', ['p1']);
    expect(q('line-0-stock')?.textContent).toContain('invoices.lines.stock_left');
    expect(q('line-0-stock')?.classList).not.toContain('text-error');
    type('line-0-quantity', '7');
    await settle();
    expect(q('line-0-stock')?.classList).toContain('text-error');
    // Typing a quantity asks nothing more: what is on hand did not move.
    expect(inventory.onHand).toHaveBeenCalledTimes(1);

    // Anyone recording stock moves it: the line reads it again rather than say what was taken since.
    inventory.onHand.mockResolvedValue([{ productId: 'p1', unitId: 'u1', onHand: '9.000' }]);
    await announceSaved('stock', 'm1');
    await settle();
    expect(inventory.onHand).toHaveBeenCalledTimes(2);
    expect(q('line-0-stock')?.classList).not.toContain('text-error');
  });

  it('says nothing of stock on a credit note, which takes no goods out', async () => {
    modulesOn.add('inventory');
    granted.add('stock.read');
    inventory.onHand.mockResolvedValue([{ productId: 'p1', unitId: 'u1', onHand: '5.000' }]);
    invoice.set({ ...draft, type: 'credit_note', correctsInvoiceId: 'i0' });
    await open('i1');
    await settle();

    expect(inventory.onHand).not.toHaveBeenCalled();
    expect(q('line-0-stock')).toBeNull();
  });

  it('says nothing of stock on a deposit invoice, which names a product without handing it over', async () => {
    modulesOn.add('inventory');
    granted.add('stock.read');
    inventory.onHand.mockResolvedValue([{ productId: 'p1', unitId: 'u1', onHand: '0.000' }]);
    invoice.set({ ...draft, deposit: true, quoteId: 'q1' });
    await open('i1');
    await settle();

    expect(inventory.onHand).not.toHaveBeenCalled();
    expect(q('line-0-stock')).toBeNull();
  });

  // The other half of the cases above, a page of its own: two pages in one case outran five seconds under load.
  it('says the stock under the line of the same draft as an invoice', async () => {
    modulesOn.add('inventory');
    granted.add('stock.read');
    inventory.onHand.mockResolvedValue([{ productId: 'p1', unitId: 'u1', onHand: '5.000' }]);
    invoice.set(draft);
    await open('i1');
    await settle();
    expect(q('line-0-stock')).not.toBeNull();
  });

  const goneLine = {
    ...draft.lines[0],
    leftWithLineId: 'l0',
    alreadyOut: true,
    alreadyOutQuantity: '1.000',
    leftWithInvoice: { invoiceId: 'i0', number: 'FAC-2026-00001' },
  };

  it('says which line’s goods are already out, and lets it be taken off', async () => {
    invoice.set({ ...draft, lines: [goneLine, draft.lines[0]] });
    await open('i1');
    await settle();

    const box = () => q('line-0-already-out')?.querySelector('input') as HTMLInputElement;
    expect(box().checked).toBe(true);
    expect(box().getAttribute('aria-describedby')).toBe('line-0-already-out-hint');
    expect(text('line-0-already-out-hint')).toContain('invoices.lines.already_out_whole');
    expect(q('line-1-already-out')).toBeNull();

    box().click();
    await settle();
    expect(text('line-0-already-out-hint')).toContain('invoices.lines.already_out_again');
  });

  it('says on an issued invoice which goods were already out', async () => {
    invoice.set({ ...issued, lines: [goneLine] });
    await open('i1');
    await settle();
    expect(text('invoice-lines-issued')).toContain('invoices.lines.already_out_whole');
  });

  const creditedLine = {
    ...draft.lines[0]!,
    discountAmount: '50.000',
    creditedLineId: 'l0',
    givesDiscountBack: true,
  };

  it('shows the share a credit line gives back of its invoice line’s discount, which nobody types', async () => {
    invoice.set({ ...draft, type: 'credit_note', correctsInvoiceId: 'i0', lines: [creditedLine] });
    await open('i1');
    await settle();

    expect((q('line-0-discount') as HTMLInputElement).readOnly).toBe(true);
    expect((q('line-0-discount-kind') as HTMLButtonElement).disabled).toBe(true);
    expect(q('line-0-discount-share')).not.toBeNull();
    expect(q('field-discountAmount')).toBeNull();
  });

  it('discounts a credit line of its own, naming no invoice line, as any line is', async () => {
    invoice.set({
      ...draft,
      type: 'credit_note',
      correctsInvoiceId: 'i0',
      lines: [{ ...creditedLine, creditedLineId: null, givesDiscountBack: false }],
    });
    await open('i1');
    await settle();
    expect((q('line-0-discount') as HTMLInputElement).readOnly).toBe(false);
    expect(q('line-0-discount-share')).toBeNull();
  });

  // Only a discount given as an amount comes back in shares: one sold at a rate was emptied and locked by the switch,
  // and credited at its full price.
  it('lets the discount of a credited line sold at a rate be typed as an amount, and back', async () => {
    const atRate = { ...creditedLine, discountRate: '10.000', discountAmount: null };
    invoice.set({
      ...draft,
      type: 'credit_note',
      correctsInvoiceId: 'i0',
      lines: [{ ...atRate, givesDiscountBack: false }],
    });
    await open('i1');
    await settle();

    q('line-0-discount-kind')!.click();
    await settle();

    expect((q('line-0-discount') as HTMLInputElement).readOnly).toBe(false);
    expect(q('line-0-discount-share')).toBeNull();
    expect((q('line-0-discount-kind') as HTMLButtonElement).disabled).toBe(false);
  });

  it('says nothing of stock to somebody who may not read it', async () => {
    modulesOn.add('inventory');
    inventory.onHand.mockResolvedValue([{ productId: 'p1', unitId: 'u1', onHand: '5.000' }]);
    await open(undefined);
    await pick('line-0-product', 'ART-1 · Conception');
    await settle();

    expect(inventory.onHand).not.toHaveBeenCalled();
    expect(q('line-0-stock')).toBeNull();
  });

  // The draft names its customer by id: the picker and the question before the number follow the name they go by today.
  it('names a draft’s customer anew in its picker and its question once they are renamed elsewhere', async () => {
    facade.nextNumber.mockResolvedValue('N-1');
    invoice.set(draft);
    await open('i1');
    facade.loadInvoice.mockImplementation(async () =>
      invoice.set({ ...draft, customerName: 'Carthage Groupe' }),
    );
    facade.readCustomers.mockResolvedValueOnce([{ ...customers[0]!, name: 'Carthage Groupe' }]);

    await announceSaved('customer', 'k1');
    await settle();

    expect((q('invoice-customer') as HTMLInputElement).value).toBe('CLI-1 · Carthage Groupe');
    q('document-action-issue')!.click();
    await asked();
    expect(over('confirm-message')?.textContent).toContain('Carthage Groupe');
  });

  it.each(['setting', 'customer'])(
    'keeps the customer just named and what is typed when a %s changes elsewhere',
    async (kind) => {
      invoice.set(draft);
      await open('i1');
      type('line-0-quantity', '7');
      await pick('invoice-customer', 'CLI-2 · Méditerranée');
      facade.loadInvoice.mockImplementation(async () => invoice.set({ ...draft }));

      await announceSaved(kind, 'k9');
      await settle();

      expect((q('invoice-customer') as HTMLInputElement).value).toBe('CLI-2 · Méditerranée');
      expect((q('line-0-quantity') as HTMLInputElement).value).toBe('7');
    },
  );

  // What a document offers is read beside it: a tax added on the fiscal page was offered only after a reload, and never
  // on a document not saved yet.
  it.each([
    ['unit', 'i1'],
    ['tax_component', 'i1'],
    ['establishment', 'i1'],
    ['tax_component', null],
  ])(
    'offers what the company offers today once a %s changes elsewhere, keeping what is typed (%s)',
    async (kind, id) => {
      invoice.set(id === null ? null : draft);
      await open(id ?? undefined);
      type('line-0-quantity', '7');
      await settle();
      facade.loadInvoice.mockImplementation(async () =>
        optionsShown.set({
          ...options,
          taxes: [...options.taxes, { ...options.taxes[0]!, id: 't7', code: 'TVA7' }],
        }),
      );
      const reads = facade.loadInvoice.mock.calls.length;

      await announceSaved(kind, 'x1');
      await settle();

      expect(facade.loadInvoice.mock.calls.slice(reads)).toEqual([['c1', id]]);
      expect((q('line-0-quantity') as HTMLInputElement).value).toBe('7');
      expect(await offered('line-0-taxes')).toContain('line-0-tax-TVA7');
    },
  );

  // What the invoice's answer reads beside it is read again quietly: a tax untaken and not saved yet stays so.
  it.each(['setting', 'customer'])(
    'keeps a document tax being changed when a %s changes elsewhere',
    async (kind) => {
      invoice.set(draft);
      await open('i1');
      await settle();
      expect(chosen('document-taxes')).toContain('Timbre fiscal');
      q('document-taxes')!.click();
      await settle();
      document.body.querySelector<HTMLElement>('[data-testid="document-tax-TIMBRE"]')!.click();
      await settle();
      expect(chosen('document-taxes')).not.toContain('Timbre fiscal');
      facade.loadInvoice.mockImplementation(async () => invoice.set({ ...draft }));

      await announceSaved(kind, 'k1');
      await settle();

      expect(chosen('document-taxes')).not.toContain('Timbre fiscal');
    },
  );

  it('keeps the document taxes a draft names, and resets them when its customer changes', async () => {
    invoice.set({ ...draft, documentTaxComponentIds: [] });
    await open('i1');
    expect(chosen('document-taxes')).not.toContain('Timbre fiscal');

    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    expect(chosen('document-taxes')).toEqual(
      expect.arrayContaining(['Timbre fiscal', 'Retenue à la source 1 %']),
    );
  });

  /** The picked row carries the regime, and nothing else does: no list is held to look one up in. */
  it('stops offering a line tax and a document charge once a customer whose regime refuses them is named', async () => {
    await open(undefined);
    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    expect(await offered('line-0-taxes')).toContain('line-0-tax-TVA19');
    expect(await offered('document-taxes')).toContain('document-tax-TIMBRE');

    await pick('invoice-customer', 'CLI-3 · Ambassade');

    expect(await offered('line-0-taxes')).not.toContain('line-0-tax-TVA19');
    expect(await offered('document-taxes')).not.toContain('document-tax-TIMBRE');
  });

  describe('with a unit and taxes switched off since its lines were written', () => {
    beforeEach(() => {
      const [vat, stamp, withholding] = options.taxes;
      optionsShown.set({
        ...options,
        units: [{ id: 'u2', code: 'HUR', name: 'Heure', decimals: 2 }],
        retiredUnits: options.units,
        taxes: [{ ...vat!, id: 't2', code: 'TVA7', name: 'TVA 7 %', rate: '7' }, withholding!],
        retiredTaxes: [vat!, stamp!],
      });
    });

    it('names them on the issued lines and in the totals', async () => {
      invoice.set(issued);
      await open('i1');

      expect(text('invoice-lines-issued')).toContain('Unité');
      expect(text('invoice-lines-issued')).toContain('TVA 19 %');
      expect(text('invoice-totals')).toContain('TVA 19 % · base 1 800,000');
    });

    it('keeps them on the draft that holds them, there to be taken off, and offers them to no other line', async () => {
      invoice.set(draft);
      await open('i1');
      await settle();
      expect(text('line-0-unit')).toContain('Unité');
      expect(chosen('line-0-taxes')).toEqual(['TVA 19 %']);
      expect(chosen('document-taxes')).toEqual(['Timbre fiscal']);

      q('line-0-taxes')!.click();
      await settle();
      document.body.querySelector<HTMLElement>('[data-testid="line-0-tax-TVA7"]')!.click();
      await settle();
      expect(chosen('line-0-taxes')).toEqual(['TVA 7 %', 'TVA 19 %']);

      q('line-add')!.click();
      await settle();
      expect(text('line-1-unit')).toContain('Heure');
      expect(await offered('line-1-taxes')).toEqual(['line-1-tax-TVA7']);
    });
  });

  it('shows a draft’s totals as the API works them out, withholding and net payable included', async () => {
    invoice.set(draft);
    await open('i1');
    const totals = text('invoice-totals');
    // Each tax by the name the company gave it, its code left to the tax settings (audit 2026-10-06, V-31).
    expect(totals).toContain('TVA 19 % · base 1 800,000');
    expect(totals).toContain('342,000');
    expect(totals).toContain('Timbre fiscal');
    expect(totals).toContain('2 143,000');
    expect(totals).toContain('Retenue à la source 1 %');
    expect(totals).not.toMatch(/TVA19|TIMBRE|RS1/);
    expect(totals).toMatch(/[−-]21,430/);
    expect(text('invoice-net-due')).toContain('2 121,570');
    expect(text('line-0-net')).toContain('1 800,000');
  });

  it('names a tax by its code and rate when the company no longer has it at that rate', async () => {
    invoice.set({
      ...draft,
      taxes: [{ code: 'TVA19', rate: '18.000', base: '1800.000', amount: '324.000' }],
    });
    await open('i1');

    expect(text('invoice-totals')).toContain('TVA19 18 % · base 1 800,000');
  });

  it('shows an issued invoice’s net payable after its withholding, so the figures add up', async () => {
    invoice.set(issued);
    await open('i1');

    // 2 143,000 less the 21,430 withheld: 1 000,000 paid and 1 121,570 left make exactly that.
    expect(text('invoice-net-due')).toContain('2 121,570');
    expect(text('invoice-due')).toContain('1 000,000');
    expect(text('invoice-due')).toContain('sur 2 121,570');
  });

  it('lays what is due and the totals in the summary track, before the invoice itself', async () => {
    invoice.set(issued);
    await open('i1');

    // Design proposal § 5: the figures stand in the summary track, read before the main one, which holds the rest.
    const summary = q('invoice-due')?.closest('.twes-record-summary');
    expect(summary).not.toBeNull();
    expect(q('invoice-totals')?.closest('.twes-record-summary')).toBe(summary);
    const main = q('invoice-view')?.closest('.twes-record-main');
    expect(main).not.toBeNull();
    expect(main?.closest('.twes-record-summary')).toBeNull();
    expect(summary!.compareDocumentPosition(main!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  // Audit 2026-10-06, C-12: the API counts « net à payer »; the screen shows its figure and never redoes the sum.
  it('shows the net payable the API counted, not a sum of its own', async () => {
    invoice.set({ ...issued, netToPay: '2121.000' });
    await open('i1');

    expect(text('invoice-net-due')).toContain('2 121,000');
    expect(text('invoice-due')).toContain('sur 2 121,000');
  });

  it('issues exactly what is on screen, once the consequence is confirmed', async () => {
    invoice.set(draft);
    await open('i1');
    // What is typed is saved before the question, and the API answers what it kept.
    facade.revise.mockImplementation(() => {
      const saved = { ...draft, lines: [{ ...draft.lines[0], quantity: '3.000' }] };
      invoice.set(saved);
      return Promise.resolve(saved);
    });
    type('line-0-quantity', '3');
    q('document-action-issue')!.click();
    await asked();
    // Issuing numbers a fiscal document for good, so neither a click nor the bare key E does it unasked (EFF-01).
    expect(facade.reviseAndIssue).not.toHaveBeenCalled();
    await vi.waitFor(() => expect(over('confirm-run')).not.toBeNull());
    over('confirm-run')!.click();
    await settle();
    expect(facade.reviseAndIssue).toHaveBeenCalledWith(
      'c1',
      'i1',
      expect.objectContaining({
        documentTaxComponentIds: ['s1'],
        lines: [expect.objectContaining({ quantity: expect.stringMatching(/^3(\.0+)?$/) })],
      }),
      1,
      expect.any(Function),
    );
    // What was confirmed as corrigeable is said so once done (docs/SPEC.md § 7, 2026-09-25 22:17).
    await vi.waitFor(() => expect(effectToasts()).toEqual(['invoices.issued:corrigeable']));
    // Which invoice left, for whom and for how much, the name as the invoice recorded it.
    expect(effectsSaid()).toEqual([
      {
        key: 'invoices.issued',
        params: {
          number: 'FAC-2026-00045',
          party: 'Carthage SA',
          total: TestBed.inject(FormatFacade).amount('2143.000', 3),
          currency: 'TND',
        },
      },
    ]);
  });

  it('says before issuing the number the draft will carry, its total and who it is for', async () => {
    facade.nextNumber.mockResolvedValue({
      number: 'FAC-2026-00143',
      operationCategory: null,
      taxesWithoutExemption: [],
    });
    invoice.set(draft);
    await open('i1');

    expect(facade.nextNumber).toHaveBeenCalledWith('c1', 'i1');
    q('document-action-issue')!.click();
    await asked();

    const message = over('confirm-message')?.textContent ?? '';
    expect(message).toContain('N° FAC-2026-00143');
    expect(message).toContain('Carthage');
    expect(message).toMatch(/2\s?143/);
  });

  it('says before issuing a credit note the number it will carry, its amount and whom it credits', async () => {
    facade.nextNumber.mockResolvedValue({
      number: 'AV-2026-00007',
      operationCategory: null,
      taxesWithoutExemption: [],
    });
    invoice.set({ ...draft, type: 'credit_note', correctsInvoiceId: 'i0' });
    await open('i1');

    q('document-action-issue')!.click();
    await asked();

    const message = over('confirm-message')?.textContent ?? '';
    expect(message).toContain('Avoir N° AV-2026-00007');
    expect(message).toContain('Carthage');
    expect(message).toMatch(/2\s?143/);
  });

  // One page a case: three pages in one case outran Vitest's five seconds under a gate's load.
  it.each([
    {
      on: 'the operations the API works out',
      typed: undefined,
      answered: 'both',
      says: 'N° FAC-2026-00143 · biens et services',
    },
    // A choice made in the form and not yet saved is what issuing will send, so it is what the question says.
    {
      on: 'the choice typed first',
      typed: 'services',
      answered: 'both',
      says: 'N° FAC-2026-00143 · services',
    },
    { on: 'that one is needed', typed: undefined, answered: null, says: 'nature à choisir' },
  ] as const)(
    'says before issuing a French invoice what its operations will be: $on',
    async ({ typed, answered, says }) => {
      optionsShown.set({ ...options, operationCategory: true });
      facade.nextNumber.mockResolvedValue({
        number: 'FAC-2026-00143',
        operationCategory: answered,
        taxesWithoutExemption: [],
      });
      invoice.set(typed === undefined ? draft : { ...draft, operationCategory: typed });
      await open('i1');
      q('document-action-issue')!.click();
      await asked();
      expect(over('confirm-message')?.textContent).toContain(says);
      over('confirm-keep')!.click();
      await settle();
    },
  );

  // Said, never refused: the law asks the reference, and whether to issue without it is the person's.
  it('names before issuing the taxes at 0 % that say no exemption, of the draft just saved, and issues all the same', async () => {
    const preview = { number: 'FAC-2026-00143', operationCategory: null };
    facade.nextNumber.mockResolvedValue({ ...preview, taxesWithoutExemption: [] });
    invoice.set(draft);
    await open('i1');
    facade.revise.mockImplementation(() => {
      const saved = { ...draft, total: '296.120' };
      invoice.set(saved);
      return Promise.resolve(saved);
    });
    // The answer about the draft just saved comes late: the question waits for it.
    let answer: () => void = () => undefined;
    facade.nextNumber.mockImplementation(
      () =>
        new Promise((resolve) => {
          answer = () => resolve({ ...preview, taxesWithoutExemption: ['TVA 0 %'] });
        }),
    );
    type('line-0-quantity', '3');
    await settle();
    q('document-action-issue')!.click();
    await vi.waitFor(() => expect(facade.nextNumber).toHaveBeenCalledTimes(2));
    expect(over('confirm-message')).toBeNull();
    answer();
    await vi.waitFor(() =>
      expect(over('confirm-warning')?.textContent).toContain('sans mention : TVA 0 %'),
    );

    over('confirm-run')!.click();
    await settle();
    expect(facade.reviseAndIssue).toHaveBeenCalledTimes(1);
  });

  // The question quotes what will be issued, never the draft as last saved: issuing numbers it for good.
  it('saves what is typed before asking, so the question quotes the total and customer that will be issued', async () => {
    facade.nextNumber.mockResolvedValue({
      number: 'FAC-2026-00143',
      operationCategory: null,
      taxesWithoutExemption: [],
    });
    invoice.set(draft);
    await open('i1');
    facade.revise.mockImplementation(() => {
      const saved = { ...draft, total: '296.120', customerName: 'Djerba Hôtels' };
      invoice.set(saved);
      return Promise.resolve(saved);
    });
    type('line-0-quantity', '3');
    await settle();

    q('document-action-issue')!.click();
    await asked();
    await vi.waitFor(() => expect(over('confirm-message')?.textContent).toContain('296,120'));

    expect(facade.revise).toHaveBeenCalledTimes(1);
    expect(over('confirm-message')?.textContent).toContain('Djerba Hôtels');
    over('confirm-keep')!.click();
    await settle();
    expect(facade.reviseAndIssue).not.toHaveBeenCalled();
  });

  it('asks straight away, saving nothing, when nothing typed is unsaved', async () => {
    facade.nextNumber.mockResolvedValue({
      number: 'FAC-2026-00143',
      operationCategory: null,
      taxesWithoutExemption: [],
    });
    invoice.set(draft);
    await open('i1');
    q('document-action-issue')!.click();
    await asked();
    await vi.waitFor(() => expect(over('confirm-message')).not.toBeNull());
    expect(facade.revise).not.toHaveBeenCalled();
    over('confirm-keep')!.click();
    await settle();
  });

  it('asks nothing when saving what is typed is refused', async () => {
    facade.nextNumber.mockResolvedValue({
      number: 'FAC-2026-00143',
      operationCategory: null,
      taxesWithoutExemption: [],
    });
    invoice.set(draft);
    await open('i1');
    facade.revise.mockResolvedValue(null);
    type('line-0-quantity', '3');
    await settle();
    q('document-action-issue')!.click();
    await asked();
    await vi.waitFor(() => expect(facade.revise).toHaveBeenCalledTimes(1));
    await settle();
    expect(over('confirm-message')).toBeNull();
    expect(facade.reviseAndIssue).not.toHaveBeenCalled();
  });

  it('asks where the money already paid goes when a credit note is refused for it, and issues with the answer', async () => {
    // The save before the refused issue was kept: the second asks on the version it gave.
    facade.reviseAndIssue.mockImplementationOnce(
      (_c: string, _i: string, _input: unknown, _v: number, revised: () => void) => {
        invoice.set({ ...draft, version: 2 });
        revised();
        error.set('excess_to');
        return Promise.resolve(null);
      },
    );
    facade.reviseAndIssue.mockResolvedValue(issued);
    invoice.set(draft);
    await open('i1');
    q('document-action-issue')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();

    await vi.waitFor(() => expect(over('credit-excess-title')).not.toBeNull());
    await settle();
    expect(over('dialog-subject')?.textContent).toContain('Carthage');
    const refund = over('credit-excess-refund')!.querySelector('input')!;
    refund.checked = true;
    refund.dispatchEvent(new Event('change', { bubbles: true }));
    await settle();
    over('credit-excess-issue')!.click();
    await settle();

    expect(facade.reviseAndIssue).toHaveBeenCalledTimes(2);
    expect(facade.reviseAndIssue).toHaveBeenLastCalledWith(
      'c1',
      'i1',
      expect.anything(),
      2,
      expect.any(Function),
      'refund',
    );
    error.set(null);
  });

  it('issues an invoice once a sale beyond the stock is confirmed, and not before', async () => {
    const short: FieldRefusal = {
      field: 'lines[0].quantity',
      reason: 'stock_short_to_confirm',
      params: { name: 'Vis', wanted: '3', on_hand: '1' },
    };
    facade.reviseAndIssue.mockImplementationOnce(() => {
      error.set('invalid');
      refusals.set([short]);
      return Promise.resolve(null);
    });
    shortSales.confirmed.mockResolvedValueOnce(true);
    invoice.set(draft);
    await open('i1');
    q('document-action-issue')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();

    await vi.waitFor(() => expect(facade.reviseAndIssue).toHaveBeenCalledTimes(2));
    expect(shortSales.confirmed).toHaveBeenCalledWith([short]);
    expect(facade.reviseAndIssue).toHaveBeenLastCalledWith(
      'c1',
      'i1',
      expect.anything(),
      expect.anything(),
      expect.any(Function),
      undefined,
      true,
    );
    await vi.waitFor(() => expect(effectToasts()).toEqual(['invoices.issued:corrigeable']));
    error.set(null);
  });

  it('asks once about a sale beyond the stock when issuing is pressed again meanwhile', async () => {
    // The question's words are fetched the first time, and nothing marks the page busy until it opens.
    let answer: (confirmed: boolean) => void = () => undefined;
    shortSales.confirmed.mockReturnValue(new Promise((resolve) => (answer = resolve)));
    facade.reviseAndIssue.mockResolvedValueOnce(null);
    invoice.set(draft);
    await open('i1');
    for (let press = 0; press < 2; press++) {
      q('document-action-issue')!.click();
      await asked();
      over('confirm-run')!.click();
      await settle();
    }
    expect(shortSales.confirmed).toHaveBeenCalledOnce();
    expect(facade.reviseAndIssue).toHaveBeenCalledOnce();

    answer(true);
    await vi.waitFor(() => expect(effectToasts()).toEqual(['invoices.issued:corrigeable']));
    expect(facade.reviseAndIssue).toHaveBeenCalledTimes(2);
  });

  it('issues nothing when a sale beyond the stock is not confirmed, and says it on its line', async () => {
    facade.reviseAndIssue.mockImplementationOnce(() => {
      error.set('invalid');
      refusals.set([
        {
          field: 'lines[0].quantity',
          reason: 'stock_short',
          params: { name: 'Vis', wanted: '3', on_hand: '1' },
        },
      ]);
      return Promise.resolve(null);
    });
    invoice.set(draft);
    await open('i1');
    q('document-action-issue')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(q('line-0-quantity-error')?.textContent).toContain(
        'Vis : il en faut 3, le stock en compte 1.',
      ),
    );
    expect(facade.reviseAndIssue).toHaveBeenCalledTimes(1);
    expect(effectToasts()).toEqual([]);
    error.set(null);
  });

  it('issues on the version a sale beyond the stock was asked about, so a save made meanwhile is not written over', async () => {
    facade.reviseAndIssue.mockImplementationOnce(
      (_c: string, _i: string, _input: unknown, _v: number, revised: () => void) => {
        invoice.set({ ...draft, version: 2 });
        revised();
        error.set('invalid');
        return Promise.resolve(null);
      },
    );
    shortSales.confirmed.mockImplementationOnce(async () => {
      facade.loadInvoice.mockImplementationOnce(async () => {
        invoice.set({ ...draft, customerReference: 'BC-9', version: 3 });
      });
      await announceSaved('invoice', 'i1');
      return true;
    });
    invoice.set(draft);
    await open('i1');
    q('document-action-issue')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();

    await vi.waitFor(() => expect(facade.reviseAndIssue).toHaveBeenCalledTimes(2));
    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-9');
    expect(facade.reviseAndIssue.mock.lastCall?.[3]).toBe(2);
    error.set(null);
  });

  it('issues on the version the money already paid was asked about, so a save made meanwhile is not written over', async () => {
    facade.reviseAndIssue.mockImplementationOnce(
      (_c: string, _i: string, _input: unknown, _v: number, revised: () => void) => {
        invoice.set({ ...draft, version: 2 });
        revised();
        error.set('excess_to');
        return Promise.resolve(null);
      },
    );
    invoice.set(draft);
    await open('i1');
    q('document-action-issue')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();
    await vi.waitFor(() => expect(over('credit-excess-title')).not.toBeNull());
    facade.loadInvoice.mockImplementationOnce(async () => {
      invoice.set({ ...draft, customerReference: 'BC-9', version: 3 });
    });
    await announceSaved('invoice', 'i1');
    await settle();
    const refund = over('credit-excess-refund')!.querySelector('input')!;
    refund.checked = true;
    refund.dispatchEvent(new Event('change', { bubbles: true }));
    await settle();
    over('credit-excess-issue')!.click();
    await settle();

    expect(facade.reviseAndIssue).toHaveBeenCalledTimes(2);
    expect(facade.reviseAndIssue.mock.lastCall?.[3]).toBe(2);
    error.set(null);
  });

  it('leaves the credit note a draft when no destination is chosen', async () => {
    facade.reviseAndIssue.mockImplementationOnce(() => {
      error.set('excess_to');
      return Promise.resolve(null);
    });
    invoice.set(draft);
    await open('i1');
    q('document-action-issue')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();
    await vi.waitFor(() => expect(over('credit-excess-title')).not.toBeNull());
    over('credit-excess-keep')!.click();
    await settle();

    expect(facade.reviseAndIssue).toHaveBeenCalledTimes(1);
    error.set(null);
  });

  // docs/SPEC.md § 7, 2026-09-26, row 139: what was just done offers its next step, to whoever may take it.
  it('offers to record a payment once an invoice is issued with money owed, and opens it', async () => {
    facade.reviseAndIssue.mockImplementation(() => {
      invoice.set(issued);
      return Promise.resolve(issued);
    });
    invoice.set(draft);
    await open('i1');
    q('document-action-issue')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();
    await vi.waitFor(() => expect(offeredNext()?.key).toBe('invoices.suggest.record_payment'));

    offeredNext()!.run();
    await settle();
    await vi.waitFor(() => expect(over('payment-dialog-title')).not.toBeNull());
  });

  // The toast stays up some seconds, long enough to go back to another invoice.
  it('asks for the payment of the invoice the toast named once another one is open', async () => {
    const pay = vi.spyOn(TestBed.inject(InvoiceActions), 'pay').mockResolvedValue(undefined);
    facade.reviseAndIssue.mockImplementation(() => {
      invoice.set(issued);
      return Promise.resolve(issued);
    });
    invoice.set(draft);
    await open('i1');
    q('document-action-issue')!.click();
    await asked();
    over('confirm-run')!.click();
    await vi.waitFor(() => expect(offeredNext()?.key).toBe('invoices.suggest.record_payment'));
    const next = offeredNext()!;

    invoice.set({ ...issued, id: 'i2' });
    fixture.componentRef.setInput('invoiceId', 'i2');
    await settle();
    next.run();

    await vi.waitFor(() => expect(pay).toHaveBeenCalledTimes(1));
    expect(pay.mock.calls[0]?.[0].id).toBe('i1');
  });

  // docs/SPEC.md § 7, 2026-09-26: the sheet's « Encaisser » opens the record with its payment asked, once.
  it('asks for the payment its address names once the document is read, then forgets the address', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    invoice.set(issued);
    fixture = TestBed.createComponent(InvoicePage);
    fixture.componentRef.setInput('invoiceId', 'i1');
    fixture.componentRef.setInput('pay', '1');
    await settle();
    await vi.waitFor(() => expect(over('payment-dialog-title')).not.toBeNull());
    // The dialog covers the page on a phone, and opens from the list too: it says which invoice is paid.
    expect(over('dialog-subject')?.textContent).toContain('FAC-2026-00045');
    expect(over('dialog-subject')?.textContent).toContain('Carthage SA');
    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({ queryParams: { pay: null } }),
    );
  });

  it('asks for no payment its address names where the member may not record one', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    granted.delete('payment.write');
    invoice.set(issued);
    fixture = TestBed.createComponent(InvoicePage);
    fixture.componentRef.setInput('invoiceId', 'i1');
    fixture.componentRef.setInput('pay', '1');
    await settle();
    await Promise.resolve();
    fixture.detectChanges();
    expect(over('payment-dialog-title')).toBeNull();
  });

  it('asks for no payment its address names where nothing is owed', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    invoice.set({ ...issued, status: 'paid', amountDue: '0.000' });
    fixture = TestBed.createComponent(InvoicePage);
    fixture.componentRef.setInput('invoiceId', 'i1');
    fixture.componentRef.setInput('pay', '1');
    await settle();
    await Promise.resolve();
    fixture.detectChanges();
    expect(over('payment-dialog-title')).toBeNull();
  });

  it('offers no payment to a member who may not record one', async () => {
    granted.delete('payment.write');
    invoice.set(draft);
    await open('i1');
    q('document-action-issue')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();
    await vi.waitFor(() => expect(effectToasts()).toEqual(['invoices.issued:corrigeable']));
    expect(offeredNext()).toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-24 22:51: E runs the state's next step, Émettre on a draft and Encaisser once issued.
  it('gives E the next step of its state: issuing a draft, then recording a payment', async () => {
    invoice.set(draft);
    await open('i1');
    const screen = TestBed.inject(ScreenActions);
    expect(screen.next()?.id).toBe('issue');
    // E is the shell's now, not the screen's: issuing keeps no key of its own.
    expect(screen.actions().find((each) => each.id === 'issue')?.shortcut).toBeUndefined();

    invoice.set(issued);
    await settle();
    expect(screen.next()?.id).toBe('record-payment');
    expect(screen.forKey('p')?.id).toBe('record-payment');
    // Named as the sheet over the list names it (audit 2026-10-06 V-4 c): one action, one word.
    expect(screen.next()?.label).toBe('invoices.payments.collect');
  });

  it('titles a deposit as one, and leads back to the quote it was drawn from for whoever reads quotes', async () => {
    invoice.set({ ...draft, deposit: true, quoteId: 'q1' });
    await open('i1');

    expect(q('invoice-title')?.textContent).toContain('invoices.deposit_draft_title');
    expect(q('invoice-deposit')?.textContent).toContain('invoices.types.deposit');
    expect(q('invoice-quote')).toBeNull();

    granted.add('quote.read');
    modulesOn.add('quotes');
    fixture.destroy();
    await open('i1');
    expect(q('invoice-quote')?.getAttribute('href')).toBe('/quotes/q1');
  });

  it('lists the notes handing over an issued invoice’s goods, what each line has left, and how far it is delivered', async () => {
    granted.add('delivery_note.read');
    modulesOn.add('delivery_notes');
    invoice.set({
      ...issued,
      delivery: 'partly',
      deliveredBy: [
        { deliveryNoteId: 'n9', number: 'BL-2026-00009', status: 'delivered' },
        { deliveryNoteId: 'n10', number: null, status: 'draft' },
      ],
      deliveries: [
        {
          lineId: 'l1',
          description: 'Tour CNC',
          quantity: '6.000',
          returned: '1.000',
          onNotes: '3.000',
          delivered: '2.000',
          left: '2.000',
        },
      ],
    });
    await open('i1');

    expect(q('invoice-delivery')?.textContent).toContain('deliveries.statuses.partly');
    expect(q('invoice-delivered-by-0')?.querySelector('a')?.getAttribute('href')).toBe(
      '/delivery-notes/n9',
    );
    expect(q('invoice-delivered-by-0')?.textContent).toContain('BL-2026-00009');
    expect(q('invoice-delivered-by-1')?.textContent).toContain('deliveries.card.draft');
    expect(q('invoice-delivery-line-0')?.textContent).toContain('Tour CNC');

    fixture.destroy();
    invoice.set({ ...issued, deliveredBy: [], delivery: 'none', deliveries: [] });
    await open('i1');
    expect(q('invoice-delivery'), 'nothing handed over yet').toBeNull();
    expect(q('invoice-deliveries')).toBeNull();
  });

  // A note's change is announced under the note, never under the invoice it delivers.
  it('reads an issued invoice again when one of its notes changes, and says how far it is delivered', async () => {
    invoice.set({ ...issued, deliveredBy: [], delivery: 'none', deliveries: [] });
    await open('i1');
    expect(q('invoice-delivery')).toBeNull();
    facade.loadInvoice.mockImplementation(async () => {
      invoice.set({
        ...issued,
        delivery: 'whole',
        deliveredBy: [{ deliveryNoteId: 'n9', number: 'BL-2026-00009', status: 'validated' }],
        deliveries: [],
      });
    });

    facade.loadInvoice.mockClear();
    await announceSaved('delivery_note', 'n9', null, 'delivery_note.validated');
    await settle();

    expect(facade.loadInvoice).toHaveBeenCalledWith('c1', 'i1');
    expect(q('invoice-delivery')?.textContent).toContain('deliveries.statuses.whole');
    expect(noticeToasts()).toEqual([]);
  });

  it('never reads a draft again for a note, which cannot deliver it, and keeps what was typed', async () => {
    invoice.set(draft);
    await open('i1');
    type('field-customerReference', 'BC-9');
    await settle();
    facade.loadInvoice.mockClear();

    await announceSaved('delivery_note', 'n9', null, 'delivery_note.validated');
    await settle();

    expect(facade.loadInvoice).not.toHaveBeenCalled();
    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-9');
  });

  it('leads back to each delivery note its lines were taken from', async () => {
    granted.add('delivery_note.read');
    modulesOn.add('delivery_notes');
    invoice.set({
      ...draft,
      deliveryNotes: [
        { deliveryNoteId: 'n1', number: 'BL-2026-00004' },
        { deliveryNoteId: 'n2', number: null },
      ],
    });
    await open('i1');

    expect(q('invoice-delivery-notes')?.textContent).toContain('invoices.from_delivery_notes');
    expect(q('invoice-delivery-note-n1')?.textContent?.trim()).toBe('BL-2026-00004');
    expect(q('invoice-delivery-note-n1')?.getAttribute('href')).toBe('/delivery-notes/n1');
    expect(q('invoice-delivery-note-n2')?.textContent?.trim()).toBe(
      'invoices.delivery_note_unnumbered',
    );
    expect(q('invoice-delivery-note-n2')?.getAttribute('href')).toBe('/delivery-notes/n2');
  });

  it('names its delivery notes without a link for whoever may not open them', async () => {
    vi.spyOn(TestBed.inject(RouteGates), 'opens').mockImplementation(
      ([page]) => page !== '/delivery-notes',
    );
    invoice.set({
      ...issued,
      deliveryNotes: [{ deliveryNoteId: 'n1', number: 'BL-2026-00004' }],
      deliveredBy: [{ deliveryNoteId: 'n9', number: 'BL-2026-00009', status: 'delivered' }],
    });
    await open('i1');

    expect(q('invoice-delivery-notes')?.textContent).toContain('BL-2026-00004');
    expect(q('invoice-delivery-notes')?.querySelector('a')).toBeNull();
    expect(q('invoice-delivered-by-0')?.textContent).toContain('BL-2026-00009');
    expect(q('invoice-delivered-by-0')?.querySelector('a')).toBeNull();
  });

  it('says nothing of delivery notes when its lines were taken from none', async () => {
    invoice.set({ ...draft, deliveryNotes: [] });
    await open('i1');
    expect(q('invoice-delivery-notes')).toBeNull();
  });

  it('shows a line giving a deposit back as written, never edited, and sends it back as it came', async () => {
    invoice.set({
      ...draft,
      quoteId: 'q1',
      lines: [
        draft.lines[0]!,
        {
          ...draft.lines[0]!,
          productId: null,
          productReference: null,
          productName: null,
          productTracking: null,
          description: 'Acompte déjà facturé : facture F-2026-0003 du 07/10/2026',
          unitPriceNet: '500.0000',
          deductsInvoiceId: 'd1',
          section: null,
          net: '-500.000',
        },
      ],
    });
    await open('i1');

    expect(q('line-1-gives-back')?.textContent).toContain('invoices.lines.gives_back');
    expect(q('line-1-description')?.textContent).toContain('F-2026-0003');
    expect(q('line-1')?.querySelector('input')).toBeNull();
    expect(q('line-0')?.querySelector('input')).not.toBeNull();

    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() => expect(facade.revise).toHaveBeenCalled());
    const sent = facade.revise.mock.calls.at(-1)![2] as {
      lines: { deductsInvoiceId: string | null }[];
    };
    expect(sent.lines.map((line) => line.deductsInvoiceId)).toEqual([null, 'd1']);
  });

  // docs/SPEC.md § 7, audit 2026-10-06 A-16: a line taken from a delivery note keeps its product and its cap.
  it('locks the product of a line taken from a delivery note, shows what the note leaves and refuses more', async () => {
    invoice.set({
      ...draft,
      lines: [
        {
          ...draft.lines[0],
          quantity: '1.250',
          sourceDeliveryNoteLineId: 'dl1',
          sourceLeft: '1.250',
        },
      ],
    });
    await open('i1');

    expect(text('line-0-source-left')).toContain('invoices.lines.source_left');
    const translate = TestBed.inject(TranslateService);
    translate.setTranslation(
      translate.getCurrentLang() ?? 'fr',
      { 'invoices.lines.source_left': 'reste {{left}}' },
      true,
    );
    await settle();
    expect(text('line-0-source-left')).toContain('reste 1,25');
    expect((q('line-0-product') as HTMLInputElement).disabled).toBe(true);
    expect(q('line-0-quantity-error')).toBeNull();

    type('line-0-quantity', '7');
    (q('line-0-quantity') as HTMLInputElement).dispatchEvent(new Event('blur'));
    await settle();
    expect(text('line-0-quantity-error')).toContain('invoices.lines.errors.quantity_above_source');
    expect(q('line-0-source-left')).toBeNull();
    // Wrong by what the line comes from rather than by itself: the save still puts the cursor in it.
    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(q('line-0-quantity'));
    expect(q('line-0-quantity')?.getAttribute('aria-invalid')).toBe('true');

    type('line-0-quantity', '1');
    await settle();
    expect(q('line-0-quantity')?.getAttribute('aria-invalid')).toBe('false');
    expect(q('line-0-quantity-error')).toBeNull();
  });

  /** The next save is refused as made over a version saved since, and the read after it brings that version. */
  function savedSinceBy(call: 'revise' | 'reviseAndIssue'): void {
    facade[call].mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.loadInvoice.mockImplementationOnce(async () =>
      invoice.set({ ...draft, version: 2, customerReference: 'BC-7' }),
    );
  }

  it('after a save refused because the invoice is issued, as its own lost issue left it, reads it again and says so, never a save since', async () => {
    invoice.set(draft);
    await open('i1');
    facade.revise.mockImplementationOnce(async () => {
      error.set('conflict');
      refusals.set([
        { field: '', reason: 'invoice_no_longer_draft', params: { reference: 'FAC-2026-00045' } },
      ]);
      return null;
    });
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.loadInvoice.mockImplementationOnce(async () =>
      invoice.set({ ...issued, status: 'issued', version: 2 }),
    );

    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() => expect(facade.loadInvoice).toHaveBeenCalled());
    await settle();

    expect(error()).toBeNull();
    expect(failureToasts()).toEqual(['import.rejections.invoice_no_longer_draft']);
    expect(failureToasts()).not.toContain('live.saved_since');
    expect(successToasts()).not.toContain('invoices.saved');
    expect(q('document-action-save')).toBeNull();
  });

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    invoice.set(draft);
    await open('i1');
    savedSinceBy('revise');

    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() =>
      expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7'),
    );

    expect(facade.revise).toHaveBeenCalledWith('c1', 'i1', expect.anything(), 1);
    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('3');
    expect(error()).toBeNull();
    expect(failureToasts()).toEqual(['live.saved_since']);
    expect(successToasts()).not.toContain('invoices.saved');

    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).toHaveBeenLastCalledWith(
      'c1',
      'i1',
      expect.objectContaining({ customerReference: 'BC-7' }),
      2,
    );
  });

  it('asks nothing about issuing when saving what is typed meets a version saved since: it merges it first', async () => {
    facade.nextNumber.mockResolvedValue({
      number: 'FAC-2026-00143',
      operationCategory: null,
      taxesWithoutExemption: [],
    });
    invoice.set(draft);
    await open('i1');
    savedSinceBy('revise');
    type('line-0-quantity', '3');
    await settle();

    q('document-action-issue')!.click();
    await asked();
    await vi.waitFor(() =>
      expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7'),
    );

    expect(over('confirm-message')).toBeNull();
    expect(facade.reviseAndIssue).not.toHaveBeenCalled();
    expect(failureToasts()).toEqual(['live.saved_since']);
  });

  it('issues nothing over a version saved since: it merges it and says so', async () => {
    facade.nextNumber.mockResolvedValue({
      number: 'FAC-2026-00143',
      operationCategory: null,
      taxesWithoutExemption: [],
    });
    invoice.set(draft);
    await open('i1');
    savedSinceBy('reviseAndIssue');

    q('document-action-issue')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();
    await vi.waitFor(() =>
      expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7'),
    );

    expect(facade.reviseAndIssue).toHaveBeenCalledWith(
      'c1',
      'i1',
      expect.anything(),
      1,
      expect.any(Function),
    );
    expect(error()).toBeNull();
    expect(failureToasts()).toEqual(['live.saved_since']);
    expect(effectToasts()).toEqual([]);
  });

  it('takes the header and lines another person saved into a quiet draft', async () => {
    invoice.set(draft);
    await open('i1');
    const before = (q('line-0-quantity') as HTMLInputElement).value;
    facade.loadInvoice.mockImplementation(async () => {
      invoice.set({
        ...draft,
        customerReference: 'BC-7',
        lines: [{ ...draft.lines[0], quantity: '2.000' }],
      });
    });

    await announceSaved('invoice', 'i1');
    await settle();

    expect(facade.loadInvoice).toHaveBeenLastCalledWith('c1', 'i1');
    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7');
    expect((q('line-0-quantity') as HTMLInputElement).value).not.toBe(before);
    expect((q('line-0-quantity') as HTMLInputElement).value).toMatch(/^2/);
    expect(q('record-changed')).toBeNull();
  });

  it('keeps lines being edited when another person saved other lines, and offers theirs', async () => {
    invoice.set(draft);
    await open('i1');
    type('line-0-quantity', '3');
    facade.loadInvoice.mockImplementation(async () => {
      invoice.set({
        ...draft,
        customerReference: 'BC-7',
        lines: [{ ...draft.lines[0], quantity: '2.000' }],
      });
    });

    await announceSaved('invoice', 'i1');
    await settle();

    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('3');
    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7');
    expect(q('record-changed')).not.toBeNull();
    q('field-take-theirs-lines')!.click();
    await settle();
    expect((q('line-0-quantity') as HTMLInputElement).value).toMatch(/^2/);
    expect(q('field-conflict-lines')).toBeNull();
  });

  it('counts what is typed on a document, so leaving it asks first (RCH-01)', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    invoice.set(draft);
    await open('i1');
    // A document just opened holds what was saved: leaving it is not a question.
    expect(unsaved.count()).toBe(0);
    type('line-0-quantity', '3');
    await settle();
    expect(unsaved.count()).toBeGreaterThan(0);
    type('line-0-quantity', '1');
    await settle();
    expect(unsaved.count()).toBe(0);
    type('field-customerReference', 'BC-9');
    await settle();
    expect(unsaved.count()).toBeGreaterThan(0);
  });

  // The customer's row is read after the document: reading it is nobody's choice, so a regime set since the lines were
  // written takes nothing off them. A credit note gives back the VAT its invoice charged, whatever the customer is now.
  it('keeps the taxes a saved document charges a customer whose regime now refuses them', async () => {
    facade.revise.mockResolvedValue({ ...draft, customerId: 'k3' });
    invoice.set({
      ...draft,
      type: 'credit_note',
      correctsInvoiceId: 'i0',
      customerId: 'k3',
      customerName: 'Ambassade',
    });
    await open('i1');
    await settle();
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);

    type('line-0-quantity', '2');
    await settle();
    q('document-action-save')!.click();
    await vi.waitFor(() => expect(facade.revise).toHaveBeenCalledTimes(1));
    expect(facade.revise.mock.calls[0]![2]).toMatchObject({ lines: [{ taxComponentIds: ['t1'] }] });
  });

  it('shows an issued document with the taxes it was issued with, whatever its customer’s regime is now', async () => {
    invoice.set({ ...issued, customerId: 'k3' });
    await open('i1');
    await settle();

    expect(q('invoice-lines-issued')?.textContent).toContain('TVA 19 %');
  });

  it('takes the refused taxes off once a person picks that customer, on a new document as on a draft', async () => {
    invoice.set(draft);
    await open('i1');
    await pick('invoice-customer', 'CLI-3 · Ambassade');
    await settle();
    q('document-action-save')!.click();
    await vi.waitFor(() => expect(facade.revise).toHaveBeenCalledTimes(1));
    expect(facade.revise.mock.calls[0]![2]).toMatchObject({
      customerId: 'k3',
      lines: [{ taxComponentIds: [] }],
    });
  });

  it('counts a new document once a customer is picked or a line is typed', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    await open(undefined);
    expect(unsaved.count()).toBe(0);
    await pick('invoice-customer', 'CLI-1 · Carthage');
    expect(unsaved.count()).toBeGreaterThan(0);
  });

  it('cancels a draft only once confirmed', async () => {
    invoice.set(draft);
    await open('i1');
    // Cancelling is destructive, so it is behind "⋮" and asks before it runs.
    expect(q('document-action-cancel')).toBeNull();
    q('document-more')!.click();
    await settle();
    over('document-menu-cancel')!.click();
    await settle();
    expect(facade.cancel).not.toHaveBeenCalled();
    over('confirm-run')!.click();
    await settle();
    expect(facade.cancel).toHaveBeenCalledWith('c1', 'i1');
    await vi.waitFor(() => expect(effectToasts()).toEqual(['invoices.cancelled:definitif']));
  });

  it('deletes a draft without asking, said annulable, and goes back to the list once it is gone', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    invoice.set(draft);
    await open('i1');
    q('document-more')!.click();
    await settle();
    const entry = over('document-menu-delete');
    expect(entry?.getAttribute('data-kind')).toBe('annulable');
    entry!.click();
    await settle();

    // Not numbered yet, it is named by its customer.
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'invoice', [{ id: 'i1', label: 'Carthage' }]);
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/invoices']));
  });

  it('stays on the draft when its delete is refused, and offers none once issued', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    deletes.remove.mockResolvedValue(false);
    invoice.set(draft);
    await open('i1');
    q('document-more')!.click();
    await settle();
    over('document-menu-delete')!.click();
    await settle();
    await vi.waitFor(() => expect(deletes.remove).toHaveBeenCalled());
    expect(navigate).not.toHaveBeenCalled();

    fixture.destroy();
    invoice.set(issued);
    await open('i1');
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-delete')).toBeNull();
  });

  it('reads a locked document rather than showing a form nobody may fill in', async () => {
    // Design review finding 3: an issued invoice was a form with every control disabled, which reads as "you may
    // not change this" where the truth is "this no longer changes" — with an empty box per unfilled field.
    invoice.set(issued);
    await open('i1');

    expect(q('invoice-view')).not.toBeNull();
    expect(q('invoice-form')).toBeNull();
    expect(q('invoice-customer')).toBeNull();
    expect(q('field-customerReference')).toBeNull();

    // A draft is still a form: it is what a person came to fill in.
    invoice.set(draft);
    await open('i1');
    expect(q('invoice-form')).not.toBeNull();
    expect(q('invoice-view')).toBeNull();
  });

  it('names the customer of a locked document as the document recorded it', async () => {
    // The customer is a picker beside the form, not a field of its descriptor, so the read view left it out and an
    // issued invoice never said whom it was for (visual audit 2026-10-06, V-25).
    invoice.set(issued);
    await open('i1');

    expect(text('invoice-view-customer-label')).toContain('invoices.fields.customerId');
    expect(text('invoice-view-customer')).toContain('Carthage SA');

    invoice.set(draft);
    await open('i1');
    expect(q('invoice-view-customer')).toBeNull();
  });

  it('shows an issued invoice fixed, with what is left to collect and its payments', async () => {
    invoice.set(issued);
    await open('i1');

    expect(text('invoice-title')).toContain('FAC-2026-00045');
    expect(text('invoice-fixed')).toContain('avoir');
    expect(text('invoice-amount-due')).toContain('1 121,570');
    expect(text('payment-y1')).toContain('VIR 882104');
    expect(text('payment-y1')).toContain('1 000,000');
    // Its lines are read, as the PDF lays them out, never fields drawn disabled.
    expect(q('invoice-lines-issued')?.querySelector('table')).not.toBeNull();
    expect(q('invoice-lines')?.querySelector('input, app-select, app-pick-field')).toBeNull();
    expect(q('line-0-quantity')?.tagName).toBe('TD');
    expect(q('line-add')).toBeNull();
    // Its document taxes are read in the totals, which list each one: no field drawn disabled for them.
    expect(q('invoice-document-taxes')).toBeNull();
    expect(q('document-action-save')).toBeNull();
    expect(q('document-action-issue')).toBeNull();
    expect(q('document-action-pdf')?.getAttribute('href')).toBe(
      '/api/companies/c1/invoices/i1/pdf',
    );
  });

  it('reads a payment’s notes back, and says one made of the customer’s credit instead of « Autre »', async () => {
    const [transfer] = issued.payments;
    invoice.set({
      ...issued,
      payments: [
        { ...transfer!, notes: 'Reçu au salon, par Mme Trabelsi' },
        { ...transfer!, id: 'y2', method: 'other', reference: null, fromCredit: true },
      ],
    });
    await open('i1');

    expect(text('payment-y1')).toContain('invoices.payments.methods.transfer');
    expect(text('payment-notes-y1')).toBe('Reçu au salon, par Mme Trabelsi');
    expect(text('payment-y2')).toContain('invoices.payments.from_credit');
    expect(text('payment-y2')).not.toContain('invoices.payments.methods');
    expect(q('payment-notes-y2')).toBeNull();
  });

  it('offers a duplicate and an up-to-date copy of an issued invoice, and none of a draft', async () => {
    invoice.set(issued);
    await open('i1');
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-print-duplicate')?.getAttribute('href')).toBe(
      '/api/companies/c1/invoices/i1/pdf/duplicate',
    );
    expect(over('document-menu-print-current')?.getAttribute('href')).toBe(
      '/api/companies/c1/invoices/i1/pdf/current',
    );

    invoice.set(draft);
    await open('i1');
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-print-duplicate')).toBeNull();
    expect(over('document-menu-print-current')).toBeNull();
  });

  /** Factur-X is written only where the company's preset names it, of issued documents, so nobody else is offered it. */
  it('offers the Factur-X files of an issued invoice where the company’s preset writes them', async () => {
    formats = ['factur_x'];
    invoice.set(issued);
    await open('i1');
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-factur-x-pdf')).not.toBeNull();
    expect(over('document-menu-factur-x-xml')).not.toBeNull();
  });

  // One page a case: four pages in one case outran Vitest's five seconds under a gate's load.
  it.each([
    { of: 'a draft', writes: ['factur_x'], record: () => draft, menu: 'shown' },
    // A cancelled invoice was issued once, but the API writes Factur-X only of what stands. With what is coming hidden,
    // it may have nothing to fold into « ⋮ » at all.
    {
      of: 'a cancelled invoice',
      writes: ['factur_x'],
      record: () => ({ ...issued, status: 'cancelled' as const }),
      menu: 'maybe',
    },
    {
      of: 'an issued invoice where the preset writes none',
      writes: [],
      record: () => issued,
      menu: 'shown',
    },
  ] as const)('offers no Factur-X file of $of', async ({ writes, record, menu }) => {
    formats = [...writes];
    invoice.set(record());
    await open('i1');
    if (menu === 'shown') q('document-more')!.click();
    else q('document-more')?.click();
    await settle();
    expect(over('document-menu-factur-x-pdf')).toBeNull();
    expect(over('document-menu-factur-x-xml')).toBeNull();
  });

  it('hands over the Factur-X file under the name the API gave it', async () => {
    formats = ['factur_x'];
    const file = new Blob(['<xml/>']);
    facade.facturX.mockResolvedValue({
      kind: 'file',
      file,
      filename: 'FA-2026-00001-factur-x.xml',
    });
    invoice.set(issued);
    await open('i1');
    q('document-more')!.click();
    await settle();
    over('document-menu-factur-x-xml')!.click();
    await settle();

    expect(facade.facturX).toHaveBeenCalledWith('c1', 'i1', 'xml');
    expect(saver.save).toHaveBeenCalledWith(file, 'FA-2026-00001-factur-x.xml');
  });

  /** A refused file says what is missing, item by item, rather than leaving a download that never comes. */
  it('names every gap that keeps the Factur-X from being written', async () => {
    formats = ['factur_x'];
    facade.facturX.mockResolvedValue({
      kind: 'refused',
      code: 'incomplete_document',
      params: {},
      gaps: [
        { code: 'seller_siren_missing', params: {} },
        { code: 'buyer_address_incomplete', params: { missing: ['postalCode', 'city'] } },
      ],
    });
    invoice.set(issued);
    await open('i1');
    q('document-more')!.click();
    await settle();
    over('document-menu-factur-x-pdf')!.click();
    await settle();

    expect(saver.save).not.toHaveBeenCalled();
    expect(over('factur-x-refusal')?.textContent).toContain(
      'invoices.factur_x.refused.incomplete_document',
    );
    expect(over('factur-x-gap-seller_siren_missing')).not.toBeNull();
    expect(over('factur-x-gap-buyer_address_incomplete')?.textContent).toContain(
      'invoices.factur_x.gaps.buyer_address_incomplete',
    );
    over('factur-x-close')!.click();
    await settle();
    await vi.waitFor(() => expect(over('factur-x-refusal')).toBeNull());
  });

  it('opens a payment at what is due, at the decimals of the invoice’s currency', async () => {
    currency = 'EUR';
    invoice.set({ ...issued, amountDue: '150.000' });
    await open('i1');
    q('document-action-record-payment')!.click();
    await settle();
    expect((over('field-amount') as HTMLInputElement).value).toBe('150,00');
  });

  it('records a payment on the company’s today, for what is still due unless changed', async () => {
    invoice.set(issued);
    await open('i1');
    q('document-action-record-payment')!.click();
    await settle();
    expect((over('field-amount') as HTMLInputElement).value).toBe('1121,570');
    expect((over('field-date') as HTMLInputElement).value).toBe(
      formatDay(todayIn('Africa/Tunis'), 'fr-TN'),
    );

    typeIn(over('field-amount') as HTMLInputElement, '500,5');
    typeIn(over('field-reference') as HTMLInputElement, 'CHQ 12');
    over('invoice-payment-record')!.click();
    await settle();
    expect(facade.recordPayment).toHaveBeenCalledWith('c1', 'i1', {
      date: todayIn('Africa/Tunis'),
      amount: '500.5',
      method: 'transfer',
      reference: 'CHQ 12',
      notes: null,
    });
    // The dialog's answer adds an await between the click and the record, so the toast lands a tick later.
    await vi.waitFor(() => expect(successToasts()).toContain('invoices.payments.recorded'));
  });

  it('keeps the payment asked when it is refused, saying why under its field, and what no field takes on its own line', async () => {
    invoice.set(issued);
    facade.recordPayment
      .mockResolvedValueOnce({
        refused: [{ field: 'amount', reason: 'above_due', params: { amount: '1121.570' } }],
      })
      .mockResolvedValueOnce({
        refused: [{ field: 'invoice', reason: 'lines_required', params: {} }],
      });
    await open('i1');
    q('document-action-record-payment')!.click();
    await settle();
    over('invoice-payment-record')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(over('field-error-amount')?.textContent).toContain(
        'Un paiement couvre au plus ce qui reste à payer, ',
      ),
    );
    expect(over('field-error-amount')?.textContent).not.toContain('1121.570');
    expect(over('payment-dialog-title')).not.toBeNull();
    expect(q('invoice-error')).toBeNull();

    typeIn(over('field-amount') as HTMLInputElement, '');
    (document.activeElement as HTMLElement | null)?.blur();
    over('invoice-payment-record')!.click();
    await settle();
    expect(document.activeElement).toBe(over('field-amount'));

    typeIn(over('field-amount') as HTMLInputElement, '100');
    over('invoice-payment-record')!.click();
    await settle();
    await vi.waitFor(() =>
      expect(over('payment-refused')?.textContent?.trim()).toBe('Ajoutez au moins une ligne.'),
    );
    expect(over('payment-dialog-title')).not.toBeNull();
    expect(successToasts()).not.toContain('invoices.payments.recorded');
  });

  it('offers no credit to apply where the customer has none', async () => {
    invoice.set(issued);
    await open('i1');
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-apply-credit')).toBeNull();
  });

  it('offers no credit to apply where nothing is owed', async () => {
    facade.customerCredit.mockResolvedValue('300.000');
    invoice.set({ ...issued, status: 'paid', amountDue: '0.000' });
    await open('i1');
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-credit-note')).not.toBeNull();
    expect(over('document-menu-apply-credit')).toBeNull();
  });

  it('applies the credit the customer has to an invoice that is due, and says so', async () => {
    facade.customerCredit.mockResolvedValue('300.000');
    invoice.set(issued);
    await open('i1');
    expect(facade.customerCredit).toHaveBeenCalledWith('c1', 'k1');

    q('document-more')!.click();
    await settle();
    over('document-menu-apply-credit')!.click();
    await settle();

    expect(facade.applyCredit).toHaveBeenCalledWith('c1', 'i1');
    await vi.waitFor(() => expect(successToasts()).toContain('invoices.payments.credit_applied'));
  });

  it('offers no credit on an invoice for what the customer of the invoice left turned out to have', async () => {
    let late: (balance: string) => void = () => undefined;
    facade.customerCredit.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
    invoice.set(issued);
    await open('i1');

    invoice.set({ ...issued, id: 'i2', customerId: 'k2' });
    fixture.componentRef.setInput('invoiceId', 'i2');
    await settle();
    late('300.000');
    await settle();

    q('document-more')!.click();
    await settle();
    expect(facade.customerCredit).toHaveBeenLastCalledWith('c1', 'k2');
    expect(over('document-menu-apply-credit')).toBeNull();
  });

  it('says a credit that could not be read, rather than nothing to apply, and reads it again', async () => {
    facade.customerCredit.mockResolvedValue({ failure: { unknown: 'quota_spent' } });
    invoice.set(issued);
    await open('i1');

    expect(q('invoice-credit-unread')?.textContent).toContain('invoices.payments.credit_unread');
    expect(q('invoice-credit-unread')?.textContent).toContain('feedback.unknown_refusal');

    facade.customerCredit.mockResolvedValue('300.000');
    q('invoice-credit-retry')!.click();
    await settle();
    expect(q('invoice-credit-unread')).toBeNull();
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-apply-credit')).not.toBeNull();
  });

  it.each(['payment.write', 'customer.read'])(
    'does not ask the credit without %s',
    async (right) => {
      facade.customerCredit.mockResolvedValue('300.000');
      granted.delete(right);
      invoice.set(issued);
      await open('i1');
      expect(facade.customerCredit).not.toHaveBeenCalled();
      q('document-more')?.click();
      await settle();
      expect(over('document-menu-apply-credit')).toBeNull();
    },
  );

  it('keeps what was paid beyond an invoice paid in full to the customer’s credit, never on one still due', async () => {
    invoice.set(issued);
    await open('i1');
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-record-overpayment')).toBeNull();

    invoice.set({ ...issued, status: 'paid', amountDue: '0.000' });
    await open('i1');
    q('document-more')!.click();
    await settle();
    over('document-menu-record-overpayment')!.click();
    await settle();
    expect(over('overpayment-title')).not.toBeNull();
    expect(over('dialog-subject')?.textContent).toContain('FAC-2026-00045');
    typeIn(over('field-amount') as HTMLInputElement, '');
    (document.activeElement as HTMLElement | null)?.blur();
    over('overpayment-record')!.click();
    await settle();
    expect(facade.overpay).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(over('field-amount'));
    typeIn(over('field-amount') as HTMLInputElement, '50');
    typeIn(over('field-reference') as HTMLInputElement, 'VIR-9');
    over('overpayment-record')!.click();
    await settle();

    expect(facade.overpay).toHaveBeenCalledWith('c1', 'i1', {
      date: todayIn('Africa/Tunis'),
      amount: '50',
      reference: 'VIR-9',
      notes: null,
    });
    await vi.waitFor(() => expect(successToasts()).toContain('invoices.overpayment.recorded'));
  });

  it('keeps the trop-perçu asked when its day is refused, saying why under it', async () => {
    facade.overpay.mockResolvedValueOnce({
      refused: [{ field: 'date', reason: 'after_today', params: {} }],
    });
    invoice.set({ ...issued, status: 'paid', amountDue: '0.000' });
    await open('i1');
    q('document-more')!.click();
    await settle();
    over('document-menu-record-overpayment')!.click();
    await settle();
    typeIn(over('field-amount') as HTMLInputElement, '50');
    over('overpayment-record')!.click();
    await settle();

    await vi.waitFor(() => expect(over('field-error-date')).not.toBeNull());
    expect(over('overpayment-title')).not.toBeNull();
    expect(successToasts()).not.toContain('invoices.overpayment.recorded');
  });

  it('does not offer a trop-perçu to someone who may not record a payment', async () => {
    granted.delete('payment.write');
    invoice.set({ ...issued, status: 'paid', amountDue: '0.000' });
    await open('i1');
    q('document-more')?.click();
    await settle();
    expect(over('document-menu-record-overpayment')).toBeNull();
  });

  // The question opens in a dialog, away from the button pressed: an inline « Confirmer » drawn where « Supprimer »
  // stood took a double click's second press as the answer, and deleted the payment unasked.
  it('deletes a payment only once confirmed in the shared question, which names it and says it can be corrected', async () => {
    invoice.set(issued);
    await open('i1');
    q('payment-y1-delete')!.click();
    await settle();
    expect(facade.deletePayment).not.toHaveBeenCalled();
    expect(document.querySelectorAll('[data-testid="confirm-title"]')).toHaveLength(1);
    expect(over('confirm-title')?.textContent).toContain('invoices.payments.ask_delete.title');
    expect(over('dialog-subject')?.textContent).toContain('FAC-2026-00045');
    expect(over('confirm-kind')?.getAttribute('data-kind')).toBe('corrigeable');
    over('confirm-run')!.click();
    await settle();
    expect(facade.deletePayment).toHaveBeenCalledTimes(1);
    expect(facade.deletePayment).toHaveBeenCalledWith('c1', 'i1', 'y1');
    await vi.waitFor(() =>
      expect(effectToasts()).toEqual(['invoices.payments.deleted:corrigeable']),
    );
  });

  it('keeps the payment when the question is answered no', async () => {
    invoice.set(issued);
    await open('i1');
    q('payment-y1-delete')!.click();
    await settle();
    over('confirm-keep')!.click();
    await settle();
    expect(facade.deletePayment).not.toHaveBeenCalled();
    expect(q('payment-y1-delete')).not.toBeNull();
  });

  it("says nothing was deleted when the payment's delete is refused", async () => {
    facade.deletePayment.mockResolvedValue(false);
    invoice.set(issued);
    await open('i1');
    q('payment-y1-delete')!.click();
    await settle();
    over('confirm-run')!.click();
    await settle();
    expect(facade.deletePayment).toHaveBeenCalled();
    expect(effectToasts()).toEqual([]);
    expect(successToasts()).not.toContain('invoices.payments.deleted');
  });

  it('reads the invoice again when a payment is kept for what became of it, and says why', async () => {
    invoice.set(issued);
    await open('i1');
    facade.deletePayment.mockImplementationOnce(async () => {
      error.set('conflict');
      refusals.set([{ field: '', reason: 'payment_kept_credited', params: { reference: 'F-1' } }]);
      return false;
    });
    facade.loadInvoice.mockClear();
    q('payment-y1-delete')!.click();
    await settle();
    over('confirm-run')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(failureToasts()).toEqual(['import.rejections.payment_kept_credited']),
    );
    expect(facade.loadInvoice).toHaveBeenCalledWith('c1', 'i1');
    expect(facade.clearError).toHaveBeenCalled();
  });

  it('offers no payment on an invoice with nothing left due, nor to someone who may not record one', async () => {
    invoice.set({ ...issued, status: 'paid', amountDue: '0.000' });
    await open('i1');
    expect(q('invoice-payments')).not.toBeNull();
    expect(q('document-action-record-payment')).toBeNull();

    granted.delete('payment.write');
    invoice.set(issued);
    await open('i1');
    expect(q('document-action-record-payment')).toBeNull();
    expect(q('payment-y1-delete')).toBeNull();
  });

  it('shows an issued invoice past its due day as overdue', async () => {
    invoice.set({ ...issued, status: 'issued', dueDate: '2000-01-01' });
    await open('i1');
    expect(text('invoice-status')).toContain('En retard');
  });

  // One page a case: three pages in one case outran Vitest's five seconds under a gate's load.
  it.each([
    {
      kind: 'a credit note',
      record: () => ({ ...draft, type: 'credit_note' as const, correctsInvoiceId: 'i0' }),
      why: 'invoices.form.customer_locked_credit_note',
    },
    {
      kind: 'an invoice of delivery notes',
      record: () => ({
        ...draft,
        lines: [{ ...draft.lines[0]!, sourceDeliveryNoteLineId: 'dl1' }],
      }),
      why: 'invoices.form.customer_locked_delivery_notes',
    },
  ])('keeps $kind with its customer, and says why', async ({ record, why }) => {
    invoice.set(record());
    await open('i1');
    expect((q('invoice-customer') as HTMLInputElement).disabled).toBe(true);
    expect(document.getElementById('invoice-customer-hint')?.textContent).toContain(why);
  });

  it('lets a draft of its own change its customer', async () => {
    invoice.set(draft);
    await open('i1');
    expect((q('invoice-customer') as HTMLInputElement).disabled).toBe(false);
  });

  /** The next save is refused on these fields, as the API names them. */
  function refusedOn(call: 'create' | 'revise', ...fields: FieldRefusal[]): void {
    facade[call].mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set(fields);
      return null;
    });
  }

  it('says each refusal of a save under its field: a line’s on its line, the customer, the document taxes and the header', async () => {
    invoice.set(draft);
    await open('i1');
    refusedOn(
      'revise',
      {
        field: 'lines[0].quantity',
        reason: 'quantity_decimals',
        params: { unit: 'C62', decimals: 0 },
      },
      { field: 'lines[0][taxComponentIds][0]', reason: 'tax_twice', params: { tax: 'TVA19' } },
      { field: 'customerId', reason: 'customer_deactivated', params: { number: 'C-0042' } },
      { field: 'documentTaxComponentIds', reason: 'tax_on_line', params: { tax: 'TVA19' } },
      { field: 'paymentTermsDays', reason: 'invalid_payment_terms', params: { max: 365 } },
    );
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(text('line-0-quantity-error')).toContain('« C62 » se compte en nombres entiers.'),
    );
    expect(text('line-0-taxes-error')).toContain('TVA19 est choisie deux fois.');
    expect(text('invoice-customer-refused')).toContain('Le client « C-0042 » est désactivé.');
    expect(text('document-taxes-error')).toContain('TVA19 se compte sur chaque ligne.');
    for (const refused of ['line-0-taxes', 'invoice-customer', 'document-taxes'])
      expect(q(refused)?.getAttribute('aria-invalid'), refused).toBe('true');
    // Read with its field by who comes back to it, as an error inside a field is.
    for (const [field, sentence] of [
      ['line-0-quantity', 'line-0-quantity-error'],
      ['line-0-taxes', 'line-0-taxes-error'],
      ['invoice-customer', 'invoice-customer-refused'],
      ['document-taxes', 'document-taxes-error'],
    ] as const)
      expect(q(field)?.getAttribute('aria-describedby')?.split(' '), field).toContain(
        q(sentence)!.id,
      );
    expect(text('field-error-paymentTermsDays')).toContain(
      'Délai de paiement refusé : de 0 à 365 jours.',
    );
    expect(q('invoice-error')).toBeNull();
  });

  // A discount above the total is mended by a quantity as well as by itself, and a line's tax by the header's regime.
  it.each([
    ['the header', 'the lines', 'paymentTermsDays', 'line-0-quantity', '4'],
    ['a line', 'the header', 'lines[0].quantity', 'field-paymentTermsDays', '45'],
  ])(
    'asks the API again once what it refused in %s is mended in %s',
    async (_refused, _mended, field, mended, value) => {
      invoice.set(draft);
      await open('i1');
      refusedOn('revise', { field, reason: 'unknown_reason', params: {} });
      type('line-0-quantity', '3');
      await settle();
      q('document-action-save')!.click();
      await settle();
      await vi.waitFor(() =>
        expect(fixture.nativeElement.textContent).toContain('Valeur refusée.'),
      );

      type(mended, value);
      await settle();
      expect(fixture.nativeElement.textContent).not.toContain('Valeur refusée.');
      q('document-action-save')!.click();
      await settle();
      expect(facade.revise).toHaveBeenCalledTimes(2);
    },
  );

  it.each([
    ['a line', 'lines[0].quantity', 'line-0-quantity'],
    ['the customer', 'customerId', 'invoice-customer'],
    ['the document’s taxes', 'documentTaxComponentIds', 'document-taxes'],
  ])('puts the cursor on %s the API refused', async (_what, field, testId) => {
    invoice.set(draft);
    await open('i1');
    refusedOn('revise', { field, reason: 'unknown_reason', params: {} });
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() => expect(document.activeElement).toBe(q(testId)));
  });

  it('no longer says the customer and the taxes refused once « Rétablir » puts the saved ones back', async () => {
    invoice.set(draft);
    await open('i1');
    refusedOn(
      'revise',
      { field: 'customerId', reason: 'customer_deactivated', params: { number: 'C-0042' } },
      { field: 'documentTaxComponentIds', reason: 'tax_on_line', params: { tax: 'TVA19' } },
    );
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() => expect(q('invoice-customer-refused')).not.toBeNull());

    revertAction()!.run!();
    await settle();
    expect(q('invoice-customer-refused')).toBeNull();
    expect(q('document-taxes-error')).toBeNull();
  });

  it('no longer says the customer refused once the same save is kept', async () => {
    invoice.set(draft);
    await open('i1');
    refusedOn('revise', {
      field: 'customerId',
      reason: 'customer_deactivated',
      params: { number: 'C-0042' },
    });
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() => expect(q('invoice-customer-refused')).not.toBeNull());

    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() => expect(successToasts()).toContain('invoices.saved'));
    expect(q('invoice-customer-refused')).toBeNull();
  });

  it('says under its box that a line gives no goods back, and leads the next save to it', async () => {
    invoice.set({
      ...draft,
      type: 'credit_note',
      correctsInvoiceId: 'i0',
      takesGoodsBack: true,
      lines: [{ ...draft.lines[0]!, takesGoodsBack: true, returned: true }],
    });
    await open('i1');
    refusedOn('revise', {
      field: 'lines[0].returned',
      reason: 'returned_goods_only',
      params: {},
    });
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(text('line-0-returned-error')).toContain('Cette ligne ne remet aucun article.'),
    );
    expect(q('invoice-error')).toBeNull();

    q('document-action-save')!.click();
    await settle();
    const box = q('line-0-returned')!.querySelector('input')!;
    expect(facade.revise).toHaveBeenCalledOnce();
    expect(document.activeElement).toBe(box);
    expect(box.getAttribute('aria-describedby')).toBe(q('line-0-returned-error')!.id);

    box.click();
    await settle();
    expect(q('line-0-returned-error')).toBeNull();
    q('document-action-save')!.click();
    await vi.waitFor(() => expect(facade.revise).toHaveBeenCalledTimes(2));
  });

  it('says above the form what a line is refused for on a value it does not show', async () => {
    invoice.set({ ...draft, type: 'credit_note', correctsInvoiceId: 'i0' });
    await open('i1');
    refusedOn('revise', {
      field: 'lines[0].creditedLineId',
      reason: 'credited_line_gone',
      params: {},
    });
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(text('invoice-error')).toContain('La ligne créditée n’existe plus.'),
    );
  });

  describe('« Reçu par »', () => {
    it('offers a contact another person added to the customer while the draft is open', async () => {
      // Unseen, the name was typed again and ticked « Ajouter aux contacts »: the customer gained the person twice.
      invoice.set(draft);
      await open('i1');
      await vi.waitFor(() => expect(facade.receivers).toHaveBeenCalledWith('c1', 'k1'));
      facade.receivers.mockClear();

      await announceSaved('contact', 'p9', { id: 'u2', name: 'Nadia' }, 'contact.created');

      expect(facade.receivers).toHaveBeenCalledWith('c1', 'k1');
    });

    it('asks who received the goods a draft hands over itself, offers the customer’s contacts and sends the name typed', async () => {
      facade.receivers.mockResolvedValue([{ contactId: 'ct1', name: 'Sami Trabelsi' }]);
      granted.add('customer.write');
      invoice.set(draft);
      await open('i1');
      await vi.waitFor(() => expect(facade.receivers).toHaveBeenCalledWith('c1', 'k1'));

      type('invoice-receiver-name', 'Mme Ben Salah');
      await settle();
      (q('invoice-receiver-add')?.querySelector('input') as HTMLInputElement).click();
      await settle();
      q('document-action-save')!.click();
      await settle();

      expect(facade.revise).toHaveBeenCalledWith(
        'c1',
        'i1',
        expect.objectContaining({
          receivedBy: { contactId: null, name: 'Mme Ben Salah', addToContacts: true },
        }),
        1,
      );
    });

    it('offers « Rétablir » for a receiver typed alone, and puts the saved one back with it', async () => {
      invoice.set({ ...draft, receivedBy: { name: 'Sami Trabelsi', contactId: 'ct1' } });
      await open('i1');
      expect(revertAction()).toBeUndefined();

      type('invoice-receiver-name', 'Mme Ben Salah');
      await settle();
      expect(revertAction()).toBeDefined();
      revertAction()!.run!();
      await settle();

      expect((q('invoice-receiver-name') as HTMLInputElement).value).toBe('Sami Trabelsi');
      expect(revertAction()).toBeUndefined();
      q('document-action-save')!.click();
      await settle();
      expect(facade.revise).toHaveBeenCalledWith(
        'c1',
        'i1',
        expect.objectContaining({
          receivedBy: { contactId: 'ct1', name: null, addToContacts: false },
        }),
        1,
      );
    });

    // One page per case: a second page opened beside the first would read the shared invoice through the first's form.
    it.each([
      ['the customer’s invoices name nobody', { ...draft, receiverRule: 'off' as const }],
      ['the lines are services', { ...draft, lines: [{ ...draft.lines[0]!, productId: null }] }],
      [
        'a delivery note handed the goods over',
        { ...draft, lines: [{ ...draft.lines[0]!, sourceDeliveryNoteLineId: 'dl1' }] },
      ],
    ])('asks nobody where %s, and sends nobody', async (_where, shown) => {
      invoice.set(shown);
      await open('i1');
      expect(q('invoice-receiver-name')).toBeNull();
      expect(facade.receivers).not.toHaveBeenCalled();

      type('line-0-quantity', '3');
      await settle();
      q('document-action-save')!.click();
      await settle();
      expect(facade.revise).toHaveBeenCalledWith(
        'c1',
        'i1',
        expect.objectContaining({ receivedBy: null }),
        1,
      );
    });

    it('reads the draft again when a setting moves, and asks « Reçu par » once the rule asks it', async () => {
      invoice.set({ ...draft, receiverRule: 'off' });
      await open('i1');
      expect(q('invoice-receiver-name')).toBeNull();
      facade.loadInvoice.mockImplementation(async () => invoice.set(draft));

      const reads = facade.loadInvoice.mock.calls.length;
      await announceSaved('setting', 's1', { id: 'u2', name: 'Nadia' }, 'setting.changed');
      await settle();

      expect(facade.loadInvoice.mock.calls.slice(reads)).toEqual([['c1', 'i1']]);
      expect(q('invoice-receiver-name')).not.toBeNull();
    });

    it('keeps a receiver already named in view, so the API’s refusal of it is said under it', async () => {
      invoice.set({
        ...draft,
        receivedBy: { name: 'Sami Trabelsi', contactId: 'ct1' },
        lines: [{ ...draft.lines[0]!, productId: null }],
      });
      await open('i1');
      expect((q('invoice-receiver-name') as HTMLInputElement).value).toBe('Sami Trabelsi');
      expect(q('invoice-receiver-is-contact')).not.toBeNull();

      refusedOn('revise', { field: 'receivedBy', reason: 'receiver_off', params: {} });
      type('line-0-quantity', '3');
      await settle();
      q('document-action-save')!.click();
      await settle();

      await vi.waitFor(() =>
        expect(text('invoice-receiver-error')).toContain(
          'Ce document ne remet aucune marchandise.',
        ),
      );
      // The field may be off screen from the bar the person pressed: the cursor brings it into view.
      expect(document.activeElement).toBe(q('invoice-receiver-name'));
      expect(q('invoice-error')).toBeNull();
      expect(facade.revise).toHaveBeenCalledWith(
        'c1',
        'i1',
        expect.objectContaining({
          receivedBy: { contactId: 'ct1', name: null, addToContacts: false },
        }),
        1,
      );
    });

    it('says on an issued invoice who received its goods, as it was printed', async () => {
      invoice.set({ ...issued, receivedBy: { name: 'Sami Trabelsi', contactId: null } });
      await open('i1');
      expect(text('invoice-received-by')).toContain('Sami Trabelsi');
      expect(q('invoice-received-by')?.querySelector('bdi')?.textContent).toBe('Sami Trabelsi');
      expect(q('invoice-receiver-name')).toBeNull();
    });
  });

  it('says above the form, in its own words, a refusal no field takes, and nothing there once the fields say it all', async () => {
    invoice.set(draft);
    await open('i1');
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'lines', reason: 'lines_required', params: {} }]);
      return null;
    });
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(q('invoice-error')?.textContent?.trim()).toBe('Ajoutez au moins une ligne.'),
    );
  });

  it('says a move the invoice’s state refuses in its reason’s words, not as a change meanwhile', async () => {
    error.set('conflict');
    refusals.set([
      { field: '', reason: 'invoice_not_cancellable', params: { reference: 'FAC-2026-00001' } },
    ]);
    invoice.set(issued);
    await open('i1');

    expect(q('invoice-error')?.textContent?.trim()).toBe(
      'Le document « FAC-2026-00001 » est émis.',
    );
  });

  it('says the API’s refusal of a line over what the form found itself, and drops it at the next change', async () => {
    invoice.set(draft);
    await open('i1');
    refusedOn('revise', { field: 'lines.0.quantity', reason: 'unknown_reason', params: {} });
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() => expect(text('line-0-quantity-error')).toContain('Valeur refusée.'));

    type('line-0-quantity', '4');
    await settle();
    expect(q('line-0-quantity-error')).toBeNull();
    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).toHaveBeenLastCalledWith(
      'c1',
      'i1',
      expect.objectContaining({ lines: [expect.objectContaining({ quantity: '4' })] }),
      1,
    );
  });

  it('says the refusal of a new document’s first save under its field too', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    await pick('line-0-product', 'ART-1 · Conception');
    refusedOn('create', {
      field: 'customerId',
      reason: 'customer_deactivated',
      params: { number: 'CLI-2' },
    });
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(text('invoice-customer-refused')).toContain('Le client « CLI-2 » est désactivé.'),
    );
  });

  it('says under the customer that the API refused them, not as a refusal of the whole document', async () => {
    invoice.set(draft);
    await open('i1');
    error.set('customer_unavailable');
    await settle();

    expect(text('invoice-customer-refused')).toContain('invoices.errors.customer_unavailable');
    expect(q('invoice-error')).toBeNull();
    error.set(null);
  });

  it('drafts a credit note from an issued invoice and opens it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    facade.creditNote.mockResolvedValue({
      kept: { ...draft, id: 'cn1', type: 'credit_note', correctsInvoiceId: 'i1' },
    });
    invoice.set(issued);
    await open('i1');
    q('document-more')!.click();
    await settle();
    over('document-menu-credit-note')!.click();
    await settle();
    // The reason is asked first: nothing is drafted without one.
    (document.activeElement as HTMLElement | null)?.blur();
    over('credit-note-create')!.click();
    await settle();
    expect(facade.creditNote).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(over('field-reason'));
    typeIn(over('field-reason') as HTMLInputElement, '  Retour de marchandise ');
    over('credit-note-create')!.click();
    await settle();
    expect(facade.creditNote).toHaveBeenCalledWith('c1', 'i1', 'Retour de marchandise');
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/invoices', 'cn1']));
  });

  it('keeps the credit note asked when it is refused, saying why under the reason, and opens nothing', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    facade.creditNote.mockResolvedValue({
      refused: [{ field: 'reason', reason: 'unknown_reason', params: {} }],
    });
    invoice.set(issued);
    await open('i1');
    q('document-more')!.click();
    await settle();
    over('document-menu-credit-note')!.click();
    await settle();
    typeIn(over('field-reason') as HTMLInputElement, 'Retour');
    over('credit-note-create')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(over('field-error-reason')?.textContent).toContain('Valeur refusée.'),
    );
    expect(over('credit-note-dialog-title')).not.toBeNull();
    expect(over('dialog-subject')?.textContent).toContain('FAC-2026-00045');
    expect(navigate).not.toHaveBeenCalledWith(['/invoices', expect.anything()]);
  });

  // Row 86: « Rendre récurrente » asks how often and from when, and the toast offers the recurring invoices.
  it('makes an invoice recurring from « ⋮ » while the module is on, and never a credit note', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    invoice.set(issued);
    await open('i1');
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-make-recurring')).toBeNull();
    (document.activeElement as HTMLElement | null)?.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, bubbles: true }),
    );
    await settle();

    modulesOn.add('recurring');
    await open('i1');
    q('document-more')!.click();
    await settle();
    over('document-menu-make-recurring')!.click();
    await vi.waitFor(() => expect(over('make-recurring-title')).not.toBeNull());
    over('make-recurring-confirm')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(recurring.create).toHaveBeenCalledWith(
        'c1',
        expect.objectContaining({
          modelInvoiceId: 'i1',
          schedule: expect.objectContaining({ unit: 'month', every: 1, anchor: 'date' }),
          endsOn: null,
        }),
      ),
    );
    await vi.waitFor(() => expect(successToasts()).toContain('recurring.made'));
    offeredNext()!.run();
    expect(navigate).toHaveBeenCalledWith(['/invoices/recurring']);

    invoice.set({ ...issued, type: 'credit_note', correctsInvoiceId: 'i0' });
    await open('i1');
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-make-recurring')).toBeNull();
  });

  it('keeps « Rendre récurrente » open on a refused day, said under it, and asks once however often it is pressed', async () => {
    modulesOn.add('recurring');
    invoice.set(issued);
    await open('i1');
    recurring.create.mockRejectedValueOnce(
      new RecurringRefused('invalid', [{ field: 'startsOn', reason: 'unheard_of', params: {} }]),
    );
    q('document-more')!.click();
    await settle();
    const action = over('document-menu-make-recurring')!;
    action.click();
    action.click();
    await vi.waitFor(() => expect(over('make-recurring-title')).not.toBeNull());
    await settle();
    expect(document.querySelectorAll('[data-testid="make-recurring-title"]')).toHaveLength(1);

    over('make-recurring-confirm')!.click();
    await vi.waitFor(() =>
      expect(over('field-error-startsOn')?.textContent).toContain('Valeur refusée.'),
    );
    expect(successToasts()).toEqual([]);

    over('make-recurring-confirm')!.click();
    await settle();
    expect(recurring.create).toHaveBeenCalledTimes(1);
  });

  it('copies a document into a new draft, and goes to the copy', async () => {
    facade.duplicate.mockResolvedValue({ ...draft, id: 'i2' });
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    invoice.set(issued);
    await open('i1');

    q('document-action-duplicate')!.click();
    await settle();

    expect(facade.duplicate).toHaveBeenCalledWith('c1', 'i1');
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/invoices', 'i2']));
  });

  // One page a case: three pages in one case outran Vitest's five seconds under a gate's load.
  it('leaves a credit note to a manager: a clerk who issues invoices is not offered its drafting', async () => {
    granted.delete('invoice.credit');
    invoice.set(issued);
    await open('i1');
    // The menu holds the copies for this clerk, and no credit note.
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-credit-note')).toBeNull();
    expect(over('document-menu-print-duplicate')).not.toBeNull();
  });

  const creditNoteDraft = (): InvoiceRow => ({
    ...draft,
    type: 'credit_note',
    correctsInvoiceId: 'i0',
    creditNoteReason: 'Retour',
  });

  it('leaves a credit note to a manager: a clerk who issues invoices is offered neither its issuing, revising nor cancelling', async () => {
    granted.delete('invoice.credit');
    invoice.set(creditNoteDraft());
    await open('i1');
    expect(q('document-action-issue')).toBeNull();
    // Nor its revising or cancelling: the API answers either as it would a stranger.
    expect(q('document-action-save')).toBeNull();
    q('document-more')?.click();
    await settle();
    expect(over('document-menu-cancel')).toBeNull();
  });

  it('offers a manager a credit note draft to issue, revise and cancel', async () => {
    granted.add('invoice.credit');
    invoice.set(creditNoteDraft());
    await open('i1');
    expect(q('document-action-issue')).not.toBeNull();
    expect(q('document-action-save')).not.toBeNull();
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-cancel')).not.toBeNull();
  });

  it('shows a credit note as one: its title, its invoice, no payments and no credit note of its own', async () => {
    invoice.set({
      ...draft,
      type: 'credit_note',
      correctsInvoiceId: 'i0',
      creditNoteReason: 'Retour de marchandise',
    });
    await open('i1');
    expect(text('invoice-title')).toContain('Avoir en brouillon');
    expect(q('invoice-corrects')?.getAttribute('href')).toBe('/invoices/i0');
    expect(text('invoice-credit-reason').trim()).toBe('Motif : Retour de marchandise');
    expect(q('document-action-issue')).not.toBeNull();

    invoice.set({ ...issued, type: 'credit_note', correctsInvoiceId: 'i0', status: 'issued' });
    await settle();
    expect(q('invoice-payments')).toBeNull();
    expect(q('invoice-due')).toBeNull();
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-print-duplicate')).not.toBeNull();
    expect(over('document-menu-credit-note')).toBeNull();
  });

  it("asks of a credit note's goods, and of nothing else, whether they came back to stock", async () => {
    invoice.set({
      ...draft,
      type: 'credit_note',
      correctsInvoiceId: 'i0',
      creditNoteReason: 'Retour',
      takesGoodsBack: true,
      lines: [{ ...draft.lines[0], takesGoodsBack: true }],
    });
    await open('i1');
    expect(q('line-0-returned')).not.toBeNull();

    (q('line-0-returned')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    expect(
      (
        fixture.componentInstance as unknown as {
          lines: () => { getRawValue(): { returned: boolean }[] };
        }
      )
        .lines()
        .getRawValue()[0].returned,
    ).toBe(true);

    invoice.set(draft);
    await open('i1');
    expect(q('line-0-returned')).toBeNull();

    // A deposit's: nothing left stock with it, so nothing comes back.
    invoice.set({ ...draft, type: 'credit_note', correctsInvoiceId: 'i0', takesGoodsBack: false });
    await open('i1');
    expect(q('line-0-returned')).toBeNull();

    // Of a note giving back goods and a service, only the goods; a service marked before keeps its box, to unmark it.
    const [line] = draft.lines;
    invoice.set({
      ...draft,
      type: 'credit_note',
      correctsInvoiceId: 'i0',
      takesGoodsBack: true,
      lines: [
        { ...line, takesGoodsBack: true },
        { ...line, takesGoodsBack: false },
        { ...line, takesGoodsBack: false, returned: true },
      ],
    });
    await open('i1');
    expect([0, 1, 2].map((each) => q(`line-${each}-returned`) !== null)).toEqual([
      true,
      false,
      true,
    ]);
  });

  // docs/SPEC.md § 7, 2026-09-26 10:08 and 18:17 (row 150, slice 5).

  /** What the « ⋮ » menu lists as coming, in order (audit 2026-10-06 V-3: no longer a group in the bar). */
  async function plannedInMenu(): Promise<string[]> {
    const more = q('document-more');
    if (more === null) return [];
    more.click();
    await settle();
    const listed = [
      ...document.body.querySelectorAll(
        '.cdk-overlay-container [data-testid^="document-planned-"]',
      ),
    ]
      .map((each) => each.getAttribute('data-testid') ?? '')
      .filter((id) => id !== 'document-planned-heading');
    (document.activeElement as HTMLElement | null)?.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, bubbles: true }),
    );
    await settle();
    return listed;
  }

  it('offers nothing planned while an invoice is new', async () => {
    await open(undefined);
    expect(await plannedInMenu()).toEqual([]);
  });

  it('shows what an invoice will offer once its planned modules ship', async () => {
    TestBed.inject(ThemeFacade).setShowComing(true);
    invoice.set(issued);
    await open('i1');
    expect(await plannedInMenu()).toEqual([
      'document-planned-mailing',
      'document-planned-whatsapp',
    ]);

    // A credit note will be sent the same ways.
    invoice.set({ ...issued, type: 'credit_note', correctsInvoiceId: 'i0' });
    await settle();
    expect(await plannedInMenu()).toEqual([
      'document-planned-mailing',
      'document-planned-whatsapp',
    ]);
  });

  it('shows a reader the invoice and its PDF without a way to change it', async () => {
    granted.clear();
    granted.add('invoice.read');
    invoice.set(draft);
    await open('i1');
    expect(q('invoice-read-only')).not.toBeNull();
    expect(q('document-action-save')).toBeNull();
    expect(q('document-action-issue')).toBeNull();
    expect(q('line-add')).toBeNull();
    // A draft's PDF is a preview, rarely wanted: behind « ⋮ ».
    q('document-more')!.click();
    await settle();
    expect(over('document-menu-pdf')).not.toBeNull();
  });

  it('offers « Réessayer » only after a read failed, never under a refused step, and reads again as on opening', async () => {
    await open('i1');
    error.set('network');
    await settle();
    expect(q('invoice-error')).not.toBeNull();
    expect(q('invoice-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    facade.loadInvoice.mockClear();
    q('invoice-retry')!.click();

    expect(facade.loadInvoice).toHaveBeenCalledExactlyOnceWith('c1', 'i1');
  });

  it('takes what « Réessayer » read of the open invoice into its form, and counts nothing nobody typed', async () => {
    invoice.set(draft);
    await open('i1');
    readFailed.set(true);
    error.set('network');
    await settle();
    facade.loadInvoice.mockImplementationOnce(async () =>
      invoice.set({ ...draft, version: 2, customerReference: 'BC-7' }),
    );

    q('invoice-retry')!.click();
    await settle();
    await settle();

    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('says why the API refused', async () => {
    error.set('invalid');
    invoice.set(draft);
    await open('i1');
    expect(text('invoice-error')).toContain('Refusé.');
  });

  describe('products sent here by « Ajouter à… »', () => {
    const paper: ProductOption = {
      id: 'p2',
      reference: 'PAP-1',
      name: 'Papier',
      unitId: 'u1',
      unitPriceNet: '4.5000',
      defaultTaxComponentIds: ['t1'],
      tracking: 'none',
      active: true,
      mainPhotoId: null,
    };
    const quantityOf = (line: number) =>
      (q(`line-${line}-quantity`) as HTMLInputElement | null)?.value ?? null;
    /** The products read by id, which is how what was sent here is read; the line picker reads by words. */
    const readById = () =>
      facade.pickProducts.mock.calls
        .filter(([, asked]) => 'ids' in asked)
        .map(([, asked]) => asked);
    let navigate: ReturnType<typeof vi.spyOn>;

    beforeEach(() => {
      navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      facade.pickProducts.mockImplementation(async (_companyId: string, asked: PickAsked) =>
        'ids' in asked ? [...products, paper].filter((each) => asked.ids.includes(each.id)) : [],
      );
    });

    async function openWith(invoiceId: string | undefined, add: string | string[]): Promise<void> {
      fixture = TestBed.createComponent(InvoicePage);
      if (invoiceId !== undefined) fixture.componentRef.setInput('invoiceId', invoiceId);
      fixture.componentRef.setInput('add', add);
      await settle();
      await vi.waitFor(() => expect(readById()).not.toEqual([]));
      await settle();
      await settle();
    }

    it('puts them on an open draft as a scan would, unsaved, and the address forgets them', async () => {
      invoice.set(draft);
      await openWith('i1', ['p1', 'p2']);

      expect(readById()).toEqual([{ ids: ['p1', 'p2'] }]);
      // The product already on a line counts one more; another starts its own line, filled from the product.
      expect(quantityOf(0)).toBe('2');
      expect((q('line-1-description') as HTMLInputElement).value).toBe('Papier');
      expect(quantityOf(1)).toBe('1');
      expect(q('line-2')).toBeNull();
      expect(facade.revise).not.toHaveBeenCalled();
      expect(noticeToasts()).toEqual([{ key: 'documents.add_to.taken_in', params: { count: 2 } }]);
      // A reload of the address does not add them a second time.
      expect(navigate).toHaveBeenCalledWith(
        [],
        expect.objectContaining({ queryParams: { add: null }, replaceUrl: true }),
      );
      await settle();
      expect(readById()).toHaveLength(1);
    });

    it('leaves out a product switched off, which its save would refuse, and says so, but not one it already names', async () => {
      facade.pickProducts.mockImplementation(async (_companyId: string, asked: PickAsked) =>
        'ids' in asked
          ? [
              ...products.map((each) => ({ ...each, active: false })),
              paper,
              { ...paper, id: 'p3', reference: 'PAP-3', name: 'Papier retiré', active: false },
            ].filter((each) => asked.ids.includes(each.id))
          : [],
      );
      invoice.set(draft);
      fixture = TestBed.createComponent(InvoicePage);
      fixture.componentRef.setInput('invoiceId', 'i1');
      fixture.componentRef.setInput('add', ['p1', 'p3', 'p2']);
      await settle();
      await vi.waitFor(() => expect(readById()).not.toEqual([]));
      await settle();
      await settle();

      expect(quantityOf(0)).toBe('2');
      expect((q('line-1-description') as HTMLInputElement).value).toBe('Papier');
      expect(q('line-2')).toBeNull();
      expect(noticeToasts()).toEqual([
        { key: 'documents.add_to.taken_in', params: { count: 2 } },
        { key: 'documents.add_to.left_out_off', params: { count: 1 } },
      ]);
    });

    it('takes them in once, though the address asks again before it forgets them', async () => {
      invoice.set(draft);
      await openWith('i1', ['p2']);
      fixture.componentRef.setInput('add', ['p2']);
      await settle();
      await settle();

      expect(readById()).toHaveLength(1);
      expect(q('line-2')).toBeNull();
    });

    it('takes a product sent twice once', async () => {
      invoice.set(draft);
      await openWith('i1', ['p2', 'p2']);

      expect(readById()).toEqual([{ ids: ['p2'] }]);
      expect(quantityOf(1)).toBe('1');
      expect(q('line-2')).toBeNull();
    });

    it('prices each one as a scan, from the customer’s list', async () => {
      modulesOn.add('price_lists');
      facade.productPrice.mockResolvedValue({ unitPriceNet: '4.0000', priceListName: 'Gros' });
      invoice.set(draft);
      await openWith('i1', ['p2']);
      await vi.waitFor(() =>
        expect(facade.productPrice).toHaveBeenCalledWith('c1', 'p2', 'k1', '1'),
      );
      await settle();

      expect((q('line-1-price') as HTMLInputElement).value).toBe('4,000');
    });

    it('waits for the customer the draft names, whose regime says the taxes', async () => {
      let customerRead: () => void = () => undefined;
      const usual = facade.pickCustomers.getMockImplementation()!;
      onTestFinished(() => void facade.pickCustomers.mockImplementation(usual));
      facade.pickCustomers.mockImplementation(async (_companyId: string, asked: PickAsked) => {
        if (!('ids' in asked)) return customers;
        await new Promise<void>((resolve) => (customerRead = resolve));
        return customers.filter((each) => asked.ids.includes(each.id));
      });
      invoice.set(draft);
      fixture = TestBed.createComponent(InvoicePage);
      fixture.componentRef.setInput('invoiceId', 'i1');
      fixture.componentRef.setInput('add', ['p2']);
      await settle();
      await settle();
      expect(readById()).toEqual([]);

      customerRead();
      await vi.waitFor(() => expect(readById()).toEqual([{ ids: ['p2'] }]));
    });

    it('starts a new invoice with them in place of its empty line', async () => {
      await openWith(undefined, 'p2');

      expect((q('line-0-description') as HTMLInputElement).value).toBe('Papier');
      expect(q('line-1')).toBeNull();
    });

    it('names how many were not found, and takes the others', async () => {
      invoice.set(draft);
      await openWith('i1', ['gone', 'p2']);

      expect((q('line-1-description') as HTMLInputElement).value).toBe('Papier');
      expect(noticeToasts()).toEqual([
        { key: 'documents.add_to.taken_in', params: { count: 1 } },
        { key: 'documents.add_to.left_out', params: { count: 1 } },
      ]);
    });

    it('adds nothing to a document that is no longer a draft, and says why', async () => {
      invoice.set(issued);
      fixture = TestBed.createComponent(InvoicePage);
      fixture.componentRef.setInput('invoiceId', issued.id);
      fixture.componentRef.setInput('add', ['p2']);
      await settle();
      await vi.waitFor(() =>
        expect(noticeToasts()).toEqual([{ key: 'documents.add_to.not_draft' }]),
      );
      expect(readById()).toEqual([]);
      expect(navigate).toHaveBeenCalledWith(
        [],
        expect.objectContaining({ queryParams: { add: null } }),
      );
    });
  });

  describe('a scan on the screen', () => {
    const coffee = {
      productId: 'p1',
      reference: 'ART-1',
      name: 'Conception',
      isActive: true,
      code: '3017620422003',
      role: 'unit' as const,
      quantity: 1,
      lot: null,
      useBy: null,
      serial: null,
      unitPriceNet: '1.0000',
      unitPriceGross: '1.190',
      priceGross: '1.190',
      active: true,
      mainPhotoId: null,
    };

    const scanned = (code: string) => TestBed.inject(ScanBus).receive(code, 'wedge');
    const quantityOf = (line: number) =>
      (q(`line-${line}-quantity`) as HTMLInputElement | null)?.value ?? null;

    beforeEach(() => granted.add('product.read'));

    /** « Aucun produit » would be a lie: the reading got no answer, so the person scans again. */
    it('says a scan failed when its product could not be read, and adds no line', async () => {
      scans.named.mockResolvedValue(coffee);
      fixture = TestBed.createComponent(InvoicePage);
      await settle();
      facade.pickProducts.mockResolvedValueOnce(null as never);

      expect(await scanned('3017620422003')).toEqual({ kind: 'refused', key: 'scan.failed' });
      await settle();
      expect((q('line-0-description') as HTMLInputElement | null)?.value ?? '').toBe('');
    });

    it('starts a new document with the product a scan card sent here, once', async () => {
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      scans.named.mockResolvedValue(coffee);
      fixture = TestBed.createComponent(InvoicePage);
      fixture.componentRef.setInput('scan', '3017620422003');
      await settle();
      await vi.waitFor(() => expect(scans.named).toHaveBeenCalledWith('3017620422003'));
      await settle();

      expect((q('line-0-description') as HTMLInputElement).value).toBe('Conception');
      expect(q('line-1')).toBeNull();
      // The address forgets the scan, so a reload does not add it again.
      expect(navigate).toHaveBeenCalledWith(
        [],
        expect.objectContaining({ queryParams: { scan: null } }),
      );
      await settle();
      expect(scans.named).toHaveBeenCalledTimes(1);

      // Another code sent to the same page is played too.
      fixture.componentRef.setInput('scan', undefined);
      await settle();
      fixture.componentRef.setInput('scan', '5449000000996');
      await vi.waitFor(() => expect(scans.named).toHaveBeenLastCalledWith('5449000000996'));
    });

    it('counts a product already on a draft line like a till, and takes the count back on undo', async () => {
      invoice.set(draft);
      await open('i1');
      scans.named.mockResolvedValue(coffee);

      await scanned('3017620422003');
      const outcome = await scanned('3017620422003');
      await settle();

      expect(outcome).toMatchObject({ kind: 'done', key: 'scan.incremented' });
      expect(quantityOf(0)).toBe('3');
      expect(q('line-1')).toBeNull();

      TestBed.inject(ScanBus).undoLast();
      await settle();
      expect(quantityOf(0)).toBe('2');
    });

    it('adds a line for another product, filled from the product, a pack entering its pieces', async () => {
      invoice.set(draft);
      await open('i1');
      scans.named.mockResolvedValue({
        ...coffee,
        productId: 'p2',
        name: 'Papier',
        role: 'pack',
        quantity: 12,
      });
      facade.pickProducts.mockResolvedValueOnce([
        {
          id: 'p2',
          reference: 'PAP-1',
          name: 'Papier',
          unitId: 'u1',
          unitPriceNet: '4.5000',
          defaultTaxComponentIds: ['t1'],
          tracking: 'none',
          active: true,
          mainPhotoId: null,
        },
      ]);

      TestBed.inject(ScanBus).multiplier.set(2);
      const outcome = await scanned('13017620422000');
      await settle();

      expect(outcome).toMatchObject({
        kind: 'done',
        key: 'scan.added',
        params: { name: 'Papier' },
      });
      expect(facade.pickProducts).toHaveBeenCalledWith('c1', { ids: ['p2'] });
      expect(quantityOf(1)).toBe('24');
      expect((q('line-1-description') as HTMLInputElement).value).toBe('Papier');
      expect((q('line-1-price') as HTMLInputElement).value).toContain('4');
    });

    // docs/SPEC.md § 7, 2026-09-24 12:40 row 5: a line names the lot or serial sold.
    it('puts the serial a GS1 label names on the line, and starts a line for another', async () => {
      invoice.set({ ...draft, lines: [] });
      await open('i1');
      facade.pickProducts.mockResolvedValue([{ ...products[0], tracking: 'serial' }]);
      scans.named.mockResolvedValue({ ...coffee, lot: 'L-1', serial: 'SN-1' });

      await scanned('0103017620422003' + '21SN-1');
      await settle();
      expect((q('line-0-lot') as HTMLInputElement).value).toBe('SN-1');

      scans.named.mockResolvedValue({ ...coffee, lot: 'L-1', serial: 'SN-2' });
      await scanned('0103017620422003' + '21SN-2');
      await settle();
      expect(quantityOf(1)).toBe('1');
      expect((q('line-1-lot') as HTMLInputElement).value).toBe('SN-2');
    });

    it('refuses a serial already on a line instead of counting the same unit twice', async () => {
      invoice.set({ ...draft, lines: [] });
      await open('i1');
      facade.pickProducts.mockResolvedValue([{ ...products[0], tracking: 'serial' }]);
      scans.named.mockResolvedValue({ ...coffee, lot: null, serial: 'SN-1' });

      await scanned('0103017620422003' + '21SN-1');
      await settle();
      expect(await scanned('0103017620422003' + '21SN-1')).toMatchObject({
        kind: 'refused',
        key: 'scan.serial_present',
      });
      await settle();

      expect(quantityOf(0)).toBe('1');
      expect(q('line-1-lot')).toBeNull();
    });

    // docs/SPEC.md § 7, 2026-09-23 slice 6: the customer display.
    it('shows the customer display the line a scan went onto, priced taxes included, then the total once saved', async () => {
      invoice.set(draft);
      await open('i1');
      scans.named.mockResolvedValue(coffee);

      const outcome = await scanned('3017620422003');
      await settle();

      // A lent phone echoes what the customer pays, as the display does.
      expect(outcome).toMatchObject({ product: { name: 'Conception', unitPrice: '1.190' } });
      expect(display.show).toHaveBeenLastCalledWith({
        name: 'Conception',
        quantity: '2',
        unitPrice: '1.190',
        unitPriceNet: '1.0000',
      });

      invoice.set({ ...draft, total: '2.380' });
      await settle();
      expect(display.total).toHaveBeenLastCalledWith('2.380');
    });

    // A scanned line is priced as a picked one: the customer's list, for the quantity the scans have reached.
    it('starts a scanned line at the customer’s list price, and asks again when a scan adds to it', async () => {
      modulesOn.add('price_lists');
      facade.productPrice.mockResolvedValue({ unitPriceNet: '1700.0000', priceListName: 'Gros' });
      invoice.set({ ...draft, lines: [] });
      await open('i1');
      facade.pickProducts.mockResolvedValue(products);
      scans.named.mockResolvedValue(coffee);

      await scanned('3017620422003');
      await settle();
      expect(facade.productPrice).toHaveBeenLastCalledWith('c1', 'p1', 'k1', '1');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1700,000');
      expect(q('line-0-price-list')?.textContent).toContain('invoices.lines.price_list');

      await scanned('3017620422003');
      await settle();
      expect(facade.productPrice).toHaveBeenLastCalledWith('c1', 'p1', 'k1', '2');
    });

    it('prices from the list the line a scan card started a new document with', async () => {
      modulesOn.add('price_lists');
      facade.productPrice.mockResolvedValue({ unitPriceNet: '1700.0000', priceListName: 'Gros' });
      vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      facade.pickProducts.mockResolvedValue(products);
      scans.named.mockResolvedValue(coffee);
      fixture = TestBed.createComponent(InvoicePage);
      fixture.componentRef.setInput('scan', '3017620422003');
      await settle();
      await vi.waitFor(() => expect(scans.named).toHaveBeenCalledWith('3017620422003'));
      await settle();

      expect(facade.productPrice).toHaveBeenCalledWith('c1', 'p1', null, '1');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1700,000');
    });

    it('asks the list again for the count a scan taken back leaves', async () => {
      modulesOn.add('price_lists');
      facade.productPrice.mockResolvedValue({ unitPriceNet: '1700.0000', priceListName: 'Gros' });
      invoice.set({ ...draft, lines: [] });
      await open('i1');
      facade.pickProducts.mockResolvedValue(products);
      scans.named.mockResolvedValue(coffee);
      await scanned('3017620422003');
      await scanned('3017620422003');
      await settle();
      expect(facade.productPrice).toHaveBeenLastCalledWith('c1', 'p1', 'k1', '2');

      TestBed.inject(ScanBus).undoLast();
      await settle();
      expect(facade.productPrice).toHaveBeenLastCalledWith('c1', 'p1', 'k1', '1');
    });

    it('shows the customer display the line’s own price once its figures are worked out', async () => {
      invoice.set({ ...draft, lines: [] });
      await open('i1');
      facade.pickProducts.mockResolvedValue(products);
      scans.named.mockResolvedValue(coffee);
      facade.preview.mockResolvedValue({
        lines: [
          {
            amount: '1800.000',
            discount: '180.000',
            net: '1620.000',
            documentDiscount: '20.000',
            taxes: [{ code: 'TVA19', base: '1600.000', amount: '304.000' }],
            total: '1904.000',
            sentFrom: 0,
          },
        ],
        total: '1905.000',
        netToPay: '1905.000',
      });

      await scanned('3017620422003');
      expect(display.show).toHaveBeenLastCalledWith(
        expect.objectContaining({ unitPrice: '1.190' }),
      );
      await settle();
      await new Promise((resolve) => setTimeout(resolve, 0));
      await settle();

      expect(display.reprice).toHaveBeenLastCalledWith({
        name: 'Conception',
        quantity: '1',
        unitPrice: '1904.000',
        unitPriceNet: '1600.000',
        priced: 'line',
      });
    });

    it('shows the customer display what the sale comes to as typed, not as last saved', async () => {
      invoice.set(draft);
      await open('i1');
      scans.named.mockResolvedValue(coffee);
      facade.preview.mockResolvedValue({ lines: [], total: '3599.000', netToPay: '3599.000' });

      await scanned('3017620422003');
      await settle();
      await new Promise((resolve) => setTimeout(resolve, 0));
      await settle();

      expect(display.total).toHaveBeenLastCalledWith('3599.000');
    });

    it('empties the customer display when a scan is taken back, and when the sale leaves the screen', async () => {
      invoice.set(draft);
      await open('i1');
      scans.named.mockResolvedValue(coffee);
      await scanned('3017620422003');

      TestBed.inject(ScanBus).undoLast();
      expect(display.clear).toHaveBeenCalledTimes(1);

      fixture.destroy();
      expect(display.clear).toHaveBeenCalledTimes(2);
    });

    it('keeps the customer display when the count was typed since the scan, and says nothing was taken back', async () => {
      invoice.set(draft);
      await open('i1');
      scans.named.mockResolvedValue(coffee);
      await scanned('3017620422003');
      await settle();
      type('line-0-quantity', '5');
      await settle();

      TestBed.inject(ScanBus).undoLast();
      await settle();

      expect(quantityOf(0)).toBe('5');
      expect(display.clear).not.toHaveBeenCalled();
      expect(noticeToasts()).toEqual([
        { key: 'scan.undo_kept', params: { code: '3017620422003' } },
      ]);
    });

    it('keeps the customer display through the first save, which opens the sale at its own address', async () => {
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      await open(undefined);
      await pick('invoice-customer', 'CLI-2 · Méditerranée');
      scans.named.mockResolvedValue(coffee);
      await scanned('3017620422003');
      await settle();

      q('document-action-save')!.click();
      await vi.waitFor(() =>
        expect(navigate).toHaveBeenCalledWith(['/invoices', 'i9'], { replaceUrl: true }),
      );
      fixture.destroy();

      expect(display.clear).not.toHaveBeenCalled();
    });

    it('empties the customer display when the screen goes on to another document', async () => {
      invoice.set(draft);
      await open('i1');
      scans.named.mockResolvedValue(coffee);
      await scanned('3017620422003');
      await settle();
      expect(display.clear).not.toHaveBeenCalled();

      fixture.componentRef.setInput('invoiceId', 'i2');
      await settle();

      expect(display.clear).toHaveBeenCalledTimes(1);
    });

    it('offers to open the customer display on a draft', async () => {
      invoice.set(draft);
      await open('i1');
      const actions = TestBed.inject(ScreenActions).actions();
      const action = actions.find((each) => each.id === 'customer-display');
      expect(action?.shown).not.toBe(false);
      action?.run?.();
      expect(display.openWindow).toHaveBeenCalled();
    });

    it('refuses a product no longer sold, and leaves a code nobody holds to the card', async () => {
      invoice.set(draft);
      await open('i1');

      scans.named.mockResolvedValueOnce({ ...coffee, isActive: false });
      expect(await scanned('3017620422003')).toMatchObject({
        kind: 'refused',
        key: 'scan.retired',
      });
      scans.named.mockResolvedValueOnce(null);
      expect(await scanned('999999')).toEqual({ kind: 'unclaimed' });
      expect(quantityOf(0)).toBe('1');
    });

    it('leaves a scan to the card on an issued invoice, or for somebody who may not read the products', async () => {
      invoice.set(issued);
      await open('i1');
      scans.named.mockResolvedValue(coffee);
      expect(await scanned('3017620422003')).toEqual({ kind: 'unclaimed' });

      invoice.set(draft);
      granted.delete('product.read');
      await settle();
      expect(await scanned('3017620422003')).toEqual({ kind: 'unclaimed' });
      expect(scans.named).not.toHaveBeenCalled();
    });
  });

  // docs/SPEC.md § 7, the live line figures: worked out by the API's one calculator once typing rests, kept nowhere.
  describe('figures as typed', () => {
    const twice: PreviewBody = {
      lines: [
        {
          amount: '3600.000',
          discount: '0.000',
          net: '3600.000',
          documentDiscount: '0.000',
          taxes: [{ code: 'TVA19', base: '3600.000', amount: '684.000' }],
          total: '4284.000',
          sentFrom: 0,
        },
      ],
      subtotalNet: '3600.000',
      documentDiscount: '0.000',
      totalNet: '3600.000',
      taxes: [{ code: 'TVA19', rate: '19.000', base: '3600.000', amount: '684.000' }],
      totalTax: '684.000',
      fixedTaxes: [{ code: 'TIMBRE', amount: '1.000' }],
      total: '4285.000',
      withholdings: [{ code: 'RS1', rate: '1.000', base: '4285.000', amount: '42.850' }],
      netToPay: '4242.150',
    };

    /** Typing rests (the delay is nought here), the API answers, the screen draws it. */
    async function rested(): Promise<void> {
      await settle();
      await new Promise((resolve) => setTimeout(resolve, 0));
      for (let i = 0; i < 5; i++) await Promise.resolve();
      await settle();
    }

    it('works the draft out as it is typed, and shows each line and the totals as they would be saved', async () => {
      invoice.set(draft);
      await open('i1');
      await rested();
      facade.preview.mockResolvedValue(twice);

      type('line-0-quantity', '2');
      await rested();

      expect(facade.preview).toHaveBeenLastCalledWith(
        'c1',
        'i1',
        expect.objectContaining({
          customerId: 'k1',
          documentTaxComponentIds: ['s1'],
          lines: [expect.objectContaining({ quantity: '2', unitPriceNet: '1800.000' })],
        }),
      );
      expect(text('line-0-net')).toContain('3 600,000');
      expect(text('line-0-total')).toContain('4 284,000');
      expect(text('invoice-total')).toContain('4 285,000');
      expect(text('invoice-net-due')).toContain('4 242,150');
      expect(text('invoice-totals-note')).toContain('document_figures.as_typed');
    });

    it('leaves each line its own net when one above it is removed, before the figures answer', async () => {
      const [line] = draft.lines;
      const other = { ...line!, description: 'Pose', unitPriceNet: '40.0000', net: '40.000' };
      invoice.set({ ...draft, lines: [line!, other] });
      await open('i1');
      await rested();
      expect(text('line-1-net')).toContain('40,000');

      // The API refuses the draft being typed, so no figure comes: what is shown is the saved net.
      q('line-0-remove')!.click();
      await rested();

      expect(text('line-0-net')).toContain('40,000');
      expect(text('line-0-net')).not.toContain('1 800,000');
    });

    it('keeps each line’s figures with it when one above it is removed, until the API answers', async () => {
      const [line] = draft.lines;
      const other = { ...line!, description: 'Pose', unitPriceNet: '40.0000', net: '40.000' };
      const pose = { ...twice.lines![0]!, net: '40.000', total: '47.600', sentFrom: 1 };
      facade.preview.mockResolvedValue({ ...twice, lines: [twice.lines![0]!, pose] });
      invoice.set({ ...draft, lines: [line!, other] });
      await open('i1');
      await rested();
      expect(text('line-1-total')).toContain('47,600');

      facade.preview.mockReturnValue(new Promise(() => undefined));
      q('line-0-remove')!.click();
      await rested();

      expect(text('line-0-net')).toContain('40,000');
      expect(text('line-0-total')).toContain('47,600');
    });

    it('puts the figures on the lines kept when a credit note of part of an invoice gives no deposit back', async () => {
      const deposit = {
        ...draft.lines[0]!,
        productId: null,
        productReference: null,
        productName: null,
        productTracking: null,
        description: 'Acompte déjà facturé : facture F-2026-0003 du 07/10/2026',
        unitPriceNet: '500.0000',
        deductsInvoiceId: 'd1',
        section: null,
        net: '-500.000',
      };
      invoice.set({ ...draft, lines: [deposit, draft.lines[0]!] });
      await open('i1');
      await rested();
      // The API leaves the deposit line out: it answers the sold line alone, sent second.
      facade.preview.mockResolvedValue({ ...twice, lines: [{ ...twice.lines![0]!, sentFrom: 1 }] });

      type('line-1-quantity', '2');
      await rested();

      const [, , asked] = facade.preview.mock.lastCall!;
      expect(asked.lines).toHaveLength(2);
      expect(text('line-1-net')).toContain('3 600,000');
      expect(q('line-0-toggle')).toBeNull();
    });

    it('leaves a line not ready yet out, without figures, and works the others out', async () => {
      invoice.set(draft);
      await open('i1');
      facade.preview.mockResolvedValue(twice);
      q('line-add')!.click();
      await rested();

      const [, , asked] = facade.preview.mock.lastCall!;
      expect(asked.lines).toHaveLength(1);
      expect(q('line-0-toggle')).not.toBeNull();
      expect(q('line-1-toggle')).toBeNull();
    });

    it('shows the saved figures when the API refuses what is typed, never figures of something else', async () => {
      invoice.set(draft);
      await open('i1');
      facade.preview.mockResolvedValue(twice);
      type('line-0-quantity', '2');
      await rested();
      expect(text('invoice-total')).toContain('4 285,000');

      facade.preview.mockResolvedValue(null);
      type('line-0-quantity', '3');
      await rested();
      expect(q('line-0-toggle')).toBeNull();
      expect(text('invoice-total')).toContain('2 143,000');
      expect(text('invoice-totals-note')).toContain('invoices.totals.as_saved');
    });

    it('works the figures out again when a header field that changes them is typed', async () => {
      invoice.set(draft);
      await open('i1');
      await rested();
      facade.preview.mockClear();

      type('field-discountAmount', '100');
      await rested();
      expect(facade.preview).toHaveBeenLastCalledWith(
        'c1',
        'i1',
        expect.objectContaining({ discountAmount: '100' }),
      );
    });

    it("shows a credit note's discount and withholding taken off once, though they carry its sign", async () => {
      invoice.set({
        ...draft,
        type: 'credit_note',
        correctsInvoiceId: 'i0',
        documentDiscount: '-10.000',
        withholdings: [{ code: 'RS1', rate: '1.000', base: '-2133.000', amount: '-21.330' }],
      });
      await open('i1');
      await rested();

      const totals = text('invoice-totals');
      expect(totals).toContain('10,000');
      expect(totals).toContain('21,330');
      expect(totals).not.toMatch(/[−-]\s*[−-]/);
      expect(totals).not.toMatch(/[−-]\s*(10|21,330)/);
    });

    const leftOut = (reason: ChargeLeftOutReason, code = 'TIMBRE'): PreviewBody => ({
      ...twice,
      fixedTaxes: [],
      chargesLeftOut: [{ code, reason }],
    });

    it('says on a credit note leaving the stamp out that the note completing the invoice gives it back', async () => {
      const unstamped = leftOut('given_back_by_completing_note');
      // A withholding chosen beside it is never a fixed charge, and holds nothing back.
      invoice.set({
        ...draft,
        type: 'credit_note',
        correctsInvoiceId: 'i0',
        documentTaxComponentIds: ['s1', 'w1'],
      });
      await open('i1');
      // Said as it appears: the line arrives in a live region already on the page, empty until then.
      const announced = q('document-taxes-stamp-status')!;
      expect(announced.getAttribute('role')).toBe('status');
      expect(announced.textContent?.trim()).toBe('');
      facade.preview.mockResolvedValue(unstamped);
      type('line-0-quantity', '1');
      await rested();
      expect(text('document-taxes-stamp-held-back')).toContain('documents.left_out.given_back');
      expect(q('document-taxes-stamp-status')).toBe(announced);
      expect(announced.contains(q('document-taxes-stamp-held-back'))).toBe(true);
      // A screen reader on the field hears both lines, the one above it and the one that just appeared.
      const describedBy = (q('document-taxes')!.getAttribute('aria-describedby') ?? '').split(' ');
      expect(describedBy.map((id) => document.getElementById(id)?.dataset['testid'])).toEqual([
        'document-taxes-hint',
        'document-taxes-stamp-held-back',
      ]);

      // The note completing the invoice: the stamp is in its figures, nothing to say.
      facade.preview.mockResolvedValue(twice);
      type('line-0-quantity', '2');
      await rested();
      expect(q('document-taxes-stamp-held-back')).toBeNull();
      expect(q('document-taxes')!.getAttribute('aria-describedby')).toBe(
        q('document-taxes-hint')!.id,
      );

      // The API says why it is left out: kept by the country, or never charged by the invoice, nothing comes back, and
      // the reason itself is said; a withholding the invoice never withheld is said the same way.
      for (const [reason, code, quantity] of [
        ['kept', 'TIMBRE', '3'],
        ['not_charged', 'TIMBRE', '4'],
        ['not_charged', 'RS1', '6'],
      ] as const) {
        facade.preview.mockResolvedValue(leftOut(reason, code));
        type('line-0-quantity', quantity);
        await rested();
        expect(q('document-taxes-stamp-held-back')).toBeNull();
        const said = q(`document-taxes-left-out-${code}`)!;
        expect(said.textContent).toContain(`documents.left_out.${reason}`);
        expect(announced.contains(said)).toBe(true);
        expect(q('document-taxes')!.getAttribute('aria-describedby')).toContain(said.id);
      }

      // Only the stamp's own reason speaks for the stamp.
      facade.preview.mockResolvedValue(leftOut('given_back_by_completing_note', 'RS1'));
      type('line-0-quantity', '5');
      await rested();
      expect(q('document-taxes-stamp-held-back')).toBeNull();
    });

    it('says on an invoice under a chosen withholding’s threshold that it does not apply', async () => {
      invoice.set({ ...draft, documentTaxComponentIds: ['s1', 'w1'] });
      facade.preview.mockResolvedValue(leftOut('below_threshold', 'RS1'));
      await open('i1');
      await rested();
      expect(text('document-taxes-left-out-RS1')).toContain('documents.left_out.below_threshold');
    });

    // The two documents the API's « given back » never speaks for, one page a case: three pages in the case above
    // outran Vitest's five seconds under a gate's load.
    it.each([
      // A credit note with no stamp chosen holds none back.
      {
        document: 'a credit note with no stamp chosen',
        record: () => ({
          ...draft,
          type: 'credit_note' as const,
          correctsInvoiceId: 'i0',
          documentTaxComponentIds: [],
        }),
        quantity: '3',
      },
      // Nor does an invoice, whatever its figures say: it is giving nothing back.
      { document: 'an invoice', record: () => draft, quantity: '4' },
    ])(
      'says no stamp is held back on $document, whatever its figures say',
      async ({ record, quantity }) => {
        invoice.set(record());
        await open('i1');
        facade.preview.mockResolvedValue(leftOut('given_back_by_completing_note'));
        type('line-0-quantity', quantity);
        await rested();
        expect(q('document-taxes-stamp-held-back')).toBeNull();
      },
    );

    it('says what the discounts save as it is typed, and nothing when none is given', async () => {
      invoice.set(draft);
      await open('i1');
      await rested();
      facade.preview.mockResolvedValue({ ...twice, savings: '360.000' });
      type('line-0-quantity', '2');
      await rested();
      expect(text('invoice-savings')).toContain('360,000');

      facade.preview.mockResolvedValue({ ...twice, savings: '0.000' });
      type('line-0-quantity', '3');
      await rested();
      expect(q('invoice-savings')).toBeNull();
    });

    it('says nothing saved on a credit note, whose discounts give money back', async () => {
      invoice.set({
        ...draft,
        type: 'credit_note',
        correctsInvoiceId: 'i0',
        documentDiscount: '-10.000',
        savings: '-10.000',
      });
      await open('i1');
      await rested();

      expect(q('invoice-savings')).toBeNull();
    });

    it('asks nothing of a document that no longer changes', async () => {
      invoice.set(issued);
      await open('i1');
      await rested();
      expect(facade.preview).not.toHaveBeenCalled();
    });

    it('keeps working the figures out over another document, whose form is a new one', async () => {
      invoice.set(draft);
      await open('i1');
      fixture.componentRef.setInput('invoiceId', 'i2');
      invoice.set({ ...draft, id: 'i2' });
      await rested();
      facade.preview.mockClear();

      type('line-0-quantity', '4');
      await rested();
      expect(facade.preview).toHaveBeenLastCalledWith(
        'c1',
        'i2',
        expect.objectContaining({ lines: [expect.objectContaining({ quantity: '4' })] }),
      );
    });
  });

  it('asks once about what is typed before duplicating, and copies nothing for whoever stays', async () => {
    const asked = vi
      .spyOn(TestBed.inject(UnsavedChanges), 'confirmLeave')
      .mockReturnValue(of(false));
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    invoice.set(draft);
    await open('i1');
    type('field-customerReference', 'Saisi');
    await settle();
    const duplicate = TestBed.inject(ScreenActions)
      .actions()
      .find((each) => each.id === 'duplicate');

    duplicate!.run!();
    // Pressed again before the question is answered: the first press's question stands.
    duplicate!.run!();
    await settle();
    expect(asked).toHaveBeenCalledOnce();
    expect(facade.duplicate).not.toHaveBeenCalled();
    expect((q('field-customerReference') as HTMLInputElement).value).toBe('Saisi');

    facade.duplicate.mockResolvedValue({ ...draft, id: 'i2' });
    asked.mockReturnValue(of(true));
    duplicate!.run!();
    await settle();
    expect(facade.duplicate).toHaveBeenCalledWith('c1', 'i1');
    await vi.waitFor(() => expect(navigate).toHaveBeenCalled());
  });

  it('keeps what is typed, lines included, when an establishment is renamed elsewhere, its new name offered', async () => {
    invoice.set(draft);
    await open('i1');
    type('field-customerReference', 'BC-12');
    type('line-0-quantity', '7');
    await settle();

    optionsShown.set({
      ...options,
      establishments: [
        { id: 'e1', code: 'SIEGE', name: 'Siège de Sfax', isDefault: true, isActive: true },
        { id: 'e2', code: 'DEPOT', name: 'Dépôt', isDefault: false, isActive: true },
      ],
    });
    invoice.set({ ...draft });
    await settle();

    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-12');
    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('7');
    expect(q('field-establishmentId')?.textContent).toContain('Siège de Sfax');
  });

  it('keeps the customer picked and not saved yet when the draft is read again, and saves them', async () => {
    invoice.set(draft);
    await open('i1');
    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    facade.loadInvoice.mockImplementation(async () => {
      invoice.set({ ...draft, version: 2, customerReference: 'BC-7' });
    });

    await announceSaved('invoice', 'i1');
    await settle();

    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7');
    expect((q('invoice-customer') as HTMLInputElement).value).toBe('CLI-2 · Méditerranée');
    expect(q('field-conflict-customerId')).toBeNull();
    // A connection that came back reads the draft again too, with nobody's change to say.
    TestBed.inject(LiveChanges).reconnected();
    await settle();
    expect((q('invoice-customer') as HTMLInputElement).value).toBe('CLI-2 · Méditerranée');

    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).toHaveBeenCalledWith(
      'c1',
      'i1',
      expect.objectContaining({ customerId: 'k2', documentTaxComponentIds: ['s1', 'w1'] }),
      2,
    );
  });

  it('offers the customer another person saved beside the one picked here', async () => {
    invoice.set(draft);
    await open('i1');
    await pick('invoice-customer', 'CLI-2 · Méditerranée');
    facade.loadInvoice.mockImplementation(async () => {
      invoice.set({ ...draft, version: 2, customerId: 'k3', customerName: 'Ambassade' });
    });

    await announceSaved('invoice', 'i1');
    await settle();
    expect((q('invoice-customer') as HTMLInputElement).value).toBe('CLI-2 · Méditerranée');
    expect(q('field-conflict-customerId')?.textContent).toContain('live.customer_conflict');

    q('field-take-theirs-customerId')!.click();
    await settle();
    await settle();
    expect((q('invoice-customer') as HTMLInputElement).value).toBe('CLI-3 · Ambassade');
    expect(q('field-conflict-customerId')).toBeNull();
  });
});
