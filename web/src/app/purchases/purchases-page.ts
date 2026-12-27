// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  OnInit,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { keyName } from '../shared/actions/shortcuts-sheet';
import type { PickAsked } from '../shared/form/pick-api';
import { AmountPipe, DayPipe } from '../shared/i18n/format-pipes';
import { DataList, DataListCell } from '../shared/list/data-list';
import type {
  EmptyState,
  ListFacetCounts,
  ListPickSource,
  ListQuery,
} from '../shared/list/list-types';
import { LiveChanges } from '../shared/realtime/live-changes';
import { SettingsFacade } from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';
import type { StatusTone } from '../shared/theme/accent-theme';
import { withdrawn } from '../shared/theme/lifecycle-tones';
import { StatusBadge } from '../shared/ui/status-badge';
import { purchaseOrderSearch, purchasesList, shownOrderStatus } from './purchase-order-forms';
import { PurchasesFacade } from './purchases-facade';
import {
  PURCHASE_ORDER_STATUS_STAGES,
  PURCHASE_ORDER_STATUS_TONES,
  type PurchaseOrderSearch,
  type PurchaseOrderShownStatus,
} from './purchases-types';
import { RefusalPipe } from '../shared/errors/refusal-pipe';

/** The orders the company being worked in sent, or is drafting, to its vendors. */
@Component({
  selector: 'app-purchases-page',
  imports: [
    RefusalPipe,
    MatButtonModule,
    RouterLink,
    TranslatePipe,
    AmountPipe,
    DayPipe,
    DataList,
    DataListCell,
    StatusBadge,
  ],
  templateUrl: './purchases-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PurchasesPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly facade = inject(PurchasesFacade);
  private readonly auth = inject(AuthFacade);

  /** What an order comes to is shown only to a reader of costs, as the API answers it. */
  protected readonly list = computed(() =>
    purchasesList(this.auth.hasPermission('product.cost.read')),
  );
  /** A list cell's row is untyped, so the tone is looked up through a typed function. */
  protected readonly struckOf = (status: PurchaseOrderShownStatus): boolean =>
    withdrawn(PURCHASE_ORDER_STATUS_STAGES[status]);
  protected readonly toneOf = (status: PurchaseOrderShownStatus): StatusTone =>
    PURCHASE_ORDER_STATUS_TONES[status];
  protected readonly shownOf = shownOrderStatus;
  protected readonly rows = this.facade.orders;
  protected readonly total = this.facade.total;
  protected readonly error = this.facade.error;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'shopping_cart',
    title: 'purchases.none',
    sentence: 'purchases.none_sentence',
    action: {
      id: 'create',
      label: 'nav.new_purchase',
      icon: 'add',
      link: ['/purchases/new'],
      shown: this.mayWrite() && this.company() !== null,
    },
  }));
  protected readonly mayWrite = computed(() => this.auth.hasPermission('purchase.write'));
  protected readonly rowTestId = (row: { id: string }): string => `purchase-order-${row.id}`;
  /** What each status chip would list, as the API counted it. */
  protected readonly facetCounts = computed((): ListFacetCounts | null => {
    const counts = this.facade.statusCounts();
    return counts === null ? null : { status: { total: counts.all, options: counts.statuses } };
  });
  /** Where the « Filtres » panel finds a vendor to narrow by, and names the ones an address holds. */
  protected readonly pickSources: Readonly<Record<string, ListPickSource>> = {
    vendor: {
      search: (words) => this.pickVendors({ words }),
      byIds: (ids) => this.pickVendors({ ids }),
    },
  };
  /** The person's key for a new order, named on the button. */
  protected readonly newKey = computed(() => this.keys().new);
  protected readonly keyName = keyName;
  private readonly keys = inject(SettingsFacade).value(PRESENTATION.shortcuts);

  /** What the list last asked the API for; the page is not read until the list has said what it wants. */
  private search: PurchaseOrderSearch | null = null;

  ngOnInit(): void {
    const companyId = this.company()?.id;
    if (companyId) {
      // A receipt is recorded on its order, a vendor renamed shows on its drafts, and the company's days of grace say
      // which orders read « En retard ».
      this.live.reloadOn(
        ['purchase_order', 'vendor', 'setting'],
        () => this.reload(companyId),
        this.destroyRef,
      );
    }
  }

  protected onQuery(query: ListQuery): void {
    const companyId = this.company()?.id;
    if (!companyId) return;
    this.search = purchaseOrderSearch(query);
    void this.facade.loadPage(companyId, this.search);
    void this.facade.loadStatusCounts(companyId, this.search);
  }

  private async pickVendors(asked: PickAsked) {
    const companyId = this.company()?.id;
    if (!companyId) return [];
    const found = await this.facade.pickVendors(companyId, asked);
    return (
      found?.map((vendor) => ({ id: vendor.id, code: vendor.number, name: vendor.name })) ?? null
    );
  }

  private async reload(companyId: string): Promise<void> {
    if (this.search === null) return;
    await Promise.all([
      this.facade.loadPage(companyId, this.search),
      this.facade.loadStatusCounts(companyId, this.search),
    ]);
  }
}
