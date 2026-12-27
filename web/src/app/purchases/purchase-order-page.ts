// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  ElementRef,
  inject,
  input,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { FormControl } from '@angular/forms';
import { MatDialog } from '@angular/material/dialog';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { OneAtATime } from '../shared/actions/one-at-a-time';
import { runAction } from '../shared/actions/run-action';
import type { PlannedAction } from '../shared/actions/planned-actions';
import { type ActionConfirm, kindAmong, type ScreenAction } from '../shared/actions/screen-action';
import { ScreenActions } from '../shared/actions/screen-actions';
import { productsIntoLines, takeInAdded, type TakenIn } from '../shared/documents/add-to';
import { documentOutcome } from '../shared/feedback/document-outcome';
import { Feedback } from '../shared/feedback/feedback';
import { saidOfTheOneLeft, theOneNamed } from '../shared/feedback/undone-elsewhere';
import { FormatFacade } from '../shared/i18n/format-facade';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { revealInvalid } from '../shared/form/reveal-invalid';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { wordsOf } from '../shared/documents/dialog-subject';
import { DocumentRefusals } from '../shared/documents/document-refusals';
import { DraftPreview } from '../shared/documents/draft-preview';
import { movedOnRefusal, RefusalLine } from '../shared/documents/refusal-line';
import { ReadFailed } from '../shared/feedback/read-failed';
import { refusedError } from '../shared/form/refusal-words';
import { revertToSaved, unsavedChanges } from '../shared/form/dirty-count';
import { typedText } from '../shared/form/typed-text';
import { keptForm } from '../shared/form/kept/kept-form';
import { FirstSave } from '../shared/form/kept/first-save';
import { liveRecord, type Shown } from '../shared/form/live-record';
import { LiveChanges } from '../shared/realtime/live-changes';
import { followPickedNames } from '../shared/realtime/picked-names';
import { PartConflict } from '../shared/form/part-conflict';
import type { PickOption, PickSearch } from '../shared/form/pick-field';
import { RecordChanged } from '../shared/form/record-changed';
import { RecordView } from '../shared/form/record-view';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { AmountPipe, DayPipe, QuantityPipe } from '../shared/i18n/format-pipes';
import { RecordDeletes } from '../shared/records/record-deletes';
import { StatusBadge } from '../shared/ui/status-badge';
import { ConfirmDialog } from '../shared/ui/confirm-dialog';
import { DocumentActions } from '../shared/ui/document-actions';
import {
  type LineGroup,
  lineGroup,
  linesArray,
  purchaseOrderForm,
  purchaseOrderInput,
  purchaseOrderValues,
  refusedPlace,
  showSaved,
  shownOrderStatus,
} from './purchase-order-forms';
import { PurchaseOrderLines } from './purchase-order-lines';
import { PurchaseOrderLinesRead } from './purchase-order-lines-read';
import { PurchasesFacade } from './purchases-facade';
import {
  type ProductOption,
  PURCHASE_ORDER_STATUS_STAGES,
  PURCHASE_ORDER_STATUS_TONES,
  type PurchaseOrderInput,
  type PurchaseOrderRow,
  type Receipt,
  receivable,
  type VendorOption,
} from './purchases-types';
import { ReceiveDialog, type ReceiveDialogData } from './receive-dialog';
import { ReceiverDialog, type ReceiverDialogData } from '../shared/receivers/receiver-dialog';
import { ReceiverCorrections } from '../shared/receivers/receiver-undo';
import { RecordColumns } from '../shared/ui/record-columns';
import { StickyHeaderSize } from '../shared/ui/sticky-header-size';
import { plainDecimal } from '../shared/i18n/format';

/** What an order will offer once its planned modules ship, shown « Bientôt » beside what it offers today. */
export const PURCHASE_ORDER_PLANNED: readonly PlannedAction[] = [
  { module: 'mailing', label: 'planned_actions.send_email', icon: 'forward_to_inbox' },
];

/**
 * One order to a vendor: a new draft to fill in, a draft to revise and send, or a sent order whose goods are received,
 * all at once or in parts, then closed when the rest will not come. Only a draft changes; the API refuses anything else
 * whatever this screen shows.
 */
@Component({
  selector: 'app-purchase-order-page',
  imports: [
    ReadFailed,
    RecordColumns,
    StickyHeaderSize,
    MatButtonModule,
    MatCardModule,
    RouterLink,
    TranslatePipe,
    AmountPipe,
    DayPipe,
    DescriptorForm,
    DocumentActions,
    PartConflict,
    PurchaseOrderLines,
    PurchaseOrderLinesRead,
    RecordChanged,
    RecordView,
    StatusBadge,
    QuantityPipe,
  ],
  templateUrl: './purchase-order-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PurchaseOrderPage {
  private readonly facade = inject(PurchasesFacade);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly linesEditor = viewChild(PurchaseOrderLines);
  private readonly headerEditor = viewChild(DescriptorForm);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly dialog = inject(MatDialog);
  private readonly feedback = inject(Feedback);
  private readonly format = inject(FormatFacade);
  private readonly router = inject(Router);
  private readonly deletes = inject(RecordDeletes);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly auth = inject(AuthFacade);

  /** Bound from the route parameter by withComponentInputBinding(); absent on `purchases/new`. */
  readonly purchaseOrderId = input<string | undefined>(undefined);
  /** `?vendorId=` on a new order: the vendor it was started from, named in the header until changed. */
  readonly vendorId = input<string | undefined>(undefined);
  /** `?add=` from « Ajouter à… »: the products to put on the order's lines, once, unsaved. */
  readonly add = input<string | readonly string[] | undefined>(undefined);

  protected readonly id = computed(() => this.purchaseOrderId() ?? null);
  protected readonly tones = PURCHASE_ORDER_STATUS_TONES;
  protected readonly stages = PURCHASE_ORDER_STATUS_STAGES;
  protected readonly shownOf = shownOrderStatus;
  protected readonly busy = this.facade.busy;
  /** A copy waits for the question about what is unsaved, which nothing marks busy: pressed again, it would ask twice. */
  private readonly acting = new OneAtATime();
  private readonly translate = inject(TranslateService);
  protected readonly error = this.facade.error;
  /** Whether `error` is a read’s failure, which « Réessayer » answers; a refused step is not. */
  protected readonly readFailed = this.facade.readFailed;
  private readonly refusalFigures = inject(RefusalFigures);
  private readonly receiverCorrections = inject(ReceiverCorrections);
  /** The line above the form: what no field took, or the error's own words. */
  protected readonly refusalLine = new RefusalLine(
    this.facade.refusals,
    'purchases.errors.',
    this.translate,
    this.refusalFigures,
  );
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly mayWrite = computed(() => this.auth.hasPermission('purchase.write'));
  protected readonly mayRemove = computed(() => this.auth.hasPermission('purchase.remove'));
  protected readonly mayReceive = computed(() => this.auth.hasPermission('purchase.receive'));
  /** A price on an order is a cost: shown, typed and sent only by whoever may read costs. */
  protected readonly seesCost = computed(() => this.auth.hasPermission('product.cost.read'));
  protected readonly descriptor = purchaseOrderForm();

  /** Null while a new order is filled in; undefined until the order asked for has been read. */
  protected readonly current = computed(() => {
    const id = this.id();
    if (id === null) return null;
    const order = this.facade.order();
    return order?.id === id ? order : undefined;
  });
  protected readonly editable = computed(() => {
    const current = this.current();
    return this.mayWrite() && (current === null || current?.status === 'draft');
  });
  /**
   * What the form is of: the order and its state. Another order or another state opens a form of its own.
   */
  private readonly formKey = computed(() => {
    const current = this.current();
    return current === undefined ? null : `${current?.id ?? 'new'}|${current?.status ?? 'draft'}`;
  });
  protected readonly form = keptForm({
    id: this.formKey,
    descriptor: () => this.descriptor,
    values: () => {
      const current = this.current();
      return current === undefined ? null : purchaseOrderValues(current, this.vendorId() ?? null);
    },
  });
  /** Bumped to show the saved lines again in place of the ones shown. */
  private readonly linesVersion = signal(0);
  protected readonly lines = computed(() => {
    if (this.formKey() === null) return null;
    this.linesVersion();
    return untracked(() => {
      const current = this.current();
      return current === undefined ? null : linesArray(current?.lines ?? null);
    });
  });
  protected readonly isLinesConflict = (conflict: { field: string }): boolean =>
    conflict.field === 'lines';

  /** The saved version the order stands on, and what another person's save changed in it. */
  protected readonly sync = liveRecord({
    kind: 'purchase_order',
    // Whether « Reçu par » is asked is a setting the answer carries: a change of it reads the record again,
    // as do its vendor's name and its products', which the answer gives as they are today.
    readsAgainOn: ['setting', 'vendor', 'product', 'unit'],
    id: this.id,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      const id = this.id();
      if (companyId && id !== null) await this.facade.loadOrder(companyId, id);
    },
    saved: () => {
      const current = this.current();
      return current ? purchaseOrderValues(current) : null;
    },
    version: () => this.current()?.version ?? null,
    // The lines are one field: a line is never merged with another person's.
    parts: [
      {
        field: 'lines',
        saved: () => {
          const current = this.current();
          return current ? JSON.stringify(linesArray(current.lines).getRawValue()) : null;
        },
        shown: () => JSON.stringify(this.lines()?.getRawValue() ?? []),
        take: () => this.linesVersion.update((version) => version + 1),
      },
    ],
  });

  /** What is typed and not saved, header and lines each, so leaving the page asks first. */
  private readonly savedHeader = computed(() => {
    const current = this.current();
    return current === undefined ? null : purchaseOrderValues(current, this.vendorId() ?? null);
  });
  protected readonly headerChanges = unsavedChanges(this.form, this.savedHeader);
  private readonly savedLines = computed(() => {
    const current = this.current();
    return current === undefined ? null : linesArray(current?.lines ?? null).getRawValue();
  });
  protected readonly lineChanges = unsavedChanges(this.lines, this.savedLines);
  private readonly changes = computed(() => this.headerChanges() + this.lineChanges());
  /** The number the draft would carry if sent now, said on the question before sending; null until known. */
  private readonly numbering = new DraftPreview(
    () => (this.company() && this.canSend() ? (this.current() ?? null) : null),
    (draft) => this.facade.nextNumber(this.company()?.id ?? '', draft.id),
  );

  /**
   * What sending will do, said precisely before it is done, as an invoice's issue is: the number, the vendor and,
   * to whoever may read its prices, its total. Until the number is known, or while something typed is unsaved
   * (sending saves it first), the question says what sending does in general.
   */
  private sendPreview(): { message: string; messageParams?: Record<string, string> } {
    const current = this.current();
    const number = this.numbering.value();
    if (!current || number === null || this.changes() > 0)
      return { message: 'purchases.actions.send_message' };
    const currency = this.company()?.currency;
    if (current.totalNet === null || currency === undefined)
      return {
        message: 'purchases.actions.send_message_numbered',
        messageParams: { number, vendor: current.vendorName },
      };
    return {
      message: 'purchases.actions.send_message_numbered_total',
      messageParams: {
        number,
        vendor: current.vendorName,
        total: typedText(
          `${this.format.amount(current.totalNet, current.currencyScale)} ${currency}`,
        ),
      },
    };
  }

  private sendConfirm(): ActionConfirm {
    return {
      kind: 'corrigeable',
      title: 'purchases.actions.send_title',
      ...this.sendPreview(),
      confirmLabel: 'purchases.actions.send',
      keepLabel: 'purchases.actions.keep',
    };
  }

  /** The id of the vendor the form names, saved or just chosen; null for nobody. */
  private readonly vendorNamed = signal<string | null>(null);
  /** Bumped to read the vendor the form names again, once its read failed. */
  private readonly vendorAsked = signal(0);
  /** Who the header names, as the picker answered it; the form carries the id. */
  private readonly vendor = signal<VendorOption | null>(null);
  private readonly knownVendors = new Map<string, VendorOption>();
  protected readonly vendorShown = computed((): PickOption | null => {
    const vendor = this.vendor();
    return vendor === null ? null : { id: vendor.id, code: vendor.number, name: vendor.name };
  });
  /** The vendor the saved order names, which a conflict shows by its name. */
  protected readonly savedVendor = computed((): PickOption | null => {
    const current = this.current();
    return current == null ? null : { id: current.vendorId, code: '', name: current.vendorName };
  });
  protected readonly searchVendors: PickSearch = async (words) => {
    const companyId = this.company()?.id;
    if (!companyId) return [];
    const found = await this.facade.pickVendors(companyId, { words });
    if (found === null) return null;
    for (const vendor of found) this.knownVendors.set(vendor.id, vendor);
    return found.map((vendor) => ({ id: vendor.id, code: vendor.number, name: vendor.name }));
  };
  /** The products the saved order names, read by id once it is open. */
  protected readonly named = signal<ReadonlyMap<string, ProductOption>>(new Map());
  /**
   * The vendor's own code for each product the saved order names, read again on every save; none while the form names
   * another vendor, whose codes come with the save.
   */
  protected readonly vendorCodes = computed(() => {
    const current = this.current();
    if (!current || this.vendorNamed() !== current.vendorId) return new Map<string, string>();
    return new Map(
      current.lines.flatMap((line) =>
        line.vendorCode === null ? [] : [[line.productId, line.vendorCode] as const],
      ),
    );
  });

  /** The order read rather than filled in, once it no longer changes. */
  protected readonly asView = computed(() => !this.editable() && this.current() != null);
  /** Whom a sent order went to, as it recorded them: number and name. */
  protected readonly viewPicked = computed((): Record<string, string> => {
    const current = this.current();
    if (!current) return {};
    const number = current.recordedVendorNumber ?? this.vendor()?.number ?? null;
    return { vendorId: number === null ? current.vendorName : `${number} · ${current.vendorName}` };
  });
  /** Something changed since that refusal: the line it names by its place may be right by now, or gone. */
  private readonly lineMended = signal(false);
  private readonly refusals = new DocumentRefusals(
    () => [this.form(), this.lines()],
    () => this.lineMended.set(true),
  );
  /** Where the last save was refused on a line, by line and field. */
  protected readonly refusedLine = computed(() => {
    const field = this.facade.refused();
    if (field === null || this.lineMended()) return null;
    const place = refusedPlace(field);
    return place.line === null ? null : place;
  });
  /** Each receipt's lines with what they brought of which line, for the history under the lines. */
  protected readonly receipts = computed(() => {
    const current = this.current();
    if (!current) return [];
    const byId = new Map(current.lines.map((line) => [line.id, line]));
    return [...current.receipts].reverse().map((receipt) => ({
      ...receipt,
      lines: receipt.lines.map((line) => ({ ...line, of: byId.get(line.orderLineId) ?? null })),
    }));
  });

  protected readonly planned = computed(() => (this.current() ? PURCHASE_ORDER_PLANNED : []));
  protected readonly canSend = computed(
    () => this.current()?.status === 'draft' && this.mayWrite(),
  );
  protected readonly canReceive = computed(() => {
    const status = this.current()?.status;
    return status !== undefined && receivable(status) && this.mayReceive();
  });
  protected readonly canClose = computed(
    () => this.current()?.status === 'partly_received' && this.mayWrite(),
  );
  /**
   * A draft or a sent order is cancelled by whoever writes orders; a draft's cancel is left out where the company offers
   * it only once a delete is refused and the API says nothing names it, but only for whoever is offered its delete:
   * anyone else keeps the one way to end it.
   */
  protected readonly canCancel = computed(() => {
    const current = this.current();
    const status = current?.status;
    return (
      (status === 'sent' ||
        (status === 'draft' && (current?.offersCancel !== false || !this.mayRemove()))) &&
      this.mayWrite()
    );
  });

  /**
   * What the order offers, declared once for the bar beside its title. The state's next step is the primary one:
   * sending a draft, receiving a sent order or the rest of one partly received.
   */
  protected readonly actions = computed<ScreenAction[]>(() => {
    const busy = this.busy();
    return [
      {
        id: 'save',
        shortcut: 's',
        label: 'purchases.actions.save',
        icon: 'save',
        // Kept in a phone's bar, or a new order there offers no way to save it.
        keep: true,
        disabled: busy,
        run: () => void this.save(),
        shown: this.editable() && this.form() !== null,
      },
      {
        id: 'revert',
        label: 'form.revert',
        icon: 'restart_alt',
        disabled: busy,
        run: () => this.revert(),
        shown: this.editable() && this.form() !== null && this.changes() > 0,
      },
      {
        id: 'send',
        next: true,
        label: 'purchases.actions.send',
        icon: 'send',
        primary: true,
        disabled: busy,
        run: () => void this.send(),
        shown: this.canSend(),
        confirm: this.sendConfirm(),
        // Another document may have taken the number since the draft was read: the question waits for the one it gets now.
        before: async () => {
          await this.numbering.readNow();
          return true;
        },
        confirmNow: () => this.sendConfirm(),
      },
      {
        id: 'receive',
        next: true,
        label: 'purchases.actions.receive',
        icon: 'move_to_inbox',
        primary: true,
        disabled: busy,
        run: () => void this.openReceive(),
        shown: this.canReceive(),
      },
      {
        id: 'pdf',
        label: this.pdfLabel(),
        icon: 'picture_as_pdf',
        href: this.pdfUrl() ?? undefined,
        shown: this.pdfUrl() !== null,
      },
      {
        id: 'close',
        label: 'purchases.actions.close',
        icon: 'check_circle',
        disabled: busy,
        run: () => void this.close(),
        shown: this.canClose(),
        confirm: {
          kind: 'definitif',
          title: 'purchases.actions.close_title',
          message: 'purchases.actions.close_message',
          subject: wordsOf(this.current()?.number, this.current()?.vendorName),
          confirmLabel: 'purchases.actions.close',
          keepLabel: 'purchases.actions.keep',
        },
      },
      {
        id: 'duplicate',
        label: 'document.duplicate',
        icon: 'content_copy',
        disabled: busy,
        run: () => void this.acting.run(() => this.duplicate()),
        // Whatever its state: the copy is a new draft carrying what was typed, none of what the order earned since.
        shown: this.mayWrite() && this.current() != null,
      },
      {
        id: 'cancel',
        label: 'purchases.actions.cancel',
        icon: 'block',
        destructive: true,
        disabled: busy,
        run: () => void this.cancel(),
        shown: this.canCancel(),
        confirm: {
          kind: 'definitif',
          title: 'purchases.actions.cancel_title',
          message: 'purchases.actions.cancel_message',
          subject: wordsOf(this.current()?.number, this.current()?.vendorName),
          confirmLabel: 'purchases.actions.confirm_cancel',
          keepLabel: 'purchases.actions.keep',
        },
      },
      {
        id: 'delete',
        label: 'records.delete',
        icon: 'delete',
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps the draft a day. A draft a receipt
        // names is refused, the toast saying by what.
        destructive: true,
        undoable: true,
        disabled: busy,
        run: () => void this.remove(),
        shown: this.current()?.status === 'draft' && this.mayWrite() && this.mayRemove(),
      },
    ];
  });

  /** A copy of the order as a new draft, which is where the person then continues. */
  private async duplicate(): Promise<void> {
    const companyId = this.company()?.id;
    const current = this.current();
    if (!companyId || !current || this.busy()) return;
    // The copy takes this page's place, and is made of what is saved: what is typed here is asked about first.
    if (!(await firstValueFrom(this.unsaved.confirmLeave()))) return;
    const copy = await this.facade.duplicate(companyId, current.id);
    if (copy === null) return;
    this.feedback.success('document.duplicated');
    await this.router.navigate(['/purchases', copy.id]);
  }

  /** Deletes the draft, then leaves its page for the list once it is gone; what was typed in it goes with it. */
  private async remove(): Promise<void> {
    const companyId = this.company()?.id;
    const current = this.current();
    if (!companyId || !current) return;
    const gone = await this.deletes.remove(companyId, 'purchase_order', [
      { id: current.id, label: current.number ?? current.vendorName },
    ]);
    if (!gone) return;
    this.unsaved.savedAndLeaving();
    await this.router.navigate(['/purchases']);
  }

  /**
   * The printed order carries its prices, which are costs: a cost reader is offered it, and anyone else only when the
   * company lets them print it without its prices, which the order says.
   */
  protected readonly pdfUrl = computed(() => {
    const companyId = this.company()?.id;
    const current = this.current();
    return companyId && current?.printable === true
      ? this.facade.pdfUrl(companyId, current.id)
      : null;
  });

  /** A draft's PDF is a preview; whoever may not read costs is told the copy carries no price. */
  private readonly pdfLabel = computed(() => {
    const draft = this.current()?.status === 'draft';
    if (this.seesCost()) return draft ? 'purchases.actions.pdf_draft' : 'purchases.actions.pdf';
    return draft
      ? 'purchases.actions.pdf_draft_without_prices'
      : 'purchases.actions.pdf_without_prices';
  });

  constructor() {
    // The same list the bar draws also answers the keyboard, the palette and the "?" sheet.
    inject(ScreenActions).declare(this.actions);
    takeInAdded({
      add: this.add,
      ready: () => {
        const current = this.current();
        if (current === undefined || this.lines() === null) return null;
        return { id: current?.id ?? null, editable: this.editable() };
      },
      take: (asked) => this.takeIn(asked),
    });
    effect(() => {
      const companyId = this.company()?.id;
      const id = this.id();
      untracked(() => {
        if (companyId) void this.facade.loadOrder(companyId, id);
      });
    });
    followPickedNames({
      kind: 'vendor',
      picked: this.vendor,
      known: this.knownVendors,
      saved: () => this.current()?.vendorId,
      read: async (ids) => {
        const companyId = this.company()?.id;
        return companyId ? this.facade.pickVendors(companyId, { ids }) : null;
      },
    });
    // The picker shows what the form names: picked here, or read by id when the form opens on one.
    effect((onCleanup) => {
      const form = this.form();
      const companyId = this.company()?.id;
      this.vendorAsked();
      if (form === null || !companyId) return;
      const show = (vendorId: unknown): void => {
        this.vendorNamed.set(typeof vendorId === 'string' && vendorId !== '' ? vendorId : null);
        if (typeof vendorId !== 'string' || vendorId === '') {
          this.vendor.set(null);
          return;
        }
        if (this.vendor()?.id === vendorId) return;
        const known = this.knownVendors.get(vendorId);
        if (known) {
          this.vendor.set(known);
          return;
        }
        // Another order's vendor is never shown on this one while its own is read.
        this.vendor.set(null);
        void this.facade.pickVendors(companyId, { ids: [vendorId] }).then((read) => {
          const found = read?.[0];
          if (found) this.knownVendors.set(found.id, found);
          if (form.controls['vendorId']?.value === vendorId) this.vendor.set(found ?? null);
        });
      };
      untracked(() => show(form.controls['vendorId']?.value));
      const subscription = form.controls['vendorId']?.valueChanges
        .pipe(takeUntilDestroyed(this.destroyRef))
        .subscribe((vendorId) => {
          show(vendorId);
          if (this.error() === 'vendor_unavailable') this.facade.clearError();
        });
      onCleanup(() => subscription?.unsubscribe());
    });
    // The products the order names, read once per order: a line shows its product and its unit before any search. A
    // product or a unit renamed elsewhere is read again, or the draft's lines would go on calling it as before.
    const readNamed = async (companyId: string, ids: readonly string[]): Promise<void> => {
      const found = await this.facade.pickProducts(companyId, { ids });
      if (found === null) return;
      this.named.update((named) => new Map([...named, ...found.map((p) => [p.id, p] as const)]));
    };
    effect(() => {
      const companyId = this.company()?.id;
      const current = this.current();
      if (!companyId || !current) return;
      const ids = [...new Set(current.lines.map((line) => line.productId))].sort();
      untracked(() => {
        if (!ids.every((id) => this.named().has(id))) void readNamed(companyId, ids);
      });
    });
    inject(LiveChanges).reloadOn(
      ['product', 'unit'],
      async () => {
        const companyId = this.company()?.id;
        if (!companyId || !this.editable()) return;
        const picked = this.lines()?.getRawValue() ?? [];
        const ids = [...new Set(picked.map((line) => line.productId))].filter((id) => id !== '');
        if (ids.length > 0) await readNamed(companyId, ids);
      },
      this.destroyRef,
    );
    effect(() => {
      const lines = this.lines();
      const editable = this.editable();
      if (lines === null) return;
      untracked(() => (editable ? lines.enable() : lines.disable()));
    });
  }

  /**
   * « Réessayer », offered only after a read failed: read again as on opening, an open order merged into its form, the
   * vendor the form names too, whose own read may be the one that failed. The products are read with the order.
   */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (!companyId) return;
    if (this.current() !== null) void this.sync.readAgain();
    else void this.facade.loadOrder(companyId, this.id());
    this.vendorAsked.update((asked) => asked + 1);
  }

  /** What the first save made, which what is typed meanwhile is saved into. */
  private readonly firstSave = new FirstSave<PurchaseOrderRow>(this.form, this.sync);

  protected async save(): Promise<void> {
    const companyId = this.company()?.id;
    const showed = this.sync.sending();
    const input = this.collect();
    if (!companyId || input === null) return;
    const id = this.id();
    if (id === null) {
      const created = await this.firstSave.keep(
        () => this.facade.create(companyId, input),
        (made) => this.facade.revise(companyId, made.id, input, made.version),
      );
      if (created !== null) {
        this.feedback.success('purchases.saved');
        if (this.firstSave.typedMeanwhile(showed)) {
          await this.save();
          return;
        }
        // It exists now: going to it is not leaving unsaved work.
        this.unsaved.savedAndLeaving();
        await this.router.navigate(['/purchases', created.id], { replaceUrl: true });
      } else {
        await this.refused(showed);
      }
    } else if ((await this.facade.revise(companyId, id, input, this.sync.version())) !== null) {
      this.revisedHere(showed);
      this.feedback.success('purchases.saved');
    } else {
      await this.refused(showed);
    }
  }

  /**
   * The form and the lines now stand on what this tab saved: the lines are drawn again from what the API kept, so a
   * price typed « 2,50 » and kept as 2.5 reads as saved rather than as a change.
   */
  private revisedHere(showed: Shown): void {
    const form = this.form();
    const lines = this.lines();
    const saved = this.current()?.lines ?? null;
    const asSent = JSON.stringify(lines?.getRawValue() ?? []) === showed.parts.get('lines');
    if (lines !== null && saved !== null && asSent && saved.length === lines.length) {
      showSaved(lines, saved);
      lines.markAsPristine();
      lines.markAsUntouched();
    }
    if (form !== null) this.sync.savedHere(form, showed);
    this.refusals.drop();
  }

  /** Back to the saved order, or to what a new one opened on: its header, the vendor with it, and its lines. */
  private revert(): void {
    const form = this.form();
    if (form !== null) revertToSaved(form, this.savedHeader());
    this.refusals.drop();
    this.linesVersion.update((version) => version + 1);
  }

  /** Reads the document again when a step was refused for the state it has moved to, and says so; null otherwise. */
  private movedOn(): Promise<void> | null {
    const moved = movedOnRefusal(this.facade.error(), this.facade.refusals());
    if (moved === null) return null;
    this.facade.clearError();
    return this.sync.movedOn(
      refusedError(this.translate, moved, moved.params, this.refusalFigures),
    );
  }

  /**
   * A step refused for the state the document has moved to reads it again and says that refusal; a save made over a
   * version saved since is merged and said; any other refusal stays as the screen shows it.
   */
  private async refused(showed: Shown): Promise<void> {
    const moved = this.movedOn();
    if (moved !== null) return moved;
    if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere(showed)) === 'mine') {
        this.feedback.success('purchases.saved');
      }
      return;
    }
    this.showRefused(this.facade.refusals());
  }

  /**
   * Each field the API refused, said under it: a line's on its line, the vendor and the rest of the header in its
   * form. The line above the form stays for what is refused as a whole.
   */
  private showRefused(refusals: readonly FieldRefusal[]): void {
    this.lineMended.set(false);
    // Held even with no field named: the line said as a whole is put right by a change too.
    if (refusals.length === 0) return this.refusals.held();
    const header = this.linesEditor()?.showRefused(refusals) ?? refusals;
    const unplaced = header.length > 0 ? (this.headerEditor()?.showRefused(header) ?? header) : [];
    this.refusalLine.placed(refusals, unplaced);
    this.refusals.held();
  }

  protected async send(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    const showed = this.sync.sending();
    const input = this.collect();
    if (!companyId || id === null || input === null) return;
    const kind = kindAmong(this.actions(), 'send');
    const sent = await this.facade.reviseAndSend(companyId, id, input, this.sync.version(), () =>
      this.revisedHere(showed),
    );
    if (sent === null) await this.refused(showed);
    if (sent === null || kind === undefined) return;
    const next = this.mayReceive()
      ? { key: 'purchases.suggest.receive', run: () => void this.openReceive(sent) }
      : undefined;
    // An order whose prices the reader may not see, or are unknown, is said without its total.
    const currency = this.company()?.currency;
    if (sent.totalNet === null || currency === undefined) {
      this.feedback.effect(
        'purchases.sent',
        { number: sent.number ?? '', party: sent.vendorName },
        kind,
        next,
      );
    } else {
      const total = { amount: sent.totalNet, scale: sent.currencyScale, currency };
      this.feedback.effect(
        'purchases.sent_total',
        documentOutcome(this.format, sent, sent.vendorName, total),
        kind,
        next,
      );
    }
  }

  /**
   * The goods that came, asked in a dialog that records them itself and stays open on a refusal: the order on screen's,
   * or those of the one a toast `named`, which may have left it by the time its step is pressed.
   */
  protected async openReceive(named?: PurchaseOrderRow): Promise<void> {
    const companyId = this.company()?.id;
    const current = theOneNamed(named, this.current());
    if (!companyId || current === null || this.busy()) return;
    const receiving = await this.facade.receiving(companyId, current.id);
    if (receiving === null) {
      if (this.id() !== current.id)
        saidOfTheOneLeft(this.feedback, 'purchases.errors', this.facade);
      return;
    }
    let left = current;
    const rule = current.receiverRule ?? 'optional';
    const data: ReceiveDialogData = {
      ...(rule === 'off'
        ? {}
        : {
            receiver: {
              required: rule === 'required',
              members: this.facade.receivers(companyId),
            },
          }),
      subject: wordsOf(current.number, current.vendorName),
      lines: current.lines,
      receiving,
      seesCost: this.seesCost(),
      timeZone: this.company()?.timezone ?? null,
      issueDate: current.issueDate,
      receive: async (input) => {
        const order = await this.facade.receive(companyId, current.id, input);
        if (order !== null) {
          left = order;
          return null;
        }
        const field = this.facade.refused();
        const refusals = this.facade.refusals();
        return {
          // Null is a refusal an interceptor has said already, which the dialog adds nothing to.
          code: this.facade.error(),
          field,
          refusal: refusals.find((refusal) => refusal.field === field) ?? refusals[0] ?? null,
        };
      },
    };
    const received = await firstValueFrom(
      this.dialog
        .open<ReceiveDialog, ReceiveDialogData, boolean>(ReceiveDialog, {
          data,
          autoFocus: 'first-tabbable',
          width: '48rem',
          maxWidth: '100vw',
        })
        .afterClosed(),
    );
    if (received === true) {
      const status = theOneNamed(left, this.facade.order())?.status;
      this.feedback.success(
        status === 'received' ? 'purchases.received_all' : 'purchases.received_part',
      );
    } else {
      // The dialog said why; the page behind it keeps nothing of a receipt left unrecorded, and reads again an order
      // refused for the state it has moved to.
      const moved = movedOnRefusal(this.facade.error(), this.facade.refusals()) !== null;
      this.facade.clearError();
      if (moved && this.id() === current.id) await this.sync.savedBeside();
    }
  }

  /**
   * Whether a receipt's « Reçu par » can be put right here: by whoever receives goods, while the company's receipts
   * name someone, or to take away a receiver recorded before they were switched off, a deleted account's included.
   */
  protected receiverCorrectable(receipt: Receipt): boolean {
    return (
      this.mayReceive() &&
      receipt.cancelledAt === null &&
      ((this.current()?.receiverRule ?? 'optional') !== 'off' ||
        receipt.receivedBy !== null ||
        receipt.receivedByDeletedAccount)
    );
  }

  /** « Reçu par » put right on a receipt, in the dialog every document shares; said once saved. */
  protected async correctReceiver(receipt: Receipt): Promise<void> {
    const companyId = this.company()?.id;
    const current = this.current();
    if (!companyId || !current || this.busy()) return;
    const saved = await firstValueFrom(
      this.dialog
        .open<ReceiverDialog, ReceiverDialogData, boolean>(ReceiverDialog, {
          data: {
            subject: wordsOf(current.number, current.vendorName),
            title: 'purchases.receipts.correct_receiver',
            current: receipt.receivedBy,
            required: current.receiverRule === 'required',
            contacts: this.facade.receivers(companyId),
            offersAdding: false,
            pickedHint: 'receivers.a_member',
            save: (receivedBy) =>
              this.facade.correctReceiver(companyId, current.id, receipt.id, receivedBy),
          },
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (saved !== true) return;
    const receiverOf = (order: PurchaseOrderRow | null | undefined) =>
      order?.receipts.find((held) => held.id === receipt.id)?.receivedBy ?? null;
    this.receiverCorrections.say({
      said: 'purchases.receipts.receiver_corrected',
      before: receipt.receivedBy,
      now: receiverOf(this.current()),
      correct: (receivedBy) =>
        this.facade.correctReceiver(companyId, current.id, receipt.id, receivedBy),
      receiverOf,
      facade: this.facade,
      errors: 'purchases.errors',
    });
  }

  /**
   * Goods recorded by mistake: the receipt is cancelled whole, by whoever receives, its goods leaving the shelves and
   * waited for again. Asked first in a dialog that says so; receiving them again puts it right.
   */
  protected askCancelReceipt(receipt: Receipt): void {
    if (this.busy()) return;
    const current = this.current();
    runAction(
      {
        run: () => void this.cancelReceipt(receipt),
        confirm: {
          kind: 'corrigeable',
          title: 'purchases.receipts.cancel_title',
          message: 'purchases.receipts.cancel_message',
          messageParams: { day: this.format.day(receipt.receivedOn) },
          subject: wordsOf(current?.number, current?.vendorName),
          confirmLabel: 'purchases.receipts.confirm_cancel',
          keepLabel: 'purchases.receipts.keep',
        },
      },
      (confirm) =>
        this.dialog
          .open<ConfirmDialog, ActionConfirm, boolean>(ConfirmDialog, {
            data: confirm,
            autoFocus: 'dialog',
          })
          .afterClosed(),
    );
  }

  private async cancelReceipt(receipt: Receipt): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (!companyId || id === null || this.busy()) return;
    if ((await this.facade.cancelReceipt(companyId, id, receipt.id)) === null) {
      await this.movedOn();
      return;
    }
    this.feedback.effect('purchases.receipts.cancelled', {}, 'corrigeable');
  }

  protected async close(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (!companyId || id === null || this.busy()) return;
    const kind = kindAmong(this.actions(), 'close');
    const closed = await this.facade.close(companyId, id);
    if (closed !== null && kind !== undefined) this.feedback.effect('purchases.closed', {}, kind);
    if (closed === null) await this.movedOn();
  }

  protected async cancel(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (!companyId || id === null || this.busy()) return;
    const kind = kindAmong(this.actions(), 'cancel');
    const cancelled = await this.facade.cancel(companyId, id);
    if (cancelled !== null && kind !== undefined) {
      this.feedback.effect('purchases.cancelled', {}, kind);
    }
    if (cancelled === null) await this.movedOn();
  }

  /**
   * The products « Ajouter à… » sent here, put on the lines as scans would be, each filled in as a product chosen on a
   * line is. Only active goods are ordered from a vendor: a service or a retired product is left out, and said.
   */
  private async takeIn(asked: readonly string[]): Promise<TakenIn | null> {
    const lines = this.lines();
    const companyId = this.company()?.id;
    if (lines === null || !companyId) return null;
    const found = await this.facade.pickProducts(companyId, { ids: [...asked] });
    if (found === null) return null;
    const orderable = found.filter((product) => product.goods && product.active);
    this.named.update(
      (named) => new Map([...named, ...orderable.map((product) => [product.id, product] as const)]),
    );
    // An order line counts in its product's unit, so a line naming a product sent here counts in the unit it was read with.
    const units = new Map(orderable.map((product) => [product.id, product.unitId]));
    const seesCost = this.seesCost();
    const taken = productsIntoLines<LineGroup, ProductOption>(
      lines,
      (line) => ({
        ...line.controls,
        unitId: new FormControl(units.get(line.controls.productId.value) ?? '', {
          nonNullable: true,
        }),
      }),
      asked,
      orderable,
      (product) => {
        const line = lineGroup(null);
        line.controls.productId.setValue(product.id);
        line.controls.description.setValue(product.name);
        if (seesCost && product.costPrice !== null) {
          line.controls.unitPriceNet.setValue(plainDecimal(product.costPrice));
        }
        return line;
      },
      () => undefined,
    );
    const refused = found.length - orderable.length;
    return {
      added: taken.added,
      leftOut: taken.leftOut - refused,
      refused: { count: refused, key: 'documents.add_to.left_out_goods' },
    };
  }

  /** The header and the lines as the API takes them, or null after showing what is wrong with them. */
  private collect(): PurchaseOrderInput | null {
    const form = this.form();
    const lines = this.lines();
    if (form === null || lines === null || this.busy()) return null;
    if (revealInvalid([form, lines], this.host.nativeElement)) return null;
    return purchaseOrderInput(form.getRawValue(), lines, this.seesCost());
  }
}
