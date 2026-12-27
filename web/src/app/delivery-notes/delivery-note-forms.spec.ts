// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  applyProduct,
  DELIVERY_NOTES_LIST,
  dropRefusedTaxes,
  deliveryNoteForm,
  deliveryNoteInput,
  deliveryNoteListRows,
  deliveryNoteValues,
  figuresReady,
  lineGroup,
  linesArray,
  lineStock,
  offeredTaxes,
  pickedProduct,
  deliveryNoteSearch,
} from './delivery-note-forms';
import type {
  CustomerOption,
  DeliveryNoteOptions,
  DeliveryNoteRow,
  ProductOption,
} from './delivery-notes-types';

const options: DeliveryNoteOptions = {
  currency: 'TND',
  currencyScale: 3,
  establishments: [
    { id: 'e0', code: 'DEPOT', name: 'Dépôt', isDefault: false, isActive: true },
    { id: 'e1', code: 'SIEGE', name: 'Siège', isDefault: true, isActive: true },
  ],
  retiredUnits: [],
  retiredTaxes: [],
  units: [
    { id: 'u1', code: 'C62', name: 'Unité', decimals: 0 },
    { id: 'u2', code: 'KGM', name: 'Kilogramme', decimals: 3 },
  ],
  taxes: [
    {
      id: 't1',
      code: 'TVA19',
      name: 'TVA 19 %',
      family: 'vat',
      rate: '19',
      entersVatBase: false,
      isDefault: true,
    },
    {
      id: 't2',
      code: 'FODEC',
      name: 'FODEC 1 %',
      family: 'levy',
      rate: '1',
      entersVatBase: true,
      isDefault: false,
    },
  ],
};

/** What the picker answers, which is all the form ever knows about a customer or a product. */
const carthage: CustomerOption = {
  id: 'k1',
  number: 'CLI-1',
  name: 'Carthage',
  excludedFamilies: [],
  deliveryAddress: { line1: null, line2: null, postalCode: null, city: null, countryCode: 'TN' },
};
const laptop: ProductOption = {
  id: 'p1',
  reference: 'ART-1',
  name: 'Portable 14"',
  unitId: 'u2',
  unitPriceNet: '1250.5000',
  defaultTaxComponentIds: ['t1', 't2'],
  tracking: 'none',
  active: true,
  mainPhotoId: null,
};

const validated: DeliveryNoteRow = {
  id: 'n1',
  version: 1,
  offersCancel: true,
  number: 'BL-2026-00001',
  status: 'validated',
  customerId: 'k9',
  establishmentId: 'e1',
  recordedCustomerName: 'Ancien client',
  customerName: 'Carthage',
  issueDate: '2026-09-15',
  deliveryDate: '2026-09-20',
  deliveredAt: null,
  deliveryAddress: {
    line1: 'Quai 3',
    line2: null,
    postalCode: '1000',
    city: 'Tunis',
    countryCode: 'TN',
  },
  customerReference: 'PO-77',
  remarksPrinted: 'Livrer au quai 3.',
  notesInternal: null,
  lines: [
    {
      productId: null,
      description: 'Pièce',
      quantity: '2.000',
      unitId: 'u1',
      unitPriceNet: '10.0000',
      taxComponentIds: ['t1'],
      productReference: null,
      productName: null,
      productTracking: null,
      lotCode: null,
      discountRate: null,
      discountAmount: null,
      net: '20.000',
    },
  ],
  subtotalNet: '20.000',
  taxes: [{ code: 'TVA19', rate: '19', base: '20.000', amount: '3.800' }],
  totalTax: '3.800',
  total: '23.8',
  invoices: [],
  quote: null,
  invoice: null,
  receivedBy: null,
  receiverRule: 'optional',
};

describe('delivery note forms', () => {
  describe('deliveryNoteSearch', () => {
    const query = {
      pageIndex: 0,
      pageSize: 25,
      query: '',
      filters: {} as Record<string, string>,
      sort: null,
    };

    it('combines statuses and customers, leaving out what the list does not offer', () => {
      const search = deliveryNoteSearch({
        ...query,
        filters: {
          status: 'delivered,draft,nonsense',
          customer:
            '01a11304-e8c9-75fd-a04c-ec517b121291,nope,01a11304-e8c9-75fd-a04c-ec517b121292',
        },
      });
      expect(search.status).toEqual(['draft', 'delivered']);
      expect(search.customerIds).toEqual([
        '01a11304-e8c9-75fd-a04c-ec517b121291',
        '01a11304-e8c9-75fd-a04c-ec517b121292',
      ]);
      expect(deliveryNoteSearch(query)).toMatchObject({
        status: [],
        customerIds: [],
        intervals: {},
      });
    });

    it('keeps the ends of an interval that are a day, and drops the rest', () => {
      expect(
        deliveryNoteSearch({
          ...query,
          filters: {
            'issueDate.from': '2026-02-30',
            'issueDate.to': '2026-03-31',
            'deliveryDate.from': '2026-01-01',
            'deliveryDate.max': '5',
          },
        }).intervals,
      ).toEqual({ 'issueDate.to': '2026-03-31', 'deliveryDate.from': '2026-01-01' });
    });
  });

  it('lists a note with the customer it was validated with, else today’s', () => {
    const draft: DeliveryNoteRow = {
      ...validated,
      id: 'n2',
      number: null,
      status: 'draft',
      customerId: 'k1',
      recordedCustomerName: null,
    };

    const rows = deliveryNoteListRows([validated, draft]);

    expect(rows.map((row) => [row.id, row.customer, row.total])).toEqual([
      ['n1', 'Ancien client', '23.8'],
      ['n2', 'Carthage', '23.8'],
    ]);
    expect(
      DELIVERY_NOTES_LIST.columns.find((column) => column.id === 'total')?.value(rows[0]!),
    ).toBe('23.8');
  });

  it('offers the establishments and asks the customer elsewhere', () => {
    const form = deliveryNoteForm(options, validated);
    const fields = form.sections.flatMap((section) => section.fields);
    const byId = new Map(fields.map((field) => [field.id, field]));

    expect(form.sections.map((section) => section.id)).toEqual([
      'parties',
      'delivery_address',
      'remarks',
    ]);
    // The customer is a picker on the page, never a field in this descriptor: a book is not a dropdown.
    expect(byId.has('customerId')).toBe(false);
    expect(() => JSON.stringify(form)).not.toThrow();
    expect(byId.get('establishmentId')?.options?.map((option) => option.label)).toEqual([
      'DEPOT · Dépôt',
      'SIEGE · Siège',
    ]);
    expect(byId.get('deliveryDate')?.kind).toBe('date');
    expect(byId.get('customerReference')?.maxLength).toBe(64);
  });

  it('offers no establishment switched off but the one the note already names', () => {
    const closed = {
      ...options,
      establishments: options.establishments.map((row) => ({
        ...row,
        isActive: row.code !== 'DEPOT',
      })),
    };
    const offered = (row: Parameters<typeof deliveryNoteForm>[1]) =>
      deliveryNoteForm(closed, row)
        .sections.flatMap((section) => section.fields)
        .find((field) => field.id === 'establishmentId')
        ?.options?.map((option) => option.label);
    const depot = options.establishments.find((row) => row.code === 'DEPOT')!.id;
    expect(offered(null)).toEqual(['SIEGE · Siège']);
    expect(offered({ ...validated, establishmentId: depot })).toContain('DEPOT · Dépôt');
  });

  it('starts a new note at the default establishment and an existing one at its values', () => {
    expect(deliveryNoteValues(null, options)).toEqual({
      establishmentId: 'e1',
      customerReference: '',
      deliveryDate: '',
      deliveryAddressLine1: '',
      deliveryAddressLine2: '',
      deliveryPostalCode: '',
      deliveryCity: '',
      deliveryCountryCode: '',
      remarksPrinted: '',
      notesInternal: '',
    });
    expect(deliveryNoteValues(validated, options)).toEqual(
      expect.objectContaining({
        deliveryDate: '2026-09-20',
        deliveryAddressLine1: 'Quai 3',
        remarksPrinted: 'Livrer au quai 3.',
        notesInternal: '',
      }),
    );
  });

  it('refuses a line without a description, a zero quantity, one finer than its unit, or a malformed price', () => {
    const line = lineGroup(null, options);
    expect(line.getRawValue()).toEqual({
      productId: '',
      productReference: '',
      productName: '',
      description: '',
      quantity: '1',
      unitId: 'u1',
      unitPriceNet: '',
      taxComponentIds: ['t1'],
      lotCode: '',
      productTracking: '',
      sourceQuoteLineId: '',
      sourceInvoiceLineId: '',
    });
    expect(line.controls.description.hasError('required')).toBe(true);

    line.patchValue({ description: 'Pièce', unitPriceNet: '10.5' });
    expect(line.valid).toBe(true);

    line.patchValue({ quantity: '0' });
    expect(line.controls.quantity.hasError('positive')).toBe(true);

    line.patchValue({ quantity: '1.5' });
    expect(line.hasError('quantityDecimals')).toBe(true);
    line.patchValue({ unitId: 'u2' });
    expect(line.valid).toBe(true);

    line.patchValue({ unitPriceNet: '10,5' });
    expect(line.controls.unitPriceNet.hasError('pattern')).toBe(true);
  });

  it('works a line’s figures out once its quantity, unit and price can be, described or not', () => {
    const line = lineGroup(null, options);
    expect(figuresReady(line)).toBe(false);

    line.patchValue({ unitPriceNet: '10.5' });
    expect(line.controls.description.invalid).toBe(true);
    expect(figuresReady(line)).toBe(true);

    line.patchValue({ quantity: '0' });
    expect(figuresReady(line)).toBe(false);
    line.patchValue({ quantity: '1.5' });
    expect(figuresReady(line)).toBe(false);
    line.patchValue({ unitId: 'u2' });
    expect(figuresReady(line)).toBe(true);
    line.patchValue({ unitPriceNet: '10,5' });
    expect(figuresReady(line)).toBe(false);
  });

  it('reads an existing note’s lines as their unit counts them, and a new note starts with one line', () => {
    const lines = linesArray(validated.lines, options);
    expect(lines.length).toBe(1);
    expect(lines.at(0).getRawValue()).toEqual({
      productId: '',
      productReference: '',
      productName: '',
      description: 'Pièce',
      quantity: '2',
      unitId: 'u1',
      unitPriceNet: '10.000',
      taxComponentIds: ['t1'],
      lotCode: '',
      productTracking: '',
      sourceQuoteLineId: '',
      sourceInvoiceLineId: '',
    });
    expect(lines.valid).toBe(true);
    expect(linesArray([], options).length).toBe(1);
  });

  it('fills a line from its product, without the taxes its customer’s regime refuses', () => {
    expect(offeredTaxes(options, ['vat']).map((tax) => tax.code)).toEqual(['FODEC']);

    const line = lineGroup(null, options);
    applyProduct(line, laptop, options, []);
    expect(line.getRawValue()).toEqual({
      productId: 'p1',
      productReference: 'ART-1',
      productName: 'Portable 14"',
      description: 'Portable 14"',
      quantity: '1',
      unitId: 'u2',
      unitPriceNet: '1250.500',
      taxComponentIds: ['t1', 't2'],
      lotCode: '',
      productTracking: 'none',
      sourceQuoteLineId: '',
      sourceInvoiceLineId: '',
    });
    // The line carries the product's own words, which is what lets the picker show it without the catalogue.
    expect(pickedProduct(line)).toEqual({ id: 'p1', code: 'ART-1', name: 'Portable 14"' });

    applyProduct(line, laptop, options, ['vat']);
    expect(line.controls.taxComponentIds.value).toEqual(['t2']);

    line.patchValue({ description: 'Tapé à la main' });
    applyProduct(line, null, options, []);
    expect(line.controls.productId.value).toBe('');
    expect(line.controls.productReference.value).toBe('');
    expect(pickedProduct(line)).toBeNull();
    expect(line.controls.description.value).toBe('Tapé à la main');
  });

  it('starts a new line from the company default taxes the customer regime charges, as an invoice line does', () => {
    expect(lineGroup(null, options).controls.taxComponentIds.value).toEqual(['t1']);
    expect(lineGroup(null, options, ['vat']).controls.taxComponentIds.value).toEqual([]);
  });

  it('takes off a line the taxes a customer chosen later refuses, and adds none', () => {
    const line = lineGroup(null, options);
    line.controls.taxComponentIds.setValue(['t1', 't2']);

    dropRefusedTaxes(line, options, ['vat']);
    expect(line.controls.taxComponentIds.value).toEqual(['t2']);
    dropRefusedTaxes(line, options, []);
    expect(line.controls.taxComponentIds.value).toEqual(['t2']);
  });

  it('reads a tax or a unit switched off since as it reads one still offered', () => {
    const since = {
      ...options,
      units: [],
      retiredUnits: options.units,
      taxes: [],
      retiredTaxes: options.taxes,
    };
    const line = lineGroup(null, options);
    line.controls.taxComponentIds.setValue(['t1', 't2']);
    dropRefusedTaxes(line, since, ['vat']);
    expect(line.controls.taxComponentIds.value).toEqual(['t2']);

    const counted = lineGroup(null, since);
    counted.patchValue({ unitId: 'u1', quantity: '1.5' });
    expect(counted.errors).toEqual({ quantityDecimals: true });
  });

  it('sends the form as the API takes it: trimmed, an empty field as no value', () => {
    const lines = linesArray([], options);
    lines.at(0).patchValue({ description: '  Pièce ', quantity: ' 2 ', unitPriceNet: '10' });

    expect(
      deliveryNoteInput(
        {
          ...deliveryNoteValues(null, options),
          customerReference: ' PO-77 ',
          deliveryCountryCode: 'tn',
        },
        lines,
        carthage.id,
      ),
    ).toEqual({
      customerId: 'k1',
      establishmentId: 'e1',
      deliveryDate: null,
      deliveryAddress: {
        line1: null,
        line2: null,
        postalCode: null,
        city: null,
        countryCode: 'TN',
      },
      customerReference: 'PO-77',
      remarksPrinted: null,
      notesInternal: null,
      lines: [
        {
          productId: null,
          description: 'Pièce',
          quantity: '2',
          unitId: 'u1',
          unitPriceNet: '10',
          taxComponentIds: ['t1'],
          lotCode: null,
        },
      ],
      receivedBy: null,
    });
  });

  it('names the lot or serial handed over only on a line of a product tracked by one', () => {
    // docs/SPEC.md § 7, 2026-09-24 12:40 row 5.
    const lines = linesArray([], options);
    const line = lines.at(0);
    applyProduct(line, { ...laptop, tracking: 'lot' }, options, []);
    line.patchValue({ lotCode: ' L-2409 ' });
    expect(line.valid).toBe(true);
    expect(
      deliveryNoteInput(deliveryNoteValues(null, options), lines, carthage.id).lines[0].lotCode,
    ).toBe('L-2409');

    line.patchValue({ lotCode: 'L 24' });
    expect(line.controls.lotCode.hasError('pattern')).toBe(true);

    // Pasted with a zero-width space and a direction mark at its ends: nothing anyone can see is refused.
    line.patchValue({ lotCode: '​L-2409‏' });
    expect(line.valid).toBe(true);
    expect(
      deliveryNoteInput(deliveryNoteValues(null, options), lines, carthage.id).lines[0].lotCode,
    ).toBe('L-2409');

    // Another product, not tracked: the lot typed for the first one is not sent with it.
    line.patchValue({ lotCode: 'L-2409' });
    applyProduct(line, laptop, options, []);
    expect(line.controls.lotCode.value).toBe('');
    expect(
      deliveryNoteInput(deliveryNoteValues(null, options), lines, carthage.id).lines[0].lotCode,
    ).toBeNull();
  });

  it('sends back the quote line a line delivers, until another product is picked on it', () => {
    const lines = linesArray(
      [{ ...validated.lines[0]!, productId: 'p1', sourceQuoteLineId: 'ql1' }],
      options,
    );
    const sent = () =>
      deliveryNoteInput(deliveryNoteValues(null, options), lines, carthage.id).lines[0];
    expect(sent()?.sourceQuoteLineId).toBe('ql1');

    // The same product again keeps it: only its words are read anew.
    applyProduct(lines.at(0), laptop, options, []);
    expect(sent()?.sourceQuoteLineId).toBe('ql1');

    applyProduct(lines.at(0), { ...laptop, id: 'p2' }, options, []);
    expect(sent(), 'a line of the note’s own names no quote line').not.toHaveProperty(
      'sourceQuoteLineId',
    );
    expect(
      deliveryNoteInput(deliveryNoteValues(null, options), linesArray([], options), carthage.id)
        .lines[0],
    ).not.toHaveProperty('sourceQuoteLineId');
  });

  it('sends back the invoice line a line delivers, and leaves its goods out of what the note takes', () => {
    const lines = linesArray(
      [{ ...validated.lines[0]!, productId: 'p1', sourceInvoiceLineId: 'il1' }],
      options,
    );
    const sent = () =>
      deliveryNoteInput(deliveryNoteValues(null, options), lines, carthage.id).lines[0];
    expect(sent()?.sourceInvoiceLineId).toBe('il1');
    applyProduct(lines.at(0), laptop, options, []);
    expect(sent()?.sourceInvoiceLineId, 'the same product keeps it').toBe('il1');
    lines.at(0).patchValue({ unitId: 'u1', quantity: '3' });
    const onHand = new Map([['p1', { unitId: 'u1', onHand: '6.000' }]]);
    expect(
      lineStock(lines, onHand),
      'the invoice took these goods out of stock when it was issued',
    ).toEqual([{ unitId: 'u1', onHand: '6.000', left: null }]);
    lines.at(0).patchValue({ sourceInvoiceLineId: '' });
    expect(lineStock(lines, onHand)).toEqual([{ unitId: 'u1', onHand: '6.000', left: '3.000' }]);
    lines.at(0).patchValue({ sourceInvoiceLineId: 'il1' });

    applyProduct(lines.at(0), { ...laptop, id: 'p2' }, options, []);
    expect(sent()).not.toHaveProperty('sourceInvoiceLineId');
  });

  it('tells each line what is on hand of its product and what the note leaves once validated', () => {
    // A validated note takes stock for a line in its product's stock unit only (MoveStockForDeliveryNotes).
    const lines = linesArray([], options);
    lines.push(lineGroup(null, options));
    lines.push(lineGroup(null, options));
    lines.push(lineGroup(null, options));
    lines.at(0).patchValue({ productId: 'p1', unitId: 'u1', quantity: '3' });
    lines.at(1).patchValue({ productId: 'p1', unitId: 'u2', quantity: '0.5' });
    lines.at(2).patchValue({ productId: 'p1', unitId: 'u1', quantity: '4' });
    lines.at(3).patchValue({ productId: '', unitId: 'u1', quantity: '1' });
    const onHand = new Map([['p1', { unitId: 'u1', onHand: '6.000' }]]);

    expect(lineStock(lines, onHand)).toEqual([
      { unitId: 'u1', onHand: '6.000', left: '-1.000' },
      { unitId: 'u1', onHand: '6.000', left: null },
      { unitId: 'u1', onHand: '6.000', left: '-1.000' },
      null,
    ]);
  });
});
