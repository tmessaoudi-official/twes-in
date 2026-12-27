// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { AuthFacade } from '../auth/auth-facade';
import { ProductScans } from '../products/scan/product-scans';
import type { ProductScan } from '../products/products-types';
import { ScanBus } from '../shared/scan/scan-bus';
import { MatDialog, MatDialogState } from '@angular/material/dialog';
import {
  effectToasts,
  failureToasts,
  provideQuietFeedback,
  type RecordedFeedback,
  successToasts,
} from '../shared/testing/feedback';
import { Feedback } from '../shared/feedback/feedback';
import { TextsParts } from '../shared/i18n/texts-part';
import { refusedByTheDemo } from '../shared/testing/said-answers';
import { InventoryRefused } from './inventory-api';
import { announceSaved } from '../shared/testing/live';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { InventoryFacade } from './inventory-facade';
import type {
  InventoryError,
  StockLevelRow,
  StockLocationRow,
  StockMovementRow,
  StockOptions,
} from './inventory-types';
import { StockMovementsPage } from './stock-movements-page';
import type { ListPickSource } from '../shared/list/list-types';
import { exportEntry } from '../shared/testing/list-export';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      form: { file: { kb: '{{count}} Ko' } },
      inventory: {
        movement_kinds: { out: 'Sortie' },
        sources: { delivery_note: 'Bon de livraison', loss: 'Perte' },
        loss: {
          reasons: { stolen: 'Volée', broken: 'Cassée' },
          files: { count: '{{count}} fichiers joints', open_of: 'Fichiers de la perte : {{name}}' },
        },
        movements: { of_lot: 'Mouvements du lot {{code}}.' },
      },
      import: {
        rejections: {
          invalid_price: 'Prix refusé : un montant à partir de 0.',
          file_empty: 'Ce fichier est vide\u00a0: choisissez-en un autre.',
          record_closed: 'Cette fiche est close.',
          receipt_cost_changed: 'Ce coût vient d’être corrigé.',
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
const delivered: StockMovementRow = {
  id: 'm1',
  productId: 'p1',
  productReference: 'ART-1',
  productName: 'Portable',
  unitCode: 'C62',
  unitDecimals: 0,
  locationId: 'l1',
  locationCode: '000',
  locationName: 'Siège',
  kind: 'out',
  quantity: '-3.000',
  sourceType: 'delivery_note',
  sourceId: 'n1',
  lotCode: 'L-2408',
  reason: null,
  note: null,
  recordedBy: null,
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
/** Recorded by someone who could not read costs: valued at the average until a cost reader enters its cost. */
const uncosted: StockMovementRow = {
  ...delivered,
  id: 'm2',
  kind: 'in',
  quantity: '10.000',
  sourceType: 'receipt',
  sourceId: null,
  lotCode: null,
  vendorId: 'v1',
  vendorName: 'Quincaillerie Ben Ali',
  supplierReference: 'BL-778',
  receivedOn: '2026-09-14',
  costToComplete: true,
};

/** Three broken, written off with the photo of what broke and one more file. */
const lost: StockMovementRow = {
  ...delivered,
  id: 'm3',
  quantity: '-3.000',
  sourceType: 'loss',
  sourceId: null,
  reason: 'broken',
  attachmentCount: 2,
};
const photo = {
  id: 'f1',
  name: 'carton.jpg',
  mime: 'image/jpeg',
  size: 2048,
  createdAt: '2026-10-09T10:00:00+00:00',
};

/** Typed ten times too high by Sami, put right once by Leila, still wrong. */
const wrongCost = {
  unitCost: '80.0000',
  typed: true,
  typedBy: 'Leila',
  corrections: [
    { unitCost: '800.0000', typedBy: 'Sami', replacedBy: 'Leila', at: '2026-09-16T09:00:00+00:00' },
  ],
};
const costed: StockMovementRow = { ...uncosted, costToComplete: false, costTyped: true };

describe('StockMovementsPage', () => {
  const texts = { open: vi.fn(() => Promise.resolve()) };
  const shown = signal<readonly StockMovementRow[]>([delivered]);
  const shownError = signal<InventoryError | null>(null);
  const readFailed = signal(false);
  const lossFileRefusal = signal<FieldRefusal | null>(null);
  const held: readonly StockLocationRow[] = [
    site,
    {
      ...site,
      id: 'l2',
      parentId: 'l1',
      kind: 'rack',
      code: 'R1',
      name: 'Rayon 1',
      isDefault: false,
    },
  ];
  const places = signal(held);
  const facade = {
    options: signal<StockOptions | null>(options).asReadonly(),
    levels: signal<readonly StockLevelRow[]>([]).asReadonly(),
    locations: places.asReadonly(),
    movements: shown.asReadonly(),
    movementsTotal: signal(1).asReadonly(),
    busy: signal(false).asReadonly(),
    error: shownError.asReadonly(),
    readFailed: readFailed.asReadonly(),
    readRefusedFilter: signal(false).asReadonly(),
    loadMovements: vi.fn(),
    pickProducts: vi.fn(),
    exportMovementsUrl: vi.fn(
      (companyId: string, _search: unknown, format: string) =>
        `/api/companies/${companyId}/exports/stock-movements.${format}`,
    ),
    reloadMovements: vi.fn(),
    loadLocations: vi.fn(),
    receiptCost: vi.fn(),
    receiptToComplete: vi.fn(),
    enterReceiptCost: vi.fn(),
    receiptCostHistory: vi.fn(),
    correctReceiptCost: vi.fn(),
    takeBackMovement: vi.fn(),
    leaveMovements: vi.fn(),
    lossFiles: vi.fn(),
    forgetFileRefusal: vi.fn(),
    fileRefusal: lossFileRefusal.asReadonly(),
    attachToLoss: vi.fn(),
    detachFromLoss: vi.fn(),
    restoreToLoss: vi.fn(),
    clearError: vi.fn(),
    lossFileUrl: vi.fn(
      (companyId: string, movementId: string, fileId: string) =>
        `/api/companies/${companyId}/stock-movements/${movementId}/attachments/${fileId}/content`,
    ),
  };
  const productScans = { named: vi.fn() };
  const readsCosts = signal(true);
  const writesStock = signal(true);
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: (permission: string) =>
      permission === 'product.cost.read'
        ? readsCosts()
        : permission === 'stock.write'
          ? writesStock()
          : true,
  };
  let fixture: ComponentFixture<StockMovementsPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(() => {
    shownError.set(null);
    readFailed.set(false);
    for (const call of [facade.loadMovements, facade.reloadMovements, facade.loadLocations]) {
      call.mockReset().mockResolvedValue(undefined);
    }
    facade.receiptCost.mockReset().mockResolvedValue({ mode: 'average' });
    facade.enterReceiptCost.mockReset().mockResolvedValue({ kept: undefined });
    facade.receiptCostHistory.mockReset().mockResolvedValue(wrongCost);
    facade.correctReceiptCost.mockReset().mockResolvedValue({ kept: undefined });
    facade.takeBackMovement.mockReset().mockResolvedValue(true);
    facade.lossFiles.mockReset().mockResolvedValue([photo]);
    facade.attachToLoss.mockReset().mockResolvedValue(true);
    facade.detachFromLoss.mockReset().mockResolvedValue(true);
    shown.set([delivered]);
    places.set(held);
    readsCosts.set(true);
    writesStock.set(true);
    TestBed.configureTestingModule({
      imports: [StockMovementsPage],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: TextsParts, useValue: texts },
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: InventoryFacade, useValue: facade },
        { provide: AuthFacade, useValue: auth },
        { provide: ProductScans, useValue: productScans },
        ...provideQuietFeedback(),
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(StockMovementsPage);
  });

  it("lists one product's movements by what moved, where, why and by how much", async () => {
    fixture.componentRef.setInput('productId', 'p1');
    await settle();

    expect(facade.loadMovements).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ productIds: ['p1'] }),
    );
    const row = q('stock-movement-m1')?.textContent ?? '';
    expect(row).toContain('ART-1 — Portable');
    expect(row).toContain('000 — Siège');
    // The kind is said by the quantity's sign and the source: it is shown on request.
    expect(row).not.toContain('Sortie');
    expect(row).toContain('Bon de livraison');
    expect(row).toMatch(/[-−]3(?![,.\d])/);
    expect(q('stock-movements-all')?.getAttribute('href')).toBe('/stock/movements');
  });

  // Row 197: the « Filtres » panel picks products through the API and locations from the ones the page holds, each
  // named by its path, since picking one lists what moved under it too.
  it('finds products through the API and locations among the company’s own, named by their path', async () => {
    await settle();
    facade.pickProducts.mockResolvedValue([
      {
        id: 'p1',
        reference: 'ART-1',
        name: 'Portable',
        unitCode: 'C62',
        unitDecimals: 0,
        homeLocationId: null,
        tracking: 'none',
      },
    ]);
    const sources = (
      fixture.componentInstance as unknown as { pickSources: Record<string, ListPickSource> }
    ).pickSources;

    expect(await sources['product'].search('port')).toEqual([
      { id: 'p1', code: 'ART-1', name: 'Portable' },
    ]);
    expect(facade.pickProducts).toHaveBeenCalledWith('c1', { words: 'port' });
    expect(await sources['location'].search('rayon')).toEqual([
      { id: 'l2', code: '', name: '000 › R1 — Rayon 1' },
    ]);
    expect(
      sources['location'].held!()
        .filter((each) => each.id === 'l1')
        .map((each) => each.name),
    ).toEqual(['000 — Siège']);
  });

  it("reads the company's latest movements when no product is named, and again when one is", async () => {
    await settle();
    // The list asks first, and the page it asks for is what the API is sent — never the whole history.
    expect(facade.loadMovements).toHaveBeenLastCalledWith('c1', {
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
      order: { key: 'movedAt', direction: 'desc' },
    });
    expect(q('stock-movements-all')).toBeNull();

    fixture.componentRef.setInput('productId', 'p1');
    await settle();
    expect(facade.loadMovements).toHaveBeenLastCalledWith(
      'c1',
      expect.objectContaining({ productIds: ['p1'], page: 1 }),
    );
  });

  // docs/SPEC.md § 7, audit 2026-10-06 C challenge 9.
  it('says a receipt’s cost is to complete and lets a cost reader enter it, with only what the company leaves open', async () => {
    shown.set([uncosted]);
    await settle();
    expect(q('movement-cost-to-complete')).not.toBeNull();

    q('row-action-enter-cost-m2')!.click();
    await settle();
    expect(facade.receiptCost).toHaveBeenCalledWith('c1', 'p1', '1', '0');
    expect(
      document.body.querySelector('[data-testid="receipt-cost-product"]')?.textContent,
    ).toContain('ART-1 — Portable');
    // The dialog says which receipt it is for: how much, when, where, from whom.
    const said = (id: string) =>
      document.body.querySelector(`[data-testid="receipt-cost-${id}"]`)?.textContent ?? '';
    expect(said('quantity')).toContain('10');
    expect(said('at')).toContain('15/09/2026');
    expect(said('location')).toContain('Siège');
    expect(said('vendor')).toContain('Quincaillerie Ben Ali');
    expect(said('vendor')).toContain('BL-778');
    expect(said('received')).toContain('14/09/2026');
    expect(document.body.querySelector('[data-testid="field-applyCost"]')).toBeNull();
    const cost = document.body.querySelector<HTMLInputElement>('[data-testid="field-unitCost"]')!;
    // Once the dialog has opened and taken the cursor itself.
    await settle();
    (document.activeElement as HTMLElement | null)?.blur();
    document.body.querySelector<HTMLElement>('[data-testid="receipt-cost-enter"]')!.click();
    await settle();
    expect(facade.enterReceiptCost).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(cost);
    cost.value = '1200,5';
    cost.dispatchEvent(new Event('input'));
    document.body.querySelector<HTMLElement>('[data-testid="receipt-cost-enter"]')!.click();
    await settle();
    // The dialog closes on what was kept, then the page says it.
    await settle();
    await settle();

    expect(facade.enterReceiptCost).toHaveBeenCalledWith('c1', 'm2', '1200.5', null);
    // Said once the dialog closed on what was kept.
    expect(effectToasts()).toEqual(['inventory.receipt_cost.entered:corrigeable']);
  });

  /** Asks « Corriger le coût » of the receipt, from its row's own menu. */
  async function askCorrection(): Promise<void> {
    q('row-more-m2')?.click();
    await settle();
    document.body
      .querySelector<HTMLElement>('.cdk-overlay-container [data-testid="row-menu-correct-cost-m2"]')
      ?.click();
    await settle();
    await settle();
  }
  const dialogPart = <T extends HTMLElement>(id: string): T | null =>
    document.body.querySelector<T>(`[data-testid="${id}"]`);

  it('puts a receipt’s cost right from the one it has, showing who typed it and those it replaced', async () => {
    shown.set([costed]);
    await settle();
    await askCorrection();

    expect(texts.open).toHaveBeenCalledWith('receipt-cost');
    expect(facade.receiptCostHistory).toHaveBeenCalledWith('c1', 'm2');
    expect(dialogPart('receipt-cost-title')?.textContent).toContain('receipt_cost_fix.title');
    expect(dialogPart('receipt-cost-current')?.textContent).toContain('80');
    expect(dialogPart('receipt-cost-current')?.textContent).toContain('Leila');
    expect(dialogPart('receipt-cost-replaced')?.textContent).toContain('800');
    expect(dialogPart('receipt-cost-replaced')?.textContent).toContain('Sami');
    expect(dialogPart('receipt-cost-replaced')?.textContent).toContain('16/09/2026');
    const cost = dialogPart<HTMLInputElement>('field-unitCost')!;
    expect(cost.value).toBe('80');
    cost.value = '8,5';
    cost.dispatchEvent(new Event('input'));
    dialogPart('receipt-cost-enter')!.click();
    await settle();
    // The dialog closes on what was kept, then the page says it.
    await settle();
    await settle();

    expect(facade.correctReceiptCost).toHaveBeenCalledWith('c1', 'm2', '8.5', '80.0000', null);
    expect(facade.enterReceiptCost).not.toHaveBeenCalled();
    expect(effectToasts()).toEqual(['receipt_cost_fix.fixed:corrigeable']);
  });

  it('says a receipt’s cost nobody typed was the average, and one with none has none', async () => {
    facade.receiptCostHistory.mockResolvedValue({
      unitCost: null,
      typed: false,
      typedBy: null,
      corrections: [],
    });
    shown.set([costed]);
    await settle();
    await askCorrection();

    expect(dialogPart('receipt-cost-current')?.textContent).toContain('receipt_cost_fix.none');
    expect(dialogPart('receipt-cost-replaced')).toBeNull();
    const cost = dialogPart<HTMLInputElement>('field-unitCost')!;
    expect(cost.value).toBe('');
    cost.value = '7';
    cost.dispatchEvent(new Event('input'));
    dialogPart('receipt-cost-enter')!.click();
    await settle();
    expect(facade.correctReceiptCost).toHaveBeenCalledWith('c1', 'm2', '7', null, null);
  });

  it('asks no correction while the cost it would replace cannot be read, and says why', async () => {
    facade.receiptCostHistory.mockResolvedValue({ failure: 'network' });
    shown.set([costed]);
    await settle();
    await askCorrection();

    expect(TestBed.inject(MatDialog).openDialogs).toHaveLength(0);
    expect(failureToasts()).toHaveLength(1);
  });

  it('keeps the correction asked when somebody put the cost right meanwhile, saying it', async () => {
    facade.correctReceiptCost.mockResolvedValue({
      refused: [{ field: '', reason: 'receipt_cost_changed', params: {} }],
    });
    shown.set([costed]);
    await settle();
    await askCorrection();
    const cost = dialogPart<HTMLInputElement>('field-unitCost')!;
    cost.value = '8';
    cost.dispatchEvent(new Event('input'));
    dialogPart('receipt-cost-enter')!.click();
    await settle();

    expect(dialogPart('receipt-cost-refused')?.textContent).toContain(
      'Ce coût vient d’être corrigé.',
    );
    expect(effectToasts()).toEqual([]);
  });

  it('offers no correction of a receipt taken back, still waiting for its cost, or to who may not read costs', async () => {
    const offered = async (row: StockMovementRow): Promise<boolean> => {
      shown.set([row]);
      await settle();
      q('row-more-m2')?.click();
      await settle();
      const found = document.body.querySelector('[data-testid="row-menu-correct-cost-m2"]');
      document.body.querySelector<HTMLElement>('.cdk-overlay-backdrop')?.click();
      await settle();
      return found !== null;
    };

    expect(await offered(costed)).toBe(true);
    expect(await offered({ ...costed, reversedById: 'm9' })).toBe(false);
    expect(await offered(uncosted)).toBe(false);
    expect(await offered({ ...costed, sourceType: 'credit_note' })).toBe(false);
    readsCosts.set(false);
    expect(await offered(costed)).toBe(false);
  });

  it('asks a receipt’s cost once for two presses made while what the company leaves open is read', async () => {
    let answer: (value: unknown) => void = () => undefined;
    facade.receiptCost.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    shown.set([uncosted]);
    await settle();

    q('row-action-enter-cost-m2')!.click();
    q('row-action-enter-cost-m2')!.click();
    answer({ mode: 'average' });
    await settle();

    expect(facade.receiptCost).toHaveBeenCalledTimes(1);
    expect(TestBed.inject(MatDialog).openDialogs).toHaveLength(1);

    document.body.querySelector<HTMLElement>('[data-testid="receipt-cost-keep"]')!.click();
    await settle();
    q('row-action-enter-cost-m2')!.click();
    await settle();
    expect(facade.receiptCost).toHaveBeenCalledTimes(2);
  });

  it('says what the company leaves open could not be read, and reads it again keeping the cost typed', async () => {
    facade.receiptCost
      .mockResolvedValueOnce({ failure: { unknown: 'quota_spent' } })
      .mockResolvedValue({ mode: 'suggest' });
    shown.set([uncosted]);
    await settle();
    q('row-action-enter-cost-m2')!.click();
    await settle();
    const inDialog = <T extends HTMLElement>(id: string): T | null =>
      document.body.querySelector<T>(`[data-testid="${id}"]`);
    expect(inDialog('receipt-cost-unread')?.textContent).toContain('cost_choice.unread');
    expect(inDialog('receipt-cost-unread')?.textContent).toContain('feedback.unknown_refusal');
    expect(inDialog('field-applyCost')).toBeNull();
    const cost = inDialog<HTMLInputElement>('field-unitCost')!;
    cost.value = '12';
    cost.dispatchEvent(new Event('input'));

    inDialog('receipt-cost-retry')!.click();
    await settle();
    await settle();
    await settle();
    expect(facade.receiptCost).toHaveBeenCalledTimes(2);
    expect(TestBed.inject(MatDialog).openDialogs).toHaveLength(1);
    expect(inDialog('receipt-cost-unread')).toBeNull();
    expect(inDialog('field-applyCost')).not.toBeNull();
    expect(inDialog<HTMLInputElement>('field-unitCost')!.value).toBe('12');
    expect(facade.enterReceiptCost).not.toHaveBeenCalled();
  });

  it('keeps the cost asked when the API refuses it, saying why under the cost', async () => {
    facade.enterReceiptCost.mockResolvedValue({
      refused: [{ field: 'unitCost', reason: 'invalid_price', params: {} }],
    });
    shown.set([uncosted]);
    await settle();
    q('row-action-enter-cost-m2')!.click();
    await settle();
    const cost = document.body.querySelector<HTMLInputElement>('[data-testid="field-unitCost"]')!;
    cost.value = '12';
    cost.dispatchEvent(new Event('input'));
    document.body.querySelector<HTMLElement>('[data-testid="receipt-cost-enter"]')!.click();
    await settle();

    expect(facade.enterReceiptCost).toHaveBeenCalled();
    // Still open, not merely closing: what was typed stays to be put right.
    expect(TestBed.inject(MatDialog).openDialogs.map((ref) => ref.getState())).toEqual([
      MatDialogState.OPEN,
    ]);
    expect(
      document.body.querySelector('[data-testid="field-error-unitCost"]')?.textContent,
    ).toContain('Prix refusé : un montant à partir de 0.');
    expect(effectToasts()).toEqual([]);
  });

  it('asks the cost of the receipt « À surveiller » sent a cost reader here for, with the choice a suggesting company leaves', async () => {
    facade.receiptCost.mockResolvedValue({ mode: 'suggest' });
    facade.receiptToComplete.mockResolvedValue(uncosted);
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    fixture.componentRef.setInput('productId', 'p1');
    fixture.componentRef.setInput('costOf', 'm2');
    await settle();
    // The receipt is looked up before its cost is asked: one more answer to wait for.
    await settle();

    expect(facade.receiptToComplete).toHaveBeenCalledWith('c1', 'p1', 'm2');
    expect(document.body.querySelector('[data-testid="receipt-cost-title"]')).not.toBeNull();
    expect(
      document.body.querySelector('[data-testid="receipt-cost-product"]')?.textContent,
    ).toContain('ART-1 — Portable');
    expect(
      document.body.querySelector('[data-testid="receipt-cost-quantity"]')?.textContent,
    ).toContain('10');
    expect(document.body.querySelector('[data-testid="field-applyCost"]')).not.toBeNull();
    document.body.querySelector<HTMLElement>('[data-testid="receipt-cost-keep"]')!.click();
    await settle();
    await settle();
    expect(navigate).toHaveBeenCalledWith([], {
      queryParams: { costOf: null },
      queryParamsHandling: 'merge',
    });
    expect(facade.enterReceiptCost).not.toHaveBeenCalled();
  });

  it('asks nothing when the receipt « À surveiller » named no longer waits for its cost', async () => {
    facade.receiptToComplete.mockResolvedValue(null);
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    fixture.componentRef.setInput('productId', 'p1');
    fixture.componentRef.setInput('costOf', 'm2');
    await settle();

    expect(document.body.querySelector('[data-testid="receipt-cost-title"]')).toBeNull();
    expect(navigate).toHaveBeenCalledWith([], {
      queryParams: { costOf: null },
      queryParamsHandling: 'merge',
    });
  });

  it('offers no cost to whoever may not read costs', async () => {
    readsCosts.set(false);
    shown.set([uncosted]);
    await settle();

    expect(q('movement-cost-to-complete')).not.toBeNull();
    expect(q('row-action-enter-cost-m2')).toBeNull();
  });

  it('asks no cost of whoever sees costs without changing the stock, from the row or from « À surveiller »', async () => {
    writesStock.set(false);
    shown.set([uncosted]);
    await settle();
    expect(q('row-action-enter-cost-m2')).toBeNull();

    facade.receiptToComplete.mockResolvedValue(uncosted);
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    fixture.componentRef.setInput('productId', 'p1');
    fixture.componentRef.setInput('costOf', 'm2');
    await settle();
    await settle();
    expect(document.body.querySelector('[data-testid="receipt-cost-title"]')).toBeNull();
    expect(navigate).toHaveBeenCalledWith([], {
      queryParams: { costOf: null },
      queryParamsHandling: 'merge',
    });
  });

  // A sale without stock is marked on its row, filtered or not, and leads to the count that settles it.
  it('marks a sale without stock on its row and offers the place’s count sheet to a stock writer', async () => {
    shown.set([{ ...delivered, withoutStock: true }, uncosted]);
    await settle();

    expect(
      q('stock-movement-m1')?.querySelector('[data-testid="movement-without-stock"]'),
    ).not.toBeNull();
    expect(
      q('stock-movement-m2')?.querySelector('[data-testid="movement-without-stock"]'),
    ).toBeNull();
    const entry = async (testId: string): Promise<string | null | undefined> => {
      const standing = q(testId.replace('row-menu-', 'row-action-'));
      if (standing !== null) return standing.getAttribute('href');
      q('row-more-m1')?.click();
      await settle();
      return document.body
        .querySelector(`.cdk-overlay-container [data-testid="${testId}"]`)
        ?.getAttribute('href');
    };
    expect(await entry('row-menu-count-without-stock-m1')).toBe(
      '/stock/locations/l1?product=p1&lot=L-2408',
    );
  });

  it('takes back a movement recorded by mistake once asked, and says it as corrigeable', async () => {
    const mistaken: StockMovementRow = { ...uncosted, costToComplete: false, reversible: true };
    shown.set([mistaken, delivered]);
    await settle();
    const ask = async (): Promise<void> => {
      q('row-more-m2')?.click();
      await settle();
      document.body
        .querySelector<HTMLElement>('.cdk-overlay-container [data-testid="row-menu-take-back-m2"]')
        ?.click();
      await settle();
    };

    // A delivery's movement is the document's: it is corrected from the document, never here.
    q('row-more-m1')?.click();
    await settle();
    expect(
      document.body.querySelector('.cdk-overlay-container [data-testid="row-menu-take-back-m1"]'),
    ).toBeNull();
    document.body.querySelector<HTMLElement>('.cdk-overlay-backdrop')?.click();
    await settle();

    await ask();
    const keep = document.querySelectorAll<HTMLElement>('[data-testid="confirm-keep"]');
    keep[keep.length - 1]?.click();
    await settle();
    expect(facade.takeBackMovement).not.toHaveBeenCalled();

    await ask();
    const run = document.querySelectorAll<HTMLElement>('[data-testid="confirm-run"]');
    run[run.length - 1]?.click();
    await settle();
    expect(facade.takeBackMovement).toHaveBeenCalledWith('c1', 'm2');
    expect(effectToasts()).toEqual(['inventory.movements.taken_back:corrigeable']);

    // A refusal is announced where the person is, the row may be far below the page's own line.
    facade.takeBackMovement.mockResolvedValueOnce('counted_since');
    await ask();
    const again = document.querySelectorAll<HTMLElement>('[data-testid="confirm-run"]');
    again[again.length - 1]?.click();
    await settle();
    expect(failureToasts()).toEqual(['inventory.errors.counted_since']);
    expect(effectToasts()).toEqual(['inventory.movements.taken_back:corrigeable']);
  });

  it('marks a movement taken back and the one taking it back, and offers neither again', async () => {
    shown.set([
      { ...uncosted, costToComplete: false, reversedById: 'm9' },
      {
        ...uncosted,
        id: 'm9',
        costToComplete: false,
        sourceType: 'reversal',
        reversesMovementId: 'm2',
      },
    ]);
    await settle();

    expect(
      q('stock-movement-m2')?.querySelector('[data-testid="movement-taken-back"]'),
    ).not.toBeNull();
    expect(
      q('stock-movement-m9')?.querySelector('[data-testid="movement-takes-back"]'),
    ).not.toBeNull();
    expect(q('row-action-take-back-m2')).toBeNull();
    expect(q('row-action-take-back-m9')).toBeNull();
  });

  it('offers no take-back to whoever may not change the stock', async () => {
    writesStock.set(false);
    shown.set([{ ...uncosted, costToComplete: false, reversible: true }]);
    await settle();

    q('row-more-m2')?.click();
    await settle();
    expect(
      document.body.querySelector('.cdk-overlay-container [data-testid="row-menu-take-back-m2"]'),
    ).toBeNull();
  });

  it('offers no count to whoever may not change the stock, and still marks the sale', async () => {
    writesStock.set(false);
    shown.set([{ ...delivered, withoutStock: true }]);
    await settle();

    expect(q('movement-without-stock')).not.toBeNull();
    expect(q('row-action-count-without-stock-m1')).toBeNull();
    // Nor folded in the row's « ⋮ », where a writer finds it.
    q('row-more-m1')?.click();
    await settle();
    expect(
      document.body.querySelector(
        '.cdk-overlay-container [data-testid="row-menu-count-without-stock-m1"]',
      ),
    ).toBeNull();
  });

  it('offers what the list shows as a CSV or an Excel file', async () => {
    await settle();

    expect(
      exportEntry(fixture, 'stock-movements-export', 'csv')?.getAttribute('data-address'),
    ).toBe('/api/companies/c1/exports/stock-movements.csv');
    expect(
      exportEntry(fixture, 'stock-movements-export', 'xlsx')?.getAttribute('data-address'),
    ).toBe('/api/companies/c1/exports/stock-movements.xlsx');
  });

  it('says why a loss left, and what was written beside it', async () => {
    shown.set([{ ...delivered, sourceType: 'loss', reason: 'stolen', note: 'Vitrine forcée' }]);
    await settle();

    const row = q('stock-movement-m1')?.textContent ?? '';
    expect(row).toContain('Perte');
    expect(q('movement-reason')?.textContent).toContain('Volée');
    expect(q('movement-note')?.textContent).toContain('Vitrine forcée');

    shown.set([delivered]);
    await settle();
    expect(q('movement-reason')).toBeNull();
  });

  // Row 74 (b): a loss keeps the photo of what broke, or the complaint filed for a theft.
  it('says how many files a loss keeps, and opens them from the loss alone', async () => {
    shown.set([lost, delivered]);
    await settle();

    expect(q('movement-files')?.textContent).toContain('2 fichiers joints');
    expect(q('row-action-loss-files-m1')).toBeNull();
    q('row-action-loss-files-m3')!.click();
    await settle();

    expect(facade.lossFiles).toHaveBeenCalledWith('c1', 'm3', expect.any(Function));
    const link = document.body.querySelector<HTMLAnchorElement>(
      '[data-testid="loss-file-open-carton.jpg"]',
    );
    expect(link?.getAttribute('href')).toBe(
      '/api/companies/c1/stock-movements/m3/attachments/f1/content',
    );
    expect(link?.closest('li')?.textContent).toMatch(/\d Ko ·/);
    expect(
      document.body.querySelector('[data-testid="loss-files-product"]')?.textContent,
    ).toContain('ART-1 — Portable');
  });

  it('says the files of a loss could not be read, and reads them again only after a read failed', async () => {
    shown.set([lost]);
    await settle();
    q('row-action-loss-files-m3')!.click();
    await settle();
    const inDialog = (testId: string): HTMLElement | null =>
      document.body.querySelector<HTMLElement>(`[data-testid="${testId}"]`);

    shownError.set('network');
    await settle();
    expect(inDialog('loss-files-error')).not.toBeNull();
    expect(inDialog('loss-files-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    const before = facade.lossFiles.mock.calls.length;
    const forgotten = facade.forgetFileRefusal.mock.calls.length;
    expect(forgotten).toBeGreaterThan(0);
    inDialog('loss-files-retry')!.click();
    await settle();

    expect(facade.lossFiles).toHaveBeenCalledTimes(before + 1);
    // What was refused of a file is forgotten as the dialog opens, never as it reads again.
    expect(facade.forgetFileRefusal).toHaveBeenCalledTimes(forgotten);
    inDialog('loss-files-close')!.click();
    await settle();
  });

  it.each([
    [
      'its button',
      () => document.querySelector<HTMLElement>('[data-testid="loss-files-close"]')!.click(),
    ],
    [
      'Escape',
      () =>
        document
          .querySelector('[data-testid="loss-files-close"]')!
          .dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, bubbles: true }),
          ),
    ],
  ])(
    'leaves nothing of what its files were refused on the page, closed by %s',
    async (_, close) => {
      shown.set([lost]);
      await settle();
      q('row-action-loss-files-m3')!.click();
      await settle();
      facade.clearError.mockClear();

      close();
      await settle();

      expect(document.querySelector('[data-testid="loss-files-close"]')).toBeNull();
      expect(facade.clearError).toHaveBeenCalledOnce();
    },
  );

  it("says what the API refused of a loss's file where its files are chosen", async () => {
    shown.set([lost]);
    lossFileRefusal.set({ field: 'file', reason: 'file_empty', params: {} });
    await settle();
    q('row-action-loss-files-m3')!.click();
    await settle();

    expect(
      document.body.querySelector('[data-testid="file-drop-refused"]')?.textContent?.trim(),
    ).toBe('Ce fichier est vide\u00a0: choisissez-en un autre.');
    lossFileRefusal.set(null);
  });

  it('lets a stock writer add a file to a loss and take one off, and a reader only open them', async () => {
    shown.set([lost]);
    await settle();
    q('row-action-loss-files-m3')!.click();
    await settle();

    const file = new File(['%PDF-1.4'], 'plainte.pdf', { type: 'application/pdf' });
    const drop = document.body.querySelector<HTMLInputElement>('[data-testid="loss-files-add"]')!;
    Object.defineProperty(drop, 'files', { value: { item: () => file, length: 1 } });
    drop.dispatchEvent(new Event('change'));
    await settle();
    expect(facade.attachToLoss).toHaveBeenCalledWith('c1', 'm3', file);
    expect(facade.lossFiles).toHaveBeenCalledTimes(2);

    document.body
      .querySelector<HTMLElement>('[data-testid="loss-file-remove-carton.jpg"]')!
      .click();
    await settle();
    expect(facade.detachFromLoss).toHaveBeenCalledWith('c1', 'm3', 'f1');
    document.body.querySelector<HTMLElement>('[data-testid="loss-files-close"]')!.click();
    await settle();

    writesStock.set(false);
    q('row-action-loss-files-m3')!.click();
    await settle();
    expect(document.body.querySelector('[data-testid="loss-file-open-carton.jpg"]')).not.toBeNull();
    expect(document.body.querySelector('[data-testid="loss-files-add"]')).toBeNull();
    expect(document.body.querySelector('[data-testid="loss-file-remove-carton.jpg"]')).toBeNull();
  });

  it('says why a file taken off a loss could not go back, in the reason the API named, and once', async () => {
    shown.set([lost]);
    await settle();
    q('row-action-loss-files-m3')!.click();
    await settle();
    document.body
      .querySelector<HTMLElement>('[data-testid="loss-file-remove-carton.jpg"]')!
      .click();
    await vi.waitFor(() => expect(effectToasts()).toEqual(['records.file_removed:annulable']));
    const putBack = (TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)?.action;

    const closed = { field: '', reason: 'record_closed', params: {} };
    facade.restoreToLoss.mockResolvedValue(new InventoryRefused('invalid', null, [closed]));
    putBack?.run();
    await vi.waitFor(() => expect(failureToasts()).toEqual(['import.rejections.record_closed']));

    facade.restoreToLoss.mockResolvedValue(refusedByTheDemo(new InventoryRefused('not_found')));
    putBack?.run();
    await settle();
    expect(failureToasts()).toHaveLength(1);
    document.body.querySelector<HTMLElement>('[data-testid="loss-files-close"]')!.click();
    await settle();
  });

  it('puts a file back once its dialog is closed without reading its files for a dialog nobody has open', async () => {
    shown.set([lost]);
    await settle();
    q('row-action-loss-files-m3')!.click();
    await settle();
    document.body
      .querySelector<HTMLElement>('[data-testid="loss-file-remove-carton.jpg"]')!
      .click();
    await vi.waitFor(() => expect(effectToasts()).toEqual(['records.file_removed:annulable']));
    const putBack = (TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)?.action;
    await settle();
    document.body.querySelector<HTMLElement>('[data-testid="loss-files-close"]')!.click();
    await vi.waitFor(() =>
      expect(document.body.querySelector('[data-testid="loss-files-close"]')).toBeNull(),
    );

    const read = facade.lossFiles.mock.calls.length;
    facade.restoreToLoss.mockResolvedValue(null);
    putBack?.run();
    await vi.waitFor(() => expect(successToasts()).toContain('inventory.loss.files.restored'));
    await settle();
    expect(facade.lossFiles).toHaveBeenCalledTimes(read);

    // Refused, it is still said.
    facade.restoreToLoss.mockResolvedValue(new InventoryRefused('files_full'));
    putBack?.run();
    await vi.waitFor(() => expect(failureToasts()).toEqual(['inventory.errors.files_full']));
  });

  it('tells a read of the files still on its way that their dialog is closed', async () => {
    shown.set([lost]);
    await settle();
    q('row-action-loss-files-m3')!.click();
    await settle();
    const open = facade.lossFiles.mock.lastCall?.[2] as (() => boolean) | undefined;
    expect(open?.()).toBe(true);
    document.body.querySelector<HTMLElement>('[data-testid="loss-files-close"]')!.click();
    await vi.waitFor(() => expect(open?.()).toBe(false));
  });

  it('leaves its movements with the page, so nothing reads them again for another one', async () => {
    await settle();
    expect(facade.leaveMovements).not.toHaveBeenCalled();
    fixture.destroy();
    expect(facade.leaveMovements).toHaveBeenCalledOnce();
  });

  it('names the lot a row moved once its column is asked for', async () => {
    await settle();
    expect(q('stock-movement-m1')?.textContent).not.toContain('L-2408');

    q('list-columns')!.click();
    await settle();
    document.body
      .querySelector<HTMLInputElement>('[data-testid="list-column-toggle-lot"]')!
      .click();
    await settle();

    expect(q('stock-movement-m1')?.textContent).toContain('L-2408');
  });

  it('narrows to the lot or serial number the address names, says so, and offers the whole history back (row 63 slice 10)', async () => {
    fixture.componentRef.setInput('lot', 'L-2408');
    await settle();

    expect(facade.loadMovements).toHaveBeenLastCalledWith(
      'c1',
      expect.objectContaining({ lot: 'L-2408', productIds: [] }),
    );
    expect(q('stock-movements-of-lot')?.textContent).toContain('Mouvements du lot L-2408.');
    expect(q('stock-movements-all')?.getAttribute('href')).toBe('/stock/movements');
  });

  it('opens the movements of a lot typed into the search, trimmed', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await settle();

    const field = q('stock-movements-lot-search') as HTMLInputElement;
    field.value = '  L-2408 ';
    field.dispatchEvent(new Event('input'));
    field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));

    expect(navigate).toHaveBeenCalledWith(['/stock/movements'], { queryParams: { lot: 'L-2408' } });
  });

  it('opens the movements of the lot or serial number a scanned label carries, and leaves any other code to the card', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await settle();
    const scan = (lot: string | null, serial: string | null): ProductScan =>
      ({
        productId: 'p1',
        name: 'Peinture',
        isActive: true,
        lot,
        serial,
        useBy: null,
      }) as ProductScan;

    productScans.named.mockResolvedValueOnce(scan(null, 'SN-0001'));
    const outcome = await TestBed.inject(ScanBus).receive('(01)06194000123456(21)SN-0001', 'wedge');
    expect(navigate).toHaveBeenCalledWith(['/stock/movements'], {
      queryParams: { lot: 'SN-0001' },
    });
    expect(outcome.kind).toBe('done');

    productScans.named.mockResolvedValueOnce(scan(null, null));
    expect((await TestBed.inject(ScanBus).receive('6194000123456', 'wedge')).kind).toBe(
      'unclaimed',
    );
  });

  // A movement names its product, its place and its vendor as they are called today.
  it.each(['stock', 'product', 'vendor', 'stock_location'])(
    'reads the movements again when %s changes elsewhere',
    async (kind) => {
      await settle();
      facade.reloadMovements.mockClear();

      await announceSaved(kind, 'x1');

      expect(facade.reloadMovements).toHaveBeenCalledWith('c1');
    },
  );

  it('names a place by its new name once it is renamed elsewhere', async () => {
    await settle();
    expect(q('stock-movement-m1')?.textContent).toContain('000 — Siège');
    // The row names its place by the path the locations make, so those are read again as well.
    facade.loadLocations.mockImplementation(async () =>
      places.set([{ ...site, name: 'Dépôt central' }]),
    );

    await announceSaved('stock_location', 'l1');
    await settle();

    expect(q('stock-movement-m1')?.textContent).toContain('000 — Dépôt central');
  });

  it('sits among the stock screens', async () => {
    await settle();

    expect(q('stock-tab')?.getAttribute('href')).toBe('/stock');
  });
});
