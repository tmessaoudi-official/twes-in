// SPDX-License-Identifier: AGPL-3.0-or-later

import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { provideHttpClient } from '@angular/common/http';
import type { FormGroup } from '@angular/forms';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { computed, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import type { PickAsked } from '../shared/form/pick-api';
import { TYPING_PAUSE } from '../shared/time/typing-pause';
import { InventoryFacade } from './inventory-facade';
import type {
  InventoryError,
  StockLevelRow,
  StockLocationRow,
  StockOptions,
  StockProductOption,
} from './inventory-types';
import type { ReadFailure } from '../shared/errors/unknown-refusal';
import { StockPage } from './stock-page';
import { ProductScans } from '../products/scan/product-scans';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { ScanBus } from '../shared/scan/scan-bus';
import {
  noticeToasts,
  provideQuietFeedback,
  type RecordedFeedback,
  successToasts,
} from '../shared/testing/feedback';
import { Feedback } from '../shared/feedback/feedback';
import { exportEntry } from '../shared/testing/list-export';
import { announceSaved } from '../shared/testing/live';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      inventory: {
        stock: {
          negative: 'Négatif',
          expired: 'Périmé',
          released_badge: 'Libéré',
          release: 'Libérer',
          release_message: 'Le lot {{lot}} de {{product}} est périmé.',
        },
        errors: { invalid: 'La saisie a été refusée.' },
      },
      lot_date: {
        action: 'Corriger la date',
        corrected: 'Date corrigée.',
        corrected_unreleased: 'Date corrigée, plus libéré.',
        undo_refused: '{{why}} Date non remise.',
      },
      receivers: { undo: 'Annuler' },
      import: {
        rejections: {
          above_on_hand: 'Il n’y en a que {{quantity}} à cet emplacement.',
          lot_in_date: 'Le lot « {{lot}} » de « {{reference}} » n’est pas périmé.',
        },
      },
    });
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
  childCount: 0,
  movementCount: 2,
  drawnOnFloorId: null,
  version: 1,
};
/** A second location, so a move has somewhere to go. */
const rack: StockLocationRow = {
  id: 'l2',
  establishmentId: 'e1',
  parentId: 'l1',
  kind: 'rack',
  code: 'R1',
  name: 'Rayonnage 1',
  isDefault: false,
  childCount: 0,
  movementCount: 0,
  drawnOnFloorId: null,
  version: 1,
};
const options: StockOptions = {
  establishments: [{ id: 'e1', code: '000', name: 'Siège', isActive: true }],
  planShapes: [],
  structureShapes: [],
  sharedLocationCode: 'in_hand',
};
const shortage: StockLevelRow = {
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
  lotId: null,
  lotCode: null,
  lotExpiresOn: null,
  lotReleased: false,
  mainPhotoId: null,
};
/** What the picker answers: the page holds no catalogue, so a product only exists here once it is picked. */
const products: StockProductOption[] = [
  // ART-1 lives at l2: a receipt proposes it. ART-2 is at home nowhere, or in two places at once.
  {
    id: 'p1',
    reference: 'ART-1',
    name: 'Portable',
    unitCode: 'C62',
    unitDecimals: 0,
    homeLocationId: 'l2',
    tracking: 'none',
  },
  {
    id: 'p2',
    reference: 'ART-2',
    name: 'Écran',
    unitCode: 'C62',
    unitDecimals: 0,
    homeLocationId: null,
    tracking: 'none',
  },
  // ART-3 is a glue kept by lot: its receipt asks which lot, and the day the lot is used by.
  {
    id: 'p3',
    reference: 'ART-3',
    name: 'Colle',
    unitCode: 'C62',
    unitDecimals: 0,
    homeLocationId: null,
    tracking: 'lot',
  },
  // ART-4 is a headset kept by serial number: one piece each.
  {
    id: 'p4',
    reference: 'ART-4',
    name: 'Casque',
    unitCode: 'C62',
    unitDecimals: 0,
    homeLocationId: null,
    tracking: 'serial',
  },
];

const levelsSignal = signal<readonly StockLevelRow[]>([shortage]);
const levelsTotal = signal(1);
const locationsSignal = signal<readonly StockLocationRow[]>([site, rack]);
const optionsSignal = signal<StockOptions | null>(options);

describe('StockPage', () => {
  const error = signal<InventoryError | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const facade = {
    options: optionsSignal.asReadonly(),
    levels: levelsSignal.asReadonly(),
    locations: locationsSignal.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: computed(() => error() !== null),
    readRefusedFilter: signal(false).asReadonly(),
    refusals: refusals.asReadonly(),
    total: levelsTotal.asReadonly(),
    loadStockContext: vi.fn(),
    loadStock: vi.fn(),
    exportLevelsUrl: vi.fn(
      (companyId: string, _search: unknown, format: string) =>
        `/api/companies/${companyId}/exports/stock-levels.${format}`,
    ),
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
    pickVendors: vi.fn(async () => [{ id: 'v1', number: 'F-001', name: 'Ben Salah' }]),
    receiptCost: vi.fn(),
    countContexts: vi.fn(),
    record: vi.fn(),
    receiveSplit: vi.fn(),
    countSplit: vi.fn(),
    releaseLot: vi.fn(),
    correctLotDate: vi.fn(),
    clearError: vi.fn(),
  };
  const scans = { named: vi.fn(), piecesPerScan: vi.fn() };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: vi.fn(),
    hasModule: vi.fn(),
  };
  let fixture: ComponentFixture<StockPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  /** The movement form as the page holds it; a mat-select is set through its control. */
  const form = (): FormGroup =>
    (fixture.componentInstance as unknown as { form: () => FormGroup }).form();

  /** The address a link leads to, as the router hands it over. */
  async function addressed(query: string): Promise<void> {
    await TestBed.inject(Router).navigateByUrl(`/?${query}`);
    await settle();
  }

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

  /** Holds the next answer of a save, as a slow network does, until what this returns is called with it. */
  function heldAnswer(save: typeof facade.record): (kept: boolean) => void {
    let answer!: (kept: boolean) => void;
    save.mockReturnValueOnce(new Promise<boolean>((resolve) => (answer = resolve)));
    return (kept) => answer(kept);
  }

  beforeEach(async () => {
    error.set(null);
    refusals.set([]);
    levelsSignal.set([shortage]);
    facade.loadStockContext.mockReset().mockResolvedValue(undefined);
    facade.loadStock.mockReset().mockResolvedValue(undefined);
    facade.receiptCost.mockReset().mockResolvedValue({ failure: 'network' });
    facade.countContexts.mockReset().mockResolvedValue([]);
    facade.record.mockReset().mockResolvedValue(true);
    facade.receiveSplit.mockReset().mockResolvedValue(true);
    facade.countSplit.mockReset().mockResolvedValue(true);
    facade.releaseLot.mockReset().mockResolvedValue(true);
    facade.correctLotDate.mockReset();
    scans.named.mockReset().mockResolvedValue(null);
    auth.hasPermission.mockReset().mockReturnValue(true);
    auth.hasModule.mockReset().mockReturnValue(true);
    TestBed.configureTestingModule({
      imports: [StockPage],
      providers: [
        { provide: TYPING_PAUSE, useValue: 0 },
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
        { provide: InventoryFacade, useValue: facade },
        { provide: ProductScans, useValue: scans },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(StockPage);
    await settle();
  });

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  it('asks the API for the page the list wants, rather than reading the whole stock', () => {
    expect(facade.loadStockContext).toHaveBeenCalledWith('c1');
    expect(facade.loadStock).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ page: 1, itemsPerPage: 25, q: '' }),
    );
  });

  it('offers what the list shows as a CSV or an Excel file', () => {
    expect(exportEntry(fixture, 'stock-export', 'csv')?.getAttribute('data-address')).toBe(
      '/api/companies/c1/exports/stock-levels.csv',
    );
    expect(exportEntry(fixture, 'stock-export', 'xlsx')?.getAttribute('data-address')).toBe(
      '/api/companies/c1/exports/stock-levels.xlsx',
    );
  });

  it('lists what is on hand where, in the unit of its product, and marks stock below zero', () => {
    const row = q('stock-ART-1-000')?.textContent ?? '';
    expect(row).toContain('000 — Siège');
    expect(row).toMatch(/[-−]2(?![,.\d])/);
    expect(row).toContain('Négatif');
  });

  it('marks a lot past its day, and releases it only after asking', async () => {
    levelsSignal.set([
      shortage,
      {
        ...shortage,
        id: 'p1:l1:k1',
        productReference: 'ART-3',
        quantity: '4.000',
        lotId: 'k1',
        lotCode: 'L-07',
        lotExpiresOn: '2020-01-31',
      },
    ]);
    await settle();

    const row = q('stock-ART-3-000')?.textContent ?? '';
    expect(row).toContain('Périmé');
    // The day a lot is used by, as the screen writes every day (audit 2026-10-06, V-14).
    expect(row).toContain('31/01/2020');
    expect(row).not.toContain('2020-01-31');
    expect(q('stock-ART-1-000')?.textContent).not.toContain('Périmé');
    // Final and occasional, it waits in the row's « ⋮ » beside the other occasional movements: a button of its own
    // would widen every row's actions and push the list's columns off a laptop's page.
    expect(q('row-action-release-p1:l1:k1')).toBeNull();
    const inMenu = (testId: string): HTMLElement | null =>
      document.body.querySelector(`.cdk-overlay-container [data-testid="${testId}"]`);
    q('row-more-p1:l1:k1')!.click();
    await settle();
    expect(inMenu('row-menu-release-p1:l1:k1')?.textContent).toContain('Libérer');

    inMenu('row-menu-release-p1:l1:k1')!.click();
    await settle();
    expect(facade.releaseLot).not.toHaveBeenCalled();
    expect(document.querySelector('[data-testid="confirm-message"]')?.textContent).toContain(
      'L-07',
    );
    (document.querySelector('[data-testid="confirm-run"]') as HTMLElement).click();
    await settle();
    expect(facade.releaseLot).toHaveBeenCalledWith('c1', 'k1');
  });

  const toasts = () => (TestBed.inject(Feedback) as RecordedFeedback).said;
  /** The row of one lot, whose menu asks for the right date. */
  const askDate = async (lot: Partial<StockLevelRow>): Promise<HTMLElement> => {
    levelsSignal.set([
      {
        ...shortage,
        id: 'p1:l1:k1',
        productReference: 'ART-3',
        lotId: 'k1',
        lotCode: 'L-07',
        ...lot,
      },
    ]);
    await settle();
    q('row-more-p1:l1:k1')!.click();
    await settle();
    document.body
      .querySelector<HTMLElement>(
        '.cdk-overlay-container [data-testid="row-menu-lot_date-p1:l1:k1"]',
      )!
      .click();
    await settle();
    return document.body.querySelector<HTMLElement>('app-lot-date-dialog')!;
  };
  const inDialog = (dialog: HTMLElement, testId: string): HTMLElement | null =>
    dialog.querySelector(`[data-testid="${testId}"]`);
  const kept = (expiresOn: string | null, releasedAt: string | null = null) => ({
    kept: { id: 'k1', expiresOn, releasedAt },
  });

  it("puts a lot's date right, and « Annuler » puts back the one before", async () => {
    facade.correctLotDate.mockImplementation(async (_company, _lot, day) => kept(day));
    const dialog = await askDate({ lotExpiresOn: '2020-01-31', lotReleased: true });
    expect(inDialog(dialog, 'lot-date-product')?.textContent).toContain('Portable');
    expect(inDialog(dialog, 'lot-date-lot')?.textContent).toContain('L-07');

    const field = dialog.querySelector<HTMLInputElement>('input')!;
    field.value = '';
    field.dispatchEvent(new Event('input'));
    field.dispatchEvent(new Event('blur'));
    inDialog(dialog, 'lot-date-save')!.click();
    await settle();

    expect(facade.correctLotDate).toHaveBeenCalledExactlyOnceWith('c1', 'k1', null);
    await vi.waitFor(() => expect(document.body.querySelector('app-lot-date-dialog')).toBeNull());
    await settle();
    const said = toasts().at(-1)!;
    expect(said.key, 'its release went with the wrong date').toBe('lot_date.corrected_unreleased');

    said.action!.run!();
    await settle();
    expect(facade.correctLotDate).toHaveBeenLastCalledWith('c1', 'k1', '2020-01-31');
    expect(toasts().at(-1)!.key).toBe('lot_date.corrected');
  });

  it('says nothing of a date left as it was, and keeps a refused one in its dialog', async () => {
    facade.correctLotDate.mockResolvedValueOnce({
      refused: [{ field: 'expiresOn', code: 'invalid', reason: 'not_a_date', params: {} }],
    });
    const before = toasts().length;
    const dialog = await askDate({ lotExpiresOn: '2030-01-31' });
    inDialog(dialog, 'lot-date-save')!.click();
    await settle();
    expect(document.body.querySelector('app-lot-date-dialog')).not.toBeNull();

    facade.correctLotDate.mockResolvedValueOnce(kept('2030-01-31'));
    const field = dialog.querySelector<HTMLInputElement>('input')!;
    field.dispatchEvent(new Event('input'));
    field.dispatchEvent(new Event('blur'));
    inDialog(dialog, 'lot-date-save')!.click();
    await settle();
    await vi.waitFor(() => expect(document.body.querySelector('app-lot-date-dialog')).toBeNull());
    await settle();
    expect(toasts()).toHaveLength(before);
  });

  it('offers no date to put right on stock that names no lot', async () => {
    levelsSignal.set([shortage]);
    await settle();
    q('row-more-p1:l1')?.click();
    await settle();
    expect(document.body.querySelector('[data-testid^="row-menu-lot_date"]')).toBeNull();
  });

  it('shows a released lot as released, and offers nothing to release', async () => {
    levelsSignal.set([
      {
        ...shortage,
        id: 'p1:l1:k1',
        productReference: 'ART-3',
        lotId: 'k1',
        lotCode: 'L-07',
        lotExpiresOn: '2020-01-31',
        lotReleased: true,
      },
    ]);
    await settle();

    const row = q('stock-ART-3-000')?.textContent ?? '';
    expect(row).toContain('Libéré');
    expect(row).not.toContain('Périmé');
    expect(q('row-action-release-p1:l1:k1')).toBeNull();
    q('row-more-p1:l1:k1')!.click();
    await settle();
    expect(
      document.body.querySelector(
        '.cdk-overlay-container [data-testid="row-menu-release-p1:l1:k1"]',
      ),
    ).toBeNull();
  });

  it("leads to a product's movements, and to the other stock screens through the tabs", () => {
    expect(q('row-action-movements-p1:l1')?.getAttribute('href')).toBe(
      '/stock/movements?productId=p1',
    );
    expect(q('stock-locations-tab')?.getAttribute('href')).toBe('/stock/locations');
  });

  // Round 2: every action where its subject appears. A row is a product at a place; its movements open from it.
  it('offers counting, moving and writing off a product from the row that shows it at its place', async () => {
    const entry = (testId: string): string | null | undefined =>
      document.body
        .querySelector(`.cdk-overlay-container [data-testid="${testId}"]`)
        ?.getAttribute('href');
    q('row-more-p1:l1')!.click();
    await settle();
    // A count is the place's count sheet, as « À surveiller › Sous zéro » opens it: one « Compter ».
    expect(entry('row-menu-count_here-p1:l1')).toBe('/stock/locations/l1?product=p1');
    expect(entry('row-menu-move_here-p1:l1')).toBe('/stock?operation=move&product=p1&location=l1');
    expect(entry('row-menu-loss_here-p1:l1')).toBe('/stock?operation=loss&product=p1&location=l1');
    document.body.querySelectorAll('.cdk-overlay-backdrop').forEach((backdrop) => {
      (backdrop as HTMLElement).click();
    });
    await settle();
    // With a movement open, its form is where that is done: nothing replaces what is typed there.
    q('stock-receive')!.click();
    await settle();
    q('row-more-p1:l1')?.click();
    await settle();
    expect(entry('row-menu-count_here-p1:l1')).toBeUndefined();
  });

  it('opens the movement the address names, on its product and place, as a start rather than as typed', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await addressed('operation=count&product=p2&location=l2');
    await vi.waitFor(() => expect(form().get('productId')!.value).toBe('p2'));
    await settle();

    expect(facade.productNamed).toHaveBeenCalledWith('c1', 'p2');
    expect(form().get('locationId')!.value).toBe('l2');
    expect((q('field-productId') as HTMLInputElement).value).toContain('ART-2');
    expect(unsaved.count()).toBe(0);
    // A reload of the places, as a live change makes, opens nothing again over what is typed.
    type('field-quantity', '4');
    locationsSignal.set([site, rack]);
    await settle();
    expect(form().get('quantity')!.value).toBe('4');

    q('stock-movement-cancel')!.click();
    await settle();
    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({ queryParams: { operation: null }, queryParamsHandling: 'merge' }),
    );
  });

  it('says the product the address names is gone, until another is chosen', async () => {
    await addressed('operation=count&product=p-gone&location=l2');
    await settle();

    expect(q('stock-asked-gone')?.textContent).toContain('asked_product.gone');
    expect(form().get('locationId')!.value).toBe('l2');

    await pick('field-productId', 'ART-1 · Portable');
    expect(q('stock-asked-gone')).toBeNull();
  });

  it('says the product the address names could not be read, and names it on « Réessayer », what was typed kept', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    facade.productNamed.mockResolvedValueOnce({ failure: 'network' });
    await addressed('operation=count&product=p2&location=l2');
    await settle();

    expect(q('stock-asked-gone')).toBeNull();
    expect(q('stock-asked-unread')?.textContent).toContain('asked_product.unread');
    expect(unsaved.count()).toBe(0);
    type('field-quantity', '4');
    await settle();
    expect(unsaved.count()).toBe(1);
    q('stock-asked-retry')!.click();
    await vi.waitFor(() => expect(form().get('productId')!.value).toBe('p2'));
    await settle();

    expect(q('stock-asked-unread')).toBeNull();
    expect(form().get('quantity')!.value).toBe('4');
    expect(unsaved.count()).toBe(1);
  });

  it('moves and writes off the lot of the row it is asked from', async () => {
    levelsSignal.set([
      { ...shortage, id: 'p3:l1', productId: 'p3', productReference: 'ART-3', lotCode: 'L-0925' },
    ]);
    await settle();
    q('row-more-p3:l1')!.click();
    await settle();
    const entry = (testId: string): string | null | undefined =>
      document.body
        .querySelector(`.cdk-overlay-container [data-testid="${testId}"]`)
        ?.getAttribute('href');
    expect(entry('row-menu-move_here-p3:l1')).toBe(
      '/stock?operation=move&product=p3&location=l1&lot=L-0925',
    );
    expect(entry('row-menu-loss_here-p3:l1')).toBe(
      '/stock?operation=loss&product=p3&location=l1&lot=L-0925',
    );
  });

  it('opens the movement on the lot the address names, as a start rather than as typed', async () => {
    await addressed('operation=loss&product=p3&location=l1&lot=L-0925');
    await vi.waitFor(() => expect(form().get('productId')!.value).toBe('p3'));
    await settle();
    expect((q('field-lotCode') as HTMLInputElement).value).toBe('L-0925');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);

    // The same product and place for another lot is another movement asked.
    await addressed('operation=loss&product=p3&location=l1&lot=L-1025');
    await vi.waitFor(() => expect((q('field-lotCode') as HTMLInputElement).value).toBe('L-1025'));
  });

  it('keeps the product’s home from replacing the place the address names', async () => {
    await addressed('operation=receive&product=p1&location=l1');
    await vi.waitFor(() => expect(form().get('productId')!.value).toBe('p1'));
    expect(form().get('locationId')!.value).toBe('l1');
  });

  it('opens nothing from an address naming a movement it does not know', async () => {
    await addressed('operation=steal&product=p1');
    expect(q('stock-movement-save')).toBeNull();
  });

  /** ART-1 lives at the rack, so that is what the receipt offers (docs/SPEC.md row 101). */
  // A new company's stock is empty: it offers the first receipt where it says there is nothing (S5.17).
  it('offers to receive the first goods from a stock that holds nothing yet', async () => {
    levelsSignal.set([]);
    levelsTotal.set(0);
    try {
      await settle();
      q('list-empty-action')!.click();
      await settle();
      expect(q('stock-movement-save')).not.toBeNull();
    } finally {
      levelsSignal.set([shortage]);
      levelsTotal.set(1);
    }
  });

  it('records goods received where the product picked normally lives', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    q('stock-receive')!.click();
    await settle();
    expect(unsaved.count()).toBe(0);
    await pick('field-productId', 'ART-1 · Portable');
    type('field-quantity', '10');
    // What is picked and typed for this movement holds the page until it is recorded.
    expect(unsaved.count()).toBeGreaterThan(1);
    q('stock-movement-save')!.click();
    await settle();
    // The next one starts from the product and place kept: nothing of it is typed yet.
    expect(unsaved.count()).toBe(0);

    expect(facade.record).toHaveBeenCalledWith('c1', {
      operation: 'receive',
      productId: 'p1',
      locationId: 'l2',
      quantity: '10',
    });
    expect(successToasts()).toContain('inventory.stock.recorded');
    // The form stays open for the next movement, on the same product and place, with its quantity emptied.
    expect(q('stock-movement-save')).not.toBeNull();
    expect(form().get('productId')!.value).toBe('p1');
    expect(form().get('locationId')!.value).toBe('l2');
    expect(form().get('quantity')!.value).toBe('');
    type('field-quantity', '3');
    expect(unsaved.count()).toBe(1);
    q('stock-movement-cancel')!.click();
    await settle();
    expect(q('stock-movement-save')).toBeNull();
    expect(unsaved.count()).toBe(0);
  });

  describe('a receipt shared over several places', () => {
    async function openSplit(): Promise<void> {
      q('stock-receive')!.click();
      await settle();
      await pick('field-productId', 'ART-1 · Portable');
      type('field-quantity', '10');
      q('stock-split')!.click();
      await settle();
    }

    it('is offered on a receipt and a count, and not on a move nor for a serial number', async () => {
      q('stock-move')!.click();
      await settle();
      expect(q('stock-split')).toBeNull();
      q('stock-movement-cancel')!.click();
      await settle();

      q('stock-receive')!.click();
      await settle();
      expect(q('stock-split')).not.toBeNull();
      await pick('field-productId', 'ART-4 · Casque');
      expect(q('stock-split')).toBeNull();
    });

    it('swaps the single place for rows, the first on where the product lives, and keeps what was typed', async () => {
      await openSplit();

      expect(q('field-locationId')).toBeNull();
      expect((q('field-quantity') as HTMLInputElement).value).toBe('10');
      expect(q('placement-0-quantity')).not.toBeNull();
      expect(q('placement-1-quantity')).not.toBeNull();
      expect(q('placement-status')!.textContent).toContain('inventory.placement.short');
      const unsaved = TestBed.inject(UnsavedChanges).count();
      type('placement-1-quantity', '4');
      await settle();
      // A place's share typed is unsaved too.
      expect(TestBed.inject(UnsavedChanges).count()).toBe(unsaved + 1);
      // Closed, nothing of it is left on screen to save or to lose.
      q('stock-movement-cancel')!.click();
      await settle();
      expect(q('stock-movement-save')).toBeNull();
      expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
    });

    it('keeps a share typed while the delivery before it is being saved, and empties the others', async () => {
      await openSplit();
      type('placement-0-quantity', '6');
      await settle();
      type('placement-1-quantity', '4');
      await settle();
      const answer = heldAnswer(facade.receiveSplit);
      q('stock-movement-save')!.click();
      await settle();
      type('field-quantity', '7');
      type('placement-1-quantity', '5');
      await settle();
      answer(true);
      await settle();
      // The rows write what they hold a moment after they are drawn.
      await settle();

      expect((q('field-quantity') as HTMLInputElement).value).toBe('7');
      expect((q('placement-0-quantity') as HTMLInputElement).value).toBe('');
      expect((q('placement-1-quantity') as HTMLInputElement).value).toBe('5');
      expect(TestBed.inject(UnsavedChanges).count()).toBe(2);
    });

    it('records one request for the whole delivery once every unit is placed', async () => {
      await openSplit();
      type('placement-0-quantity', '6');
      await settle();
      type('placement-1-quantity', '4');
      await settle();
      q('stock-movement-save')!.click();
      await settle();

      expect(facade.receiveSplit).toHaveBeenCalledWith('c1', {
        productId: 'p1',
        parts: [
          { locationId: 'l2', quantity: '6' },
          { locationId: 'l1', quantity: '4' },
        ],
      });
      expect(facade.record).not.toHaveBeenCalled();
      expect(successToasts()).toContain('inventory.stock.recorded');
    });

    it('refuses to save while some is left to place, and says so', async () => {
      await openSplit();
      type('placement-0-quantity', '6');
      await settle();
      q('stock-movement-save')!.click();
      await settle();

      expect(facade.receiveSplit).not.toHaveBeenCalled();
      expect(q('placement-refused')).not.toBeNull();
    });

    it("goes back to a single place on the first row's place, with nothing sent as a split", async () => {
      await openSplit();
      q('stock-split')!.click();
      await settle();

      expect(q('placement-0-quantity')).toBeNull();
      expect(form().get('locationId')!.value).toBe('l2');
      q('stock-movement-save')!.click();
      await settle();
      expect(facade.receiveSplit).not.toHaveBeenCalled();
      expect(facade.record).toHaveBeenCalledWith('c1', {
        operation: 'receive',
        productId: 'p1',
        locationId: 'l2',
        quantity: '10',
      });
    });
  });

  // Audit 2026-10-06, H-b3: an opening count is taken place by place, each row what was found there.
  it('says what a count changes of the product chosen, never of the one chosen before it', async () => {
    facade.countContexts.mockResolvedValueOnce([
      {
        productId: 'p1',
        places: [{ locationId: 'l2', lotCode: null, quantity: '10.000' }],
        homeLocationIds: ['l2'],
      },
    ]);
    await addressed('operation=count&product=p1&location=l2');
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(q('stock-count-effect')).not.toBeNull();
    });
    // The second product's own is still being read.
    facade.countContexts.mockReturnValue(new Promise(() => undefined));
    await pick('field-productId', 'ART-2 · Écran');
    expect(q('stock-count-effect')).toBeNull();
  });

  describe('a count over several places', () => {
    async function openCount(): Promise<void> {
      q('stock-count')!.click();
      await settle();
      await pick('field-productId', 'ART-1 · Portable');
      q('stock-split')!.click();
      await settle();
    }

    it('says what each place counted would change, row by row', async () => {
      facade.countContexts.mockResolvedValue([
        {
          productId: 'p1',
          places: [{ locationId: 'l2', lotCode: null, quantity: '4.000' }],
          homeLocationIds: ['l2'],
        },
      ]);
      await openCount();
      type('placement-0-quantity', '6');
      await settle();

      expect(q('stock-count-effect')).toBeNull();
      expect(q('stock-count-part-0-effect-difference')).not.toBeNull();
      expect(q('stock-count-part-0-effect-elsewhere')).toBeNull();
      expect(q('stock-count-part-1-effect-stray')).not.toBeNull();
    });

    it('swaps the place and the quantity for rows, with no total to place', async () => {
      await openCount();

      expect(q('field-locationId')).toBeNull();
      expect(q('field-quantity')).toBeNull();
      expect(q('placement-0-quantity')).not.toBeNull();
      expect(q('placement-status')).toBeNull();
      expect(q('placement-rest')).toBeNull();
      expect(q('placement-counting')).not.toBeNull();
    });

    it('records one request with what was found at each place, nothing found included', async () => {
      await openCount();
      type('placement-0-quantity', '6');
      await settle();
      type('placement-1-quantity', '0');
      await settle();
      q('stock-movement-save')!.click();
      await settle();

      expect(facade.countSplit).toHaveBeenCalledWith('c1', {
        productId: 'p1',
        parts: [
          { locationId: 'l2', quantity: '6' },
          { locationId: 'l1', quantity: '0' },
        ],
      });
      expect(facade.record).not.toHaveBeenCalled();
      expect(facade.receiveSplit).not.toHaveBeenCalled();
      expect(successToasts()).toContain('inventory.stock.recorded');
    });

    it('keeps what is counted at a place while the count before it is being saved', async () => {
      await openCount();
      type('placement-0-quantity', '6');
      await settle();
      type('placement-1-quantity', '0');
      await settle();
      const answer = heldAnswer(facade.countSplit);
      q('stock-movement-save')!.click();
      await settle();
      type('placement-0-quantity', '9');
      await settle();
      answer(true);
      await settle();
      await settle();

      expect((q('placement-0-quantity') as HTMLInputElement).value).toBe('9');
      expect((q('placement-1-quantity') as HTMLInputElement).value).toBe('');
    });

    it('refuses to save while a place has no count, and says so', async () => {
      await openCount();
      type('placement-0-quantity', '6');
      await settle();
      q('stock-movement-save')!.click();
      await settle();

      expect(facade.countSplit).not.toHaveBeenCalled();
      expect(q('placement-refused')!.textContent).toContain('inventory.placement.uncounted');
    });
  });

  describe('the document a receipt came with', () => {
    it('sends the vendor picked and the supplier reference typed, and offers no vendor where vendors are off', async () => {
      q('stock-receive')!.click();
      await settle();
      await pick('field-productId', 'ART-1 · Portable');
      await pick('field-vendorId', 'F-001 · Ben Salah');
      type('field-supplierReference', 'BL-2210');
      type('field-quantity', '10');
      q('stock-movement-save')!.click();
      await settle();
      expect(facade.record).toHaveBeenCalledWith(
        'c1',
        expect.objectContaining({ vendorId: 'v1', supplierReference: 'BL-2210' }),
      );
      q('stock-movement-cancel')!.click();
      await settle();

      auth.hasModule.mockReturnValue(false);
      q('stock-receive')!.click();
      await settle();
      expect(q('field-vendorId')).toBeNull();
      expect(q('field-supplierReference')).not.toBeNull();
    });
  });

  describe('the cost of a receipt', () => {
    const view = {
      mode: 'suggest' as const,
      costNow: '1200.0000',
      average: '1280.0000',
      lastCost: '1100.0000',
      lastAt: '2026-10-01T09:00:00+00:00',
    };
    const later = (): Promise<void> => new Promise((resolve) => setTimeout(resolve, 0));

    it('shows the three figures beside the receipt and sends the choice made on them', async () => {
      facade.receiptCost.mockResolvedValue(view);
      q('stock-receive')!.click();
      await settle();
      await pick('field-productId', 'ART-1 · Portable');
      type('field-quantity', '10');
      type('field-unitCost', '1400');
      await later();
      await settle();

      expect(facade.receiptCost).toHaveBeenLastCalledWith('c1', 'p1', '10', '1400');
      expect(q('receipt-cost-now')?.textContent).toMatch(/1[\s\u202f\u00a0.,]?200/);
      expect(q('receipt-cost-average')?.textContent).toMatch(/1[\s\u202f\u00a0.,]?280/);
      expect(q('receipt-cost-last')?.textContent).toMatch(/1[\s\u202f\u00a0.,]?100/);
      // The last receipt's day, never its moment's ISO text.
      expect(q('receipt-cost-last')?.textContent).not.toContain('T09:00');
      expect(q('receipt-cost-last')?.textContent).toMatch(
        /\(\d{2}[/.-]\d{2}[/.-]2026\)|\(2026[/.-]\d{2}[/.-]\d{2}\)|\(\d{1,2}\/\d{1,2}\/2026\)/,
      );
      expect(q('field-applyCost')).not.toBeNull();

      form().get('applyCost')!.setValue('average');
      q('stock-movement-save')!.click();
      await settle();
      expect(facade.record).toHaveBeenCalledWith(
        'c1',
        expect.objectContaining({ unitCost: '1400', applyCost: 'average' }),
      );
    });

    it('shows the figures of the product the form names, never those of one taken off it since', async () => {
      const answers: ((cost: typeof view | null) => void)[] = [];
      facade.receiptCost.mockImplementation(() => new Promise((resolve) => answers.push(resolve)));
      q('stock-receive')!.click();
      await settle();
      await pick('field-productId', 'ART-1 · Portable');
      await later();
      answers.at(-1)!(view);
      await settle();
      await settle();
      expect(q('receipt-cost')).not.toBeNull();

      // Another product chosen: the first one's figures leave at once, not once the second's are read.
      await pick('field-productId', 'ART-2 · Écran');
      expect(q('receipt-cost')).toBeNull();
      await later();

      // Cleared before its own are read: they are nobody's any more.
      form().get('productId')!.setValue('');
      await later();
      answers.at(-1)!(view);
      await settle();
      await settle();
      expect(q('receipt-cost')).toBeNull();
      expect(q('field-applyCost')).toBeNull();
    });

    it('says the choice of the cost could not be read, rather than nothing to choose, and reads it again', async () => {
      facade.receiptCost.mockResolvedValue({ failure: { unknown: 'quota_spent' } });
      q('stock-receive')!.click();
      await settle();
      expect(q('receipt-cost-unread')).toBeNull();
      await pick('field-productId', 'ART-1 · Portable');
      await later();
      await settle();
      expect(q('receipt-cost-unread')?.textContent).toContain('cost_choice.unread');
      expect(q('receipt-cost-unread')?.textContent).toContain('feedback.unknown_refusal');

      facade.receiptCost.mockResolvedValue(view);
      q('receipt-cost-retry')!.click();
      await settle();
      await settle();
      expect(q('receipt-cost-unread')).toBeNull();
      expect(q('field-applyCost')).not.toBeNull();
    });

    it('keeps the choice made on the cost through a read that failed, and drops it for a product whose own was never read', async () => {
      facade.receiptCost.mockResolvedValue(view);
      q('stock-receive')!.click();
      await settle();
      await pick('field-productId', 'ART-1 · Portable');
      await later();
      await settle();
      form().get('applyCost')!.setValue('last');

      facade.receiptCost.mockResolvedValue({ failure: 'network' });
      type('field-quantity', '10');
      await later();
      await settle();
      expect(q('receipt-cost-unread')?.textContent).toContain('cost_choice.figures_unread');
      expect(form().get('applyCost')?.value).toBe('last');

      facade.receiptCost.mockResolvedValue(view);
      q('receipt-cost-retry')!.click();
      await settle();
      await settle();
      expect(q('receipt-cost-unread')).toBeNull();
      expect(form().get('applyCost')?.value).toBe('last');

      facade.receiptCost.mockResolvedValue({ failure: 'network' });
      await pick('field-productId', 'ART-2 · Écran');
      await later();
      await settle();
      expect(q('receipt-cost-unread')?.textContent).toContain('cost_choice.unread');
      expect(form().get('applyCost')).toBeNull();
    });

    it('asks no choice where the company has decided, and nothing without the cost permission', async () => {
      facade.receiptCost.mockResolvedValue({ ...view, mode: 'last' });
      q('stock-receive')!.click();
      await settle();
      await pick('field-productId', 'ART-1 · Portable');
      await later();
      await settle();
      expect(q('receipt-cost')).not.toBeNull();
      expect(q('field-applyCost')).toBeNull();
      q('stock-movement-cancel')!.click();
      await settle();

      auth.hasPermission.mockImplementation(
        (permission: string) => permission !== 'product.cost.read',
      );
      facade.receiptCost.mockClear();
      q('stock-receive')!.click();
      await settle();
      await pick('field-productId', 'ART-1 · Portable');
      await later();
      await settle();
      expect(facade.receiptCost).not.toHaveBeenCalled();
      expect(q('receipt-cost')).toBeNull();
    });
  });

  // docs/SPEC.md § 7, 2026-09-24 12:40, rows 21 and 22.
  it('fixes the quantity of a serial number at 1, and keeps the form open for the next one', async () => {
    q('stock-receive')!.click();
    await settle();
    await pick('field-productId', 'ART-4 · Casque');

    const quantity = q('field-quantity') as HTMLInputElement;
    expect(quantity.value).toBe('1');
    expect(quantity.disabled).toBe(true);
    type('field-lotCode', 'SN-001');
    q('stock-movement-save')!.click();
    await settle();

    expect(facade.record).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ productId: 'p4', quantity: '1', lotCode: 'SN-001' }),
    );
    // The next serial number goes in the same form: the product stays, the number is empty, the quantity is still 1.
    expect(form().get('productId')!.value).toBe('p4');
    expect((q('field-lotCode') as HTMLInputElement).value).toBe('');
    expect((q('field-quantity') as HTMLInputElement).value).toBe('1');
  });

  it('keeps what is typed for the next movement while the one before it is being saved, as unsaved', async () => {
    q('stock-receive')!.click();
    await settle();
    await pick('field-productId', 'ART-4 · Casque');
    type('field-lotCode', 'SN-001');
    type('field-supplierReference', 'BL-7');
    const answer = heldAnswer(facade.record);
    q('stock-movement-save')!.click();
    await settle();
    type('field-lotCode', 'SN-002');
    answer(true);
    await settle();

    expect(successToasts()).toContain('inventory.stock.recorded');
    expect((q('field-lotCode') as HTMLInputElement).value).toBe('SN-002');
    // What was left as it was sent belongs to the movement recorded.
    expect(form().get('supplierReference')!.value).toBe('');
    expect(form().get('quantity')!.value).toBe('1');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);
  });

  it('leaves alone a movement opened after the one being saved was closed', async () => {
    q('stock-receive')!.click();
    await settle();
    await pick('field-productId', 'ART-1 · Portable');
    type('field-quantity', '10');
    const answer = heldAnswer(facade.record);
    q('stock-movement-save')!.click();
    await settle();
    q('stock-movement-cancel')!.click();
    await settle();
    q('stock-receive')!.click();
    await settle();
    type('field-quantity', '10');
    answer(true);
    await settle();

    expect((q('field-quantity') as HTMLInputElement).value).toBe('10');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);
  });

  // docs/SPEC.md § 7, 2026-09-23 slice 7: a tracked product's movement names its lot.
  it('asks a lot of a product kept by lot, keeping what was typed, and records the goods into it', async () => {
    q('stock-receive')!.click();
    await settle();
    expect(q('field-lotCode')).toBeNull();
    type('field-quantity', '4');
    await pick('field-productId', 'ART-3 · Colle');

    expect(q('field-lotCode')).not.toBeNull();
    expect(q('field-lotExpiresOn')).not.toBeNull();
    expect((q('field-quantity') as HTMLInputElement).value).toBe('4');
    type('field-lotCode', 'L-07');
    q('stock-movement-save')!.click();
    await settle();

    expect(facade.record).toHaveBeenCalledWith('c1', {
      operation: 'receive',
      productId: 'p3',
      locationId: 'l1',
      quantity: '4',
      lotCode: 'L-07',
    });
  });

  it('opens a movement asked before the places are read once they are, and stays closed where they cannot be', async () => {
    locationsSignal.set([]);
    try {
      q('stock-receive')!.click();
      await settle();
      expect(q('stock-movement-form')).toBeNull();
      expect(q('stock-receive')).not.toBeNull();

      facade.loadStockContext.mockImplementation(() => {
        locationsSignal.set([site, rack]);
        return Promise.resolve(undefined);
      });
      q('stock-receive')!.click();
      await settle();
      expect(q('stock-movement-form')).not.toBeNull();
    } finally {
      locationsSignal.set([site, rack]);
    }
  });

  describe('a scan on the screen', () => {
    /** A GS1 label of the glue: a pack of twelve, its lot and the day it is used by (docs/SPEC.md § 7, slice 7). */
    const glue = {
      productId: 'p3',
      reference: 'ART-3',
      name: 'Colle',
      isActive: true,
      code: '0113017620422000',
      role: 'pack' as const,
      quantity: 12,
      lot: 'L-09',
      useBy: '2027-05-31',
      serial: null,
      unitPriceNet: '1.0000',
      unitPriceGross: '1.190',
      priceGross: '14.280',
      mainPhotoId: null,
    };
    const scanned = (code: string) => TestBed.inject(ScanBus).receive(code, 'wedge');
    const values = () => form().getRawValue() as Record<string, unknown>;

    it('says a scan failed when its product could not be read, and fills nothing', async () => {
      q('stock-receive')!.click();
      await settle();
      scans.named.mockResolvedValue(glue);
      facade.pickProducts.mockResolvedValueOnce(null as never);

      expect(await scanned(glue.code)).toEqual({ kind: 'refused', key: 'scan.failed' });
      expect(values()['productId']).toBeFalsy();
    });

    it('fills an open receipt from a GS1 label: the product, its lot, its use-by day and the pieces', async () => {
      q('stock-receive')!.click();
      await settle();
      scans.named.mockResolvedValue(glue);

      const outcome = await scanned(glue.code);
      await settle();

      expect(outcome).toMatchObject({ kind: 'done', key: 'inventory.scan.filled' });
      expect(values()).toMatchObject({
        productId: 'p3',
        lotCode: 'L-09',
        lotExpiresOn: '2027-05-31',
        quantity: '12',
      });
      expect(q('field-lotCode')).not.toBeNull();

      // The same lot again counts on, as a till does; another lot starts again from its own pieces.
      await scanned(glue.code);
      expect(values()['quantity']).toBe('24');
      scans.named.mockResolvedValueOnce({ ...glue, lot: 'L-10' });
      await scanned(glue.code);
      expect(values()).toMatchObject({ lotCode: 'L-10', quantity: '12' });

      TestBed.inject(ScanBus).undoLast();
      expect(values()).toMatchObject({ lotCode: 'L-09', quantity: '24' });
    });

    it('reads a label scanned into the product picker as the screen does, its lot and use-by kept', async () => {
      q('stock-receive')!.click();
      await settle();
      scans.named.mockResolvedValue(glue);
      // A press on « Réceptionner » puts the cursor in the picker, where the scanner then types the label.
      const box = q('field-productId') as HTMLInputElement;
      for (let at = 1; at <= glue.code.length; at += 1) {
        box.value = glue.code.slice(0, at);
        box.dispatchEvent(new Event('input'));
      }
      box.dispatchEvent(
        new KeyboardEvent('keydown', {
          key: 'Enter',
          keyCode: 13,
          bubbles: true,
          cancelable: true,
        }),
      );
      await vi.waitFor(() => expect(values()['lotCode']).toBe('L-09'));

      expect(values()).toMatchObject({
        productId: 'p3',
        lotExpiresOn: '2027-05-31',
        quantity: '12',
      });
    });

    it('takes a serial number as the lot of a product kept by serial', async () => {
      q('stock-receive')!.click();
      await settle();
      scans.named.mockResolvedValue({
        ...glue,
        role: 'unit',
        quantity: 1,
        lot: null,
        useBy: null,
        serial: 'SN-1',
      });

      await scanned(glue.code);

      expect(values()).toMatchObject({ productId: 'p3', lotCode: 'SN-1', quantity: '1' });
    });

    it('fills the next movement with a label scanned while the one before it is being saved', async () => {
      q('stock-receive')!.click();
      await settle();
      scans.named.mockResolvedValue(glue);
      await scanned(glue.code);
      await settle();
      const answer = heldAnswer(facade.record);
      q('stock-movement-save')!.click();
      await settle();
      // The same lot again: twelve more, never added to the twelve being recorded.
      const next = scanned(glue.code);
      await settle();
      expect(form().get('quantity')!.value).toBe('12');
      answer(true);
      expect(await next).toMatchObject({ kind: 'done', key: 'inventory.scan.filled' });
      await settle();

      expect(values()).toMatchObject({
        productId: 'p3',
        lotCode: 'L-09',
        lotExpiresOn: '2027-05-31',
        quantity: '12',
      });
      expect(TestBed.inject(UnsavedChanges).count()).toBe(3);
    });

    it('fills the next movement with a label still looked up when the one before it was saved', async () => {
      q('stock-receive')!.click();
      await settle();
      scans.named.mockResolvedValue(glue);
      await scanned(glue.code);
      await settle();
      let found!: (named: typeof glue) => void;
      scans.named.mockReturnValueOnce(new Promise((resolve) => (found = resolve)));
      const next = scanned(glue.code);
      await settle();
      const answer = heldAnswer(facade.record);
      q('stock-movement-save')!.click();
      await settle();
      found(glue);
      await settle();
      expect(form().get('quantity')!.value).toBe('12');
      answer(true);
      expect(await next).toMatchObject({ kind: 'done' });
      expect(values()).toMatchObject({ lotCode: 'L-09', quantity: '12' });
    });

    it('takes no label scanned while a movement then refused is being saved, which stays to be corrected', async () => {
      q('stock-receive')!.click();
      await settle();
      scans.named.mockResolvedValue(glue);
      await scanned(glue.code);
      await settle();
      const answer = heldAnswer(facade.record);
      q('stock-movement-save')!.click();
      await settle();
      scans.named.mockResolvedValue({ ...glue, lot: 'L-10' });
      const next = scanned(glue.code);
      answer(false);
      expect(await next).toEqual({ kind: 'refused', key: 'inventory.scan.not_recorded' });
      await settle();
      expect(values()['lotCode']).toBe('L-09');

      // Once it has been seen, a scan fills the form as before.
      expect(await scanned(glue.code)).toMatchObject({ kind: 'done' });
      expect(values()['lotCode']).toBe('L-10');
    });

    it('takes back a serial number scanned after a count was typed, which stays one piece', async () => {
      q('stock-receive')!.click();
      await settle();
      const serial = (number: string) => ({
        ...glue,
        productId: 'p4',
        reference: 'ART-4',
        name: 'Casque',
        role: 'unit' as const,
        quantity: 1,
        lot: null,
        useBy: null,
        serial: number,
      });
      scans.named.mockResolvedValue(serial('SN-1'));
      await scanned(glue.code);
      await settle();
      scans.named.mockResolvedValue(serial('SN-2'));
      TestBed.inject(ScanBus).multiplier.set(5);
      await scanned(glue.code);
      expect(values()).toMatchObject({ lotCode: 'SN-2', quantity: '1' });
      await settle();

      TestBed.inject(ScanBus).undoLast();

      expect(values()).toMatchObject({ lotCode: 'SN-1', quantity: '1' });
      expect(noticeToasts()).toEqual([]);
    });

    describe('while the movement is shared over several places', () => {
      const place = (row: number) => q(`placement-${row}-quantity`) as HTMLInputElement | null;
      const places = () =>
        (fixture.componentInstance as unknown as { parts: () => readonly unknown[] }).parts();

      async function shared(operation: 'count' | 'receive', first: string, second: string) {
        q(`stock-${operation}`)!.click();
        await settle();
        await pick('field-productId', 'ART-1 · Portable');
        q('stock-split')!.click();
        await settle();
        type('placement-0-quantity', first);
        await settle();
        type('placement-1-quantity', second);
        await settle();
      }

      it('leaves no count of the former product under the one scanned, and says each place is to count', async () => {
        await shared('count', '5', '3');
        scans.named.mockResolvedValue({ ...glue, lot: null });

        const outcome = await scanned(glue.code);
        await settle();

        expect(outcome).toMatchObject({
          kind: 'done',
          key: 'inventory.scan.filled_to_count',
          params: { name: 'Colle' },
        });
        expect(values()['productId']).toBe('p3');
        expect([place(0)!.value, place(1)!.value]).toEqual(['', '']);
        q('stock-movement-save')!.click();
        await settle();
        expect(facade.countSplit).not.toHaveBeenCalled();

        // Taken back, the counts typed for the former product are there again with it.
        TestBed.inject(ScanBus).undoLast();
        await settle();
        expect(values()['productId']).toBe('p1');
        expect([place(0)!.value, place(1)!.value]).toEqual(['5', '3']);
      });

      it('keeps what was counted when the scan names the lot of the product being counted, and no other lot’s', async () => {
        q('stock-count')!.click();
        await settle();
        await pick('field-productId', 'ART-3 · Colle');
        q('stock-split')!.click();
        await settle();
        type('placement-0-quantity', '5');
        await settle();
        scans.named.mockResolvedValue(glue);
        await scanned(glue.code);
        await settle();
        expect(values()['lotCode']).toBe('L-09');
        expect(place(0)!.value).toBe('5');

        scans.named.mockResolvedValue({ ...glue, lot: 'L-10' });
        await scanned(glue.code);
        await settle();
        expect(values()['lotCode']).toBe('L-10');
        expect(place(0)!.value).toBe('');
      });

      it('leaves a count typed since the scan, and says nothing was taken back', async () => {
        await shared('count', '5', '3');
        scans.named.mockResolvedValue({ ...glue, lot: null });
        await scanned(glue.code);
        await settle();
        type('placement-0-quantity', '7');
        await settle();

        TestBed.inject(ScanBus).undoLast();
        await settle();

        expect(values()['productId']).toBe('p3');
        expect(place(0)!.value).toBe('7');
        expect(noticeToasts()).toEqual([{ key: 'scan.undo_kept', params: { code: glue.code } }]);
      });

      it('shares nothing of another delivery out on the product scanned', async () => {
        await shared('receive', '8', '4');
        scans.named.mockResolvedValue(glue);

        const outcome = await scanned(glue.code);
        await settle();

        expect(outcome).toMatchObject({ kind: 'done', key: 'inventory.scan.filled' });
        expect(values()).toMatchObject({ productId: 'p3', quantity: '12' });
        expect([place(0)!.value, place(1)!.value]).toEqual(['', '']);
      });

      it('takes a location label as one more place, once, and takes it back', async () => {
        locationsSignal.set([site, rack, { ...rack, id: 'l3', code: 'R2', name: 'Rayonnage 2' }]);
        await shared('count', '5', '3');

        const outcome = await scanned('R2');
        await settle();

        expect(outcome).toMatchObject({
          kind: 'done',
          key: 'inventory.scan.location_set',
          params: { name: expect.stringContaining('R2') },
        });
        expect(scans.named).not.toHaveBeenCalled();
        const typed = [
          { locationId: 'l2', quantity: '5' },
          { locationId: 'l1', quantity: '3' },
        ];
        expect(places()).toEqual([...typed, { locationId: 'l3', quantity: '' }]);

        // Its row is there already: the label scanned again adds no second one.
        expect(await scanned('R2')).toMatchObject({ kind: 'done' });
        expect(places()).toHaveLength(3);

        TestBed.inject(ScanBus).undoLast();
        expect(places()).toEqual(typed);
      });

      it('leaves a place counted since its label was scanned', async () => {
        locationsSignal.set([site, rack, { ...rack, id: 'l3', code: 'R2', name: 'Rayonnage 2' }]);
        await shared('receive', '5', '3');
        await scanned('R2');
        await settle();
        type('placement-2-quantity', '2');
        await settle();

        TestBed.inject(ScanBus).undoLast();

        expect(places()).toHaveLength(3);
        expect(noticeToasts()).toEqual([{ key: 'scan.undo_kept', params: { code: 'R2' } }]);
      });
    });

    // Audit 2026-10-06, A-12: one serial number is one piece, so the same one scanned again is not one more.
    it('refuses the same serial number scanned twice, and leaves the line as it was', async () => {
      q('stock-receive')!.click();
      await settle();
      const headset = {
        ...glue,
        productId: 'p4',
        reference: 'ART-4',
        name: 'Casque',
        role: 'unit' as const,
        quantity: 1,
        lot: null,
        useBy: null,
        serial: 'SN-7',
      };
      scans.named.mockResolvedValue(headset);

      await scanned(headset.code);
      const again = await scanned(headset.code);

      expect(again).toMatchObject({
        kind: 'refused',
        key: 'scan.serial_present',
        params: { name: 'Casque' },
      });
      expect(values()).toMatchObject({ productId: 'p4', lotCode: 'SN-7', quantity: '1' });
    });

    // Audit 2026-10-06, A-11: a printed location label names where a move's goods go, as count mode takes one.
    it('takes a location label on an open move as where the goods go, and on a receipt as where they arrive', async () => {
      q('stock-move')!.click();
      await settle();

      const outcome = await scanned('R1');

      expect(outcome).toMatchObject({
        kind: 'done',
        key: 'inventory.scan.location_set',
        params: { name: expect.stringContaining('R1') },
      });
      expect(values()['toLocationId']).toBe('l2');
      expect(scans.named).not.toHaveBeenCalled();
      TestBed.inject(ScanBus).undoLast();
      expect(values()['toLocationId']).toBe('');

      q('stock-movement-cancel')!.click();
      await settle();
      q('stock-receive')!.click();
      await settle();
      await scanned('R1');
      expect(values()['locationId']).toBe('l2');
    });

    it('leaves a place chosen by hand since the label was scanned, and says nothing was taken back', async () => {
      q('stock-move')!.click();
      await settle();
      await scanned('R1');
      form().get('toLocationId')!.setValue('l1');

      TestBed.inject(ScanBus).undoLast();

      expect(values()['toLocationId']).toBe('l1');
      expect(noticeToasts()).toEqual([{ key: 'scan.undo_kept', params: { code: 'R1' } }]);
    });

    it('leaves a quantity typed since the scan, and takes back a scan without what was typed beside it', async () => {
      q('stock-receive')!.click();
      await settle();
      scans.named.mockResolvedValue(glue);
      await scanned(glue.code);
      await settle();
      await scanned(glue.code);
      form().get('supplierReference')!.setValue('BL-77');

      TestBed.inject(ScanBus).undoLast();
      expect(values()).toMatchObject({
        productId: 'p3',
        quantity: '12',
        supplierReference: 'BL-77',
      });

      form().get('quantity')!.setValue('7');
      TestBed.inject(ScanBus).undoLast();
      expect(values()).toMatchObject({ productId: 'p3', lotCode: 'L-09', quantity: '7' });
      expect(noticeToasts()).toEqual([{ key: 'scan.undo_kept', params: { code: glue.code } }]);
    });

    it('takes a code another shop also uses in the shop of the place in hand, and asks for the label where it names neither', async () => {
      // A code is used once per establishment: another shop holds an « R1 » too, listed first.
      const elsewhere = { ...rack, id: 'l9', establishmentId: 'e2', parentId: null };
      const third = {
        ...site,
        id: '0192a0b1-0000-7000-8000-000000000007',
        establishmentId: 'e3',
        code: '002',
      };
      locationsSignal.set([elsewhere, site, rack, third]);
      try {
        q('stock-move')!.click();
        await settle();
        expect(await scanned('R1')).toMatchObject({ kind: 'done' });
        expect(values()['toLocationId']).toBe('l2');

        q('stock-movement-cancel')!.click();
        await settle();
        q('stock-receive')!.click();
        await settle();
        await scanned(`https://twes.example/stock/locations/${third.id}`);
        expect(values()['locationId']).toBe(third.id);
        expect(
          await scanned(
            'https://twes.example/stock/locations/0192a0b1-0000-7000-8000-00000000000f',
          ),
        ).toEqual({ kind: 'refused', key: 'count_sheet.place_unknown' });
        expect(values()['locationId']).toBe(third.id);
        expect(await scanned('R1')).toEqual({
          kind: 'refused',
          key: 'inventory.scan.location_ambiguous',
          params: { code: 'R1' },
        });
        expect(values()['locationId']).toBe(third.id);
      } finally {
        locationsSignal.set([site, rack]);
      }
    });

    it('fills no place from a shared code while the company’s choice is not read, and says so', async () => {
      const elsewhere = { ...rack, id: 'l9', establishmentId: 'e2', parentId: null };
      locationsSignal.set([elsewhere, site, rack]);
      try {
        q('stock-move')!.click();
        await settle();
        optionsSignal.set(null);

        expect(await scanned('R1')).toEqual({ kind: 'refused', key: 'count_sheet.places_unread' });
        expect(values()['toLocationId']).not.toBe('l2');
      } finally {
        optionsSignal.set(options);
        locationsSignal.set([site, rack]);
      }
    });

    it('leaves a scan to the card with no movement open, or when the picker does not answer the product', async () => {
      scans.named.mockResolvedValue(glue);
      expect(await scanned(glue.code)).toEqual({ kind: 'unclaimed' });
      expect(scans.named).not.toHaveBeenCalled();

      q('stock-receive')!.click();
      await settle();
      scans.named.mockResolvedValue({ ...glue, productId: 'p-elsewhere', name: 'Pose' });
      expect(await scanned(glue.code)).toEqual({ kind: 'unclaimed' });
      // Asked by id, never by words: a search answers a window of the catalogue and could miss it.
      expect(facade.pickProducts).toHaveBeenLastCalledWith('c1', { ids: ['p-elsewhere'] });
      scans.named.mockResolvedValue(null);
      expect(await scanned('999')).toEqual({ kind: 'unclaimed' });
    });

    it('takes back a scan that turned an untracked form into a tracked one, lot fields included', async () => {
      q('stock-receive')!.click();
      await settle();
      scans.named.mockResolvedValue(glue);
      await scanned(glue.code);
      await settle();
      expect(q('field-lotCode')).not.toBeNull();

      TestBed.inject(ScanBus).undoLast();
      await settle();

      expect(q('field-lotCode')).toBeNull();
      expect(values()).toMatchObject({ productId: '', quantity: '' });
    });
  });

  it('says what a count would change at the place chosen, before it is recorded', async () => {
    facade.countContexts.mockResolvedValue([
      {
        productId: 'p1',
        places: [{ locationId: 'l2', lotCode: null, quantity: '4.000' }],
        homeLocationIds: ['l2'],
      },
    ]);
    q('stock-count')!.click();
    await settle();
    await pick('field-productId', 'ART-1 · Portable');
    type('field-quantity', '6');
    await settle();

    expect(facade.countContexts).toHaveBeenCalledWith('c1', ['p1']);
    expect(q('stock-count-effect-difference')).not.toBeNull();
    expect(q('stock-count-effect-stray')).toBeNull();

    // At another place, where nothing of it is kept and which is not its home, it is said, never refused.
    form().get('locationId')!.setValue('l1');
    await settle();
    expect(q('stock-count-effect-stray')).not.toBeNull();
    q('stock-movement-save')!.click();
    await settle();
    expect(facade.record).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ operation: 'count', locationId: 'l1', quantity: '6' }),
    );
  });

  it('records what a count found, and keeps the form when it is refused', async () => {
    facade.record.mockResolvedValue(false);
    q('stock-count')!.click();
    await settle();
    await pick('field-productId', 'ART-1 · Portable');
    type('field-quantity', '7');
    q('stock-movement-save')!.click();
    error.set('invalid');
    await settle();

    expect(facade.record).toHaveBeenCalledWith('c1', {
      operation: 'count',
      productId: 'p1',
      locationId: 'l2',
      quantity: '7',
    });
    expect(q('stock-error')?.textContent).toContain('refusée');
    expect(q('stock-movement-save')).not.toBeNull();
  });

  it('says under its field why a movement was refused, in its figures, and nothing more above the form', async () => {
    facade.record.mockImplementation(async () => {
      error.set('invalid');
      refusals.set([{ field: 'quantity', reason: 'above_on_hand', params: { quantity: '6' } }]);
      return false;
    });
    q('stock-count')!.click();
    await settle();
    await pick('field-productId', 'ART-1 · Portable');
    type('field-quantity', '7');
    q('stock-movement-save')!.click();
    await settle();

    expect(q('field-error-quantity')?.textContent).toContain(
      'Il n’y en a que 6 à cet emplacement.',
    );
    expect(q('stock-error')).toBeNull();
  });

  it('says above the list why a lot was not released, in its words', async () => {
    facade.releaseLot.mockImplementation(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'lot', reason: 'lot_in_date', params: { lot: 'L-07', reference: 'ART-3' } },
      ]);
      return false;
    });
    levelsSignal.set([
      {
        ...shortage,
        id: 'p1:l1:k1',
        productReference: 'ART-3',
        lotId: 'k1',
        lotCode: 'L-07',
        lotExpiresOn: '2020-01-31',
      },
    ]);
    await settle();
    q('row-more-p1:l1:k1')!.click();
    await settle();
    (
      document.body.querySelector(
        '.cdk-overlay-container [data-testid="row-menu-release-p1:l1:k1"]',
      ) as HTMLElement
    ).click();
    await settle();
    (document.querySelector('[data-testid="confirm-run"]') as HTMLElement).click();
    await settle();

    expect(q('stock-error')?.textContent).toContain(
      'Le lot « L-07 » de « ART-3 » n’est pas périmé.',
    );
  });

  /**
   * The product is a required field like any other: a page holding the catalogue used to start on the only product
   * there was, and a picker cannot guess. Refusing it says so where the field is, rather than dropping the save.
   */
  it('refuses to record a movement that names no product', async () => {
    q('stock-receive')!.click();
    await settle();
    type('field-quantity', '4');
    q('stock-movement-save')!.click();
    await settle();

    expect(facade.record).not.toHaveBeenCalled();
    expect(q('field-error-productId')).not.toBeNull();

    await pick('field-productId', 'ART-2 · Écran');
    q('stock-movement-save')!.click();
    await settle();

    expect(facade.record).toHaveBeenCalledWith('c1', {
      operation: 'receive',
      productId: 'p2',
      locationId: 'l1',
      quantity: '4',
    });
  });

  it('moves goods from where they are to another location, in one operation', async () => {
    q('stock-move')!.click();
    await settle();
    await pick('field-productId', 'ART-1 · Portable');
    // A mat-select is set through its control, as a person picking an option would.
    form().get('toLocationId')!.setValue('l2');
    type('field-quantity', '4');
    q('stock-movement-save')!.click();
    await settle();

    expect(facade.record).toHaveBeenCalledWith('c1', {
      operation: 'move',
      productId: 'p1',
      locationId: 'l1',
      toLocationId: 'l2',
      quantity: '4',
    });
    expect(successToasts()).toContain('inventory.stock.recorded');
  });

  // The product's home proposes the location, as it does for a count: goods are usually lost where they are kept.
  it('writes goods off with the reason they left under, and sends the note beside it', async () => {
    q('stock-loss')!.click();
    await settle();
    await pick('field-productId', 'ART-1 · Portable');
    form().get('reason')!.setValue('broken');
    type('field-quantity', '2');
    type('field-note', 'Dropped at the counter');
    q('stock-movement-save')!.click();
    await settle();

    expect(facade.record).toHaveBeenCalledWith('c1', {
      operation: 'loss',
      productId: 'p1',
      locationId: 'l2',
      quantity: '2',
      reason: 'broken',
      note: 'Dropped at the counter',
    });
    expect(successToasts()).toContain('inventory.stock.recorded');
  });

  it('refuses a loss with no reason before asking the API', async () => {
    q('stock-loss')!.click();
    await settle();
    await pick('field-productId', 'ART-1 · Portable');
    type('field-quantity', '2');
    q('stock-movement-save')!.click();
    await settle();

    expect(facade.record).not.toHaveBeenCalled();
  });

  /**
   * A home is a proposal, so it fills the box and never overwrites a choice: a screen that replaces what a person
   * chose teaches them to distrust it (docs/SPEC.md row 101).
   */
  it('leaves the location alone once somebody has chosen one themselves', async () => {
    q('stock-receive')!.click();
    await settle();
    // What a mat-select does when an option is clicked: it sets the value AND marks the control touched by a person.
    form().get('locationId')!.setValue('l1');
    form().get('locationId')!.markAsDirty();
    await pick('field-productId', 'ART-1 · Portable');
    type('field-quantity', '3');
    q('stock-movement-save')!.click();
    await settle();

    expect(facade.record).toHaveBeenCalledWith('c1', {
      operation: 'receive',
      productId: 'p1',
      locationId: 'l1',
      quantity: '3',
    });
  });

  /**
   * A move's location is where the goods are NOW, which a home does not say; and proposing the home as a
   * destination would be refused whenever the goods are already there. ART-1 lives at l2 and the move still starts
   * at l1.
   */
  it('will not move goods until somewhere to put them has been chosen', async () => {
    // The destination starts empty on purpose: a default would be this screen choosing one nobody asked for, and
    // the only value it could guess is where the goods already are, which the API refuses.
    q('stock-move')!.click();
    await settle();
    await pick('field-productId', 'ART-1 · Portable');
    type('field-quantity', '4');
    q('stock-movement-save')!.click();
    await settle();

    expect(facade.record).not.toHaveBeenCalled();
    expect(q('field-error-toLocationId')).not.toBeNull();
  });

  // A row names its product, its place and the unit it is counted in as they are called today.
  it.each(['stock', 'product', 'stock_location', 'unit'])(
    'reads the stock again when a %s changes elsewhere',
    async (kind) => {
      facade.loadStock.mockClear();

      await announceSaved(kind, 'x1');

      expect(facade.loadStock).toHaveBeenCalledWith('c1', expect.objectContaining({ page: 1 }));
    },
  );

  it('offers an establishment opened or renamed elsewhere in its filter without a reload', async () => {
    facade.loadStockContext.mockClear();

    await announceSaved('establishment', 'e2');

    expect(facade.loadStockContext).toHaveBeenCalledWith('c1');
  });

  it('offers no movement to a reader', async () => {
    auth.hasPermission.mockReturnValue(false);
    fixture = TestBed.createComponent(StockPage);
    await settle();

    expect(q('stock-receive')).toBeNull();
    expect(q('stock-count')).toBeNull();
    expect(q('stock-move')).toBeNull();
    expect(q('row-action-count_here-p1:l1')).toBeNull();
    // Nor through an address, which a reader may follow from a link.
    await addressed('operation=count');
    expect(q('stock-movement-save')).toBeNull();
  });
});
