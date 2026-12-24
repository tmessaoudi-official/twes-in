// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { InvoicesApi, InvoicesRefused } from './invoices-api';
import type { InvoiceInput, InvoiceRow } from './invoices-types';
import { SILENT } from '../shared/feedback/activity-interceptor';
import { TextsParts } from '../shared/i18n/texts-part';

const input: InvoiceInput = {
  customerId: 'k1',
  establishmentId: 'e1',
  supplyDate: '2026-09-15',
  paymentTermsDays: 30,
  customerReference: 'PO-77',
  notesPrinted: 'Virement',
  notesInternal: null,
  receivedBy: null,
  discountAmount: null,
  operationCategory: null,
  purchaseAttestationNumber: null,
  purchaseAttestationDate: null,
  documentTaxComponentIds: null,
  lines: [
    {
      productId: 'p1',
      description: 'Conception',
      quantity: '1',
      unitId: 'u1',
      unitPriceNet: '1800',
      discountRate: '10',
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
};

const issued = {
  id: 'i1',
  type: 'invoice',
  correctsInvoiceId: null,
  deliveryNotes: [{ deliveryNoteId: 'n1', number: 'BL-2026-00004' }],
  number: 'FAC-2026-00045',
  status: 'partially_paid',
  customerId: 'k1',
  establishmentId: 'e1',
  issueDate: '2026-09-10',
  dueDate: '2026-10-10',
  supplyDate: null,
  paymentTermsDays: 30,
  customerReference: null,
  notesPrinted: null,
  notesInternal: null,
  discountAmount: null,
  documentTaxComponentIds: ['s1'],
  lines: [
    {
      productId: null,
      description: 'Campagne',
      quantity: '1.000',
      unitId: 'u1',
      unitPriceNet: '10000.0000',
      discountRate: null,
      discountAmount: '500.000',
      taxComponentIds: ['t1'],
      sourceDeliveryNoteLineId: 'dl1',
      sourceLeft: '2.500',
      productTracking: 'lot',
      lotCode: 'L-1',
      leftWithLineId: 'l0',
      alreadyOut: true,
      alreadyOutQuantity: '1.000',
      leftWithInvoice: { invoiceId: 'i0', number: 'FAC-2026-00001' },
      net: '10000.000',
    },
  ],
  subtotalNet: '10000.000',
  documentDiscount: '0.000',
  totalNet: '10000.000',
  taxes: [{ code: 'TVA', rate: '19.000', base: '10000.000', amount: '1900.000' }],
  totalTax: '1900.000',
  fixedTaxes: [{ code: 'TIMBRE', amount: '1.000' }],
  total: '11901.000',
  withholdings: [],
  netToPay: '11901.000',
  amountDue: '5951.000',
  amountPaid: '5950.000',
  amountCredited: '0.000',
  payments: [
    {
      id: 'y1',
      date: '2026-09-12',
      amount: '5950.000',
      method: 'transfer',
      reference: 'VIR 882104',
      notes: null,
      recordedBy: 'u9',
      createdAt: '2026-09-12T13:02:00+00:00',
    },
  ],
  customerSnapshot: { name: 'Groupe Carthage Médias' },
};

describe('InvoicesApi', () => {
  let api: InvoicesApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        // A refused save opens the texts its reasons are said in; their fetch is the texts part's own concern.
        { provide: TextsParts, useValue: { open: vi.fn(async () => undefined) } },
      ],
    });
    api = TestBed.inject(InvoicesApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads the home summary as the API works it out, the unknown aging bucket dropped', async () => {
    const pending = api.summary('c 1');
    http.expectOne('/api/companies/c%201/invoice-summary').flush({
      currency: 'TND',
      currencyScale: 3,
      today: '2026-09-21',
      outstanding: '3531.050',
      notYetDue: '1500.000',
      overdue: '2031.050',
      overdueCount: 3,
      oldestOverdueDays: 82,
      aging: [
        { bucket: 'not_due', params: {}, amount: '1500.000', count: 2 },
        { bucket: 'late_last', params: { after: 45 }, amount: '881.000', count: 1 },
        { bucket: 'someday', params: {}, amount: '1.000', count: 1 },
      ],
      toChase: [
        {
          invoiceId: 'i3',
          number: 'FAC-O3',
          customerName: 'Transports Sahel',
          dueDate: '2026-07-01',
          amountDue: '881.000',
          daysLate: 82,
        },
      ],
      toChaseCount: 4,
      toChaseAmount: '2331.050',
      collected: [{ month: '2026-09', amount: '800.000' }],
      vat: [
        { code: 'TVA19', rate: '19.000', name: 'TVA 19 %', amount: '171.000' },
        { code: 'TVA7', rate: '7.000', name: null, amount: '7.000' },
      ],
      vatTotal: '171.000',
      invoicedMonth: '1881.000',
      invoicedLastMonth: '1850.050',
      collectedMonth: '800.000',
      collectedLastMonth: '400.000',
      margin: '441.000',
      marginLastMonth: null,
      marginBasis: '1081.000',
      costsVisible: true,
      withheldMonth: '10.000',
      withheldLastMonth: '4.000',
    });
    const summary = await pending;
    expect(summary.aging.map((each) => [each.bucket, each.params])).toEqual([
      ['not_due', {}],
      ['late_last', { after: 45 }],
    ]);
    expect(summary.vat.map((tax) => tax.name)).toEqual(['TVA 19 %', null]);
    expect(summary).toMatchObject({
      today: '2026-09-21',
      oldestOverdueDays: 82,
      toChase: [{ invoiceId: 'i3', daysLate: 82 }],
      toChaseCount: 4,
      collected: [{ month: '2026-09', amount: '800.000' }],
      vatTotal: '171.000',
      invoicedMonth: '1881.000',
      collectedLastMonth: '400.000',
      margin: '441.000',
      marginLastMonth: null,
      costsVisible: true,
      withheldMonth: '10.000',
      withheldLastMonth: '4.000',
    });
  });

  it('reads the form options, taxes of every kind included', async () => {
    const retiredUnit = { id: 'u9', code: 'KGM', name: 'Kilogramme', decimals: 3 };
    const retiredTax = {
      id: 't9',
      code: 'TVA13',
      name: 'TVA 13 %',
      kind: 'percentage_line',
      family: 'vat',
      rate: '13',
      amount: null,
      threshold: null,
      isDefault: false,
    };
    const pending = api.options('c 1');
    http.expectOne('/api/companies/c%201/invoice-options').flush({
      currency: 'TND',
      currencyScale: 3,
      establishments: [{ id: 'e1', code: 'SIEGE', name: 'Siège', isDefault: true }],
      retiredUnits: [retiredUnit],
      retiredTaxes: [retiredTax],
      units: [{ id: 'u1', code: 'C62', name: 'Unité', decimals: 0 }],
      taxes: [
        {
          id: 's1',
          code: 'TIMBRE',
          name: 'Timbre fiscal',
          kind: 'fixed_document',
          family: 'stamp',
          rate: null,
          amount: '1.000',
          threshold: null,
          entersVatBase: false,
          isDefault: true,
        },
      ],
    });

    const options = await pending;
    expect(options.currencyScale).toBe(3);
    expect(options.retiredUnits).toEqual([retiredUnit]);
    expect(options.retiredTaxes).toEqual([retiredTax]);
    expect(options.establishments[0]?.code).toBe('SIEGE');
    expect(options.taxes[0]).toMatchObject({ kind: 'fixed_document', amount: '1.000' });
  });

  it('names the file of what the list shows, with its words, choices and order and no page', () => {
    const search = {
      page: 3,
      itemsPerPage: 50,
      q: ' fac ',
      status: ['overdue' as const, 'draft' as const],
      documentType: ['credit_note' as const],
      customerIds: ['k1', 'k2'],
      intervals: { 'issueDate.from': '2026-01-01', 'amountDue.max': '100.5' },
      order: { key: 'dueDate' as const, direction: 'desc' as const },
    };

    expect(decodeURIComponent(api.exportUrl('c/1', search, 'csv'))).toBe(
      '/api/companies/c/1/exports/invoices.csv?q=fac&status[]=overdue&status[]=draft&documentType[]=credit_note&customerId[]=k1&customerId[]=k2&issueDate[from]=2026-01-01&amountDue[max]=100.5&order[dueDate]=desc',
    );
  });

  it('asks a picker for the few a person means, and by id for the ones a document already names', async () => {
    const searched = api.pickCustomers('c1', { words: '  carth ' });
    const search = http.expectOne(
      (request) => request.url === '/api/companies/c1/invoice-options/customers',
    );
    expect(search.request.params.get('q')).toBe('carth');
    expect(search.request.params.has('ids[]')).toBe(false);
    search.flush([
      {
        id: 'k1',
        number: 'CLI-1',
        name: 'Carthage',
        excludedFamilies: ['stamp'],
        defaultDiscountRate: '5',
        defaultTaxComponentIds: ['w1'],
      },
    ]);
    expect((await searched)[0]).toMatchObject({ number: 'CLI-1', defaultDiscountRate: '5' });

    const named = api.pickProducts('c1', { ids: ['p1', 'p2'] });
    const resolve = http.expectOne(
      (request) => request.url === '/api/companies/c1/invoice-options/products',
    );
    // Asking for what a document names is not a search: the words are left out entirely.
    expect(resolve.request.params.getAll('ids[]')).toEqual(['p1', 'p2']);
    expect(resolve.request.params.has('q')).toBe(false);
    resolve.flush([
      {
        id: 'p1',
        reference: 'ART-1',
        name: 'Conception',
        unitId: 'u2',
        unitPriceNet: '1800.0000',
        defaultTaxComponentIds: [],
        tracking: 'serial',
        mainPhotoId: 'ph1',
      },
    ]);
    expect((await named)[0]).toMatchObject({
      reference: 'ART-1',
      tracking: 'serial',
      mainPhotoId: 'ph1',
    });
  });

  it('asks for nothing at all when a picker opens on no words, so the API answers its first few', async () => {
    const pending = api.pickCustomers('c1', { words: '   ' });
    const request = http.expectOne(
      (each) => each.url === '/api/companies/c1/invoice-options/customers',
    );
    expect(request.request.params.keys()).toEqual([]);
    request.flush([]);
    expect(await pending).toEqual([]);
  });

  it('reads an issued invoice with its snapshot name, figures and payments', async () => {
    const pending = api.invoice('c1', 'i1');
    http.expectOne('/api/companies/c1/invoices/i1').flush(issued);

    const invoice = await pending;
    expect(invoice.recordedCustomerName).toBe('Groupe Carthage Médias');
    expect(invoice.status).toBe('partially_paid');
    expect(invoice.amountDue).toBe('5951.000');
    expect(invoice.fixedTaxes).toEqual([{ code: 'TIMBRE', amount: '1.000' }]);
    expect(invoice.deliveryNotes).toEqual([{ deliveryNoteId: 'n1', number: 'BL-2026-00004' }]);
    expect(invoice.lines[0]).toMatchObject({
      discountRate: null,
      discountAmount: '500.000',
      sourceDeliveryNoteLineId: 'dl1',
      sourceLeft: '2.500',
      productTracking: 'lot',
      lotCode: 'L-1',
      leftWithLineId: 'l0',
      alreadyOut: true,
      alreadyOutQuantity: '1.000',
      leftWithInvoice: { invoiceId: 'i0', number: 'FAC-2026-00001' },
    });
    expect(invoice.payments[0]).toEqual({
      id: 'y1',
      date: '2026-09-12',
      amount: '5950.000',
      method: 'transfer',
      reference: 'VIR 882104',
      notes: null,
    });
  });

  it('reads whether a draft offers its cancel, an answer saying nothing offering it', async () => {
    const alone = api.invoice('c1', 'i1');
    http.expectOne('/api/companies/c1/invoices/i1').flush({ ...issued, offersCancel: false });
    expect(await alone).toMatchObject({ offersCancel: false });

    const unsaid = api.invoice('c1', 'i1');
    http.expectOne('/api/companies/c1/invoices/i1').flush({ ...issued, offersCancel: undefined });
    expect(await unsaid).toMatchObject({ offersCancel: true });
  });

  it('reads who received the goods and whether the customer’s invoices name them; a list row reads no rule', async () => {
    const named = api.invoice('c1', 'i1');
    http.expectOne('/api/companies/c1/invoices/i1').flush({
      ...issued,
      receivedBy: { name: 'Sami Trabelsi', contactId: 'ct1' },
      receiverRule: 'required',
    });
    expect(await named).toMatchObject({
      receivedBy: { name: 'Sami Trabelsi', contactId: 'ct1' },
      receiverRule: 'required',
    });

    const nobody = api.invoice('c1', 'i1');
    http.expectOne('/api/companies/c1/invoices/i1').flush({ ...issued, receivedBy: null });
    expect(await nobody).toMatchObject({ receivedBy: null, receiverRule: null });
  });

  it('asks the customer’s contacts « Reçu par » offers under the invoice’s own path, and sends the choice', async () => {
    const pending = api.receivers('c1', 'k 1');
    http
      .expectOne('/api/companies/c1/invoice-options/customers/k%201/receivers')
      .flush([{ contactId: 'ct1', name: 'Sami Trabelsi' }]);
    expect(await pending).toEqual([{ contactId: 'ct1', name: 'Sami Trabelsi' }]);

    const choice = { contactId: null, name: 'Mme Ben Salah', addToContacts: true };
    const created = api.create('c1', { ...input, receivedBy: choice });
    const post = http.expectOne('/api/companies/c1/invoices');
    expect(post.request.body.receivedBy).toEqual(choice);
    post.flush({ ...issued, status: 'draft', number: null });
    await created;
  });

  it('asks the API for one page of documents, with what it searches, narrows and sorts by', async () => {
    const pending = api.invoices('c1', {
      page: 2,
      itemsPerPage: 25,
      q: '  carthage  ',
      status: ['overdue', 'draft'],
      documentType: ['invoice', 'credit_note'],
      customerIds: ['cu1', 'cu2'],
      intervals: { 'dueDate.to': '2026-12-31', 'totalGross.min': '10' },
      order: { key: 'number', direction: 'desc' },
    });
    const request = http.expectOne(
      (candidate) => candidate.url === '/api/companies/c1/invoices' && candidate.method === 'GET',
    );
    expect(request.request.headers.get('Accept')).toBe('application/ld+json');
    expect(request.request.params.get('page')).toBe('2');
    expect(request.request.params.get('itemsPerPage')).toBe('25');
    // Trimmed, so a trailing space is not a different search.
    expect(request.request.params.get('q')).toBe('carthage');
    // Repeated parameters, one per value, which the API ORs; the ends of an interval keep API Platform's bracket form.
    expect(request.request.params.getAll('status[]')).toEqual(['overdue', 'draft']);
    expect(request.request.params.getAll('documentType[]')).toEqual(['invoice', 'credit_note']);
    expect(request.request.params.getAll('customerId[]')).toEqual(['cu1', 'cu2']);
    expect(request.request.params.get('dueDate[to]')).toBe('2026-12-31');
    expect(request.request.params.get('totalGross[min]')).toBe('10');
    expect(request.request.params.get('order[number]')).toBe('desc');
    request.flush({ member: [issued], totalItems: 48 });

    const page = await pending;
    expect(page.rows.map((row) => row.number)).toEqual(['FAC-2026-00045']);
    expect(page.total).toBe(48);
  });

  it("lists the drafts another document can be added to: the customer's invoices in that establishment", async () => {
    const row = (id: string, establishmentId: string | null, lines: number) =>
      ({
        id,
        establishmentId,
        total: '10.000',
        customerReference: id === 'd1' ? 'PO-7' : null,
        lines: Array.from({ length: lines }, () => ({})),
      }) as unknown as InvoiceRow;
    const listed = vi.spyOn(api, 'invoices').mockResolvedValue({
      rows: [row('d1', 'e1', 2), row('d2', 'e2', 1), row('d3', 'e1', 3)],
      total: 3,
    });

    expect(await api.openDraftsOf('c1', 'k1', 'e1')).toEqual([
      { id: 'd1', total: '10.000', lineCount: 2, customerReference: 'PO-7' },
      { id: 'd3', total: '10.000', lineCount: 3, customerReference: null },
    ]);
    // `invoice` alone: the list's kinds keep deposits and credit notes apart, neither of which takes other lines.
    expect(listed).toHaveBeenCalledWith('c1', {
      page: 1,
      itemsPerPage: 100,
      q: '',
      status: ['draft'],
      documentType: ['invoice'],
      customerIds: ['k1'],
      intervals: {},
      order: null,
    });
  });

  it('reads every page of those drafts, the establishment being kept from the rows read', async () => {
    const row = (id: string, establishmentId: string) =>
      ({
        id,
        establishmentId,
        total: '1.000',
        customerReference: null,
        lines: [],
      }) as unknown as InvoiceRow;
    const elsewhere = Array.from({ length: 100 }, (_, at) => row(`x${at}`, 'e2'));
    vi.spyOn(api, 'invoices').mockImplementation(async (_, search) => ({
      rows: search.page === 1 ? elsewhere : [row('d1', 'e1')],
      total: 101,
    }));

    const drafts = await api.openDraftsOf('c1', 'k1', 'e1');

    expect(drafts.map((draft) => draft.id)).toEqual(['d1']);
  });

  it('refuses a page that came without its total, rather than showing one page as the whole list', async () => {
    // An answer the page cannot read is its own fault, reported to the error log.
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const pending = api.invoices('c1', {
      page: 1,
      itemsPerPage: 25,
      q: '',
      status: [],
      documentType: [],
      customerIds: [],
      intervals: {},
      order: null,
    });
    const request = http.expectOne(
      (candidate) => candidate.url === '/api/companies/c1/invoices' && candidate.method === 'GET',
    );
    expect(request.request.params.has('q')).toBe(false);
    expect(request.request.params.has('status')).toBe(false);
    request.flush({ member: [issued] });
    await expect(pending).rejects.toThrow();
    expect(report).toHaveBeenCalledOnce();
    report.mockRestore();
  });

  // docs/SPEC.md § 7, 2026-09-26: « Factures »'s chips say how many each would list.
  it('asks how many documents each status would list, under the list’s own words, kind and customer', async () => {
    const pending = api.statusCounts('c1', {
      page: 2,
      itemsPerPage: 25,
      q: '  carthage  ',
      status: ['overdue'],
      documentType: ['invoice'],
      customerIds: ['cu1'],
      intervals: { 'issueDate.from': '2026-01-01' },
      order: { key: 'number', direction: 'desc' },
    });
    const request = http.expectOne(
      (candidate) =>
        candidate.url === '/api/companies/c1/invoice-status-counts' && candidate.method === 'GET',
    );
    expect(request.request.params.get('q')).toBe('carthage');
    expect(request.request.params.getAll('documentType[]')).toEqual(['invoice']);
    expect(request.request.params.getAll('customerId[]')).toEqual(['cu1']);
    // The chips narrow by status themselves, and a count has no page or order; the intervals narrow it as they do the page.
    expect(request.request.params.keys().sort()).toEqual([
      'customerId[]',
      'documentType[]',
      'issueDate[from]',
      'q',
    ]);
    const statuses = { draft: 1, issued: 3, overdue: 1, partially_paid: 1, paid: 0, cancelled: 0 };
    request.flush({ all: 5, statuses });

    expect(await pending).toEqual({ all: 5, statuses });
  });

  it('refuses counts that came without their figures, rather than showing none as nothing', async () => {
    // An answer the page cannot read is its own fault, reported to the error log.
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const pending = api.statusCounts('c1', {
      page: 1,
      itemsPerPage: 25,
      q: '',
      status: [],
      documentType: [],
      customerIds: [],
      intervals: {},
      order: null,
    });
    http.expectOne('/api/companies/c1/invoice-status-counts').flush({ all: 5 });
    await expect(pending).rejects.toThrow();
    expect(report).toHaveBeenCalledOnce();
    report.mockRestore();
  });

  it('drafts and revises with the input as the API takes it', async () => {
    const created = api.create('c1', input);
    const post = http.expectOne('/api/companies/c1/invoices');
    expect(post.request.method).toBe('POST');
    expect(post.request.body).toEqual(input);
    post.flush({ ...issued, status: 'draft', number: null });
    expect((await created).number).toBeNull();

    const revised = api.revise('c1', 'i1', input, 4);
    const put = http.expectOne('/api/companies/c1/invoices/i1');
    expect(put.request.method).toBe('PUT');
    expect(put.request.body).not.toHaveProperty('id');
    // The version the form stands on, which the API refuses once someone else saved a later one.
    expect(put.request.body).toEqual({ ...input, version: 4 });
    put.flush(issued);
    await revised;
  });

  it('issues, cancels and drafts a credit note through their own endpoints', async () => {
    for (const [call, path] of [
      [() => api.issue('c1', 'i1'), '/api/companies/c1/invoices/i1/issue'],
      [() => api.cancel('c1', 'i1'), '/api/companies/c1/invoices/i1/cancel'],
      [() => api.creditNote('c1', 'i1', 'Retour'), '/api/companies/c1/invoices/i1/credit-notes'],
    ] as const) {
      const pending = call();
      const request = http.expectOne(path);
      expect(request.request.method).toBe('POST');
      request.flush(issued);
      await pending;
    }
  });

  it('drafts a credit note with its reason, and reads the reason back', async () => {
    const drafted = api.creditNote('c1', 'i1', 'Retour de marchandise');
    const request = http.expectOne('/api/companies/c1/invoices/i1/credit-notes');
    expect(request.request.body).toEqual({ creditNoteReason: 'Retour de marchandise' });
    request.flush({ ...issued, type: 'credit_note', creditNoteReason: 'Retour de marchandise' });
    expect((await drafted).creditNoteReason).toBe('Retour de marchandise');

    const read = api.invoice('c1', 'i1');
    http.expectOne('/api/companies/c1/invoices/i1').flush(issued);
    expect((await read).creditNoteReason).toBeNull();
  });

  it('puts right who received an issued invoice’s goods, or names nobody', async () => {
    const corrected = api.correctReceiver('c1', 'i1', {
      contactId: null,
      name: 'Sami Trabelsi',
      addToContacts: false,
    });
    const request = http.expectOne('/api/companies/c1/invoices/i1/receiver');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({
      receivedBy: { contactId: null, name: 'Sami Trabelsi', addToContacts: false },
    });
    request.flush({ ...issued, receivedBy: { name: 'Sami Trabelsi', contactId: null } });
    expect((await corrected).receivedBy).toEqual({ name: 'Sami Trabelsi', contactId: null });

    const cleared = api.correctReceiver('c1', 'i1', null);
    const nobody = http.expectOne('/api/companies/c1/invoices/i1/receiver');
    expect(nobody.request.body).toEqual({ receivedBy: null });
    nobody.flush({ ...issued, receivedBy: null });
    expect((await cleared).receivedBy).toBeNull();
  });

  it('records and deletes a payment', async () => {
    const recorded = api.recordPayment('c1', 'i1', {
      date: '2026-09-12',
      amount: '5950.000',
      method: 'transfer',
      reference: null,
      notes: null,
    });
    const post = http.expectOne('/api/companies/c1/invoices/i1/payments');
    expect(post.request.method).toBe('POST');
    expect(post.request.body).toMatchObject({ amount: '5950.000', method: 'transfer' });
    post.flush({});
    await recorded;

    const deleted = api.deletePayment('c1', 'i1', 'y 1');
    const request = http.expectOne('/api/companies/c1/invoices/i1/payments/y%201');
    expect(request.request.method).toBe('DELETE');
    request.flush(null, { status: 204, statusText: 'No Content' });
    await deleted;
  });

  it('keeps what was paid beyond an invoice to the customer’s credit, under that invoice', async () => {
    const overpaid = { date: '2026-10-07', amount: '50', reference: 'VIR-9', notes: null };
    const kept = api.overpay('c1', 'i 1', overpaid);
    const post = http.expectOne('/api/companies/c1/invoices/i%201/overpayments');
    expect(post.request.method).toBe('POST');
    expect(post.request.body).toEqual(overpaid);
    post.flush(null, { status: 204, statusText: 'No Content' });
    await kept;
  });

  it('reads what an issued invoice still has to hand over, line by line, and the notes that hand it', async () => {
    const pending = api.invoice('c1', 'i1');
    http.expectOne('/api/companies/c1/invoices/i1').flush({
      ...issued,
      lines: [{ ...issued.lines[0], id: 'il1' }],
      deliveredBy: [{ deliveryNoteId: 'n9', number: 'BL-2026-00009', status: 'delivered' }],
      delivery: 'partly',
      deliveries: [
        {
          lineId: 'il1',
          quantity: '6.000',
          returned: '1.000',
          onNotes: '2.000',
          delivered: '2.000',
          left: '3.000',
        },
      ],
    });
    const invoice = await pending;
    expect(invoice.delivery).toBe('partly');
    expect(invoice.deliveredBy).toEqual([
      { deliveryNoteId: 'n9', number: 'BL-2026-00009', status: 'delivered' },
    ]);
    expect(invoice.deliveries).toEqual([
      {
        lineId: 'il1',
        description: 'Campagne',
        quantity: '6.000',
        returned: '1.000',
        onNotes: '2.000',
        delivered: '2.000',
        left: '3.000',
      },
    ]);

    const bare = api.invoice('c1', 'i2');
    http.expectOne('/api/companies/c1/invoices/i2').flush({ ...issued, id: 'i2' });
    expect(await bare, 'a reader of no notes is told of none').toMatchObject({
      deliveredBy: [],
      delivery: 'none',
      deliveries: [],
    });
  });

  it('drafts a delivery note of an issued invoice, whole or for the quantities given', async () => {
    // An answer the page cannot read is its own fault, reported to the error log.
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const whole = api.deliver('c1', 'i1', null);
    const all = http.expectOne('/api/companies/c1/invoices/i1/deliveries');
    expect(all.request.method).toBe('POST');
    expect(all.request.body).toEqual({ quantities: null });
    all.flush({ id: 'n1' });
    expect(await whole).toBe('n1');

    const part = api.deliver('c1', 'i1', { il1: '2' });
    const some = http.expectOne('/api/companies/c1/invoices/i1/deliveries');
    expect(some.request.body).toEqual({ quantities: { il1: '2' } });
    some.flush({ id: 'n2' });
    expect(await part).toBe('n2');

    for (const [status, code] of [
      [422, 'delivery_refused'],
      [409, 'conflict'],
      [404, 'not_found'],
    ] as const) {
      const refused = api.deliver('c1', 'i1', { il1: '99' });
      http
        .expectOne('/api/companies/c1/invoices/i1/deliveries')
        .flush({}, { status, statusText: 'Refused' });
      await expect(refused).rejects.toEqual(new InvoicesRefused(code));
    }

    const beyond = api.deliver('c1', 'i1', { il1: '99' });
    http.expectOne('/api/companies/c1/invoices/i1/deliveries').flush(
      {
        violations: [
          {
            propertyPath: 'quantities[il1]',
            message: 'x',
            payload: { reason: 'left_to_deliver', params: { quantity: '2.000' } },
          },
        ],
      },
      { status: 422, statusText: 'Refused' },
    );
    await expect(beyond).rejects.toMatchObject({
      code: 'delivery_refused',
      refusals: [
        { field: 'quantities[il1]', reason: 'left_to_deliver', params: { quantity: '2.000' } },
      ],
    });

    const nameless = api.deliver('c1', 'i1', null);
    http.expectOne('/api/companies/c1/invoices/i1/deliveries').flush({});
    await expect(nameless).rejects.toBeInstanceOf(InvoicesRefused);
    expect(report).toHaveBeenCalledOnce();
    report.mockRestore();
  });

  it('turns a refusal into a code the screen translates', async () => {
    for (const [status, code] of [
      [404, 'not_found'],
      [409, 'conflict'],
      [422, 'invalid'],
    ] as const) {
      const pending = api.issue('c1', 'i1');
      http
        .expectOne('/api/companies/c1/invoices/i1/issue')
        .flush({}, { status, statusText: 'Refused' });
      await expect(pending).rejects.toEqual(new InvoicesRefused(code));
    }
  });

  it('hands over the reason a 409 names for a move the invoice’s state refuses', async () => {
    const refused = api.cancel('c1', 'i1');
    http.expectOne('/api/companies/c1/invoices/i1/cancel').flush(
      {
        violations: [
          {
            propertyPath: '',
            message: 'x',
            payload: { reason: 'invoice_not_cancellable', params: { reference: 'FAC-2026-00001' } },
          },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(refused).rejects.toMatchObject({
      code: 'conflict',
      refusals: [
        { field: '', reason: 'invoice_not_cancellable', params: { reference: 'FAC-2026-00001' } },
      ],
    });
  });

  it('names each field a save was refused on, a line’s by its line', async () => {
    const refused = api.revise('c1', 'i1', input, 1);
    http.expectOne('/api/companies/c1/invoices/i1').flush(
      {
        detail: 'lines[0].quantity: The unit C62 counts with 0 decimals.',
        violations: [
          {
            propertyPath: 'lines[0].quantity',
            message: 'x',
            payload: { reason: 'quantity_decimals', params: { unit: 'C62', decimals: 0 } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );
    await expect(refused).rejects.toMatchObject({
      code: 'invalid',
      refusals: [
        {
          field: 'lines[0].quantity',
          reason: 'quantity_decimals',
          params: { unit: 'C62', decimals: 0 },
        },
      ],
    });
  });

  it('tells a save over a version saved since from a document no longer a draft', async () => {
    const changed = api.revise('c1', 'i1', input, 1);
    http
      .expectOne('/api/companies/c1/invoices/i1')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(changed).rejects.toEqual(new InvoicesRefused('record_changed'));
  });

  it('tells a customer that can no longer be invoiced from any other refusal, by the field the API named', async () => {
    const refused = api.duplicate('c1', 'i1');
    http
      .expectOne('/api/companies/c1/invoices/i1/duplicate')
      .flush(
        { detail: 'customerId: The customer CLI-0007 is deactivated.' },
        { status: 422, statusText: 'Unprocessable' },
      );
    await expect(refused).rejects.toEqual(new InvoicesRefused('customer_unavailable'));
  });

  it('names the setting a legal mention lacks, by the word the refusal leads with', async () => {
    for (const [detail, code] of [
      [
        'document.late_payment_rate: The mention fiscal.mention.fr.late_payment cannot be printed without it.',
        'missing_late_payment_rate',
      ],
      [
        'document.exemption_reference: The mention fiscal.mention.fr.exempt cannot be printed without it.',
        'missing_exemption_reference',
      ],
      [
        'mention.siren: The mention fiscal.mention.xx.new cannot be printed without it.',
        'missing_mention',
      ],
    ] as const) {
      const refused = api.issue('c1', 'i1');
      http
        .expectOne('/api/companies/c1/invoices/i1/issue')
        .flush({ detail }, { status: 422, statusText: 'Unprocessable' });
      await expect(refused).rejects.toEqual(new InvoicesRefused(code));
    }
  });

  it('names the party an invoice cannot name as the law asks, by the word the refusal leads with', async () => {
    for (const [detail, code] of [
      [
        'seller_identity: An invoice cannot name its seller without legalName, identifiers.matricule_fiscal.',
        'missing_seller_identity',
      ],
      [
        'customer_identity: An invoice cannot name its customer without billingAddressLine1.',
        'missing_customer_identity',
      ],
    ] as const) {
      const refused = api.issue('c1', 'i1');
      http
        .expectOne('/api/companies/c1/invoices/i1/issue')
        .flush({ detail }, { status: 422, statusText: 'Unprocessable' });
      await expect(refused).rejects.toEqual(new InvoicesRefused(code));
    }
  });

  it('tells a deposit refused for going beyond its quote, by the word the refusal leads with', async () => {
    const refused = api.issue('c1', 'i1');
    http.expectOne('/api/companies/c1/invoices/i1/issue').flush(
      {
        detail: 'deposit: The deposits of a quote never go beyond it: 462.000 net of tax is left.',
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    await expect(refused).rejects.toEqual(new InvoicesRefused('deposit_beyond_quote'));
  });

  it('tells a credit note refused for the money already paid from any other refusal, and sends where it goes', async () => {
    const refused = api.issue('c1', 'i1');
    http
      .expectOne('/api/companies/c1/invoices/i1/issue')
      .flush(
        { detail: 'excessTo: 600.000 of this credit note was already paid.' },
        { status: 422, statusText: 'Unprocessable' },
      );
    await expect(refused).rejects.toEqual(new InvoicesRefused('excess_to'));

    const elsewhere = api.issue('c1', 'i1');
    http
      .expectOne('/api/companies/c1/invoices/i1/issue')
      .flush({ detail: 'amount: nope' }, { status: 422, statusText: 'Unprocessable' });
    await expect(elsewhere).rejects.toEqual(new InvoicesRefused('invalid'));

    const issued = api.issue('c1', 'i1', 'refund');
    const request = http.expectOne((req) => req.url === '/api/companies/c1/invoices/i1/issue');
    expect(request.request.params.get('excessTo')).toBe('refund');
    expect(request.request.params.has('shortOfStock')).toBe(false);
    request.flush({ id: 'i1' });
    await issued;

    const confirmed = api.issue('c1', 'i1', undefined, true);
    const again = http.expectOne((req) => req.url === '/api/companies/c1/invoices/i1/issue');
    expect(again.request.params.get('shortOfStock')).toBe('confirmed');
    expect(again.request.params.has('excessTo')).toBe(false);
    again.flush({ id: 'i1' });
    await confirmed;
  });

  it('asks for the price a product sells at for a customer and a quantity', async () => {
    const price = api.productPrice('c1', 'p/1', 'k1', '10');

    const request = http.expectOne((req) => req.url === '/api/companies/c1/products/p%2F1/price');
    expect(request.request.params.get('customerId')).toBe('k1');
    expect(request.request.params.get('quantity')).toBe('10');
    request.flush({
      productId: 'p/1',
      unitPriceNet: '1500.0000',
      priceListId: 'l1',
      priceListName: 'Gros',
      minQuantity: '10.000',
    });

    expect(await price).toEqual({ unitPriceNet: '1500.0000', priceListName: 'Gros' });
  });

  it('asks for the price without a customer, and has none where the price cannot be read', async () => {
    const shelf = api.productPrice('c1', 'p1', null, '1');
    const request = http.expectOne((req) => req.url === '/api/companies/c1/products/p1/price');
    expect(request.request.params.has('customerId')).toBe(false);
    request.flush({
      productId: 'p1',
      unitPriceNet: '1800.0000',
      priceListId: null,
      priceListName: null,
      minQuantity: null,
    });
    expect(await shelf).toEqual({ unitPriceNet: '1800.0000', priceListName: null });

    const gone = api.productPrice('c1', 'p1', 'k1', '1');
    http
      .expectOne((req) => req.url === '/api/companies/c1/products/p1/price')
      .flush({}, { status: 404, statusText: 'Not Found' });
    expect(await gone).toBeNull();
  });

  it('names where a document is downloaded as a PDF', () => {
    expect(api.pdfUrl('c1', 'i 1')).toBe('/api/companies/c1/invoices/i%201/pdf');
  });

  it('names where a duplicate or an up-to-date copy is printed', () => {
    expect(api.pdfCopyUrl('c1', 'i 1', 'duplicate')).toBe(
      '/api/companies/c1/invoices/i%201/pdf/duplicate',
    );
    expect(api.pdfCopyUrl('c1', 'i1', 'current')).toBe('/api/companies/c1/invoices/i1/pdf/current');
  });

  it("asks what is typed would come to, quietly, on the draft's own path once it exists", async () => {
    const fresh = api.preview('c1', null, input);
    const asked = http.expectOne('/api/companies/c1/invoices/preview');
    expect(asked.request.method).toBe('POST');
    expect(asked.request.context.get(SILENT)).toBe(true);
    expect(asked.request.body).toMatchObject({ customerId: input.customerId });
    asked.flush({ total: '1.000' });
    expect(await fresh).toEqual({ total: '1.000' });

    const draft = api.preview('c1', 'i1', input);
    http.expectOne('/api/companies/c1/invoices/i1/preview').flush({ total: '2.000' });
    expect(await draft).toEqual({ total: '2.000' });
  });
});
