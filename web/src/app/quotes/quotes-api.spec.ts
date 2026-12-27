// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { InvoicesApi } from '../invoices/invoices-api';
import { QuotesApi, QuotesRefused } from './quotes-api';
import type { QuoteInput } from './quotes-types';
import { SILENT } from '../shared/feedback/activity-interceptor';
import { TextsParts } from '../shared/i18n/texts-part';
import { refusalBody } from '../shared/testing/refusal-body';

const input: QuoteInput = {
  customerId: 'k1',
  establishmentId: null,
  customerReference: 'RFQ-12',
  notesPrinted: null,
  notesInternal: null,
  discountAmount: '10',
  lines: [
    {
      productId: null,
      description: 'Pose',
      quantity: '1.5',
      unitId: 'u1',
      unitPriceNet: '40',
      discountRate: null,
      discountAmount: null,
      taxComponentIds: ['t1'],
    },
  ],
};

const SEARCH = {
  page: 1,
  itemsPerPage: 25,
  q: '',
  status: [],
  customerIds: [],
  intervals: {},
  order: null,
} as const;

/** A quote as the API answers it, with what a case changes. */
function raw(changes: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    id: 'q1',
    number: null,
    status: 'draft',
    expired: false,
    customerId: 'k1',
    customerName: 'Acme',
    customerSnapshot: null,
    lines: [
      {
        productId: 'p1',
        productReference: 'ART-001',
        productName: 'Tour CNC',
        description: 'Tour CNC',
        quantity: '2.000',
        unitId: 'u1',
        unitPriceNet: '1250.0000',
        discountRate: '10.000',
        taxComponentIds: ['t1', 't2'],
        net: '2250.000',
      },
    ],
    subtotalNet: '2250.000',
    documentDiscount: '0.000',
    taxes: [{ code: 'TVA19', rate: '19.000', base: '2250.000', amount: '427.500' }],
    totalTax: '427.500',
    total: '2677.500',
    attachmentCount: 0,
    ...changes,
  };
}

describe('QuotesApi', () => {
  let api: QuotesApi;
  let http: HttpTestingController;
  const invoices = { productPrice: vi.fn(), openDraftsOf: vi.fn() };

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: InvoicesApi, useValue: invoices },
        // A refused save opens the texts its reasons are said in; their fetch is the texts part's own concern.
        { provide: TextsParts, useValue: { open: vi.fn(async () => undefined) } },
      ],
    });
    invoices.productPrice.mockReset();
    api = TestBed.inject(QuotesApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads the number a draft would carry, and none once it is sent', async () => {
    const told = api.nextNumber('c1', 'q1');
    http
      .expectOne('/api/companies/c1/quotes/q1/next-number')
      .flush({ number: 'DEV-2026-10-00007' });
    expect(await told).toBe('DEV-2026-10-00007');

    const none = api.nextNumber('c1', 'q1');
    http
      .expectOne('/api/companies/c1/quotes/q1/next-number')
      .flush({ violations: [] }, { status: 409, statusText: 'Conflict' });
    expect(await none).toBeNull();
  });

  it('reads the options under the quote, not the invoice', async () => {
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
    http.expectOne('/api/companies/c%201/quote-options').flush({
      currency: 'TND',
      currencyScale: 3,
      establishments: [{ id: 'e1', code: '000', name: 'Siège', isDefault: true }],
      retiredUnits: [retiredUnit],
      retiredTaxes: [retiredTax],
      units: [{ id: 'u1', code: 'C62', name: 'Unité', decimals: 0 }],
      taxes: [],
    });
    const options = await pending;
    expect(options.currencyScale).toBe(3);
    expect(options.retiredUnits).toEqual([retiredUnit]);
    expect(options.retiredTaxes).toEqual([retiredTax]);
  });

  it('picks products from the quote options, by words or by ids', async () => {
    const byWords = api.pickProducts('c1', { words: 'tour' });
    http
      .expectOne(
        (request) =>
          request.url === '/api/companies/c1/quote-options/products' &&
          request.params.get('q') === 'tour',
      )
      .flush([
        {
          id: 'p1',
          reference: 'TOUR-1',
          name: 'Tour CNC',
          unitId: 'u1',
          unitPriceNet: '9000.0000',
          defaultTaxComponentIds: [],
          tracking: 'none',
          active: false,
          mainPhotoId: 'ph1',
        },
      ]);
    expect((await byWords).map((product) => product.mainPhotoId)).toEqual(['ph1']);
    expect((await byWords)[0]?.active).toBe(false);
    const byIds = api.pickCustomers('c1', { ids: ['k1'] });
    http
      .expectOne(
        (request) =>
          request.url === '/api/companies/c1/quote-options/customers' &&
          request.params.getAll('ids[]')?.join() === 'k1',
      )
      .flush([]);
    expect(await byIds).toEqual([]);
  });

  it('reads a quote into the lines the invoice editor reads: no delivery note, no lot, no deposit', async () => {
    const pending = api.quote('c1', 'q1');
    http.expectOne('/api/companies/c1/quotes/q1').flush(raw());
    const quote = await pending;
    expect(quote.lines[0]).toEqual({
      productId: 'p1',
      description: 'Tour CNC',
      quantity: '2.000',
      unitId: 'u1',
      unitPriceNet: '1250.0000',
      discountRate: '10.000',
      discountAmount: null,
      taxComponentIds: ['t1', 't2'],
      sourceDeliveryNoteLineId: null,
      sourceLeft: null,
      productReference: 'ART-001',
      productName: 'Tour CNC',
      productTracking: null,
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
      net: '2250.000',
    });
  });

  it('pages the list as JSON-LD and narrows it as asked', async () => {
    const pending = api.quotes('c1', {
      ...SEARCH,
      status: ['sent'],
      customerIds: ['k1'],
      intervals: { 'issueDate.from': '2026-10-01' },
      order: { key: 'validUntil', direction: 'asc' },
    });
    const request = http.expectOne((each) => each.url === '/api/companies/c1/quotes');
    expect(request.request.headers.get('Accept')).toBe('application/ld+json');
    expect(request.request.params.getAll('status[]')).toEqual(['sent']);
    expect(request.request.params.getAll('customerId[]')).toEqual(['k1']);
    expect(request.request.params.get('issueDate[from]')).toBe('2026-10-01');
    expect(request.request.params.get('order[validUntil]')).toBe('asc');
    request.flush({
      member: [raw({ status: 'sent', expired: true, invoiced: true })],
      totalItems: 1,
    });
    const page = await pending;
    expect(page.total).toBe(1);
    expect(page.rows[0]?.expired).toBe(true);
    expect(page.rows[0]?.invoiced).toBe(true);
  });

  it('creates a draft with the lines as typed', async () => {
    const pending = api.create('c1', input);
    const request = http.expectOne('/api/companies/c1/quotes');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual(input);
    request.flush(raw());
    expect((await pending).id).toBe('q1');
  });

  it('names each field a save was refused on, a line’s by its line', async () => {
    const refused = api.create('c1', input);
    http.expectOne('/api/companies/c1/quotes').flush(
      {
        violations: [
          {
            propertyPath: 'lines[0].discountAmount',
            message: 'x',
            payload: { reason: 'discount_rate_or_amount' },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );
    await expect(refused).rejects.toMatchObject({
      refusals: [
        { field: 'lines[0].discountAmount', reason: 'discount_rate_or_amount', params: {} },
      ],
    });
  });

  it('sends, cancels, invoices and duplicates with no body', async () => {
    for (const [call, path] of [
      [() => api.send('c1', 'q1'), 'send'],
      [() => api.cancel('c1', 'q1'), 'cancel'],
      [() => api.invoice('c1', 'q1'), 'invoice'],
      [() => api.duplicate('c1', 'q1'), 'duplicate'],
    ] as const) {
      const pending = call();
      const request = http.expectOne(`/api/companies/c1/quotes/q1/${path}`);
      expect(request.request.body).toBeNull();
      request.flush(raw());
      await pending;
    }
  });

  it("adds an accepted quote to a draft named in the path, and reads its customer's drafts through the invoices", async () => {
    const added = api.addToInvoice('c1', 'q1', 'i 7');
    const request = http.expectOne('/api/companies/c1/quotes/q1/invoices/i%207');
    expect([request.request.method, request.request.body]).toEqual(['POST', null]);
    request.flush(raw({ status: 'accepted', invoiceId: 'i 7' }));
    expect((await added).invoiceId).toBe('i 7');

    const stale = api.addToInvoice('c1', 'q1', 'i7');
    http
      .expectOne('/api/companies/c1/quotes/q1/invoices/i7')
      .flush({}, { status: 409, statusText: 'Conflict' });
    await expect(stale).rejects.toEqual(new QuotesRefused('conflict'));

    // The quote is on the screen: what went is the draft chosen.
    const gone = api.addToInvoice('c1', 'q1', 'i7');
    http
      .expectOne('/api/companies/c1/quotes/q1/invoices/i7')
      .flush({}, { status: 404, statusText: 'Not Found' });
    await expect(gone).rejects.toEqual(new QuotesRefused('draft_gone'));

    const drafts = [{ id: 'i7', total: '10.000', lineCount: 2, customerReference: null }];
    invoices.openDraftsOf.mockResolvedValue(drafts);
    expect(await api.draftsOf('c1', 'k1', 'e1')).toEqual(drafts);
    expect(invoices.openDraftsOf).toHaveBeenCalledWith('c1', 'k1', 'e1');
  });

  it('draws a deposit as a percentage or an amount, and reads the deposits the quote lists', async () => {
    const byShare = api.deposit('c1', 'q1', { percentage: '30' });
    const share = http.expectOne('/api/companies/c1/quotes/q1/deposit-invoices');
    expect(share.request.method).toBe('POST');
    expect(share.request.body).toEqual({ depositPercentage: '30', depositAmount: null });
    share.flush(
      raw({
        status: 'accepted',
        deposits: [
          { invoiceId: 'i1', number: null, status: 'draft', total: '803.250', stands: true },
        ],
      }),
    );
    expect((await byShare).deposits).toEqual([
      { invoiceId: 'i1', number: null, status: 'draft', total: '803.250', stands: true },
    ]);

    const byAmount = api.deposit('c1', 'q1', { amount: '500.000' });
    const amount = http.expectOne('/api/companies/c1/quotes/q1/deposit-invoices');
    expect(amount.request.body).toEqual({ depositPercentage: null, depositAmount: '500.000' });
    amount.flush(raw());
    expect((await byAmount).deposits).toEqual([]);
  });

  it('names a refused deposit, and invoicing past a draft deposit, for what they are', async () => {
    const deposit = api.deposit('c1', 'q1', { percentage: '99' });
    http
      .expectOne('/api/companies/c1/quotes/q1/deposit-invoices')
      .flush(refusalBody('depositPercentage'), { status: 422, statusText: 'Unprocessable' });
    await expect(deposit).rejects.toMatchObject({ code: 'deposit_refused' });

    const invoiced = api.invoice('c1', 'q1');
    http
      .expectOne('/api/companies/c1/quotes/q1/invoice')
      .flush(refusalBody('deposits'), { status: 422, statusText: 'Unprocessable' });
    await expect(invoiced).rejects.toMatchObject({ code: 'deposit_pending' });
  });

  it('reads what notes take and delivered of each line, and what is left of it', async () => {
    const pending = api.quote('c1', 'q1');
    http.expectOne('/api/companies/c1/quotes/q1').flush(
      raw({
        status: 'accepted',
        lines: [
          {
            id: 'ql1',
            description: 'Tour CNC',
            quantity: '10.000',
            unitId: 'u1',
            unitPriceNet: '1250.0000',
            taxComponentIds: [],
            net: '12500.000',
            onNotes: '4.500',
            delivered: '3.000',
            alreadyOut: '2.000',
          },
        ],
        deliveryNotes: [{ deliveryNoteId: 'n1', number: 'BL-2026-00004', status: 'validated' }],
        delivery: 'partly',
      }),
    );
    const quote = await pending;
    expect(quote.delivery).toBe('partly');
    expect(quote.deliveryNotes).toEqual([
      { deliveryNoteId: 'n1', number: 'BL-2026-00004', status: 'validated' },
    ]);
    expect(quote.deliveries).toEqual([
      {
        lineId: 'ql1',
        description: 'Tour CNC',
        quantity: '10.000',
        onNotes: '4.500',
        delivered: '3.000',
        alreadyOut: '2.000',
        left: '3.500',
      },
    ]);
  });

  it('leaves nothing of a line its notes take beyond what was quoted, never less than nothing', async () => {
    // A draft put back from the bin takes again what another note took meanwhile.
    const pending = api.quote('c1', 'q1');
    http.expectOne('/api/companies/c1/quotes/q1').flush(
      raw({
        status: 'accepted',
        lines: [
          {
            id: 'ql1',
            description: 'Tour CNC',
            quantity: '6.000',
            unitId: 'u1',
            unitPriceNet: '1250.0000',
            taxComponentIds: [],
            net: '7500.000',
            onNotes: '10.000',
            delivered: '6.000',
          },
        ],
      }),
    );
    expect((await pending).deliveries.map((line) => line.left)).toEqual(['0']);
  });

  it('delivers every line or the quantities given, and names a refusal for what it is', async () => {
    const whole = api.deliver('c1', 'q 1', null);
    const all = http.expectOne('/api/companies/c1/quotes/q%201/delivery-notes');
    expect(all.request.method).toBe('POST');
    expect(all.request.body).toEqual({ quantities: null });
    all.flush({ id: 'n9' });
    expect(await whole).toBe('n9');

    const part = api.deliver('c1', 'q1', { ql1: '2.5' });
    const some = http.expectOne('/api/companies/c1/quotes/q1/delivery-notes');
    expect(some.request.body).toEqual({ quantities: { ql1: '2.5' } });
    some.flush(refusalBody('quantities'), { status: 422, statusText: 'Unprocessable' });
    await expect(part).rejects.toMatchObject({ code: 'delivery_refused' });

    const beyond = api.deliver('c1', 'q1', { ql1: '9' });
    http.expectOne('/api/companies/c1/quotes/q1/delivery-notes').flush(
      {
        violations: [
          {
            propertyPath: 'quantities[ql1]',
            message: 'x',
            payload: { reason: 'left_to_deliver', params: { quantity: '1.000' } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    await expect(beyond).rejects.toMatchObject({
      code: 'delivery_refused',
      refusals: [
        { field: 'quantities[ql1]', reason: 'left_to_deliver', params: { quantity: '1.000' } },
      ],
    });

    for (const field of ['deposits', 'discountAmount']) {
      const kept = api.deliver('c1', 'q1', null);
      http
        .expectOne('/api/companies/c1/quotes/q1/delivery-notes')
        .flush(refusalBody(field), { status: 422, statusText: 'Unprocessable' });
      await expect(kept).rejects.toMatchObject({ code: 'delivery_whole' });
    }

    const done = api.deliver('c1', 'q1', null);
    http
      .expectOne('/api/companies/c1/quotes/q1/delivery-notes')
      .flush({ detail: 'Nothing is left' }, { status: 409, statusText: 'Conflict' });
    await expect(done).rejects.toEqual(new QuotesRefused('conflict'));
  });

  it("sends an empty answer day as none, the company's today", async () => {
    const accepted = api.accept('c1', 'q1', { answeredOn: ' ' });
    const accept = http.expectOne('/api/companies/c1/quotes/q1/accept');
    expect(accept.request.body).toEqual({ answeredOn: null, receivedBy: null });
    accept.flush(raw({ status: 'accepted' }));
    await accepted;

    const refused = api.refuse('c1', 'q1', { answeredOn: '2026-10-05', refusalReason: '  ' });
    const refuse = http.expectOne('/api/companies/c1/quotes/q1/refuse');
    expect(refuse.request.body).toEqual({
      answeredOn: '2026-10-05',
      refusalReason: null,
      receivedBy: null,
    });
    refuse.flush(raw({ status: 'refused' }));
    await refused;
  });

  it('sends who answered with the answer, and reads them back with the rule only a single quote carries', async () => {
    const receivedBy = { contactId: null, name: 'Sami Trabelsi', addToContacts: true };
    const accepted = api.accept('c1', 'q1', { answeredOn: '', receivedBy });
    const accept = http.expectOne('/api/companies/c1/quotes/q1/accept');
    expect(accept.request.body).toEqual({ answeredOn: null, receivedBy });
    accept.flush(
      raw({
        status: 'accepted',
        receivedBy: { name: 'Sami Trabelsi', contactId: 'kc9' },
        receiverRule: 'required',
      }),
    );
    expect(await accepted).toMatchObject({
      receivedBy: { name: 'Sami Trabelsi', contactId: 'kc9' },
      receiverRule: 'required',
    });

    const listed = api.quotes('c1', SEARCH);
    http
      .expectOne((request) => request.url === '/api/companies/c1/quotes')
      .flush({ member: [raw({ receivedBy: null, receiverRule: null })], totalItems: 1 });
    expect((await listed).rows[0]).toMatchObject({ receivedBy: null, receiverRule: null });
  });

  it('takes an answer back with nothing to send', async () => {
    const back = api.takeAnswerBack('c1', 'q1');
    const request = http.expectOne('/api/companies/c1/quotes/q1/take-answer-back');
    expect([request.request.method, request.request.body]).toEqual(['POST', null]);
    request.flush({ id: 'q1', status: 'sent' });
    expect((await back).status).toBe('sent');
  });

  it('puts who answered right, or names nobody, and reads the contacts a quote offers', async () => {
    const corrected = api.correctReceiver('c1', 'q1', {
      contactId: 'kc1',
      name: null,
      addToContacts: false,
    });
    const correct = http.expectOne('/api/companies/c1/quotes/q1/receiver');
    expect(correct.request.method).toBe('POST');
    expect(correct.request.body).toEqual({
      receivedBy: { contactId: 'kc1', name: null, addToContacts: false },
    });
    correct.flush(raw({ status: 'accepted', receivedBy: { name: 'Ahmed', contactId: 'kc1' } }));
    expect((await corrected).receivedBy).toEqual({ name: 'Ahmed', contactId: 'kc1' });

    const cleared = api.correctReceiver('c1', 'q1', null);
    const clear = http.expectOne('/api/companies/c1/quotes/q1/receiver');
    expect(clear.request.body).toEqual({ receivedBy: null });
    clear.flush(raw({ status: 'refused', receivedBy: null }));
    expect((await cleared).receivedBy).toBeNull();

    const contacts = api.receivers('c1', 'k1');
    http
      .expectOne('/api/companies/c1/quote-options/customers/k1/receivers')
      .flush([{ contactId: 'kc1', name: 'Ahmed' }]);
    expect(await contacts).toEqual([{ contactId: 'kc1', name: 'Ahmed' }]);
  });

  it('attaches a file as one multipart part named file', async () => {
    const file = new File(['%PDF-1.4'], 'signé.pdf', { type: 'application/pdf' });
    const pending = api.attach('c1', 'q1', file);
    const request = http.expectOne('/api/companies/c1/quotes/q1/attachments');
    expect((request.request.body as FormData).get('file')).toBeInstanceOf(File);
    request.flush({ id: 'a1', name: 'signé.pdf', mime: 'application/pdf', size: 8, createdAt: '' });
    expect((await pending).name).toBe('signé.pdf');
  });

  it('hands over the reason a 409 names for a move the quote’s state refuses', async () => {
    const refused = api.cancel('c1', 'q1');
    http.expectOne('/api/companies/c1/quotes/q1/cancel').flush(
      {
        violations: [
          {
            propertyPath: '',
            message: 'x',
            payload: { reason: 'quote_not_cancellable', params: { reference: 'DEV-2026-00001' } },
          },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(refused).rejects.toMatchObject({
      code: 'conflict',
      refusals: [
        { field: '', reason: 'quote_not_cancellable', params: { reference: 'DEV-2026-00001' } },
      ],
    });
  });

  it('names a refused file as such, and a refused field as invalid', async () => {
    const file = api.attach('c1', 'q1', new File(['x'], 'x.exe'));
    http
      .expectOne('/api/companies/c1/quotes/q1/attachments')
      .flush(refusalBody('file'), { status: 422, statusText: 'Unprocessable' });
    await expect(file).rejects.toMatchObject({ code: 'file_refused' });

    const full = api.restoreAttachment('c1', 'q1', 'a1');
    const restore = http.expectOne('/api/companies/c1/quotes/q1/attachments/a1/restore');
    expect(restore.request.method).toBe('POST');
    restore.flush(
      {
        violations: [
          {
            propertyPath: '',
            message: 'full',
            payload: { reason: 'too_many_files', params: { max: 10 } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    // The code's words say it; the reason's are an upload's, set aside as every restore reader does.
    await expect(full).rejects.toEqual(new QuotesRefused('files_full'));

    const revised = api.revise('c1', 'q1', input, 2);
    const put = http.expectOne('/api/companies/c1/quotes/q1');
    // The version the form stands on, which the API refuses once someone else saved a later one.
    expect(put.request.body).toEqual(expect.objectContaining({ version: 2 }));
    put.flush(refusalBody('lines'), { status: 422, statusText: 'Unprocessable' });
    await expect(revised).rejects.toMatchObject({ code: 'invalid' });

    const changed = api.revise('c1', 'q1', input, 1);
    http
      .expectOne('/api/companies/c1/quotes/q1')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(changed).rejects.toEqual(new QuotesRefused('record_changed'));

    const fixed = api.revise('c1', 'q1', input, 1);
    http
      .expectOne('/api/companies/c1/quotes/q1')
      .flush(null, { status: 409, statusText: 'Conflict' });
    await expect(fixed).rejects.toEqual(new QuotesRefused('conflict'));

    const customer = api.create('c1', input);
    http
      .expectOne('/api/companies/c1/quotes')
      .flush(refusalBody('customerId'), { status: 422, statusText: 'Unprocessable' });
    await expect(customer).rejects.toMatchObject({ code: 'customer_unavailable' });
  });

  it("asks a line's price where an invoice line asks it", async () => {
    invoices.productPrice.mockResolvedValue({ unitPriceNet: '9', priceListName: 'Gros' });
    expect(await api.productPrice('c1', 'p1', 'k1', '2')).toEqual({
      unitPriceNet: '9',
      priceListName: 'Gros',
    });
    expect(invoices.productPrice).toHaveBeenCalledWith('c1', 'p1', 'k1', '2');
  });

  it("asks what is typed would come to, quietly, on the draft's own path once it exists", async () => {
    const fresh = api.preview('c1', null, input);
    const asked = http.expectOne('/api/companies/c1/quotes/preview');
    expect(asked.request.method).toBe('POST');
    expect(asked.request.context.get(SILENT)).toBe(true);
    expect(asked.request.body).toMatchObject({ customerId: input.customerId });
    asked.flush({ total: '1.000' });
    expect(await fresh).toEqual({ total: '1.000' });

    const draft = api.preview('c1', 'q1', input);
    http.expectOne('/api/companies/c1/quotes/q1/preview').flush({ total: '2.000' });
    expect(await draft).toEqual({ total: '2.000' });
  });
});
