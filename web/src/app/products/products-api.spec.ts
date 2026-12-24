// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { FORM_REFUSAL_TEXTS } from '../shared/form/form-refusal-texts';
import { IDS_PER_QUESTION, idQuestions } from '../shared/form/pick-api';
import { TextsParts } from '../shared/i18n/texts-part';
import { ProductsApi, ProductsRefused } from './products-api';
import type { ProductInput, ProductSearch } from './products-types';

const everyProduct: ProductSearch = {
  page: 1,
  itemsPerPage: 25,
  q: '',
  kinds: [],
  trackings: [],
  categoryIds: [],
  isActive: null,
  toCheck: null,
  checkReasons: [],
  intervals: {},
  order: null,
};

const laptop: ProductInput = {
  reference: 'ART-001',
  name: 'Portable 14"',
  description: null,
  kind: 'goods',
  unitId: 'u1',
  unitPriceNet: '1250.5',
  costPrice: null,
  categoryId: 'k1',

  defaultTaxComponentIds: ['t1'],
  isActive: true,
  customFields: { warranty: 24 },
  tracking: 'none',
  substitutionGroup: null,
  toCheck: false,
  checkNote: null,
  zeroPriceIntended: false,
  vendorIds: null,
};

describe('ProductsApi', () => {
  let api: ProductsApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: TextsParts, useValue: { open: vi.fn(async () => undefined) } },
      ],
    });
    api = TestBed.inject(ProductsApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('opens the refusal texts before handing a refused field over, so the form says its reason', async () => {
    const refused = api.createProduct('c1', laptop);
    http.expectOne('/api/companies/c1/products').flush(
      {
        detail: 'kind: The value you selected is not a valid choice.',
        violations: [{ propertyPath: 'kind', message: 'x', payload: { reason: 'unknown_choice' } }],
      },
      { status: 422, statusText: 'Unprocessable' },
    );

    await expect(refused).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'kind', reason: 'unknown_choice', params: {} }],
    });
    expect(TestBed.inject(TextsParts).open).toHaveBeenCalledWith(FORM_REFUSAL_TEXTS);
  });

  it('reads the cost history of a product, the latest first, naming what a missing field means', async () => {
    const read = api.costHistory('c1', 'p1');
    http.expectOne('/api/companies/c1/products/p1/cost-history').flush([
      {
        id: 'h2',
        oldCost: '1000.0000',
        newCost: '1300.0000',
        source: 'receipt',
        at: '2026-10-03T13:20:24+00:00',
        vendorId: null,
      },
      {
        id: 'b1',
        oldCost: null,
        newCost: '1.6882',
        source: 'purchase',
        at: '2026-10-25T09:00:00+00:00',
        vendorId: 'v1',
        vendorNumber: 'F-001',
        vendorName: 'Sotumag',
        purchasedOn: '2024-02-03',
        invoiceNumber: 'FA-12',
        quantity: '72.000',
      },
      {
        id: 'b0',
        oldCost: null,
        newCost: '1.9000',
        source: 'purchase',
        at: '2026-10-25T09:00:00+00:00',
        vendorId: 'v1',
        vendorNumber: 'F-001',
        vendorName: 'Sotumag',
        purchasedOn: null,
        invoiceNumber: null,
        quantity: null,
      },
    ]);
    expect(await read).toEqual([
      {
        id: 'h2',
        oldCost: '1000.0000',
        newCost: '1300.0000',
        source: 'receipt',
        at: '2026-10-03T13:20:24+00:00',
        purchase: null,
      },
      {
        id: 'b1',
        oldCost: null,
        newCost: '1.6882',
        source: 'purchase',
        at: '2026-10-25T09:00:00+00:00',
        purchase: {
          vendorId: 'v1',
          vendorNumber: 'F-001',
          vendorName: 'Sotumag',
          day: '2024-02-03',
          invoice: 'FA-12',
          quantity: '72.000',
        },
      },
      {
        id: 'b0',
        oldCost: null,
        newCost: '1.9000',
        source: 'purchase',
        at: '2026-10-25T09:00:00+00:00',
        purchase: {
          vendorId: 'v1',
          vendorNumber: 'F-001',
          vendorName: 'Sotumag',
          day: null,
          invoice: null,
          quantity: null,
        },
      },
    ]);
  });

  it('names the file of what the list shows, with its words, choices and order and no page', () => {
    const search = {
      page: 2,
      itemsPerPage: 50,
      q: ' vis ',
      kinds: ['goods' as const],
      trackings: [],
      categoryIds: [],
      isActive: false,
      toCheck: null,
      checkReasons: [],
      intervals: { 'unitPriceNet.min': '10' },
      order: { key: 'name' as const, direction: 'asc' as const },
    };

    expect(api.exportUrl('c/1', search, 'csv')).toBe(
      '/api/companies/c%2F1/exports/products.csv?q=vis&kind%5B%5D=goods&isActive=false&unitPriceNet%5Bmin%5D=10&order%5Bname%5D=asc',
    );
  });

  it('reads the substitutes of a product and the stock on hand of products, listing every id asked for', async () => {
    const read = api.substitutes('c1', 'p1');
    http
      .expectOne('/api/companies/c1/products/p1/substitutes')
      .flush([
        { id: 'p2', reference: 'ART-002', name: 'Souris', isActive: true, unitPriceNet: '10.0000' },
      ]);
    expect(await read).toEqual([
      {
        id: 'p2',
        reference: 'ART-002',
        name: 'Souris',
        isActive: true,
        unitPriceNet: '10.0000',
        onHand: null,
      },
    ]);

    const totals = api.stockTotals('c1', ['p2', 'p3']);
    http
      .expectOne((request) => request.url === '/api/companies/c1/stock-totals')
      .flush([
        { productId: 'p2', quantity: '7.000' },
        { productId: 'p3', quantity: '0.000' },
      ]);
    expect([...(await totals)]).toEqual([
      ['p2', '7.000'],
      ['p3', '0.000'],
    ]);
    expect((await api.stockTotals('c1', [])).size).toBe(0);
  });

  it('asks a long list of products’ stock in questions of IDS_PER_QUESTION, never more at once', async () => {
    const ids = Array.from({ length: IDS_PER_QUESTION + 1 }, (_, at) => `p${at}`);
    const totals = api.stockTotals('c1', ids);

    for (const question of idQuestions(ids)) {
      const request = await vi.waitFor(() =>
        http.expectOne((each) => each.url === '/api/companies/c1/stock-totals'),
      );
      expect(request.request.params.getAll('productId[]')).toEqual(question);
      request.flush(question.map((productId) => ({ productId, quantity: '1.000' })));
    }

    expect([...(await totals).keys()]).toEqual(ids);
    http.verify();
  });

  // docs/SPEC.md § 7, 2026-09-24 11:40.
  it('reads the homes with their order, and writes one establishment’s homes as a whole list', async () => {
    const read = api.homes('c1', 'p1');
    http.expectOne('/api/companies/c1/products/p1/home-locations').flush([
      {
        id: 'h1',
        establishmentId: 'e1',
        establishmentCode: 'SIEGE',
        establishmentName: 'Siège',
        locationId: 'l1',
        locationCode: 'A-12',
        locationName: 'Zone A-12',
        position: 0,
        main: true,
      },
      { id: 'h2', establishmentId: 'e1', locationId: 'l2' },
    ]);
    const rows = await read;
    expect(rows.map((row) => [row.locationId, row.position, row.main])).toEqual([
      ['l1', 0, true],
      ['l2', 0, false],
    ]);

    const written = api.replaceHomes('c1', 'p 1', 'e/1', ['l2', 'l1'], 5);
    const put = http.expectOne('/api/companies/c1/products/p%201/home-locations/e%2F1');
    expect(put.request.method).toBe('PUT');
    expect(put.request.body).toEqual({ locationIds: ['l2', 'l1'], version: 5 });
    put.flush({ productVersion: 6 });
    await expect(written).resolves.toBe(6);

    const refused = api.replaceHomes('c1', 'p1', 'e1', ['elsewhere'], 5);
    http
      .expectOne('/api/companies/c1/products/p1/home-locations/e1')
      .flush(null, { status: 422, statusText: 'Unprocessable' });
    await expect(refused).rejects.toBeInstanceOf(ProductsRefused);

    const stale = api.replaceHomes('c1', 'p1', 'e1', ['l1'], 4);
    http
      .expectOne('/api/companies/c1/products/p1/home-locations/e1')
      .flush({ type: '/problems/record-changed' }, { status: 409, statusText: 'Conflict' });
    await expect(stale).rejects.toEqual(new ProductsRefused('record_changed'));
  });

  // The reason the API gives, never guessed from what was asked: a settlement answers both.
  it.each([
    ['adjust', 'settled'],
    ['restore', 'not_restorable'],
    ['keep', 'not_restorable'],
  ] as const)('says why « %s » settled nothing: %s', async (decision, reason) => {
    const refused = api.settlePriceReview('c1', 'p1', decision, 4);
    http
      .expectOne('/api/companies/c1/products/p1/price-review')
      .flush(
        { violations: [{ propertyPath: '', message: 'English prose', payload: { reason } }] },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(refused).rejects.toEqual(new ProductsRefused(reason));
  });

  it('names the answer to a settlement refused for no reason it knows', async () => {
    const refused = api.settlePriceReview('c1', 'p1', 'adjust', 4);
    http
      .expectOne('/api/companies/c1/products/p1/price-review')
      .flush(null, { status: 409, statusText: 'Conflict' });
    await expect(refused).rejects.toMatchObject({ code: { unknown: '409' } });
  });

  it('reads, sets and clears a reorder point per establishment', async () => {
    const read = api.reorderPoints('c1', 'p1');
    http.expectOne('/api/companies/c1/products/p1/reorder-points').flush([
      {
        id: 'r1',
        establishmentId: 'e1',
        establishmentCode: 'SIEGE',
        establishmentName: 'Siège',
        quantity: '12.000',
      },
      {
        id: null,
        establishmentId: 'e2',
        establishmentCode: 'SFAX',
        establishmentName: 'Sfax',
        quantity: null,
      },
    ]);
    expect((await read).map((row) => [row.establishmentId, row.quantity])).toEqual([
      ['e1', '12.000'],
      ['e2', null],
    ]);

    const set = api.setReorderPoint('c1', 'p1', 'e2', '2.5', 3);
    const put = http.expectOne('/api/companies/c1/products/p1/reorder-points/e2');
    expect([put.request.method, put.request.body]).toEqual([
      'PUT',
      { quantity: '2.5', version: 3 },
    ]);
    put.flush({
      establishmentId: 'e2',
      establishmentCode: 'SFAX',
      establishmentName: 'Sfax',
      quantity: '2.500',
      productVersion: 4,
    });
    expect(await set).toBe(4);

    const cleared = api.setReorderPoint('c1', 'p1', 'e2', null, 4);
    const clear = http.expectOne('/api/companies/c1/products/p1/reorder-points/e2');
    expect([clear.request.method, clear.request.body]).toEqual([
      'PUT',
      { quantity: null, version: 4 },
    ]);
    clear.flush({
      establishmentId: 'e2',
      establishmentCode: 'SFAX',
      establishmentName: 'Sfax',
      quantity: null,
      productVersion: 5,
    });
    expect(await cleared).toBe(5);
  });

  it('says a reorder point read before the product was saved elsewhere is refused as such', async () => {
    const stale = api.setReorderPoint('c1', 'p1', 'e2', '2.5', 3);
    http
      .expectOne('/api/companies/c1/products/p1/reorder-points/e2')
      .flush({ type: '/problems/record-changed' }, { status: 409, statusText: 'Conflict' });
    await expect(stale).rejects.toEqual(new ProductsRefused('record_changed'));
  });

  it('reads the form options, keeping only line taxes it knows', async () => {
    const pending = api.options('c 1');
    http.expectOne('/api/companies/c%201/product-options').flush({
      currency: 'TND',
      currencyScale: 3,
      units: [{ id: 'u1', code: 'C62', name: 'Unité', decimals: 0 }],
      taxes: [
        { id: 't1', code: 'TVA19', name: 'TVA 19 %', family: 'vat', isDefault: true },
        { id: 't9', code: 'X', name: 'Inconnue', family: 'stamp', isDefault: false },
      ],
      retiredTaxes: [
        { id: 't2', code: 'TVA13', name: 'TVA 13 %', family: 'vat', isDefault: false },
        { id: 't8', code: 'Y', name: 'Inconnue', family: 'stamp', isDefault: false },
      ],
      photosPerProduct: 6,
      photoMaxBytes: 5242880,
      checkReasons: [],
    });

    expect(await pending).toEqual({
      currency: 'TND',
      currencyScale: 3,
      units: [{ id: 'u1', code: 'C62', name: 'Unité', decimals: 0 }],
      taxes: [{ id: 't1', code: 'TVA19', name: 'TVA 19 %', family: 'vat', isDefault: true }],
      retiredTaxes: [
        { id: 't2', code: 'TVA13', name: 'TVA 13 %', family: 'vat', isDefault: false },
      ],
      photosPerProduct: 6,
      photoMaxBytes: 5242880,
      checkReasons: [],
    });
  });

  it('asks which reference a new product would be given, in its category when it has one', async () => {
    const plain = api.referencePreview('c1', null);
    http
      .expectOne('/api/companies/c1/product-reference-preview')
      .flush({ reference: 'ART-00042', reservedOnOpen: false });
    expect(await plain).toEqual({ reference: 'ART-00042', reservedOnOpen: false });

    const filed = api.referencePreview('c1', 'k1');
    http
      .expectOne('/api/companies/c1/product-reference-preview?categoryId=k1')
      .flush({ reference: 'BOI-0001', reservedOnOpen: true });
    expect(await filed).toEqual({ reference: 'BOI-0001', reservedOnOpen: true });
  });

  it('reserves a reference, then writes the same number in another category', async () => {
    const first = api.reserveReference('c1', null, null);
    const opened = http.expectOne('/api/companies/c1/product-reference-reservations');
    expect(opened.request.method).toBe('POST');
    expect(opened.request.body).toEqual({ categoryId: null, number: null });
    opened.flush({ reference: 'ART-00042', number: 42 });
    expect(await first).toEqual({ reference: 'ART-00042', number: 42 });

    const again = api.reserveReference('c1', 'k1', 42);
    const filed = http.expectOne('/api/companies/c1/product-reference-reservations');
    expect(filed.request.body).toEqual({ categoryId: 'k1', number: 42 });
    filed.flush({ reference: 'BOI-0042', number: 42 });
    expect(await again).toEqual({ reference: 'BOI-0042', number: 42 });
  });

  it('reads a product with nulls where the API sent none', async () => {
    const pending = api.product('c1', 'p 1');
    http.expectOne('/api/companies/c1/products/p%201').flush({
      id: 'p 1',
      version: 4,
      reference: 'ART-001',
      name: 'Portable',
      kind: 'service',
      unitId: 'u1',
      unitPriceNet: '10.0000',
      isActive: false,
    });

    expect(await pending).toEqual({
      id: 'p 1',
      version: 4,
      reference: 'ART-001',
      name: 'Portable',
      description: null,
      kind: 'service',
      unitId: 'u1',
      unitName: '',
      unitPriceNet: '10.0000',
      costPrice: null,
      unitPriceGross: null,
      margin: null,
      marginPercent: null,
      markupPercent: null,
      categoryId: null,
      barcodes: [],
      defaultTaxComponentIds: [],
      isActive: false,
      customFields: {},
      tracking: 'none',
      substitutionGroup: null,
      mainPhotoId: null,
      priceReview: null,
      toCheck: false,
      checkNote: null,
      zeroPriceIntended: false,
      checkReasons: [],
      vendorIds: [],
      vendors: [],
      mergedInto: null,
    });
  });

  it('reads « À vérifier » as the API says it, leaving out a reason this screen does not know', async () => {
    const pending = api.product('c1', 'p1');
    http.expectOne('/api/companies/c1/products/p1').flush({
      ...laptop,
      id: 'p1',
      toCheck: true,
      checkNote: 'Prix à confirmer',
      zeroPriceIntended: true,
      checkReasons: ['to_count', 'from_the_future', 'price_missing'],
    });
    expect(await pending).toEqual(
      expect.objectContaining({
        toCheck: true,
        checkNote: 'Prix à confirmer',
        zeroPriceIntended: true,
        checkReasons: ['price_missing', 'to_count'],
      }),
    );
  });

  it('asks for what is to check, and for what is missing, each reason named', () => {
    const search = {
      ...everyProduct,
      toCheck: true,
      checkReasons: ['price_missing' as const, 'to_count' as const],
    };
    expect(api.exportUrl('c1', search, 'csv')).toBe(
      '/api/companies/c1/exports/products.csv?toCheck=true&checkReason%5B%5D=price_missing&checkReason%5B%5D=to_count',
    );
  });

  it('downloads who the products it finds are bought from, under the list’s own search', () => {
    expect(api.vendorsExportUrl('c1', { ...everyProduct, toCheck: true }, 'xlsx')).toBe(
      '/api/companies/c1/exports/product-vendors.xlsx?toCheck=true',
    );
  });

  it('downloads the categories as a file in either format, with nothing to search', () => {
    expect(api.categoriesExportUrl('c1', 'csv')).toBe(
      '/api/companies/c1/exports/product-categories.csv',
    );
    expect(api.categoriesExportUrl('c1', 'xlsx')).toBe(
      '/api/companies/c1/exports/product-categories.xlsx',
    );
  });

  it('reads the product a product merged away points at', async () => {
    const kept = { id: 'p1', reference: 'ART-001', name: 'Portable 14"' };
    const pending = api.product('c1', 'p2');
    http
      .expectOne('/api/companies/c1/products/p2')
      .flush({ ...laptop, id: 'p2', reference: 'ART-001B', mergedInto: kept });

    expect((await pending).mergedInto).toEqual(kept);
  });

  it('reads how a product is tracked, and an unknown answer as none', async () => {
    const serial = api.product('c1', 'p1');
    http
      .expectOne('/api/companies/c1/products/p1')
      .flush({ ...laptop, id: 'p1', tracking: 'serial' });
    expect((await serial).tracking).toBe('serial');

    const odd = api.product('c1', 'p1');
    http
      .expectOne('/api/companies/c1/products/p1')
      .flush({ ...laptop, id: 'p1', tracking: 'batch' });
    expect((await odd).tracking).toBe('none');
  });

  it('writes the codes of a product as one list and reads back what the API kept', async () => {
    const codes = [
      { role: 'unit' as const, code: '3017620422003', quantity: 1, supplierId: null },
      { role: 'pack' as const, code: '13017620422000', quantity: 12, supplierId: null },
    ];
    const saved = api.replaceBarcodes('c1', 'p 1', codes, 3);
    const put = http.expectOne('/api/companies/c1/products/p%201/barcodes');
    expect(put.request.method).toBe('PUT');
    expect(put.request.body).toEqual({ barcodes: codes, version: 3 });
    put.flush({ productId: 'p 1', barcodes: codes, version: 4 });

    // The codes are shown beside the product form: the version they left is the one its next save stands on.
    expect(await saved).toEqual({ barcodes: codes, version: 4 });
  });

  it('reads the labels of the products asked for, naming each in the order asked', async () => {
    const read = api.labels('c1', ['p2', 'p1']);
    const request = http.expectOne(
      (req) =>
        req.url === '/api/companies/c1/product-labels' &&
        req.params.getAll('productId[]')?.join() === 'p2,p1',
    );
    expect(request.request.method).toBe('GET');
    request.flush([
      { productId: 'p2', reference: 'B', name: 'Boîte', codes: [] },
      {
        productId: 'p1',
        reference: 'A',
        name: 'Vis',
        codes: [{ code: '4006381333931', role: 'unit', quantity: 1, priceGross: '1.190' }],
      },
    ]);
    expect(await read).toEqual([
      { productId: 'p2', reference: 'B', name: 'Boîte', codes: [] },
      {
        productId: 'p1',
        reference: 'A',
        name: 'Vis',
        codes: [{ code: '4006381333931', role: 'unit', quantity: 1, priceGross: '1.190' }],
      },
    ]);
  });

  it('reads what one scan names, sending the scan as it came, and answers null when no product holds it', async () => {
    const scanned = api.scan('c1', ']C10113017620422000\x1d10LOT 7');
    const get = http.expectOne(
      (req) =>
        req.url === '/api/companies/c1/product-scan' &&
        req.params.get('code') === ']C10113017620422000\x1d10LOT 7',
    );
    get.flush({
      productId: 'p1',
      reference: 'ART-001',
      name: 'Pâte',
      isActive: true,
      code: '13017620422000',
      role: 'pack',
      quantity: 12,
      lot: 'LOT 7',
      unitPriceNet: '12.500',
      mainPhotoId: 'ph1',
    });
    expect(await scanned).toEqual({
      productId: 'p1',
      reference: 'ART-001',
      name: 'Pâte',
      isActive: true,
      code: '13017620422000',
      role: 'pack',
      quantity: 12,
      lot: 'LOT 7',
      useBy: null,
      serial: null,
      unitPriceNet: '12.500',
      mainPhotoId: 'ph1',
    });

    const none = api.scan('c1', '999');
    http
      .expectOne((req) => req.url === '/api/companies/c1/product-scan')
      .flush(null, { status: 404, statusText: 'Not Found' });
    expect(await none).toBeNull();

    const down = api.scan('c1', '999');
    http
      .expectOne((req) => req.url === '/api/companies/c1/product-scan')
      .flush(null, { status: 500, statusText: 'Error' });
    // A failure it names no case for keeps its status, never said as a value to correct.
    await expect(down).rejects.toEqual(new ProductsRefused({ unknown: '500' }));
  });

  it('names the row a refusal is about, and whose code it is when another product holds it', async () => {
    const taken = api.replaceBarcodes('c1', 'p1', [], 1);
    http.expectOne('/api/companies/c1/products/p1/barcodes').flush(
      {
        detail: 'barcodes.1.code: 03017620422003 is already a code of ART-001.',
        violations: [
          {
            propertyPath: 'barcodes.1.code',
            message: '03017620422003 is already a code of ART-001.',
            payload: {
              reason: 'barcode_taken',
              params: { reference: 'ART-001', code: '03017620422003' },
            },
          },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(taken).rejects.toMatchObject({
      refusal: { code: 'barcode_taken', index: 1, field: 'code', heldBy: 'ART-001' },
    });

    // The holder is read from the parameter alone: the English detail is never parsed for it.
    const unnamed = api.replaceBarcodes('c1', 'p1', [], 1);
    http
      .expectOne('/api/companies/c1/products/p1/barcodes')
      .flush(
        { detail: 'barcodes.1.code: 03017620422003 is already a code of ART-001.' },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(unnamed).rejects.toMatchObject({
      refusal: { code: 'barcode_taken', index: 1, field: 'code', heldBy: null },
    });

    const shape = api.replaceBarcodes('c1', 'p1', [], 1);
    http
      .expectOne('/api/companies/c1/products/p1/barcodes')
      .flush(
        { violations: [{ propertyPath: 'barcodes[2].role', message: 'Choose a valid role.' }] },
        { status: 422, statusText: 'Unprocessable' },
      );
    await expect(shape).rejects.toMatchObject({
      refusal: { code: 'invalid', index: 2, field: 'role', heldBy: null, reason: null, params: {} },
    });

    const reasoned = api.replaceBarcodes('c1', 'p1', [], 1);
    http.expectOne('/api/companies/c1/products/p1/barcodes').flush(
      {
        violations: [
          {
            propertyPath: 'barcodes.1.quantity',
            message: 'One scan enters 1 to 1000000 pieces.',
            payload: { reason: 'whole_number_between', params: { min: 1, max: 1000000 } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    await expect(reasoned).rejects.toMatchObject({
      refusal: {
        code: 'invalid',
        index: 1,
        field: 'quantity',
        reason: 'whole_number_between',
        params: { min: 1, max: 1000000 },
      },
    });

    const stale = api.replaceBarcodes('c1', 'p1', [], 1);
    http
      .expectOne('/api/companies/c1/products/p1/barcodes')
      .flush(
        { type: '/problems/record-changed', title: 'Saved since' },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(stale).rejects.toMatchObject({
      refusal: { code: 'record_changed', index: null, field: null, heldBy: null },
    });
  });

  it('creates and revises a product with the body the API takes', async () => {
    const created = api.createProduct('c1', laptop);
    const post = http.expectOne('/api/companies/c1/products');
    expect(post.request.method).toBe('POST');
    expect(post.request.body).toEqual(laptop);
    post.flush({ ...laptop, id: 'p1', unitPriceNet: '1250.5000' });
    expect((await created).unitPriceNet).toBe('1250.5000');

    const revised = api.reviseProduct('c1', 'p1', laptop, 2);
    const put = http.expectOne('/api/companies/c1/products/p1');
    expect(put.request.method).toBe('PUT');
    expect(put.request.body).toEqual({ ...laptop, version: 2 });
    put.flush({ ...laptop, id: 'p1', version: 3 });
    expect((await revised).version).toBe(3);
  });

  it('tells a version saved since from a reference taken', async () => {
    const changed = api.reviseProduct('c1', 'p1', laptop, 2);
    http
      .expectOne('/api/companies/c1/products/p1')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(changed).rejects.toMatchObject({ code: 'record_changed' });

    const taken = api.reviseProduct('c1', 'p1', laptop, 2);
    http
      .expectOne('/api/companies/c1/products/p1')
      .flush({ type: '/errors/409' }, { status: 409, statusText: 'Conflict' });
    await expect(taken).rejects.toMatchObject({ code: 'reference_taken' });
  });

  it('reads one page of products as the API searched, narrowed and sorted it, with the total', async () => {
    const pending = api.products('c1', {
      page: 2,
      itemsPerPage: 50,
      q: ' écran ',
      kinds: ['goods', 'service'],
      trackings: ['lot', 'serial'],
      categoryIds: ['k1'],
      isActive: false,
      toCheck: null,
      checkReasons: [],
      intervals: { 'unitPriceNet.min': '5', 'unitPriceNet.max': '99.5' },
      order: { key: 'category', direction: 'desc' },
    });
    const request = http.expectOne((req) => req.url === '/api/companies/c1/products');
    expect(request.request.headers.get('Accept')).toBe('application/ld+json');
    expect(request.request.params.toString()).toBe(
      'page=2&itemsPerPage=50&q=%C3%A9cran&kind%5B%5D=goods&kind%5B%5D=service&tracking%5B%5D=lot&tracking%5B%5D=serial&categoryId%5B%5D=k1&isActive=false&unitPriceNet%5Bmin%5D=5&unitPriceNet%5Bmax%5D=99.5&order%5Bcategory%5D=desc',
    );
    request.flush({ member: [{ ...laptop, id: 'p1' }], totalItems: 77 });

    const page = await pending;
    expect(page.total).toBe(77);
    expect(page.rows.map((row) => row.reference)).toEqual(['ART-001']);
  });

  it('leaves out of the query what the list does not narrow by', async () => {
    const pending = api.products('c1', everyProduct);
    const request = http.expectOne((req) => req.url === '/api/companies/c1/products');
    expect(request.request.params.toString()).toBe('page=1&itemsPerPage=25');
    request.flush({ member: [], totalItems: 0 });

    await expect(pending).resolves.toEqual({ rows: [], total: 0 });
  });

  it('answers each refusal with the code the screens translate', async () => {
    const kept = api.reviseProduct('c1', 'p1', { ...laptop, tracking: 'lot' }, 1);
    http.expectOne('/api/companies/c1/products/p1').flush(
      {
        detail: 'tracking: Stock of ART-001 was moved without lots, so it stays that way.',
        violations: [
          {
            propertyPath: 'tracking',
            message: 'x',
            payload: { reason: 'tracking_kept_by_stock' },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    // The field says why; the form's own line is the one every refused field shares.
    await expect(kept).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'tracking', reason: 'tracking_kept_by_stock', params: {} }],
    });

    // A service is never tracked: refused on the same field for another reason.
    const service = api.createProduct('c1', { ...laptop, kind: 'service', tracking: 'lot' });
    http.expectOne('/api/companies/c1/products').flush(
      {
        detail:
          'tracking: A service holds no stock, so it is tracked neither by lot nor by serial.',
        violations: [
          { propertyPath: 'tracking', message: 'x', payload: { reason: 'service_untracked' } },
        ],
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    await expect(service).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'tracking', reason: 'service_untracked', params: {} }],
    });

    const taken = api.createProduct('c1', laptop);
    http
      .expectOne('/api/companies/c1/products')
      .flush(null, { status: 409, statusText: 'Conflict' });
    await expect(taken).rejects.toEqual(new ProductsRefused('reference_taken'));

    // The API names the field: the reference is said under it, and above the form in the reader's own words.
    const named = api.createProduct('c1', laptop);
    http.expectOne('/api/companies/c1/products').flush(
      {
        violations: [
          {
            propertyPath: 'reference',
            message: 'x',
            payload: { reason: 'reference_taken', params: {} },
          },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(named).rejects.toMatchObject({
      code: 'reference_taken',
      refusals: [{ field: 'reference', reason: 'reference_taken', params: {} }],
    });

    // A code another product answers to is a 409 too: it is said as the code taken, never as the reference.
    const coded = api.createProduct('c1', laptop);
    http.expectOne('/api/companies/c1/products').flush(
      {
        violations: [
          {
            propertyPath: 'barcodes.0.code',
            message: 'x',
            payload: { reason: 'barcode_taken', params: { reference: 'ART-001', code: '123' } },
          },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(coded).rejects.toMatchObject({ code: 'barcode_taken' });

    const invalid = api.reviseProduct('c1', 'p1', laptop, 1);
    http
      .expectOne('/api/companies/c1/products/p1')
      .flush(null, { status: 422, statusText: 'Unprocessable' });
    await expect(invalid).rejects.toEqual(new ProductsRefused('invalid'));

    const hidden = api.products('c1', everyProduct);
    http
      .expectOne((req) => req.url === '/api/companies/c1/products')
      .flush(null, { status: 404, statusText: 'Not Found' });
    await expect(hidden).rejects.toEqual(new ProductsRefused('not_found'));

    const offline = api.products('c1', everyProduct);
    http
      .expectOne((req) => req.url === '/api/companies/c1/products')
      .error(new ProgressEvent('error'));
    await expect(offline).rejects.toEqual(new ProductsRefused('network'));
  });

  it("names each field a product's or a category's save was refused on", async () => {
    const created = api.createProduct('c1', laptop);
    http.expectOne('/api/companies/c1/products').flush(
      {
        violations: [
          { propertyPath: 'unitId', message: 'x', payload: { reason: 'unknown_choice' } },
          {
            propertyPath: 'customFields.sector',
            message: 'x',
            payload: { reason: 'invalid_text', params: { max: 200 } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );
    await expect(created).rejects.toMatchObject({
      code: 'invalid',
      refusals: [
        { field: 'unitId', reason: 'unknown_choice', params: {} },
        { field: 'custom__sector', reason: 'invalid_text', params: { max: 200 } },
      ],
    });

    const category = api.createCategory('c1', { name: 'x', parentId: null });
    http.expectOne('/api/companies/c1/product-categories').flush(
      {
        violations: [{ propertyPath: 'name', message: 'x', payload: { reason: 'invalid_text' } }],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );
    // A category's form names its fields too: what it was refused for is said under each.
    await expect(category).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'name', reason: 'invalid_text', params: {} }],
    });
  });

  it('manages categories, a taken name and a category in use each saying so', async () => {
    const list = api.categories('c1');
    http
      .expectOne('/api/companies/c1/product-categories')
      .flush([{ id: 'k1', name: 'Matériel', productCount: 2, childCount: 1 }]);
    expect(await list).toEqual([
      {
        id: 'k1',
        name: 'Matériel',
        parentId: null,
        productCount: 2,
        childCount: 1,
        offersDelete: false,
        version: 0,
      },
    ]);

    const created = api.createCategory('c1', { name: 'Portables', parentId: 'k1' });
    const post = http.expectOne('/api/companies/c1/product-categories');
    expect(post.request.body).toEqual({ name: 'Portables', parentId: 'k1' });
    post.flush(
      { violations: [{ propertyPath: 'name', message: 'x', payload: { reason: 'name_taken' } }] },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(created).rejects.toEqual(
      new ProductsRefused('invalid', [{ field: 'name', reason: 'name_taken', params: {} }]),
    );

    const revised = api.reviseCategory('c1', 'k 2', { name: 'Portables', parentId: null }, 5);
    const put = http.expectOne('/api/companies/c1/product-categories/k%202');
    expect([put.request.method, put.request.body]).toEqual([
      'PUT',
      { name: 'Portables', parentId: null, version: 5 },
    ]);
    put.flush({
      id: 'k 2',
      name: 'Portables',
      parentId: null,
      productCount: 0,
      childCount: 0,
      offersDelete: true,
      version: 6,
    });
    expect(await revised).toMatchObject({ id: 'k 2', version: 6 });

    const changed = api.reviseCategory('c1', 'k 2', { name: 'Ordinateurs', parentId: null }, 5);
    http
      .expectOne('/api/companies/c1/product-categories/k%202')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(changed).rejects.toEqual(new ProductsRefused('record_changed'));
  });

  it('asks the API what a price comes to with its taxes, one line per quantity, saving nothing', async () => {
    const counted = api.pricePreview('c1', '100.000', ['t1', 't2'], ['1', '12']);
    const post = http.expectOne('/api/companies/c1/price-preview');
    expect(post.request.method).toBe('POST');
    expect(post.request.body).toEqual({
      unitPriceNet: '100.000',
      taxComponentIds: ['t1', 't2'],
      quantities: ['1', '12'],
    });
    post.flush({
      prices: [
        { quantity: '1', net: '100.000', tax: '20.190', total: '120.190' },
        { quantity: '12', net: '1200.000', tax: '242.280', total: '1442.280' },
      ],
    });
    expect(await counted).toEqual([
      { quantity: '1', net: '100.000', tax: '20.190', total: '120.190' },
      { quantity: '12', net: '1200.000', tax: '242.280', total: '1442.280' },
    ]);

    const refused = api.pricePreview('c1', '100.000', ['nope'], ['1']);
    http
      .expectOne('/api/companies/c1/price-preview')
      .flush({}, { status: 422, statusText: 'Unprocessable Content' });
    await expect(refused).rejects.toBeInstanceOf(ProductsRefused);

    // A price no amount holds comes back refused on the price, in a reason the calculator words.
    const tooLarge = api.pricePreview('c1', '9999999999', [], ['20']);
    http.expectOne('/api/companies/c1/price-preview').flush(
      {
        violations: [
          {
            propertyPath: 'unitPriceNet',
            message: 'Too large.',
            payload: { reason: 'amount_too_large', params: [] },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );
    await expect(tooLarge).rejects.toMatchObject({
      refusals: [{ field: 'unitPriceNet', reason: 'amount_too_large', params: {} }],
    });
  });
});
