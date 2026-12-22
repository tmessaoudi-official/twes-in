// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  OnInit,
  signal,
  untracked,
} from '@angular/core';
import { LiveChanges } from '../shared/realtime/live-changes';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatMenuModule } from '@angular/material/menu';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { AmountPipe } from '../shared/i18n/format-pipes';
import { DataList, DataListCell, DataListSelection } from '../shared/list/data-list';
import type { ExportFormat } from '../shared/list/export-address';
import { ListExport } from '../shared/list/list-export';
import { filterValues } from '../shared/list/list-filters';
import { StatusBadge } from '../shared/ui/status-badge';
import type { EmptyState, ListPickSource, ListQuery } from '../shared/list/list-types';
import { RecordDeletes } from '../shared/records/record-deletes';
import {
  categoryLabels,
  type ProductListRow,
  productListRows,
  productSearch,
  productsList,
} from './product-forms';
import { ProductsFacade } from './products-facade';
import { ProductBulk } from './product-bulk';
import { ProductThumbnail } from './photos/product-thumbnail';
import { PageTabs } from '../shared/ui/page-tabs';
import { PRODUCTS_TABS } from './products-nav';
import type { ProductSearch } from './products-types';
import { FormatFacade } from '../shared/i18n/format-facade';
import { typedText } from '../shared/form/typed-text';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { UnreadParts } from '../shared/feedback/unread-parts';
import { keyName } from '../shared/actions/shortcuts-sheet';
import { SettingsFacade } from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';

/** A file taken out of the list: the products, or who each is bought from, in either format. */
type ProductsFile = ExportFormat | `vendors_${ExportFormat}`;

/** The products of the company being worked in, with a hidden column per custom field of theirs. */
@Component({
  selector: 'app-products-page',
  imports: [
    RefusalPipe,
    UnreadParts,
    PageTabs,
    MatButtonModule,
    MatIconModule,
    MatMenuModule,
    RouterLink,
    TranslatePipe,
    AmountPipe,
    DataList,
    DataListCell,
    DataListSelection,
    ListExport,
    ProductBulk,
    ProductThumbnail,
    StatusBadge,
  ],
  templateUrl: './products-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ProductsPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly tabs = PRODUCTS_TABS;
  private readonly facade = inject(ProductsFacade);
  private readonly auth = inject(AuthFacade);
  /** The person's key for a new product, named on the button: N opens it from this list. */
  protected readonly newKey = computed(() => this.keys().new);
  protected readonly keyName = keyName;
  private readonly keys = inject(SettingsFacade).value(PRESENTATION.shortcuts);
  private readonly format = inject(FormatFacade);
  private readonly deletes = inject(RecordDeletes);
  /** Whether the person reads a margin as a share of the price or of the cost. */
  protected readonly marginBasis = inject(SettingsFacade).value(PRESENTATION.marginBasis);

  /** Rows are selected for what the selection bar offers on them: their labels on one sheet, and a merge. */
  protected readonly list = computed(() => ({
    ...productsList(
      this.facade.customFields(),
      this.offeredReasons() ?? [],
      this.auth.hasPermission('product.cost.read'),
      this.marginBasis(),
    ),
    selection: { countKey: 'products.selected' },
  }));
  /** The rows ticked on the page shown, by id: what the selection bar's actions act on. */
  protected readonly selected = signal<readonly string[]>([]);
  protected readonly merging = signal(false);
  protected readonly rows = computed(() =>
    productListRows(this.facade.products(), this.facade.categories(), this.facade.options()),
  );
  protected readonly total = this.facade.total;
  protected readonly scale = computed(() => this.facade.options()?.currencyScale ?? null);
  /** A margin's share of the price as the screen writes decimals, its sign kept. */
  protected readonly decimal = (value: string): string => this.format.decimal(value);
  protected readonly error = this.facade.error;
  protected readonly unreadParts = this.facade.unreadParts;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'inventory_2',
    title: 'products.none',
    sentence: 'products.none_sentence',
    action: {
      id: 'create',
      label: 'products.add',
      icon: 'add',
      link: ['/products/new'],
      shown: this.mayWrite() && this.company() !== null,
    },
  }));
  protected readonly mayWrite = computed(() => this.auth.hasPermission('product.write'));
  /** Only a writer can take a merge back, so nobody else is offered one its toast could not undo. */
  protected readonly mayRemove = computed(
    () => this.mayWrite() && this.auth.hasPermission('product.remove'),
  );
  /** Who a product is bought from is read and written with the product, while the company keeps vendors. */
  protected readonly keepsVendors = computed(() => this.auth.hasModule('vendors'));
  /** What a product was bought for is a cost, read only by whoever may read costs, as the API offers the file. */
  protected readonly mayReadCost = computed(() => this.auth.hasPermission('product.cost.read'));
  protected readonly rowTestId = (row: ProductListRow): string => `product-${row.reference}`;
  /** Where the list's category filter searches: the categories already read, each named by its path. */
  protected readonly pickSources: Readonly<Record<string, ListPickSource>> = {
    category: {
      search: async (words) => {
        const wanted = typedText(words).toLocaleLowerCase();
        return this.categoryChoices().filter((each) =>
          each.name.toLocaleLowerCase().includes(wanted),
        );
      },
      byIds: async (ids) => this.categoryChoices().filter((each) => ids.includes(each.id)),
    },
  };
  private categoryChoices() {
    return [...categoryLabels(this.facade.categories())].map(([id, name]) => ({
      id,
      code: '',
      name,
    }));
  }

  /** What « À vérifier » may say to this reader here; null until the product options are read. */
  private readonly offeredReasons = computed(() => this.facade.options()?.checkReasons ?? null);
  /** What the list last asked for, as the list said it: asked again once the reasons it may name are known. */
  private query: ListQuery | null = null;
  /** The page the list shows last asked for; a change elsewhere reads it again. */
  private search: ProductSearch | null = null;
  private readonly searched = signal<ProductSearch | null>(null);
  /** What the list shows now, as a file: null until the list has asked for its first page. */
  protected readonly exporter = computed(() => {
    const companyId = this.company()?.id;
    const search = this.searched();
    return companyId && search !== null
      ? (file: ProductsFile) => {
          switch (file) {
            case 'vendors_csv':
              return this.facade.vendorsExportUrl(companyId, search, 'csv');
            case 'vendors_xlsx':
              return this.facade.vendorsExportUrl(companyId, search, 'xlsx');
            default:
              return this.facade.exportUrl(companyId, search, file);
          }
        }
      : null;
  });
  /** The files « Exporter » makes of the list: the products, and who each is bought from while the company keeps vendors. */
  protected readonly files = computed<readonly ProductsFile[]>(() =>
    this.keepsVendors() ? ['csv', 'xlsx', 'vendors_csv', 'vendors_xlsx'] : ['csv', 'xlsx'],
  );

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      this.live.reloadOn(
        ['product', 'product_category', 'custom_field', 'unit', 'tax_component', 'stock'],
        () => this.reload(companyId),
        this.destroyRef,
      );
      await this.facade.loadListContext(companyId);
    }
  }

  /**
   * Merges the products ticked into the one the person keeps; the others stay, switched off and pointing at it, for
   * what already names them, their stock going to it. The dialog first says, from the API, what moves and what stays.
   */
  protected async merge(): Promise<void> {
    const companyId = this.company()?.id;
    const ids = this.selected();
    if (!companyId || ids.length < 2 || this.merging()) return;
    this.merging.set(true);
    try {
      if (
        await this.deletes.offerMergeOf(companyId, 'product', ids, {
          settings: true,
          aliased: true,
        })
      ) {
        this.selected.set([]);
      }
    } finally {
      this.merging.set(false);
    }
  }

  constructor() {
    // A list opened from a link naming what is lacking asks before the reasons it may name are read: it asks again then.
    effect(() => {
      const offered = this.offeredReasons();
      untracked(() => {
        const query = this.query;
        if (
          offered !== null &&
          query !== null &&
          filterValues(query.filters['checkReason']).length > 0
        ) {
          this.onQuery(query);
        }
      });
    });
  }

  protected onQuery(query: ListQuery): void {
    const companyId = this.company()?.id;
    if (!companyId) return;
    this.query = query;
    this.search = productSearch(query, this.offeredReasons() ?? []);
    this.searched.set(this.search);
    void this.facade.loadPage(companyId, this.search);
  }

  private async reload(companyId: string): Promise<void> {
    await Promise.all([
      this.facade.loadListContext(companyId),
      this.search === null ? Promise.resolve() : this.facade.loadPage(companyId, this.search),
    ]);
  }
}
