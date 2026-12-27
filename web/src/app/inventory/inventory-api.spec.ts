// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { SILENT } from '../shared/feedback/activity-interceptor';
import { IDS_PER_QUESTION, idQuestions } from '../shared/form/pick-api';
import { TextsParts } from '../shared/i18n/texts-part';
import { InventoryApi } from './inventory-api';
import type { StockLocationInput, StockLocationRow, StockMovementRow } from './inventory-types';
import type { PlanStep } from './stock-plan-draft';

const zone: StockLocationRow = {
  id: 'l2',
  establishmentId: 'e1',
  parentId: 'l1',
  kind: 'zone',
  code: 'Z1',
  name: 'Zone froide',
  isDefault: false,
  childCount: 1,
  movementCount: 4,
  drawnOnFloorId: null,
  version: 2,
};

/** A search that asks for nothing but the first page, so a case names only what it changes. */
const SEARCH = {
  page: 1,
  itemsPerPage: 25,
  q: '',
  locationIds: [],
  establishmentIds: [],
  productIds: [],
  negative: null,
  expired: null,
  intervals: {},
  order: null,
} as const;

const received: StockMovementRow = {
  id: 'm1',
  productId: 'p1',
  productReference: 'ART-1',
  productName: 'Portable',
  unitCode: 'C62',
  unitDecimals: 0,
  locationId: 'l1',
  locationCode: '000',
  locationName: 'Siège',
  kind: 'in',
  quantity: '10.000',
  sourceType: 'receipt',
  sourceId: null,
  lotCode: null,
  reason: null,
  note: null,
  recordedBy: 'u1',
  vendorId: null,
  vendorName: null,
  supplierReference: null,
  receivedOn: null,
  at: '2026-09-15T09:00:00+00:00',
  costTyped: false,
  costToComplete: false,
  withoutStock: false,
  attachmentCount: null,
  reversesMovementId: null,
  reversedById: null,
  reversible: false,
};

describe('InventoryApi', () => {
  let api: InventoryApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: TextsParts, useValue: { open: vi.fn(async () => undefined) } },
      ],
    });
    api = TestBed.inject(InventoryApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  /** The stock map's « Ce qu'il y a ici »: the goods whose home is a place or a place under it. */
  it('reads which goods have their home at a place', async () => {
    const homes = api.locationHomes('c 1', 'l/1');
    http.expectOne('/api/companies/c%201/stock-locations/l%2F1/homes').flush([
      {
        id: 'h1',
        productId: 'p1',
        productReference: 'VIS-6X40',
        productName: 'Vis 6x40',
        locationId: 'b1',
        locationCode: 'R1-A1',
        main: true,
      },
    ]);

    expect(await homes).toEqual([
      {
        productId: 'p1',
        productReference: 'VIS-6X40',
        productName: 'Vis 6x40',
        locationId: 'b1',
        locationCode: 'R1-A1',
        main: true,
      },
    ]);
  });

  /** The map's search: one answer per product found, in the order asked; a product found nowhere is absent. */
  it('reads where goods are, grouped by product in the order asked', async () => {
    const row = (productId: string, reference: string, code: string, quantity: string) => ({
      key: code,
      floorId: 'f1',
      locationId: code,
      locationCode: code,
      locationName: code,
      productId,
      productReference: reference,
      productName: reference,
      unitName: 'Pièce',
      unitDecimals: 0,
      quantity,
      lines: [{ locationId: code, locationCode: code, locationName: code, quantity }],
    });
    const found = api.whereabouts('c 1', ['p2', 'p1', 'p3']);
    http
      .expectOne(
        (request) =>
          request.url === '/api/companies/c%201/stock-whereabouts' &&
          request.params.getAll('productId[]')?.join() === 'p2,p1,p3',
      )
      .flush([
        row('p2', 'RON-M6', 'R1', '10.000'),
        row('p2', 'RON-M6', 'R2', '40.000'),
        row('p1', 'VIS', 'R1', '3.000'),
      ]);

    const answer = await found;
    expect(answer.map((one) => [one.productId, one.rows.map((r) => r.locationCode)])).toEqual([
      ['p2', ['R1', 'R2']],
      ['p1', ['R1']],
    ]);
    expect(answer[0]).toMatchObject({
      productReference: 'RON-M6',
      unitName: 'Pièce',
      unitDecimals: 0,
    });

    // Nothing asked, nothing sent.
    expect(await api.whereabouts('c1', [])).toEqual([]);
    http.verify();
  });

  it('finds a long list of products in questions of IDS_PER_QUESTION, never more at once', async () => {
    const ids = Array.from({ length: IDS_PER_QUESTION + 1 }, (_, at) => `p${at}`);
    const row = (productId: string) => ({
      key: productId,
      floorId: 'f1',
      locationId: 'R1',
      locationCode: 'R1',
      locationName: 'R1',
      productId,
      productReference: productId,
      productName: productId,
      unitName: 'Pièce',
      unitDecimals: 0,
      quantity: '1.000',
      lines: [{ locationId: 'R1', locationCode: 'R1', locationName: 'R1', quantity: '1.000' }],
    });
    const found = api.whereabouts('c1', ids);

    for (const question of idQuestions(ids)) {
      const request = await vi.waitFor(() =>
        http.expectOne((each) => each.url === '/api/companies/c1/stock-whereabouts'),
      );
      expect(request.request.params.getAll('productId[]')).toEqual(question);
      request.flush(question.map(row));
    }

    expect((await found).map((one) => one.productId)).toEqual(ids);
    http.verify();
  });

  it('asks what a long count sheet would change in questions of IDS_PER_QUESTION, each product once', async () => {
    const ids = Array.from({ length: IDS_PER_QUESTION + 1 }, (_, at) => `p${at}`);
    const contexts = api.countContexts('c1', [...ids, 'p0']);

    for (const question of idQuestions(ids)) {
      const request = await vi.waitFor(() =>
        http.expectOne((each) => each.url === '/api/companies/c1/stock-counts/context'),
      );
      expect(request.request.params.getAll('productIds[]')).toEqual(question);
      request.flush({
        items: question.map((productId) => ({ productId, places: [], homeLocationIds: [] })),
      });
    }

    expect((await contexts).map((one) => one.productId)).toEqual(ids);
    http.verify();
  });

  it('reads the options, the stock and the locations', async () => {
    const options = api.options('c 1');
    http.expectOne('/api/companies/c%201/stock-options').flush({
      establishments: [{ id: 'e1', code: '000', name: 'Siège' }],
      planShapes: [{ shape: 'rack', width: '2.400', depth: '0.600' }],
      structureShapes: [{ kind: 'wall', width: '5.000', depth: '0.150', height: '2.800' }],
      sharedLocationCode: 'label',
    });
    expect(await options).toEqual({
      establishments: [{ id: 'e1', code: '000', name: 'Siège' }],
      // The palette's shapes come from the API at THIS company's sizes, as metres the screen can work in.
      planShapes: [{ shape: 'rack', width: 2.4, depth: 0.6 }],
      // The structure tools the same way, and with a height, which no palette shape carries.
      structureShapes: [{ kind: 'wall', width: 5, depth: 0.15, height: 2.8 }],
      // What a code several establishments share names, as the company chose.
      sharedLocationCode: 'label',
    });

    // An older API that does not send them yet leaves both palettes empty rather than undefined.
    const bare = api.options('c2');
    http.expectOne('/api/companies/c2/stock-options').flush({ establishments: [] });
    expect([(await bare).planShapes, (await bare).structureShapes]).toEqual([[], []]);
    expect((await bare).sharedLocationCode).toBe('in_hand');

    const levels = api.levels('c1', SEARCH);
    const level = {
      id: 'p1:l1',
      productId: 'p1',
      productReference: 'ART-1',
      productName: 'Portable',
      unitCode: 'C62',
      unitName: 'Unité',
      unitDecimals: 0,
      locationId: 'l1',
      locationCode: '000',
      locationName: 'Siège',
      establishmentId: 'e1',
      quantity: '-2.000',
    };
    http
      .expectOne((candidate) => candidate.url === '/api/companies/c1/stock-levels')
      .flush({
        member: [
          level,
          {
            ...level,
            id: 'p1:l1:k1',
            lotId: 'k1',
            lotCode: 'L-07',
            lotExpiresOn: '2027-05-31',
            lotReleased: true,
            mainPhotoId: 'ph1',
          },
        ],
        totalItems: 7,
      });
    // An untracked product's level carries no lot; a tracked one's names its lot and the day it is used by. A row
    // names its product's main photo when there is one, and says null when the API sent none.
    expect(await levels).toEqual({
      rows: [
        {
          ...level,
          lotId: null,
          lotCode: null,
          lotExpiresOn: null,
          lotReleased: false,
          mainPhotoId: null,
        },
        {
          ...level,
          id: 'p1:l1:k1',
          lotId: 'k1',
          lotCode: 'L-07',
          lotExpiresOn: '2027-05-31',
          lotReleased: true,
          mainPhotoId: 'ph1',
        },
      ],
      total: 7,
    });

    const locations = api.locations('c1');
    http.expectOne('/api/companies/c1/stock-locations').flush([{ ...zone, kind: 'cellar' }]);
    expect(await locations).toEqual([{ ...zone, kind: 'zone' }]);
  });

  it('asks what is on hand of a document’s products at its establishment, quietly, and nothing for no product', async () => {
    const asked = api.onHand('c1', 'e1', ['p1', 'p2']);
    const request = http.expectOne(
      (each) => each.url === '/api/companies/c1/stock-options/on-hand',
    );
    expect(request.request.params.getAll('ids[]')).toEqual(['p1', 'p2']);
    expect(request.request.params.get('establishmentId')).toBe('e1');
    expect(request.request.context.get(SILENT)).toBe(true);
    request.flush({ items: [{ productId: 'p1', unitId: 'u1', onHand: '6.500' }] });
    expect(await asked).toEqual([{ productId: 'p1', unitId: 'u1', onHand: '6.500' }]);

    const main = api.onHand('c1', null, ['p1']);
    const unnamed = http.expectOne(
      (each) => each.url === '/api/companies/c1/stock-options/on-hand',
    );
    expect(unnamed.request.params.has('establishmentId')).toBe(false);
    unnamed.flush({});
    expect(await main).toEqual([]);

    // A longer document is asked in questions of a hundred, every product answered, never its first hundred alone.
    const many = Array.from({ length: 101 }, (_, at) => `p${at}`);
    const all = api.onHand('c1', 'e1', many);
    const firstQuestion = http.expectOne(
      (each) => each.url === '/api/companies/c1/stock-options/on-hand',
    );
    expect(firstQuestion.request.params.getAll('ids[]')).toEqual(many.slice(0, 100));
    firstQuestion.flush({ items: [{ productId: 'p0', unitId: 'u1', onHand: '1.000' }] });
    const secondQuestion = await vi.waitFor(() =>
      http.expectOne((each) => each.url === '/api/companies/c1/stock-options/on-hand'),
    );
    expect(secondQuestion.request.params.getAll('ids[]')).toEqual(['p100']);
    expect(secondQuestion.request.params.get('establishmentId')).toBe('e1');
    secondQuestion.flush({ items: [{ productId: 'p100', unitId: 'u1', onHand: '2.000' }] });
    expect((await all).map((item) => item.productId)).toEqual(['p0', 'p100']);

    expect(await api.onHand('c1', 'e1', [])).toEqual([]);
    http.verify();
  });

  it('asks what a receipt would do to a cost, leaving out what is not typed yet', async () => {
    const typed = api.receiptCost('c1', 'p1', '10', '1400');
    const asked = http.expectOne(
      (request) => request.url === '/api/companies/c1/stock-options/receipt-cost',
    );
    expect([
      asked.request.params.get('productId'),
      asked.request.params.get('quantity'),
      asked.request.params.get('unitCost'),
    ]).toEqual(['p1', '10', '1400']);
    asked.flush({
      mode: 'suggest',
      costNow: '1200.0000',
      average: '1300.0000',
      lastCost: '1200.0000',
      lastAt: '2026-10-03T13:20:24+00:00',
    });
    expect(await typed).toEqual({
      mode: 'suggest',
      costNow: '1200.0000',
      average: '1300.0000',
      lastCost: '1200.0000',
      lastAt: '2026-10-03T13:20:24+00:00',
    });

    const bare = api.receiptCost('c1', 'p1', '', '');
    const nothing = http.expectOne(
      (request) => request.url === '/api/companies/c1/stock-options/receipt-cost',
    );
    expect(nothing.request.params.has('quantity')).toBe(false);
    expect(nothing.request.params.has('unitCost')).toBe(false);
    nothing.flush({ mode: 'last' });
    // Nothing known reads as null, and an API that does not name the mode reads as the default one.
    expect(await bare).toEqual({
      mode: 'last',
      costNow: null,
      average: null,
      lastCost: null,
      lastAt: null,
    });
  });

  it('reads the document a receipt came with, and asks the vendor picker for the few vendors a person means', async () => {
    const recorded = api.record('c1', {
      operation: 'receive',
      productId: 'p1',
      locationId: 'l1',
      quantity: '10',
      vendorId: 'v1',
      supplierReference: 'BL-2210',
      receivedOn: '2026-10-02',
    });
    const post = http.expectOne('/api/companies/c1/stock-movements');
    expect(post.request.body).toMatchObject({
      vendorId: 'v1',
      supplierReference: 'BL-2210',
      receivedOn: '2026-10-02',
    });
    post.flush({
      ...received,
      vendorId: 'v1',
      vendorName: 'Quincaillerie Ben Salah',
      supplierReference: 'BL-2210',
      receivedOn: '2026-10-02',
    });
    expect(await recorded).toMatchObject({
      vendorId: 'v1',
      vendorName: 'Quincaillerie Ben Salah',
      supplierReference: 'BL-2210',
      receivedOn: '2026-10-02',
    });

    const searched = api.pickVendors('c1', { words: ' ben ' });
    const search = http.expectOne(
      (request) => request.url === '/api/companies/c1/stock-options/vendors',
    );
    expect(search.request.params.get('q')).toBe('ben');
    search.flush([{ id: 'v1', number: 'F-001', name: 'Quincaillerie Ben Salah' }]);
    expect(await searched).toEqual([
      { id: 'v1', number: 'F-001', name: 'Quincaillerie Ben Salah' },
    ]);
  });

  it('asks the picker for the few stocked products a person means, and by id for a named one', async () => {
    const searched = api.pickProducts('c1', { words: '  port ' });
    const search = http.expectOne(
      (request) => request.url === '/api/companies/c1/stock-options/products',
    );
    expect(search.request.params.get('q')).toBe('port');
    search.flush([
      { id: 'p1', reference: 'ART-1', name: 'Portable', unitCode: 'C62', unitDecimals: 0 },
      {
        id: 'p2',
        reference: 'ART-2',
        name: 'Écran',
        unitCode: 'C62',
        unitDecimals: 0,
        homeLocationId: 'l2',
        tracking: 'lot',
      },
    ]);
    // A product at home nowhere in particular — or in two places at once — comes without the field at all, and
    // reads here as null rather than undefined, so the form asks "is there a home" of one value only.
    expect(await searched).toEqual([
      {
        id: 'p1',
        reference: 'ART-1',
        name: 'Portable',
        unitCode: 'C62',
        unitDecimals: 0,
        homeLocationId: null,
        // An API that does not say how a product is tracked reads as untracked.
        tracking: 'none',
      },
      {
        id: 'p2',
        reference: 'ART-2',
        name: 'Écran',
        unitCode: 'C62',
        unitDecimals: 0,
        homeLocationId: 'l2',
        tracking: 'lot',
      },
    ]);

    const named = api.pickProducts('c1', { ids: ['p1', 'p2'] });
    const resolve = http.expectOne(
      (request) => request.url === '/api/companies/c1/stock-options/products',
    );
    // Asking for what a movement names is not a search: the words are left out entirely.
    expect(resolve.request.params.getAll('ids[]')).toEqual(['p1', 'p2']);
    expect(resolve.request.params.has('q')).toBe(false);
    resolve.flush([]);
    expect(await named).toEqual([]);
  });

  it('names the valuation’s file in either format, with nothing to search', () => {
    expect(api.exportValuationUrl('c1', 'csv')).toBe(
      '/api/companies/c1/exports/stock-valuation.csv',
    );
    expect(api.exportValuationUrl('c1', 'xlsx')).toBe(
      '/api/companies/c1/exports/stock-valuation.xlsx',
    );
  });

  it('names the files of the stock and of its movements, with their words, choices and order and no page', () => {
    expect(
      api.exportLevelsUrl(
        'c/1',
        {
          page: 3,
          itemsPerPage: 50,
          q: ' vis ',
          locationIds: ['l1'],
          establishmentIds: [],
          productIds: [],
          negative: 'no',
          expired: null,
          intervals: { 'lotExpiresOn.to': '2026-12-31' },
          order: { key: 'quantity', direction: 'desc' },
        },
        'csv',
      ),
    ).toBe(
      '/api/companies/c%2F1/exports/stock-levels.csv?q=vis&locationId%5B%5D=l1&negative=no&lotExpiresOn%5Bto%5D=2026-12-31&order%5Bquantity%5D=desc',
    );
    expect(
      api.exportMovementsUrl(
        'c/1',
        {
          page: 2,
          itemsPerPage: 25,
          q: '',
          productIds: ['p1'],
          locationIds: [],
          kinds: ['in'],
          sourceTypes: [],
          reasons: [],
          costToComplete: null,
          withoutStock: null,
          intervals: {},
          lot: ' L-1 ',
          order: null,
        },
        'xlsx',
      ),
    ).toBe(
      '/api/companies/c%2F1/exports/stock-movements.xlsx?productId%5B%5D=p1&kind%5B%5D=in&lot=L-1',
    );
  });

  it('asks for one page of movements, sending only what the search narrows to', async () => {
    const narrowed = api.movements('c1', {
      page: 2,
      itemsPerPage: 25,
      q: ' portable ',
      productIds: ['p 1'],
      locationIds: ['l1', 'l2'],
      kinds: ['in', 'out'],
      sourceTypes: ['credit_note'],
      reasons: ['broken'],
      costToComplete: 'yes',
      withoutStock: 'yes',
      intervals: { 'movedAt.from': '2026-10-01' },
      lot: ' L-2408 ',
      order: { key: 'quantity', direction: 'asc' },
    });
    const asked = http.expectOne((request) => request.url === '/api/companies/c1/stock-movements');
    expect(asked.request.headers.get('Accept')).toBe('application/ld+json');
    expect([...asked.request.params.keys()].sort()).toEqual([
      'costToComplete',
      'itemsPerPage',
      'kind[]',
      'locationId[]',
      'lot',
      'movedAt[from]',
      'order[quantity]',
      'page',
      'productId[]',
      'q',
      'reason[]',
      'sourceType[]',
      'withoutStock',
    ]);
    expect(asked.request.params.get('withoutStock')).toBe('yes');
    // Several values of one filter repeat its name; the API ORs them, and ANDs the filters (row 197).
    expect(asked.request.params.getAll('kind[]')).toEqual(['in', 'out']);
    expect(asked.request.params.getAll('locationId[]')).toEqual(['l1', 'l2']);
    expect(asked.request.params.get('movedAt[from]')).toBe('2026-10-01');
    // The words are sent trimmed, and what the search left out is left out rather than sent empty.
    expect(asked.request.params.get('q')).toBe('portable');
    expect(asked.request.params.get('lot')).toBe('L-2408');
    asked.flush({ member: [received], totalItems: 40 });
    expect(await narrowed).toEqual({ rows: [received], total: 40 });

    const all = api.movements('c1', {
      page: 1,
      itemsPerPage: 25,
      q: '',
      productIds: [],
      locationIds: [],
      kinds: [],
      sourceTypes: [],
      reasons: [],
      costToComplete: null,
      withoutStock: null,
      intervals: {},
      lot: null,
      order: null,
    });
    const plain = http.expectOne((request) => request.url === '/api/companies/c1/stock-movements');
    expect([...plain.request.params.keys()].sort()).toEqual(['itemsPerPage', 'page']);
    plain.flush({ member: [], totalItems: 0 });
    expect(await all).toEqual({ rows: [], total: 0 });
  });

  it('creates, revises and deletes a location, and says a code is taken or a location in use', async () => {
    const input: StockLocationInput = {
      establishmentId: 'e1',
      parentId: null,
      kind: 'zone',
      code: 'Z1',
      name: 'Zone froide',
    };

    const created = api.createLocation('c1', input);
    const post = http.expectOne('/api/companies/c1/stock-locations');
    expect([post.request.method, post.request.body]).toEqual(['POST', input]);
    post.flush(zone);
    expect(await created).toEqual(zone);

    const revised = api.reviseLocation('c1', 'l2', input, 2);
    const put = http.expectOne('/api/companies/c1/stock-locations/l2');
    expect([put.request.method, put.request.body]).toEqual(['PUT', { ...input, version: 2 }]);
    put.flush({ detail: 'taken' }, { status: 409, statusText: 'Conflict' });
    await expect(revised).rejects.toMatchObject({ code: 'code_taken' });

    // The API names the field: the code is said under it, the line above the form saying only what no field took.
    const named = api.createLocation('c1', input);
    http.expectOne('/api/companies/c1/stock-locations').flush(
      {
        violations: [
          {
            propertyPath: 'code',
            message: 'x',
            payload: { reason: 'code_taken', params: { code: 'Z1' } },
          },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(named).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'code', reason: 'code_taken', params: { code: 'Z1' } }],
    });

    const changed = api.reviseLocation('c1', 'l2', input, 2);
    http
      .expectOne('/api/companies/c1/stock-locations/l2')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(changed).rejects.toMatchObject({ code: 'record_changed' });

    // Each field a save was refused on is named, for the form to say it under that field.
    const refused = api.createLocation('c1', input);
    http.expectOne('/api/companies/c1/stock-locations').flush(
      {
        violations: [
          {
            propertyPath: 'code',
            message: 'x',
            payload: { reason: 'location_code', params: { max: 32 } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );
    await expect(refused).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'code', reason: 'location_code', params: { max: 32 } }],
    });
  });

  it('deletes a place the plan just made through the records, refused 409 as in use', async () => {
    const deleted = api.deleteLocation('c1', 'l2');
    const del = http.expectOne('/api/companies/c1/record-removals');
    expect(del.request.method).toBe('POST');
    expect(del.request.body).toEqual({ subject: 'stock_location', ids: ['l2'] });
    del.flush({ error: 'record_used' }, { status: 409, statusText: 'Conflict' });
    await expect(deleted).rejects.toMatchObject({ code: 'in_use' });
  });

  it('records a delivery shared over several places in one request, whole or refused', async () => {
    const input = {
      productId: 'p1',
      parts: [
        { locationId: 'l1', quantity: '6' },
        { locationId: 'l2', quantity: '4' },
      ],
      unitCost: '4.25',
    };
    const recorded = api.receiveSplit('c1', input);
    const post = http.expectOne('/api/companies/c1/stock-receipts');
    expect([post.request.method, post.request.body]).toEqual(['POST', input]);
    post.flush({ id: 'm1', productId: 'p1', parts: input.parts, movementIds: ['m1', 'm2'] });
    expect(await recorded).toEqual(['m1', 'm2']);

    const refused = api.receiveSplit('c1', input);
    http.expectOne('/api/companies/c1/stock-receipts').flush(
      {
        violations: [
          { propertyPath: 'locationId', message: 'x', payload: { reason: 'location_twice' } },
        ],
      },
      { status: 422, statusText: 'Unprocessable Entity' },
    );
    // The field and its reason kept, for the form to say it under that field, and their words opened.
    await expect(refused).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'locationId', reason: 'location_twice', params: {} }],
    });
    expect(TestBed.inject(TextsParts).open).toHaveBeenCalledWith('form-refusals');
  });

  // Audit 2026-10-06, H-b3.
  it('counts what was found at several places in one request, and says when it is refused', async () => {
    const input = {
      productId: 'p1',
      parts: [
        { locationId: 'l1', quantity: '6' },
        { locationId: 'l2', quantity: '0' },
      ],
    };
    const counted = api.countSplit('c1', input);
    const post = http.expectOne('/api/companies/c1/stock-counts');
    expect([post.request.method, post.request.body]).toEqual(['POST', input]);
    post.flush({ id: 'm1', productId: 'p1', parts: input.parts, movementIds: ['m1', 'm2'] });
    expect(await counted).toEqual(['m1', 'm2']);

    const refused = api.countSplit('c1', input);
    http.expectOne('/api/companies/c1/stock-counts').flush(
      {
        violations: [
          { propertyPath: 'parts', message: 'x', payload: { reason: 'places_required' } },
        ],
      },
      { status: 422, statusText: 'Unprocessable Entity' },
    );
    await expect(refused).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'parts', reason: 'places_required', params: {} }],
    });
  });

  // Row 74 (b): a loss keeps its photos and the papers that prove it.
  it("reads, attaches and takes off a loss's files, and says why a file is not kept", async () => {
    const listed = api.lossFiles('c1', 'm3');
    http.expectOne('/api/companies/c1/stock-movements/m3/attachments').flush([
      {
        id: 'f1',
        name: 'carton.jpg',
        mime: 'image/jpeg',
        size: 2048,
        createdAt: '2026-10-09T10:00:00+00:00',
      },
    ]);
    expect(await listed).toEqual([
      {
        id: 'f1',
        name: 'carton.jpg',
        mime: 'image/jpeg',
        size: 2048,
        createdAt: '2026-10-09T10:00:00+00:00',
      },
    ]);

    const file = new File(['GIF89a'], 'photo.gif', { type: 'image/gif' });
    const refused = api.attachToLoss('c1', 'm3', file);
    const post = http.expectOne('/api/companies/c1/stock-movements/m3/attachments');
    expect(post.request.method).toBe('POST');
    expect((post.request.body as FormData).get('file')).toBeInstanceOf(File);
    post.flush(
      {
        violations: [
          {
            propertyPath: 'file',
            message: 'A file of type image/gif is not attached.',
            payload: { reason: 'file_type', params: { types: 'application/pdf,image/png' } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Entity' },
    );
    await expect(refused).rejects.toMatchObject({
      code: 'file_refused',
      refusals: [
        { field: 'file', reason: 'file_type', params: { types: 'application/pdf,image/png' } },
      ],
    });
    const large = api.attachToLoss('c1', 'm3', file);
    http
      .expectOne('/api/companies/c1/stock-movements/m3/attachments')
      .flush('', { status: 413, statusText: 'Payload Too Large' });
    await expect(large).rejects.toMatchObject({ code: 'file_too_large' });

    const removed = api.detachFromLoss('c1', 'm3', 'f1');
    const del = http.expectOne('/api/companies/c1/stock-movements/m3/attachments/f1');
    expect(del.request.method).toBe('DELETE');
    del.flush(null, { status: 404, statusText: 'Not Found' });
    await expect(removed).rejects.toMatchObject({ code: 'not_found' });
    const full = api.restoreToLoss('c1', 'm3', 'f1');
    const restore = http.expectOne('/api/companies/c1/stock-movements/m3/attachments/f1/restore');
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
      { status: 422, statusText: 'Unprocessable Entity' },
    );
    await expect(full).rejects.toMatchObject({ code: 'files_full' });
    const gone = api.restoreToLoss('c1', 'm3', 'f1');
    http
      .expectOne('/api/companies/c1/stock-movements/m3/attachments/f1/restore')
      .flush(null, { status: 404, statusText: 'Not Found' });
    await expect(gone).rejects.toMatchObject({ code: 'not_found' });
    expect(api.lossFileUrl('c1', 'm3', 'f1')).toBe(
      '/api/companies/c1/stock-movements/m3/attachments/f1/content',
    );
  });

  // docs/SPEC.md § 7, audit 2026-10-06 C challenge 9.
  it('enters the cost of a receipt left to complete, and says when its cost is already known', async () => {
    const entered = api.enterReceiptCost('c1', 'm1', '1200.5', null);
    const post = http.expectOne('/api/companies/c1/stock-movements/m1/cost');
    expect([post.request.method, post.request.body]).toEqual(['POST', { unitCost: '1200.5' }]);
    post.flush({
      id: 'm1',
      productId: 'p1',
      kind: 'in',
      sourceType: 'receipt',
      costTyped: true,
      costToComplete: false,
    });
    expect(await entered).toMatchObject({ id: 'm1', costTyped: true, costToComplete: false });

    const known = api.enterReceiptCost('c1', 'm1', '1300', 'last');
    const again = http.expectOne('/api/companies/c1/stock-movements/m1/cost');
    expect(again.request.body).toEqual({ unitCost: '1300', applyCost: 'last' });
    again.flush(
      {
        violations: [
          { propertyPath: '', message: 'known', payload: { reason: 'receipt_cost_known' } },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(known).rejects.toMatchObject({
      refusals: [{ field: '', reason: 'receipt_cost_known' }],
    });
  });

  it('reads the cost a receipt has with those it replaced, and puts it right from the one it was shown', async () => {
    const read = api.receiptCostHistory('c1', 'm1');
    const corrections = [
      {
        unitCost: '80.0000',
        typedBy: 'Sami',
        replacedBy: 'Leila',
        at: '2026-12-01T09:00:00+00:00',
      },
    ];
    const get = http.expectOne('/api/companies/c1/stock-movements/m1/cost');
    expect(get.request.method).toBe('GET');
    get.flush({ unitCost: '8.0000', typed: true, typedBy: 'Leila', corrections });
    expect(await read).toEqual({ unitCost: '8.0000', typed: true, typedBy: 'Leila', corrections });

    const corrected = api.correctReceiptCost('c1', 'm1', '7.5', '8.0000', null);
    const put = http.expectOne('/api/companies/c1/stock-movements/m1/cost');
    expect([put.request.method, put.request.body]).toEqual([
      'PUT',
      { unitCost: '7.5', replaces: '8.0000' },
    ]);
    put.flush({ id: 'm1', sourceType: 'receipt', costTyped: true });
    expect(await corrected).toMatchObject({ id: 'm1', costTyped: true });

    // A receipt that never had a cost says so, and what the company leaves open goes with it.
    const late = api.correctReceiptCost('c1', 'm1', '7', null, 'last');
    const again = http.expectOne('/api/companies/c1/stock-movements/m1/cost');
    expect(again.request.body).toEqual({ unitCost: '7', replaces: null, applyCost: 'last' });
    again.flush(
      { violations: [{ propertyPath: '', payload: { reason: 'receipt_cost_changed' } }] },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(late).rejects.toMatchObject({
      refusals: [{ field: '', reason: 'receipt_cost_changed' }],
    });
  });

  it('takes a movement back, and keeps the reason the API refused it for', async () => {
    const taken = api.takeBackMovement('c1', 'm1');
    const post = http.expectOne('/api/companies/c1/stock-movements/m1/reversal');
    expect(post.request.method).toBe('POST');
    post.flush({ id: 'm9', sourceType: 'reversal', reversesMovementId: 'm1', reversible: false });
    expect(await taken).toMatchObject({
      id: 'm9',
      sourceType: 'reversal',
      reversesMovementId: 'm1',
      reversedById: null,
      reversible: false,
    });

    const counted = api.takeBackMovement('c1', 'm2');
    http
      .expectOne('/api/companies/c1/stock-movements/m2/reversal')
      .flush(
        { violations: [{ propertyPath: '', payload: { reason: 'counted_since' } }] },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(counted).rejects.toMatchObject({ code: 'counted_since' });

    // A reason no screen words yet is said as a refusal, never as nothing.
    const unknown = api.takeBackMovement('c1', 'm3');
    http
      .expectOne('/api/companies/c1/stock-movements/m3/reversal')
      .flush(
        { violations: [{ propertyPath: '', payload: { reason: 'something_new' } }] },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(unknown).rejects.toMatchObject({ code: 'invalid' });
  });

  it('keeps a credit note’s return and a late cost’s correction as what they are, not as receipts', async () => {
    const entered = api.enterReceiptCost('c1', 'm1', '8', null);
    http
      .expectOne('/api/companies/c1/stock-movements/m1/cost')
      .flush({ id: 'm1', sourceType: 'credit_note' });
    expect((await entered).sourceType).toBe('credit_note');

    const again = api.enterReceiptCost('c1', 'm2', '8', null);
    http
      .expectOne('/api/companies/c1/stock-movements/m2/cost')
      .flush({ id: 'm2', sourceType: 'cost_correction' });
    expect((await again).sourceType).toBe('cost_correction');
  });

  it('records a receipt or a count, and says why one was refused', async () => {
    const recorded = api.record('c1', {
      operation: 'receive',
      productId: 'p1',
      locationId: 'l1',
      quantity: '10',
    });
    const post = http.expectOne('/api/companies/c1/stock-movements');
    expect([post.request.method, post.request.body]).toEqual([
      'POST',
      { operation: 'receive', productId: 'p1', locationId: 'l1', quantity: '10' },
    ]);
    post.flush(received);
    expect(await recorded).toEqual(received);

    const refused = api.record('c1', {
      operation: 'count',
      productId: 'p1',
      locationId: 'l1',
      quantity: '1.5',
    });
    http
      .expectOne('/api/companies/c1/stock-movements')
      .flush({ detail: 'quantity' }, { status: 422, statusText: 'Unprocessable Entity' });
    await expect(refused).rejects.toMatchObject({ code: 'invalid' });

    const unreachable = api.levels('c1', SEARCH);
    http
      .expectOne((candidate) => candidate.url === '/api/companies/c1/stock-levels')
      .error(new ProgressEvent('error'));
    await expect(unreachable).rejects.toMatchObject({ code: 'network' });

    const gone = api.levels('c1', SEARCH);
    http
      .expectOne((candidate) => candidate.url === '/api/companies/c1/stock-levels')
      .flush({}, { status: 404, statusText: 'Not Found' });
    await expect(gone).rejects.toMatchObject({ code: 'not_found' });
  });

  it('asks the API for one page of stock, with what it searches, narrows and sorts by', async () => {
    const pending = api.levels('c1', {
      ...SEARCH,
      page: 2,
      itemsPerPage: 50,
      q: '  portable  ',
      locationIds: ['l1', 'l2'],
      establishmentIds: ['e1'],
      productIds: ['p1'],
      negative: 'yes',
      expired: 'no',
      intervals: { 'lotExpiresOn.from': '2026-01-01' },
      order: { key: 'quantity', direction: 'desc' },
    });
    const request = http.expectOne(
      (candidate) =>
        candidate.url === '/api/companies/c1/stock-levels' && candidate.method === 'GET',
    );
    expect(request.request.headers.get('Accept')).toBe('application/ld+json');
    expect(request.request.params.get('page')).toBe('2');
    expect(request.request.params.get('itemsPerPage')).toBe('50');
    // Trimmed, so a trailing space is not a different search.
    expect(request.request.params.get('q')).toBe('portable');
    // Each filter's values OR'd, the filters AND'd (row 197).
    expect(request.request.params.getAll('locationId[]')).toEqual(['l1', 'l2']);
    expect(request.request.params.getAll('establishmentId[]')).toEqual(['e1']);
    expect(request.request.params.getAll('productId[]')).toEqual(['p1']);
    expect(request.request.params.get('negative')).toBe('yes');
    expect(request.request.params.get('expired')).toBe('no');
    expect(request.request.params.get('lotExpiresOn[from]')).toBe('2026-01-01');
    expect(request.request.params.get('order[quantity]')).toBe('desc');
    request.flush({ member: [], totalItems: 0 });
    expect(await pending).toEqual({ rows: [], total: 0 });
  });

  it('refuses a page that came without its total, rather than showing one page as the whole stock', async () => {
    // An answer the page cannot read is its own fault, reported to the error log.
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const pending = api.levels('c1', SEARCH);
    const request = http.expectOne(
      (candidate) =>
        candidate.url === '/api/companies/c1/stock-levels' && candidate.method === 'GET',
    );
    expect(request.request.params.has('q')).toBe(false);
    expect(request.request.params.keys()).toEqual(['page', 'itemsPerPage']);
    request.flush({ member: [] });
    await expect(pending).rejects.toThrow();
    expect(report).toHaveBeenCalledOnce();
    report.mockRestore();
  });

  it('reads the floors the stock is drawn on', async () => {
    const pending = api.floors('c1');
    const request = http.expectOne('/api/companies/c1/stock-floors');
    expect(request.request.method).toBe('GET');
    request.flush([
      {
        id: 'f1',
        establishmentId: 'e1',
        name: 'Rez-de-chaussée',
        level: 0,
        drawingCount: 3,
        version: 4,
      },
    ]);

    expect(await pending).toEqual([
      {
        id: 'f1',
        establishmentId: 'e1',
        name: 'Rez-de-chaussée',
        level: 0,
        widthMetres: null,
        depthMetres: null,
        imageFileId: null,
        imageMetresWide: null,
        imageOpacity: 35,
        drawingCount: 3,
        version: 4,
      },
    ]);
  });

  /** A floor's form sends the version read, and one saved since is told apart from the rest. */
  it('revises a floor on the version read', async () => {
    const floor = {
      establishmentId: 'e1',
      name: 'Quai',
      level: 0,
      widthMetres: '30',
      depthMetres: '20',
      imageFileId: null,
      imageMetresWide: null,
      imageOpacity: 35,
    };
    const revised = api.reviseFloor('c1', 'f1', floor, 4);
    const put = http.expectOne('/api/companies/c1/stock-floors/f1');
    expect([put.request.method, put.request.body]).toEqual(['PUT', { ...floor, version: 4 }]);
    put.flush({ type: '/problems/record-changed' }, { status: 409, statusText: 'Conflict' });
    await expect(revised).rejects.toMatchObject({ code: 'record_changed' });
  });

  /**
   * The building, which the page reads through here and nowhere else. The name is the field this case exists for:
   * every screen spec sets its rows directly, so a mapper that quietly dropped it would be invisible to all of them
   * and would show every piece of the building unnamed (docs/SPEC.md § 7, 2026-09-22).
   */
  it('reads a piece of the building with the name the store gave it', async () => {
    const pending = api.structures('c1', 'f1');
    const request = http.expectOne('/api/companies/c1/stock-floors/f1/structures');
    expect(request.request.method).toBe('GET');
    request.flush([
      {
        id: 's1',
        floorId: 'f1',
        kind: 'dock',
        name: 'Porte du quai 2',
        x: '18.000',
        y: '0.000',
        width: '3.000',
        depth: '0.200',
        rotation: 0,
        height: '4.000',
        version: 5,
      },
    ]);

    expect(await pending).toEqual([
      {
        id: 's1',
        floorId: 'f1',
        kind: 'dock',
        name: 'Porte du quai 2',
        x: '18.000',
        y: '0.000',
        width: '3.000',
        depth: '0.200',
        rotation: 0,
        height: '4.000',
        version: 5,
      },
    ]);
  });

  it('says the level is taken when another floor of the establishment already has it', async () => {
    const input = {
      establishmentId: 'e1',
      name: 'Étage 1',
      level: 1,
      widthMetres: '30',
      depthMetres: '20',
      imageFileId: null,
      imageMetresWide: null,
      imageOpacity: 35,
    };
    const pending = api.createFloor('c1', input);
    const request = http.expectOne('/api/companies/c1/stock-floors');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({
      establishmentId: 'e1',
      name: 'Étage 1',
      level: 1,
      widthMetres: '30',
      depthMetres: '20',
      imageFileId: null,
      imageMetresWide: null,
      imageOpacity: 35,
    });
    request.flush('taken', { status: 409, statusText: 'Conflict' });

    await expect(pending).rejects.toMatchObject({ code: 'level_taken' });

    const named = api.createFloor('c1', input);
    http.expectOne('/api/companies/c1/stock-floors').flush(
      {
        violations: [
          {
            propertyPath: 'level',
            message: 'x',
            payload: { reason: 'level_taken', params: { level: 1 } },
          },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(named).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'level', reason: 'level_taken', params: { level: 1 } }],
    });
  });

  it('keeps each field a floor was refused on, with its reason, for the floor form to say it there', async () => {
    const floor = {
      establishmentId: 'e1',
      name: 'Étage 1',
      level: 1,
      widthMetres: '0',
      depthMetres: '20',
      imageFileId: null,
      imageMetresWide: null,
      imageOpacity: 35,
    };
    const violations = {
      violations: [
        { propertyPath: 'widthMetres', message: 'x', payload: { reason: 'above_zero' } },
      ],
    };
    const refusals = [{ field: 'widthMetres', reason: 'above_zero', params: {} }];

    const created = api.createFloor('c1', floor);
    http
      .expectOne('/api/companies/c1/stock-floors')
      .flush(violations, { status: 422, statusText: 'Unprocessable Entity' });
    await expect(created).rejects.toMatchObject({ code: 'invalid', refusals });

    const revised = api.reviseFloor('c1', 'f1', floor, 2);
    http
      .expectOne('/api/companies/c1/stock-floors/f1')
      .flush(violations, { status: 422, statusText: 'Unprocessable Entity' });
    await expect(revised).rejects.toMatchObject({ code: 'invalid', refusals });
    expect(TestBed.inject(TextsParts).open).toHaveBeenCalledWith('form-refusals');
  });

  it('reads one floor’s rectangles, in metres as the API holds them', async () => {
    const pending = api.drawings('c1', 'f1');
    const request = http.expectOne('/api/companies/c1/stock-floors/f1/drawings');
    expect(request.request.method).toBe('GET');
    request.flush([
      {
        id: 'd1',
        floorId: 'f1',
        locationId: 'l2',
        locationCode: 'R1',
        locationName: 'Rayonnage 1',
        locationKind: 'rack',
        x: '2.500',
        y: '4.000',
        width: '3.900',
        depth: '0.600',
        rotation: 90,
        height: '2.100',
        version: 3,
      },
    ]);

    expect(await pending).toEqual([
      {
        id: 'd1',
        floorId: 'f1',
        locationId: 'l2',
        locationCode: 'R1',
        locationName: 'Rayonnage 1',
        locationKind: 'rack',
        x: '2.500',
        y: '4.000',
        width: '3.900',
        depth: '0.600',
        rotation: 90,
        height: '2.100',
        version: 3,
      },
    ]);
  });

  /**
   * A floor's draft travels exactly as the page built it, in one request, and comes back with what it created: the
   * toast's « Annuler » takes back by those ids. A piece's name is part of what is built, so it is read back too.
   */
  it('sends a floor’s draft as one step and reads back what it created', async () => {
    const rect = {
      x: '1.000',
      y: '2.000',
      width: '3.900',
      depth: '0.600',
      rotation: 0,
      height: '2.100',
    };
    const step: PlanStep = {
      draws: [{ locationId: 'l1', ...rect }],
      moves: [{ drawingId: 'd1', ...rect, version: 2 }],
      erasures: [{ drawingId: 'd4', version: 7 }],
      newPlaces: [{ kind: 'rack', code: 'R9', name: 'Rayonnage 9', ...rect }],
      structureBuilds: [{ kind: 'wall', name: 'Mur nord', ...rect }],
      structureMoves: [],
      structureErasures: [{ structureId: 's4', version: 3 }],
      floor: { widthMetres: '30.000', depthMetres: '25.000', version: 4 },
    };
    const pending = api.changePlan('c1', 'f1', step);
    const post = http.expectOne('/api/companies/c1/stock-floors/f1/drawing-changes');
    expect([post.request.method, post.request.body]).toEqual(['POST', step]);
    post.flush({
      drawings: [{ id: 'd2', floorId: 'f1', locationId: 'l1', ...rect, version: 1 }],
      structures: [
        { id: 's9', floorId: 'f1', kind: 'wall', name: 'Mur nord', ...rect, version: 1 },
      ],
      created: {
        draws: ['d2'],
        newPlaces: [{ drawingId: 'd3', locationId: 'l9' }],
        structureBuilds: ['s9'],
      },
      floorVersion: 5,
    });

    const saved = await pending;
    expect(saved.created).toEqual({
      draws: ['d2'],
      newPlaces: [{ drawingId: 'd3', locationId: 'l9' }],
      structureBuilds: ['s9'],
    });
    expect(saved.floorVersion).toBe(5);
    expect(saved.drawings.map((row) => [row.id, row.version])).toEqual([['d2', 1]]);
    expect(saved.structures.map((piece) => piece.name)).toEqual(['Mur nord']);
  });

  /** A refusal names the entry, so the page opens the shape it refuses; a step saved over is its own refusal. */
  it('names the entry a refused step names, and tells a floor saved since apart', async () => {
    const empty: PlanStep = {
      draws: [],
      moves: [],
      erasures: [],
      newPlaces: [],
      structureBuilds: [],
      structureMoves: [],
      structureErasures: [],
    };
    const url = '/api/companies/c1/stock-floors/f1/drawing-changes';
    const refused = api.changePlan('c1', 'f1', empty);
    http.expectOne(url).flush(
      {
        violations: [
          {
            propertyPath: 'newPlaces[0].code',
            message: 'Ce code est déjà pris.',
            payload: { reason: 'invalid_text', params: { max: 20 } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Entity' },
    );
    // The entry opens its shape's editor, and the reason is said under the field it names there.
    await expect(refused).rejects.toMatchObject({
      entry: 'newPlaces[0].code',
      refusals: [{ field: 'newPlaces[0].code', reason: 'invalid_text', params: { max: 20 } }],
    });

    const changed = api.changePlan('c1', 'f1', empty);
    http
      .expectOne(url)
      .flush({ type: '/problems/record-changed' }, { status: 409, statusText: 'Conflict' });
    await expect(changed).rejects.toMatchObject({ code: 'record_changed', entry: null });
  });

  /**
   * A repeat answers what it created, so the screen never reads the floor back to learn what it had just asked for
   * — a read that would race anyone else drawing on the same plan.
   */
  it('repeats a rectangle and gives back the copies it made', async () => {
    const pending = api.repeatDrawing('c1', 'd1', {
      count: 2,
      spacing: '0.6',
      way: 'down',
      firstCode: 'R2',
    });
    const request = http.expectOne('/api/companies/c1/stock-drawings/d1/repeat');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({
      count: 2,
      spacing: '0.6',
      way: 'down',
      firstCode: 'R2',
    });
    request.flush({
      count: 2,
      spacing: '0.6',
      way: 'down',
      firstCode: 'R2',
      drawings: [
        { id: 'd2', floorId: 'f1', locationId: 'l2', locationCode: 'R2', locationKind: 'rack' },
        { id: 'd3', floorId: 'f1', locationId: 'l3', locationCode: 'R3', locationKind: 'rack' },
      ],
    });

    await expect(pending).resolves.toMatchObject([{ id: 'd2' }, { id: 'd3' }]);
  });

  /** A code already taken is the repeat's own refusal, and it names the code so the panel can say which. */
  it('passes a taken code through as a refusal naming it', async () => {
    const pending = api.repeatDrawing('c1', 'd1', {
      count: 2,
      spacing: '0.6',
      way: 'down',
      firstCode: 'R2',
    });
    http.expectOne('/api/companies/c1/stock-drawings/d1/repeat').flush(
      {
        violations: [
          {
            propertyPath: 'firstCode',
            message: 'x',
            payload: { reason: 'code_taken', params: { code: 'R3' } },
          },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );

    await expect(pending).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'firstCode', reason: 'code_taken', params: { code: 'R3' } }],
    });
  });

  it("puts a lot's date right, or takes it off", async () => {
    const corrected = api.correctLotDate('c1', 'k1', '2027-03-01');
    const call = http.expectOne('/api/companies/c1/stock-lots/k1/use-by');
    expect([call.request.method, call.request.body]).toEqual(['PUT', { expiresOn: '2027-03-01' }]);
    call.flush({ id: 'k1', code: 'L-07', expiresOn: '2027-03-01', releasedAt: null });
    expect(await corrected).toEqual({ id: 'k1', expiresOn: '2027-03-01', releasedAt: null });

    const none = api.correctLotDate('c1', 'k1', null);
    http
      .expectOne('/api/companies/c1/stock-lots/k1/use-by')
      .flush({ id: 'k1', code: 'L-07', expiresOn: null, releasedAt: null });
    expect((await none).expiresOn).toBeNull();
  });

  it('releases an expired lot, and says so when the lot is not in date', async () => {
    const released = api.releaseLot('c1', 'k1');
    const call = http.expectOne('/api/companies/c1/stock-lots/k1/release');
    expect(call.request.method).toBe('POST');
    call.flush({ id: 'k1' });
    await released;

    const refused = api.releaseLot('c1', 'k2');
    http.expectOne('/api/companies/c1/stock-lots/k2/release').flush(
      {
        violations: [
          {
            propertyPath: 'lot',
            message: 'x',
            payload: { reason: 'lot_in_date', params: { lot: 'L-07', reference: 'ART-3' } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    await expect(refused).rejects.toMatchObject({
      code: 'invalid',
      refusals: [
        { field: 'lot', reason: 'lot_in_date', params: { lot: 'L-07', reference: 'ART-3' } },
      ],
    });
  });

  // docs/SPEC.md § 7: what the stock is worth, read with the right to read costs.
  it('reads the valuation: a total and each product with its average cost, none where no stock has one', async () => {
    const pending = api.valuation('c1');
    http.expectOne('/api/companies/c1/stock-valuation').flush({
      total: '12000.000',
      estimated: true,
      lines: [
        {
          productId: 'p1',
          productReference: 'ART-001',
          productName: 'Portable',
          unitCode: 'C62',
          quantity: '20.000',
          unitCost: '600.0000',
          value: '12000.000',
          unvaluedQuantity: '0.000',
          estimatedQuantity: '5.000',
        },
        {
          productId: 'p2',
          productReference: 'ART-002',
          productName: 'Souris',
          unitCode: 'C62',
          quantity: '3.000',
          unitCost: null,
          value: '0.000',
          unvaluedQuantity: '3.000',
        },
      ],
    });

    const valuation = await pending;
    expect([valuation.total, valuation.estimated]).toEqual(['12000.000', true]);
    expect(
      valuation.lines.map((line) => [line.productReference, line.unitCost, line.estimatedQuantity]),
    ).toEqual([
      ['ART-001', '600.0000', '5.000'],
      ['ART-002', null, '0.000'],
    ]);
  });
});
