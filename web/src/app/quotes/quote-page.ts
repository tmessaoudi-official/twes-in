// SPDX-License-Identifier: AGPL-3.0-or-later

import { everyTax, everyUnit } from '../shared/documents/retired-choices';
import { RecordDeletes } from '../shared/records/record-deletes';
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
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatDialog } from '@angular/material/dialog';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { InvoiceLines } from '../invoices/invoice-lines';
import {
  applyProduct,
  figuresReady,
  lineGroup,
  linesArray,
  type LineGroup,
  pickedCustomer,
  takeCustomerDiscount,
} from '../invoices/invoice-forms';
import {
  liveFigures,
  negated,
  savesSomething,
  toDocumentFigures,
} from '../shared/documents/document-figures';
import type { CustomerOption, ProductOption } from '../invoices/invoices-types';
import { productsIntoLines, takeInAdded, type TakenIn } from '../shared/documents/add-to';
import { ProductScans } from '../products/scan/product-scans';
import { SCAN_FAILED, type Scan, ScanBus, type ScanOutcome } from '../shared/scan/scan-bus';
import { placedOutcome, scanIntoLines } from '../shared/scan/scan-lines';
import { CustomerDisplay } from '../shared/customer-display/customer-display';
import { linePriced } from '../shared/customer-display/line-price';
import { LineCatalogue } from '../invoices/line-catalogue';
import { taxNames } from '../invoices/tax-names';
import { OneAtATime } from '../shared/actions/one-at-a-time';
import type { PlannedAction } from '../shared/actions/planned-actions';
import { type ActionConfirm, kindAmong, type ScreenAction } from '../shared/actions/screen-action';
import { ScreenActions } from '../shared/actions/screen-actions';
import { documentOutcome } from '../shared/feedback/document-outcome';
import { Feedback } from '../shared/feedback/feedback';
import { saidOfTheOneLeft, theOneNamed } from '../shared/feedback/undone-elsewhere';
import { FormatFacade } from '../shared/i18n/format-facade';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { revealInvalid } from '../shared/form/reveal-invalid';
import type { FieldError } from '../shared/form/form-builder';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { documentSubject } from '../shared/documents/dialog-subject';
import { movedOnRefusal, refusedAsWhole, RefusalLine } from '../shared/documents/refusal-line';
import { Corrections } from '../shared/feedback/corrections';
import type { FormAnswer } from '../shared/feedback/request-state';
import { ReadFailed } from '../shared/feedback/read-failed';
import { refusedError, sayRefusal } from '../shared/form/refusal-words';
import { revertToSaved, unsavedChanges } from '../shared/form/dirty-count';
import { typedText } from '../shared/form/typed-text';
import { FileDrop } from '../shared/form/file-drop';
import { WebParameters } from '../shared/build/web-parameters';
import { keptForm } from '../shared/form/kept/kept-form';
import { DocumentCustomer } from '../shared/documents/document-customer';
import { DocumentRefusals } from '../shared/documents/document-refusals';
import { DraftPreview } from '../shared/documents/draft-preview';
import { FirstSave } from '../shared/form/kept/first-save';
import { liveRecord, type Shown } from '../shared/form/live-record';
import { LiveChanges } from '../shared/realtime/live-changes';
import { PartConflict } from '../shared/form/part-conflict';
import { PickField, type PickOption, type PickSearch } from '../shared/form/pick-field';
import { RecordChanged } from '../shared/form/record-changed';
import { type RecordLead, RecordView } from '../shared/form/record-view';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { AmountPipe, DayPipe, MomentPipe, QuantityPipe } from '../shared/i18n/format-pipes';
import { DocumentActions } from '../shared/ui/document-actions';
import { StatusBadge } from '../shared/ui/status-badge';
import {
  QuoteAnswerDialog,
  type QuoteAnswerDialogData,
  type QuoteAnswered,
} from './quote-answer-dialog';
import { DeliverPartDialog, type DeliverPartData } from '../shared/documents/deliver-part-dialog';
import { ReceiverDialog, type ReceiverDialogData } from '../shared/receivers/receiver-dialog';
import { receiverAgain, ReceiverCorrections } from '../shared/receivers/receiver-undo';
import { QuoteDepositDialog, type QuoteDepositDialogData } from './quote-deposit-dialog';
import { quoteForm, quoteInput, quoteValues, shownStatus } from './quote-forms';
import { QuotesFacade } from './quotes-facade';
import {
  QUOTE_DELIVERY_TONES,
  QUOTE_STATUS_STAGES,
  QUOTE_STATUS_TONES,
  type QuoteAttachment,
  type QuoteDeposit,
  type QuoteDeliveryNote,
  type QuoteLineDelivery,
  type QuoteInput,
  type QuoteRow,
} from './quotes-types';
import { QuantityTotalsView } from '../shared/documents/quantity-totals';
import {
  askInvoiceTarget,
  type InvoiceTarget,
  QUOTE_INVOICE_TARGET,
} from '../shared/documents/invoice-target';
import { RecordColumns } from '../shared/ui/record-columns';
import { StickyHeaderSize } from '../shared/ui/sticky-header-size';
import { refusalKey } from '../shared/errors/unknown-refusal';
import { saidAlready } from '../shared/errors/said-already';
import { FileRemovals } from '../shared/records/file-removals';
import { FileSizePipe } from '../shared/files/file-size-pipe';
import { SaidOf } from '../shared/form/refused/said-of';

/** What a quote will offer once its planned modules ship, shown « Bientôt » beside what it offers today. */
export const QUOTE_PLANNED: readonly PlannedAction[] = [
  { module: 'mailing', label: 'planned_actions.send_email', icon: 'forward_to_inbox' },
  { module: 'whatsapp', label: 'planned_actions.send_whatsapp', icon: 'chat' },
];

/**
 * One quote: a new draft to fill in, a draft to revise, mark sent or cancel, then the customer's answer to record and
 * an accepted quote to invoice. Only a draft changes; the API refuses anything else whatever this screen shows, and
 * works out every figure it shows. The lines are the invoice's editor, asking the catalogue under the quote's own
 * permission through `LineCatalogue`.
 */
@Component({
  selector: 'app-quote-page',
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
    MomentPipe,
    DescriptorForm,
    DocumentActions,
    FileDrop,
    InvoiceLines,
    QuantityTotalsView,
    PartConflict,
    PickField,
    RecordChanged,
    RecordView,
    StatusBadge,
    FileSizePipe,
    QuantityPipe,
    SaidOf,
  ],
  providers: [{ provide: LineCatalogue, useExisting: QuotesFacade }],
  templateUrl: './quote-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class QuotePage {
  private readonly facade = inject(QuotesFacade);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly dialog = inject(MatDialog);
  private readonly feedback = inject(Feedback);
  private readonly fileRemovals = inject(FileRemovals);
  private readonly format = inject(FormatFacade);
  protected readonly auth = inject(AuthFacade);
  private readonly router = inject(Router);
  private readonly deletes = inject(RecordDeletes);
  private readonly productScans = inject(ProductScans);
  private readonly display = inject(CustomerDisplay);
  /** Set once the quote was created and is opened at its own address, which the customer display keeps showing. */
  private handedOver = false;
  /**
   * The line the customer display shows, which a scan of this tab's put there. A plain field, not a signal: the line's
   * own price is taken only from figures that arrive after the scan, never from an answer worked out before it.
   */
  private onDisplay: { readonly line: LineGroup; readonly name: string } | null = null;

  /** Bound from the route parameter by withComponentInputBinding(); absent on `quotes/new`. */
  readonly quoteId = input<string | undefined>(undefined);
  /** `?customerId=` on a new quote: the customer « Nouveau devis » on a customer's page names, chosen once as if picked. */
  readonly customerId = input<string | undefined>(undefined);
  /**
   * `?add=<id>&add=<id>`: the products « Ajouter à… » sent here, put on the lines once as scans would be, unsaved until
   * the person saves, then forgotten by the address.
   */
  readonly add = input<string | readonly string[] | undefined>(undefined);
  /**
   * `?scan=` on a new quote: a code a scan card sent here, played once as a scan of this page, so the product lands on
   * the first line by the same rule as any scan, as on an invoice or a delivery note.
   */
  readonly scan = input<string | undefined>(undefined);
  private readonly linesEditor = viewChild(InvoiceLines);
  private readonly headerEditor = viewChild(DescriptorForm);
  private readonly translate = inject(TranslateService);

  protected readonly id = computed(() => this.quoteId() ?? null);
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
  private readonly receiverCorrections = inject(ReceiverCorrections);
  private readonly corrections = inject(Corrections);
  /** What the API refused of the file last sent, in its words, said where files are chosen until one is kept. */
  protected readonly fileRefused = computed((): FieldError | null => {
    const refusal = this.facade.fileRefusal();
    return refusal === null
      ? null
      : refusedError(this.translate, refusal, refusal.params, this.refusalFigures);
  });
  /** The line above the form: what no field took, or the error's own words. */
  protected readonly refusalLine = new RefusalLine(
    this.facade.refusals,
    'quotes.errors.',
    this.translate,
    this.refusalFigures,
  );
  protected readonly attachments = this.facade.attachments;
  /** What a file attached here may be, as the operator set it. */
  protected readonly fileLimits = inject(WebParameters).attachments;
  protected readonly scale = computed(() => this.options()?.currencyScale ?? null);
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly mayWrite = computed(() => this.auth.hasPermission('quote.write'));
  protected readonly mayRemove = computed(() => this.auth.hasPermission('quote.remove'));
  /** « Facturer » drafts an invoice, which takes writing invoices and the invoices module on, as the API asks. */
  protected readonly mayInvoice = computed(
    () => this.auth.hasPermission('invoice.write') && this.auth.hasModule('invoices'),
  );
  protected readonly mayReadInvoices = computed(
    () => this.auth.hasPermission('invoice.read') && this.auth.hasModule('invoices'),
  );
  /** « Livrer » drafts a delivery note, which takes writing notes and the delivery notes module on, as the API asks. */
  protected readonly mayDeliver = computed(
    () => this.auth.hasPermission('delivery_note.write') && this.auth.hasModule('delivery_notes'),
  );
  protected readonly mayReadNotes = computed(
    () => this.auth.hasPermission('delivery_note.read') && this.auth.hasModule('delivery_notes'),
  );

  /** Null while a new quote is filled in; undefined until the quote asked for has been read. */
  protected readonly current = computed(() => {
    const id = this.id();
    if (id === null) return null;
    const quote = this.facade.quote();
    return quote?.id === id ? quote : undefined;
  });
  protected readonly shown = computed(() => {
    const current = this.current();
    return current ? shownStatus(current) : null;
  });
  protected readonly tones = QUOTE_STATUS_TONES;
  protected readonly deliveryTones = QUOTE_DELIVERY_TONES;
  protected readonly stages = QUOTE_STATUS_STAGES;
  protected readonly editable = computed(() => {
    const current = this.current();
    return this.mayWrite() && (current === null || current?.status === 'draft');
  });
  protected readonly descriptor = computed(() => {
    const options = this.options();
    const current = this.current();
    if (options === null || current === undefined) return null;
    return quoteForm(options, current);
  });
  /**
   * What the page is of: the quote and its state. Reading it again yields new objects with the same content, and what it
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
      return options === null || current === undefined ? null : quoteValues(current, options);
    },
  });
  /** Who the quote is for: the picker beside the form, its row read for the regime and the discount it brings. */
  private readonly named = new DocumentCustomer<CustomerOption>({
    kind: 'customer',
    of: this.documentKey,
    saved: () => this.current()?.customerId ?? null,
    read: async (ids) => {
      const companyId = this.company()?.id;
      return companyId ? this.facade.readCustomers(companyId, ids) : null;
    },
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
  /** The saved version the quote stands on, and what another person's save changed in it. */
  protected readonly sync = liveRecord({
    kind: 'quote',
    // Whether « Reçu par » is asked is a setting the answer carries: a change of it reads the record again,
    // as does the customer's name, which the answer gives as it is today. The units, the taxes and the
    // establishments it offers are read beside it, on a new one too.
    readsAgainOn: ['setting', 'customer', 'unit', 'tax_component', 'establishment'],
    id: this.id,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      const id = this.id();
      if (companyId) await this.facade.loadQuote(companyId, id);
    },
    saved: () => {
      const current = this.current();
      const options = this.options();
      return current && options ? quoteValues(current, options) : null;
    },
    version: () => this.current()?.version ?? null,
    // The lines are one field: a line is never merged with another person's.
    parts: [
      this.named.part,
      {
        field: 'lines',
        saved: () => {
          const current = this.current();
          const options = this.options();
          if (!current || options === null) return null;
          return JSON.stringify(linesArray(current.lines, options, this.customer()).getRawValue());
        },
        shown: () => JSON.stringify(this.lines()?.getRawValue() ?? []),
        take: () => this.linesVersion.update((version) => version + 1),
      },
    ],
  });
  protected readonly nets = computed(() => (this.current()?.lines ?? []).map((line) => line.net));
  /** Bumped by every value the form or the lines take, so the figures read what is typed now. */
  private readonly typed = signal(0);
  /** The establishment the document is typed at, whose shelves its lines read; null for the main one. */
  protected readonly typedEstablishment = computed(() => {
    this.typed();
    const value = this.form()?.getRawValue()['establishmentId'];
    return typeof value === 'string' && value !== '' ? value : null;
  });
  protected readonly showsStock = computed(
    () => this.auth.hasModule('inventory') && this.auth.hasPermission('stock.read'),
  );
  /**
   * What the figures are asked for: the quote as it would be saved, with the lines that can be worked out yet. A quote
   * that no longer changes, or that is not for anyone yet, asks nothing.
   */
  private readonly previewDraft = computed(() => {
    this.typed();
    const companyId = this.company()?.id;
    const id = this.id();
    const form = this.form();
    const lines = this.lines();
    const customerId = this.customer()?.id ?? '';
    if (!this.editable() || !companyId || form === null || lines === null || customerId === '')
      return null;
    return untracked(() => {
      const input = quoteInput(form.getRawValue(), lines, customerId);
      const positions = lines.controls.flatMap((line, index) =>
        figuresReady(line) ? [index] : [],
      );
      const sent = positions.map((index) => {
        const line = input.lines[index]!;
        // A line's figures do not depend on its words: one not described yet is still worked out.
        return line.description === '' ? { ...line, description: '…' } : line;
      });
      return { companyId, id, input: { ...input, lines: sent }, positions, count: lines.length };
    });
  });
  /** The figures as the quote stands typed, from the API's one calculator, or null until it has answered. */
  protected readonly figures = liveFigures(
    () => this.previewDraft(),
    async ({ companyId, id, input, positions, count }) => {
      const body = await this.facade.preview(companyId, id, input);
      return body === null ? null : toDocumentFigures(body, positions, count);
    },
  );
  protected readonly lineFigures = computed(() => this.figures()?.lines ?? null);
  protected readonly negated = negated;
  protected readonly saves = savesSomething;
  /** What the totals card shows: the figures as typed while the draft is edited, otherwise the quote as saved. */
  protected readonly shownTotals = computed(() => {
    const live = this.editable() ? this.figures() : null;
    if (live !== null) return { ...live, live: true };
    const current = this.current();
    return current ? { ...current, live: false } : null;
  });

  /** What is typed and not saved, counted so that leaving the page asks first. */
  private readonly savedHeader = computed(() => {
    const current = this.current();
    const options = this.options();
    return current === undefined || options === null ? null : quoteValues(current, options);
  });
  protected readonly headerChanges = unsavedChanges(this.form, this.savedHeader);
  private readonly savedLines = computed(() => {
    const current = this.current();
    const options = this.options();
    if (current === undefined || options === null) return null;
    return linesArray(current?.lines ?? [], options, this.customer()).getRawValue();
  });
  protected readonly lineChanges = unsavedChanges(this.lines, this.savedLines);
  /** Everything typed and not saved: the header, the lines and who the quote is for. */
  private readonly changes = computed(
    () => this.headerChanges() + this.lineChanges() + this.named.changes(),
  );

  /** The number the draft would carry if sent now, said on the question before sending; null until known. */
  private readonly numbering = new DraftPreview(
    () =>
      this.company() && this.current()?.status === 'draft' && this.mayWrite()
        ? (this.current() ?? null)
        : null,
    (draft) => this.facade.nextNumber(this.company()?.id ?? '', draft.id),
  );

  /**
   * What sending will do, said precisely before it is done, as an invoice's issue is: the number, who it is for and
   * its total. Until the number is known, or while something typed is unsaved (sending saves it first, and the total
   * may move), the question says what sending does in general.
   */
  private sendPreview(): { message: string; messageParams?: Record<string, string> } {
    const current = this.current();
    const number = this.numbering.value();
    const scale = this.scale();
    if (!current || number === null || scale === null || this.changes() > 0)
      return { message: 'quotes.actions.send_message' };
    return {
      message: 'quotes.actions.send_message_numbered',
      messageParams: {
        number,
        customer: current.customerName,
        total: typedText(
          `${this.format.amount(current.total, scale)} ${this.options()?.currency ?? ''}`,
        ),
      },
    };
  }

  private sendConfirm(): ActionConfirm {
    return {
      kind: 'corrigeable',
      title: 'quotes.actions.send_title',
      ...this.sendPreview(),
      confirmLabel: 'quotes.actions.confirm_send',
      keepLabel: 'quotes.actions.keep',
    };
  }

  protected readonly customerShown = computed(() => pickedCustomer(this.customer()));
  /** The quote read rather than filled in, once it no longer changes. */
  protected readonly asView = computed(() => !this.editable() && this.current() != null);
  protected readonly customerOfRecord = computed(
    () => this.current()?.recordedCustomerName ?? this.customerShown()?.name ?? '',
  );
  /** The customer, read first inside « Client et établissement » once the document no longer changes. */
  protected readonly viewLead = computed<RecordLead>(() => ({
    section: 'parties',
    label: 'quotes.fields.customerId',
    value: this.customerOfRecord(),
    testId: 'quote-view-customer',
  }));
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
  private readonly refusals = new DocumentRefusals(
    () => [this.form(), this.lines()],
    () => this.customerRefused.set(null),
  );
  protected readonly searchCustomers: PickSearch = async (words) => {
    const companyId = this.company()?.id;
    if (!companyId) return [];
    const found = await this.facade.pickCustomers(companyId, { words });
    if (found === null) return null;
    this.named.know(found);
    return found.map((customer) => pickedCustomer(customer) as PickOption);
  };

  protected readonly planned = computed(() => (this.current() ? QUOTE_PLANNED : []));
  /**
   * What the quote offers, declared once for the bar beside its title. The state's next step is the primary: marking
   * a draft sent, recording the customer's yes on a sent quote, invoicing an accepted one.
   */
  protected readonly actions = computed<ScreenAction[]>(() => {
    const busy = this.busy();
    const status = this.current()?.status;
    const invoiceId = this.current()?.invoiceId ?? null;
    // An invoice cancelled since leaves the quote to invoice again, as the API allows.
    const invoiced = this.current()?.invoiced ?? false;
    // A quote its notes deliver is invoiced through them: as a whole it would bill its goods twice.
    const delivering = (this.current()?.deliveryNotes.length ?? 0) > 0;
    const deliverable = this.deliverable();
    return [
      {
        id: 'save',
        label: 'quotes.actions.save',
        shortcut: 's',
        icon: 'save',
        // Kept in a phone's bar, or a new document there offers no way to save it.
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
        label: 'quotes.actions.send',
        icon: 'send',
        primary: true,
        disabled: busy,
        run: () => void this.acting.run(() => this.send()),
        shown: status === 'draft' && this.mayWrite(),
        // Numbering is for good and the content is fixed from then on, but a quote not yet answered is classed without
        // follow-up, its number kept, as a validated delivery note is cancelled: corrected, not final.
        confirm: this.sendConfirm(),
        // Another document may have taken the number since the draft was read: the question waits for the one it gets now.
        before: async () => {
          await this.numbering.readNow();
          return true;
        },
        confirmNow: () => this.sendConfirm(),
      },
      {
        id: 'accept',
        next: true,
        label: 'quotes.actions.accept',
        icon: 'check_circle',
        primary: true,
        disabled: busy,
        run: () => void this.answer('accept'),
        shown: status === 'sent' && this.mayWrite(),
      },
      {
        id: 'refuse',
        label: 'quotes.actions.refuse',
        icon: 'cancel',
        disabled: busy,
        run: () => void this.answer('refuse'),
        shown: status === 'sent' && this.mayWrite(),
      },
      {
        id: 'invoice',
        next: true,
        label: 'quotes.actions.invoice',
        icon: 'receipt_long',
        primary: true,
        disabled: busy,
        run: () => void this.invoice(),
        shown:
          status === 'accepted' && !invoiced && !delivering && this.mayWrite() && this.mayInvoice(),
      },
      {
        id: 'deposit',
        label: 'quotes.actions.deposit',
        icon: 'payments',
        // The dialog checks an amount against the currency's decimals, known once the options are read.
        disabled: busy || this.scale() === null,
        run: () => void this.deposit(),
        shown:
          status === 'accepted' && !invoiced && !delivering && this.mayWrite() && this.mayInvoice(),
      },
      {
        id: 'deliver',
        // Once a note delivers it, what is left is delivered next: invoicing it whole is no longer offered.
        next: delivering,
        primary: delivering,
        label: 'deliveries.actions.deliver',
        icon: 'local_shipping',
        disabled: busy,
        run: () => void this.deliver(false),
        shown: deliverable,
      },
      {
        id: 'deliver-part',
        label: 'deliveries.actions.deliver_part',
        icon: 'tune',
        disabled: busy,
        run: () => void this.deliver(true),
        shown: deliverable,
      },
      {
        id: 'correct-receiver',
        label: 'quotes.actions.correct_receiver',
        icon: 'person_edit',
        rare: true,
        disabled: busy,
        run: () => void this.openCorrectReceiver(),
        shown: this.canCorrectReceiver(),
      },
      {
        id: 'take-answer-back',
        label: 'quotes.actions.take_answer_back',
        icon: 'undo',
        rare: true,
        disabled: busy,
        // Asks nothing: the toast offers « Annuler », which records the same answer again.
        run: () => void this.takeAnswerBack(),
        shown: this.canTakeAnswerBack(),
      },
      {
        id: 'open-invoice',
        label: 'quotes.actions.open_invoice',
        icon: 'receipt_long',
        link: ['/invoices', invoiceId],
        shown: invoiced && invoiceId !== null && this.mayReadInvoices(),
      },
      {
        id: 'pdf',
        label: status === 'draft' ? 'quotes.actions.pdf_draft' : 'quotes.actions.pdf',
        icon: 'picture_as_pdf',
        href: this.pdfUrl() ?? undefined,
        shown: this.pdfUrl() !== null,
      },
      {
        id: 'customer-display',
        label: 'customer_display.open',
        icon: 'connected_tv',
        rare: true,
        run: () => this.display.openWindow(),
        shown: this.editable(),
      },
      {
        id: 'duplicate',
        label: 'document.duplicate',
        icon: 'content_copy',
        disabled: busy,
        run: () => void this.acting.run(() => this.duplicate()),
        // Whatever its state: the copy is a new draft carrying what was typed, none of what the quote earned since.
        shown: this.mayWrite() && this.current() != null,
      },
      {
        id: 'cancel',
        label: 'quotes.actions.cancel',
        icon: 'block',
        destructive: true,
        disabled: busy,
        run: () => void this.cancel(),
        // Beside a draft's delete, unless the company offers it only once a delete is refused, which whoever may not
        // delete drafts never meets: it is their one way to end one. A sent quote, until the customer answers.
        shown:
          this.mayWrite() &&
          ((status === 'draft' && (this.current()?.offersCancel !== false || !this.mayRemove())) ||
            status === 'sent'),
        confirm: {
          kind: 'definitif',
          title: 'quotes.actions.cancel_title',
          message: 'quotes.actions.cancel_message',
          subject: documentSubject(this.current()),
          confirmLabel: 'quotes.actions.confirm_cancel',
          keepLabel: 'quotes.actions.keep',
        },
      },
      {
        id: 'delete',
        label: 'records.delete',
        icon: 'delete',
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps the draft a day. A draft another
        // record names is refused, the toast saying by what.
        destructive: true,
        undoable: true,
        disabled: busy,
        run: () => void this.remove(),
        shown: status === 'draft' && this.mayWrite() && this.mayRemove(),
      },
    ];
  });

  /** A copy of the quote as a new draft, which is where the person then continues. */
  private async duplicate(): Promise<void> {
    const companyId = this.company()?.id;
    const current = this.current();
    if (!companyId || !current || this.busy()) return;
    // The copy takes this page's place, and is made of what is saved: what is typed here is asked about first.
    if (!(await firstValueFrom(this.unsaved.confirmLeave()))) return;
    const copy = await this.facade.duplicate(companyId, current.id);
    if (copy === null) return;
    this.feedback.success('document.duplicated');
    await this.router.navigate(['/quotes', copy.id]);
  }

  /** Deletes the draft, then leaves its page for the list once it is gone; what was typed in it goes with it. */
  private async remove(): Promise<void> {
    const companyId = this.company()?.id;
    const current = this.current();
    if (!companyId || !current) return;
    const gone = await this.deletes.remove(companyId, 'quote', [
      { id: current.id, label: current.number ?? current.customerName },
    ]);
    if (!gone) return;
    this.unsaved.savedAndLeaving();
    await this.router.navigate(['/quotes']);
  }

  /**
   * Who answered is put right on an answered quote by whoever writes quotes, unless its customer's quotes name nobody
   * and it names nobody.
   */
  protected readonly canCorrectReceiver = computed(() => {
    const current = this.current();
    return (
      (current?.status === 'accepted' || current?.status === 'refused') &&
      this.mayWrite() &&
      ((current.receiverRule ?? 'optional') !== 'off' || current.receivedBy !== null)
    );
  });

  /** An answer goes while nothing made from the quote stands: an invoice, a deposit and a note rest on it. */
  protected readonly canTakeAnswerBack = computed(() => {
    const current = this.current();
    return (
      (current?.status === 'accepted' || current?.status === 'refused') &&
      this.mayWrite() &&
      !current.invoiced &&
      current.deliveryNotes.length === 0 &&
      !current.deposits.some((deposit) => deposit.stands)
    );
  });

  protected readonly pdfUrl = computed(() => {
    const companyId = this.company()?.id;
    const current = this.current();
    return companyId && current ? this.facade.pdfUrl(companyId, current.id) : null;
  });

  constructor() {
    inject(ScreenActions).declare(this.actions);
    // A note's change is announced under the note, never under the quote it delivers, and an invoice's under the
    // invoice: a quote past its draft is read again for how far its notes deliver it and whether its invoice still
    // stands. Neither touches a draft, which keeps what is typed.
    inject(LiveChanges).reloadOn(
      ['delivery_note', 'invoice'],
      async () => {
        const companyId = this.company()?.id;
        const id = this.id();
        const current = this.current();
        if (companyId && id !== null && current && current.status !== 'draft')
          await this.facade.loadQuote(companyId, id);
      },
      inject(DestroyRef),
    );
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
    const scans = inject(ScanBus);
    scans.handle((scan) => this.scanned(scan));
    // What the quote comes to as typed while the draft is edited, so the counter never shows the customer an older
    // total; the display shows it only after a scan of this tab's.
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
      this.facade.leaveQuote();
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
      // Played once per code: the address then forgets it, so a reload does not add the product a second time.
      const code = this.scan();
      if (code === undefined || this.id() !== null || this.lines() === null) return;
      untracked(() => {
        void scans.receive(code, 'wedge');
        void this.router.navigate([], {
          queryParams: { scan: null },
          queryParamsHandling: 'merge',
          replaceUrl: true,
        });
      });
    });
    effect(() => {
      const companyId = this.company()?.id;
      const id = this.id();
      untracked(() => {
        this.facade.forgetFileRefusal();
        if (companyId) void this.facade.loadQuote(companyId, id);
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
    // Waits for the new quote and its options only, then forgets the customer from the address.
    effect(() => {
      const customerId = this.customerId();
      const companyId = this.company()?.id;
      const ready = this.id() === null && this.current() === null && this.options() !== null;
      if (customerId === undefined || !companyId || !ready) return;
      untracked(async () => {
        void this.router.navigate([], {
          queryParams: { customerId: null },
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
  }

  /** « Réessayer », offered only after a read failed: read again as on opening, an open record merged into its form. */
  protected readAgain(): void {
    if (this.current() !== null) {
      void this.sync.readAgain();
      return;
    }
    const companyId = this.company()?.id;
    if (companyId) void this.facade.loadQuote(companyId, this.id());
  }

  /** The customer the open quote names, read again after a read that failed. */
  protected rereadCustomer(): void {
    this.named.readAgain();
  }

  /** Naming another customer discounts the lines nobody discounted by hand as that customer's would be. */
  protected chooseCustomer(option: PickOption | null): void {
    const before = this.customer();
    const customer = this.named.choose(option?.id ?? null);
    this.customerMissing.set(customer === null);
    this.refusals.drop();
    if (this.error() === 'customer_unavailable') this.facade.clearError();
    const lines = this.lines();
    if (lines !== null && customer !== null) takeCustomerDiscount(lines, before, customer);
  }

  /** What a quote that no longer changes says is left to do: none of it once invoiced, its notes' once they deliver it. */
  protected fixedSaid(quote: QuoteRow): string {
    if (quote.status !== 'accepted') return `quotes.fixed.${quote.status}`;
    if (quote.invoiced) return 'quotes.fixed.invoiced';
    return quote.deliveryNotes.length > 0 ? 'quotes.fixed.delivering' : 'quotes.fixed.accepted';
  }

  protected isZero(amount: string): boolean {
    return /^-?[0.]+$/.test(amount);
  }

  protected save(): Promise<void> {
    return this.acting.run(() => this.saveTyped());
  }

  /** What the first save made, which what is typed meanwhile is saved into. */
  private readonly firstSave = new FirstSave<QuoteRow>(this.form, this.sync);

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
        this.feedback.success('quotes.saved');
        if (this.firstSave.typedMeanwhile(showed)) {
          await this.saveTyped();
          return;
        }
        // It exists now: going to it is not leaving unsaved work.
        this.unsaved.savedAndLeaving();
        this.handedOver = true;
        await this.router.navigate(['/quotes', created.id], { replaceUrl: true });
      } else {
        await this.refused(showed);
      }
    } else if ((await this.facade.revise(companyId, id, input, this.sync.version())) !== null) {
      this.revisedHere(showed);
      this.feedback.success('quotes.saved');
    } else {
      await this.refused(showed);
    }
  }

  /** The form now stands on what this tab saved, before anything else is asked of the quote. */
  private revisedHere(showed: Shown): void {
    const form = this.form();
    if (form !== null) this.sync.savedHere(form, showed);
    this.refusals.drop();
  }

  /** Back to the saved quote, or to what a new one opened on: its header, its lines and its customer. */
  private revert(): void {
    const form = this.form();
    if (form !== null) revertToSaved(form, this.savedHeader());
    this.named.takeSaved();
    this.customerMissing.set(false);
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
        this.feedback.success('quotes.saved');
      }
      return;
    }
    this.showRefused(this.facade.refusals());
  }

  /**
   * Each field the API refused, said under it: a line's on its line, the customer under its picker, the rest of the
   * header in its form. The line above the form stays for what is refused as a whole.
   */
  private showRefused(refusals: readonly FieldRefusal[]): void {
    if (refusals.length === 0) return;
    const rest = this.linesEditor()?.showRefused(refusals) ?? refusals;
    const customer = rest.find((each) => each.field === 'customerId');
    this.customerRefused.set(
      customer === undefined
        ? null
        : refusedError(this.translate, customer, customer.params, this.refusalFigures),
    );
    const header = rest.filter((each) => each.field !== 'customerId');
    const unplaced = header.length > 0 ? (this.headerEditor()?.showRefused(header) ?? header) : [];
    this.refusalLine.placed(refusals, unplaced);
    this.refusals.held();
  }

  protected async send(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (this.named.reading() !== null) await this.named.reading();
    const showed = this.sync.sending();
    const input = this.collect();
    // The form is built only once the options are read, so a collected input has them.
    const options = this.options();
    if (!companyId || id === null || input === null || options === null) return;
    // Read before sending: once sent, the screen declares what a sent quote offers.
    const kind = kindAmong(this.actions(), 'send');
    const sent = await this.facade.reviseAndSend(companyId, id, input, this.sync.version(), () =>
      this.revisedHere(showed),
    );
    if (sent === null) await this.refused(showed);
    if (sent !== null && kind !== undefined) {
      const total = {
        amount: sent.total,
        scale: options.currencyScale,
        currency: options.currency,
      };
      this.feedback.effect(
        'quotes.sent',
        documentOutcome(this.format, sent, sent.recordedCustomerName ?? sent.customerName, total),
        kind,
      );
    }
  }

  /** The customer's answer, asked in a dialog: the day, and the signed copy or why they declined. */
  protected async answer(kind: 'accept' | 'refuse'): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    const current = this.current();
    if (!companyId || id === null || !current || this.busy()) return;
    let stale = false;
    const answer = (answered: QuoteAnswered) => {
      const kept =
        kind === 'accept'
          ? this.facade.accept(
              companyId,
              id,
              { answeredOn: answered.answeredOn, receivedBy: answered.receivedBy },
              answered.signed,
            )
          : this.facade.refuse(companyId, id, {
              answeredOn: answered.answeredOn,
              refusalReason: answered.refusalReason,
              receivedBy: answered.receivedBy,
            });
      void kept.then((said) => (stale = refusedAsWhole(said)));
      return kept;
    };
    const answered = await firstValueFrom(
      this.dialog
        .open<QuoteAnswerDialog, QuoteAnswerDialogData, boolean>(QuoteAnswerDialog, {
          data: {
            subject: documentSubject(current),
            kind,
            receiver: this.answerReceiver(companyId, current),
            answer,
          },
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (!answered) {
      if (stale) await this.sync.savedBeside();
      return;
    }
    if (kind === 'accept') {
      const accepted = this.current() ?? current;
      const next = this.mayInvoice()
        ? { key: 'quotes.suggest.invoice', run: () => void this.invoice(accepted) }
        : undefined;
      this.feedback.success('quotes.accepted', {}, next);
    } else this.feedback.success('quotes.refused');
  }

  /** What the answer dialog asks of who answered: nothing where the customer's quotes name nobody. */
  private answerReceiver(companyId: string, quote: QuoteRow): QuoteAnswerDialogData['receiver'] {
    const rule = quote.receiverRule ?? 'optional';
    if (rule === 'off') return undefined;
    return {
      required: rule === 'required',
      contacts: this.facade.receivers(companyId, quote.customerId),
    };
  }

  /** « Reçu par » put right once the quote is answered. */
  protected async openCorrectReceiver(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    const current = this.current();
    if (!companyId || id === null || !current || this.busy()) return;
    const before = current.receivedBy;
    const saved = await firstValueFrom(
      this.dialog
        .open<ReceiverDialog, ReceiverDialogData, boolean>(ReceiverDialog, {
          data: {
            subject: documentSubject(current),
            title: 'quotes.actions.correct_receiver',
            current: current.receivedBy,
            required: current.receiverRule === 'required',
            contacts: this.facade.receivers(companyId, current.customerId),
            save: (receivedBy) => this.facade.correctReceiver(companyId, id, receivedBy),
          },
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (saved !== true) return;
    this.receiverCorrections.say({
      said: 'quotes.receiver_corrected',
      before,
      now: this.current()?.receivedBy ?? null,
      correct: (receivedBy) => this.facade.correctReceiver(companyId, id, receivedBy),
      receiverOf: (kept) => kept.receivedBy,
      facade: this.facade,
      errors: 'quotes.errors',
    });
  }

  /**
   * The answer taken back, and « Annuler » recording it again as it was: the same day, the same reason, the same person.
   */
  protected async takeAnswerBack(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    const before = this.current();
    if (!companyId || id === null || !before || this.busy()) return;
    if ((await this.facade.takeAnswerBack(companyId, id)) === null) {
      await this.movedOn();
      return;
    }
    this.corrections.say<QuoteRow, QuoteRow | null>({
      said: (answered) =>
        answered === null
          ? 'quotes.answer_taken_back'
          : answered.status === 'accepted'
            ? 'quotes.accepted'
            : 'quotes.refused',
      before,
      now: null,
      correct: (answered) => this.answerAs(companyId, id, answered),
      valueOf: (kept) => (kept.answeredOn === null ? null : kept),
      undoRefused: 'quotes.answer_undo_refused',
      facade: this.facade,
      errors: 'quotes.errors',
    });
  }

  /** A quote's answer as another reading of it says it: accepted or refused as it was then, or none. */
  private async answerAs(
    companyId: string,
    id: string,
    answered: QuoteRow | null,
  ): Promise<FormAnswer<QuoteRow>> {
    if (answered === null) {
      const back = await this.facade.takeAnswerBack(companyId, id);
      return back === null ? null : { kept: back };
    }
    const answer = {
      answeredOn: answered.answeredOn ?? '',
      refusalReason: answered.refusalReason ?? '',
      receivedBy: receiverAgain(answered.receivedBy),
    };
    return answered.status === 'accepted'
      ? this.facade.accept(companyId, id, answer, null)
      : this.facade.refuse(companyId, id, answer);
  }

  /** The quote on screen, or the one a toast `named`, which may have left it by the time its step is pressed. */
  protected async invoice(named?: QuoteRow): Promise<void> {
    const companyId = this.company()?.id;
    const quote = theOneNamed(named, this.current());
    if (!companyId || quote === null || this.busy()) return;
    const id = quote.id;
    const target = await this.chooseTarget(companyId, quote);
    if (target === null || target === 'unread') return;
    const invoiced =
      target.draftId === null
        ? await this.facade.invoice(companyId, id)
        : await this.facade.addToInvoice(companyId, id, target.draftId);
    if (invoiced?.invoiceId) {
      this.feedback.success(
        target.draftId === null ? 'quotes.invoiced' : 'quotes.added_to_invoice',
      );
      await this.router.navigate(['/invoices', invoiced.invoiceId]);
    }
    if (invoiced !== null) return;
    if (this.id() === id) await this.movedOn();
    else saidOfTheOneLeft(this.feedback, 'quotes.errors', this.facade);
  }

  /**
   * Where the quote is invoiced: asked only when its customer has a draft in its establishment to add it to, otherwise
   * it starts a new invoice as it always did. A quote with a discount on the whole always does: spread over another
   * document's lines it would move tax between rates, which the API refuses. Null when the person left the question,
   * `unread` when the drafts could not be read: nothing is invoiced then, as a second draft would be made without the
   * question, and the failure is said.
   */
  private async chooseTarget(
    companyId: string,
    quote: QuoteRow,
  ): Promise<InvoiceTarget | 'unread' | null> {
    if (hasWholeDiscount(quote.discountAmount)) return { draftId: null };
    const drafts = await this.facade.draftsOf(companyId, quote.customerId, quote.establishmentId);
    if (drafts === null) {
      if (this.id() !== quote.id) saidOfTheOneLeft(this.feedback, 'quotes.errors', this.facade);
      return 'unread';
    }
    if (drafts.length === 0) return { draftId: null };
    return askInvoiceTarget(
      this.dialog,
      QUOTE_INVOICE_TARGET,
      documentSubject(quote),
      drafts,
      quote.customerId,
      this.scale(),
    );
  }

  /** « Facture d'acompte »: the share asked in a dialog, then the new draft opened, the quote's deposits listing it. */
  protected async deposit(): Promise<void> {
    const companyId = this.company()?.id;
    const quote = this.current();
    const scale = this.scale();
    if (!companyId || !quote || scale === null || this.busy()) return;
    let stale = false;
    const drawn = await firstValueFrom(
      this.dialog
        .open<QuoteDepositDialog, QuoteDepositDialogData, QuoteRow | null>(QuoteDepositDialog, {
          data: {
            subject: documentSubject(quote),
            total: quote.total,
            scale,
            draw: (share) => {
              const answer = this.facade.deposit(companyId, quote.id, share);
              void answer.then((said) => (stale = refusedAsWhole(said)));
              return answer;
            },
          },
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    const latest = drawn?.deposits.at(-1);
    if (latest) {
      this.feedback.success('quotes.deposit_drafted');
      await this.router.navigate(['/invoices', latest.invoiceId]);
    } else if (stale) await this.sync.savedBeside();
  }

  /**
   * Whether « Livrer » is offered: an accepted quote not invoiced whole, with no discount on its total and no deposit
   * that stands (which only the invoice of the whole shares out or gives back), something left to deliver, and the right to:
   * delivering writes a note and only reads the quote, so it asks no right to write quotes, as the API asks none.
   */
  protected readonly deliverable = computed(() => {
    const quote = this.current();
    return (
      !!quote &&
      quote.status === 'accepted' &&
      !quote.invoiced &&
      !hasWholeDiscount(quote.discountAmount) &&
      quote.deposits.every((deposit) => !deposit.stands) &&
      quote.deliveries.some((line) => /[1-9]/.test(line.left)) &&
      this.mayDeliver()
    );
  });

  /**
   * The notes delivering the quote and each line's figures, shown once a note delivers any of it, or once goods of it are
   * out with an invoice credited since: what « Livrer » leaves out is then said.
   */
  protected readonly deliveryNotes = computed<QuoteDeliveryNote[]>(
    () => this.current()?.deliveryNotes ?? [],
  );
  protected readonly deliveries = computed<QuoteLineDelivery[]>(() =>
    this.deliveryNotes().length > 0 || this.current()?.deliveries.some(isOut)
      ? (this.current()?.deliveries ?? [])
      : [],
  );

  protected readonly isOut = isOut;

  /**
   * « Livrer » drafts a note of every line for what is left of it; « Livrer une partie » asks how much of each first.
   * The note opens next: it is checked and validated there, which is when the goods leave the stock.
   */
  protected async deliver(part: boolean): Promise<void> {
    const companyId = this.company()?.id;
    const quote = this.current();
    if (!companyId || !quote || this.busy()) return;
    let stale = false;
    const noteId = part
      ? await firstValueFrom(
          this.dialog
            .open<DeliverPartDialog, DeliverPartData, string | null>(DeliverPartDialog, {
              data: {
                subject: documentSubject(quote),
                lines: quote.deliveries,
                deliver: (quantities) => {
                  const answer = this.facade.deliverPart(companyId, quote.id, quantities);
                  void answer.then((said) => (stale = refusedAsWhole(said)));
                  return answer;
                },
              },
              autoFocus: 'first-tabbable',
            })
            .afterClosed(),
        )
      : await this.facade.deliver(companyId, quote.id, null);
    if (!noteId) {
      if (stale) await this.sync.savedBeside();
      else if (!part) await this.movedOn();
      return;
    }
    this.feedback.success('deliveries.drafted');
    await this.router.navigate(['/delivery-notes', noteId]);
  }

  /** Every deposit but a cancelled draft, which never charged anything. */
  protected readonly deposits = computed<QuoteDeposit[]>(() =>
    (this.current()?.deposits ?? []).filter((deposit) => deposit.status !== 'cancelled'),
  );

  protected async cancel(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (!companyId || id === null || this.busy()) return;
    const kind = kindAmong(this.actions(), 'cancel');
    const cancelled = await this.facade.cancel(companyId, id);
    if (cancelled !== null && kind !== undefined)
      this.feedback.effect('quotes.cancelled', {}, kind);
    if (cancelled === null) await this.movedOn();
  }

  /** Keeps a file on the quote open when the files were chosen, whatever is open once the last one is sent. */
  protected readonly attaching = computed(() => {
    const companyId = this.company()?.id;
    const id = this.id();
    if (!companyId || id === null) return null;
    return async (file: File): Promise<boolean> => {
      if (!(await this.facade.attach(companyId, id, file))) return false;
      this.feedback.success('quotes.attachments.added', { name: file.name });
      return true;
    };
  });

  protected async detach(attachment: QuoteAttachment): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (!companyId || id === null || this.busy()) return;
    if (await this.facade.detach(companyId, id, attachment.id)) {
      await this.fileRemovals.said(
        attachment.name,
        () => void this.restore(companyId, id, attachment),
      );
    }
  }

  /** A refusal, such as the quote having been filled up since, is said as a toast: the action was one. */
  private async restore(companyId: string, id: string, attachment: QuoteAttachment): Promise<void> {
    const refused = await this.facade.restoreAttachment(companyId, id, attachment.id);
    // A failure an interceptor has said in words (the demo's refusal, a write still being made) is not said again.
    if (refused !== null && saidAlready(refused)) return;
    const reason = refused?.refusals[0];
    if (refused === null) {
      this.feedback.success('quotes.attachments.restored', { name: attachment.name });
    } else if (reason !== undefined) {
      sayRefusal(this.feedback, this.translate, reason);
    } else {
      const said = refusalKey('quotes.errors', refused.code);
      this.feedback.failure(said.key, said.params);
    }
  }

  protected attachmentUrl(attachment: QuoteAttachment): string {
    const companyId = this.company()?.id ?? '';
    return this.facade.attachmentUrl(companyId, this.id() ?? '', attachment.id);
  }

  /** The header and the lines as the API takes them, or null after showing what is wrong. */
  private collect(): QuoteInput | null {
    const form = this.form();
    const lines = this.lines();
    if (form === null || lines === null || this.busy()) return null;
    if (this.customerUnread()) {
      // The quote names a customer this page could not read: the press is answered by the way to read it again.
      this.customerReread()?.nativeElement.focus();
      return null;
    }
    const customerId = this.customer()?.id ?? '';
    this.customerMissing.set(customerId === '');
    const missing = customerId === '' ? '#quote-customer-input' : null;
    if (revealInvalid([form, lines], this.host.nativeElement, missing)) return null;
    return quoteInput(form.getRawValue(), lines, customerId);
  }

  /**
   * A scan on a draft puts its product on the lines as a till does, the rule the invoice and the delivery note follow.
   * A quote hands over no goods, so the lot or serial a label names joins no line. Anywhere else the card of what it
   * names takes the scan.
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
      },
      () => {
        const line = lineGroup(null, options, customer);
        applyProduct(line, product, options, customer?.excludedFamilies ?? []);
        return line;
      },
    );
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

  /** The products « Ajouter à… » sent here, put on the lines as scans would be: priced and taxed as a quote's line is. */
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
}

/** Whether some of the line's goods are out already with an invoice of the quote credited since. */
function isOut(line: QuoteLineDelivery): boolean {
  return /[1-9]/.test(line.alreadyOut);
}

/** Whether the quote takes a discount off its whole, read from the API's decimal string: any digit but a zero. */
function hasWholeDiscount(amount: string | null): boolean {
  return amount !== null && /[1-9]/.test(amount);
}
