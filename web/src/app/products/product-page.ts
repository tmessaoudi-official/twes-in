// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  DOCUMENT,
  effect,
  inject,
  input,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { withdrawnChoices } from '../shared/custom-fields/custom-fields';
import { DescriptorForm, type PickSource } from '../shared/form/descriptor-form';
import type { PickOption } from '../shared/form/pick-field';
import { FirstSave } from '../shared/form/kept/first-save';
import { liveRecord } from '../shared/form/live-record';
import { RecordChanged } from '../shared/form/record-changed';
import { keptForm } from '../shared/form/kept/kept-form';
import type { FormValues } from '../shared/form/form-types';
import type { FormGroup } from '@angular/forms';
import { AddToDocuments } from '../shared/documents/add-to-documents';
import { PRODUCTS_ADD_TO } from './add-to-kinds';
import { ArticleDefaults } from './articles/article-defaults';
import { PriceCalculator } from './pricing/price-calculator';
import { ProductBarcodesSection } from './barcodes/product-barcodes';
import { ProductHomes } from './homes/product-homes-facade';
import { ProductHomesSection } from './homes/product-homes';
import { ProductReorderPoints } from './homes/product-reorder-points-facade';
import { ProductReorderPointsSection } from './homes/product-reorder-points';
import { ProductCostHistory } from './pricing/product-cost-history-facade';
import { ProductCostHistorySection } from './pricing/product-cost-history';
import { ProductPriceReviewNotice } from './pricing/product-price-review';
import { CheckPanel, type CheckItem } from '../shared/check/check-panel';
import type { PriceReviewDecision, ProductRow, ProductVendor } from './products-types';
import { FormatFacade } from '../shared/i18n/format-facade';
import { RecordHistory } from '../activity/record-history';
import { ProductSubstitutes } from './substitutes/product-substitutes-facade';
import { ProductPhotos } from './photos/product-photos-facade';
import { ProductPhotosSection } from './photos/product-photos';
import { ProductThumbnail } from './photos/product-thumbnail';
import { ProductSubstitutesSection } from './substitutes/product-substitutes';
import { productForm, productInput, productValues } from './product-forms';
import { ProductsFacade } from './products-facade';
import { ProductOnView } from './product-on-view';
import { Feedback } from '../shared/feedback/feedback';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { revertToSaved, unsavedChanges } from '../shared/form/dirty-count';
import { ScreenActions } from '../shared/actions/screen-actions';
import { RecordDeletes } from '../shared/records/record-deletes';
import type { ScreenAction } from '../shared/actions/screen-action';
import { movementAddress } from '../inventory/inventory-types';
import { RecordBar } from '../shared/form/record-bar';
import { MatTabsModule } from '@angular/material/tabs';
import { StickyHeaderSize } from '../shared/ui/sticky-header-size';
import { tabOnAddress } from '../shared/ui/tab-address';
import { typedText } from '../shared/form/typed-text';
import { ReadFailed } from '../shared/feedback/read-failed';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { SettingsFacade } from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';

/** One product: a new one to fill in, or an existing one to revise. */
@Component({
  selector: 'app-product-page',
  imports: [
    RefusalPipe,
    ReadFailed,
    StickyHeaderSize,
    MatButtonModule,
    MatCardModule,
    RouterLink,
    TranslatePipe,
    DescriptorForm,
    MatTabsModule,
    RecordBar,
    RecordChanged,
    ArticleDefaults,
    ProductHomesSection,
    ProductReorderPointsSection,
    ProductSubstitutesSection,
    ProductCostHistorySection,
    ProductPriceReviewNotice,
    CheckPanel,
    RecordHistory,
    ProductBarcodesSection,
    ProductPhotosSection,
    ProductThumbnail,
    PriceCalculator,
  ],
  templateUrl: './product-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  // Its own instance per product screen: what one product's homes are is not shared state.
  providers: [
    ProductHomes,
    ProductReorderPoints,
    ProductSubstitutes,
    ProductCostHistory,
    ProductPhotos,
    ...PRODUCTS_ADD_TO,
  ],
})
export class ProductPage {
  private readonly facade = inject(ProductsFacade);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);
  /** Whether the person reads a margin as a share of the price or of the cost: the price review and the calculator say it so. */
  protected readonly marginBasis = inject(SettingsFacade).value(PRESENTATION.marginBasis);
  private readonly router = inject(Router);
  private readonly deletes = inject(RecordDeletes);
  private readonly format = inject(FormatFacade);

  /** Bound from the route parameter by withComponentInputBinding(); absent on `products/new`. */
  readonly productId = input<string | undefined>(undefined);
  /** `?barcode=` on a new product: the code a scan card found nobody holding, listed on its codes once it exists. */
  readonly barcode = input<string | undefined>(undefined);
  /** `?add=` on a product: a code a scan card sent to be added, listed on its codes waiting to be saved. */
  readonly add = input<string | undefined>(undefined);

  private readonly document = inject(DOCUMENT);
  private readonly addTo = inject(AddToDocuments);
  protected readonly id = computed(() => this.productId() ?? null);
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly readFailed = this.facade.readFailed;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly mayWrite = computed(() => this.auth.hasPermission('product.write'));
  protected readonly mayRemove = computed(() => this.auth.hasPermission('product.remove'));
  /** What the form offers as a field is typed: the substitution groups the company's products already carry. */
  protected readonly suggestions = computed(() => ({
    substitutionGroup: this.facade.substitutionGroups(),
  }));

  /** Null while a new product is filled in; undefined until the product asked for has been read. */
  protected readonly current = computed(() => {
    const id = this.id();
    if (id === null) return null;
    const product = this.facade.product();
    return product?.id === id ? product : undefined;
  });
  /** What the product lacks, as « À vérifier » names each reason on its page. */
  protected readonly checkItems = computed<readonly CheckItem[]>(
    () =>
      this.current()?.checkReasons.map((reason) => ({
        id: reason,
        key: `check.reasons.${reason}`,
      })) ?? [],
  );
  /** The product kept when this one was merged into it: this one stays only for what already names it. */
  protected readonly mergedAway = computed(() => this.current()?.mergedInto ?? null);
  /** A product merged away is kept as it was, whoever looks at it. */
  protected readonly editable = computed(() => this.mayWrite() && this.mergedAway() === null);
  /** How many units each of the product's packs holds, for the calculator's price per pack; none before it is saved. */
  protected readonly packCounts = computed(
    () =>
      this.current()
        ?.barcodes.filter((code) => code.role === 'pack')
        .map((code) => code.quantity) ?? [],
  );
  /** The tabs drawn, in the page's order; all but the record's wait for the product. A scan's card opens `codes`. */
  protected readonly tabs = tabOnAddress(
    computed(() => [
      'record',
      ...(this.current() != null ? ['codes', 'photos'] : []),
      ...(this.homesOf() !== null ? ['homes'] : []),
      ...(this.costsOf() !== null ? ['costs'] : []),
      ...(this.defaultsSubject() !== null ? ['defaults'] : []),
      ...(this.historyOf() !== null ? ['history'] : []),
    ]),
  );
  /** The cost is read by whoever holds product.cost.read. */
  protected readonly showsCost = computed(() => this.auth.hasPermission('product.cost.read'));
  /**
   * The margin a receipt moved under the price, until someone settles it; the API sends it to cost readers only. Shown
   * once the options say the currency its amounts are written in and how many decimals it counts.
   */
  protected readonly priceReview = computed(() =>
    this.facade.options() === null ? null : (this.current()?.priceReview ?? null),
  );
  protected readonly currencyScale = computed(() => this.facade.options()?.currencyScale ?? 2);
  protected readonly currency = computed(() => this.facade.options()?.currency ?? '');
  private readonly gallery = inject(ProductPhotos);
  /**
   * The main photo beside the title: the gallery's once it is read here, which says a photo added or put first before
   * the product itself is read again, else the one the product was read with.
   */
  protected readonly mainPhotoId = computed(() => {
    const current = this.current();
    if (!current) return null;
    return this.gallery.loadedFor() === current.id
      ? (this.gallery.main()?.id ?? null)
      : current.mainPhotoId;
  });
  protected readonly photosPerProduct = computed(
    () => this.facade.options()?.photosPerProduct ?? null,
  );
  protected readonly photoMaxBytes = computed(() => this.facade.options()?.photoMaxBytes ?? null);
  /** Who it is bought from is named while the company keeps a vendor book; without it, the product keeps its own. */
  protected readonly showsVendors = computed(() => this.auth.hasModule('vendors'));
  /** The unit, the taxes and the withdrawn choices the product has, by themselves: one read again with the same must not draw its form again. */
  private readonly heldChoices = computed(
    () => {
      const current = this.current();
      return current
        ? {
            unitId: current.unitId,
            unitName: current.unitName,
            defaultTaxComponentIds: current.defaultTaxComponentIds,
            withdrawnChoices: withdrawnChoices(this.facade.customFields(), current.customFields),
          }
        : null;
    },
    {
      equal: (a, b) =>
        a?.unitId === b?.unitId &&
        a?.unitName === b?.unitName &&
        a?.defaultTaxComponentIds.join() === b?.defaultTaxComponentIds.join() &&
        JSON.stringify(a?.withdrawnChoices) === JSON.stringify(b?.withdrawnChoices),
    },
  );
  protected readonly descriptor = computed(() => {
    const options = this.facade.options();
    return options === null
      ? null
      : productForm(
          options,
          this.facade.categories(),
          this.facade.customFields(),
          {
            cost: this.showsCost(),
            newProduct: this.id() === null,
            vendors: this.showsVendors(),
            held: this.heldChoices(),
          },
          this.facade.unreadParts(),
        );
  });
  /** The vendor book searched while naming who it is bought from, and the vendors it names as the product says them. */
  protected readonly pickers = computed((): Record<string, PickSource> => {
    if (!this.showsVendors()) return {};
    return {
      vendorIds: {
        search: (words) => this.searchVendors(words),
        searchable: this.editable(),
        value: null,
        values: (this.current()?.vendors ?? []).map(vendorPick),
      },
    };
  });
  /**
   * The reference a new product would be given if it were saved now, shown in its field so it can be kept or changed
   * (docs/SPEC.md § 7, 2026-09-17 (3)); null until the API said it, and on an existing product.
   */
  private readonly proposal = signal<string | null>(null);
  /**
   * Whether the proposal shown was taken when the form opened (article.reference_reserved_on_open), so the save keeps it
   * as shown rather than asking for the next free one.
   */
  private readonly proposalReserved = signal(false);
  /**
   * The number this new product's form reserved, and the company it is of: kept while the form is rebuilt over equal
   * data, so one form spends one number, and sent again when the category changes to write it that category's way.
   */
  private reserved: { companyId: string; number: number } | null = null;
  /** One form per product: what it offers, and each save here or elsewhere, comes into it. */
  protected readonly form = keptForm({
    id: () => {
      const current = this.current();
      return current === undefined ? null : (current?.id ?? 'new');
    },
    descriptor: this.descriptor,
    values: () => {
      const options = this.facade.options();
      const current = this.current();
      return options === null || current === undefined
        ? null
        : productValues(
            current,
            options,
            this.facade.customFields(),
            this.facade.defaultUnitCode(),
            this.facade.defaultTracking(),
          );
    },
  });

  /** The saved version the form stands on, and what another person's save changed in it. */
  protected readonly sync = liveRecord({
    // Its homes and reorder points are audited under kinds of their own and shown beside the form, which their change moves.
    kind: ['product', 'product_home_location', 'product_reorder_point'],
    // A unit switched off is in no list of units: its name is the one read with the product. A tax's is the options',
    // read with it. The categories and the company's own fields are offered beside them, on a new product too.
    readsAgainOn: ['unit', 'tax_component', 'product_category', 'custom_field'],
    id: this.id,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      const id = this.id();
      if (companyId) await this.facade.loadProduct(companyId, id);
    },
    saved: () => {
      const current = this.current();
      const options = this.facade.options();
      return current && options
        ? productValues(
            current,
            options,
            this.facade.customFields(),
            this.facade.defaultUnitCode(),
            this.facade.defaultTracking(),
          )
        : null;
    },
    version: () => this.current()?.version ?? null,
  });

  /** What the form holds that the API has not been told yet; the bar beside the title shows it. */
  protected readonly savedValues = computed(() => {
    const current = this.current();
    const options = this.facade.options();
    if (current === null && options !== null) {
      // A new product is measured against what it opened with, the reference proposed included: a form nobody touched
      // has nothing unsaved, and leaving it asks nothing.
      const proposal = this.proposal();
      return proposal === null
        ? null
        : {
            ...productValues(
              null,
              options,
              this.facade.customFields(),
              this.facade.defaultUnitCode(),
              this.facade.defaultTracking(),
            ),
            reference: proposal,
          };
    }
    return current && options
      ? productValues(
          current,
          options,
          this.facade.customFields(),
          this.facade.defaultUnitCode(),
          this.facade.defaultTracking(),
        )
      : null;
  });
  protected readonly changes = unsavedChanges(this.form, this.savedValues);

  /** The saved product whose « Historique » may be read, for a reader of the activity journal. */
  protected readonly historyOf = computed(() => {
    const current = this.current();
    return current && this.auth.hasPermission('audit.read') ? current.id : null;
  });
  /** The saved product whose cost history may be read: where the cost itself is shown, so never to a customer looking on. */
  protected readonly costsOf = computed(() => {
    const current = this.current();
    return current && this.showsCost() ? current.id : null;
  });
  /**
   * The saved product whose homes may be read, whose version their writes send back: offered to anybody who may see
   * the warehouse, since choosing a home means reading its locations. Setting one is the product's own permission, so
   * somebody without `product.write` sees where it lives and changes nothing.
   */
  protected readonly homesOf = computed(() => {
    const current = this.current();
    if (!current || !this.auth.hasModule('inventory') || !this.auth.hasPermission('stock.read')) {
      return null;
    }
    return current;
  });

  /** The subject of the defaults panel: the product once it exists; one merged away has the defaults of the one kept. */
  protected readonly defaultsSubject = computed(
    () => {
      const current = this.current();
      return current && this.mergedAway() === null ? { productId: current.id } : null;
    },
    { equal: (a, b) => a?.productId === b?.productId },
  );

  constructor() {
    // The same list the bar draws also answers the keyboard, the palette and the "?" sheet (row 45).
    inject(ScreenActions).declare(this.recordActions);
    // The scan card offers a code nobody holds to the product on view (docs/SPEC.md § 7, 2026-09-25 10:13).
    const onView = inject(ProductOnView);
    const shownId = computed(() => this.current()?.id ?? null);
    const shownReference = computed(() => this.current()?.reference ?? null);
    effect(() => {
      const id = shownId();
      const reference = shownReference();
      untracked(() => onView.show(id !== null && reference !== null ? { id, reference } : null));
    });
    inject(DestroyRef).onDestroy(() => {
      const id = untracked(shownId);
      if (id !== null) onView.leave(id);
    });
    effect((onCleanup) => {
      const form = this.form();
      const companyId = this.company()?.id;
      if (form === null || !companyId || this.id() !== null || !this.mayWrite()) {
        untracked(() => {
          this.proposal.set(null);
          this.proposalReserved.set(false);
        });
        if (this.id() !== null || (companyId && this.reserved?.companyId !== companyId))
          this.reserved = null;
        return;
      }
      onCleanup(untracked(() => this.proposeReferences(form, companyId)));
    });
    effect(() => {
      const companyId = this.company()?.id;
      const id = this.id();
      untracked(() => {
        if (companyId) {
          void this.facade.loadProduct(companyId, id);
          // The names already in use, offered as the group is typed; only a person who may change it types one.
          if (this.mayWrite()) void this.facade.loadSubstitutionGroups(companyId);
        }
      });
    });
  }

  /**
   * Asks the API which reference the new product would be given, now and whenever its category changes, and puts it
   * in the field while the field still holds the previous proposal or nothing: a reference the person typed stays.
   * An answer overtaken by a later one is dropped. Where the company takes the reference when the form opens, the
   * number is reserved once and written again in each category chosen. Returns what stops listening.
   */
  private proposeReferences(form: FormGroup, companyId: string): () => void {
    const reference = form.get('reference');
    const category = form.get('categoryId');
    if (reference === null || category === null) return () => undefined;
    let asked = 0;
    const ask = async (): Promise<void> => {
      const mine = ++asked;
      const chosen = String(category.value ?? '');
      const categoryId = chosen === '' ? null : chosen;
      const preview = await this.facade.referencePreview(companyId, categoryId);
      if (mine !== asked || preview === null) return;
      let shown = preview.reference;
      let reserved = false;
      if (preview.reservedOnOpen) {
        const kept = this.reserved?.companyId === companyId ? this.reserved.number : null;
        const taken = await this.facade.reserveReference(companyId, categoryId, kept);
        // Kept even when a later question overtook this one: the number is taken, and the next asks for it again.
        if (taken !== null) this.reserved = { companyId, number: taken.number };
        if (mine !== asked) return;
        if (taken !== null) {
          shown = taken.reference;
          reserved = true;
        }
      }
      const typed = typedText(String(reference.value ?? ''));
      const before = untracked(this.proposal);
      this.proposal.set(shown);
      this.proposalReserved.set(reserved);
      if (typed === '' || typed === before) reference.setValue(shown);
    };
    void ask();
    const subscription = category.valueChanges.subscribe(() => void ask());
    return () => {
      asked++;
      subscription.unsubscribe();
    };
  }

  /**
   * What this page offers, declared once (row 45): the bar beside the title draws it, and the keyboard, the Ctrl K
   * palette and the "?" sheet read the same list — so "s" saves here as it does on a document.
   */
  protected readonly recordActions = computed<ScreenAction[]>(() => {
    const busy = this.busy();
    const changes = this.changes();
    const may = this.editable();
    // Its codes went to the product kept, and nothing new names it: no labels, no document line.
    const standing = this.mergedAway() === null;
    return [
      {
        id: 'save',
        label: 'form.save',
        icon: 'save',
        primary: true,
        shortcut: 's',
        // A save that is always available teaches nothing about whether there is anything to save.
        disabled: busy || changes === 0,
        run: () => this.saveFromBar(),
        shown: may,
      },
      {
        id: 'revert',
        label: 'form.revert',
        disabled: busy,
        run: () => this.revert(),
        shown: may && changes > 0,
      },
      {
        // Onto a new or open draft, where the document's editor shows it on its lines, unsaved; not one switched off,
        // which every document refuses on a new line.
        id: 'add_to',
        label: 'documents.add_to.action',
        icon: 'add_box',
        run: () => {
          const id = this.id();
          if (id !== null) void this.addTo.open([id]);
        },
        shown:
          standing &&
          this.id() !== null &&
          this.current()?.isActive === true &&
          this.addTo.kinds().length > 0,
      },
      // What is done to its stock, offered where the product is: each opens Stock's form already naming it, beside
      // its stock place by place, and records nothing until saved there.
      ...this.stockActions(standing),
      {
        // Printed labels, in a tab of their own to print.
        id: 'labels',
        label: 'products.labels.open',
        icon: 'label',
        rare: true,
        run: () => this.openLabels(),
        shown: standing && this.id() !== null,
      },
      {
        id: 'delete',
        label: 'records.delete',
        icon: 'delete',
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps it a day, with its codes,
        // photos and places. A product a document, a movement or a price list names is refused whole, the toast
        // saying what names it.
        destructive: true,
        undoable: true,
        disabled: busy,
        run: () => void this.remove(),
        shown: may && this.current() != null && this.mayRemove(),
      },
    ];
  });

  /** A saved, active article kept in stock, for whoever reads its stock (and moves it, for the four movements). */
  private stockActions(standing: boolean): ScreenAction[] {
    const product = this.current();
    if (
      !standing ||
      !product ||
      product.kind !== 'goods' ||
      !this.auth.hasModule('inventory') ||
      !this.auth.hasPermission('stock.read')
    ) {
      return [];
    }
    const go = (address: { path: string[]; query: Record<string, string> }) => () =>
      void this.router.navigate(address.path, { queryParams: address.query });
    const moves = product.isActive && this.auth.hasPermission('stock.write');
    return [
      {
        id: 'stock',
        label: 'inventory.stock.view_stock',
        icon: 'warehouse',
        group: 'open',
        run: go({ path: ['/stock'], query: { product: product.id } }),
      },
      ...(
        [
          ['receive', 'inventory.stock.receive', 'move_to_inbox'],
          ['count', 'inventory.stock.count', 'checklist'],
          ['move', 'inventory.stock.move', 'swap_horiz'],
          ['loss', 'inventory.stock.loss', 'output'],
        ] as const
      ).map(([operation, label, icon]) => ({
        id: `stock_${operation}`,
        label,
        icon,
        group: 'create' as const,
        rare: true,
        run: go(movementAddress(operation, product.id)),
        shown: moves,
      })),
    ];
  }

  private async remove(): Promise<void> {
    const companyId = this.company()?.id;
    const product = this.current();
    if (!companyId || !product) return;
    const gone = await this.deletes.remove(companyId, 'product', [
      { id: product.id, label: `${product.reference} ${product.name}` },
    ]);
    if (!gone) return;
    // What was typed went with it: leaving is not abandoning unsaved work.
    this.unsaved.savedAndLeaving();
    await this.router.navigate(['/products']);
  }

  private openLabels(): void {
    const id = this.id();
    if (id !== null) this.document.defaultView?.open(`/print/product-labels/${id}`, '_blank');
  }

  /** The record's own form, which shows what a save from the bar refused and puts the person on it. */
  private readonly mainForm = viewChild<DescriptorForm>('mainForm');

  /** From the bar beside the title, which holds no form of its own. */
  protected saveFromBar(): void {
    const form = this.form();
    if (form === null) return;
    if (form.invalid) {
      const shown = this.mainForm();
      if (shown) this.tabs.onRecord(() => shown.showErrors());
      else form.markAllAsTouched();
      return;
    }
    void this.save(form.getRawValue());
  }

  private async searchVendors(words: string): Promise<PickOption[] | null> {
    const companyId = this.company()?.id;
    if (!companyId) return [];
    return (await this.facade.pickVendors(companyId, { words }))?.map(vendorPick) ?? null;
  }

  protected revert(): void {
    const form = this.form();
    if (form !== null) revertToSaved(form, this.savedValues());
  }

  /** What the first save made, which what is typed meanwhile is saved into. */
  private readonly firstSave = new FirstSave<ProductRow>(this.form, this.sync);

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const options = this.facade.options();
    if (!companyId || options === null || this.busy()) return;
    const id = this.id();
    if (id === null && this.facade.customFieldsUnread()) {
      this.feedback.failure('unread.create_held');
      return;
    }
    if (id === null && this.facade.articleDefaultsUnread()) {
      this.feedback.failure('unread.create_held_defaults');
      return;
    }
    const sent = this.sync.sending();
    const read = productInput(values, options, this.facade.customFields(), this.current() ?? null);
    // With its fields unread the form drew none: what the product holds goes back as read, as a field left out is emptied.
    const kept = this.facade.customFieldsUnread() ? this.current()?.customFields : undefined;
    const typed = kept === undefined ? read : { ...read, customFields: { ...kept } };
    if (id === null) {
      // The proposal left as it was is sent empty, so the API gives the next free one even if another save took it;
      // one reserved when the form opened is the product's already, and is sent as shown.
      const proposal = this.proposal();
      const kept = this.proposalReserved() && typed.reference === proposal;
      const generated = !kept && (typed.reference === '' || typed.reference === proposal);
      const created = await this.firstSave.keep(
        () => this.facade.createProduct(companyId, generated ? { ...typed, reference: '' } : typed),
        // Made already, it was given its reference: the one shown is only what was proposed.
        (made) =>
          this.facade.reviseProduct(
            companyId,
            made.id,
            generated ? { ...typed, reference: made.reference } : typed,
            made.version,
          ),
      );
      if (created !== null) {
        this.reserved = null;
        if (generated && proposal !== null && created.reference !== proposal) {
          this.feedback.success('products.saved_as', {
            given: created.reference,
            shown: proposal,
          });
        } else {
          this.feedback.success('products.saved');
        }
        if (this.firstSave.typedMeanwhile(sent)) {
          this.saveFromBar();
          return;
        }
        // It exists now: going to it is not leaving unsaved work, though the form still holds what was
        // typed and the record holds what the API answered (row 45's leave guard, 2026-09-20).
        this.unsaved.savedAndLeaving();
        const barcode = this.barcode();
        await this.router.navigate(
          ['/products', created.id],
          barcode === undefined
            ? { replaceUrl: true }
            : { replaceUrl: true, queryParams: { tab: 'codes', add: barcode } },
        );
      } else {
        this.showRefused();
      }
    } else if (
      (await this.facade.reviseProduct(companyId, id, typed, this.sync.version())) !== null
    ) {
      const form = this.form();
      if (form !== null) this.sync.savedHere(form, sent);
      this.feedback.success('products.saved');
    } else if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine')
        this.feedback.success('products.saved');
    } else {
      this.showRefused();
    }
  }

  /**
   * Settles the moved margin: the price that keeps it, or the price as it is. The answer moves the product's version,
   * which the form takes in beside what is typed, as a tab beside it does; one settled elsewhere since is read again.
   */
  protected async settlePriceReview(decision: PriceReviewDecision): Promise<void> {
    const companyId = this.company()?.id;
    const current = this.current();
    if (!companyId || !current || this.busy()) return;
    const settled = await this.facade.settlePriceReview(
      companyId,
      current.id,
      decision,
      current.version,
    );
    if (settled !== null) {
      await this.sync.savedBeside();
      this.feedback.effect(
        decision === 'adjust' ? 'products.price_review.adjusted' : 'products.price_review.kept',
        {
          name: settled.name,
          price: this.format.amount(settled.unitPriceNet, this.currencyScale()),
        },
        'corrigeable',
      );
    } else if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      await this.sync.changedMeanwhile();
    } else if (this.facade.error() === 'settled') {
      // Settled since, often by this person's own step whose answer was lost: said as such over the product as it is.
      this.facade.clearError();
      await this.sync.movedOn({ key: 'products.errors.settled', params: {} });
    }
  }

  /**
   * A tab beside the form (the codes, the homes) moved the product's version: the form stands on the version it left,
   * or, refused as made over one saved since, the product is read again and merged, saying nothing was saved.
   */
  protected async productMoved(how: 'saved' | 'changed'): Promise<void> {
    if (how === 'saved') await this.sync.savedBeside();
    else await this.sync.changedMeanwhile();
  }

  /** Each field the API refused said on that field; the line above the form stays for what it says as a whole. */
  private showRefused(): void {
    const refused = this.facade.refusals();
    if (refused.length > 0) this.tabs.onRecord(() => this.mainForm()?.showRefused(refused));
  }

  /** « Réessayer », offered only after a read failed: read again as on opening, an open record merged into its form. */
  protected readAgain(): void {
    if (this.current() !== null) {
      void this.sync.readAgain();
      return;
    }
    const companyId = this.company()?.id;
    if (companyId) void this.facade.loadProduct(companyId, this.id());
  }
}

/** A vendor as a picker shows it: its number, then its name. */
function vendorPick(vendor: ProductVendor): PickOption {
  return { id: vendor.id, code: vendor.number, name: vendor.name };
}
