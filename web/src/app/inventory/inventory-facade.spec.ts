// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { QuietReads } from '../shared/feedback/quiet-reads';
import { InventoryApi, InventoryRefused } from './inventory-api';
import { InventoryFacade } from './inventory-facade';
import type {
  StockLevelRow,
  StockLocationInput,
  StockLocationRow,
  StockOptions,
} from './inventory-types';

const site: StockLocationRow = {
  id: 'l1',
  establishmentId: 'e1',
  parentId: null,
  kind: 'site',
  code: '000',
  name: 'Siège',
  isDefault: true,
  childCount: 0,
  movementCount: 1,
  drawnOnFloorId: null,
  version: 1,
};
const options: StockOptions = {
  establishments: [{ id: 'e1', code: '000', name: 'Siège', isActive: true }],
  planShapes: [],
  structureShapes: [],
  sharedLocationCode: 'in_hand',
};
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
const MOVEMENTS_SEARCH = {
  page: 1,
  itemsPerPage: 25,
  q: '',
  productIds: ['p1'],
  locationIds: [],
  kinds: [],
  sourceTypes: [],
  reasons: [],
  costToComplete: null,
  withoutStock: null,
  intervals: {},
  lot: null,
  order: null,
} as const;
const level: StockLevelRow = {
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
  quantity: '10.000',
  lotId: null,
  lotCode: null,
  lotExpiresOn: null,
  lotReleased: false,
  mainPhotoId: null,
};
const zone: StockLocationInput = {
  establishmentId: 'e1',
  parentId: null,
  kind: 'zone',
  code: 'Z1',
  name: 'Zone froide',
};

describe('InventoryFacade', () => {
  const api = {
    options: vi.fn(),
    levels: vi.fn(),
    locations: vi.fn(),
    movements: vi.fn(),
    failedMoves: vi.fn(),
    createLocation: vi.fn(),
    reviseLocation: vi.fn(),
    deleteLocation: vi.fn(),
    record: vi.fn(),
    receiveSplit: vi.fn(),
    repeatDrawing: vi.fn(),
    drawings: vi.fn(),
    holdings: vi.fn(),
    floors: vi.fn(),
    reviseFloor: vi.fn(),
    structures: vi.fn(),
    changePlan: vi.fn(),
    locationHomes: vi.fn(),
    whereabouts: vi.fn(),
    pickProducts: vi.fn(),
    lossFiles: vi.fn(),
    attachToLoss: vi.fn(),
    takeBackMovement: vi.fn(),
    restoreToLoss: vi.fn(),
  };
  let facade: InventoryFacade;

  beforeEach(() => {
    api.options.mockReset().mockResolvedValue(options);
    api.levels.mockReset().mockResolvedValue({ rows: [level], total: 1 });
    api.locations.mockReset().mockResolvedValue([site]);
    api.movements.mockReset().mockResolvedValue([]);
    api.createLocation.mockReset().mockResolvedValue(site);
    api.reviseLocation.mockReset().mockResolvedValue(site);
    api.deleteLocation.mockReset().mockResolvedValue(undefined);
    api.record.mockReset().mockResolvedValue({});
    api.receiveSplit.mockReset().mockResolvedValue(['m1', 'm2']);
    api.repeatDrawing.mockReset().mockResolvedValue([]);
    api.drawings.mockReset().mockResolvedValue([]);
    api.holdings.mockReset().mockResolvedValue(new Map());
    api.floors.mockReset().mockResolvedValue([]);
    api.reviseFloor.mockReset().mockResolvedValue({});
    api.structures.mockReset().mockResolvedValue([]);
    api.changePlan.mockReset();
    api.locationHomes.mockReset().mockResolvedValue([]);
    api.whereabouts.mockReset();
    api.pickProducts.mockReset().mockResolvedValue([]);
    TestBed.configureTestingModule({
      providers: [{ provide: InventoryApi, useValue: api }],
    });
    facade = TestBed.inject(InventoryFacade);
  });

  /** A product found nowhere answers no row to carry its words, so they come from the product itself. */
  it('finds goods on the map in the order asked, naming from the product those found nowhere', async () => {
    const vis = {
      productId: 'p1',
      productReference: 'VIS-6X40',
      productName: 'Vis 6x40',
      unitName: 'Pièce',
      unitDecimals: 0,
      rows: [],
    };
    api.whereabouts.mockResolvedValue([vis]);
    api.pickProducts.mockResolvedValue([
      {
        id: 'p2',
        reference: 'RON-M6',
        name: 'Rondelle M6',
        unitCode: 'C62',
        unitDecimals: 0,
        homeLocationId: null,
        tracking: 'none',
      },
    ]);

    await facade.loadWhereabouts('c1', ['p2', 'p1']);

    expect(api.whereabouts).toHaveBeenCalledWith('c1', ['p2', 'p1']);
    expect(api.pickProducts).toHaveBeenCalledWith('c1', { ids: ['p2'] });
    expect(facade.whereabouts()).toEqual({
      productIds: ['p2', 'p1'],
      products: [
        {
          productId: 'p2',
          productReference: 'RON-M6',
          productName: 'Rondelle M6',
          unitName: '',
          unitDecimals: 0,
          rows: [],
        },
        vis,
      ],
    });

    await facade.loadWhereabouts('c1', []);
    expect(facade.whereabouts()).toBeNull();
  });

  /** A long note's missing lines are all asked for; the API's client splits them into questions (`pickRows`). */
  it('asks the words of every product found nowhere, in one call', async () => {
    api.whereabouts.mockResolvedValue([]);
    const ids = Array.from({ length: 45 }, (_, at) => `p${at}`);

    await facade.loadWhereabouts('c1', ids);

    expect(api.pickProducts.mock.calls.map(([, asked]) => asked.ids.length)).toEqual([45]);
    expect(facade.whereabouts()?.products).toHaveLength(45);
  });

  /**
   * Going from rack to rack sends one read per press, and they need not come back in order: the panel shows the rack
   * chosen last, never the first one's late answer.
   */
  it('reads what a place holds, keeping only the answer for the place chosen last', async () => {
    let answerFirst: (page: { rows: unknown[]; total: number }) => void = () => undefined;
    api.levels
      .mockReturnValueOnce(new Promise((resolve) => (answerFirst = resolve)))
      .mockResolvedValueOnce({ rows: [level], total: 1 });

    const first = facade.loadContents('c1', 'r1');
    await facade.loadContents('c1', 'r2');
    answerFirst({ rows: [], total: 0 });
    await first;

    expect(api.levels).toHaveBeenLastCalledWith(
      'c1',
      expect.objectContaining({ locationIds: ['r2'], itemsPerPage: 100 }),
    );
    expect(api.locationHomes).toHaveBeenCalledWith('c1', 'r2');
    expect(facade.contents()).toEqual({
      locationId: 'r2',
      q: '',
      levels: [level],
      total: 1,
      homes: [],
    });

    await facade.loadContents('c1', null);
    expect(facade.contents()).toBeNull();
  });

  /** A place searched is read again with its words: a movement elsewhere must not widen what the person narrowed. */
  it('searches a place with words, and reads it again with the same words', async () => {
    api.levels.mockResolvedValue({ rows: [level], total: 1 });

    await facade.loadContents('c1', 'r1', 'vis');
    expect(api.levels).toHaveBeenLastCalledWith(
      'c1',
      expect.objectContaining({ locationIds: ['r1'], q: 'vis' }),
    );
    expect(facade.contents()?.q).toBe('vis');

    api.levels.mockClear();
    await facade.reloadContents('c1');
    expect(api.levels).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ locationIds: ['r1'], q: 'vis' }),
    );
  });

  it('tells a product no longer there from one that could not be read', async () => {
    api.pickProducts
      .mockReset()
      .mockResolvedValueOnce([])
      .mockRejectedValueOnce(new HttpErrorResponse({ status: 503 }));
    expect(await facade.productNamed('c1', 'p9')).toEqual({ product: null });
    expect(await facade.productNamed('c1', 'p9')).toEqual({ failure: 'network' });
    expect(api.pickProducts).toHaveBeenLastCalledWith('c1', { ids: ['p9'] });
    // The panel that opens on it says so in its own words.
    expect(facade.error()).toBeNull();
  });

  it('answers why a document’s failed moves could not be read, beside the document alone', async () => {
    api.failedMoves
      .mockResolvedValueOnce([])
      .mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));

    expect(await facade.failedMoves('c1', 'd1')).toEqual([]);
    expect(await facade.failedMoves('c1', 'd1')).toEqual({ failure: 'network' });
    expect(facade.error()).toBeNull();
  });

  it('names the place whose contents could not be read, until it is asked again', async () => {
    api.levels
      .mockRejectedValueOnce(
        new HttpErrorResponse({ status: 403, error: { error: 'quota_spent' } }),
      )
      .mockResolvedValue({ rows: [level], total: 1 });

    await facade.loadContents('c1', 'r1');
    expect(facade.contentsFailed()).toEqual({
      locationId: 'r1',
      failure: { unknown: 'quota_spent' },
    });

    const again = facade.loadContents('c1', 'r1');
    expect(facade.contentsFailed()).toBeNull();
    await again;
    expect(facade.contentsFailed()).toBeNull();
    expect(facade.contents()?.locationId).toBe('r1');
  });

  it('says nothing of a place left before its contents failed to be read', async () => {
    let fail: (error: Error) => void = () => undefined;
    api.levels
      .mockReturnValueOnce(new Promise((_resolve, reject) => (fail = reject)))
      .mockResolvedValue({ rows: [level], total: 1 });
    const first = facade.loadContents('c1', 'r1');
    await facade.loadContents('c1', 'r2');
    fail(new HttpErrorResponse({ status: 0 }));
    await first;
    expect(facade.contentsFailed()).toBeNull();
  });

  /** A movement heard while a place is first read once put the place left behind back in its stead. */
  it('reads again the place asked last, though its contents are not there yet', async () => {
    api.levels.mockResolvedValue({ rows: [level], total: 1 });
    await facade.loadContents('c1', 'r1');
    const second = facade.loadContents('c1', 'r2');
    await facade.reloadContents('c1');
    await second;
    expect(facade.contents()?.locationId).toBe('r2');

    // No place chosen any more: nothing to read again.
    await facade.loadContents('c1', null);
    api.levels.mockClear();
    await facade.reloadContents('c1');
    expect(api.levels).not.toHaveBeenCalled();
  });

  it('reads one page of stock with what it names: the options and the locations', async () => {
    await facade.loadStockContext('c1');
    await facade.loadStock('c1', SEARCH);

    expect(api.levels).toHaveBeenCalledWith('c1', SEARCH);
    expect([facade.levels(), facade.total(), facade.locations(), facade.options()]).toEqual([
      [level],
      1,
      [site],
      options,
    ]);
    expect(facade.error()).toBeNull();
  });

  it("reads one page of a product's movements, and says how many there are in all", async () => {
    api.movements.mockResolvedValue({ rows: [], total: 7 });

    await facade.loadMovements('c1', MOVEMENTS_SEARCH);

    expect(api.movements).toHaveBeenCalledWith('c1', MOVEMENTS_SEARCH);
    expect(facade.movementsTotal()).toBe(7);
    expect(api.levels).not.toHaveBeenCalled();
  });

  it('finds a receipt still waiting for its cost among that product’s, and nothing once it no longer waits', async () => {
    const receipt = { id: 'm2', productId: 'p1' };
    api.movements.mockResolvedValue({ rows: [{ id: 'm1' }, receipt], total: 2 });

    expect(await facade.receiptToComplete('c1', 'p1', 'm2')).toBe(receipt);
    expect(api.movements).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ productIds: ['p1'], costToComplete: 'yes', q: '' }),
    );
    expect(await facade.receiptToComplete('c1', 'p1', 'm9')).toBeNull();
  });

  it('reads the movements page in hand again, and does nothing before the list has asked for one', async () => {
    api.movements.mockResolvedValue({ rows: [], total: 0 });

    await facade.reloadMovements('c1');
    expect(api.movements).not.toHaveBeenCalled();

    await facade.loadMovements('c1', MOVEMENTS_SEARCH);
    await facade.reloadMovements('c1');
    expect(api.movements).toHaveBeenCalledTimes(2);
    expect(api.movements).toHaveBeenLastCalledWith('c1', MOVEMENTS_SEARCH);
  });

  // Row 74 (b): the loss's row says how many files it keeps, so the page in hand is read again once one is kept.
  it("keeps a file with a loss, then reads the movements again; a loss's files it cannot read say why", async () => {
    await facade.loadMovements('c1', MOVEMENTS_SEARCH);
    const file = new File(['%PDF-1.4'], 'plainte.pdf', { type: 'application/pdf' });
    api.attachToLoss.mockResolvedValue({ id: 'f1' });

    expect(await facade.attachToLoss('c1', 'm3', file)).toBe(true);
    expect(api.attachToLoss).toHaveBeenCalledWith('c1', 'm3', file);
    expect(api.movements).toHaveBeenCalledTimes(2);

    api.lossFiles.mockRejectedValue(new InventoryRefused('not_found'));
    expect(await facade.lossFiles('c1', 'm1', () => true)).toBeNull();
    expect(facade.error()).toBe('not_found');
  });

  it("says nothing of a loss's files that could not be read once their dialog is closed", async () => {
    api.lossFiles.mockRejectedValue(new InventoryRefused('not_found'));

    expect(await facade.lossFiles('c1', 'm1', () => false)).toBeNull();
    expect([facade.error(), facade.readFailed()]).toEqual([null, false]);
  });

  it('puts a file back without reading the movements for a page that was left', async () => {
    await facade.loadMovements('c1', MOVEMENTS_SEARCH);
    facade.leaveMovements();
    api.movements.mockClear().mockRejectedValue(new InventoryRefused('network'));
    api.restoreToLoss.mockResolvedValue(undefined);

    expect(await facade.restoreToLoss('c1', 'm3', 'f1')).toBeNull();
    expect(api.movements).not.toHaveBeenCalled();
    expect(facade.error()).toBeNull();
  });

  it('takes a movement back and reads the movements again; a refusal is answered for the row, not written on the page', async () => {
    await facade.loadMovements('c1', MOVEMENTS_SEARCH);
    api.takeBackMovement.mockResolvedValueOnce({ id: 'm9' });

    expect(await facade.takeBackMovement('c1', 'm2')).toBe(true);
    expect(api.takeBackMovement).toHaveBeenCalledWith('c1', 'm2');
    expect(api.movements).toHaveBeenCalledTimes(2);

    api.takeBackMovement.mockRejectedValueOnce(new InventoryRefused('counted_since'));
    expect(await facade.takeBackMovement('c1', 'm2')).toBe('counted_since');
    expect(facade.error()).toBeNull();
  });

  it("keeps what the API refused of a loss's file for its zone to say, and lets it go once one is kept", async () => {
    const refusal = { field: 'file', reason: 'file_empty', params: {} };
    api.attachToLoss.mockRejectedValueOnce(new InventoryRefused('file_refused', null, [refusal]));

    expect(await facade.attachToLoss('c1', 'm3', new File([''], 'vide.pdf'))).toBe(false);
    expect([facade.fileRefusal(), facade.error()]).toEqual([refusal, null]);

    // The files read again, as after another one is taken off: the file is still not kept, and still said so.
    await facade.lossFiles('c1', 'm3', () => true);
    expect(facade.fileRefusal()).toEqual(refusal);

    api.attachToLoss.mockResolvedValue({ id: 'f1' });
    expect(await facade.attachToLoss('c1', 'm3', new File(['%PDF'], 'plainte.pdf'))).toBe(true);
    expect(facade.fileRefusal()).toBeNull();
  });

  it('puts a file back on its loss and reads the movements again; a refusal is returned, not written', async () => {
    await facade.loadMovements('c1', MOVEMENTS_SEARCH);
    api.restoreToLoss.mockResolvedValue(undefined);

    expect(await facade.restoreToLoss('c1', 'm3', 'f1')).toBeNull();
    expect(api.restoreToLoss).toHaveBeenCalledWith('c1', 'm3', 'f1');
    expect(api.movements).toHaveBeenCalledTimes(2);

    api.restoreToLoss.mockRejectedValue(new InventoryRefused('files_full'));
    expect(await facade.restoreToLoss('c1', 'm3', 'f1')).toMatchObject({ code: 'files_full' });
    expect(facade.error()).toBeNull();
  });

  it('records a receipt, then reads the page it was recorded on again', async () => {
    api.levels
      .mockResolvedValueOnce({ rows: [], total: 0 })
      .mockResolvedValueOnce({ rows: [level], total: 1 });
    await facade.loadStock('c1', SEARCH);

    const input = {
      operation: 'receive' as const,
      productId: 'p1',
      locationId: 'l1',
      quantity: '10',
    };
    expect(await facade.record('c1', input)).toBe(true);

    expect(api.record).toHaveBeenCalledWith('c1', input);
    expect(api.levels).toHaveBeenLastCalledWith('c1', SEARCH);
    expect(facade.levels()).toEqual([level]);
  });

  it('records a receipt shared over several places in one call, then reads the page again', async () => {
    api.levels
      .mockResolvedValueOnce({ rows: [], total: 0 })
      .mockResolvedValueOnce({ rows: [level], total: 1 });
    await facade.loadStock('c1', SEARCH);

    const input = {
      productId: 'p1',
      parts: [
        { locationId: 'l1', quantity: '6' },
        { locationId: 'l2', quantity: '4' },
      ],
    };
    expect(await facade.receiveSplit('c1', input)).toBe(true);

    expect(api.receiveSplit).toHaveBeenCalledWith('c1', input);
    expect(api.record).not.toHaveBeenCalled();
    expect(api.levels).toHaveBeenLastCalledWith('c1', SEARCH);
  });

  it('says why a write was refused, and leaves what was read', async () => {
    await facade.loadLocations('c1');
    api.createLocation.mockRejectedValue(new InventoryRefused('code_taken'));
    api.deleteLocation.mockRejectedValue(new HttpErrorResponse({ status: 0 }));

    expect(await facade.createLocation('c1', zone)).toBe(false);
    expect(facade.error()).toBe('code_taken');
    expect(await facade.deleteLocation('c1', 'l1')).toBe(false);
    expect(facade.error()).toBe('network');
    expect(facade.locations()).toEqual([site]);

    facade.clearError();
    expect(facade.error()).toBeNull();
  });

  it('reads the locations again after one is added, revised or deleted', async () => {
    expect(await facade.createLocation('c1', zone)).toBe(true);
    expect(await facade.reviseLocation('c1', 'l2', zone, 3)).toBe(true);
    expect(await facade.deleteLocation('c1', 'l2')).toBe(true);

    expect(api.reviseLocation).toHaveBeenCalledWith('c1', 'l2', zone, 3);
    expect(api.deleteLocation).toHaveBeenCalledWith('c1', 'l2');
    expect(api.locations).toHaveBeenCalledTimes(3);
  });

  /**
   * A repeat creates stock LOCATIONS as well as rectangles, so the locations are read again with the floor —
   * otherwise the racks it had just made would be missing from every picker on the screen that made them,
   * including the one the next rectangle is drawn for.
   */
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
    expect(await facade.reviseFloor('c1', 'f1', floor, 4)).toBe(true);
    expect(api.reviseFloor).toHaveBeenCalledWith('c1', 'f1', floor, 4);
  });

  /**
   * A floor's draft saved in one request: the answer comes back for the toast's « Annuler », the floor and the places
   * are read again, and a refusal leaves the code and the entry it names for the page to open.
   */
  it('saves a floor’s draft and reads the floor again, or keeps the refusal and the entry it names', async () => {
    const step = {
      draws: [],
      moves: [],
      erasures: [],
      newPlaces: [
        {
          kind: 'rack' as const,
          code: 'R9',
          name: 'Rayonnage 9',
          x: '0.000',
          y: '0.000',
          width: '1.000',
          depth: '1.000',
          rotation: 0,
          height: '2.000',
        },
      ],
      structureBuilds: [],
      structureMoves: [],
      structureErasures: [],
    };
    const saved = {
      drawings: [],
      structures: [],
      created: {
        draws: [],
        newPlaces: [{ drawingId: 'd9', locationId: 'l9' }],
        structureBuilds: [],
      },
      floorVersion: null,
    };
    api.changePlan.mockResolvedValue(saved);
    expect(await facade.changePlan('c1', 'f1', step)).toEqual(saved);
    expect(api.changePlan).toHaveBeenCalledWith('c1', 'f1', step);
    expect(api.drawings).toHaveBeenCalledWith('c1', 'f1');
    expect(api.structures).toHaveBeenCalledWith('c1', 'f1');
    expect(api.locations).toHaveBeenCalled();

    api.changePlan.mockRejectedValue(new InventoryRefused('code_taken', 'newPlaces[0].code'));
    expect(await facade.changePlan('c1', 'f1', step)).toBeNull();
    expect(facade.error()).toBe('code_taken');
    expect(facade.refusedEntry()).toBe('newPlaces[0].code');
    expect(facade.busy()).toBe(false);

    // What the step was refused for is kept for the editor it opens, and let go by the next step.
    const refusals = [{ field: 'newPlaces[0].code', reason: 'invalid_text', params: { max: 20 } }];
    api.changePlan.mockRejectedValue(
      new InventoryRefused('invalid', 'newPlaces[0].code', refusals),
    );
    await facade.changePlan('c1', 'f1', step);
    expect(facade.refusals()).toEqual(refusals);
    api.changePlan.mockResolvedValue(saved);
    await facade.changePlan('c1', 'f1', step);
    expect(facade.refusals()).toEqual([]);
  });

  it('answers another floor’s plan without showing it, or nothing and why when it could not be read', async () => {
    const shown = [{ id: 'd1' }];
    api.drawings.mockResolvedValueOnce(shown);
    await facade.loadDrawings('c1', 'f1');
    api.drawings.mockResolvedValueOnce([{ id: 'd2' }]);
    api.structures.mockResolvedValueOnce([{ id: 's2' }]);

    expect(await facade.planOf('c1', 'f2')).toEqual({
      drawings: [{ id: 'd2' }],
      structures: [{ id: 's2' }],
    });
    expect(api.drawings).toHaveBeenLastCalledWith('c1', 'f2');
    expect(api.structures).toHaveBeenLastCalledWith('c1', 'f2');
    expect(facade.drawings()).toEqual(shown);

    api.structures.mockRejectedValueOnce(new InventoryRefused('network'));
    expect(await facade.planOf('c1', 'f2')).toBeNull();
    expect(facade.error()).toBe('network');
  });

  it('says the floors were read only once they answered, never while asked nor after a failure', async () => {
    api.floors.mockRejectedValueOnce(new InventoryRefused('network'));
    expect(facade.floorsRead()).toBe(false);
    expect(await facade.loadPlanContext('c1')).toBe(false);
    expect(facade.floorsRead()).toBe(false);

    expect(await facade.loadPlanContext('c1')).toBe(true);
    expect(facade.floorsRead()).toBe(true);
  });

  it('names the floor whose plan was read once its places, rectangles and building all were', async () => {
    api.locations.mockRejectedValueOnce(new InventoryRefused('network'));
    await facade.loadPlanContext('c1');
    expect(await facade.loadDrawings('c1', 'f1')).toBe(true);
    expect(await facade.loadStructures('c1', 'f1')).toBe(true);
    // What a new rectangle is drawn for is not known: its place would read as gone.
    expect(facade.planRead()).toBeNull();
    await facade.loadPlanContext('c1');
    expect(facade.planRead()).toBe('f1');

    api.drawings.mockRejectedValueOnce(new InventoryRefused('network'));
    expect(await facade.loadDrawings('c1', 'f2')).toBe(false);
    expect(facade.planRead()).toBeNull();
    await facade.loadStructures('c1', 'f2');
    expect(facade.planRead()).toBeNull();
    await facade.loadDrawings('c1', 'f2');
    expect(facade.planRead()).toBe('f2');

    // Asked again and refused, the floor shown is still the one read.
    api.structures.mockRejectedValueOnce(new InventoryRefused('network'));
    await facade.loadStructures('c1', 'f2');
    expect(facade.planRead()).toBe('f2');
    facade.forgetFloor();
    expect(facade.planRead()).toBeNull();
  });

  it('answers no failure for a read another one overtook, so what follows it is still read', async () => {
    const [first, second] = await Promise.all([
      facade.loadDrawings('c1', 'f1'),
      facade.loadDrawings('c1', 'f1'),
    ]);
    expect([first, second]).toEqual([true, true]);
    expect(
      await Promise.all([facade.loadStructures('c1', 'f1'), facade.loadStructures('c1', 'f1')]),
    ).toEqual([true, true]);
  });

  it('reads the locations again after a repeat, not only the floor', async () => {
    await facade.loadStockContext('c1');
    api.locations.mockClear();
    const made = [{ id: 'd2' }, { id: 'd3' }];
    api.repeatDrawing.mockResolvedValueOnce(made);

    // What was made, which taking it back needs.
    await expect(
      facade.repeatDrawing('c1', 'f1', 'd1', {
        count: 2,
        spacing: '0.6',
        way: 'down',
        firstCode: 'R2',
      }),
    ).resolves.toBe(made);

    expect(api.repeatDrawing).toHaveBeenCalledWith('c1', 'd1', {
      count: 2,
      spacing: '0.6',
      way: 'down',
      firstCode: 'R2',
    });
    expect(api.locations).toHaveBeenCalledWith('c1');
    expect(api.drawings).toHaveBeenCalledWith('c1', 'f1');
  });

  /** What each shelf holds is read with the floor, and again after a movement without reading the floor again. */
  it('reads what each drawn place holds with its floor, and again on its own', async () => {
    api.holdings.mockResolvedValueOnce(new Map([['l1', 3]]));
    await facade.loadDrawings('c1', 'f1');

    expect(api.holdings).toHaveBeenCalledWith('c1', 'f1');
    expect(facade.holdings().get('l1')).toBe(3);

    api.drawings.mockClear();
    api.holdings.mockResolvedValueOnce(new Map([['l1', 4]]));
    await facade.reloadHoldings('c1');

    expect(api.drawings).not.toHaveBeenCalled();
    expect(facade.holdings().get('l1')).toBe(4);
  });

  /** The map's live reload reads what the shelves hold, then where the goods searched are: the second taking the first's line off left counts that could not be read shown as if they had been. */
  it('says what a live reload could not read though it read on', async () => {
    await facade.loadDrawings('c1', 'f1');
    api.whereabouts.mockResolvedValue([]);
    await facade.loadWhereabouts('c1', ['p1']);
    api.holdings.mockRejectedValueOnce(new HttpErrorResponse({ status: 503 }));

    await TestBed.inject(QuietReads).quietly(async () => {
      await facade.reloadHoldings('c1');
      await facade.reloadWhereabouts('c1');
    });

    expect(facade.readFailed()).toBe(true);
    expect(facade.error()).not.toBeNull();
  });
});
