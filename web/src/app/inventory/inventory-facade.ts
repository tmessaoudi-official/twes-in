// SPDX-License-Identifier: AGPL-3.0-or-later

import { type FormAnswer, LatestRequest, requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { computed, inject, Injectable } from '@angular/core';
import { InventoryApi, InventoryRefused } from './inventory-api';
import type { PickAsked } from '../shared/form/pick-api';
import type { ExportFormat } from '../shared/list/export-address';
import type {
  CostBasis,
  CountContext,
  InventoryError,
  LocationContents,
  StockDrawingRow,
  StockFloorInput,
  StockFloorRow,
  StockLevelRow,
  StockLocationInput,
  StockLotRow,
  StockLocationRow,
  StockMovementInput,
  StockMovementRow,
  StockMovementSearch,
  StockLossFile,
  StockOptions,
  StockProductOption,
  StockVendorOption,
  StockCountInput,
  StockReceiptInput,
  ReceiptCostHistory,
  ReceiptCostView,
  StockRepeatInput,
  StockStructureRow,
  StockOnHand,
  StockSearch,
  StockValuation,
  MapSearch,
  StockPlanSaved,
  StockMoveFailureRow,
} from './inventory-types';
import type { PlanStep } from './stock-plan-draft';
import { sessionSignal } from '../shared/session/session-data';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { NotRead, ReadFailure, UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import { refusedFor, saidAlready } from '../shared/errors/said-already';

/** The stock of the company being worked in: what is on hand, how it moved, where it is kept, and the forms' options. */
@Injectable({ providedIn: 'root' })
export class InventoryFacade {
  private readonly api = inject(InventoryApi);
  private readonly optionsSignal = sessionSignal<StockOptions | null>(null);
  private readonly levelsSignal = sessionSignal<readonly StockLevelRow[]>([]);
  private readonly totalSignal = sessionSignal(0);
  private readonly pageRequests = new LatestRequest();
  /** What the list last asked for, so recording a movement reads that same page again. */
  private search: StockSearch | null = null;
  private readonly locationsSignal = sessionSignal<readonly StockLocationRow[]>([]);
  private readonly movementsSignal = sessionSignal<readonly StockMovementRow[]>([]);
  private readonly movementsTotalSignal = sessionSignal(0);
  private readonly valuationSignal = sessionSignal<StockValuation | null>(null);
  private readonly movementsRequests = new LatestRequest();
  /** What the movements list last asked for, so a movement arriving elsewhere reads that same page again. */
  private movementsSearch: StockMovementSearch | null = null;
  private readonly floorsSignal = sessionSignal<readonly StockFloorRow[]>([]);
  private readonly floorsReadSignal = sessionSignal(false);
  private readonly locationsReadSignal = sessionSignal(false);
  /** The floor whose rectangles were read, and the one whose building was: null from the moment another is opened. */
  private readonly drawnReadSignal = sessionSignal<string | null>(null);
  private readonly builtReadSignal = sessionSignal<string | null>(null);
  private readonly drawingsSignal = sessionSignal<readonly StockDrawingRow[]>([]);
  /** The floor whose rectangles are held: another floor's, and what its shelves hold, leave the screen with it. */
  private readonly drawnFloor = new OpenSubject(() => {
    this.drawingsSignal.set([]);
    this.drawnReadSignal.set(null);
    this.holdingsSignal.set(new Map());
  });
  private readonly optionReads = new LatestRequest();
  private readonly locationReads = new LatestRequest();
  private readonly floorReads = new LatestRequest();
  private readonly valuations = new LatestRequest();
  private readonly holdingsSignal = sessionSignal<ReadonlyMap<string, number>>(new Map());
  private readonly holdingsRequests = new LatestRequest();
  /** Which floor's rectangles are in hand, so a live change reads that same floor again. */
  private drawingsFloorId: string | null = null;
  private readonly structuresSignal = sessionSignal<readonly StockStructureRow[]>([]);
  private readonly fileRefusalSignal = sessionSignal<FieldRefusal | null>(null);
  private readonly builtFloor = new OpenSubject(() => {
    this.structuresSignal.set([]);
    this.builtReadSignal.set(null);
  });
  /** Which floor's building is in hand, so a live change reads that same floor again. */
  private structuresFloorId: string | null = null;
  private readonly contentsSignal = sessionSignal<LocationContents | null>(null);
  private readonly contentsFailedSignal = sessionSignal<{
    readonly locationId: string;
    readonly failure: ReadFailure;
  } | null>(null);
  private readonly contentsRequests = new LatestRequest();
  /** The place and words last asked for, so a movement arriving elsewhere reads those again, answered yet or not. */
  private contentsAsked: { readonly locationId: string; readonly q: string } | null = null;
  private readonly whereaboutsSignal = sessionSignal<MapSearch | null>(null);
  private readonly whereaboutsRequests = new LatestRequest();
  private readonly state = requestState(codeOf);
  private readonly refusedEntrySignal = sessionSignal<string | null>(null);

  readonly options = this.optionsSignal.asReadonly();
  readonly levels = this.levelsSignal.asReadonly();
  /** How many rows the last search found in all, the page shown being one part of them. */
  readonly total = this.totalSignal.asReadonly();
  readonly locations = this.locationsSignal.asReadonly();
  readonly movements = this.movementsSignal.asReadonly();
  /** How many movements the last search found in all, the page shown being one part of them. */
  readonly movementsTotal = this.movementsTotalSignal.asReadonly();
  /** What the stock is worth; null until read. */
  readonly valuation = this.valuationSignal.asReadonly();
  readonly floors = this.floorsSignal.asReadonly();
  /** Whether the floors were read at all: « none » is said of what was read, not of a read on its way or that failed. */
  readonly floorsRead = this.floorsReadSignal.asReadonly();
  /**
   * The floor whose plan is known whole, its rectangles, its building and the places they are drawn for; null while any
   * of them is not. What is drawn is empty until then, which is not a bare floor.
   */
  readonly planRead = computed(() =>
    this.locationsReadSignal() && this.drawnReadSignal() === this.builtReadSignal()
      ? this.drawnReadSignal()
      : null,
  );
  /** What is drawn on the floor being looked at, never on all of them at once. */
  readonly drawings = this.drawingsSignal.asReadonly();
  /** The building on that same floor: its own layer, because nothing on it holds goods. */
  readonly structures = this.structuresSignal.asReadonly();
  /** What the place chosen on the map holds and what has its home there; null while nothing is chosen. */
  readonly contents = this.contentsSignal.asReadonly();
  /** The place whose contents could not be read and why, for its panel to say; null once asked again. */
  readonly contentsFailed = this.contentsFailedSignal.asReadonly();
  /** How many products each drawn place of the floor in hand holds, by its location's id. */
  readonly holdings = this.holdingsSignal.asReadonly();
  /** Where the goods searched on the map are; null while nothing is searched. */
  readonly whereabouts = this.whereaboutsSignal.asReadonly();
  readonly busy = this.state.busy;
  /** What the API refused of the file last sent to a loss, for the zone that took it to say; null once one is kept. */
  readonly fileRefusal = this.fileRefusalSignal.asReadonly();
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  readonly readRefusedFilter = this.state.readRefusedFilter;
  /** The entry of the last floor step the API refused by name (`moves[2].x`), so the screen can show that shape. */
  readonly refusedEntry = this.refusedEntrySignal.asReadonly();
  /** Each field a location's save was refused on, for its form to say under that field. */
  readonly refusals = this.state.refusals;

  /** What the stock screen needs besides its page: what a movement may be recorded against. */
  async loadStockContext(companyId: string): Promise<void> {
    await this.read(() =>
      Promise.all([this.reloadOptions(companyId), this.reloadLocations(companyId)]),
    );
  }

  /**
   * The few stocked products a person means while typing, and — by id — the ones a movement already names, stocked
   * or not. A search that fails answers nothing and says so in `error`, rather than reading as "nothing found":
   * what the picker could not ask for is not the same as what does not exist.
   */
  async pickProducts(companyId: string, asked: PickAsked): Promise<StockProductOption[] | null> {
    // A picker never marks the screen busy, because a person is typing while it runs.
    try {
      return await this.api.pickProducts(companyId, asked);
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  /**
   * The product a movement opens on: none where it was deleted or merged since, or why it could not be read. Told
   * apart here, since a failure an interceptor has said already leaves no `error` to tell it by.
   */
  async productNamed(
    companyId: string,
    productId: string,
  ): Promise<{ readonly product: StockProductOption | null } | NotRead> {
    try {
      const [product] = await this.api.pickProducts(companyId, { ids: [productId] });
      return { product: product ?? null };
    } catch (error) {
      return { failure: failureOf(error) };
    }
  }

  /** The few vendors a person means while typing, by id the ones a movement names; never marks the screen busy. */
  async pickVendors(companyId: string, asked: PickAsked): Promise<StockVendorOption[] | null> {
    try {
      return await this.api.pickVendors(companyId, asked);
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  /**
   * What a receipt would do to the product's cost, or why it cannot be told: this is a hint beside a form,
   * so a refusal neither marks the screen busy nor fills its error line.
   */
  async receiptCost(
    companyId: string,
    productId: string,
    quantity: string,
    unitCost: string,
  ): Promise<ReceiptCostView | NotRead> {
    try {
      return await this.api.receiptCost(companyId, productId, quantity, unitCost);
    } catch (error) {
      return { failure: failureOf(error) };
    }
  }

  /**
   * A document's stock moves that failed, or why they could not be read: shown beside the document, so a refusal
   * neither marks the screen busy nor fills its error line.
   */
  async failedMoves(
    companyId: string,
    documentId: string,
  ): Promise<StockMoveFailureRow[] | NotRead> {
    try {
      return await this.api.failedMoves(companyId, documentId);
    } catch (error) {
      return { failure: failureOf(error) };
    }
  }

  /** Moves a failed move again: true when the stock moved, false when it failed again; a refusal is thrown. */
  replayMove(companyId: string, failureId: string): Promise<boolean> {
    return this.api.replayMove(companyId, failureId);
  }

  /** Says a failed move settled, the stock set right otherwise; a refusal is thrown. */
  settleMove(companyId: string, failureId: string): Promise<void> {
    return this.api.settleMove(companyId, failureId);
  }

  /**
   * What the establishment holds of a document's products; none when it cannot be read, since a line is typed the same
   * without it.
   */
  async onHand(
    companyId: string,
    establishmentId: string | null,
    productIds: readonly string[],
  ): Promise<StockOnHand[]> {
    try {
      return await this.api.onHand(companyId, establishmentId, productIds);
    } catch {
      // failure-kept: a line is typed the same without it, and the issue still decides.
      return [];
    }
  }

  /**
   * What a count of these products would change; none when it cannot be read (a person who may count without reading
   * stock), since the count is recorded the same without it and the API still decides.
   */
  async countContexts(companyId: string, productIds: readonly string[]): Promise<CountContext[]> {
    try {
      return await this.api.countContexts(companyId, productIds);
    } catch {
      // failure-kept: the count is recorded the same without it, and the API still decides.
      return [];
    }
  }

  exportLevelsUrl(companyId: string, search: StockSearch, format: ExportFormat): string {
    return this.api.exportLevelsUrl(companyId, search, format);
  }

  exportValuationUrl(companyId: string, format: ExportFormat): string {
    return this.api.exportValuationUrl(companyId, format);
  }

  exportMovementsUrl(companyId: string, search: StockMovementSearch, format: ExportFormat): string {
    return this.api.exportMovementsUrl(companyId, search, format);
  }

  /**
   * One page of the stock the search finds. Only the latest search's answer is shown: typing sends one search per
   * keystroke and they need not come back in order.
   */
  async loadStock(companyId: string, search: StockSearch): Promise<void> {
    this.search = search;
    await this.read(() =>
      this.pageRequests.take(
        () => this.api.levels(companyId, search),
        (page) => {
          this.levelsSignal.set(page.rows);
          this.totalSignal.set(page.total);
        },
      ),
    );
  }

  /**
   * One page of the movements the search finds. Only the latest search's answer is shown, for the same reason the
   * stock list does it: typing sends one search per keystroke and they need not come back in order.
   */
  async loadMovements(companyId: string, search: StockMovementSearch): Promise<void> {
    this.movementsSearch = search;
    await this.read(() =>
      this.movementsRequests.take(
        () => this.api.movements(companyId, search),
        (page) => {
          this.movementsSignal.set(page.rows);
          this.movementsTotalSignal.set(page.total);
        },
      ),
    );
  }

  async loadValuation(companyId: string): Promise<void> {
    await this.read(() =>
      this.valuations.take(
        () => this.api.valuation(companyId),
        (valuation) => this.valuationSignal.set(valuation),
      ),
    );
  }

  /** The movements page in hand, read again: what a live change brought belongs on that page or does not. */
  async reloadMovements(companyId: string): Promise<void> {
    const search = this.movementsSearch;
    if (search !== null) await this.loadMovements(companyId, search);
  }

  /**
   * The movements' page is left: what a toast of it still does, a loss's file put back, reads nothing again for the
   * page open now, which would say a failure of that read as its own. Opened again, the page reads them itself.
   */
  leaveMovements(): void {
    this.movementsSearch = null;
    this.movementsRequests.next();
  }

  /**
   * A receipt of a product still waiting for its cost, as « À surveiller » names it, wherever it sits in the list; null
   * once someone entered it. A product has few such receipts, so one page of them is all of them.
   */
  async receiptToComplete(
    companyId: string,
    productId: string,
    movementId: string,
  ): Promise<StockMovementRow | null> {
    const found: { row: StockMovementRow | null } = { row: null };
    await this.read(async () => {
      const page = await this.api.movements(companyId, {
        page: 1,
        itemsPerPage: 100,
        q: '',
        productIds: [productId],
        locationIds: [],
        kinds: [],
        sourceTypes: [],
        reasons: [],
        costToComplete: 'yes',
        withoutStock: null,
        intervals: {},
        lot: null,
        order: null,
      });
      found.row = page.rows.find((row) => row.id === movementId) ?? null;
    });
    return found.row;
  }

  /** What the locations and movements screens need besides their rows: the locations a row names, and the options. */
  async loadLocations(companyId: string): Promise<void> {
    await this.read(() =>
      Promise.all([this.reloadOptions(companyId), this.reloadLocations(companyId)]),
    );
  }

  /** A receipt or a count; true once recorded and the stock read again, false with the reason in `error`. */
  async record(companyId: string, input: StockMovementInput): Promise<boolean> {
    // What a receipt did to the product's price or margin is said from its own answer (`PriceEffects`).
    return this.write(
      () => this.api.record(companyId, input),
      // The page in hand is read again, not the whole stock: what was just recorded belongs on it or does not.
      async () => {
        const search = this.search;
        if (search !== null) await this.loadStock(companyId, search);
      },
    );
  }

  /**
   * The cost a cost reader enters for a receipt left « à compléter », asked from a dialog that stays open on a refusal:
   * kept once entered and the movements read again, the fields refused for the dialog to say, or null for any other
   * failure, said in `error`.
   */
  async enterReceiptCost(
    companyId: string,
    movementId: string,
    unitCost: string,
    applyCost: CostBasis | null,
  ): Promise<FormAnswer<unknown>> {
    // What the late cost did to the product's price or margin is said from its own answer (`PriceEffects`).
    return this.state.writeOrRefuse(
      () => this.api.enterReceiptCost(companyId, movementId, unitCost, applyCost),
      (error) => (error instanceof InventoryRefused ? error.refusals : []),
      { reread: () => this.reloadMovements(companyId) },
    );
  }

  /** The cost a receipt has and those it replaced, or why it cannot be told: asked for a dialog, said by its page. */
  async receiptCostHistory(
    companyId: string,
    movementId: string,
  ): Promise<ReceiptCostHistory | NotRead> {
    try {
      return await this.api.receiptCostHistory(companyId, movementId);
    } catch (error) {
      return { failure: failureOf(error) };
    }
  }

  /** The cost of a receipt put right, asked from the dialog that enters one: it answers as `enterReceiptCost` does. */
  async correctReceiptCost(
    companyId: string,
    movementId: string,
    unitCost: string,
    replaces: string | null,
    applyCost: CostBasis | null,
  ): Promise<FormAnswer<unknown>> {
    return this.state.writeOrRefuse(
      () => this.api.correctReceiptCost(companyId, movementId, unitCost, replaces, applyCost),
      (error) => (error instanceof InventoryRefused ? error.refusals : []),
      { reread: () => this.reloadMovements(companyId) },
    );
  }

  /**
   * Takes a movement back: true when kept, else what it was refused for, for the page to announce where the person is
   * (the row may be far below the page's own line), or null when an interceptor already said it.
   */
  async takeBackMovement(
    companyId: string,
    movementId: string,
  ): Promise<true | InventoryError | UnknownRefusal | null> {
    let refused: InventoryError | UnknownRefusal | null = null;
    const kept = await this.state.write(() => this.api.takeBackMovement(companyId, movementId), {
      reread: () => this.reloadMovements(companyId),
      code: () => null,
      failed: (error) => {
        refused = saidAlready(error) ? null : codeOf(error);
      },
    });
    return kept ? true : refused;
  }

  /** A loss's files are opened: what was refused of a file on another loss is no longer said. */
  forgetFileRefusal(): void {
    this.fileRefusalSignal.set(null);
  }

  /**
   * The files a loss keeps, or null when they could not be read: the reason is in `error`, unless their dialog closed
   * meanwhile (`open`), as the page behind it would say it as its own.
   */
  async lossFiles(
    companyId: string,
    movementId: string,
    open: () => boolean,
  ): Promise<StockLossFile[] | null> {
    this.state.clearError();
    try {
      return await this.api.lossFiles(companyId, movementId);
    } catch (error) {
      if (open()) this.state.fail(error);
      return null;
    }
  }

  /** A file kept with a loss; true once kept and the movements read again, so the loss says how many it keeps. */
  async attachToLoss(companyId: string, movementId: string, file: File): Promise<boolean> {
    this.fileRefusalSignal.set(null);
    const answer = await this.state.writeOrRefuse(
      () => this.api.attachToLoss(companyId, movementId, file),
      (error) => (error instanceof InventoryRefused ? error.refusals : []),
      { reread: () => this.reloadMovements(companyId) },
    );
    if (answer !== null && 'refused' in answer)
      // answer-order: the one loss whose files dialog is open, which takes one file at a time.
      this.fileRefusalSignal.set(answer.refused[0] ?? null);
    return answer !== null && 'kept' in answer;
  }

  /** A file attached to a loss by mistake, taken off it; true once done and the movements read again. */
  async detachFromLoss(companyId: string, movementId: string, fileId: string): Promise<boolean> {
    return this.write(
      () => this.api.detachFromLoss(companyId, movementId, fileId),
      () => this.reloadMovements(companyId),
    );
  }

  /**
   * A file taken off put back where it was: what « Annuler » on its toast does. The toast outlives its dialog, so a
   * refusal is returned for the toast to say rather than written on whatever page is open now. Null once back.
   */
  async restoreToLoss(
    companyId: string,
    movementId: string,
    fileId: string,
  ): Promise<InventoryRefused | null> {
    try {
      await this.api.restoreToLoss(companyId, movementId, fileId);
    } catch (error) {
      return error instanceof InventoryRefused
        ? error
        : refusedFor(error, new InventoryRefused(codeOf(error)));
    }
    // Read again as the movements list reads itself, which says its own failure.
    await this.reloadMovements(companyId);
    return null;
  }

  lossFileUrl(companyId: string, movementId: string, fileId: string): string {
    return this.api.lossFileUrl(companyId, movementId, fileId);
  }

  /** One delivery shared over several places, stored whole or not at all; true once recorded and the page read again. */
  async receiveSplit(companyId: string, input: StockReceiptInput): Promise<boolean> {
    return this.write(
      () => this.api.receiveSplit(companyId, input),
      async () => {
        const search = this.search;
        if (search !== null) await this.loadStock(companyId, search);
      },
    );
  }

  /** What was found at several places, stored whole or not at all; true once recorded and the page read again. */
  async countSplit(companyId: string, input: StockCountInput): Promise<boolean> {
    return this.write(
      () => this.api.countSplit(companyId, input),
      async () => {
        const search = this.search;
        if (search !== null) await this.loadStock(companyId, search);
      },
    );
  }

  /** Lets an expired lot leave; the page in hand is read again so its row stops saying expired. */
  async releaseLot(companyId: string, lotId: string): Promise<boolean> {
    return this.write(
      () => this.api.releaseLot(companyId, lotId),
      async () => {
        const search = this.search;
        if (search !== null) await this.loadStock(companyId, search);
      },
    );
  }

  /** The date a lot is used by, put right; the page in hand is read again, so its row says the date it now carries. */
  async correctLotDate(
    companyId: string,
    lotId: string,
    expiresOn: string | null,
  ): Promise<FormAnswer<StockLotRow>> {
    return this.state.writeOrRefuse(
      () => this.api.correctLotDate(companyId, lotId, expiresOn),
      (error) => (error instanceof InventoryRefused ? error.refusals : []),
      {
        reread: async () => {
          const search = this.search;
          if (search !== null) await this.loadStock(companyId, search);
        },
      },
    );
  }

  async createLocation(companyId: string, input: StockLocationInput): Promise<boolean> {
    return this.write(
      () => this.api.createLocation(companyId, input),
      () => this.reloadLocations(companyId),
    );
  }

  async reviseLocation(
    companyId: string,
    id: string,
    input: StockLocationInput,
    version: number | null,
  ): Promise<boolean> {
    return this.write(
      () => this.api.reviseLocation(companyId, id, input, version),
      () => this.reloadLocations(companyId),
    );
  }

  async deleteLocation(companyId: string, id: string): Promise<boolean> {
    return this.write(
      () => this.api.deleteLocation(companyId, id),
      () => this.reloadLocations(companyId),
    );
  }

  /**
   * The plan screen's own context: the floors, the locations a rectangle can be drawn for, and the establishments
   * the floors belong to. The rectangles of the floor being looked at are read separately, because a person moves
   * between floors far more often than the company gains one. False when it could not be read, which `error` says.
   */
  async loadPlanContext(companyId: string): Promise<boolean> {
    return this.read(() =>
      Promise.all([
        this.reloadOptions(companyId),
        this.reloadLocations(companyId),
        this.reloadFloors(companyId),
      ]),
    );
  }

  /**
   * What is drawn on one floor. Only the latest floor asked for is shown, as the lists do it. False when it could not be
   * read; one another read overtook is no failure, and what follows it is still to be read.
   */
  async loadDrawings(companyId: string, floorId: string): Promise<boolean> {
    const counted = this.holdingsRequests.next();
    this.drawingsFloorId = floorId;
    return this.read(async () => {
      await this.drawnFloor.open(
        floorId,
        () =>
          Promise.all([
            this.api.drawings(companyId, floorId),
            this.api.holdings(companyId, floorId),
          ]),
        ([drawings, holdings]) => {
          this.drawingsSignal.set(drawings);
          this.drawnReadSignal.set(floorId);
          if (counted()) this.holdingsSignal.set(holdings);
        },
      );
    });
  }

  /** What each shelf of the floor in hand holds, read again after a movement: the drawings themselves did not move. */
  async reloadHoldings(companyId: string): Promise<void> {
    const floorId = this.drawingsFloorId;
    if (floorId === null) return;
    await this.read(() =>
      this.holdingsRequests.take(
        () => this.api.holdings(companyId, floorId),
        (holdings) => this.holdingsSignal.set(holdings),
      ),
    );
  }

  /**
   * What a place holds, with every place under it, and what has its home there — for the stock map's « Ce qu'il y a
   * ici ». Only the latest choice's answer is shown: a person going from rack to rack sends one read per press, and
   * they need not come back in order. One page of the stock, the largest the API serves; the panel says when there is
   * more. Words narrow it on the API, through every place under it, as the stock list's search does.
   */
  async loadContents(companyId: string, locationId: string | null, q = ''): Promise<void> {
    this.contentsAsked = locationId === null ? null : { locationId, q };
    this.contentsFailedSignal.set(null);
    if (locationId === null) {
      this.contentsRequests.next();
      this.contentsSignal.set(null);
      return;
    }
    await this.state.read(
      () =>
        this.contentsRequests.take(
          () =>
            Promise.all([
              this.api.levels(companyId, {
                page: 1,
                itemsPerPage: CONTENTS_PAGE,
                q,
                locationIds: [locationId],
                establishmentIds: [],
                productIds: [],
                negative: null,
                expired: null,
                intervals: {},
                order: { key: 'location', direction: 'asc' },
              }),
              this.api.locationHomes(companyId, locationId),
            ]),
          ([page, homes]) =>
            this.contentsSignal.set({ locationId, q, levels: page.rows, total: page.total, homes }),
        ),
      {
        failed: (error) => this.contentsFailedSignal.set({ locationId, failure: failureOf(error) }),
      },
    );
  }

  /**
   * Finds goods on the map, latest search only, each product asked answered in the order asked. The words of a
   * product found nowhere are asked by id beside it, a few at a time as the picker takes them, since it answers no
   * row to carry them; one no stock is kept of answers neither, and reads as not found.
   */
  async loadWhereabouts(companyId: string, productIds: readonly string[]): Promise<void> {
    if (productIds.length === 0) {
      this.whereaboutsRequests.next();
      this.whereaboutsSignal.set(null);
      return;
    }
    await this.read(() =>
      this.whereaboutsRequests.take(
        () => this.whereaboutsOf(companyId, productIds),
        (search) => this.whereaboutsSignal.set(search),
      ),
    );
  }

  private async whereaboutsOf(
    companyId: string,
    productIds: readonly string[],
  ): Promise<MapSearch> {
    const found = await this.api.whereabouts(companyId, productIds);
    const missing = productIds.filter((id) => !found.some((one) => one.productId === id));
    const named =
      missing.length === 0 ? [] : await this.api.pickProducts(companyId, { ids: missing });
    return {
      productIds,
      products: productIds.map((id) => {
        const one = found.find((product) => product.productId === id);
        if (one !== undefined) return one;
        const product = named.find((option) => option.id === id);
        return {
          productId: id,
          productReference: product?.reference ?? '',
          productName: product?.name ?? '',
          unitName: '',
          unitDecimals: product?.unitDecimals ?? 3,
          rows: [],
        };
      }),
    };
  }

  async reloadWhereabouts(companyId: string): Promise<void> {
    const productIds = this.whereaboutsSignal()?.productIds ?? [];
    if (productIds.length > 0) await this.loadWhereabouts(companyId, productIds);
  }

  /** The place in hand, read again: a movement elsewhere may have filled or emptied it. */
  async reloadContents(companyId: string): Promise<void> {
    const asked = this.contentsAsked;
    if (asked !== null) await this.loadContents(companyId, asked.locationId, asked.q);
  }

  /** The floor in hand, read again: what a live change brought belongs on it or does not. */
  async reloadDrawings(companyId: string): Promise<void> {
    const floorId = this.drawingsFloorId;
    if (floorId !== null) await this.loadDrawings(companyId, floorId);
  }

  async createFloor(companyId: string, input: StockFloorInput): Promise<boolean> {
    return this.write(
      () => this.api.createFloor(companyId, input),
      () => this.reloadFloors(companyId),
    );
  }

  async reviseFloor(
    companyId: string,
    id: string,
    input: StockFloorInput,
    version: number | null,
  ): Promise<boolean> {
    return this.write(
      () => this.api.reviseFloor(companyId, id, input, version),
      () => this.reloadFloors(companyId),
    );
  }

  /**
   * A floor's rectangles and building as saved now, answered and not shown: what a draft of a floor the person may have
   * left is held against. Null when they could not be read, which `error` says.
   */
  async planOf(
    companyId: string,
    floorId: string,
  ): Promise<{ drawings: StockDrawingRow[]; structures: StockStructureRow[] } | null> {
    const found: {
      plan: { drawings: StockDrawingRow[]; structures: StockStructureRow[] } | null;
    } = { plan: null };
    await this.read(async () => {
      const [drawings, structures] = await Promise.all([
        this.api.drawings(companyId, floorId),
        this.api.structures(companyId, floorId),
      ]);
      found.plan = { drawings, structures };
    });
    return found.plan;
  }

  /** The floor whose drawings and building are in hand, or none. */
  floorInHand(): string | null {
    return this.drawingsFloorId;
  }

  /** No floor shown any more, the last one gone: nothing of it stays in hand. */
  forgetFloor(): void {
    this.holdingsRequests.next();
    this.drawingsFloorId = null;
    this.drawnFloor.close();
    this.structuresFloorId = null;
    this.builtFloor.close();
  }

  /**
   * A floor's whole draft, saved in one request, then the floor read again: its rectangles and building, the floors
   * (a floor carries its size and how many rectangles it holds) and, when the step created places, the places.
   */
  async changePlan(
    companyId: string,
    floorId: string,
    step: PlanStep,
  ): Promise<StockPlanSaved | null> {
    this.refusedEntrySignal.set(null);
    return this.state.writeAnswer(() => this.api.changePlan(companyId, floorId, step), {
      reread: () =>
        Promise.all([
          this.afterDrawing(companyId, floorId),
          // The person may stand on another floor by now, which this one's building must not replace.
          this.builtFloor.isOpen(floorId) ? this.loadStructures(companyId, floorId) : undefined,
          ...(step.newPlaces.length > 0 ? [this.reloadLocations(companyId)] : []),
        ]),
      failed: (error) => {
        this.refusedEntrySignal.set(error instanceof InventoryRefused ? error.entry : null);
      },
    });
  }

  /**
   * Repeats a rectangle down an aisle. It creates stock LOCATIONS as well as rectangles, so the locations are read
   * again with the floor — otherwise the new racks would be missing from every picker on the screen that just made
   * them, including the one the next rectangle would be drawn for. Answers what was made, or null when refused.
   */
  async repeatDrawing(
    companyId: string,
    floorId: string,
    drawingId: string,
    input: StockRepeatInput,
  ): Promise<readonly StockDrawingRow[] | null> {
    return this.state.writeAnswer(() => this.api.repeatDrawing(companyId, drawingId, input), {
      reread: () =>
        Promise.all([this.afterDrawing(companyId, floorId), this.reloadLocations(companyId)]),
    });
  }

  /**
   * The building on one floor. Only the latest floor asked for is shown, as the drawings do it: a person moves
   * between floors faster than two reads come back. False as for the drawings.
   */
  async loadStructures(companyId: string, floorId: string): Promise<boolean> {
    this.structuresFloorId = floorId;
    return this.read(async () => {
      await this.builtFloor.open(
        floorId,
        () => this.api.structures(companyId, floorId),
        (structures) => {
          this.structuresSignal.set(structures);
          this.builtReadSignal.set(floorId);
        },
      );
    });
  }

  /** The floor in hand, read again: what a live change brought belongs on it or does not. */
  async reloadStructures(companyId: string): Promise<void> {
    const floorId = this.structuresFloorId;
    if (floorId !== null) await this.loadStructures(companyId, floorId);
  }

  clearError(): void {
    this.state.clearError();
  }

  /** A rectangle written changes the floor's own count as well as what is on it, so both are read again. */
  private async afterDrawing(companyId: string, floorId: string): Promise<void> {
    await Promise.all([
      this.drawnFloor.isOpen(floorId) ? this.loadDrawings(companyId, floorId) : undefined,
      this.reloadFloors(companyId),
    ]);
  }

  private reloadOptions(companyId: string): Promise<boolean> {
    return this.optionReads.take(
      () => this.api.options(companyId),
      (options) => this.optionsSignal.set(options),
    );
  }

  private reloadFloors(companyId: string): Promise<boolean> {
    return this.floorReads.take(
      () => this.api.floors(companyId),
      (floors) => {
        this.floorsSignal.set(floors);
        this.floorsReadSignal.set(true);
      },
    );
  }

  private reloadLocations(companyId: string): Promise<boolean> {
    return this.locationReads.take(
      () => this.api.locations(companyId),
      (locations) => {
        this.locationsSignal.set(locations);
        this.locationsReadSignal.set(true);
      },
    );
  }

  private read(load: () => Promise<unknown>): Promise<boolean> {
    return this.state.read(load);
  }

  private async write(
    call: () => Promise<unknown>,
    reload: () => Promise<unknown>,
  ): Promise<boolean> {
    return this.state.write(call, {
      reread: reload,
    });
  }
}

/** The most rows of stock the panel of a place reads at once: the API's own largest page. */
const CONTENTS_PAGE = 100;

function codeOf(error: unknown): InventoryError | UnknownRefusal {
  return error instanceof InventoryRefused ? error.code : failureOf(error);
}
