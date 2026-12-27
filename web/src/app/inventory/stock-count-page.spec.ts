// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { type ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
  TranslateService,
} from '@ngx-translate/core';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { of } from 'rxjs';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthFacade } from '../auth/auth-facade';
import { ProductScans } from '../products/scan/product-scans';
import { ScanBus } from '../shared/scan/scan-bus';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { Feedback } from '../shared/feedback/feedback';
import { provideQuietFeedback, type RecordedFeedback } from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { PickAsked } from '../shared/form/pick-api';
import { InventoryFacade } from './inventory-facade';
import type {
  InventoryError,
  StockLocationRow,
  StockOptions,
  StockProductOption,
} from './inventory-types';
import type { ReadFailure } from '../shared/errors/unknown-refusal';
import { StockCountPage } from './stock-count-page';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

const site: StockLocationRow = {
  id: 'l1',
  establishmentId: 'e1',
  parentId: null,
  kind: 'site',
  code: '000',
  name: 'Siège',
  isDefault: true,
  childCount: 1,
  movementCount: 0,
  drawnOnFloorId: null,
  version: 1,
};
const rack: StockLocationRow = {
  ...site,
  id: '0192a0b1-0000-7000-8000-000000000002',
  parentId: 'l1',
  kind: 'rack',
  code: 'R1',
  name: 'Rayonnage 1',
  isDefault: false,
  childCount: 0,
};
const products: StockProductOption[] = [
  {
    id: 'p1',
    reference: 'VIS-6',
    name: 'Vis 6x40',
    unitCode: 'C62',
    unitDecimals: 0,
    homeLocationId: null,
    tracking: 'none',
  },
  {
    id: 'p3',
    reference: 'COL-1',
    name: 'Colle',
    unitCode: 'C62',
    unitDecimals: 0,
    homeLocationId: null,
    tracking: 'lot',
  },
  {
    id: 'p4',
    reference: 'CAS-1',
    name: 'Casque',
    unitCode: 'C62',
    unitDecimals: 0,
    homeLocationId: null,
    tracking: 'serial',
  },
];
const scanOf = (productId: string, extra: Record<string, unknown> = {}) => ({
  productId,
  reference: 'X',
  name: products.find((each) => each.id === productId)?.name ?? '?',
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
  mainPhotoId: null,
  ...extra,
});

describe('StockCountPage', () => {
  const error = signal<InventoryError | null>(null);
  const readFailed = signal(false);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const locations = signal<readonly StockLocationRow[]>([site, rack]);
  const options = signal<StockOptions | null>(null);
  const facade = {
    locations: locations.asReadonly(),
    options: options.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: refusals.asReadonly(),
    loadStockContext: vi.fn(),
    pickProducts: vi.fn(async (_companyId: string, asked: PickAsked) =>
      'ids' in asked ? products.filter((each) => asked.ids.includes(each.id)) : products,
    ),
    productNamed: vi.fn(
      async (
        _companyId: string,
        productId: string,
      ): Promise<{ product: StockProductOption | null } | { failure: ReadFailure }> => ({
        product: products.find((each) => each.id === productId) ?? null,
      }),
    ),
    record: vi.fn(),
    clearError: vi.fn(),
    countContexts: vi.fn(),
  };
  const scans = { named: vi.fn(), piecesPerScan: vi.fn() };
  const granted = new Set<string>();
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: (permission: string) => granted.has(permission),
  };
  let fixture: ComponentFixture<StockCountPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const scanned = (code: string) => TestBed.inject(ScanBus).receive(code, 'wedge');
  const said = () => (TestBed.inject(Feedback) as RecordedFeedback).said;

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  function type(testId: string, value: string): void {
    const input = q(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  beforeEach(async () => {
    error.set(null);
    facade.clearError.mockReset().mockImplementation(() => error.set(null));
    locations.set([site, rack]);
    options.set({ sharedLocationCode: 'in_hand' } as StockOptions);
    readFailed.set(false);
    refusals.set([]);
    granted.clear();
    ['stock.read', 'stock.write', 'product.read'].forEach((each) => granted.add(each));
    facade.loadStockContext.mockReset().mockResolvedValue(undefined);
    facade.record.mockReset().mockResolvedValue(true);
    facade.pickProducts.mockClear();
    facade.productNamed.mockClear();
    facade.countContexts.mockReset().mockResolvedValue([]);
    scans.named.mockReset().mockResolvedValue(null);
    TestBed.configureTestingModule({
      imports: [StockCountPage],
      providers: [
        ...provideQuietFeedback(),
        provideRouter([]),
        provideTranslateService(),
        provideTranslateLoader(StaticLoader),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: InventoryFacade, useValue: facade },
        { provide: ProductScans, useValue: scans },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(StockCountPage);
    await settle();
  });

  it('counts at the default location until a location label is scanned, and tallies what is scanned there', async () => {
    expect(facade.loadStockContext).toHaveBeenCalledWith('c1');
    expect(q('stock-count-location')?.textContent).toContain('000');

    expect(await scanned(`https://twes.example/stock/locations/${rack.id}`)).toMatchObject({
      kind: 'done',
      key: 'inventory.count.at_location',
    });
    await settle();
    expect(q('stock-count-location')?.textContent).toContain('R1');

    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    const again = await scanned('3017620422003');
    scans.named.mockResolvedValue(scanOf('p1', { role: 'pack', quantity: 12 }));
    await scanned('13017620422000');
    await settle();

    expect(again).toMatchObject({ kind: 'done', key: 'inventory.count.tallied' });
    expect((q('stock-count-0-counted') as HTMLInputElement).value).toBe('14');
    expect(q('stock-count-1')).toBeNull();
    expect(facade.pickProducts).toHaveBeenCalledWith('c1', { ids: ['p1'] });
  });

  it('says a scan failed when its product could not be read, and counts nothing', async () => {
    await scanned(`https://twes.example/stock/locations/${rack.id}`);
    scans.named.mockResolvedValue(scanOf('p1'));
    facade.pickProducts.mockResolvedValueOnce(null as never);

    expect(await scanned('3017620422003')).toEqual({ kind: 'refused', key: 'scan.failed' });
    await settle();
    expect(q('stock-count-0')).toBeNull();
  });

  it('offers « Réessayer » only after a read failed, never under a refused count, and reads again as on opening', async () => {
    error.set('network');
    await settle();
    expect(q('stock-count-error')).not.toBeNull();
    expect(q('stock-count-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    facade.loadStockContext.mockClear();
    q('stock-count-retry')!.click();

    expect(facade.loadStockContext).toHaveBeenCalledExactlyOnceWith('c1');
  });

  it('takes a code another shop also uses at the shop counted, and asks for the label where it names neither', async () => {
    // A code is used once per establishment: another shop holds an « R1 » too, listed first.
    const elsewhere = { ...site, id: 'l8', establishmentId: 'e2', code: '001', name: 'Sousse' };
    const third = {
      ...site,
      id: '0192a0b1-0000-7000-8000-000000000007',
      establishmentId: 'e3',
      code: '002',
    };
    locations.set([
      elsewhere,
      { ...rack, id: 'l9', establishmentId: 'e2', parentId: 'l8' },
      site,
      rack,
      third,
    ]);
    try {
      await settle();
      expect(await scanned('R1')).toMatchObject({
        kind: 'done',
        key: 'inventory.count.at_location',
        // Its own shop's rack, not the other shop's (« 001 »).
        params: { name: expect.stringMatching(/^(?!.*001).*R1/) },
      });

      await scanned(`https://twes.example/stock/locations/${third.id}`);
      expect(await scanned('R1')).toEqual({
        kind: 'refused',
        key: 'inventory.scan.location_ambiguous',
        params: { code: 'R1' },
      });
    } finally {
      locations.set([site, rack]);
    }
  });

  it('counts at no guessed place while the places or the company’s choice are not read, and says so', async () => {
    locations.set([
      site,
      rack,
      { ...rack, id: 'l9', establishmentId: 'e2', parentId: null, name: 'Rayonnage de Sousse' },
    ]);
    options.set(null);
    await settle();

    const unread = { kind: 'refused', key: 'count_sheet.places_unread' };
    expect(await scanned('R1')).toEqual(unread);
    expect(q('stock-count-location')?.textContent).not.toContain('R1');

    locations.set([]);
    expect(await scanned(`https://twes.example/stock/locations/${rack.id}`)).toEqual(unread);
    expect(scans.named).not.toHaveBeenCalled();
    // No product has this code: it may be a place's.
    expect(await scanned('R1')).toEqual(unread);
  });

  it('says on each line what recording it would change, and warns of a place the article is not kept at', async () => {
    facade.countContexts.mockResolvedValue([
      {
        productId: 'p1',
        places: [{ locationId: rack.id, lotCode: null, quantity: '10.000' }],
        homeLocationIds: [rack.id],
      },
    ]);
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    await settle();

    expect(facade.countContexts).toHaveBeenCalledWith('c1', ['p1']);
    expect(q('stock-count-0-effect-expected')).not.toBeNull();
    expect(q('stock-count-0-effect-elsewhere')?.querySelectorAll('bdi').length).toBe(1);
    // Counted at the default place, where nothing of it is recorded and which is not its home.
    expect(q('stock-count-0-effect-stray')?.textContent).toContain('R1');
    expect(facade.record).not.toHaveBeenCalled();

    // A second scan of it asks nothing more: the product is known.
    await scanned('3017620422003');
    await settle();
    expect(facade.countContexts).toHaveBeenCalledTimes(1);

    // At its own rack it is counted against what is there, with nothing to warn of.
    await scanned(`https://twes.example/stock/locations/${rack.id}`);
    await scanned('3017620422003');
    await settle();
    expect(q('stock-count-1-effect-difference')).not.toBeNull();
    expect(q('stock-count-1-effect-stray')).toBeNull();
  });

  it('names a lot the article never had before it is recorded', async () => {
    facade.countContexts.mockResolvedValue([
      {
        productId: 'p3',
        places: [{ locationId: 'l1', lotCode: 'L-1', quantity: '2.000' }],
        homeLocationIds: [],
      },
    ]);
    scans.named.mockResolvedValue(scanOf('p3', { lot: 'L-1' }));
    await scanned('3017620422003');
    await settle();
    expect(q('stock-count-0-effect-new-lot')).toBeNull();

    type('stock-count-0-lot', 'L-9');
    await settle();
    expect(q('stock-count-0-effect-new-lot')?.textContent).toContain('count_effect.new_lot');
  });

  // docs/SPEC.md § 7, 2026-09-24 12:40 (row 23): what is counted and not recorded is unsaved work.
  it('counts what is tallied and not recorded as unsaved work, and nothing once it is recorded', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    expect(unsaved.count()).toBe(0);

    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    await settle();
    expect(unsaved.count()).toBe(1);

    q('stock-count-record')!.click();
    await settle();
    expect(unsaved.count()).toBe(0);
  });

  it('says a count that is not a quantity under its field and records nothing', async () => {
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    await settle();

    type('stock-count-0-counted', 'douze');
    await settle();
    q('stock-count-record')!.click();
    await settle();

    expect(facade.record).not.toHaveBeenCalled();
    expect(q('stock-count-0-counted-error')?.textContent).toContain(
      'inventory.count.counted_invalid',
    );
    expect(document.activeElement).toBe(q('stock-count-0-counted'));
  });

  it('offers to record only once something is counted', async () => {
    // Audit 2026-10-06 V-23 (d): a filled « Enregistrer le comptage » stood under an empty count.
    expect(q('stock-count-empty')).not.toBeNull();
    expect(q('stock-count-record')).toBeNull();

    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    await settle();
    expect(q('stock-count-record')).not.toBeNull();
  });

  it('tells a member who may not write stock that they may count but not record', async () => {
    granted.delete('stock.write');
    fixture = TestBed.createComponent(StockCountPage);
    await settle();

    expect(q('stock-count-read-only')).not.toBeNull();
    expect(q('stock-count-record')).toBeNull();
  });

  it("starts at the location a label's address named, which a phone's camera opens", async () => {
    fixture = TestBed.createComponent(StockCountPage);
    fixture.componentRef.setInput('location', rack.id);
    await settle();
    expect(q('stock-count-location')?.textContent).toContain('R1');
  });

  it('opens on the product and place « Sous zéro » asked to count, its line waiting for what is there', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    fixture = TestBed.createComponent(StockCountPage);
    fixture.componentRef.setInput('location', rack.id);
    fixture.componentRef.setInput('product', 'p1');
    // The product is read after the locations: one more turn for its answer.
    await settle();
    await settle();

    expect(q('stock-count-location')?.textContent).toContain('R1');
    expect(q('stock-count-0')?.textContent).toContain('Vis 6x40');
    expect((q('stock-count-0-counted') as HTMLInputElement).value).toBe('');
    expect(q('stock-count-1')).toBeNull();
    expect(unsaved.count()).toBe(0);

    type('stock-count-0-counted', '4');
    await settle();
    expect(unsaved.count()).toBe(1);
    q('stock-count-record')!.click();
    await settle();
    expect(facade.record).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ productId: 'p1', locationId: rack.id, quantity: '4' }),
    );
  });

  it('names the lot asked for a tracked product, and says a product no longer there rather than open blank', async () => {
    fixture = TestBed.createComponent(StockCountPage);
    fixture.componentRef.setInput('location', rack.id);
    fixture.componentRef.setInput('product', 'p3');
    fixture.componentRef.setInput('lot', 'L-7');
    await settle();
    await settle();
    expect((q('stock-count-0-lot') as HTMLInputElement).value).toBe('L-7');
    expect(q('stock-count-asked-gone')).toBeNull();

    // Deleted or merged away since the link was drawn: said, the sheet left open to scan.
    fixture = TestBed.createComponent(StockCountPage);
    fixture.componentRef.setInput('location', rack.id);
    fixture.componentRef.setInput('product', 'p9');
    await settle();
    await settle();
    expect(q('stock-count-empty')).not.toBeNull();
    expect(q('stock-count-asked-gone')?.textContent).toContain('count_sheet.asked_gone');
  });

  it('says the product asked could not be read, never that it is gone, and opens its line on « Réessayer »', async () => {
    facade.productNamed.mockResolvedValueOnce({ failure: 'network' });
    fixture = TestBed.createComponent(StockCountPage);
    fixture.componentRef.setInput('location', rack.id);
    fixture.componentRef.setInput('product', 'p1');
    await settle();
    await settle();

    expect(q('stock-count-asked-gone')).toBeNull();
    expect(q('stock-count-asked-unread')?.textContent).toContain('count_sheet.asked_unread');
    q('stock-count-asked-retry')!.click();
    await settle();
    await settle();

    expect(q('stock-count-asked-unread')).toBeNull();
    expect(q('stock-count-0')?.textContent).toContain('Vis 6x40');
  });

  it('asks a lot of a tracked product whose label named none, and records every line as a count', async () => {
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    scans.named.mockResolvedValue(scanOf('p3'));
    await scanned('5449000000996');
    await settle();

    q('stock-count-record')!.click();
    await settle();
    expect(facade.record).not.toHaveBeenCalled();
    expect(said()).toContainEqual(
      expect.objectContaining({ kind: 'failure', key: 'inventory.count.incomplete' }),
    );
    // Said under the field it concerns too, the cursor there: a toast alone left the line to be found.
    expect(q('stock-count-1-lot-error')?.textContent).toContain('form.errors.required');
    expect(document.activeElement).toBe(q('stock-count-1-lot'));

    type('stock-count-1-lot', 'L-07');
    type('stock-count-0-counted', '9');
    await settle();
    q('stock-count-record')!.click();
    await settle();

    expect(facade.record.mock.calls).toEqual([
      ['c1', { operation: 'count', productId: 'p1', locationId: 'l1', quantity: '9' }],
      [
        'c1',
        { operation: 'count', productId: 'p3', locationId: 'l1', quantity: '1', lotCode: 'L-07' },
      ],
    ]);
    // Recording writes one line after another, so the sheet empties after the last answer, not the first.
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(q('stock-count-0')).toBeNull();
    });
    expect(said()).toContainEqual(
      expect.objectContaining({ kind: 'success', key: 'inventory.count.recorded' }),
    );
  });

  // Scanning another location's label once moved every line already on the sheet there.
  it('records each line at the location it was scanned at, and shows the sheet by location', async () => {
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    await scanned(`https://twes.example/stock/locations/${rack.id}`);
    await scanned('3017620422003');
    await scanned('3017620422003');
    await settle();

    expect(q('stock-count-group-0')?.textContent).toContain('000');
    expect(q('stock-count-group-1')?.textContent).toContain('R1');
    expect((q('stock-count-0-counted') as HTMLInputElement).value).toBe('1');
    expect((q('stock-count-1-counted') as HTMLInputElement).value).toBe('2');

    q('stock-count-record')!.click();
    await settle();
    expect(facade.record.mock.calls).toEqual([
      ['c1', { operation: 'count', productId: 'p1', locationId: 'l1', quantity: '1' }],
      ['c1', { operation: 'count', productId: 'p1', locationId: rack.id, quantity: '2' }],
    ]);
  });

  it('keeps a line the API refused, and takes a scan back', async () => {
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    scans.named.mockResolvedValue(scanOf('p3', { lot: 'L-07' }));
    await scanned('5449000000996');
    TestBed.inject(ScanBus).undoLast();
    await settle();
    expect(q('stock-count-1')).toBeNull();

    const translate = TestBed.inject(TranslateService);
    translate.setTranslation('fr', {
      import: {
        rejections: { quantity_decimals: '{{unit}} se compte avec {{decimals}} décimales.' },
      },
    });
    translate.use('fr');
    facade.record.mockImplementation(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'quantity', reason: 'quantity_decimals', params: { unit: 'Pièce', decimals: 0 } },
      ]);
      return false;
    });
    q('stock-count-record')!.click();
    await settle();
    expect(q('stock-count-0')).not.toBeNull();
    // Why, on the line itself; the line above the sheet says nothing more.
    expect(q('stock-count-0-refused')?.textContent).toContain('Pièce se compte avec 0 décimales.');
    expect(q('stock-count-error')).toBeNull();
  });

  /** A sheet recorded line by line, each answer given when the case says so. */
  function recordingByHand(): ((kept: boolean, code?: InventoryError) => Promise<void>)[] {
    const answers: ((kept: boolean, code?: InventoryError) => Promise<void>)[] = [];
    facade.record.mockImplementation(() => {
      error.set(null);
      refusals.set([]);
      return new Promise<boolean>((resolve) => {
        answers.push(async (kept, code) => {
          if (code !== undefined) error.set(code);
          resolve(kept);
          await new Promise((next) => setTimeout(next));
          await settle();
        });
      });
    });
    return answers;
  }

  it('keeps what is scanned or corrected while the sheet is being recorded', async () => {
    const answers = recordingByHand();
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    scans.named.mockResolvedValue(scanOf('p3', { lot: 'L-1' }));
    await scanned('5449000000996');
    await settle();
    q('stock-count-record')!.click();
    await settle();

    // The first line is counted on, and a third one starts, before the API answered for either of the two sent.
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    scans.named.mockResolvedValue(scanOf('p3', { lot: 'L-2' }));
    await scanned('5449000000996');
    await answers[0](true);
    await answers[1](true);

    expect((q('stock-count-0-counted') as HTMLInputElement).value).toBe('2');
    expect((q('stock-count-1-lot') as HTMLInputElement).value).toBe('L-2');
    expect(q('stock-count-2')).toBeNull();
    expect(said().at(-1)).toMatchObject({
      key: 'inventory.count.recorded',
      params: { count: 2 },
    });
  });

  it('leaves the field being typed in where it is when the lines above it are recorded', async () => {
    const answers = recordingByHand();
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    scans.named.mockResolvedValue(scanOf('p3', { lot: 'L-1' }));
    await scanned('5449000000996');
    await settle();
    const typedIn = q('stock-count-1-counted');
    q('stock-count-record')!.click();
    await settle();
    type('stock-count-1-counted', '7');
    await settle();
    await answers[0](true);
    await answers[1](true);

    expect(q('stock-count-0-counted')).toBe(typedIn);
    expect((typedIn as HTMLInputElement).value).toBe('7');
  });

  it('gives each piece scanned without its serial number a line asking for it, taken back one scan at a time', async () => {
    scans.named.mockResolvedValue(scanOf('p4'));
    await scanned('3017620422003');
    await scanned('3017620422003');
    await settle();

    expect((q('stock-count-0-counted') as HTMLInputElement).value).toBe('1');
    expect((q('stock-count-1-counted') as HTMLInputElement).value).toBe('1');
    expect(said().at(-1)).toMatchObject({
      key: 'inventory.count.tallied',
      params: { name: 'Casque', quantity: '2', written: '2' },
    });
    type('stock-count-0-lot', 'SN-1');
    await settle();
    TestBed.inject(ScanBus).undoLast();
    await settle();
    expect((q('stock-count-0-lot') as HTMLInputElement).value).toBe('SN-1');
    expect(q('stock-count-1')).toBeNull();
  });

  it('says a place label is of none of the company’s places, and looks no product up for it', async () => {
    scans.named.mockClear();
    await scanned('https://twes.example/stock/locations/0192a0b1-0000-7000-8000-00000000000f');

    expect(said().at(-1)).toMatchObject({ kind: 'failure', key: 'count_sheet.place_unknown' });
    expect(scans.named).not.toHaveBeenCalled();
  });

  it('takes back one scan alone: no line recorded since comes back, and no count typed since is lost', async () => {
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    await scanned('3017620422003');
    await settle();
    type('stock-count-0-counted', '9');
    await settle();
    TestBed.inject(ScanBus).undoLast();
    await settle();
    expect((q('stock-count-0-counted') as HTMLInputElement).value).toBe('9');
    expect(said().at(-1)).toMatchObject({ kind: 'notice', key: 'scan.undo_kept' });

    scans.named.mockResolvedValue(scanOf('p3', { lot: 'L-1' }));
    await scanned('5449000000996');
    await settle();
    q('stock-count-record')!.click();
    await settle();
    await settle();
    expect(q('stock-count-empty')).not.toBeNull();
    TestBed.inject(ScanBus).undoLast();
    await settle();
    expect(q('stock-count-empty')).not.toBeNull();
    expect(said().at(-1)).toMatchObject({ kind: 'notice', key: 'scan.undo_kept' });
  });

  it('says on its line why a count failed, whatever the next lines did', async () => {
    const answers = recordingByHand();
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    for (const lot of ['L-1', 'L-2', 'L-3']) {
      scans.named.mockResolvedValue(scanOf('p3', { lot }));
      await scanned('5449000000996');
    }
    await settle();
    q('stock-count-record')!.click();
    await settle();
    await answers[0](true);
    await answers[1](false, 'network');
    // No code is a failure said elsewhere already, such as an answer lost on its way: the line still says it stays.
    await answers[2](false);
    await answers[3](true);

    expect((q('stock-count-0-lot') as HTMLInputElement).value).toBe('L-1');
    expect(q('stock-count-0-refused')?.textContent).toContain('inventory.errors.network');
    expect((q('stock-count-1-lot') as HTMLInputElement).value).toBe('L-2');
    expect(q('stock-count-1-refused')?.textContent).toContain('count_sheet.not_confirmed');
    expect(q('stock-count-2')).toBeNull();
    expect(q('stock-count-error')).toBeNull();
  });

  it('asks for a place when the address names one that is gone, and counts nothing until it has one', async () => {
    fixture = TestBed.createComponent(StockCountPage);
    fixture.componentRef.setInput('location', '0192a0b1-0000-7000-8000-0000000000ff');
    fixture.componentRef.setInput('product', 'p1');
    await settle();
    await settle();

    expect(q('stock-count-place-gone')?.textContent).toContain('count_sheet.place_gone');
    expect(q('stock-count-location')?.textContent).not.toContain('000');
    expect(q('stock-count-empty')).not.toBeNull();
    scans.named.mockResolvedValue(scanOf('p1'));
    expect(await scanned('3017620422003')).toEqual({
      kind: 'refused',
      key: 'count_sheet.place_first',
    });

    await scanned(`https://twes.example/stock/locations/${rack.id}`);
    expect(await scanned('3017620422003')).toMatchObject({ kind: 'done' });
    await settle();
    expect(q('stock-count-place-gone')).toBeNull();
    expect(q('stock-count-group-0')?.textContent).toContain('R1');
  });

  it('waits for the places as they are now before it says the one its address names is gone', async () => {
    // A label printed for a place created since this tab last read them.
    locations.set([site]);
    let answer: () => void = () => undefined;
    facade.loadStockContext.mockReturnValue(new Promise<void>((resolve) => (answer = resolve)));
    fixture = TestBed.createComponent(StockCountPage);
    fixture.componentRef.setInput('location', rack.id);
    await settle();
    expect(q('stock-count-place-gone')).toBeNull();
    expect(q('stock-count-location')?.textContent).not.toContain('000');
    locations.set([site, rack]);
    answer();
    await settle();
    expect(q('stock-count-location')?.textContent).toContain('R1');
  });

  it('counts no longer at a place this tab still held, once it reads that it was deleted since', async () => {
    let answer: () => void = () => undefined;
    facade.loadStockContext.mockReturnValue(new Promise<void>((resolve) => (answer = resolve)));
    fixture = TestBed.createComponent(StockCountPage);
    fixture.componentRef.setInput('location', rack.id);
    await settle();
    locations.set([site]);
    answer();
    await settle();
    expect(q('stock-count-place-gone')).not.toBeNull();
  });

  it('calls no place gone while the places could not be read', async () => {
    locations.set([]);
    readFailed.set(true);
    fixture = TestBed.createComponent(StockCountPage);
    fixture.componentRef.setInput('location', rack.id);
    await settle();
    expect(q('stock-count-place-gone')).toBeNull();

    readFailed.set(false);
    error.set('network');
    readFailed.set(true);
    await settle();
    facade.loadStockContext.mockImplementation(async () => {
      readFailed.set(false);
      locations.set([site, rack]);
    });
    q('stock-count-retry')!.click();
    await settle();
    expect(q('stock-count-location')?.textContent).toContain('R1');
  });

  it('reads the places again when one changes elsewhere', async () => {
    facade.loadStockContext.mockClear();
    await announceSaved('stock_location', rack.id);
    expect(facade.loadStockContext).toHaveBeenCalledExactlyOnceWith('c1');
  });

  it('says a lot past its limit as it is typed, its length beside it, and sends nothing until it fits', async () => {
    scans.named.mockResolvedValue(scanOf('p3'));
    await scanned('5449000000996');
    await settle();
    type('stock-count-0-lot', 'L'.repeat(41));
    await settle();

    expect(q('stock-count-0-lot-error')?.textContent).toContain('form.errors.max_length');
    expect(q('stock-count-0-lot-error')?.textContent).toContain('41 / 40');
    expect(q('stock-count-0-lot')?.getAttribute('aria-invalid')).toBe('true');

    q('stock-count-record')!.click();
    await settle();
    expect(facade.record).not.toHaveBeenCalled();
    expect(said().at(-1)).toMatchObject({
      kind: 'failure',
      key: 'form.errors.max_length',
      params: { max: 40 },
    });
    expect(document.activeElement).toBe(q('stock-count-0-lot'));

    // The spaces a paste brings around it are not the lot's.
    type('stock-count-0-lot', ` ${'L'.repeat(40)} `);
    await settle();
    expect(q('stock-count-0-lot-error')).toBeNull();
    q('stock-count-record')!.click();
    await vi.waitFor(() => expect(facade.record).toHaveBeenCalledTimes(1));
  });

  it('records nothing while one lot sits on two lines of a place, and says so on both', async () => {
    scans.named.mockResolvedValue(scanOf('p3'));
    await scanned('5449000000996');
    await settle();
    type('stock-count-0-lot', 'L-1');
    await settle();
    await scanned('5449000000996');
    await settle();
    type('stock-count-1-lot', ' L-1');
    await settle();
    q('stock-count-record')!.click();
    await settle();

    expect(facade.record).not.toHaveBeenCalled();
    expect(q('stock-count-0-repeated')?.textContent).toContain('count_sheet.repeated');
    expect(q('stock-count-1-repeated')?.textContent).toContain('count_sheet.repeated');
    expect(said().at(-1)).toMatchObject({ kind: 'failure', key: 'count_sheet.repeated' });
    expect(document.activeElement).toBe(q('stock-count-0-lot'));

    type('stock-count-1-lot', 'L-2');
    await settle();
    expect(q('stock-count-0-repeated')).toBeNull();
    q('stock-count-record')!.click();
    await settle();
    await vi.waitFor(() => expect(facade.record).toHaveBeenCalledTimes(2));
  });

  it('counts a serial number once: the same one scanned again is refused, as on the stock form', async () => {
    scans.named.mockResolvedValue(scanOf('p4', { serial: 'SN-1' }));
    await scanned('0100000000000000');
    expect(await scanned('0100000000000000')).toEqual({
      kind: 'refused',
      key: 'scan.serial_present',
      params: { name: 'Casque' },
    });
    await settle();
    expect((q('stock-count-0-counted') as HTMLInputElement).value).toBe('1');
  });

  it('counts the serial number the address asked for once it is found', async () => {
    fixture = TestBed.createComponent(StockCountPage);
    fixture.componentRef.setInput('location', rack.id);
    fixture.componentRef.setInput('product', 'p4');
    fixture.componentRef.setInput('lot', 'SN-1');
    await settle();
    await settle();
    scans.named.mockResolvedValue(scanOf('p4', { serial: 'SN-1' }));
    expect(await scanned('0100000000000000')).toMatchObject({ kind: 'done' });
    await settle();
    expect((q('stock-count-0-counted') as HTMLInputElement).value).toBe('1');
    expect(q('stock-count-1')).toBeNull();
  });

  it('asks again what a line would change once its product is scanned again, when it could not be read', async () => {
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    await settle();
    type('stock-count-0-counted', '4');
    await settle();
    // Asked again by a scan, never by each key typed on the line.
    expect(facade.countContexts).toHaveBeenCalledTimes(1);
    expect(q('stock-count-0-effect-expected')).toBeNull();

    const context = {
      productId: 'p1',
      places: [{ locationId: 'l1', lotCode: null, quantity: '10.000' }],
      homeLocationIds: ['l1'],
    };
    facade.countContexts.mockResolvedValue([context]);
    await scanned('3017620422003');
    await settle();
    expect(facade.countContexts).toHaveBeenCalledTimes(2);
    expect(q('stock-count-0-effect-expected')).not.toBeNull();
  });

  it('asks again what a line would change when the stock changes, though it could not be read before', async () => {
    scans.named.mockResolvedValue(scanOf('p1'));
    await scanned('3017620422003');
    await settle();
    facade.countContexts.mockClear();
    await announceSaved('stock', 'm1');
    expect(facade.countContexts).toHaveBeenCalledWith('c1', ['p1']);
  });

  it('leaves a scan to the card for somebody who may not count, or a code no product answers to', async () => {
    scans.named.mockResolvedValue(null);
    expect(await scanned('999')).toEqual({ kind: 'unclaimed' });

    granted.delete('stock.write');
    scans.named.mockResolvedValue(scanOf('p1'));
    expect(await scanned('3017620422003')).toEqual({ kind: 'unclaimed' });
  });
});
