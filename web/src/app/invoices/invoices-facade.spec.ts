// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { QuietReads } from '../shared/feedback/quiet-reads';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { InvoicesApi, InvoicesRefused } from './invoices-api';
import { InvoicesFacade } from './invoices-facade';
import type { InvoiceInput, InvoiceOptions, InvoiceRow } from './invoices-types';
import { refusedFor } from '../shared/errors/said-already';
import { refusedByTheDemo } from '../shared/testing/said-answers';

const options: InvoiceOptions = {
  currency: 'TND',
  currencyScale: 3,
  operationCategory: false,
  lineDiscountAmountEntry: 'per_line' as const,
  establishments: [],
  retiredUnits: [],
  retiredTaxes: [],
  units: [],
  taxes: [],
};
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
  documentTaxComponentIds: [],
  lines: [],
  subtotalNet: '0.000',
  documentDiscount: '0.000',
  savings: null,
  totalNet: '0.000',
  taxes: [],
  totalTax: '0.000',
  fixedTaxes: [],
  total: '0.000',
  withholdings: [],
  netToPay: '0.000',
  amountDue: '0.000',
  amountPaid: '0.000',
  amountCredited: '0.000',
  payments: [],
};
const issued: InvoiceRow = { ...draft, number: 'FAC-1', status: 'issued', amountDue: '100.000' };
const input: InvoiceInput = {
  customerId: 'k1',
  establishmentId: 'e1',
  supplyDate: null,
  paymentTermsDays: null,
  customerReference: null,
  notesPrinted: null,
  notesInternal: null,
  receivedBy: null,
  discountAmount: null,
  operationCategory: null,
  purchaseAttestationNumber: null,
  purchaseAttestationDate: null,
  documentTaxComponentIds: [],
  lines: [],
};
const payment = {
  date: '2026-09-16',
  amount: '40.000',
  method: 'cash',
  reference: null,
  notes: null,
} as const;

describe('InvoicesFacade', () => {
  /** What a list asks for when nothing is typed or chosen. */
  const search = {
    page: 1,
    itemsPerPage: 25,
    q: '',
    status: [],
    documentType: [],
    customerIds: [],
    intervals: {},
    order: null,
  } as const;

  const api = {
    options: vi.fn(),
    invoices: vi.fn(),
    invoice: vi.fn(),
    create: vi.fn(),
    revise: vi.fn(),
    issue: vi.fn(),
    cancel: vi.fn(),
    creditNote: vi.fn(),
    customerCredit: vi.fn(),
    recordPayment: vi.fn(),
    overpay: vi.fn(),
    deletePayment: vi.fn(),
    pdfUrl: vi.fn(),
    summary: vi.fn(),
    statusCounts: vi.fn(),
    preview: vi.fn(),
  };
  let facade: InvoicesFacade;

  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset());
    api.options.mockResolvedValue(options);
    api.invoices.mockResolvedValue({ rows: [draft], total: 31 });
    api.invoice.mockResolvedValue(draft);
    TestBed.configureTestingModule({ providers: [{ provide: InvoicesApi, useValue: api }] });
    facade = TestBed.inject(InvoicesFacade);
  });

  it('reads the home summary, and says why when it cannot', async () => {
    const summary = { today: '2026-09-21', outstanding: '10.000' };
    api.summary.mockResolvedValueOnce(summary);
    await facade.loadSummary('c1');
    expect(api.summary).toHaveBeenCalledWith('c1');
    expect(facade.summary()).toEqual(summary);

    api.summary.mockRejectedValueOnce(new InvoicesRefused('not_found'));
    await facade.loadSummary('c1');
    expect(facade.summary()).toBeNull();
    expect(facade.error()).toBe('not_found');
  });

  it('reads one page of documents, with how many the search found in all', async () => {
    await facade.loadListContext('c1');
    expect(facade.options()).toEqual(options);

    await facade.loadPage('c1', search);
    expect(api.invoices).toHaveBeenCalledWith('c1', search);
    expect(facade.invoices()).toEqual([draft]);
    expect(facade.total()).toBe(31);
  });

  it('shows the answer to the latest search, whatever order the answers come back in', async () => {
    // Typing sends one search per keystroke; an earlier answer arriving late must not replace a later one.
    let settleFirst = (): void => {
      throw new Error('the first search was answered before it was sent');
    };
    api.invoices
      .mockReturnValueOnce(
        new Promise((resolve) => {
          settleFirst = () => resolve({ rows: [draft], total: 1 });
        }),
      )
      .mockResolvedValueOnce({ rows: [], total: 0 });

    const stale = facade.loadPage('c1', { ...search, q: 'car' });
    const latest = facade.loadPage('c1', { ...search, q: 'carthage' });
    await latest;
    settleFirst();
    await stale;

    expect(facade.invoices()).toEqual([]);
    expect(facade.total()).toBe(0);
  });

  it('shows the chips’ counts of the latest search, whatever order the answers come back in', async () => {
    const counts = (all: number) => ({
      all,
      statuses: { draft: 0, issued: all, overdue: 0, partially_paid: 0, paid: 0, cancelled: 0 },
    });
    let answerStale: (value: ReturnType<typeof counts>) => void = () => undefined;
    api.statusCounts
      .mockReturnValueOnce(new Promise((resolve) => (answerStale = resolve)))
      .mockResolvedValueOnce(counts(4));

    const stale = facade.loadStatusCounts('c1', search);
    const latest = facade.loadStatusCounts('c1', { ...search, q: 'carthage' });
    await latest;
    answerStale(counts(40));
    await stale;

    expect(facade.statusCounts()?.all).toBe(4);
  });

  it('reads the options alone for a new invoice', async () => {
    await facade.loadInvoice('c1', null);
    expect(api.invoice).not.toHaveBeenCalled();
    expect(facade.invoice()).toBeNull();
  });

  it('issues exactly what is on screen: the revision first, then the issue', async () => {
    const calls: string[] = [];
    api.revise.mockImplementation(async () => (calls.push('revise'), draft));
    api.issue.mockImplementation(async () => (calls.push('issue'), issued));

    expect(await facade.reviseAndIssue('c1', 'i1', input, 3, () => calls.push('revised'))).toEqual(
      issued,
    );
    expect(api.revise).toHaveBeenCalledWith('c1', 'i1', input, 3);
    // The form is told the save was kept before issuing answers, whatever issuing then says.
    expect(calls).toEqual(['revise', 'revised', 'issue']);
    expect(facade.invoice()).toEqual(issued);
  });

  it('does not issue when the revision is refused, and says why', async () => {
    api.revise.mockRejectedValue(new InvoicesRefused('invalid'));
    const revised = vi.fn();

    expect(await facade.reviseAndIssue('c1', 'i1', input, 3, revised)).toBeNull();
    expect(revised).not.toHaveBeenCalled();
    expect(api.issue).not.toHaveBeenCalled();
    expect(facade.error()).toBe('invalid');
  });

  it('keeps the fields a save was refused on until the next step, which the form says under each', async () => {
    const refused = [{ field: 'lines[0].quantity', reason: 'invalid_quantity', params: {} }];
    api.revise.mockRejectedValueOnce(new InvoicesRefused('invalid', refused));

    expect(await facade.revise('c1', 'i1', input, 3)).toBeNull();
    expect(facade.refusals()).toEqual(refused);

    api.revise.mockResolvedValueOnce(draft);
    await facade.revise('c1', 'i1', input, 3);
    expect(facade.refusals()).toEqual([]);
  });

  it('reads the invoice again after a payment is recorded or deleted, so its amount due is the API’s', async () => {
    api.invoice.mockResolvedValue(issued);
    expect(await facade.recordPayment('c1', 'i1', payment)).toEqual({ kept: undefined });
    expect(api.recordPayment).toHaveBeenCalledWith('c1', 'i1', payment);
    expect(facade.invoice()).toEqual(issued);

    expect(await facade.deletePayment('c1', 'i1', 'y1')).toBe(true);
    expect(api.deletePayment).toHaveBeenCalledWith('c1', 'i1', 'y1');
    expect(api.invoice).toHaveBeenCalledTimes(2);
  });

  it('keeps the invoice as it was when a payment is refused, said on the screen when no field is named', async () => {
    api.recordPayment.mockRejectedValue(new InvoicesRefused('invalid'));
    expect(await facade.recordPayment('c1', 'i1', payment)).toBeNull();
    expect(api.invoice).not.toHaveBeenCalled();
    expect(facade.error()).toBe('invalid');
  });

  it('hands the dialog a payment’s refused fields, and keeps them off the screen behind it', async () => {
    const above: FieldRefusal = {
      field: 'amount',
      reason: 'above_due',
      params: { amount: '5.000' },
    };
    api.recordPayment.mockRejectedValue(new InvoicesRefused('invalid', [above]));
    expect(await facade.recordPayment('c1', 'i1', payment)).toEqual({ refused: [above] });
    expect(facade.error()).toBeNull();
    expect(facade.refusals()).toEqual([]);

    api.overpay.mockRejectedValue(new InvoicesRefused('invalid', [above]));
    expect(
      await facade.overpay('c1', 'i1', {
        date: '2026-10-26',
        amount: '9',
        reference: null,
        notes: null,
      }),
    ).toEqual({ refused: [above] });
  });

  it('answers the credit note it drafted, which becomes the document on screen', async () => {
    const credit = { ...draft, id: 'cn1', type: 'credit_note' as const, correctsInvoiceId: 'i1' };
    api.creditNote.mockResolvedValue(credit);
    expect(await facade.creditNote('c1', 'i1', 'Retour')).toEqual({ kept: credit });
    expect(api.creditNote).toHaveBeenCalledWith('c1', 'i1', 'Retour');
    expect(facade.invoice()).toEqual(credit);
  });

  // docs/SPEC.md § 7, 2026-09-26: the list's sheet reads a document beside the one open on screen, never over it.
  it('reads a document for the sheet without making it the document on screen', async () => {
    await facade.loadInvoice('c1', 'i1');
    api.invoice.mockResolvedValueOnce(issued);
    expect(await facade.peek('c1', 'i2')).toEqual(issued);
    expect(api.invoice).toHaveBeenLastCalledWith('c1', 'i2');
    expect(facade.invoice()).toEqual(draft);

    api.invoice.mockRejectedValueOnce(new InvoicesRefused('not_found'));
    expect(await facade.peek('c1', 'gone')).toEqual({ failure: { unknown: 'not_found' } });
    expect(facade.error()).toBeNull();
    expect(facade.busy()).toBe(false);
  });

  it('reads the sheet’s document again: gone once the API says so, as it was read while it cannot be asked', async () => {
    api.invoice.mockResolvedValueOnce({ ...issued, version: 9 });
    expect(await facade.peekAgain('c1', issued)).toEqual({ ...issued, version: 9 });
    expect(api.invoice).toHaveBeenLastCalledWith('c1', issued.id);

    api.invoice.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));
    expect(await facade.peekAgain('c1', issued)).toBe(issued);
    api.invoice.mockRejectedValueOnce(new InvoicesRefused('not_found'));
    expect(await facade.peekAgain('c1', issued)).toEqual({ failure: { unknown: 'not_found' } });
    expect(facade.error()).toBeNull();
  });

  it.each([500, 429])(
    'keeps the sheet’s document as it was read when its re-read is answered %i, which says nothing of it',
    async (status) => {
      const answer = new HttpErrorResponse({ status });
      api.invoice.mockRejectedValueOnce(
        refusedFor(answer, new InvoicesRefused({ unknown: String(status) })),
      );

      expect(await facade.peekAgain('c1', issued)).toBe(issued);
    },
  );

  it('empties the sheet once the right to read the document is refused', async () => {
    const answer = new HttpErrorResponse({ status: 403 });
    api.invoice.mockRejectedValueOnce(refusedFor(answer, new InvoicesRefused({ unknown: '403' })));

    expect(await facade.peekAgain('c1', issued)).toEqual({ failure: { unknown: '403' } });
  });

  it('answers why a customer’s credit could not be read, never a credit of nothing', async () => {
    api.customerCredit.mockResolvedValueOnce('300.000');
    expect(await facade.customerCredit('c1', 'k1')).toBe('300.000');

    api.customerCredit.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));
    expect(await facade.customerCredit('c1', 'k1')).toEqual({ failure: 'network' });
    expect(facade.error()).toBeNull();
  });

  it('marks a step busy until it answers, even during a quiet reload or when a read ends first', async () => {
    let seen: boolean | null = null;
    api.cancel.mockImplementationOnce(() => {
      seen = facade.busy();
      return Promise.resolve(draft);
    });
    await TestBed.inject(QuietReads).quietly(() => facade.cancel('c1', 'i1'));
    expect(seen).toBe(true);
    expect(facade.busy()).toBe(false);

    let answer: (row: InvoiceRow) => void = () => undefined;
    api.cancel.mockReturnValue(new Promise<InvoiceRow>((resolve) => (answer = resolve)));
    api.options.mockResolvedValue(options);
    const cancelling = facade.cancel('c1', 'i1');
    await facade.loadListContext('c1');
    // The read the person asked for ended; the cancel is still on its way, so nothing may be pressed again.
    expect(facade.busy()).toBe(true);
    answer(draft);
    await cancelling;
    expect(facade.busy()).toBe(false);
  });

  it('names a network failure apart from a refusal', async () => {
    api.invoices.mockRejectedValue(new HttpErrorResponse({ status: 0 }));
    await facade.loadPage('c1', search);
    expect(facade.error()).toBe('network');
  });

  it('hands what is typed comes to, and takes a refusal of a draft being typed as no figures, not as an error', async () => {
    api.preview.mockResolvedValueOnce({ total: '1.000' });
    expect(await facade.preview('c1', 'i1', input)).toEqual({ total: '1.000' });
    expect(api.preview).toHaveBeenCalledWith('c1', 'i1', input);

    api.preview.mockRejectedValueOnce(new InvoicesRefused('invalid'));
    expect(await facade.preview('c1', null, input)).toBeNull();
    expect(facade.error()).toBeNull();
  });

  it("adds nothing of its own to the demo's refusal of a Factur-X file, which the toast has said", async () => {
    const facturX = vi.fn().mockRejectedValue(refusedByTheDemo(new InvoicesRefused('not_found')));
    Object.assign(api, { facturX });

    expect(await facade.facturX('c1', 'i1', 'xml')).toBeNull();
    expect(facade.error()).toBeNull();
  });

  // An open document still names its customer when its row cannot be read: a failure is not "nobody found".
  it('reads the customers an open document names, and answers a failed read with null, saying why', async () => {
    const pickCustomers = vi.fn().mockResolvedValueOnce([]);
    Object.assign(api, { pickCustomers });
    expect(await facade.readCustomers('c1', ['k1'])).toEqual([]);
    expect(pickCustomers).toHaveBeenCalledWith('c1', { ids: ['k1'] });

    pickCustomers.mockRejectedValueOnce(new InvoicesRefused('network'));
    expect(await facade.readCustomers('c1', ['k1'])).toBeNull();
    expect(facade.error()).toBe('network');
  });

  it('says a refused delivery with its own reason, never the one an earlier step left', async () => {
    const paid = [{ field: '', reason: 'invoice_paid', params: {} }];
    const delivered = [{ field: '', reason: 'invoice_delivered_whole', params: {} }];
    api.cancel.mockRejectedValue(new InvoicesRefused('conflict', paid));
    await facade.cancel('c1', 'i1');
    expect(facade.refusals()).toEqual(paid);

    const deliver = vi.fn().mockRejectedValue(new InvoicesRefused('conflict', delivered));
    Object.assign(api, { deliver });
    expect(await facade.deliver('c1', 'i1', null)).toBeNull();

    expect(facade.error()).toBe('conflict');
    expect(facade.refusals()).toEqual(delivered);
  });
});
