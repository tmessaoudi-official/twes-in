// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  untracked,
} from '@angular/core';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { readFailureOf } from '../shared/errors/unknown-refusal';
import { AmountPipe, QuantityPipe } from '../shared/i18n/format-pipes';
import { LiveChanges } from '../shared/realtime/live-changes';
import { PageTabs } from '../shared/ui/page-tabs';
import { InventoryFacade } from './inventory-facade';
import { INVENTORY_TABS } from './inventory-nav';
import { ReadFailed } from '../shared/feedback/read-failed';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { ExportFormat } from '../shared/list/export-address';
import { ListExport } from '../shared/list/list-export';
import type { EmptyState } from '../shared/list/list-types';
import { STOCK_VALUATION_LIST } from './inventory-forms';
import type { StockValuationLine } from './inventory-types';

/**
 * What the stock is worth: each product at the weighted average of what came in, and the total. Stock whose cost is not
 * known is counted apart and adds nothing, so the total is never a guess. Only someone who may read what things cost
 * sees it. A table of money, it is the shared list, sorted, searched and taken out as a file as every such table is.
 */
@Component({
  selector: 'app-stock-valuation-page',
  imports: [
    RefusalPipe,
    ReadFailed,
    PageTabs,
    TranslatePipe,
    AmountPipe,
    DataList,
    DataListCell,
    ListExport,
    QuantityPipe,
  ],
  templateUrl: './stock-valuation-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class StockValuationPage {
  protected readonly tabs = INVENTORY_TABS;
  private readonly facade = inject(InventoryFacade);
  private readonly auth = inject(AuthFacade);
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly list = STOCK_VALUATION_LIST;
  protected readonly rowTestId = (line: StockValuationLine): string =>
    `stock-valuation-${line.productReference}`;
  /** Stock is valued only once it came in: there is nothing to create here, so the empty list offers no action. */
  protected readonly emptyState: EmptyState = {
    icon: 'inventory_2',
    title: 'inventory.valuation.none',
  };
  protected readonly valuation = this.facade.valuation;
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly readFailed = this.facade.readFailed;
  /** A failed read with no line to show: the list says it in place of its rows, so the page's own line stands aside. */
  protected readonly listSaysFailure = computed(
    () => this.readFailed() && this.valuation()?.lines.length === 0,
  );
  protected readonly failure = computed(() => readFailureOf(this.error()));
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly mayRead = computed(() => this.auth.hasPermission('product.cost.read'));
  /** Whether some stock has no known cost, which the total leaves out. */
  protected readonly hasUnvalued = computed(
    () => this.valuation()?.lines.some((line) => Number(line.unvaluedQuantity) !== 0) ?? false,
  );

  constructor() {
    effect(() => {
      const companyId = this.company()?.id;
      if (companyId && this.mayRead()) untracked(() => void this.facade.loadValuation(companyId));
    });
    // A receipt, a sale or a cost changed by a teammate changes what the stock is worth, a unit's name how it is said.
    this.live.reloadOn(
      ['stock', 'delivery_note', 'invoice', 'product', 'unit'],
      async () => {
        const companyId = this.company()?.id;
        if (companyId && this.mayRead()) await this.facade.loadValuation(companyId);
      },
      this.destroyRef,
    );
  }

  /** The valuation as a file, every product's line as the screen shows it, read with the same two rights. */
  protected readonly exporter = computed(() => {
    const companyId = this.company()?.id;
    return companyId && this.mayRead()
      ? (format: ExportFormat) => this.facade.exportValuationUrl(companyId, format)
      : null;
  });

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId && this.mayRead()) void this.facade.loadValuation(companyId);
  }
}
