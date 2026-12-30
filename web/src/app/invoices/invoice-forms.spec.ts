// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  applyProduct,
  defaultDocumentTaxes,
  documentTaxOptions,
  invoiceForm,
  invoiceInput,
  invoiceListRows,
  invoiceSearch,
  invoiceValues,
  INVOICES_LIST,
  lineGroup,
  pickedProduct,
  sourceLeftOf,
  linesArray,
  paymentForm,
  paymentInput,
  shownStatus,
  daysLate,
  paidShare,
  stillOwed,
  dropRefusedLineTaxes,
  figuresReady,
  lineStock,
  handsGoods,
  goodsLeft,
  leftBefore,
  namesALot,
  quantityLeaving,
  takeCustomerDiscount,
} from './invoice-forms';
import { overpaymentForm } from './payments/overpayment-form';
import { FormArray } from '@angular/forms';
import { dirtyCount } from '../shared/form/dirty-count';
import type { LineGroup } from './invoice-forms';
import type {
  CustomerOption,
  InvoiceLine,
  InvoiceOptions,
  InvoiceRow,
  ProductOption,
} from './invoices-types';

const options: InvoiceOptions = {
  currency: 'TND',
  currencyScale: 3,
  establishments: [
    { id: 'e0', code: 'SFAX', name: 'Sfax', isDefault: false, isActive: true },
    { id: 'e1', code: 'SIEGE', name: 'Siège', isDefault: true, isActive: true },
  ],
  retiredUnits: [],
  retiredTaxes: [],
  units: [
    { id: 'u1', code: 'C62', name: 'Unité', decimals: 0 },
    { id: 'u2', code: 'HUR', name: 'Heure', decimals: 2 },
  ],
  taxes: [
    tax('t1', 'TVA19', 'percentage_line', 'vat', false),
    tax('f1', 'FODEC', 'percentage_line', 'levy', false),
    tax('s1', 'TIMBRE', 'fixed_document', 'stamp', true),
    tax('w1', 'RS1', 'withholding_total', 'withholding', false),
  ],
  operationCategory: false,
  lineDiscountAmountEntry: 'per_line',
};

/** What the picker answers, which is all the form ever knows about a customer or a product. */
const carthage: CustomerOption = {
  id: 'k1',
  number: 'CLI-1',
  name: 'Carthage',
  excludedFamilies: [],
  defaultDiscountRate: '5.000',
  defaultTaxComponentIds: ['w1'],
  asksPurchaseAttestation: false,
};
const embassy: CustomerOption = {
  id: 'k2',
  number: 'CLI-2',
  name: 'Ambassade',
  excludedFamilies: ['vat', 'stamp'],
  defaultDiscountRate: null,
  defaultTaxComponentIds: [],
  asksPurchaseAttestation: false,
};
const design: ProductOption = {
  id: 'p1',
  reference: 'ART-1',
  name: 'Conception',
  unitId: 'u2',
  unitPriceNet: '1800.0000',
  defaultTaxComponentIds: ['t1', 'f1'],
  tracking: 'none',
  active: true,
  mainPhotoId: null,
};

function tax(
  id: string,
  code: string,
  kind: InvoiceOptions['taxes'][number]['kind'],
  family: InvoiceOptions['taxes'][number]['family'],
  isDefault: boolean,
): InvoiceOptions['taxes'][number] {
  return {
    id,
    code,
    name: code,
    kind,
    family,
    rate: kind === 'fixed_document' ? null : '1',
    amount: kind === 'fixed_document' ? '1.000' : null,
    threshold: null,
    isDefault,
  };
}

function invoice(overrides: Partial<InvoiceRow> = {}): InvoiceRow {
  return {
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
    number: 'FAC-2026-00043',
    status: 'issued',
    customerId: 'k1',
    recordedCustomerName: 'Carthage SA',
    customerName: 'Carthage',
    establishmentId: 'e1',
    issueDate: '2026-08-14',
    dueDate: '2026-09-13',
    supplyDate: null,
    paymentTermsDays: 30,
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
    lines: [],
    subtotalNet: '1200.000',
    documentDiscount: '0.000',
    savings: null,
    totalNet: '1200.000',
    taxes: [],
    totalTax: '228.000',
    fixedTaxes: [],
    total: '1428.000',
    withholdings: [],
    netToPay: '1428.000',
    amountDue: '1428.000',
    amountPaid: '0.000',
    amountCredited: '0.000',
    payments: [],
    ...overrides,
  };
}

describe('invoice forms', () => {
  describe('shownStatus', () => {
    it('reads an issued or partly paid invoice past its due day as overdue', () => {
      expect(shownStatus(invoice(), '2026-09-16')).toBe('overdue');
      expect(shownStatus(invoice({ status: 'partially_paid' }), '2026-09-16')).toBe('overdue');
    });

    it('keeps the status on the due day itself and before it', () => {
      expect(shownStatus(invoice(), '2026-09-13')).toBe('issued');
      expect(shownStatus(invoice({ status: 'partially_paid' }), '2026-09-01')).toBe(
        'partially_paid',
      );
    });

    it('never reads a paid invoice, a draft or a credit note as overdue', () => {
      expect(shownStatus(invoice({ status: 'paid' }), '2027-01-01')).toBe('paid');
      expect(shownStatus(invoice({ status: 'draft', dueDate: null }), '2027-01-01')).toBe('draft');
      expect(shownStatus(invoice({ type: 'credit_note' }), '2027-01-01')).toBe('issued');
    });

    it('never reads an invoice issued with nothing left to pay as overdue', () => {
      expect(shownStatus(invoice({ amountDue: '0.000' }), '2027-01-01')).toBe('issued');
    });
  });

  // One rule for the record page's « Enregistrer un paiement » and the sheet's « Encaisser » (docs/SPEC.md § 7, 2026-09-26).
  describe('stillOwed', () => {
    it('is an issued or partly paid invoice with something left to collect', () => {
      expect(stillOwed(invoice())).toBe(true);
      expect(stillOwed(invoice({ status: 'partially_paid', amountDue: '0.500' }))).toBe(true);
    });

    it('is never a credit note, a draft, a settled or cancelled document, nor one whose due is zero', () => {
      expect(stillOwed(invoice({ type: 'credit_note' }))).toBe(false);
      expect(stillOwed(invoice({ status: 'draft' }))).toBe(false);
      expect(stillOwed(invoice({ status: 'paid', amountDue: '0.000' }))).toBe(false);
      expect(stillOwed(invoice({ status: 'cancelled' }))).toBe(false);
      expect(stillOwed(invoice({ amountDue: '0.000' }))).toBe(false);
      expect(stillOwed(invoice({ amountDue: '-0.000' }))).toBe(false);
      expect(stillOwed(null)).toBe(false);
    });
  });

  describe('daysLate', () => {
    it('counts the days since the due day, negative before it, across a month and a year', () => {
      expect(daysLate('2026-09-13', '2026-09-16')).toBe(3);
      expect(daysLate('2026-09-16', '2026-09-16')).toBe(0);
      expect(daysLate('2026-10-10', '2026-09-16')).toBe(-24);
      expect(daysLate('2026-12-30', '2027-01-02')).toBe(3);
    });

    it('counts whole days across a daylight saving change', () => {
      expect(daysLate('2026-03-28', '2026-03-30')).toBe(2);
      expect(daysLate('2026-10-24', '2026-10-26')).toBe(2);
    });
  });

  describe('paidShare', () => {
    const share = (amountPaid: string, netToPay = '1428.000') =>
      paidShare(invoice({ total: '1428.000', netToPay, amountPaid }));

    it('is the part of the net to pay that is paid, in whole percent, held between 0 and 100', () => {
      expect(share('714.000')).toBe(50);
      expect(share('0.000')).toBe(0);
      expect(share('1428.000')).toBe(100);
      expect(share('2000.000')).toBe(100);
      expect(share('0.000', '0.000')).toBe(0);
    });

    it('reaches the whole once all but what is withheld at source is paid', () => {
      expect(share('1000.000', '1000.000')).toBe(100);
      expect(share('500.000', '1000.000')).toBe(50);
    });
  });

  describe('invoiceSearch', () => {
    const query = {
      pageIndex: 0,
      pageSize: 25,
      query: '',
      filters: {} as Record<string, string>,
      sort: null,
    };

    it('asks for the page the list shows, numbered from one', () => {
      expect(invoiceSearch({ ...query, pageIndex: 2, pageSize: 50 })).toMatchObject({
        page: 3,
        itemsPerPage: 50,
      });
    });

    it('carries overdue through as a status, which the API answers on the company’s day', () => {
      // It is not a status a document holds; filtering on screen would filter one page instead of the list.
      expect(invoiceSearch({ ...query, filters: { status: 'overdue' } }).status).toEqual([
        'overdue',
      ]);
      expect(invoiceSearch({ ...query, filters: { status: 'paid' } }).status).toEqual(['paid']);
      expect(invoiceSearch({ ...query, filters: { status: 'nonsense' } }).status).toEqual([]);
    });

    it('combines statuses, kinds and customers, leaving out what the list does not offer', () => {
      const search = invoiceSearch({
        ...query,
        filters: {
          status: 'overdue,draft,nonsense',
          type: 'invoice,credit_note,deposit',
          customer:
            '01a11304-e8c9-75fd-a04c-ec517b121291,nope,01a11304-e8c9-75fd-a04c-ec517b121292',
        },
      });
      expect(search.status).toEqual(['draft', 'overdue']);
      expect(search.documentType).toEqual(['invoice', 'deposit', 'credit_note']);
      expect(search.customerIds).toEqual([
        '01a11304-e8c9-75fd-a04c-ec517b121291',
        '01a11304-e8c9-75fd-a04c-ec517b121292',
      ]);
    });

    it('keeps the ends of an interval that are a day or an amount, and drops the rest', () => {
      expect(
        invoiceSearch({
          ...query,
          filters: {
            'issueDate.from': '2026-02-30',
            'issueDate.to': '2026-03-31',
            'dueDate.from': '2026-01-01',
            'totalGross.min': '12.5',
            'totalGross.max': '-1',
            'amountDue.max': '1e3',
          },
        }).intervals,
      ).toEqual({
        'issueDate.to': '2026-03-31',
        'dueDate.from': '2026-01-01',
        'totalGross.min': '12.5',
      });
    });

    it('passes the kind of document and the sort the column names', () => {
      expect(invoiceSearch({ ...query, filters: { type: 'credit_note' } }).documentType).toEqual([
        'credit_note',
      ]);
      expect(invoiceSearch({ ...query, filters: { type: 'nonsense' } }).documentType).toEqual([]);
      expect(
        invoiceSearch({ ...query, sort: { column: 'issueDate', direction: 'desc' } }).order,
      ).toEqual({ key: 'issueDate', direction: 'desc' });
      // A column the API cannot sort by is left to the API's own order rather than sent as one it would refuse.
      expect(
        invoiceSearch({ ...query, sort: { column: 'total', direction: 'asc' } }).order,
      ).toBeNull();
    });
  });

  it('names each row by the issued name, else today’s customer, with its shown status', () => {
    const rows = invoiceListRows(
      [
        invoice(),
        invoice({ id: 'i2', status: 'draft', recordedCustomerName: null, dueDate: null }),
      ],
      '2026-09-16',
    );
    expect(rows.map((row) => [row.customer, row.shown])).toEqual([
      ['Carthage SA', 'overdue'],
      ['Carthage', 'draft'],
    ]);
  });

  it('filters the list by the shown status, overdue counted apart from issued', () => {
    const filter = INVOICES_LIST.filters?.find((each) => each.id === 'status');
    expect(filter?.options.map((option) => option.value)).toEqual([
      'draft',
      'issued',
      'overdue',
      'partially_paid',
      'paid',
      'cancelled',
    ]);
    const [row] = invoiceListRows([invoice()], '2026-09-16');
    expect(row && filter?.value(row)).toBe('overdue');
  });

  it('tells a deposit from an invoice in the kind each row shows and the list filters by', () => {
    const filter = INVOICES_LIST.filters?.find((each) => each.id === 'type');
    expect(filter?.options.map((option) => [option.value, option.label])).toEqual([
      ['invoice', 'invoices.types.invoice'],
      ['deposit', 'invoices.types.deposit'],
      ['credit_note', 'invoices.types.credit_note'],
    ]);
    const rows = invoiceListRows(
      [invoice(), invoice({ deposit: true }), invoice({ type: 'credit_note' })],
      '2026-09-16',
    );
    expect(rows.map((row) => [row.kind, filter?.value(row)])).toEqual([
      ['invoice', 'invoice'],
      ['deposit', 'deposit'],
      ['credit_note', 'credit_note'],
    ]);
  });

  it('gives a credit note no due day nor anything owed on a card, which only an issued invoice has', () => {
    const column = (id: string) => INVOICES_LIST.columns.find((candidate) => candidate.id === id);
    const [issued, credit, draft] = invoiceListRows(
      [
        invoice({ status: 'issued' }),
        invoice({ type: 'credit_note', status: 'issued' }),
        invoice({ status: 'draft', dueDate: null }),
      ],
      '2026-09-16',
    );
    for (const id of ['dueDate', 'amountDue']) {
      expect(column(id)?.shown?.(issued!)).toBe(true);
      expect(column(id)?.shown?.(credit!)).toBe(false);
      expect(column(id)?.shown?.(draft!)).toBe(false);
    }
  });

  it('offers the establishments, keeping the one a document already names, and asks the customer elsewhere', () => {
    const form = invoiceForm(options, invoice({ customerId: 'gone', establishmentId: 'closed' }));
    const fields = form.sections.flatMap((section) => section.fields);
    const establishment = fields.find((field) => field.id === 'establishmentId');
    expect(establishment?.options?.map((option) => option.value)).toContain('closed');
    // The customer is a picker on the page, never a field in this descriptor: a book is not a dropdown.
    expect(fields.map((field) => field.id)).not.toContain('customerId');
    expect(fields.map((field) => field.id)).toEqual(
      expect.arrayContaining(['supplyDate', 'paymentTermsDays', 'discountAmount', 'notesPrinted']),
    );
  });

  it('offers no establishment switched off but the one the document already names', () => {
    const closed: InvoiceOptions = {
      ...options,
      establishments: options.establishments.map((row) => ({ ...row, isActive: row.id !== 'e0' })),
    };
    const offered = (row: InvoiceRow | null) =>
      invoiceForm(closed, row)
        .sections.flatMap((section) => section.fields)
        .find((field) => field.id === 'establishmentId')
        ?.options?.map((option) => option.value);
    expect(offered(null)).toEqual(['e1']);
    expect(offered(invoice({ establishmentId: 'e0' }))).toEqual(['e0', 'e1']);
  });

  it('asks no document discount on a credit note, which gives back its share of its invoice’s', () => {
    const ids = (row: Parameters<typeof invoiceForm>[1]) =>
      invoiceForm(options, row).sections.flatMap((section) =>
        section.fields.map((field) => field.id),
      );
    expect(ids(invoice())).toContain('discountAmount');
    expect(ids(invoice({ type: 'credit_note' }))).not.toContain('discountAmount');
    const values = invoiceValues(invoice({ type: 'credit_note' }), options);
    delete values['discountAmount'];
    expect(invoiceInput(values, linesArray([], options, null), [], 'k1').discountAmount).toBeNull();
  });

  it('is told apart from another form by what it is of, which a picker would have made impossible', () => {
    // The descriptor is stringified to key the form; a search function in it could not be.
    expect(() => JSON.stringify(invoiceForm(options, invoice()))).not.toThrow();
  });

  it('starts a new invoice at the default establishment and the customer’s terms', () => {
    const values = invoiceValues(null, options);
    expect(values['establishmentId']).toBe('e1');
    expect(values['paymentTermsDays']).toBe('');
    expect(invoiceValues(invoice({ paymentTermsDays: 0 }), options)['paymentTermsDays']).toBe('0');
    const euros = { ...options, currencyScale: 2 };
    expect(invoiceValues(invoice({ discountAmount: '150.000' }), euros)['discountAmount']).toBe(
      '150.00',
    );
    expect(invoiceValues(invoice({ discountAmount: null }), euros)['discountAmount']).toBe('');
  });

  it('asks what the operations are only where the law does, « from the lines » first, and sends the choice', () => {
    const ids = (form: ReturnType<typeof invoiceForm>): string[] =>
      form.sections.flatMap((section) => section.fields.map((field) => field.id));
    expect(ids(invoiceForm(options, invoice()))).not.toContain('operationCategory');

    const french = { ...options, operationCategory: true };
    const field = invoiceForm(french, invoice())
      .sections.flatMap((section) => section.fields)
      .find((each) => each.id === 'operationCategory');
    expect(field?.kind).toBe('select');
    expect(field?.options?.map((option) => option.value)).toEqual([
      '',
      'goods',
      'services',
      'both',
    ]);
    expect(field?.hint).toBe('invoices.form.operations_hint');
    const credit = invoiceForm(french, invoice({ type: 'credit_note' }))
      .sections.flatMap((section) => section.fields)
      .find((each) => each.id === 'operationCategory');
    expect([credit?.readOnly, credit?.hint]).toEqual([
      true,
      'invoices.form.operations_credit_note_hint',
    ]);

    expect(invoiceValues(null, french)['operationCategory']).toBe('');
    const chosen = invoiceValues(invoice({ operationCategory: 'services' }), french);
    expect(chosen['operationCategory']).toBe('services');
    const lines = new FormArray<LineGroup>([]);
    expect(invoiceInput(chosen, lines, [], 'k1').operationCategory).toBe('services');
    expect(invoiceInput(invoiceValues(null, french), lines, [], 'k1').operationCategory).toBeNull();
    expect(
      invoiceInput(invoiceValues(null, options), lines, [], 'k1').operationCategory,
    ).toBeNull();
  });

  it('asks the purchase attestation only of a customer whose regime asks one, or a document keeping one, and sends both halves', () => {
    const fields = (form: ReturnType<typeof invoiceForm>) =>
      form.sections.flatMap((section) => section.fields);
    const ids = (form: ReturnType<typeof invoiceForm>): string[] =>
      fields(form).map((field) => field.id);
    const attestation = ['purchaseAttestationNumber', 'purchaseAttestationDate'];
    expect(ids(invoiceForm(options, null))).not.toContain(attestation[0]);
    expect(ids(invoiceForm(options, null, true))).toEqual(expect.arrayContaining(attestation));
    const kept = invoice({
      status: 'draft',
      purchaseAttestationNumber: 'AT-2026/41',
      purchaseAttestationDate: '2026-11-02',
    });
    expect(ids(invoiceForm(options, kept))).toEqual(expect.arrayContaining(attestation));
    const number = fields(invoiceForm(options, null, true)).find(
      (field) => field.id === attestation[0],
    );
    expect([number?.kind, number?.maxLength, number?.required]).toEqual(['text', 60, undefined]);
    // A credit note states its invoice's, which it corrects a sale made under.
    const credit = fields(invoiceForm(options, invoice({ type: 'credit_note' }), true)).filter(
      (field) => attestation.includes(field.id),
    );
    expect(credit.map((field) => field.readOnly)).toEqual([true, true]);

    const lines = new FormArray<LineGroup>([]);
    const values = invoiceValues(kept, options, true);
    expect([values[attestation[0]], values[attestation[1]]]).toEqual(['AT-2026/41', '2026-11-02']);
    const sent = invoiceInput(values, lines, [], 'k1');
    expect([sent.purchaseAttestationNumber, sent.purchaseAttestationDate]).toEqual([
      'AT-2026/41',
      '2026-11-02',
    ]);
    // Not asked, no value is kept for it, so the form counts nothing unsaved, and none is sent.
    expect(Object.keys(invoiceValues(null, options))).not.toContain(attestation[0]);
    const none = invoiceInput(invoiceValues(null, options), lines, [], 'k1');
    expect([none.purchaseAttestationNumber, none.purchaseAttestationDate]).toEqual([null, null]);
  });

  it('prefills the document taxes: the company’s defaults and the customer’s, less what its regime refuses', () => {
    expect(defaultDocumentTaxes(options, carthage)).toEqual(['s1', 'w1']);
    expect(defaultDocumentTaxes(options, embassy)).toEqual([]);
    expect(documentTaxOptions(options, embassy, ['s1']).map((each) => each.id)).toEqual([
      'w1',
      's1',
    ]);
  });

  describe('lines', () => {
    it('discounts a new line by the customer’s default rate', () => {
      expect(lineGroup(null, options, carthage).controls.discountRate.value).toBe('5');
      expect(lineGroup(null, options, null).controls.discountRate.value).toBe('');
    });

    it('takes the rate of the customer now named without its padding zeros, a typed one kept', () => {
      const lines = new FormArray<LineGroup>([
        lineGroup(null, options, embassy),
        lineGroup(null, options, embassy),
      ]);
      const typed = lines.controls[1]!.controls.discountRate;
      typed.setValue('7.5');
      typed.markAsDirty();
      takeCustomerDiscount(lines, embassy, carthage);
      expect(lines.controls.map((line) => line.controls.discountRate.value)).toEqual(['5', '7.5']);
      takeCustomerDiscount(lines, carthage, embassy);
      expect(lines.controls.map((line) => line.controls.discountRate.value)).toEqual(['', '7.5']);
    });

    it('starts a new line with the company’s default VAT, as the API charges a free line, less what the regime refuses', () => {
      const withDefaultVat: InvoiceOptions = {
        ...options,
        taxes: options.taxes.map((each) =>
          each.id === 't1' ? { ...each, isDefault: true } : each,
        ),
      };
      expect(lineGroup(null, withDefaultVat, null).controls.taxComponentIds.value).toEqual(['t1']);
      expect(lineGroup(null, withDefaultVat, carthage).controls.taxComponentIds.value).toEqual([
        't1',
      ]);
      expect(lineGroup(null, withDefaultVat, embassy).controls.taxComponentIds.value).toEqual([]);
      expect(lineGroup(null, options, null).controls.taxComponentIds.value).toEqual([]);
    });

    it('takes off a line the taxes a newly chosen customer’s regime refuses, and adds none', () => {
      const line = lineGroup(null, options, null);
      line.controls.taxComponentIds.setValue(['t1', 'f1']);

      dropRefusedLineTaxes(line, options, ['vat']);
      expect(line.controls.taxComponentIds.value).toEqual(['f1']);

      dropRefusedLineTaxes(line, options, []);
      expect(line.controls.taxComponentIds.value).toEqual(['f1']);
    });

    it('reads a tax or a unit switched off since as it reads one still offered', () => {
      const since = {
        ...options,
        units: [],
        retiredUnits: options.units,
        taxes: [],
        retiredTaxes: options.taxes,
      };
      const line = lineGroup(null, options, null);
      line.controls.taxComponentIds.setValue(['t1', 'f1']);
      dropRefusedLineTaxes(line, since, ['vat']);
      expect(line.controls.taxComponentIds.value).toEqual(['f1']);

      const counted = lineGroup(null, since, null);
      counted.patchValue({ unitId: 'u1', quantity: '1.5' });
      expect(counted.errors).toEqual({ quantityDecimals: true });
    });

    it('fills a line from its product, less the taxes the customer’s regime refuses', () => {
      const line = lineGroup(null, options, null);
      applyProduct(line, design, options, ['vat']);
      expect(line.getRawValue()).toMatchObject({
        productId: 'p1',
        productReference: 'ART-1',
        productName: 'Conception',
        description: 'Conception',
        unitId: 'u2',
        unitPriceNet: '1800.000',
        taxComponentIds: ['f1'],
      });
      // The line carries the product's own words, which is what lets the picker show it without the catalogue.
      expect(pickedProduct(line)).toEqual({ id: 'p1', code: 'ART-1', name: 'Conception' });
    });

    it('clears what a line named when no product is picked, leaving what was typed on it', () => {
      const line = lineGroup(null, options, null);
      applyProduct(line, design, options, []);
      line.controls.description.setValue('Conception, revue');
      applyProduct(line, null, options, []);
      expect(line.getRawValue()).toMatchObject({
        productId: '',
        productReference: '',
        productName: '',
        description: 'Conception, revue',
      });
      expect(pickedProduct(line)).toBeNull();
    });

    it('refuses a quantity finer than the unit counts and a discount above 100', () => {
      const line = lineGroup(null, options, null);
      line.patchValue({ unitId: 'u1', quantity: '1.5', discountRate: '120' });
      expect(line.hasError('quantityDecimals')).toBe(true);
      expect(line.controls.discountRate.invalid).toBe(true);
      line.patchValue({ unitId: 'u2', discountRate: '12.5' });
      expect(line.hasError('quantityDecimals')).toBe(false);
      expect(line.controls.discountRate.valid).toBe(true);
    });

    it('discounts a line by a rate or by an amount, one at a time, never more than the line', () => {
      const lines = linesArray([], options, carthage);
      const line = lines.at(0);
      line.patchValue({ description: 'Vis', unitId: 'u1', quantity: '3', unitPriceNet: '50' });
      expect(line.controls.discountRate.value).toBe('5');

      // Switching to an amount drops the rate, so the API is never sent both.
      line.controls.discountKind.setValue('amount');
      expect(line.controls.discountRate.value).toBe('');
      line.patchValue({ discountAmount: ' 20 ' });
      expect(figuresReady(line)).toBe(true);
      expect(invoiceInput(invoiceValues(null, options), lines, [], 'k1').lines[0]).toMatchObject({
        discountRate: null,
        discountAmount: '20',
      });

      // The line comes to 3 × 50: the whole of it may be taken off, not a thousandth more.
      line.patchValue({ discountAmount: '150.001' });
      expect(line.hasError('discountAboveLine')).toBe(true);
      expect(figuresReady(line)).toBe(false);
      line.patchValue({ discountAmount: '150' });
      expect(line.hasError('discountAboveLine')).toBe(false);
      // No finer than the currency counts, nor below zero.
      line.patchValue({ discountAmount: '1.2345' });
      expect(line.controls.discountAmount.invalid).toBe(true);
      line.patchValue({ discountAmount: '-1' });
      expect(line.controls.discountAmount.invalid).toBe(true);

      line.controls.discountKind.setValue('rate');
      expect(line.controls.discountAmount.value).toBe('');
      line.patchValue({ discountRate: '10' });
      expect(invoiceInput(invoiceValues(null, options), lines, [], 'k1').lines[0]).toMatchObject({
        discountRate: '10',
        discountAmount: null,
      });
    });

    it('compares a discount with its line as the API rounds the line, at the currency’s scale', () => {
      const line = lineGroup(null, options, null);
      // 3 × 0.3335 is 1.0005, which the line comes to as 1.001.
      line.patchValue({ unitId: 'u1', quantity: '3', unitPriceNet: '0.3335' });
      line.controls.discountKind.setValue('amount');
      line.patchValue({ discountAmount: '1.001' });
      expect(line.hasError('discountAboveLine')).toBe(false);
      line.patchValue({ discountAmount: '1.002' });
      expect(line.hasError('discountAboveLine')).toBe(true);
    });

    it('reads a line discounted by an amount back as one, at the currency’s scale', () => {
      const lines = linesArray(
        [
          {
            productId: null,
            description: 'Palette',
            quantity: '2.000',
            unitId: 'u1',
            unitPriceNet: '35.0000',
            discountRate: null,
            discountAmount: '7.500',
            taxComponentIds: [],
            sourceDeliveryNoteLineId: null,
            sourceLeft: null,
            productReference: null,
            productName: null,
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
            net: '62.500',
          },
        ],
        { ...options, currencyScale: 2 },
        null,
      );
      expect(lines.at(0).controls.discountKind.value).toBe('amount');
      expect(lines.at(0).controls.discountAmount.value).toBe('7.50');
      expect(lines.at(0).valid).toBe(true);
    });

    describe('a company typing line discounts per unit', () => {
      const perUnit: InvoiceOptions = { ...options, lineDiscountAmountEntry: 'per_unit' };
      const stored = (
        quantity: string,
        discountAmount: string,
        creditedLineId: string | null = null,
      ) => ({
        productId: null,
        description: 'Gobelet',
        quantity,
        unitId: 'u1',
        unitPriceNet: '10.0000',
        discountRate: null,
        discountAmount,
        taxComponentIds: [],
        sourceDeliveryNoteLineId: null,
        sourceLeft: null,
        productReference: null,
        productName: null,
        productTracking: null,
        lotCode: null,
        returned: false,
        takesGoodsBack: false,
        deductsInvoiceId: null,
        section: null,
        creditedLineId,
        givesDiscountBack: creditedLineId !== null,
        leftWithLineId: null,
        alreadyOut: false,
        alreadyOutQuantity: null,
        leftWithInvoice: null,
        net: '0.000',
      });
      const sent = (lines: ReturnType<typeof linesArray>) =>
        invoiceInput(invoiceValues(null, perUnit), lines, [], 'k1').lines.map(
          ({ discountRate, discountAmount }) => ({ discountRate, discountAmount }),
        );

      it('sends what is taken off each unit times the quantity, the whole line’s, following the quantity', () => {
        const lines = linesArray([], perUnit, null);
        const line = lines.at(0);
        line.patchValue({
          description: 'Gobelet',
          unitId: 'u1',
          quantity: '4',
          unitPriceNet: '10',
        });
        line.controls.discountKind.setValue('unit_amount');
        line.patchValue({ discountUnitAmount: '1.5' });
        expect(figuresReady(line)).toBe(true);
        expect(sent(lines)).toEqual([{ discountRate: null, discountAmount: '6.000' }]);

        // Each unit is what was typed: one more unit, one more 1.5 off.
        line.patchValue({ quantity: '5' });
        expect(sent(lines)).toEqual([{ discountRate: null, discountAmount: '7.500' }]);
      });

      it('rounds the line’s discount to the currency as the API rounds the line, and never past the line', () => {
        const line = lineGroup(null, perUnit, null);
        line.patchValue({ unitId: 'u1', quantity: '3', unitPriceNet: '10' });
        line.controls.discountKind.setValue('unit_amount');
        // 3 × 0.3335 is 1.0005: half away from zero, 1.001.
        line.patchValue({ discountUnitAmount: '0.3335' });
        expect(line.controls.discountAmount.value).toBe('1.001');
        line.patchValue({ discountUnitAmount: '10' });
        expect(line.hasError('discountAboveLine')).toBe(false);
        // 3 × 10.0002 is 30.0006, a millime more than the line's 30.000.
        line.patchValue({ discountUnitAmount: '10.0002' });
        expect(line.hasError('discountAboveLine')).toBe(true);
        expect(figuresReady(line)).toBe(false);
        // As finely as a price, never finer, nor below zero.
        line.patchValue({ discountUnitAmount: '0.00001' });
        expect(line.controls.discountUnitAmount.invalid).toBe(true);
        expect(figuresReady(line)).toBe(false);
        line.patchValue({ discountUnitAmount: '-1' });
        expect(line.controls.discountUnitAmount.invalid).toBe(true);
      });

      it('discounts a line one way at a time: a rate drops both amounts', () => {
        const line = lineGroup(null, perUnit, null);
        line.patchValue({ unitId: 'u1', quantity: '2', unitPriceNet: '10' });
        line.controls.discountKind.setValue('unit_amount');
        line.patchValue({ discountUnitAmount: '1' });
        line.controls.discountKind.setValue('rate');
        expect([
          line.controls.discountUnitAmount.value,
          line.controls.discountAmount.value,
        ]).toEqual(['', '']);
        line.patchValue({ discountRate: '10' });
        line.controls.discountKind.setValue('amount');
        expect([line.controls.discountRate.value, line.controls.discountUnitAmount.value]).toEqual([
          '',
          '',
        ]);
      });

      it('reads a stored discount back per unit where one gives it back exactly, else for the whole line', () => {
        const lines = linesArray(
          [
            stored('4.000', '6.000'),
            stored('3.000', '1.000'),
            stored('1000.000', '0.001'),
            stored('3.000', '15.000', 'l1'),
          ],
          perUnit,
          null,
        );
        const read = [0, 1, 2, 3].map((at) => [
          lines.at(at).controls.discountKind.value,
          lines.at(at).controls.discountUnitAmount.value,
          lines.at(at).controls.discountAmount.value,
        ]);
        expect(read).toEqual([
          ['unit_amount', '1.500', '6.000'],
          // 0.3333 a unit comes back to 1.000 on three.
          ['unit_amount', '0.3333', '1.000'],
          // No price-scale amount a unit makes a millime on a thousand units.
          ['amount', '', '0.001'],
          // A credit line's share of its invoice line's discount is the API's, shown for the line.
          ['amount', '', '15.000'],
        ]);
        // Saved again untouched, each line sends what it stored.
        expect(sent(lines).map((each) => each.discountAmount)).toEqual([
          '6.000',
          '1.000',
          '0.001',
          '15.000',
        ]);
        // And opening it counts no change.
        expect(
          dirtyCount(
            lines.getRawValue(),
            linesArray(
              [
                stored('4.000', '6.000'),
                stored('3.000', '1.000'),
                stored('1000.000', '0.001'),
                stored('3.000', '15.000', 'l1'),
              ],
              perUnit,
              null,
            ).getRawValue(),
          ),
        ).toBe(0);
      });

      it('reads a credited line’s own discount per unit, as it is typed, where the invoice line was sold at a rate', () => {
        const typed = { ...stored('4.000', '6.000', 'l1'), givesDiscountBack: false };
        const line = linesArray([typed], perUnit, null).at(0);
        expect(line.controls.discountKind.value).toBe('unit_amount');
        expect(line.controls.discountUnitAmount.value).toBe('1.500');
      });

      it('reads it for the whole line where the company types for the whole line', () => {
        const lines = linesArray([stored('4.000', '6.000')], options, null);
        expect(lines.at(0).controls.discountKind.value).toBe('amount');
      });
    });

    it('sends back the section a line opens, so saving from this screen never drops it', () => {
      const read = {
        productId: null,
        description: 'Dépose du carter',
        quantity: '1.000',
        unitId: 'u1',
        unitPriceNet: '10.5000',
        discountRate: null,
        discountAmount: null,
        taxComponentIds: [],
        sourceDeliveryNoteLineId: null,
        sourceLeft: null,
        productReference: null,
        productName: null,
        productTracking: null,
        lotCode: null,
        returned: false,
        takesGoodsBack: false,
        deductsInvoiceId: null,
        section: 'Démontage',
        creditedLineId: null,
        givesDiscountBack: false,
        leftWithLineId: null,
        alreadyOut: false,
        alreadyOutQuantity: null,
        leftWithInvoice: null,
        net: '10.500',
      };
      const lines = linesArray([read, { ...read, section: null }], options, null);
      lines.push(lineGroup(null, options, null));

      expect(
        invoiceInput(invoiceValues(null, options), lines, [], 'k1').lines.map(
          (line) => line.section,
        ),
      ).toEqual(['Démontage', null, null]);
    });

    it('sends back the invoice line a credit line gives back, so its share of the discount follows it', () => {
      const read = {
        productId: null,
        description: 'Vis',
        quantity: '3.000',
        unitId: 'u1',
        unitPriceNet: '100.0000',
        discountRate: null,
        discountAmount: '15.000',
        taxComponentIds: [],
        sourceDeliveryNoteLineId: null,
        sourceLeft: null,
        productReference: null,
        productName: null,
        productTracking: null,
        lotCode: null,
        returned: false,
        takesGoodsBack: false,
        deductsInvoiceId: null,
        section: null,
        creditedLineId: 'l1',
        givesDiscountBack: true,
        leftWithLineId: null,
        alreadyOut: false,
        alreadyOutQuantity: null,
        leftWithInvoice: null,
        net: '285.000',
      };
      const lines = linesArray([read, { ...read, creditedLineId: null }], options, null);
      lines.push(lineGroup(null, options, null));

      expect(
        invoiceInput(invoiceValues(null, options), lines, [], 'k1').lines.map(
          (line) => line.creditedLineId,
        ),
      ).toEqual(['l1', null, null]);
    });

    describe('a line whose goods left with an invoice credited since', () => {
      const read: InvoiceLine = {
        productId: 'p1',
        description: 'Vis',
        quantity: '3.000',
        unitId: 'u1',
        unitPriceNet: '100.0000',
        discountRate: null,
        discountAmount: null,
        taxComponentIds: [],
        sourceDeliveryNoteLineId: null,
        sourceLeft: null,
        productReference: 'V-1',
        productName: 'Vis',
        productTracking: 'serial',
        lotCode: 'SN-1',
        returned: false,
        takesGoodsBack: false,
        deductsInvoiceId: null,
        section: null,
        creditedLineId: null,
        givesDiscountBack: false,
        leftWithLineId: 'l1',
        alreadyOut: true,
        alreadyOutQuantity: '3.000',
        leftWithInvoice: { invoiceId: 'i0', number: 'F-1' },
        net: '300.000',
      };
      const sent = (line: LineGroup) =>
        invoiceInput(invoiceValues(null, options), new FormArray([line]), [], 'k1').lines[0];

      it('takes none of them out of stock again, asks no lot, and says so to the API', () => {
        const line = lineGroup(read, options, null);
        expect(leftBefore(line)).toMatchObject({ stillOut: '3', invoice: 'F-1' });
        expect(quantityLeaving(line)).toBe('0');
        expect(namesALot(line)).toBe(false);
        expect(sent(line)).toMatchObject({
          leftWithLineId: 'l1',
          alreadyOut: true,
          lotCode: null,
        });
        expect(sent(line)).not.toHaveProperty('alreadyOutQuantity');
        expect(sent(line)).not.toHaveProperty('leftWithInvoice');
        const onHand = new Map([['p1', { unitId: 'u1', onHand: '2.000' }]]);
        expect(lineStock(new FormArray([line]), onHand)).toEqual([
          { onHand: '2.000', left: null, unitId: 'u1' },
        ]);
      });

      it('takes out what it bills beyond them, and the whole line once the box is off', () => {
        const line = lineGroup(read, options, null);
        const onHand = new Map([['p1', { unitId: 'u1', onHand: '10.000' }]]);
        line.controls.quantity.setValue('5.5');
        expect(quantityLeaving(line)).toBe('2.5');
        expect(lineStock(new FormArray([line]), onHand)[0]?.left).toBe('7.500');
        // What leaves with this invoice leaves under a lot or a number of its own, which the line asks and sends.
        expect(namesALot(line)).toBe(true);
        line.controls.lotCode.setValue('SN-2');
        expect(sent(line)).toMatchObject({ alreadyOut: true, lotCode: 'SN-2' });
        line.controls.alreadyOut.setValue(false);
        expect(quantityLeaving(line)).toBe('5.5');
        expect(lineStock(new FormArray([line]), onHand)[0]?.left).toBe('4.500');
        expect(namesALot(line)).toBe(true);
        expect(sent(line)).toMatchObject({ leftWithLineId: 'l1', alreadyOut: false });
      });

      it('asks the lot of the whole line where nothing is left to count as out', () => {
        const line = lineGroup(
          { ...read, alreadyOutQuantity: '0.000', lotCode: null },
          options,
          null,
        );
        expect(quantityLeaving(line)).toBe('3');
        expect(namesALot(line)).toBe(true);
      });

      it('sells other goods once it names another product or another unit', () => {
        for (const other of [{ productId: 'p2' }, { productId: '' }, { unitId: 'u2' }]) {
          const line = lineGroup(read, options, null);
          line.patchValue(other);
          expect(leftBefore(line)).toBeNull();
          expect(sent(line)).toMatchObject({ leftWithLineId: null, alreadyOut: false });
        }
      });

      it('asks who received only where some goods left with the invoice itself', () => {
        expect(goodsLeft([read])).toBe(false);
        expect(goodsLeft([{ ...read, quantity: '4.000' }])).toBe(true);
        expect(goodsLeft([{ ...read, alreadyOut: false, alreadyOutQuantity: null }])).toBe(true);
      });
    });

    it('says what is on hand of a line’s product and what the document leaves of it, in exact decimals', () => {
      const lines = linesArray([], options, null);
      const fill = (at: number, values: Record<string, string>) =>
        lines.at(at).patchValue({ unitId: 'u1', description: 'x', unitPriceNet: '1', ...values });
      lines.push(lineGroup(null, options, null));
      lines.push(lineGroup(null, options, null));
      lines.push(lineGroup(null, options, null));
      lines.push(lineGroup(null, options, null));
      fill(0, { productId: 'p1', quantity: '3' });
      fill(1, { productId: 'p1', quantity: '0.5', unitId: 'u2' });
      fill(2, { productId: 'p1', quantity: '2', sourceDeliveryNoteLineId: 'dl1' });
      fill(3, { productId: 'p1', quantity: '4' });
      fill(4, { productId: 'p2', quantity: '1' });
      const onHand = new Map([['p1', { unitId: 'u1', onHand: '6.500' }]]);

      expect(lineStock(lines, onHand)).toEqual([
        // Three and four of the line's own unit leave half a piece short; the delivery note already took its two.
        { onHand: '6.500', unitId: 'u1', left: '-0.500' },
        // Counted in another unit than the stock, it moves none, so it is told only what is there.
        { onHand: '6.500', unitId: 'u1', left: null },
        { onHand: '6.500', unitId: 'u1', left: null },
        { onHand: '6.500', unitId: 'u1', left: '-0.500' },
        // No stock is kept of it, or it is not the company's to say.
        null,
      ]);

      lines.at(3).patchValue({ quantity: 'trois' });
      expect(lineStock(lines, onHand)[0]?.left).toBe('3.500');
      lines.at(0).patchValue({ productId: '' });
      expect(lineStock(lines, onHand)[0]).toBeNull();
    });

    it('names the lot or serial sold only on a line of a product tracked by one', () => {
      // docs/SPEC.md § 7, 2026-09-24 12:40 row 5.
      const lines = linesArray([], options, null);
      const line = lines.at(0);
      applyProduct(line, { ...design, tracking: 'serial' }, options, []);
      line.patchValue({ lotCode: ' SN-7 ' });
      expect(line.valid).toBe(true);
      expect(invoiceInput(invoiceValues(null, options), lines, [], 'k1').lines[0].lotCode).toBe(
        'SN-7',
      );

      line.patchValue({ lotCode: 'SN 7' });
      expect(line.controls.lotCode.hasError('pattern')).toBe(true);

      // Pasted with a zero-width space and a direction mark at its ends: nothing anyone can see is refused.
      line.patchValue({ lotCode: '​SN-7‏' });
      expect(line.valid).toBe(true);
      expect(invoiceInput(invoiceValues(null, options), lines, [], 'k1').lines[0].lotCode).toBe(
        'SN-7',
      );

      // Another product, not tracked: the serial typed for the first one is not sent with it.
      line.patchValue({ lotCode: 'SN-7' });
      applyProduct(line, { ...design, id: 'p2' }, options, []);
      expect(line.controls.lotCode.value).toBe('');
      expect(
        invoiceInput(invoiceValues(null, options), lines, [], 'k1').lines[0].lotCode,
      ).toBeNull();
    });

    it("says a credit note's goods came back only for a line that names a product", () => {
      const lines = linesArray([], options, null);
      const line = lines.at(0);
      line.patchValue({ returned: true });
      expect(invoiceInput(invoiceValues(null, options), lines, [], 'k1').lines[0].returned).toBe(
        false,
      );

      applyProduct(line, design, options, []);
      line.patchValue({ returned: true });
      expect(invoiceInput(invoiceValues(null, options), lines, [], 'k1').lines[0].returned).toBe(
        true,
      );

      // The product taken off again: what was ticked for it goes with it.
      applyProduct(line, null, options, []);
      expect(line.controls.returned.value).toBe(false);
    });

    it('takes « Retour en stock » off with the product it was ticked for, and leaves it on the same product picked again', () => {
      const lines = linesArray([], options, null);
      const line = lines.at(0);
      applyProduct(line, design, options, []);
      line.patchValue({ returned: true, quantity: '3', discountRate: '5' });

      applyProduct(line, design, options, []);
      expect(line.controls.returned.value).toBe(true);

      applyProduct(line, { ...design, id: 'p2' }, options, []);
      expect(line.controls.returned.value).toBe(false);
      expect(line.getRawValue()).toMatchObject({ quantity: '3', discountRate: '5' });
    });

    it('keeps where a line came from through the form', () => {
      const lines = linesArray(
        [
          {
            productId: null,
            description: 'Palette',
            quantity: '2.000',
            unitId: 'u1',
            unitPriceNet: '35.0000',
            discountRate: null,
            discountAmount: null,
            taxComponentIds: [],
            sourceDeliveryNoteLineId: 'dl1',
            sourceLeft: null,
            productReference: null,
            productName: null,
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
            net: '70.000',
          },
        ],
        options,
        null,
      );
      const input = invoiceInput(invoiceValues(null, options), lines, ['s1'], 'k1');
      expect(input.lines[0]).toMatchObject({
        quantity: '2',
        discountRate: null,
        sourceDeliveryNoteLineId: 'dl1',
      });
    });
  });

  describe('a line taken from a delivery note', () => {
    const sourced = (sourceLeft: string | null) =>
      linesArray(
        [
          {
            productId: 'p1',
            description: 'Palette',
            quantity: '6.000',
            unitId: 'u1',
            unitPriceNet: '35.0000',
            discountRate: null,
            discountAmount: null,
            taxComponentIds: [],
            sourceDeliveryNoteLineId: 'dl1',
            sourceLeft,
            productReference: 'PAL',
            productName: 'Palette',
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
            net: '210.000',
          },
        ],
        options,
        null,
      ).at(0);

    it('takes no more than the note leaves it, compared in exact decimals', () => {
      const line = sourced('6.000');
      expect(sourceLeftOf(line)).toBe('6');
      expect(line.hasError('aboveSource')).toBe(false);
      line.controls.quantity.setValue('6.001');
      expect(line.hasError('aboveSource')).toBe(true);
      line.controls.quantity.setValue('5.999');
      expect(line.hasError('aboveSource')).toBe(false);
      line.controls.quantity.setValue('10');
      expect(line.hasError('aboveSource')).toBe(true);
    });

    it('is not capped where the API names no room, and the room is never sent back', () => {
      const line = sourced(null);
      expect(sourceLeftOf(line)).toBeNull();
      line.controls.quantity.setValue('1000');
      expect(line.hasError('aboveSource')).toBe(false);
      const input = invoiceInput(
        invoiceValues(null, options),
        new FormArray([sourced('6.000')]),
        [],
        'k1',
      );
      expect(input.lines[0]).not.toHaveProperty('sourceLeft');
    });
  });

  it('sends the header as the API takes it: trimmed, empty as no value, the terms as a number', () => {
    const values = {
      ...invoiceValues(null, options),
      paymentTermsDays: ' 45 ',
      discountAmount: ' ',
      customerReference: '  PO-9 ',
    };
    const input = invoiceInput(values, linesArray([], options, null), ['s1', 'w1'], 'k1');
    expect(input).toMatchObject({
      customerId: 'k1',
      establishmentId: 'e1',
      paymentTermsDays: 45,
      discountAmount: null,
      customerReference: 'PO-9',
      documentTaxComponentIds: ['s1', 'w1'],
    });
    expect(
      invoiceInput({ ...values, paymentTermsDays: '' }, linesArray([], options, null), [], 'k1')
        .paymentTermsDays,
    ).toBeNull();
  });

  it('sends who received as chosen, and nobody when the screen asks nobody', () => {
    const values = invoiceValues(null, options);
    const lines = linesArray([], options, null);
    expect(invoiceInput(values, lines, [], 'k1').receivedBy).toBeNull();
    const choice = { contactId: 'ct1', name: null, addToContacts: false };
    expect(invoiceInput(values, lines, [], 'k1', choice).receivedBy).toEqual(choice);
  });

  it('asks who received only of lines handing goods over themselves, as the API reads them', () => {
    const line = {
      productId: 'p1',
      sourceDeliveryNoteLineId: null,
      deductsInvoiceId: null,
    };
    expect(handsGoods([line])).toBe(true);
    // A service line, a line a delivery note handed over, and a deposit given back hand nothing over.
    expect(handsGoods([{ ...line, productId: null }])).toBe(false);
    expect(handsGoods([{ ...line, productId: '' }])).toBe(false);
    expect(handsGoods([{ ...line, sourceDeliveryNoteLineId: 'dl1' }])).toBe(false);
    expect(handsGoods([{ ...line, deductsInvoiceId: 'i0' }])).toBe(false);
    expect(handsGoods([{ ...line, productId: null }, line])).toBe(true);
    expect(handsGoods([])).toBe(false);
  });

  it('shows in the list who received an invoice’s goods, and nothing where nobody is named', () => {
    const column = INVOICES_LIST.columns.find((candidate) => candidate.id === 'receivedBy');
    const [named, nobody] = invoiceListRows(
      [
        invoice({ receivedBy: { name: 'Sami Trabelsi', contactId: 'ct1' } }),
        invoice({ id: 'i2', receivedBy: null }),
      ],
      '2026-09-16',
    );
    expect(column?.value(named!)).toBe('Sami Trabelsi');
    expect(column?.shown?.(named!)).toBe(true);
    expect(column?.shown?.(nobody!)).toBe(false);
  });

  // docs/SPEC.md § 7, 2026-09-19 21:55: amounts show and take the locale's decimal separator.
  it('asks the document discount and a payment’s amount as decimals', () => {
    const decimals = (form: ReturnType<typeof paymentForm>) =>
      form.sections
        .flatMap((section) => section.fields)
        .filter((field) => field.kind === 'decimal')
        .map((field) => field.id);
    expect(decimals(invoiceForm(options, null))).toEqual(['discountAmount']);
    expect(decimals(paymentForm())).toEqual(['amount']);
  });

  // One longer is refused by the API, and only once sent (WebLengthsTest holds the figure to its own).
  it('takes a payment’s reference as long as the API keeps it, whatever records it', () => {
    const limits = [paymentForm(), overpaymentForm()].map(
      (form) =>
        form.sections.flatMap((section) => section.fields).find(({ id }) => id === 'reference')
          ?.maxLength,
    );
    expect(limits).toEqual([64, 64]);
  });

  it('records a payment on today with the amount still due, and sends it trimmed', () => {
    const form = paymentForm();
    expect(form.sections.flatMap((s) => s.fields).map((f) => f.id)).toEqual([
      'date',
      'amount',
      'method',
      'reference',
      'notes',
    ]);
    expect(
      paymentInput({
        date: '2026-09-16',
        amount: ' 5950.000 ',
        method: 'transfer',
        reference: '',
        notes: ' ok ',
      }),
    ).toEqual({
      date: '2026-09-16',
      amount: '5950.000',
      method: 'transfer',
      reference: null,
      notes: 'ok',
    });
  });
});
