// SPDX-License-Identifier: AGPL-3.0-or-later

import { everyTax, everyUnit } from '../shared/documents/retired-choices';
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
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { RecordHistory } from '../activity/record-history';
import { documentOutcome } from '../shared/feedback/document-outcome';
import { FormatFacade } from '../shared/i18n/format-facade';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { revealInvalid } from '../shared/form/reveal-invalid';
import type { FieldError } from '../shared/form/form-builder';
import { refusedError } from '../shared/form/refusal-words';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { documentSubject } from '../shared/documents/dialog-subject';
import { movedOnRefusal, RefusalLine } from '../shared/documents/refusal-line';
import type { ReadFailure } from '../shared/errors/unknown-refusal';
import { ReadFailed } from '../shared/feedback/read-failed';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { Select, type SelectOption } from '../shared/form/select';
import { keptForm } from '../shared/form/kept/kept-form';
import { DocumentCustomer } from '../shared/documents/document-customer';
import { DocumentRefusals } from '../shared/documents/document-refusals';
import { DraftPreview } from '../shared/documents/draft-preview';
import { todayIn } from '../shared/i18n/format';
import { AmountPipe, DayPipe, QuantityPipe } from '../shared/i18n/format-pipes';
import { StatusBadge } from '../shared/ui/status-badge';
import {
  defaultDocumentTaxes,
  documentTaxOptions,
  invoiceForm,
  figuresReady,
  handsGoods,
  invoiceInput,
  invoiceValues,
  linesArray,
  type LineGroup,
  lineGroup,
  applyProduct,
  pickedCustomer,
  shownStatus,
  stillOwed,
  takeCustomerDiscount,
} from './invoice-forms';
import { PickField, type PickOption, type PickSearch } from '../shared/form/pick-field';
import { InvoiceLines } from './invoice-lines';
import { ProductScans } from '../products/scan/product-scans';
import { SCAN_FAILED, type Scan, ScanBus, type ScanOutcome } from '../shared/scan/scan-bus';
import { placedOutcome, scanIntoLines, scannedLot } from '../shared/scan/scan-lines';
import { CustomerDisplay } from '../shared/customer-display/customer-display';
import { linePriced } from '../shared/customer-display/line-price';
import { FirstSave } from '../shared/form/kept/first-save';
import { liveRecord, type Shown } from '../shared/form/live-record';
import { LiveChanges } from '../shared/realtime/live-changes';
import { PartConflict } from '../shared/form/part-conflict';
import { type ReceiverContact, receiverChoice, receiverForm } from '../shared/receivers/receiver';
import { ReceiverField } from '../shared/receivers/receiver-field';
import { RecordChanged } from '../shared/form/record-changed';
import { InvoicesFacade } from './invoices-facade';
import {
  INVOICE_DELIVERY_TONES,
  INVOICE_STATUS_TONES,
  INVOICE_STATUS_STAGES,
  type InvoiceDeliveryNote,
  type InvoiceLineDelivery,
  type CreditExcessTo,
  type CustomerOption,
  type InvoiceInput,
  type InvoiceRow,
  OPERATION_CATEGORIES,
  type OperationCategory,
  type Payment,
  type ProductOption,
} from './invoices-types';
import { Feedback } from '../shared/feedback/feedback';
import { theOneNamed } from '../shared/feedback/undone-elsewhere';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { revertToSaved, unsavedChanges } from '../shared/form/dirty-count';
import { MatDialog } from '@angular/material/dialog';
import { firstValueFrom } from 'rxjs';
import { DocumentActions } from '../shared/ui/document-actions';
import { OneAtATime } from '../shared/actions/one-at-a-time';
import type { PlannedAction } from '../shared/actions/planned-actions';
import { onRecord } from '../shared/actions/record-action';
import { kindAmong, type ActionConfirm, type ScreenAction } from '../shared/actions/screen-action';
import { runAction } from '../shared/actions/run-action';
import { ConfirmDialog } from '../shared/ui/confirm-dialog';
import { InvoiceActions, invoiceMay, isOpen, isZero } from './invoice-actions';
import { ScreenActions } from '../shared/actions/screen-actions';
import { CreditExcessDialog, type CreditExcessDialogData } from './credits/credit-excess-dialog';
import { InvoiceInstruments } from './instruments/invoice-instruments';
import { InvoiceReminders } from './reminders/invoice-reminders';
import { type RecordLead, RecordView } from '../shared/form/record-view';
import { taxNames } from './tax-names';
import {
  type ChargeLeftOutReason,
  liveFigures,
  negated,
  savesSomething,
  toDocumentFigures,
} from '../shared/documents/document-figures';
import { QuantityTotalsView } from '../shared/documents/quantity-totals';
import { productsIntoLines, takeInAdded, type TakenIn } from '../shared/documents/add-to';
import { StockMoveFailures } from '../inventory/stock-move-failures';
import { ShortSales } from '../inventory/short-sale-dialog';
import { RecordColumns } from '../shared/ui/record-columns';
import { StickyHeaderSize } from '../shared/ui/sticky-header-size';
import { typedText } from '../shared/form/typed-text';
import { SaidOf } from '../shared/form/refused/said-of';
import { OpenablePipe } from '../shell/openable-pipe';

/**
 * What an invoice will offer once its planned modules ship (docs/SPEC.md § 7, 2026-09-26 18:17, row 150), shown
 * « Bientôt » beside what it offers today.
 */
export const INVOICE_PLANNED: readonly PlannedAction[] = [
  { module: 'mailing', label: 'planned_actions.send_email', icon: 'forward_to_inbox' },
  { module: 'whatsapp', label: 'planned_actions.send_whatsapp', icon: 'chat' },
];

/** The words for each reason the figures leave a chosen charge or withholding out. */
const CHARGE_LEFT_OUT: Readonly<Record<ChargeLeftOutReason, string>> = {
  given_back_by_completing_note: 'documents.left_out.given_back',
  kept: 'documents.left_out.kept',
  not_charged: 'documents.left_out.not_charged',
  below_threshold: 'documents.left_out.below_threshold',
};

/**
 * One invoice or credit note: a new draft to fill in, a draft to revise, issue or cancel, or an issued document to
 * print, pay and correct with a credit note. Only a draft changes; the API refuses anything else whatever this
 * screen shows, and works out every figure it shows.
 */
@Component({
  selector: 'app-invoice-page',
  imports: [
    OpenablePipe,
    ReadFailed,
    RecordColumns,
    StickyHeaderSize,
    StockMoveFailures,
    MatButtonModule,
    MatCardModule,
    FormsModule,
    RouterLink,
    TranslatePipe,
    AmountPipe,
    DayPipe,
    InvoiceInstruments,
    InvoiceReminders,
    DescriptorForm,
    Select,
    DocumentActions,
    RecordView,
    InvoiceLines,
    QuantityTotalsView,
    PartConflict,
    PickField,
    ReceiverField,
    RecordChanged,
    RecordHistory,
    StatusBadge,
    QuantityPipe,
    SaidOf,
  ],
  templateUrl: './invoice-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class InvoicePage {
  private readonly facade = inject(InvoicesFacade);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly dialog = inject(MatDialog);
  private readonly shortSales = inject(ShortSales);
  private readonly feedback = inject(Feedback);
  private readonly invoiceActions = inject(InvoiceActions);
  protected readonly auth = inject(AuthFacade);
  private readonly format = inject(FormatFacade);
  private readonly router = inject(Router);
  private readonly productScans = inject(ProductScans);
  private readonly display = inject(CustomerDisplay);
  private readonly linesEditor = viewChild(InvoiceLines);
  private readonly headerEditor = viewChild(DescriptorForm);
  private readonly translate = inject(TranslateService);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  /** Set once the sale was created and is opened at its own address, which the customer display keeps showing. */
  private handedOver = false;
  /**
   * The line the customer display shows, which a scan of this tab's put there. A plain field, not a signal: the line's
   * own price is taken only from figures that arrive after the scan, never from an answer worked out before it.
   */
  private onDisplay: { readonly line: LineGroup; readonly name: string } | null = null;

  /** Bound from the route parameter by withComponentInputBinding(); absent on `invoices/new`. */
  readonly invoiceId = input<string | undefined>(undefined);
  /**
   * `?scan=` on a new document: a code a scan card sent here, played once as a scan of this page, so the product lands
   * on the first line by the same rule as any scan — a pack enters its count (docs/SPEC.md § 7, 2026-09-23, slice 2).
   */
  readonly scan = input<string | undefined>(undefined);
  /**
   * `?billTo=` on a new document: the customer « Facturer ce client » names, chosen once as if picked, then
   * forgotten by the address (docs/SPEC.md § 7, 2026-09-26, row 139).
   */
  readonly billTo = input<string | undefined>(undefined);
  /**
   * `?pay=1` on an issued document: a link straight to « Encaisser », which opens the record with its payment asked
   * once the document is read, where one is still owed, then forgotten by the address.
   */
  readonly pay = input<string | undefined>(undefined);
  /**
   * `?add=<id>&add=<id>`: the products « Ajouter à… » sent here, put on the lines once as scans would be, unsaved until
   * the person saves, then forgotten by the address.
   */
  readonly add = input<string | readonly string[] | undefined>(undefined);

  protected readonly id = computed(() => this.invoiceId() ?? null);
  protected readonly options = this.facade.options;
  protected readonly taxName = computed(() => {
    const options = this.options();
    return taxNames(options === null ? [] : everyTax(options));
  });
  /** The units the lines count in, one switched off since among them. */
  protected readonly units = computed(() => {
    const options = this.options();
    return options === null ? [] : everyUnit(options);
  });
  protected readonly busy = this.facade.busy;
  /**
   * Saves and steps, one at a time: each may wait before a request marks the page busy (the customer still being read, a
   * question's words still being fetched), and pressed again meanwhile it would ask or send twice.
   */
  private readonly acting = new OneAtATime();
  protected readonly error = this.facade.error;
  /** Whether `error` is a read’s failure, which « Réessayer » answers; a refused step is not. */
  protected readonly readFailed = this.facade.readFailed;
  private readonly refusalFigures = inject(RefusalFigures);
  /** The line above the form: what no field took, or the error's own words. */
  protected readonly refusalLine = new RefusalLine(
    this.facade.refusals,
    'invoices.errors.',
    this.translate,
    this.refusalFigures,
  );
  protected readonly scale = computed(() => this.options()?.currencyScale ?? null);
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly today = computed(() => todayIn(this.company()?.timezone));
  protected readonly mayWrite = computed(() => this.auth.hasPermission('invoice.write'));
  protected readonly mayIssue = computed(() => this.auth.hasPermission('invoice.issue'));
  protected readonly mayPay = computed(() => this.auth.hasPermission('payment.write'));
  protected readonly mayRemoveInstruments = computed(() =>
    this.auth.hasPermission('payment.remove'),
  );
  /** A credit note reverses revenue, so drafting and issuing one is a manager's, where issuing an invoice is a clerk's. */
  protected readonly mayCredit = computed(() => this.auth.hasPermission('invoice.credit'));
  /** The invoice's « Historique », for a reader of the activity journal. */
  protected readonly mayHistory = computed(() => this.auth.hasPermission('audit.read'));

  /** Null while a new invoice is filled in; undefined until the document asked for has been read. */
  protected readonly current = computed(() => {
    const id = this.id();
    if (id === null) return null;
    const invoice = this.facade.invoice();
    return invoice?.id === id ? invoice : undefined;
  });
  protected readonly isCreditNote = computed(() => this.current()?.type === 'credit_note');
  protected readonly mayReadQuotes = computed(
    () => this.auth.hasPermission('quote.read') && this.auth.hasModule('quotes'),
  );
  /**
   * Why the customer cannot change here, as a hint's key, or null: a credit note goes to the customer of the invoice it
   * corrects, and lines taken from delivery notes stay with theirs until they are taken off and saved. The API refuses
   * both; offering the change only to refuse it read as a broken screen (audit A-F2).
   */
  protected readonly customerLock = computed<string | null>(() => {
    const current = this.current();
    if (!current) return null;
    if (current.type === 'credit_note') return 'invoices.form.customer_locked_credit_note';
    const fromNotes = current.lines.some((line) => (line.sourceDeliveryNoteLineId ?? '') !== '');
    return fromNotes ? 'invoices.form.customer_locked_delivery_notes' : null;
  });
  protected readonly shown = computed(() => {
    const current = this.current();
    return current ? shownStatus(current, this.today()) : null;
  });
  protected readonly tones = INVOICE_STATUS_TONES;
  protected readonly stages = INVOICE_STATUS_STAGES;
  protected readonly deliveryTones = INVOICE_DELIVERY_TONES;
  /** The notes handing over the issued invoice's goods, the API telling them only to whoever may read notes. */
  protected readonly deliveredBy = computed<InvoiceDeliveryNote[]>(
    () => this.current()?.deliveredBy ?? [],
  );
  /** Each line of goods with what is delivered and left, shown once a note hands over any of it. */
  protected readonly deliveries = computed<InvoiceLineDelivery[]>(() =>
    this.deliveredBy().length > 0 ? (this.current()?.deliveries ?? []) : [],
  );
  /** A credit note reverses revenue, so changing its draft takes the right to draft one, as the API asks. */
  private readonly mayTouch = computed(
    () => this.mayWrite() && (!this.isCreditNote() || this.mayCredit()),
  );
  protected readonly editable = computed(() => {
    const current = this.current();
    return this.mayTouch() && (current === null || current?.status === 'draft');
  });
  /** Whether the chosen customer's regime asks for a purchase attestation, which the header then offers. */
  private readonly asksAttestation = computed(
    () => this.customer()?.asksPurchaseAttestation === true,
  );
  protected readonly descriptor = computed(() => {
    const options = this.options();
    const current = this.current();
    if (options === null || current === undefined) return null;
    return invoiceForm(options, current, this.asksAttestation());
  });
  /**
   * What the page is of: the document and its state. Reading it again yields new objects with the same content, and what it
   * is chosen from may move; neither starts the form, the lines or the customer anew over what is being typed.
   */
  private readonly documentKey = computed(() => {
    const current = this.current();
    return this.options() === null || current === undefined
      ? null
      : `${current?.id ?? 'new'}|${current?.status ?? 'draft'}`;
  });
  protected readonly form = keptForm({
    id: () => (this.current() === null ? 'new' : this.documentKey()),
    descriptor: this.descriptor,
    values: () => {
      const options = this.options();
      const current = this.current();
      return options === null || current === undefined
        ? null
        : invoiceValues(current, options, this.asksAttestation());
    },
  });
  /** Who the document is for: the picker beside the form, its row read for the regime and the discount it brings. */
  private readonly named = new DocumentCustomer<CustomerOption>({
    kind: 'customer',
    of: this.documentKey,
    saved: () => this.current()?.customerId ?? null,
    read: async (ids) => {
      const companyId = this.company()?.id;
      return companyId ? this.facade.readCustomers(companyId, ids) : null;
    },
    shown: (another) => this.chargeAsSaved(another),
  });
  protected readonly customer = this.named.row;
  /** Set while the customer named could not be read: said under the picker, which offers it again. */
  protected readonly customerUnread = this.named.unread;
  protected readonly isCustomerConflict = (conflict: { field: string }): boolean =>
    conflict.field === 'customerId';
  protected readonly isLinesConflict = (conflict: { field: string }): boolean =>
    conflict.field === 'lines';
  /** Bumped to show the saved lines again in place of the ones shown. */
  private readonly linesVersion = signal(0);
  protected readonly lines = computed(() => {
    if (this.documentKey() === null) return null;
    this.linesVersion();
    return untracked(() => {
      const options = this.options();
      const current = this.current();
      if (options === null || current === undefined) return null;
      return linesArray(current?.lines ?? [], options, this.customer());
    });
  });
  protected readonly isReceiverConflict = (conflict: { field: string }): boolean =>
    conflict.field === 'receivedBy';
  /** Who received the goods, as the draft names them; keyed like the form, so a reload does not undo typing. */
  protected readonly receiver = computed(() => {
    if (this.documentKey() === null) return null;
    return untracked(() => receiverForm(this.current()?.receivedBy ?? null));
  });
  /** The customer's contacts « Reçu par » offers, read again when the invoice goes to another customer. */
  protected readonly receiverContacts = signal<readonly ReceiverContact[]>([]);
  private readonly savedReceiver = computed(() => {
    const current = this.current();
    if (current === undefined) return null;
    const receivedBy = current?.receivedBy ?? null;
    return {
      name: receivedBy?.name ?? '',
      contactId: receivedBy?.contactId ?? null,
      addToContacts: false,
    };
  });
  /** Who is named, saved and shown, each as the one text the live record compares. */
  private savedReceiverText(): string | null {
    const saved = this.savedReceiver();
    return saved === null ? null : JSON.stringify([saved.name, saved.contactId]);
  }

  private receiverText(): string {
    const shown = this.receiver()?.getRawValue();
    return JSON.stringify([shown?.name ?? '', shown?.contactId ?? null]);
  }

  protected readonly receiverChanges = unsavedChanges(this.receiver, this.savedReceiver);

  /** The saved version the document stands on, and what another person's save changed in it. */
  protected readonly sync = liveRecord({
    kind: 'invoice',
    // Whether « Reçu par » is asked is a setting the answer carries: a change of it reads the record again,
    // as does the customer's name, which the answer gives as it is today. The units, the taxes and the
    // establishments it offers are read beside it, on a new one too.
    readsAgainOn: ['setting', 'customer', 'unit', 'tax_component', 'establishment'],
    id: this.id,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      const id = this.id();
      if (companyId) await this.facade.loadInvoice(companyId, id);
    },
    saved: () => {
      const current = this.current();
      const options = this.options();
      return current && options ? invoiceValues(current, options, this.asksAttestation()) : null;
    },
    version: () => this.current()?.version ?? null,
    // The lines and the document taxes are one field: a line is never merged with another person's; so is who received.
    parts: [
      this.named.part,
      {
        field: 'receivedBy',
        saved: () => this.savedReceiverText(),
        shown: () => this.receiverText(),
        take: () => this.showSavedReceiver(),
      },
      {
        field: 'lines',
        saved: () => {
          const current = this.current();
          const options = this.options();
          if (!current || options === null) return null;
          return this.linesText(
            linesArray(current.lines, options, this.customer()).getRawValue(),
            this.savedDocumentTaxes(),
          );
        },
        shown: () => this.linesText(this.lines()?.getRawValue() ?? [], this.documentTaxes()),
        take: () => {
          this.linesVersion.update((version) => version + 1);
          this.documentTaxes.set(this.savedDocumentTaxes());
        },
      },
    ],
  });
  protected readonly nets = computed(() => (this.current()?.lines ?? []).map((line) => line.net));
  /** Bumped by every value the form or the lines take, so the figures read what is typed now. */
  private readonly typed = signal(0);
  /**
   * The draft asks who received the goods it hands over itself, as its lines are typed, unless the customer's invoices
   * name nobody; a receiver already named stays shown, so a refusal of it is said under it rather than going unseen.
   */
  protected readonly receiverAsked = computed(() => {
    this.typed();
    const current = this.current();
    if (!this.editable() || current === undefined) return false;
    if (current?.receivedBy) return true;
    const ofGoods = current === null || (current.type === 'invoice' && !current.deposit);
    return (
      ofGoods &&
      (current?.receiverRule ?? 'optional') !== 'off' &&
      handsGoods(this.lines()?.getRawValue() ?? [])
    );
  });
  /** The establishment the document is typed at, whose shelves its lines read; null for the main one. */
  protected readonly typedEstablishment = computed(() => {
    this.typed();
    const value = this.form()?.getRawValue()['establishmentId'];
    return typeof value === 'string' && value !== '' ? value : null;
  });
  /** Neither a credit note nor a deposit takes goods out when issued, so their lines say nothing of stock. */
  protected readonly showsStock = computed(
    () =>
      this.auth.hasModule('inventory') &&
      this.auth.hasPermission('stock.read') &&
      !this.isCreditNote() &&
      !this.current()?.deposit,
  );
  /**
   * What the figures are asked for: the document as it would be saved, with the lines that can be worked out yet (a
   * line still missing its quantity, unit or price waits). A document that no longer changes, or that is not for
   * anyone yet, asks nothing.
   */
  private readonly previewDraft = computed(() => {
    this.typed();
    const companyId = this.company()?.id;
    const id = this.id();
    const form = this.form();
    const lines = this.lines();
    const customerId = this.customer()?.id ?? '';
    const documentTaxes = this.documentTaxes();
    if (!this.editable() || !companyId || form === null || lines === null || customerId === '')
      return null;
    return untracked(() => {
      const input = invoiceInput(form.getRawValue(), lines, documentTaxes, customerId);
      const positions = lines.controls.flatMap((line, index) =>
        figuresReady(line) ? [index] : [],
      );
      const sent = positions.map((index) => {
        const line = input.lines[index]!;
        // A line's figures do not depend on its words: one not described yet is still worked out.
        return line.description === '' ? { ...line, description: '…' } : line;
      });
      return {
        companyId,
        id,
        input: { ...input, lines: sent },
        positions,
        count: lines.length,
      };
    });
  });
  /** The figures as the document stands typed, from the API's one calculator, or null until it has answered. */
  protected readonly figures = liveFigures(
    () => this.previewDraft(),
    async ({ companyId, id, input, positions, count }) => {
      const body = await this.facade.preview(companyId, id, input);
      return body === null ? null : toDocumentFigures(body, positions, count);
    },
  );
  protected readonly lineFigures = computed(() => this.figures()?.lines ?? null);
  protected readonly negated = negated;
  /**
   * What the totals card shows: while the draft is edited, the figures as typed, which nothing has paid or credited
   * yet; otherwise the document as saved.
   */
  protected readonly shownTotals = computed(() => {
    const live = this.editable() ? this.figures() : null;
    if (live !== null) {
      return {
        ...live,
        live: true,
        status: 'draft',
        amountDue: live.netToPay,
        amountPaid: '0',
        amountCredited: '0',
      };
    }
    const current = this.current();
    return current ? { ...current, live: false } : null;
  });

  /**
   * What is typed and not saved, counted so that leaving the page asks first (row 45, RCH-01): the header's fields,
   * the lines against the lines the saved document would show, and who the document is for. Each part declares
   * itself to the leave guard.
   */
  private readonly savedHeader = computed(() => {
    const current = this.current();
    const options = this.options();
    return current === undefined || options === null
      ? null
      : invoiceValues(current, options, this.asksAttestation());
  });
  protected readonly headerChanges = unsavedChanges(this.form, this.savedHeader);
  private readonly savedLines = computed(() => {
    const current = this.current();
    const options = this.options();
    if (current === undefined || options === null) return null;
    return linesArray(current?.lines ?? [], options, this.customer()).getRawValue();
  });
  protected readonly lineChanges = unsavedChanges(this.lines, this.savedLines);
  /** The document's own charges chosen otherwise than saved; a new document's follow its customer. */
  private readonly documentTaxChanges = computed(() =>
    this.current() != null &&
    this.customer() !== null &&
    this.linesText([], this.documentTaxes()) !== this.linesText([], this.savedDocumentTaxes())
      ? 1
      : 0,
  );

  protected readonly customerShown = computed(() => pickedCustomer(this.customer()));
  /**
   * The document read rather than filled in, once it no longer changes (design review finding 3). A locked
   * document was a form with every control disabled, which says "you may not" where the truth is "it no longer
   * changes", and kept an empty box for every field nobody filled in.
   */
  protected readonly asView = computed(() => !this.editable() && this.current() != null);
  /**
   * Whom a locked document is for, as it recorded them when it was issued: the customer is a picker beside the form, not
   * a field of its descriptor, so the read view would otherwise never name them.
   */
  protected readonly customerOfRecord = computed(
    () => this.current()?.recordedCustomerName ?? this.customerShown()?.name ?? '',
  );
  /** The customer, read first inside « Client et établissement » once the document no longer changes. */
  protected readonly viewLead = computed<RecordLead>(() => ({
    section: 'parties',
    label: 'invoices.fields.customerId',
    value: this.customerOfRecord(),
    testId: 'invoice-view-customer',
  }));
  /** What the read view shows for the customer, which is a name rather than the id the control holds. */
  protected readonly viewPicked = computed<Record<string, string>>(() => {
    const customer = this.customerShown();
    const picked: Record<string, string> = {};
    if (customer !== null) picked['customerId'] = customer.name;
    return picked;
  });
  /** Set when saving was asked for with nobody named, since the customer is not a field the form can mark. */
  protected readonly customerMissing = signal(false);
  private readonly customerReread = viewChild('customerReread', {
    read: ElementRef<HTMLButtonElement>,
  });
  /** What the API refused the customer for (deactivated, merged into another), said under its picker. */
  protected readonly customerRefused = signal<FieldError | null>(null);
  /** What the API refused the document's taxes for, said under them. */
  protected readonly documentTaxesRefused = signal<FieldError | null>(null);
  private readonly refusals = new DocumentRefusals(
    () => [this.form(), this.lines(), this.receiver()],
    () => {
      this.customerRefused.set(null);
      this.documentTaxesRefused.set(null);
    },
  );
  protected readonly searchCustomers: PickSearch = async (words) => {
    const companyId = this.company()?.id;
    if (!companyId) return [];
    const found = await this.facade.pickCustomers(companyId, { words });
    if (found === null) return null;
    this.named.know(found);
    return found.map((customer) => pickedCustomer(customer) as PickOption);
  };
  /** The fixed charges and withholdings chosen for the document, prefilled with what the API would charge. */
  protected readonly documentTaxes = signal<readonly string[]>([]);
  protected readonly documentTaxChoices = computed(() => {
    const options = this.options();
    return options === null
      ? []
      : documentTaxOptions(options, this.customer(), this.documentTaxes());
  });

  /**
   * The charges and withholdings chosen that the figures leave out, each with why, as the API says: chosen and missing
   * from the totals, one would otherwise read as forgotten. Only a stamp is given back by the note completing its
   * invoice, and only a credit note gives anything back; only an invoice falls under a withholding's threshold.
   */
  protected readonly chargesLeftOut = computed(() => {
    const totals = this.editable() ? this.figures() : null;
    const reasons = new Map(totals?.chargesLeftOut.map((charge) => [charge.code, charge.reason]));
    const chosen = this.documentTaxes();
    return this.documentTaxChoices().flatMap((tax) => {
      const reason = chosen.includes(tax.id) ? reasons.get(tax.code) : undefined;
      if (reason === undefined || (reason === 'below_threshold') === this.isCreditNote()) return [];
      if (reason === 'given_back_by_completing_note' && tax.family !== 'stamp') return [];
      return [
        {
          id: `invoice-document-taxes-left-out-${tax.code}`,
          testId:
            reason === 'given_back_by_completing_note'
              ? 'document-taxes-stamp-held-back'
              : `document-taxes-left-out-${tax.code}`,
          tax: tax.name,
          key: CHARGE_LEFT_OUT[reason],
          threshold: tax.threshold ?? '0',
        },
      ];
    });
  });
  protected readonly documentTaxesDescribedBy = computed(() =>
    ['invoice-document-taxes-hint', ...this.chargesLeftOut().map((left) => left.id)].join(' '),
  );

  protected readonly documentTaxSelectOptions = computed<SelectOption[]>(() =>
    this.documentTaxChoices().map((tax) => ({
      value: tax.id,
      label: tax.name,
      testId: `document-tax-${tax.code}`,
    })),
  );

  /** What the document will offer once its planned modules ship, from the moment it exists. */
  protected readonly planned = computed(() => (!this.current() ? [] : INVOICE_PLANNED));
  /**
   * What the document offers, declared once for the bar beside its title (design review finding 3). The state's
   * next step is the primary: issuing a draft, recording a payment on an open invoice. Cancelling is destructive,
   * so it is in "⋮" and asks first; a credit note is rare rather than destructive, and sits there too.
   */
  protected readonly actions = computed<ScreenAction[]>(() => {
    const busy = this.busy();
    return [
      ...this.screenRevert(busy),
      {
        id: 'save',
        label: 'invoices.actions.save',
        shortcut: 's',
        icon: 'save',
        // Kept in a phone's bar, or a new document there offers no way to save it.
        keep: true,
        disabled: busy,
        run: () => void this.save(),
        shown: this.editable() && this.form() !== null,
      },
      {
        id: 'issue',
        next: true,
        label: this.isCreditNote()
          ? 'invoices.actions.issue_credit_note'
          : 'invoices.actions.issue',
        icon: 'send',
        primary: true,
        disabled: busy,
        run: () => void this.acting.run(() => this.issue()),
        shown: this.canIssue(),
        // Numbering is for good, so neither a click nor the bare key issues unasked (EFF-01, row 45). What is typed is
        // saved first, so the question quotes the figures that will be issued, and keeping the draft keeps them.
        confirm: this.issueConfirm(),
        before: async () => {
          if (!(await this.saveBeforeIssue())) return false;
          // The question says what to put right first, so it waits for what issuing gives now: the draft just saved, or a
          // tax whose mention was written since.
          await this.numbering.readNow();
          return true;
        },
        confirmNow: () => this.issueConfirm(),
      },
      {
        id: 'customer-display',
        label: 'customer_display.open',
        icon: 'connected_tv',
        rare: true,
        run: () => this.display.openWindow(),
        shown: this.editable(),
      },
      ...onRecord(this.recordActions(), this.current(), busy),
    ];
  });

  /**
   * What can be done to the document, declared once with the sheet and the list's rows: this page adds what only it
   * knows, the customer's credit, and reads the document again after an action changed it.
   */
  private readonly recordActions = computed(() =>
    this.invoiceActions.declare({
      creditBalance: () => this.creditBalance(),
      changed: () => this.reread(),
      gone: () => void this.leaveGone(),
    }),
  );
  /** The draft is deleted: what was typed in it goes with it, and the list is where the person was. */
  private async leaveGone(): Promise<void> {
    this.unsaved.savedAndLeaving();
    await this.router.navigate(['/invoices']);
  }
  /** « Rétablir »: what was typed goes back to the saved document (docs/SPEC.md § 7, 2026-10-11 08:26). */
  private screenRevert(busy: boolean): ScreenAction[] {
    return [
      {
        id: 'revert',
        label: 'form.revert',
        icon: 'restart_alt',
        disabled: busy,
        run: () => this.revert(),
        shown: this.editable() && this.form() !== null && this.changes() > 0,
      },
    ];
  }
  /** Everything typed and not saved: the header, the lines, who the document is for and who received its goods. */
  protected readonly changes = computed(
    () =>
      this.headerChanges() +
      this.lineChanges() +
      this.named.changes() +
      this.receiverChanges() +
      this.documentTaxChanges(),
  );

  /**
   * The number the draft would carry if issued now, with what it would state its operations are where the law asks,
   * said on the question before issuing; null until known.
   */
  private readonly numbering = new DraftPreview(
    () => (this.company() && this.canIssue() ? (this.current() ?? null) : null),
    (draft) => this.facade.nextNumber(this.company()?.id ?? '', draft.id),
  );
  /** The category of operations chosen in the form, saved or not; null for « from the lines » or no such field. */
  private readonly chosenOperations = computed<OperationCategory | null>(() => {
    this.typed();
    const value = this.form()?.getRawValue()['operationCategory'];
    return OPERATION_CATEGORIES.find((category) => category === value) ?? null;
  });
  /**
   * What issuing will do, said precisely before it is done (docs/SPEC.md § 7, 2026-09-26 23:04): the number, the
   * total and who it is for, and where the law asks, what its operations will be stated to be (the choice in the form,
   * else what the saved lines' products say), or that it must be said first. Until the number is known the question
   * says what issuing does in general.
   */
  private issuePreview(): { message: string; messageParams?: Record<string, string> } {
    const current = this.current();
    const preview = this.numbering.value();
    const scale = this.scale();
    const creditNote = this.isCreditNote();
    if (!current || preview === null || scale === null)
      return {
        message: creditNote
          ? 'invoices.actions.issue_credit_note_message'
          : 'invoices.actions.issue_message',
      };
    const operations = this.chosenOperations() ?? preview.operationCategory;
    const asked = this.options()?.operationCategory === true;
    return {
      message: creditNote
        ? 'invoices.actions.issue_credit_note_message_numbered'
        : !asked
          ? 'invoices.actions.issue_message_numbered'
          : `invoices.actions.issue_message_numbered_${operations ?? 'unsaid'}`,
      messageParams: {
        number: preview.number,
        total: typedText(
          `${this.format.amount(current.total, scale)} ${this.options()?.currency ?? ''}`,
        ),
        customer: current.customerName,
      },
    };
  }

  /** The taxes at 0 % that would be issued without the exemption the law asks, named: issuing is never refused for it. */
  private exemptionWarning(): Pick<ActionConfirm, 'warning'> {
    const taxes = this.numbering.value()?.taxesWithoutExemption ?? [];
    return taxes.length === 0
      ? {}
      : {
          warning: {
            message:
              taxes.length === 1
                ? 'invoices.actions.issue_without_exemption'
                : 'invoices.actions.issue_without_exemptions',
            params: { taxes: taxes.map((tax) => typedText(tax)).join(', ') },
          },
        };
  }

  private issueConfirm(): ActionConfirm {
    return this.isCreditNote()
      ? {
          kind: 'definitif',
          title: 'invoices.actions.issue_credit_note_title',
          ...this.issuePreview(),
          ...this.exemptionWarning(),
          confirmLabel: 'invoices.actions.confirm_issue',
          keepLabel: 'invoices.actions.keep',
        }
      : {
          kind: 'corrigeable',
          title: 'invoices.actions.issue_title',
          ...this.issuePreview(),
          ...this.exemptionWarning(),
          confirmLabel: 'invoices.actions.confirm_issue',
          keepLabel: 'invoices.actions.keep',
        };
  }

  /**
   * Saves what is typed before issuing is asked about: the question then quotes what the API kept, not the last
   * save. False, and nothing is asked, when the form is refused as it stands or the API refuses the save.
   */
  private async saveBeforeIssue(): Promise<boolean> {
    if (this.changes() === 0) return true;
    const companyId = this.company()?.id;
    const id = this.id();
    if (this.named.reading() !== null) await this.named.reading();
    const showed = this.sync.sending();
    const input = this.collect();
    if (!companyId || id === null || input === null) return false;
    if ((await this.facade.revise(companyId, id, input, this.sync.version())) === null) {
      await this.refused(showed);
      return false;
    }
    const form = this.form();
    const typedSince = form !== null && this.sync.typedSince(form, showed);
    this.revisedHere(showed);
    // What was typed while that save was on its way is saved in its turn, so the question quotes all of it.
    return typedSince ? this.saveBeforeIssue() : true;
  }

  /** The form now stands on what this tab saved, before anything else is asked of the document. */
  private revisedHere(showed: Shown): void {
    const form = this.form();
    if (form !== null) this.sync.savedHere(form, showed);
    this.receiverKept();
    this.refusals.drop();
  }

  /**
   * Whoever was sent is named by what the API kept, before what was typed meanwhile is saved: « Ajouter aux contacts »
   * is done, and sent again would add them twice.
   */
  private receiverSent(kept: InvoiceRow, sent: Shown): void {
    if (this.receiverText() !== sent.parts.get('receivedBy')) return;
    this.receiver()?.reset({
      name: kept.receivedBy?.name ?? '',
      contactId: kept.receivedBy?.contactId ?? null,
      addToContacts: false,
    });
  }

  /** Whoever was named is saved: « Ajouter aux contacts » is done, unless another name was typed meanwhile. */
  private receiverKept(): void {
    if (this.receiverText() === this.savedReceiverText()) this.showSavedReceiver();
  }

  /** Shows who the saved invoice names, in place of what the field holds. */
  private showSavedReceiver(): void {
    const saved = this.savedReceiver();
    if (saved !== null) this.receiver()?.reset(saved);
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
        this.receiverKept();
        this.feedback.success('invoices.saved');
      }
      return;
    }
    this.showRefused(this.facade.refusals());
  }

  /**
   * Each field the API refused, said under it: a line's on its line, the customer under its picker, the document's
   * taxes under them, the rest of the header in its form. The line above the form stays for what is refused as a whole.
   */
  private showRefused(refusals: readonly FieldRefusal[]): void {
    if (refusals.length === 0) return;
    const rest = this.linesEditor()?.showRefused(refusals) ?? refusals;
    const said = (field: string): FieldError | null => {
      const refusal = rest.find((each) => each.field === field);
      return refusal === undefined
        ? null
        : refusedError(this.translate, refusal, refusal.params, this.refusalFigures);
    };
    this.customerRefused.set(said('customerId'));
    this.documentTaxesRefused.set(said('documentTaxComponentIds'));
    const receiver = this.receiver();
    const receiverRefused = said('receivedBy');
    const receiverPlaced = receiverRefused !== null && receiver !== null && this.receiverAsked();
    if (receiverPlaced) {
      receiver.controls.name.setErrors({ refused: receiverRefused });
      receiver.controls.name.markAsTouched();
    }
    const header = rest.filter(
      (each) =>
        each.field !== 'customerId' &&
        each.field !== 'documentTaxComponentIds' &&
        !(receiverPlaced && each.field === 'receivedBy'),
    );
    const unplaced = header.length > 0 ? (this.headerEditor()?.showRefused(header) ?? header) : [];
    this.refusalLine.placed(refusals, unplaced);
    // A select of the document's own, which no wrong field above it leads the cursor to.
    if (this.documentTaxesRefused() !== null) {
      this.host.nativeElement.querySelector<HTMLElement>('[data-testid="document-taxes"]')?.focus();
    }
    this.refusals.held();
  }

  private readonly rights = computed(() => this.invoiceActions.rights());
  protected readonly canIssue = computed(() => {
    const current = this.current();
    return !!current && invoiceMay.issue(current, this.rights());
  });
  protected readonly isOpen = computed(() => {
    const current = this.current();
    return !!current && isOpen(current);
  });
  protected readonly showsPayments = computed(() => !this.isCreditNote() && this.isOpen());
  /** What the document's customer has to their credit, read each time the document is; "0" until then. */
  protected readonly creditBalance = signal('0');
  /** Why that balance could not be read, said beside the payments: applying it is not offered, and would be missed. */
  protected readonly creditUnread = signal<ReadFailure | null>(null);
  /** The customer that balance is of. */
  private creditOf: string | null = null;

  private async readCredit(companyId: string, asked: InvoiceRow): Promise<void> {
    const balance = await this.facade.customerCredit(companyId, asked.customerId);
    if (this.current() !== asked) return;
    this.creditUnread.set(typeof balance === 'string' ? null : balance.failure);
    this.creditBalance.set(typeof balance === 'string' ? balance : '0');
  }

  /** « Réessayer » beside a credit that could not be read. */
  protected rereadCredit(): void {
    const companyId = this.company()?.id;
    const current = this.current();
    if (companyId && current) void this.readCredit(companyId, current);
  }

  /** The products « Ajouter à… » sent here, put on the lines as scans would be: priced and taxed by this document's rule. */
  private async takeIn(asked: readonly string[]): Promise<TakenIn | null> {
    const lines = this.lines();
    const options = this.options();
    const companyId = this.company()?.id;
    if (lines === null || options === null || !companyId) return null;
    const found = await this.facade.pickProducts(companyId, { ids: [...asked] });
    if (found === null) return null;
    const customer = this.customer();
    return productsIntoLines<LineGroup, ProductOption>(
      lines,
      (line) => line.controls,
      asked,
      found,
      (product) => {
        const line = lineGroup(null, options, customer);
        applyProduct(line, product, options, customer?.excludedFamilies ?? []);
        return line;
      },
      (line, product) => this.linesEditor()?.scanned(line, product),
    );
  }

  /**
   * A scan on a draft puts its product on the lines as a till does: the same
   * product in the same unit counts one more, anything else starts a line. Anywhere else — an issued invoice, somebody
   * who may not read the products, a code no product holds — the card of what it names takes the scan instead.
   */
  private async scanned(scan: Scan): Promise<ScanOutcome> {
    const lines = this.lines();
    const options = this.options();
    const companyId = this.company()?.id;
    if (
      !this.editable() ||
      !this.auth.hasPermission('product.read') ||
      lines === null ||
      options === null ||
      !companyId
    ) {
      return { kind: 'unclaimed' };
    }
    const named = await this.productScans.named(scan.code);
    if (named === null) return { kind: 'unclaimed' };
    if (!named.isActive)
      return { kind: 'refused', key: 'scan.retired', params: { name: named.name } };
    const found = await this.facade.pickProducts(companyId, { ids: [named.productId] });
    if (found === null) return SCAN_FAILED;
    const [product] = found;
    if (product === undefined) return { kind: 'unclaimed' };

    const customer = this.customer();
    const placed = scanIntoLines<LineGroup>(
      lines,
      (line) => line.controls,
      {
        productId: product.id,
        unitId: product.unitId,
        count: Math.max(named.quantity, 1) * scan.times,
        lot: scannedLot(product.tracking, named),
        serial: product.tracking === 'serial',
      },
      () => {
        const line = lineGroup(null, options, customer);
        applyProduct(line, product, options, customer?.excludedFamilies ?? []);
        return line;
      },
    );
    if (placed.repeated === true)
      return { kind: 'refused', key: 'scan.serial_present', params: { name: product.name } };
    const line = lines.at(placed.index);
    this.linesEditor()?.scanned(line, product);
    // The customer sees the line the scan went onto at the product's shelf price with taxes, which the display labels
    // as such: the line's own price, after a list or a discount, takes its place once the line's figures arrive.
    this.display.show({
      name: product.name,
      quantity: placed.quantity,
      unitPrice: named.unitPriceGross,
      unitPriceNet: named.unitPriceNet,
    });
    this.onDisplay = { line, name: product.name };
    return placedOutcome(
      {
        ...placed,
        undo: () => {
          if (!placed.undo()) return false;
          // A count taken back may fall below the list's quantity break the scan reached.
          if (!placed.added) this.linesEditor()?.scanned(line, product);
          this.onDisplay = null;
          this.display.clear();
          return true;
        },
      },
      { name: product.name, unitPrice: named.unitPriceGross },
      (quantity) => this.format.quantity(quantity),
    );
  }

  /** The contacts « Reçu par » offers for this customer; an answer for a customer the draft no longer names is dropped. */
  private async readReceiverContacts(companyId: string, customerId: string): Promise<void> {
    const contacts = await this.facade.receivers(companyId, customerId);
    if (this.customer()?.id === customerId) this.receiverContacts.set(contacts);
  }

  constructor() {
    this.unsaved.declare(this.documentTaxChanges);
    // « Reçu par » offers the contacts of the customer the draft names now.
    effect(() => {
      const companyId = this.company()?.id;
      const customerId = this.customer()?.id;
      untracked(() => this.receiverContacts.set([]));
      if (!companyId || !customerId || !this.receiverAsked()) return;
      untracked(() => void this.readReceiverContacts(companyId, customerId));
    });
    // A contact added meanwhile, by a colleague or on the customer's page, is offered without leaving the draft:
    // unseen, it was typed again, ticked « Ajouter aux contacts », and the customer held the person twice.
    inject(LiveChanges).reloadOn(
      ['contact'],
      async () => {
        const companyId = this.company()?.id;
        const customerId = this.customer()?.id;
        if (companyId && customerId && this.receiverAsked()) {
          await this.readReceiverContacts(companyId, customerId);
        }
      },
      inject(DestroyRef),
    );
    // The same list the bar draws also answers the keyboard, the palette and the "?" sheet (row 45): one
    // declaration, so an action cannot be offered in one of them and missing from another.
    inject(ScreenActions).declare(this.actions);
    // A note's change is announced under the note, never under the invoice it delivers: an issued invoice is read
    // again for how far its notes deliver it. No note delivers a draft, which keeps what is typed.
    inject(LiveChanges).reloadOn(
      ['delivery_note'],
      async () => {
        const current = this.current();
        if (current && current.status !== 'draft') await this.reread();
      },
      inject(DestroyRef),
    );
    const scans = inject(ScanBus);
    scans.handle((scan) => this.scanned(scan));
    // What the customer has to their credit, read again each time the document is.
    effect(() => {
      const companyId = this.company()?.id;
      const current = this.current();
      // The balance is the customer's money: whoever may not read customers is not told of it, nor that it is unread.
      const mayUse = this.mayPay() && this.auth.hasPermission('customer.read');
      const asked = companyId && current && mayUse && this.owes(current) ? current : null;
      untracked(() => {
        // Nothing to use until it is read: another document's customer, or this one's before a payment, says nothing.
        if (asked === null || asked.customerId !== this.creditOf) {
          this.creditBalance.set('0');
          this.creditUnread.set(null);
        }
        this.creditOf = asked?.customerId ?? null;
        if (asked !== null && companyId) void this.readCredit(companyId, asked);
      });
    });
    // What the sale comes to as typed while the draft is edited, so the counter never shows the customer an
    // older total; the display shows it only after a scan of this tab's.
    effect(() => {
      const total = this.shownTotals()?.total;
      if (total !== undefined) untracked(() => this.display.total(total));
    });
    effect(() => {
      const figures = this.figures();
      untracked(() => {
        const shown = this.onDisplay;
        const lines = this.lines();
        const options = this.options();
        if (figures === null || shown === null || lines === null || options === null) return;
        const item = linePriced(
          shown.name,
          shown.line.controls.quantity.value,
          figures.lines[lines.controls.indexOf(shown.line)],
          options.currencyScale,
        );
        if (item !== null) this.display.reprice(item);
      });
    });
    inject(DestroyRef).onDestroy(() => {
      if (!this.handedOver) this.display.clear();
    });
    // Another document on the same screen is another sale: what the display showed was the last one's.
    let shownId: string | null | undefined;
    effect(() => {
      const id = this.id();
      untracked(() => {
        if (shownId !== undefined && shownId !== id) this.display.clear();
        shownId = id;
      });
    });
    effect(() => {
      // Played once per code: the address then forgets it. Lines drawn again from scratch before that happens take
      // it again, which is right, since the lines it went onto are gone.
      const code = this.scan();
      if (code === undefined || this.id() !== null || this.lines() === null) return;
      untracked(() => {
        void scans.receive(code, 'wedge');
        // The address forgets it, so a reload does not add the product a second time.
        void this.router.navigate([], {
          queryParams: { scan: null },
          queryParamsHandling: 'merge',
          replaceUrl: true,
        });
      });
    });
    takeInAdded({
      add: this.add,
      ready: () => {
        const current = this.current();
        if (this.lines() === null) return null;
        // An open draft's lines wait for the customer it names, whose regime says which taxes a line takes.
        if (current && this.editable() && !this.named.ready()) return null;
        return { id: current?.id ?? null, editable: this.editable() };
      },
      take: (asked) => this.takeIn(asked),
    });
    let payAskedFor: string | null = null;
    effect(() => {
      const current = this.current();
      if (this.pay() === undefined || !current || current.id !== this.id()) return;
      // Once per document: a payment recorded re-reads it, which must not ask for another.
      if (payAskedFor === current.id) return;
      payAskedFor = current.id;
      untracked(() => {
        void this.router.navigate([], {
          queryParams: { pay: null },
          queryParamsHandling: 'merge',
          replaceUrl: true,
        });
        // openPayment asks nothing where nothing is owed or the member may not record a payment.
        void this.openPayment();
      });
    });
    // Waits for the new document and its options only: lines drawn again before the address forgets the customer
    // must not choose it a second time over another pick. The lines read the customer when they are drawn.
    effect(() => {
      const customerId = this.billTo();
      const companyId = this.company()?.id;
      const ready = this.id() === null && this.current() === null && this.options() !== null;
      if (customerId === undefined || !companyId || !ready) return;
      untracked(async () => {
        void this.router.navigate([], {
          queryParams: { billTo: null },
          queryParamsHandling: 'merge',
          replaceUrl: true,
        });
        const found = (await this.facade.pickCustomers(companyId, { ids: [customerId] }))?.[0];
        // A customer picked meanwhile is the person's later word.
        if (found === undefined || this.customer() !== null) return;
        this.named.know([found]);
        this.chooseCustomer({ id: found.id, code: found.number, name: found.name });
      });
    });
    effect(() => {
      const companyId = this.company()?.id;
      const id = this.id();
      untracked(() => {
        if (companyId) {
          void this.facade.loadInvoice(companyId, id);
        }
      });
    });
    effect((onCleanup) => {
      const form = this.form();
      const lines = this.lines();
      const bump = (): void => this.typed.update((typed) => typed + 1);
      const subscriptions = [
        form?.valueChanges.subscribe(bump),
        lines?.valueChanges.subscribe(bump),
      ];
      onCleanup(() => subscriptions.forEach((subscription) => subscription?.unsubscribe()));
    });
    effect(() => {
      const lines = this.lines();
      const editable = this.editable();
      if (lines === null) return;
      untracked(() => (editable ? lines.enable() : lines.disable()));
    });
  }

  /** « Réessayer », offered only after a read failed: read again as on opening, an open record merged into its form. */
  protected readAgain(): void {
    if (this.current() !== null) {
      void this.sync.readAgain();
      return;
    }
    const companyId = this.company()?.id;
    if (companyId) void this.facade.loadInvoice(companyId, this.id());
  }

  /** The customer the open document names, read again after a read that failed. */
  protected rereadCustomer(): void {
    this.named.readAgain();
  }

  /** The document's taxes chosen: what was refused may be right by now. */
  protected chooseDocumentTaxes(chosen: readonly string[]): void {
    this.documentTaxes.set(chosen);
    this.refusals.drop();
  }

  /** Naming another customer charges the document what that customer would be charged, and discounts its lines so. */
  protected chooseCustomer(option: PickOption | null): void {
    const before = this.customer();
    const customer = this.named.choose(option?.id ?? null);
    // A contact is the customer's: named for another, it stays as a name typed.
    if (customer?.id !== before?.id) this.receiver()?.controls.contactId.setValue(null);
    this.customerMissing.set(customer === null);
    this.refusals.drop();
    if (this.error() === 'customer_unavailable') this.facade.clearError();
    const options = this.options();
    this.documentTaxes.set(options === null ? [] : defaultDocumentTaxes(options, customer));
    const lines = this.lines();
    if (lines !== null && customer !== null) takeCustomerDiscount(lines, before, customer);
  }

  /**
   * What the document itself is charged, or — where it named nothing — what its customer would be: once per document and
   * state, since what is ticked afterwards is the person's, and again when a customer read brings another default.
   */
  private chargeAsSaved(anotherCustomer: boolean): void {
    const document = this.documentKey();
    const ownDefault = this.current()?.documentTaxComponentIds == null;
    if (document === this.chargedAs && !(anotherCustomer && ownDefault)) return;
    this.chargedAs = document;
    this.documentTaxes.set(this.savedDocumentTaxes());
  }

  /** The document and state whose taxes were last shown as saved. */
  private chargedAs: string | null = null;

  /** Whether a payment can be recorded against this document, by this member: an open invoice with money owed. */
  private owes(document: InvoiceRow | null | undefined): boolean {
    return stillOwed(document) && this.mayPay();
  }

  protected readonly saves = savesSomething;

  /** An amount the API wrote as zero at any scale, "0" or "0.000". */
  protected readonly isZero = isZero;

  protected save(): Promise<void> {
    return this.acting.run(() => this.saveTyped());
  }

  /** What the first save made, which what is typed meanwhile is saved into. */
  private readonly firstSave = new FirstSave<InvoiceRow>(this.form, this.sync);

  private async saveTyped(): Promise<void> {
    const companyId = this.company()?.id;
    if (this.named.reading() !== null) await this.named.reading();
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
        this.feedback.success('invoices.saved');
        if (this.firstSave.typedMeanwhile(showed)) {
          this.receiverSent(created, showed);
          await this.saveTyped();
          return;
        }
        // It exists now: going to it is not leaving unsaved work, though the form still holds what was
        // typed and the record holds what the API answered (row 45's leave guard, 2026-09-20).
        this.unsaved.savedAndLeaving();
        this.handedOver = true;
        await this.router.navigate(['/invoices', created.id], { replaceUrl: true });
      } else {
        await this.refused(showed);
      }
    } else if ((await this.facade.revise(companyId, id, input, this.sync.version())) !== null) {
      this.revisedHere(showed);
      this.feedback.success('invoices.saved');
    } else {
      await this.refused(showed);
    }
  }

  protected async issue(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (this.named.reading() !== null) await this.named.reading();
    const showed = this.sync.sending();
    const input = this.collect();
    // The form is built only once the options are read, so a collected input has them.
    const options = this.options();
    if (!companyId || id === null || input === null || options === null) return;
    // Read before issuing: once issued, the screen declares what an issued document offers.
    const kind = kindAmong(this.actions(), 'issue');
    const key = this.isCreditNote() ? 'invoices.credit_note_issued' : 'invoices.issued';
    let issued = await this.facade.reviseAndIssue(companyId, id, input, this.sync.version(), () =>
      this.revisedHere(showed),
    );
    // The version each question below is asked about, read before it opens: a save made by another person while it is
    // open is then refused, never written over with what was collected before it.
    let version = this.sync.version();
    if (issued === null && this.facade.error() === 'excess_to') {
      // The credit note gives back money already paid: say where it goes, then issue it again with that.
      this.facade.clearError();
      const excessTo = await firstValueFrom(
        this.dialog
          .open<CreditExcessDialog, CreditExcessDialogData, CreditExcessTo | null>(
            CreditExcessDialog,
            {
              data: { subject: documentSubject(this.current()) },
              autoFocus: 'first-tabbable',
            },
          )
          .afterClosed(),
      );
      if (!excessTo) return;
      issued = await this.facade.reviseAndIssue(
        companyId,
        id,
        input,
        version,
        () => this.revisedHere(showed),
        excessTo,
      );
      version = this.sync.version();
    }
    // A sale beyond the stock recorded is said first, and issued again once the person confirmed it.
    if (issued === null && (await this.shortSales.confirmed(this.facade.refusals()))) {
      issued = await this.facade.reviseAndIssue(
        companyId,
        id,
        input,
        version,
        () => this.revisedHere(showed),
        undefined,
        true,
      );
    }
    if (issued === null) await this.refused(showed);
    if (issued === null || kind === undefined) return;
    // Its next step, to whoever may take it (docs/SPEC.md § 7, 2026-09-26, row 139).
    const next = this.owes(issued)
      ? { key: 'invoices.suggest.record_payment', run: () => void this.openPayment(issued) }
      : undefined;
    const total = {
      amount: issued.total,
      scale: options.currencyScale,
      currency: options.currency,
    };
    this.feedback.effect(
      key,
      documentOutcome(
        this.format,
        issued,
        issued.recordedCustomerName ?? issued.customerName,
        total,
      ),
      kind,
      next,
    );
  }

  /**
   * The document's payment, asked from the same declaration the list's rows and the sheet use: the one on screen, or
   * the one a toast `named`, which may have left it by the time its step is pressed.
   */
  protected async openPayment(named?: InvoiceRow): Promise<void> {
    const invoice = theOneNamed(named, this.current());
    if (invoice !== null && invoiceMay.pay(invoice, this.rights())) {
      await this.invoiceActions.pay(invoice, () => undefined);
    }
  }

  /**
   * Back to the saved document, or to what a new one opened on: its header, lines, customer, who received its goods and
   * the taxes it is charged.
   */
  protected revert(): void {
    const form = this.form();
    if (form !== null) revertToSaved(form, this.savedHeader());
    this.named.takeSaved();
    this.showSavedReceiver();
    this.customerMissing.set(false);
    this.refusals.drop();
    this.linesVersion.update((version) => version + 1);
    this.documentTaxes.set(this.savedDocumentTaxes());
  }

  /**
   * Read again after an action of the declaration changed it, or a cheque or traite was cashed, whose payment and what
   * is still due it shows.
   */
  protected async reread(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (companyId && id !== null) await this.facade.loadInvoice(companyId, id);
  }

  /**
   * A payment goes only once the shared question is answered, in a dialog away from the button: an inline
   * « Confirmer » drawn where « Supprimer » stood took a double click's second press as the answer. It is corrected
   * rather than undone, by recording the payment again, so the question and the toast say « corrigeable ».
   */
  protected askDeletePayment(payment: Payment): void {
    if (this.busy()) return;
    const amount = this.format.amount(payment.amount, this.scale());
    runAction(
      {
        run: () => void this.deletePayment(payment, amount),
        confirm: {
          kind: 'corrigeable',
          title: 'invoices.payments.ask_delete.title',
          message: 'invoices.payments.ask_delete.message',
          messageParams: { amount },
          subject: documentSubject(this.current()),
          confirmLabel: 'invoices.payments.confirm_delete',
          keepLabel: 'invoices.payments.keep',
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

  private async deletePayment(payment: Payment, amount: string): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (!companyId || id === null || this.busy()) return;
    if (await this.facade.deletePayment(companyId, id, payment.id)) {
      // The row goes and the amount due rises, out of sight on a phone: both are said.
      this.feedback.effect('invoices.payments.deleted', { amount }, 'corrigeable');
    } else await this.movedOn();
  }

  /** The document taxes the saved document is charged, as a new form would choose them. */
  private savedDocumentTaxes(): readonly string[] {
    const current = this.current();
    const options = this.options();
    if (!current || options === null) return [];
    return current.documentTaxComponentIds ?? defaultDocumentTaxes(options, this.customer());
  }

  private linesText(lines: unknown, documentTaxes: readonly string[]): string {
    return JSON.stringify({ lines, documentTaxes: [...documentTaxes].sort() });
  }

  /** The header, the lines and the document taxes as the API takes them, or null after showing what is wrong. */
  private collect(): InvoiceInput | null {
    const form = this.form();
    const lines = this.lines();
    if (form === null || lines === null || this.busy()) return null;
    if (this.customerUnread()) {
      // The document names a customer this page could not read: the press is answered by the way to read it again.
      this.customerReread()?.nativeElement.focus();
      return null;
    }
    const customerId = this.customer()?.id ?? '';
    this.customerMissing.set(customerId === '');
    const receiver = this.receiverAsked() ? this.receiver() : null;
    const missing = customerId === '' ? '#invoice-customer-input' : null;
    if (
      revealInvalid(
        [form, lines, ...(receiver === null ? [] : [receiver])],
        this.host.nativeElement,
        missing,
      )
    )
      return null;
    return invoiceInput(
      form.getRawValue(),
      lines,
      this.documentTaxes(),
      customerId,
      receiver === null ? null : receiverChoice(receiver),
    );
  }
}
