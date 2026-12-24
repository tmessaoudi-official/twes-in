// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  afterNextRender,
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  ElementRef,
  inject,
  Injector,
  type OnInit,
  signal,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { Router } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../../auth/auth-facade';
import { isBareKeystroke } from '../../shared/actions/shortcuts';
import { PickField, type PickOption } from '../../shared/form/pick-field';
import { FormatFacade } from '../../shared/i18n/format-facade';
import { ScanOffers } from '../../shared/scan/scan-offers';
import { ProductsApi, ProductsRefused } from '../products-api';
import type { ProductScan, ProductsError } from '../products-types';
import { ProductThumbnail } from '../photos/product-thumbnail';
import type { ProductOnViewRef } from '../product-on-view';
import type { IconName } from '../../shared/icons/icons';
import { ReadFailed } from '../../shared/feedback/read-failed';
import { UnofferedProducts } from '../../shared/unoffered/unoffered-products';
import { RefusalPipe } from '../../shared/errors/refusal-pipe';
import type { UnknownRefusal } from '../../shared/errors/unknown-refusal';
import { failureOf } from '../../shared/errors/unknown-refusal-api';

export interface ProductScanCardData {
  /** What the scanner read, as it came. */
  readonly code: string;
  /** The product whose page is on view, which a code nobody holds is offered to first; null elsewhere. */
  readonly onView?: ProductOnViewRef | null;
}

interface ScanAction {
  readonly id:
    | 'here'
    | 'sheet'
    | 'codes'
    | 'movements'
    | 'invoice'
    | 'delivery_note'
    | 'quote'
    | 'create'
    | 'attach'
    | 'search';
  /** The one key that runs it; Enter always runs the first. */
  readonly key: string;
  readonly icon: IconName;
  /** Where it goes; none for what happens in the card itself. */
  readonly url: string | null;
}

/**
 * What a scan on a page with no field focused opens (docs/SPEC.md § 7, 2026-09-23 01:10): the product the code names,
 * what the code counts and what a GS1 scan carried, and one key to each place a person holding it goes next — its
 * sheet, its codes, its movements, or a new invoice or delivery note that starts with it (docs/SPEC.md § 7, 2026-09-23
 * 09:45, slice 2). A code nobody holds offers first to create the product it names, then to add the code to a product
 * that exists, then the catalogue searched for it.
 */
@Component({
  selector: 'app-product-scan-card',
  imports: [
    RefusalPipe,
    ReadFailed,
    MatButtonModule,
    MatIconModule,
    TranslatePipe,
    PickField,
    ProductThumbnail,
  ],
  templateUrl: './product-scan-card.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { '(keydown)': 'onKeydown($event)' },
})
export class ProductScanCard implements OnInit {
  private readonly data = inject<ProductScanCardData>(MAT_DIALOG_DATA);
  private readonly dialog = inject(MatDialogRef<ProductScanCard>);
  private readonly api = inject(ProductsApi);
  private readonly auth = inject(AuthFacade);
  private readonly router = inject(Router);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly injector = inject(Injector);
  private readonly offers = inject(ScanOffers);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly format = inject(FormatFacade);

  protected readonly code = this.data.code;
  /** The product whose page is on view (docs/SPEC.md § 7, 2026-09-25 10:13), or null. */
  protected readonly onView = this.data.onView ?? null;
  /** What an action's label names: the product on view, for « Ajouter à … ». */
  protected readonly labelParams = { reference: this.onView?.reference ?? '' };
  /** Undefined while the API is asked, null when no product holds the code. */
  protected readonly scan = signal<ProductScan | null | undefined>(undefined);
  protected readonly failed = signal<ProductsError | UnknownRefusal | null>(null);
  /** Whether the picker of the product to add the code to is open. */
  protected readonly attaching = signal(false);

  private destroyed = false;
  /** Takes back what a lent phone was offered; nothing while the code is still looked up. */
  private withdraw: () => void = () => undefined;

  constructor() {
    this.destroyRef.onDestroy(() => {
      this.destroyed = true;
      this.withdraw();
    });
  }

  protected readonly actions = computed((): readonly ScanAction[] => {
    const scan = this.scan();
    if (scan === undefined) return [];
    const code = encodeURIComponent(this.code);
    if (scan === null) {
      const actions: ScanAction[] = [];
      if (this.auth.hasPermission('product.write')) {
        // On a product's page the code most likely belongs to that product: listed on its codes, saved from there.
        if (this.onView !== null) {
          actions.push({
            id: 'here',
            key: 'p',
            icon: 'add_link',
            url: `/products/${encodeURIComponent(this.onView.id)}?tab=codes&add=${code}`,
          });
        }
        actions.push(
          { id: 'create', key: 'n', icon: 'add', url: `/products/new?barcode=${code}` },
          { id: 'attach', key: 'a', icon: 'add_link', url: null },
        );
      }
      actions.push({ id: 'search', key: 'r', icon: 'search', url: `/products?q=${code}` });
      return actions;
    }
    const id = encodeURIComponent(scan.productId);
    const actions: ScanAction[] = [
      { id: 'sheet', key: 'f', icon: 'description', url: `/products/${id}` },
      { id: 'codes', key: 'c', icon: 'barcode', url: `/products/${id}?tab=codes` },
    ];
    if (this.auth.hasModule('inventory') && this.auth.hasPermission('stock.read')) {
      actions.push({
        id: 'movements',
        key: 'm',
        icon: 'swap_vert',
        url: `/stock/movements?productId=${id}`,
      });
    }
    // A new document starts with the scan itself, so a pack's count and the till's rule apply as on any draft.
    if (
      scan.isActive &&
      this.auth.hasModule('invoices') &&
      this.auth.hasPermission('invoice.write')
    ) {
      actions.push({
        id: 'invoice',
        key: 'i',
        icon: 'receipt_long',
        url: `/invoices/new?scan=${code}`,
      });
    }
    if (
      scan.isActive &&
      this.auth.hasModule('delivery_notes') &&
      this.auth.hasPermission('delivery_note.write')
    ) {
      actions.push({
        id: 'delivery_note',
        key: 'l',
        icon: 'local_shipping',
        url: `/delivery-notes/new?scan=${code}`,
      });
    }
    if (scan.isActive && this.auth.hasModule('quotes') && this.auth.hasPermission('quote.write')) {
      actions.push({
        id: 'quote',
        key: 'd',
        icon: 'request_quote',
        url: `/quotes/new?scan=${code}`,
      });
    }
    return actions;
  });

  async ngOnInit(): Promise<void> {
    await this.read();
  }

  /** « Réessayer »: the code looked up again, as on opening. */
  protected readAgain(): void {
    this.failed.set(null);
    this.scan.set(undefined);
    void this.read();
  }

  private async read(): Promise<void> {
    const companyId = this.auth.me()?.company?.id;
    if (companyId === undefined) return;
    try {
      // answer-order: one code a card, looked up again only after its first answer failed.
      this.scan.set(await this.api.scan(companyId, this.code));
    } catch (error) {
      this.failed.set(error instanceof ProductsRefused ? error.code : failureOf(error));
      return;
    }
    // Closed while the code was looked up: a phone is not offered the choices of a card no longer there.
    if (!this.destroyed) this.offerToAPhone();
  }

  /**
   * What a phone lent as a scanner shows of this card (docs/SPEC.md § 7, 2026-09-23 09:45, slice 4): the product with a
   * unit's customer price, and the card's own buttons, each of which a tap on the phone presses here.
   */
  private offerToAPhone(): void {
    const scan = this.scan();
    if (scan === undefined) return;
    const found = scan !== null;
    this.withdraw = this.offers.offer({
      code: this.code,
      message: !found
        ? 'scan.phone.unknown'
        : scan.isActive
          ? 'scan.phone.found'
          : 'scan.phone.retired',
      params: found
        ? { name: scan.name }
        : this.onView === null
          ? { code: this.code }
          : { code: this.code, reference: this.onView.reference },
      product: found ? { name: scan.name, unitPrice: scan.unitPriceGross } : null,
      choices: this.actions().map((action) => ({
        id: action.id,
        label: `products.scan.actions.${action.id}`,
      })),
      choose: (id) => {
        const action = this.actions().find((candidate) => candidate.id === id);
        if (action !== undefined) this.run(action);
      },
    });
  }

  protected onKeydown(event: KeyboardEvent): void {
    // What is typed into the picker is the search, not a key of the card. Not `isTypingTarget`: the card is itself
    // in an overlay, which that check counts as typing.
    const field =
      event.target instanceof Element &&
      event.target.closest('input, textarea, select, [contenteditable]') !== null;
    if (!isBareKeystroke(event) || field) return;
    const actions = this.actions();
    const action =
      event.key === 'Enter'
        ? actions[0]
        : actions.find((candidate) => candidate.key === event.key.toLowerCase());
    if (action === undefined) return;
    event.preventDefault();
    this.run(action);
  }

  protected run(action: ScanAction): void {
    if (this.destroyed) return;
    if (action.url === null) {
      this.attaching.set(true);
      afterNextRender(
        () =>
          this.host.nativeElement
            .querySelector<HTMLInputElement>('[data-testid="product-scan-attach"]')
            ?.focus(),
        { injector: this.injector },
      );
      return;
    }
    this.dialog.close();
    void this.router.navigateByUrl(action.url);
  }

  /** Why the products the code may be added to found nothing: the products switched off that the words match. */
  protected readonly explainProducts = inject(UnofferedProducts).deactivatedExplainer((words) => {
    const companyId = this.auth.me()?.company?.id;
    return companyId === undefined
      ? Promise.resolve(null)
      : this.api.countDeactivated(companyId, words);
  });

  /** The products the code may be added to: those still sold, found by their words. */
  protected readonly searchProducts = async (words: string): Promise<readonly PickOption[]> => {
    const companyId = this.auth.me()?.company?.id;
    if (companyId === undefined) return [];
    const page = await this.api.products(companyId, {
      page: 1,
      itemsPerPage: 10,
      q: words,
      kinds: [],
      trackings: [],
      categoryIds: [],
      isActive: true,
      toCheck: null,
      checkReasons: [],
      intervals: {},
      order: null,
    });
    return page.rows.map((row) => ({ id: row.id, code: row.reference, name: row.name }));
  };

  /** The code goes onto the chosen product's codes, where the person sets its role and saves it. */
  protected attachTo(option: PickOption | null): void {
    if (option === null) return;
    this.dialog.close();
    void this.router.navigateByUrl(
      `/products/${encodeURIComponent(option.id)}?tab=codes&add=${encodeURIComponent(this.code)}`,
    );
  }
}
