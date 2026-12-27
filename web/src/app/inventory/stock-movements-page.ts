// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  input,
  signal,
  untracked,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { ProductScans } from '../products/scan/product-scans';
import { Feedback } from '../shared/feedback/feedback';
import type { FormAnswer } from '../shared/feedback/request-state';
import { buildFormGroup } from '../shared/form/form-builder';
import type { FormValues } from '../shared/form/form-types';
import { LiveChanges } from '../shared/realtime/live-changes';
import { type Scan, ScanBus, type ScanOutcome } from '../shared/scan/scan-bus';
import { plainDecimal } from '../shared/i18n/format';
import { AmountPipe, MomentPipe } from '../shared/i18n/format-pipes';
import { TextsParts } from '../shared/i18n/texts-part';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { ExportFormat } from '../shared/list/export-address';
import { heldPicks } from '../shared/list/held-picks';
import { ListExport } from '../shared/list/list-export';
import type { PickAsked } from '../shared/form/pick-api';
import type {
  EmptyState,
  ListDescriptor,
  ListPickSource,
  ListQuery,
  RowAction,
} from '../shared/list/list-types';
import { PageTabs } from '../shared/ui/page-tabs';
import { InventoryFacade } from './inventory-facade';
import {
  locationLabels,
  MOVEMENTS_LIST,
  movementListRows,
  movementSearch,
  receiptCostForm,
  receiptCostInput,
  receiptCostValues,
  type StockMovementListRow,
} from './inventory-forms';
import { INVENTORY_TABS } from './inventory-nav';
import {
  type CostBasis,
  countAddress,
  type ReceiptCostHistory,
  type ReceiptCostView,
  type StockMovementSearch,
} from './inventory-types';
import { ReceiptCostDialog, type ReceiptCostDialogData } from './corrections/receipt-cost-dialog';
import { RECEIPT_COST_TEXTS } from './corrections/receipt-cost-texts';
import { LossFilesDialog, type LossFilesDialogData } from './loss-files-dialog';
import { typedText } from '../shared/form/typed-text';
import { UnofferedProducts } from '../shared/unoffered/unoffered-products';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { type NotRead, refusalKey } from '../shared/errors/unknown-refusal';

/**
 * How stock moved: one product's movements when the address names it, one lot's or serial number's when it names that
 * (the recall search, row 63 slice 10: typed, or read from a scanned GS1 label), otherwise the company's, a page at a
 * time.
 */
@Component({
  selector: 'app-stock-movements-page',
  imports: [
    RefusalPipe,
    PageTabs,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    RouterLink,
    TranslatePipe,
    AmountPipe,
    MomentPipe,
    DataList,
    DataListCell,
    ListExport,
  ],
  templateUrl: './stock-movements-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class StockMovementsPage {
  /** The `productId` query parameter, bound by the router. */
  readonly productId = input<string | undefined>();
  /** The `lot` query parameter, bound by the router: a lot or serial code, matched whole. */
  readonly lot = input<string | undefined>();
  /**
   * The `costOf` query parameter: a receipt left « à compléter » whose cost « À surveiller » sent a cost reader here to
   * enter, with `productId` naming what it received.
   */
  readonly costOf = input<string | undefined>();

  protected readonly tabs = INVENTORY_TABS;
  private readonly facade = inject(InventoryFacade);
  private readonly auth = inject(AuthFacade);
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly router = inject(Router);
  private readonly productScans = inject(ProductScans);
  private readonly dialog = inject(MatDialog);
  private readonly feedback = inject(Feedback);
  private readonly texts = inject(TextsParts);

  /** Whether a receipt's cost is about to be asked, its dialog not open yet. */
  private preparingCost = false;
  /** A receipt left « à compléter » takes its cost here, from whoever may read costs and change the stock. */
  private readonly enterCostAction: RowAction<StockMovementListRow> = {
    id: 'enter-cost',
    label: 'inventory.receipt_cost.enter_of',
    labelParams: (row) => ({ name: row.productLabel }),
    icon: 'request_quote',
    run: (row) => void this.enterCost(row),
    shown: (row) => row.costToComplete && this.mayEnterCosts(),
  };
  /** The cost a receipt was given wrong, put right whatever left the stock since: nothing of one taken back is left. */
  private readonly correctCostAction: RowAction<StockMovementListRow> = {
    id: 'correct-cost',
    label: 'inventory.receipt_cost.correct_of',
    labelParams: (row) => ({ name: row.productLabel }),
    icon: 'request_quote',
    run: (row) => void this.correctCost(row),
    rare: true,
    shown: (row) =>
      row.sourceType === 'receipt' &&
      !row.costToComplete &&
      row.reversedById === null &&
      this.mayEnterCosts(),
  };
  /** A loss's files — the photo of what broke, the complaint for a theft — opened by any reader of the movements. */
  private readonly lossFilesAction: RowAction<StockMovementListRow> = {
    id: 'loss-files',
    label: 'inventory.loss.files.open_of',
    labelParams: (row) => ({ name: row.productLabel }),
    icon: 'photo_camera',
    run: (row) => this.openLossFiles(row),
    shown: (row) => row.sourceType === 'loss',
  };
  /**
   * A sale that left its place below zero is settled by a count there: the place's count sheet, the one « Compter » the
   * watch's « Sous zéro » and the stock tab open, offered to whoever may change the stock.
   */
  private readonly countWithoutStockAction: RowAction<StockMovementListRow> = {
    id: 'count-without-stock',
    label: 'inventory.stock.count_here',
    labelParams: (row) => ({ name: row.productLabel }),
    icon: 'checklist',
    link: (row) => countAddress(row.productId, row.locationId, row.lotCode).path,
    linkQuery: (row) => countAddress(row.productId, row.locationId, row.lotCode).query,
    rare: true,
    shown: (row) => row.withoutStock && this.auth.hasPermission('stock.write'),
  };
  /**
   * A movement recorded by mistake taken back by its opposite, both kept in the history: offered to whoever may change
   * the stock, on a movement the API says can still be taken back (not a count, a document's or an import's).
   */
  private readonly takeBackAction: RowAction<StockMovementListRow> = {
    id: 'take-back',
    label: 'inventory.movements.take_back_of',
    labelParams: (row) => ({ name: row.productLabel }),
    icon: 'undo',
    run: (row) => void this.takeBack(row),
    rare: true,
    shown: (row) => row.reversible && this.auth.hasPermission('stock.write'),
    disabled: () => this.facade.busy(),
    confirm: (row) => ({
      kind: 'corrigeable',
      title: 'inventory.movements.take_back_title',
      message: 'inventory.movements.take_back_message',
      messageParams: { name: row.productLabel },
      confirmLabel: 'inventory.movements.take_back_confirm',
      keepLabel: 'inventory.movements.take_back_keep',
    }),
  };
  protected readonly list: ListDescriptor<StockMovementListRow> = {
    ...MOVEMENTS_LIST,
    actions: [
      ...(MOVEMENTS_LIST.actions ?? []),
      this.enterCostAction,
      this.correctCostAction,
      this.lossFilesAction,
      this.countWithoutStockAction,
      this.takeBackAction,
    ],
  };
  protected readonly rows = computed(() =>
    movementListRows(this.facade.movements(), this.facade.locations()),
  );
  protected readonly total = this.facade.movementsTotal;
  protected readonly error = this.facade.error;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  /** What the list says before it holds anything. */
  protected readonly emptyState: EmptyState = {
    icon: 'swap_horiz',
    title: 'inventory.movements.none',
  };
  protected readonly rowTestId = (row: StockMovementListRow): string => `stock-movement-${row.id}`;

  /** What the list last asked the API for; the page is not read until the list has said what it wants. */
  private query: ListQuery | null = null;
  private readonly searched = signal<StockMovementSearch | null>(null);
  /** What the list shows now, as a file: null until the list has asked for its first page. */
  protected readonly exporter = computed(() => {
    const companyId = this.company()?.id;
    const search = this.searched();
    return companyId && search !== null
      ? (format: ExportFormat) => this.facade.exportMovementsUrl(companyId, search, format)
      : null;
  });

  constructor() {
    // The page stays when only the query changes, as when leaving one product for all of them, so the product it
    // narrows to is read again here rather than only when the list first speaks.
    effect(() => {
      this.productId();
      this.lot();
      const companyId = untracked(this.company)?.id;
      const query = untracked(() => this.query);
      if (companyId && query !== null) this.load(companyId, query);
    });
    inject(ScanBus).handle((scan) => this.scanned(scan));
    // Sent here by « À surveiller » to enter one receipt's cost: asked once, then the address forgets it.
    effect(() => {
      const movementId = this.costOf();
      const productId = this.productId();
      if (movementId && productId && this.company()) {
        untracked(() => void this.costFromWatch(movementId, productId));
      }
    });
    this.destroyRef.onDestroy(() => this.facade.leaveMovements());
    void this.start();
  }

  /** The API records a cost for whoever may see costs AND change the stock: asked of anyone else, it would be refused. */
  private mayEnterCosts(): boolean {
    return this.auth.hasPermission('product.cost.read') && this.auth.hasPermission('stock.write');
  }

  /**
   * The receipt « À surveiller » named, looked up wherever it sits in the list, so the question says which receipt it
   * is for; nothing is asked once it no longer waits for its cost.
   */
  private async costFromWatch(movementId: string, productId: string): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId) return;
    if (!this.mayEnterCosts()) {
      this.forgetCostOf();
      return;
    }
    const receipt = await this.facade.receiptToComplete(companyId, productId, movementId);
    if (receipt === null) {
      this.forgetCostOf();
      return;
    }
    await this.enterCost(movementListRows([receipt], this.facade.locations())[0]);
  }

  /**
   * Asks a cost reader for a receipt's cost, with the choice the company leaves to a receipt when it leaves one, and
   * enters it. The movements are read again, so the row stops saying its cost is to complete. That choice unread is
   * said in the dialog, which asks for it again and keeps what was typed (`typed`).
   */
  private async enterCost(
    receipt: StockMovementListRow,
    typed: FormValues = receiptCostValues(),
  ): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.preparingCost) return;
    // The read marks nothing busy, being a hint elsewhere: a second press meanwhile would ask the cost twice.
    this.preparingCost = true;
    const cost = await this.facade.receiptCost(companyId, receipt.productId, '1', '0');
    this.preparingCost = false;
    const entered = await this.askCost(receipt, cost, null, typed, (unitCost, applyCost) =>
      this.facade.enterReceiptCost(companyId, receipt.id, unitCost, applyCost),
    );
    if (typeof entered === 'object') {
      await this.enterCost(receipt, entered);
      return;
    }
    this.forgetCostOf();
    if (entered) this.feedback.effect('inventory.receipt_cost.entered', {}, 'corrigeable');
  }

  /**
   * « Corriger le coût »: the cost the receipt has, who typed it and those it replaced are read first, and the correction
   * names the one it was shown, so two people correcting it at once never write over each other.
   */
  private async correctCost(receipt: StockMovementListRow, typed?: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.preparingCost) return;
    this.preparingCost = true;
    const [cost, history] = await Promise.all([
      this.facade.receiptCost(companyId, receipt.productId, '1', '0'),
      this.facade.receiptCostHistory(companyId, receipt.id),
      this.texts.open(RECEIPT_COST_TEXTS),
    ]);
    this.preparingCost = false;
    if ('failure' in history) {
      const { key, params } = refusalKey('inventory.errors', history.failure);
      this.feedback.failure(key, params);
      return;
    }
    const had = history.unitCost;
    const values = typed ?? {
      ...receiptCostValues(),
      unitCost: had === null ? '' : plainDecimal(had),
    };
    const corrected = await this.askCost(receipt, cost, history, values, (unitCost, applyCost) =>
      this.facade.correctReceiptCost(companyId, receipt.id, unitCost, had, applyCost),
    );
    if (typeof corrected === 'object') await this.correctCost(receipt, corrected);
    else if (corrected) this.feedback.effect('receipt_cost_fix.fixed', {}, 'corrigeable');
  }

  /** The dialog a cost is typed in: whether it was kept, or what was typed when the company's choice is to be read again. */
  private async askCost(
    receipt: StockMovementListRow,
    cost: ReceiptCostView | NotRead,
    history: ReceiptCostHistory | null,
    typed: FormValues,
    keep: (unitCost: string, applyCost: CostBasis | null) => Promise<FormAnswer<unknown>>,
  ): Promise<boolean | FormValues> {
    const descriptor = receiptCostForm('failure' in cost ? null : cost.mode);
    const group = buildFormGroup(descriptor, typed);
    const enter = (values: FormValues): Promise<FormAnswer<unknown>> => {
      const { unitCost, applyCost } = receiptCostInput(values);
      return keep(unitCost, applyCost);
    };
    const kept = await firstValueFrom(
      this.dialog
        .open<ReceiptCostDialog, ReceiptCostDialogData, boolean | 'again'>(ReceiptCostDialog, {
          data: {
            descriptor,
            group,
            receipt,
            history,
            choiceUnread: 'failure' in cost ? cost.failure : null,
            enter,
          },
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (kept === 'again') return { ...receiptCostValues(), ...group.getRawValue() };
    return kept === true;
  }

  /** The address forgets the receipt « À surveiller » named, once it was asked about or no longer waits. */
  private forgetCostOf(): void {
    if (!this.costOf()) return;
    void this.router.navigate([], { queryParams: { costOf: null }, queryParamsHandling: 'merge' });
  }

  /** Records the opposite of a movement; the list is read again, so both rows say what happened. */
  private async takeBack(row: StockMovementListRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId) return;
    const answer = await this.facade.takeBackMovement(companyId, row.id);
    if (answer === true) {
      this.feedback.effect(
        'inventory.movements.taken_back',
        { name: row.productLabel },
        'corrigeable',
      );
    } else if (answer !== null) {
      const { key, params } = refusalKey('inventory.errors', answer);
      this.feedback.failure(key, params);
    }
  }

  private openLossFiles(row: StockMovementListRow): void {
    const companyId = this.company()?.id;
    if (!companyId) return;
    const data: LossFilesDialogData = {
      companyId,
      movementId: row.id,
      product: row.productLabel,
      mayWrite: this.auth.hasPermission('stock.write'),
    };
    this.dialog.open<LossFilesDialog, LossFilesDialogData>(LossFilesDialog, {
      data,
      autoFocus: 'dialog',
    });
  }

  /** Opens the movements of the lot or serial number typed into the search. */
  protected findLot(code: string): void {
    const lot = typedText(code);
    if (lot !== '') void this.router.navigate(['/stock/movements'], { queryParams: { lot } });
  }

  protected onQuery(query: ListQuery): void {
    this.query = query;
    const companyId = this.company()?.id;
    if (companyId) this.load(companyId, query);
  }

  private load(companyId: string, query: ListQuery): void {
    const search = this.search(query);
    this.searched.set(search);
    void this.facade.loadMovements(companyId, search);
  }

  /**
   * The address may name a product (from its page) or a lot; the list names everything else. A product the address names
   * is one more of the products asked for, so a pick made on the list adds to it rather than replacing it.
   */
  private search(query: ListQuery): StockMovementSearch {
    const listed = movementSearch(query);
    const named = this.productId();
    return {
      ...listed,
      productIds:
        named === undefined || listed.productIds.includes(named)
          ? listed.productIds
          : [named, ...listed.productIds],
      lot: this.lot() ?? null,
    };
  }

  /** Why the product picker found nothing for words typed: what they match that it does not offer. */
  private readonly explainProducts = inject(UnofferedProducts).explainer(
    () => this.company()?.id,
    'stock-options',
  );
  /**
   * Where the « Filtres » panel finds a product or a location to narrow by, and names the ones an address holds. Products
   * are searched by the API, never read whole; the locations are already here, each named by its path, since picking
   * one lists what moved under it too.
   */
  protected readonly pickSources: Readonly<Record<string, ListPickSource>> = {
    product: {
      search: (words) => this.pickProducts({ words }),
      byIds: (ids) => this.pickProducts({ ids }),
      explainNone: (words) => this.explainProducts(words),
    },
    location: heldPicks(() => this.locationChoices()),
  };
  private async pickProducts(asked: PickAsked) {
    const companyId = this.company()?.id;
    if (!companyId) return [];
    const found = await this.facade.pickProducts(companyId, asked);
    return (
      found?.map((product) => ({
        id: product.id,
        code: product.reference,
        name: product.name,
      })) ?? null
    );
  }
  private locationChoices() {
    const labels = locationLabels(this.facade.locations());
    return [...labels].map(([id, label]) => ({ id, code: '', name: label }));
  }

  /**
   * A label carrying a lot or serial number opens its movements; any other code is the card's, as on every screen
   * that has nothing to do with it.
   */
  private async scanned(scan: Scan): Promise<ScanOutcome> {
    if (!this.company() || !this.auth.hasPermission('product.read')) return { kind: 'unclaimed' };
    const named = await this.productScans.named(scan.code);
    const lot = named?.lot ?? named?.serial ?? null;
    if (named === null || lot === null) return { kind: 'unclaimed' };
    await this.router.navigate(['/stock/movements'], { queryParams: { lot } });
    return { kind: 'done', key: 'inventory.movements.scanned_lot', params: { code: lot } };
  }

  private async start(): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId) return;
    this.live.reloadOn(
      ['stock', 'delivery_note', 'invoice', 'product', 'vendor', 'stock_location'],
      () => this.facade.reloadMovements(companyId),
      this.destroyRef,
    );
    // Each movement names its places, and the filter offers them, by what they are called today.
    this.live.reloadOn(
      ['stock_location'],
      () => this.facade.loadLocations(companyId),
      this.destroyRef,
    );
    await this.facade.loadLocations(companyId);
  }
}
