// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  linkedSignal,
  OnInit,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { LiveChanges } from '../shared/realtime/live-changes';
import { toSignal } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatDialog } from '@angular/material/dialog';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { debounceTime, firstValueFrom, map, startWith } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { RefusalLine } from '../shared/documents/refusal-line';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { unsavedChanges } from '../shared/form/dirty-count';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { typedText } from '../shared/form/typed-text';
import { TYPING_PAUSE } from '../shared/time/typing-pause';
import type { PickSearch } from '../shared/form/pick-field';
import { type DescriptorFormGroup } from '../shared/form/form-builder';
import type { FormValues } from '../shared/form/form-types';
import { todayIn } from '../shared/i18n/format';
import { AmountPipe, DayPipe } from '../shared/i18n/format-pipes';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { ExportFormat } from '../shared/list/export-address';
import { heldPicks } from '../shared/list/held-picks';
import { ListExport } from '../shared/list/list-export';
import { ReadFailed } from '../shared/feedback/read-failed';
import { PageTabs } from '../shared/ui/page-tabs';
import { StatusBadge } from '../shared/ui/status-badge';
import { InventoryFacade } from './inventory-facade';
import type { PickAsked } from '../shared/form/pick-api';
import { keptForm } from '../shared/form/kept/kept-form';
import type {
  EmptyState,
  ListDescriptor,
  ListPickSource,
  ListQuery,
} from '../shared/list/list-types';
import {
  countInput,
  locationLabels,
  movementForm,
  movementInput,
  movementValues,
  receiptInput,
  stockList,
  type StockListRow,
  stockListRows,
  stockSearch,
} from './inventory-forms';
import { INVENTORY_TABS } from './inventory-nav';
import { countEffect, locationScanned, PLACES_UNREAD } from './count-sheet';
import { CountEffectNote } from './count-effect-note';
import { ReceiptPlacement } from './receipt-placement';
import { addPlace, type Part, placement, toCountParts } from './split-receipt';
import type {
  CountContext,
  ReceiptCostView,
  StockOperation,
  StockProductOption,
  StockVendorOption,
  StockLotRow,
  StockSearch,
} from './inventory-types';
import { countAddress, isStockOperation, movementAddress } from './inventory-types';
import { Corrections } from '../shared/feedback/corrections';
import { Feedback } from '../shared/feedback/feedback';
import { LotDateDialog, type LotDateDialogData } from './corrections/lot-date-dialog';
import { ProductScans } from '../products/scan/product-scans';
import { SCAN_FAILED, type Scan, ScanBus, type ScanOutcome } from '../shared/scan/scan-bus';
import { addCount } from '../shared/scan/scan-lines';
import { UnofferedProducts } from '../shared/unoffered/unoffered-products';
import type { NotRead, ReadFailure } from '../shared/errors/unknown-refusal';

/** A scan made while a movement then refused was saved: filled over it, it would take away what was refused, unread. */
const NOT_RECORDED: ScanOutcome = { kind: 'refused', key: 'inventory.scan.not_recorded' };

/** What is on hand of each product whose stock is kept, per location, with goods received and counts recorded here. */
@Component({
  selector: 'app-stock-page',
  imports: [
    PageTabs,
    MatButtonModule,
    MatCardModule,
    RouterLink,
    TranslatePipe,
    AmountPipe,
    DayPipe,
    DataList,
    DataListCell,
    ListExport,
    DescriptorForm,
    StatusBadge,
    ReadFailed,
    ReceiptPlacement,
    CountEffectNote,
  ],
  templateUrl: './stock-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class StockPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly tabs = INVENTORY_TABS;
  private readonly facade = inject(InventoryFacade);
  private readonly auth = inject(AuthFacade);
  private readonly feedback = inject(Feedback);
  private readonly corrections = inject(Corrections);
  private readonly dialog = inject(MatDialog);
  private readonly productScans = inject(ProductScans);
  private readonly typingPause = inject(TYPING_PAUSE);

  /** Where a line's quantity came from: an address, so it is a real link rather than a button that navigates. */
  protected readonly list = computed<ListDescriptor<StockListRow>>(() => ({
    ...stockList(this.facade.options()?.establishments ?? []),
    actions: [
      {
        id: 'movements',
        label: 'inventory.stock.movements_of',
        labelParams: (row) => ({ name: row.productName }),
        icon: 'swap_vert',
        link: () => ['/stock/movements'],
        linkQuery: (row) => ({ productId: row.productId }),
      },
      // What is done to a product at a place, offered on the row that shows it there; with a movement open its form
      // is where that is done, so these wait until it is closed rather than replace what is typed in it.
      // A count of the product at its place is the place's count sheet, as « À surveiller › Sous zéro » opens it: one
      // « Compter » for one act, wherever a product's level at a place is shown.
      {
        id: 'count_here',
        label: 'inventory.stock.count_here',
        labelParams: (row: StockListRow) => ({ name: row.productName }),
        icon: 'checklist',
        link: (row: StockListRow) => countAddress(row.productId, row.locationId, row.lotCode).path,
        linkQuery: (row: StockListRow) =>
          countAddress(row.productId, row.locationId, row.lotCode).query,
        rare: true,
        shown: () => this.mayWrite() && this.operation() === null,
      },
      ...(
        [
          ['move', 'inventory.stock.move_from_here', 'swap_horiz'],
          ['loss', 'inventory.stock.loss_here', 'output'],
        ] as const
      ).map(([operation, label, icon]) => ({
        id: `${operation}_here`,
        label,
        labelParams: (row: StockListRow) => ({ name: row.productName }),
        icon,
        link: () => movementAddress(operation, '').path,
        linkQuery: (row: StockListRow) =>
          movementAddress(operation, row.productId, row.locationId, row.lotCode).query,
        // Occasional beside the row's own movements and a lot's release, so they wait in its « ⋮ ».
        rare: true,
        shown: () => this.mayWrite() && this.operation() === null,
      })),
      {
        id: 'release',
        label: 'inventory.stock.release',
        icon: 'lock_open',
        // Final and occasional, so in the « ⋮ » with the movements above: as a button it widened every row's actions by
        // a slot, and the stock list's columns gave way on a laptop and on the widest page.
        rare: true,
        run: (row) => void this.release(row),
        disabled: () => this.busy(),
        shown: (row) => this.mayWrite() && row.expired,
        confirm: (row) => ({
          kind: 'definitif',
          title: 'inventory.stock.release_title',
          message: 'inventory.stock.release_message',
          messageParams: { lot: row.lotCode ?? '', product: row.productName },
          confirmLabel: 'inventory.stock.release_confirm',
          keepLabel: 'inventory.stock.release_keep',
        }),
      },
      {
        id: 'lot_date',
        label: 'lot_date.action',
        icon: 'event_note',
        rare: true,
        run: (row) => void this.correctDate(row),
        disabled: () => this.busy(),
        shown: (row) => this.mayWrite() && row.lotId !== null,
      },
    ],
  }));
  protected readonly rows = computed(() =>
    stockListRows(this.facade.levels(), this.facade.locations(), this.today()),
  );
  protected readonly today = computed(() => todayIn(this.company()?.timezone));
  protected readonly total = this.facade.total;
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  /** The line above the form: what no field took, or the error's own words. */
  protected readonly refusalLine = new RefusalLine(
    this.facade.refusals,
    'inventory.errors.',
    inject(TranslateService),
    inject(RefusalFigures),
  );
  private readonly editor = viewChild(DescriptorForm);
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  /** What the list says before it holds anything, offering the first receipt to who may record one. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'inventory_2',
    title: 'inventory.stock.none',
    action: {
      id: 'receive',
      label: 'inventory.stock.receive',
      icon: 'move_to_inbox',
      run: () => this.open('receive'),
      shown: this.mayWrite() && this.company() !== null && this.operation() === null,
    },
  }));
  protected readonly mayWrite = computed(() => this.auth.hasPermission('stock.write'));
  protected readonly rowTestId = (row: StockListRow): string =>
    `stock-${row.productReference}-${row.locationCode}`;

  protected readonly operation = signal<StockOperation | null>(null);
  /**
   * The movement the address asks for, from wherever its product or place is shown (a product's page, a row of this
   * list): `?operation=count&product=<id>&location=<id>` opens that form already naming them, and the lot of a tracked
   * product with `&lot=<code>`, which a person still changes before saving. `product` and `location` are also the list's
   * own picks, so the list beside the form shows that product's stock there. Nothing is recorded by opening it.
   */
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly asked = toSignal(
    this.route.queryParamMap.pipe(
      map((params) => ({
        operation: params.get('operation'),
        product: params.get('product'),
        location: params.get('location'),
        lot: params.get('lot'),
      })),
    ),
    { initialValue: { operation: null, product: null, location: null, lot: null } },
  );
  /** What became of the product the address names, where it could not be put on the form; said until one is chosen. */
  protected readonly askedMissing = signal<'gone' | NotRead | null>(null);
  protected readonly askedGone = computed(
    () => this.productMissing() && this.askedMissing() === 'gone',
  );
  protected readonly askedUnread = computed((): ReadFailure | null => {
    const missing = this.askedMissing();
    return this.productMissing() && missing !== null && missing !== 'gone' ? missing.failure : null;
  });
  private readonly productMissing = computed(
    () => this.operation() !== null && this.product() === null,
  );
  /** The address last opened, so a reload of the locations or a live change never opens it again over what is typed. */
  private askedOpened: string | null = null;
  /**
   * The movement form, for the product chosen: a tracked one also asks its lot (docs/SPEC.md § 7, 2026-09-23 slice 7).
   * Choosing it brings those fields into the form being typed in, as a location arriving brings its choice.
   */
  protected readonly descriptor = computed(() => {
    const operation = this.operation();
    const tracking = this.product()?.tracking ?? 'none';
    return operation === null
      ? null
      : movementForm(
          operation,
          this.facade.locations(),
          tracking,
          this.auth.hasPermission('product.cost.read'),
          this.costMode(),
          this.split(),
          this.auth.hasModule('vendors'),
        );
  });

  /**
   * One delivery shared over several places (docs/SPEC.md row 188): the single place gives way to rows, and nothing is
   * saved until every unit is placed. A count is taken over several places the same way, each row what was found
   * there, with no total to place (audit 2026-10-06, H-b3). A serial number is one piece and has one place.
   */
  protected readonly split = signal(false);
  protected readonly parts = signal<readonly Part[]>([]);
  /** The quantity the form holds, which the rows are counted against. */
  protected readonly received = signal('');
  /** A save was refused for what was left unplaced; the next change to the rows takes the line away. */
  protected readonly unplaced = signal(false);
  /** The decimals the chosen product's unit keeps, which the rows are read to. */
  protected readonly decimals = computed(() => this.product()?.unitDecimals ?? 3);
  protected readonly splitOffered = computed(
    () =>
      (this.operation() === 'receive' || this.operation() === 'count') &&
      this.product()?.tracking !== 'serial',
  );
  protected readonly places = computed(() =>
    [...locationLabels(this.facade.locations())].map(([value, label]) => ({ value, label })),
  );
  /** Where the rest goes: the default place of the first row's establishment, else any default place. */
  protected readonly defaultPlace = computed(() => {
    const locations = this.facade.locations();
    const first = locations.find((location) => location.id === this.parts()[0]?.locationId);
    const own = locations.find(
      (location) => location.isDefault && location.establishmentId === first?.establishmentId,
    );
    return (own ?? locations.find((location) => location.isDefault))?.id ?? null;
  });

  /**
   * What a receipt of the chosen product would do to its cost, asked while the receipt is being typed: the figures a
   * person decides on, and whether the company leaves the deciding to them. Nothing without the cost permission.
   */
  private readonly costView = signal<{
    of: string;
    cost: ReceiptCostView | NotRead;
    /** As last read for that product: a read that fails says nothing of who decides, and the choice made stays. */
    mode: ReceiptCostView['mode'] | null;
  } | null>(null);
  private readonly costAsked = computed(() =>
    this.operation() === 'receive' && this.auth.hasPermission('product.cost.read')
      ? this.costView()
      : null,
  );
  /** What was asked for an earlier form, or of another product, is never shown on this one. */
  private readonly costOfThis = computed(() => {
    const asked = this.costAsked();
    return asked !== null && asked.of === this.product()?.id ? asked.cost : null;
  });
  protected readonly receiptCost = computed(() => {
    const cost = this.costOfThis();
    return cost === null || 'failure' in cost ? null : cost;
  });
  /**
   * It could not be read: the figures are missing, and with a mode never read the choice the company may leave to the
   * receipt too, which the form says.
   */
  protected readonly costFailure = computed(() => {
    const cost = this.costOfThis();
    return cost !== null && 'failure' in cost ? cost.failure : null;
  });
  /** Only the mode shapes the form, so only a change of it rebuilds the form over what was typed. */
  protected readonly costMode = computed(() => this.costAsked()?.mode ?? null);
  private costRequest = 0;

  /**
   * Which product the form names, as the picker answered it — the catalogue is never held here. The form owns the
   * id; this is what the box READS, which the form cannot know, and what it must read again after a rebuild.
   */
  private readonly product = signal<StockProductOption | null>(null);
  protected readonly productShown = computed(() => {
    const product = this.product();
    return product === null
      ? null
      : { id: product.id, code: product.reference, name: product.name };
  });
  /** Every product the picker has answered, so what is chosen can be found again from the id in the form. */
  private readonly known = new Map<string, StockProductOption>();
  /** Why the product picker found nothing for words typed: what they match that it does not offer. */
  protected readonly explainProducts = inject(UnofferedProducts).explainer(
    () => this.company()?.id,
    'stock-options',
  );
  private readonly scans = inject(ScanBus);
  /**
   * A label scanned while the cursor sits in a picker, where a press on « Réceptionner » puts it, is read as one
   * scanned with no field focused: its lot, use-by and location fill the movement too.
   */
  protected readonly readScan = (code: string): void => {
    void this.scans.receive(code, 'wedge');
  };

  protected readonly searchProducts: PickSearch = async (words) => {
    const companyId = this.company()?.id;
    if (!companyId) return [];
    const found = await this.facade.pickProducts(companyId, { words });
    if (found === null) return null;
    for (const product of found) this.known.set(product.id, product);
    return found.map((product) => ({
      id: product.id,
      code: product.reference,
      name: product.name,
    }));
  };

  /** Which vendor the form names, as the picker answered it; the form carries the id, this is what the box reads. */
  private readonly vendor = signal<StockVendorOption | null>(null);
  protected readonly vendorShown = computed(() => {
    const vendor = this.vendor();
    return vendor === null ? null : { id: vendor.id, code: vendor.number, name: vendor.name };
  });
  /** Every vendor the picker has answered, so what the form names can be read back from its id. */
  private readonly knownVendors = new Map<string, StockVendorOption>();
  protected readonly searchVendors: PickSearch = async (words) => {
    const companyId = this.company()?.id;
    if (!companyId) return [];
    const found = await this.facade.pickVendors(companyId, { words });
    if (found === null) return null;
    for (const vendor of found) this.knownVendors.set(vendor.id, vendor);
    return found.map((vendor) => ({ id: vendor.id, code: vendor.number, name: vendor.name }));
  };

  /** The form of the movement being recorded, one per operation: options read meanwhile come into it, over nothing typed. */
  protected readonly form = keptForm({
    id: () => this.operation(),
    descriptor: this.descriptor,
    values: () => movementValues(this.facade.locations()),
  });

  /**
   * What the open movement held when it opened, or once the last one was recorded and the next began from the product
   * and place it kept: what was picked or typed since is unsaved. Options arriving rebuild the form over what was
   * typed, so the measure is taken when the movement opens, never again after.
   */
  private readonly started = linkedSignal<StockOperation | null, FormValues | null>({
    source: this.operation,
    computation: (operation) =>
      operation === null ? null : untracked(() => this.form()?.getRawValue() ?? null),
  });
  /** A place's share typed in a delivery shared over several places, unsaved like the form's own fields. */
  private readonly partsTyped = computed(() =>
    this.split() ? this.parts().filter((part) => typedText(part.quantity) !== '').length : 0,
  );

  /** A person looked at the goods and let the lot leave: it is taken by delivery notes again. */
  protected async release(row: StockListRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || row.lotId === null) return;
    if (await this.facade.releaseLot(companyId, row.lotId)) {
      this.feedback.effect('inventory.stock.released', { lot: row.lotCode ?? '' }, 'definitif');
    }
  }

  /** A lot's date typed wrong is put right where the lot shows, « Annuler » putting the one before back. */
  protected async correctDate(row: StockListRow): Promise<void> {
    const companyId = this.company()?.id;
    const lotId = row.lotId;
    if (!companyId || lotId === null) return;
    const correct = (expiresOn: string | null) =>
      this.facade.correctLotDate(companyId, lotId, expiresOn);
    const kept = await firstValueFrom(
      this.dialog
        .open<LotDateDialog, LotDateDialogData, StockLotRow | null>(LotDateDialog, {
          data: { row, correct },
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (!kept || kept.expiresOn === row.lotExpiresOn) return;
    this.corrections.say<StockLotRow, { expiresOn: string | null; released: boolean }>({
      said: (now, before) =>
        before.released && !now.released ? 'lot_date.corrected_unreleased' : 'lot_date.corrected',
      before: { expiresOn: row.lotExpiresOn, released: row.lotReleased },
      now: { expiresOn: kept.expiresOn, released: kept.releasedAt !== null },
      correct: ({ expiresOn }) => correct(expiresOn),
      valueOf: (lot) => ({ expiresOn: lot.expiresOn, released: lot.releasedAt !== null }),
      undoRefused: 'lot_date.undo_refused',
      facade: this.facade,
      errors: 'inventory.errors',
    });
  }

  constructor() {
    unsavedChanges(this.form, this.started);
    inject(UnsavedChanges).declare(this.partsTyped);
    this.scans.handle((scan) => this.scanned(scan));
    // The address opens a movement once the places are read, which its form offers.
    effect(() => {
      const { operation: asked, product: productId, location: locationId, lot } = this.asked();
      const companyId = this.company()?.id;
      const ready = this.facade.locations().length > 0;
      if (!isStockOperation(asked)) {
        this.askedOpened = null;
        return;
      }
      const key = `${asked}|${productId ?? ''}|${locationId ?? ''}|${lot ?? ''}`;
      if (!companyId || !ready || !this.mayWrite() || key === this.askedOpened) return;
      this.askedOpened = key;
      untracked(() => void this.openAsked(companyId, asked, productId, locationId, lot));
    });
    // The picker shows what the form names: the form carries the id, and only this page knows how that id reads.
    effect((onCleanup) => {
      const form = this.form();
      if (form === null) return;
      const subscription = form.get('productId')?.valueChanges.subscribe((productId) => {
        const product = typeof productId === 'string' ? (this.known.get(productId) ?? null) : null;
        this.product.set(product);
        this.proposeHome(form, product);
        if (product?.tracking === 'serial') this.stopSplit();
      });
      onCleanup(() => subscription?.unsubscribe());
    });
    // A serial number is one piece: the quantity is fixed at 1 as soon as such a product is the one named.
    effect(() => {
      const form = this.form();
      if (this.product()?.tracking === 'serial') form?.get('quantity')?.setValue('1');
    });
    // The vendor's box shows what the form names, as the product's does; the field comes with its module.
    effect((onCleanup) => {
      const form = this.form();
      if (form === null || this.descriptor() === null) return;
      const subscription = form.get('vendorId')?.valueChanges.subscribe((vendorId) => {
        this.vendor.set(
          typeof vendorId === 'string' ? (this.knownVendors.get(vendorId) ?? null) : null,
        );
      });
      onCleanup(() => subscription?.unsubscribe());
    });
    // The rows are counted against the quantity as it is typed.
    effect((onCleanup) => {
      const form = this.form();
      if (form === null) return;
      const subscription = form.valueChanges.pipe(startWith(null)).subscribe(() => {
        const quantity = form.get('quantity')?.value;
        this.received.set(typeof quantity === 'string' ? typedText(quantity) : '');
        // Read as the save sends it (getRawValue takes each typed end), so the note says what will be recorded.
        const text = (id: string): string => {
          const value = form.get(id)?.value;
          return typeof value === 'string' ? typedText(value) : '';
        };
        this.countAt.set({ locationId: text('locationId'), lotCode: text('lotCode') });
      });
      onCleanup(() => subscription.unsubscribe());
    });
    // A count says what it changes before it is recorded: the product chosen is read when it is chosen.
    effect(() => {
      const productId = this.operation() === 'count' ? (this.product()?.id ?? null) : null;
      untracked(() => void this.readCountContext(productId));
    });
    // The figures follow what is typed, a moment after the last key; only the latest answer is shown.
    effect((onCleanup) => {
      const form = this.form();
      if (
        form === null ||
        this.operation() !== 'receive' ||
        !this.auth.hasPermission('product.cost.read')
      ) {
        return;
      }
      const subscription = form.valueChanges
        .pipe(startWith(null), debounceTime(this.typingPause))
        .subscribe(() => void this.askCost(form));
      onCleanup(() => subscription.unsubscribe());
    });
  }

  /** Where the open count is taken and of which lot, as the form holds them. */
  private readonly countAt = signal({ locationId: '', lotCode: '' });
  /** What the API says of the product being counted; null while none is chosen or it cannot be read. */
  private readonly contextRead = signal<CountContext | null>(null);
  /** Said of the product the form names, never of the one chosen before it while its own is read. */
  private readonly countContext = computed(() => {
    const context = this.contextRead();
    return context?.productId === this.product()?.id ? context : null;
  });
  private countRequest = 0;
  protected readonly placeNames = computed<ReadonlyMap<string, string>>(() =>
    locationLabels(this.facade.locations()),
  );
  /** What recording the count on one place would change, said under the form. */
  protected readonly countNote = computed(() => {
    const context = this.countContext();
    const product = this.product();
    if (this.operation() !== 'count' || this.split() || context === null || product === null) {
      return null;
    }
    return countEffect(context, this.facade.locations(), {
      ...this.countAt(),
      counted: this.received(),
      tracking: product.tracking,
    });
  });
  /** The same for each place of a count taken over several, each with its own figures. */
  protected readonly partNotes = computed(() => {
    const context = this.countContext();
    const product = this.product();
    if (this.operation() !== 'count' || !this.split() || context === null || product === null) {
      return [];
    }
    return this.parts().map((part) => ({
      locationId: part.locationId,
      effect: countEffect(context, this.facade.locations(), {
        locationId: part.locationId,
        lotCode: this.countAt().lotCode,
        counted: part.quantity,
        tracking: product.tracking,
      }),
    }));
  });

  private async readCountContext(productId: string | null): Promise<void> {
    const companyId = this.company()?.id;
    const request = ++this.countRequest;
    if (!companyId || productId === null) {
      this.contextRead.set(null);
      return;
    }
    const [context] = await this.facade.countContexts(companyId, [productId]);
    if (request === this.countRequest) this.contextRead.set(context ?? null);
  }

  private async askCost(form: DescriptorFormGroup): Promise<void> {
    const companyId = this.company()?.id;
    const values = form.getRawValue();
    const text = (value: unknown): string => (typeof value === 'string' ? typedText(value) : '');
    const productId = text(values['productId']);
    // Counted before anything returns: an answer on its way for a product taken off the form since is nobody's.
    const request = ++this.costRequest;
    if (!companyId || productId === '') {
      this.costView.set(null);
      return;
    }
    const cost = await this.facade.receiptCost(
      companyId,
      productId,
      text(values['quantity']),
      text(values['unitCost']),
    );
    if (request !== this.costRequest) return;
    const before = this.costView();
    const kept = before?.of === productId ? before.mode : null;
    const mode = 'failure' in cost ? kept : cost.mode;
    this.costView.set({ of: productId, cost, mode });
  }

  /** « Réessayer » where the cost could not be read: asked again for what the form now holds. */
  protected readCostAgain(): void {
    const form = this.form();
    if (form !== null) void this.askCost(form);
  }

  /**
   * Where the chosen product normally lives, offered as the location (docs/SPEC.md row 101), so a person putting
   * goods away answers that question once rather than on every receipt.
   *
   * It is a proposal and behaves like one. It fills the box only while nobody has chosen a location themselves — a
   * touched control is left alone, because a screen that overwrites what a person typed teaches them to distrust it —
   * and a product without a single home, or one whose home this company no longer has, leaves whatever is there.
   *
   * A move is left out on purpose: its location is where the goods are now, which a home does not say, and proposing
   * the home as a destination would be refused whenever the goods are already there.
   */
  private proposeHome(form: DescriptorFormGroup, product: StockProductOption | null): void {
    if (this.operation() === 'move') return;
    const home = product?.homeLocationId ?? null;
    const control = form.get('locationId');
    if (home === null || control === null || control.dirty) return;
    if (!this.facade.locations().some((location) => location.id === home)) return;
    control.setValue(home);
    control.markAsPristine();
  }

  /**
   * A scan on an open movement fills it (docs/SPEC.md § 7, 2026-09-23 slice 7): the product, and from a GS1 label its
   * lot or serial number and the day it is used by, and the pieces the code enters — counting on, as a till does,
   * while the same lot is scanned again. With no movement open the card takes the scan. The product is asked by id,
   * exactly: a search answers a window of the catalogue and could miss it. Whether stock is kept of it is then the
   * API's to say when the movement is saved.
   */
  private async scanned(scan: Scan): Promise<ScanOutcome> {
    // Scanned while a movement is being saved, it is the next one's, whose form is the one that save leaves.
    const recorded = await this.saving;
    const companyId = this.company()?.id;
    const form = this.form();
    if (!companyId || form === null) return { kind: 'unclaimed' };
    if (!recorded) return NOT_RECORDED;
    const located = locationScanned(
      scan.code,
      this.facade.locations(),
      String(form.get('locationId')?.value ?? this.parts()[0]?.locationId ?? ''),
      this.facade.options()?.sharedLocationCode ?? null,
    );
    if (located?.kind === 'ambiguous') {
      return {
        kind: 'refused',
        key: 'inventory.scan.location_ambiguous',
        params: { code: typedText(scan.code) },
      };
    }
    if (located?.kind === 'unknown') {
      return { kind: 'refused', key: 'count_sheet.place_unknown' };
    }
    if (located?.kind === 'unread') return PLACES_UNREAD;
    if (located !== null) return this.located(form, located.id, scan.code);
    if (!this.auth.hasPermission('product.read')) return { kind: 'unclaimed' };
    const named = await this.productScans.named(scan.code);
    if (named === null) return { kind: 'unclaimed' };
    if (!named.isActive) {
      return { kind: 'refused', key: 'scan.retired', params: { name: named.name } };
    }
    const found = await this.facade.pickProducts(companyId, { ids: [named.productId] });
    if (found === null) return SCAN_FAILED;
    const [product] = found;
    if (product === undefined) return { kind: 'unclaimed' };
    // Saved while the code was looked up: the same holds.
    if (!(await this.saving)) return NOT_RECORDED;

    const before = form.getRawValue();
    const chosenBefore = this.product();
    const lotCode = named.lot ?? named.serial ?? '';
    const pieces = Math.max(named.quantity, 1) * scan.times;
    const same = before['productId'] === product.id && (before['lotCode'] ?? '') === lotCode;
    // One serial number is one piece: the same one scanned again is not one more.
    if (same && product.tracking === 'serial' && lotCode !== '') {
      return { kind: 'refused', key: 'scan.serial_present', params: { name: product.name } };
    }
    // What was typed for each place is of the goods named until now: other goods scanned are shared out, or counted, anew.
    const partsBefore = this.parts();
    const lotBefore = String(before['lotCode'] ?? '');
    const otherGoods =
      before['productId'] === product.id
        ? lotBefore !== '' && lotBefore !== lotCode
        : before['productId'] !== '';
    if (this.split() && otherGoods) {
      this.parts.set(partsBefore.map((part) => ({ ...part, quantity: '' })));
    }
    const partsLeft = this.parts();
    this.known.set(product.id, product);
    this.product.set(product);
    // Read again: a tracked product's lot has its field once the form is.
    const filled = this.form() ?? form;
    filled.patchValue({
      productId: product.id,
      lotCode,
      lotExpiresOn: named.useBy ?? (same ? (before['lotExpiresOn'] ?? '') : ''),
      // A serial number is one piece, whatever count was typed before its scan.
      quantity:
        product.tracking === 'serial'
          ? '1'
          : same
            ? addCount(String(before['quantity'] ?? ''), pieces)
            : String(pieces),
    });
    this.proposeHome(filled, product);
    const left = filled.getRawValue();
    return {
      kind: 'done',
      // A count shared over several places has no quantity of its own to fill: each place still says what it holds.
      key: filled.contains('quantity') ? 'inventory.scan.filled' : 'inventory.scan.filled_to_count',
      params: { name: product.name },
      product: { name: named.name, unitPrice: named.unitPriceGross },
      undo: () => {
        const now = this.form()?.getRawValue();
        // The product, its lot or the quantity named since is the person's.
        const kept = ['productId', 'lotCode', 'quantity'];
        if (now === undefined || kept.some((field) => now[field] !== left[field])) return false;
        // Nor is what was typed for a place since, where the scan had emptied them.
        if (partsLeft !== partsBefore) {
          if (this.parts() !== partsLeft) return false;
          this.parts.set(partsBefore);
        }
        this.product.set(chosenBefore);
        // What was typed beside it since, a note or another place, stays.
        const filledIn = Object.entries(before).filter(([field]) => now[field] === left[field]);
        this.form()?.patchValue(Object.fromEntries(filledIn));
        return true;
      },
    };
  }

  /**
   * A printed location label names where the goods go on a move, and where they are everywhere else, as count mode
   * reads one (A-11). Marked as the person's choice, so a product's home proposed after it never
   * replaces it. A delivery or a count shared over several places takes it as one of them.
   */
  private located(form: DescriptorFormGroup, locationId: string, code: string): ScanOutcome {
    if (this.split()) return this.locatedAmong(locationId, code);
    const field = this.operation() === 'move' ? 'toLocationId' : 'locationId';
    const control = form.get(field);
    if (control === null) return { kind: 'unclaimed' };
    const before = control.value;
    control.setValue(locationId);
    control.markAsDirty();
    return {
      kind: 'done',
      key: 'inventory.scan.location_set',
      params: { name: locationLabels(this.facade.locations()).get(locationId) ?? code },
      undo: () => {
        const now = this.form()?.get(field);
        // Another place chosen since is the person's.
        if (!now || now.value !== locationId) return false;
        now.setValue(before);
        return true;
      },
    };
  }

  /** A label scanned while the goods are shared over several places: a row for that place, unless it has one. */
  private locatedAmong(locationId: string, code: string): ScanOutcome {
    const said = {
      kind: 'done',
      key: 'inventory.scan.location_set',
      params: { name: this.placeNames().get(locationId) ?? code },
    } as const;
    if (this.parts().some((part) => part.locationId === locationId)) return said;
    const added: Part = { locationId, quantity: '' };
    this.setParts([...this.parts(), added]);
    return {
      ...said,
      undo: () => {
        // A quantity typed for it, or another place named on its row, is the person's.
        if (!this.parts().includes(added)) return false;
        this.setParts(this.parts().filter((part) => part !== added));
        return true;
      },
    };
  }

  /** Where the list's product and location filters search: the API for products, the loaded locations for places. */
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
    return [...locationLabels(this.facade.locations())].map(([id, label]) => ({
      id,
      code: '',
      name: label,
    }));
  }

  /** What the list last asked the API for; the page is not read until the list has said what it wants. */
  private search: StockSearch | null = null;
  private readonly searched = signal<StockSearch | null>(null);
  /** What the list shows now, as a file: null until the list has asked for its first page. */
  protected readonly exporter = computed(() => {
    const companyId = this.company()?.id;
    const search = this.searched();
    return companyId && search !== null
      ? (format: ExportFormat) => this.facade.exportLevelsUrl(companyId, search, format)
      : null;
  });

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      this.live.reloadOn(
        ['stock', 'delivery_note', 'invoice', 'product', 'stock_location', 'unit'],
        () => this.reload(companyId),
        this.destroyRef,
      );
      // What a shared location code names is the company's choice, read again when it changes, as the establishments its
      // filter offers are.
      this.live.reloadOn(
        ['setting', 'establishment'],
        () => this.facade.loadStockContext(companyId),
        this.destroyRef,
      );
      await this.facade.loadStockContext(companyId);
    }
  }

  protected onQuery(query: ListQuery): void {
    const companyId = this.company()?.id;
    if (!companyId) return;
    this.search = stockSearch(query);
    this.searched.set(this.search);
    void this.facade.loadStock(companyId, this.search);
  }

  private async reload(companyId: string): Promise<void> {
    await Promise.all([
      this.facade.loadStockContext(companyId),
      this.search === null ? Promise.resolve() : this.facade.loadStock(companyId, this.search),
      this.readCountContext(this.operation() === 'count' ? (this.product()?.id ?? null) : null),
    ]);
  }

  protected open(operation: StockOperation): void {
    // A movement's form offers the places: one asked before they are read opens once they are.
    if (this.facade.locations().length === 0) {
      void this.openOnceRead(operation);
      return;
    }
    this.facade.clearError();
    this.product.set(null);
    this.askedMissing.set(null);
    this.dropSplit();
    this.operation.set(operation);
  }

  /** Reads the places and opens the movement; left closed where they could not be read, which the line above says. */
  private async openOnceRead(operation: StockOperation): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId) return;
    await this.facade.loadStockContext(companyId);
    if (this.operation() === null && this.facade.locations().length > 0) this.open(operation);
  }

  /** Shares the delivery over rows, the first on the place the form named; or goes back to the one place. */
  protected toggleSplit(): void {
    if (!this.split()) {
      const named = this.form()?.get('locationId')?.value;
      const first = typeof named === 'string' && named !== '' ? named : (this.defaultPlace() ?? '');
      this.parts.set(
        addPlace(
          [{ locationId: first, quantity: '' }],
          this.places().map((place) => ({ id: place.value })),
        ),
      );
      this.unplaced.set(false);
      this.split.set(true);
    } else {
      this.stopSplit();
    }
  }

  private stopSplit(): void {
    if (!this.split()) return;
    const first = this.parts()[0]?.locationId ?? '';
    this.dropSplit();
    // The form is rebuilt with its place again, over what was typed; the place is the first row's.
    this.form()?.patchValue({ locationId: first });
  }

  /** The rows of a movement shared over several places go with it: kept, they would be counted as unsaved work. */
  private dropSplit(): void {
    this.split.set(false);
    this.parts.set([]);
    this.unplaced.set(false);
  }

  protected setParts(parts: readonly Part[]): void {
    this.parts.set(parts);
    this.unplaced.set(false);
  }

  protected cancel(): void {
    this.operation.set(null);
    this.dropSplit();
    this.facade.clearError();
    // Closed, the movement the address asked for is no longer asked: a reload does not open it again.
    if (this.asked().operation !== null) {
      void this.router.navigate([], {
        relativeTo: this.route,
        queryParams: { operation: null },
        queryParamsHandling: 'merge',
        replaceUrl: true,
      });
    }
  }

  /**
   * Opens the movement the address names, on the product, the place and the lot it names: the place first and marked as the
   * person's, so the product's home proposed after it does not replace it. What it names is the form's starting
   * point, not something typed: leaving it untouched asks nothing.
   */
  private async openAsked(
    companyId: string,
    operation: StockOperation,
    productId: string | null,
    locationId: string | null,
    lot: string | null,
  ): Promise<void> {
    if (this.operation() !== operation) this.open(operation);
    const form = this.form();
    if (form === null) return;
    if (locationId !== null && this.facade.locations().some((place) => place.id === locationId)) {
      const control = form.get('locationId');
      control?.setValue(locationId);
      control?.markAsDirty();
    }
    this.started.set(form.getRawValue());
    if (productId !== null) await this.putAsked(companyId, operation, productId, lot);
  }

  /** « Réessayer » under a product that could not be read: read again, and put on the form as it now stands. */
  protected readAsked(): void {
    const companyId = this.company()?.id;
    const operation = this.operation();
    const { product, lot } = this.asked();
    if (companyId && operation !== null && product !== null) {
      void this.putAsked(companyId, operation, product, lot);
    }
  }

  /** Puts on the open form the product the address names, and its lot; one gone or not read is said over the form. */
  private async putAsked(
    companyId: string,
    operation: StockOperation,
    productId: string,
    lot: string | null,
  ): Promise<void> {
    const held: unknown = this.form()?.get('productId')?.value;
    this.askedMissing.set(null);
    const answer = await this.facade.productNamed(companyId, productId);
    // A product chosen or scanned meanwhile is the person's later word.
    const form = this.form();
    if (form === null || this.operation() !== operation || form.get('productId')?.value !== held) {
      return;
    }
    if ('failure' in answer || answer.product === null) {
      this.askedMissing.set('failure' in answer ? answer : 'gone');
      return;
    }
    const before = form.getRawValue();
    const begun = this.started() ?? before;
    const typed = Object.keys(before).filter((id) => before[id] !== begun[id]);
    this.known.set(answer.product.id, answer.product);
    form.get('productId')?.setValue(answer.product.id);
    // Read again: a tracked product's lot has its field once the form is.
    if (lot !== null) this.form()?.get('lotCode')?.setValue(lot);
    // What the address put there is a start; what was typed while it was read stays unsaved work.
    const now: FormValues = { ...this.form()?.getRawValue() };
    for (const id of typed) now[id] = begun[id];
    this.started.set(now);
  }

  /** Whether the movement being saved was recorded, for a scan made meanwhile; true with none on its way. */
  private saving: Promise<boolean> = Promise.resolve(true);

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const operation = this.operation();
    const form = this.form();
    if (!companyId || operation === null || form === null || this.busy()) return;
    const sent = { form, values: form.getRawValue(), parts: this.parts() };
    this.saving = this.send(companyId, operation, values);
    try {
      if (await this.saving) this.startNext(sent);
    } finally {
      this.saving = Promise.resolve(true);
    }
  }

  /** True once recorded; otherwise what was refused, or is left to place, is said on the form. */
  private async send(
    companyId: string,
    operation: StockOperation,
    values: FormValues,
  ): Promise<boolean> {
    let recorded: boolean;
    if (this.split() && operation === 'receive') {
      // Nothing goes to the API until every unit has a place: the delivery is stored whole, so it is asked whole.
      const stand = placement(
        this.received(),
        this.parts().map((part) => part.quantity),
        this.decimals(),
      );
      if (stand.state !== 'done') {
        this.unplaced.set(true);
        return false;
      }
      const receipt = receiptInput(values, this.parts(), this.decimals());
      recorded = await this.facade.receiveSplit(companyId, receipt);
    } else if (this.split() && operation === 'count') {
      // Every place is counted before anything is sent: a place left blank is not a place where nothing was found.
      const parts = toCountParts(this.parts(), this.decimals());
      if (parts === null) {
        this.unplaced.set(true);
        return false;
      }
      recorded = await this.facade.countSplit(companyId, countInput(values, parts));
    } else {
      recorded = await this.facade.record(companyId, movementInput(operation, values));
    }
    if (recorded) this.feedback.success('inventory.stock.recorded');
    else this.sayRefused();
    return recorded;
  }

  /** Each field the API refused said on that field; the line above the form says what none of them took. */
  private sayRefused(): void {
    const refusals = this.facade.refusals();
    const unplaced = this.editor()?.showRefused(refusals) ?? refusals;
    this.refusalLine.placed(refusals, unplaced);
  }

  /**
   * The form stays open for the next one — a serial number after a serial number, a lot after a lot — on the same
   * product and where it goes; what names the movement recorded alone is emptied. What was changed since it was sent
   * is the next one's: it stays, unsaved, and so does a movement opened meanwhile. « Annuler » is how it is closed.
   */
  private startNext(sent: {
    readonly form: DescriptorFormGroup;
    readonly values: FormValues;
    readonly parts: readonly Part[];
  }): void {
    const form = this.form();
    if (form === null || form !== sent.form) return;
    const kept = ['productId', 'locationId', 'toLocationId'];
    const serial = this.product()?.tracking === 'serial';
    const now = form.getRawValue();
    const begun: FormValues = {};
    for (const [id, control] of Object.entries(form.controls)) {
      const blank = id === 'quantity' && serial ? '1' : '';
      begun[id] = kept.includes(id) ? (sent.values[id] ?? now[id]) : blank;
      if (!kept.includes(id) && now[id] === sent.values[id]) control.reset(blank);
    }
    this.parts.update((parts) =>
      parts.map((part) => (sent.parts.includes(part) ? { ...part, quantity: '' } : part)),
    );
    this.started.set(begun);
  }
}
