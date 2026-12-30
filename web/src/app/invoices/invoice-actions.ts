// SPDX-License-Identifier: AGPL-3.0-or-later

import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { RecordDeletes } from '../shared/records/record-deletes';
import { inject, Injectable } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { Router } from '@angular/router';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import {
  MakeRecurringDialog,
  makeRecurringForm,
  recurringDraft,
  recurringFailure,
  type MakeRecurringData,
} from '../recurring/make-recurring';
import { RecurringApi } from '../recurring/recurring-api';
import { RECURRING_MODULE } from '../recurring/recurring-nav';
import { OneAtATime } from '../shared/actions/one-at-a-time';
import type { RecordAction } from '../shared/actions/record-action';
import { Feedback } from '../shared/feedback/feedback';
import { FileSaver } from '../shared/files/save-file';
import { buildFormGroup } from '../shared/form/form-builder';
import { sayRefusal } from '../shared/form/refusal-words';
import { atScale, currencyScale, todayIn } from '../shared/i18n/format';
import { FormatFacade } from '../shared/i18n/format-facade';
import { TextsParts } from '../shared/i18n/texts-part';
import { scheduleNotKept } from '../shared/schedule/schedule-ask';
import { SCHEDULE_TEXTS } from '../shared/schedule/schedule-texts';
import { documentSubject } from '../shared/documents/dialog-subject';
import { movedOnRefusal } from '../shared/documents/refusal-line';
import { DELIVERIES_TEXTS } from '../shared/documents/deliveries-texts';
import { DeliverPartDialog, type DeliverPartData } from '../shared/documents/deliver-part-dialog';
import { DELIVERY_NOTES_MODULE } from '../delivery-notes/delivery-notes-nav';
import { versus } from '../shared/ui/versus';
import { ReceiverDialog, type ReceiverDialogData } from '../shared/receivers/receiver-dialog';
import { ReceiverCorrections } from '../shared/receivers/receiver-undo';
import { CreditNoteDialog, type CreditNoteDialogData } from './credits/credit-note-dialog';
import { FacturXRefusalDialog, type FacturXRefusalDialogData } from './factur-x-refusal-dialog';
import {
  creditNoteForm,
  handsGoods,
  paidInFull,
  paymentForm,
  paymentInput,
  paymentValues,
  stillOwed,
} from './invoice-forms';
import { InvoicesFacade } from './invoices-facade';
import { type FacturXFormat, type InvoiceRow } from './invoices-types';
import { OverpaymentDialog, type OverpaymentDialogData } from './payments/overpayment-dialog';
import { overpaymentForm, overpaymentInput, overpaymentValues } from './payments/overpayment-form';
import { PaymentDialog, type PaymentDialogData } from './payments/payment-dialog';
import { typedText } from '../shared/form/typed-text';
import { goodsLeft } from './invoice-forms';

/** What the person working may do to invoices, and what the company has switched on: all the guards read besides the document. */
export interface InvoiceRights {
  write: boolean;
  /** Deleting a draft, its own permission: a role may write drafts without deleting them. */
  remove: boolean;
  issue: boolean;
  pay: boolean;
  /** Reading customers, whom what was paid too much goes back to: the API asks it beside `pay`. */
  readsCustomers: boolean;
  credit: boolean;
  recurring: boolean;
  /** Whether the company's preset writes Factur-X. */
  facturX: boolean;
  /** Writing delivery notes, with their module on: what « Livrer » takes, as the API asks. */
  deliver: boolean;
}

/** A quantity the API wrote above zero, "0.500" or "4.000": something left. */
function aboveZero(quantity: string): boolean {
  return /[1-9]/.test(quantity) && !typedText(quantity).startsWith('-');
}

/** An amount the API wrote as zero at any scale, "0" or "0.000". */
export function isZero(amount: string): boolean {
  return /^-?[0.]+$/.test(amount);
}

function isCreditNote(invoice: InvoiceRow): boolean {
  return invoice.type === 'credit_note';
}

/** Issued and not withdrawn: what a printed copy and a credit note are made of. */
export function isOpen(invoice: InvoiceRow): boolean {
  return (
    invoice.status === 'issued' || invoice.status === 'partially_paid' || invoice.status === 'paid'
  );
}

/**
 * Whether each action applies to a document, for a person: one function per action, read by the record's page, the
 * sheet over the list and the list's rows alike, so none of them offers what another hides and the API refuses.
 */
export const invoiceMay = {
  /** A credit note reverses revenue, so changing its draft takes the right to draft one, as the API asks. */
  touch: (invoice: InvoiceRow, rights: InvoiceRights) =>
    rights.write && (!isCreditNote(invoice) || rights.credit),
  issue: (invoice: InvoiceRow, rights: InvoiceRights) =>
    invoice.status === 'draft' &&
    rights.write &&
    rights.issue &&
    (!isCreditNote(invoice) || rights.credit),
  abandon: (invoice: InvoiceRow, rights: InvoiceRights) =>
    invoice.status === 'draft' && invoiceMay.touch(invoice, rights),
  /**
   * Abandoning a draft is offered beside its delete, unless the company offers it only once the delete would be refused
   * and nothing names this draft (document.drafts_offer_cancel), as the API says: whoever may not delete drafts is then
   * still offered it, their one way to end one.
   */
  abandonDraft: (invoice: InvoiceRow, rights: InvoiceRights) =>
    invoiceMay.abandon(invoice, rights) &&
    (invoice.offersCancel || !invoiceMay.remove(invoice, rights)),
  /** Deleting a draft takes the right to delete drafts beside the one to change it. */
  remove: (invoice: InvoiceRow, rights: InvoiceRights) =>
    invoiceMay.abandon(invoice, rights) && rights.remove,
  pay: (invoice: InvoiceRow, rights: InvoiceRights) => stillOwed(invoice) && rights.pay,
  /**
   * Money paid beyond an invoice is kept to the customer's credit once the invoice is paid in full, never before; it is
   * the customer's, so it takes the right to read them too, as the API asks.
   */
  overpay: (invoice: InvoiceRow, rights: InvoiceRights) =>
    paidInFull(invoice) && rights.pay && rights.readsCustomers,
  /**
   * A credit note takes at most what the invoice asked to be paid less its earlier credit notes, as the API counts it:
   * paid in full, goods returned are still credited, and what was paid beyond is the customer's again.
   */
  credit: (invoice: InvoiceRow, rights: InvoiceRights) =>
    !isCreditNote(invoice) &&
    isOpen(invoice) &&
    rights.credit &&
    versus(invoice.netToPay, invoice.amountCredited).kind === 'up',
  /**
   * An invoice of the company is made recurring while the module is on, never a credit note, a deposit nor a cancelled
   * one, none of which the API copies from.
   */
  makeRecurring: (invoice: InvoiceRow, rights: InvoiceRights) =>
    rights.write &&
    rights.recurring &&
    invoice.type === 'invoice' &&
    !invoice.deposit &&
    invoice.status !== 'cancelled',
  /**
   * A credit note is never duplicated: a copy would correct its invoice a second time. Nor is a deposit: its copy would
   * be a plain invoice, which its quote never gives back.
   */
  duplicate: (invoice: InvoiceRow, rights: InvoiceRights) =>
    rights.write && !isCreditNote(invoice) && !invoice.deposit,
  /** Factur-X is written for a company whose preset the API serves, of a document issued and not cancelled. */
  facturX: (invoice: InvoiceRow, rights: InvoiceRights) =>
    rights.facturX && invoice.status !== 'draft' && invoice.status !== 'cancelled',
  printCopies: (invoice: InvoiceRow) => isOpen(invoice),
  /**
   * An issued invoice of goods hands them over afterwards on notes, as long as some are left: what it billed, less what
   * its credit notes took back and what notes take. Its `deliveries` are empty for a draft, a credit note, a deposit, or
   * whoever may not read notes.
   */
  deliver: (invoice: InvoiceRow, rights: InvoiceRights) =>
    rights.deliver &&
    isOpen(invoice) &&
    !isCreditNote(invoice) &&
    !invoice.deposit &&
    invoice.deliveries.some((line) => aboveZero(line.left)),
  /**
   * Who received the goods an issued invoice handed over itself is put right by whoever writes invoices, unless its
   * customer's invoices name nobody and it names nobody; a row, which reads no rule, offers it only where someone is
   * named, since the rule it cannot see may refuse any name.
   */
  correctReceiver: (invoice: InvoiceRow, rights: InvoiceRights) =>
    rights.write &&
    isOpen(invoice) &&
    invoice.type === 'invoice' &&
    !invoice.deposit &&
    handsGoods(invoice.lines) &&
    (invoice.receivedBy !== null ||
      (invoice.receiverRule != null && invoice.receiverRule !== 'off')),
} as const;

/** What a screen adds to the declaration: what only it knows, and what it does once an action changed the document. */
export interface InvoiceActionsOptions {
  /** What the document's customer has to their credit; a screen that has not read it offers no « Utiliser l'avoir ». */
  creditBalance?: () => string;
  /**
   * Said after an action changed the document, or was refused because it had changed: the screen reads it at once,
   * where the live change this tab's own answer names comes a moment later, and never for a refusal.
   */
  changed?: (invoice: InvoiceRow) => void;
  /** Said once the document is deleted, to a screen that showed it alone; else it is told the document changed. */
  gone?: () => void;
}

/**
 * What can be done to an invoice or a credit note, declared once (docs/SPEC.md § 7, 2026-10-11 08:26) and read by the
 * record's page, the sheet over the list and the list's rows. The page adds what only a form has: saving, issuing what
 * was typed, the customer display.
 */
@Injectable({ providedIn: 'root' })
export class InvoiceActions {
  private readonly auth = inject(AuthFacade);
  private readonly facade = inject(InvoicesFacade);
  private readonly dialog = inject(MatDialog);
  private readonly router = inject(Router);
  private readonly feedback = inject(Feedback);
  private readonly translate = inject(TranslateService);
  private readonly saver = inject(FileSaver);
  private readonly recurring = inject(RecurringApi);
  private readonly opening = new OneAtATime();
  private readonly format = inject(FormatFacade);
  private readonly texts = inject(TextsParts);
  private readonly deletes = inject(RecordDeletes);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly receiverCorrections = inject(ReceiverCorrections);

  rights(): InvoiceRights {
    // Which e-invoice formats a company's invoices are written in is its preset's, read from the session.
    const formats = this.auth.me()?.company?.eInvoicingFormats ?? [];
    return {
      write: this.auth.hasPermission('invoice.write'),
      remove: this.auth.hasPermission('invoice.remove'),
      issue: this.auth.hasPermission('invoice.issue'),
      pay: this.auth.hasPermission('payment.write'),
      readsCustomers: this.auth.hasPermission('customer.read'),
      credit: this.auth.hasPermission('invoice.credit'),
      recurring: this.auth.hasModule(RECURRING_MODULE),
      facturX: formats.includes('factur_x'),
      deliver:
        this.auth.hasPermission('delivery_note.write') &&
        this.auth.hasModule(DELIVERY_NOTES_MODULE),
    };
  }

  declare(options: InvoiceActionsOptions = {}): RecordAction<InvoiceRow>[] {
    const rights = this.rights();
    const changed = (invoice: InvoiceRow) => options.changed?.(invoice);
    const draft = (invoice: InvoiceRow) => invoice.status === 'draft';
    return [
      {
        id: 'record-payment',
        label: 'invoices.payments.collect',
        icon: 'payments',
        group: 'state',
        frequency: 'next',
        effect: { kind: 'plain' },
        shortcut: 'p',
        shown: (invoice) => invoiceMay.pay(invoice, rights),
        run: (invoice) => void this.pay(invoice, changed),
      },
      {
        id: 'pdf',
        label: (invoice) =>
          draft(invoice) ? 'invoices.actions.pdf_draft' : 'invoices.actions.pdf',
        icon: 'picture_as_pdf',
        group: 'send',
        // A draft's PDF is a preview, rarely wanted; an issued one is what the customer is sent.
        frequency: (invoice) => (draft(invoice) ? 'rare' : 'frequent'),
        effect: { kind: 'plain' },
        shown: () => true,
        href: (invoice) => this.pdfUrl(invoice),
      },
      {
        id: 'duplicate',
        label: 'document.duplicate',
        icon: 'content_copy',
        group: 'create',
        frequency: (invoice) => (draft(invoice) ? 'rare' : 'frequent'),
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.duplicate(invoice, rights),
        run: (invoice) => void this.opening.run(() => this.duplicate(invoice)),
      },
      {
        id: 'print-duplicate',
        label: 'invoices.actions.print_duplicate',
        icon: 'print',
        group: 'send',
        frequency: 'rare',
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.printCopies(invoice),
        href: (invoice) => this.copyUrl(invoice, 'duplicate'),
      },
      {
        id: 'print-current',
        label: 'invoices.actions.print_current',
        icon: 'sync',
        group: 'send',
        frequency: 'rare',
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.printCopies(invoice),
        href: (invoice) => this.copyUrl(invoice, 'current'),
      },
      {
        id: 'factur-x-pdf',
        label: 'invoices.actions.factur_x_pdf',
        icon: 'picture_as_pdf',
        group: 'send',
        frequency: 'rare',
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.facturX(invoice, rights),
        run: (invoice) => void this.facturX(invoice, 'pdf'),
      },
      {
        id: 'factur-x-xml',
        label: 'invoices.actions.factur_x_xml',
        icon: 'description',
        group: 'send',
        frequency: 'rare',
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.facturX(invoice, rights),
        run: (invoice) => void this.facturX(invoice, 'xml'),
      },
      {
        id: 'apply-credit',
        label: 'invoices.actions.apply_credit',
        icon: 'savings',
        group: 'state',
        frequency: 'rare',
        effect: { kind: 'plain' },
        shown: (invoice) =>
          options.creditBalance !== undefined &&
          invoiceMay.pay(invoice, rights) &&
          !isZero(options.creditBalance()),
        run: (invoice) => void this.applyCredit(invoice, changed),
      },
      {
        id: 'record-overpayment',
        label: 'invoices.actions.record_overpayment',
        icon: 'savings',
        group: 'state',
        frequency: 'rare',
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.overpay(invoice, rights),
        run: (invoice) => void this.overpay(invoice, changed),
      },
      {
        id: 'make-recurring',
        label: 'recurring.make.action',
        icon: 'event_repeat',
        group: 'state',
        frequency: 'rare',
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.makeRecurring(invoice, rights),
        run: (invoice) => void this.opening.run(() => this.makeRecurring(invoice)),
      },
      {
        id: 'deliver',
        label: 'deliveries.actions.deliver',
        icon: 'local_shipping',
        group: 'create',
        frequency: 'frequent',
        // It drafts a note of what is left of every line of goods; validating that draft is where it is checked.
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.deliver(invoice, rights),
        run: (invoice) => void this.opening.run(() => this.deliver(invoice, false)),
      },
      {
        id: 'deliver-part',
        label: 'deliveries.actions.deliver_part',
        icon: 'tune',
        group: 'create',
        frequency: 'frequent',
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.deliver(invoice, rights),
        run: (invoice) => void this.opening.run(() => this.deliver(invoice, true)),
      },
      {
        id: 'credit-note',
        label: 'invoices.actions.credit_note',
        icon: 'assignment_return',
        group: 'correct',
        frequency: 'rare',
        // It drafts the credit note, asking why first; issuing that draft is what asks with a preview.
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.credit(invoice, rights),
        run: (invoice) => void this.creditNote(invoice),
      },
      {
        id: 'correct-receiver',
        label: 'invoices.actions.correct_receiver',
        icon: 'person_edit',
        group: 'correct',
        frequency: 'rare',
        // The dialog is the step: it asks who, and « Annuler » in the toast names again whoever was named before.
        effect: { kind: 'plain' },
        shown: (invoice) => invoiceMay.correctReceiver(invoice, rights),
        run: (invoice) => void this.correctReceiver(invoice, changed),
      },
      {
        id: 'cancel',
        label: 'invoices.actions.cancel',
        icon: 'delete_forever',
        group: 'state',
        frequency: 'rare',
        effect: {
          kind: 'definitif',
          preview: (invoice) => ({
            subject: documentSubject(invoice),
            title: 'invoices.actions.cancel_title',
            message: 'invoices.actions.cancel_message',
            confirmLabel: 'invoices.actions.confirm_cancel',
            keepLabel: 'invoices.actions.keep',
          }),
        },
        shown: (invoice) => invoiceMay.abandonDraft(invoice, rights),
        run: (invoice) => void this.abandon(invoice, changed),
      },
      {
        id: 'delete',
        label: 'records.delete',
        icon: 'delete',
        group: 'state',
        frequency: 'rare',
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps the draft a day. A draft
        // another record names (the quote it came from, a recurring invoice's model) is refused, the toast saying by what.
        effect: { kind: 'annulable' },
        shown: (invoice) => invoiceMay.remove(invoice, rights),
        run: (invoice) =>
          void this.remove(invoice, options.gone ?? (() => changed(invoice)), changed),
      },
    ];
  }

  private companyId(): string | null {
    return this.auth.me()?.company?.id ?? null;
  }

  private today(): string {
    return todayIn(this.auth.me()?.company?.timezone);
  }

  pdfUrl(invoice: InvoiceRow): string | null {
    const companyId = this.companyId();
    return companyId ? this.facade.pdfUrl(companyId, invoice.id) : null;
  }

  private copyUrl(invoice: InvoiceRow, kind: 'duplicate' | 'current'): string | null {
    const companyId = this.companyId();
    return companyId ? this.facade.pdfCopyUrl(companyId, invoice.id, kind) : null;
  }

  /** Asked in a dialog rather than in a form at the foot of a page (design review finding 3). */
  async pay(
    invoice: InvoiceRow,
    changed: (invoice: InvoiceRow) => void = () => undefined,
  ): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    const scale = currencyScale(this.auth.me()?.company?.currency) ?? 0;
    const data: PaymentDialogData = {
      subject: documentSubject(invoice),
      descriptor: paymentForm(),
      group: buildFormGroup(
        paymentForm(),
        paymentValues(this.today(), atScale(invoice.amountDue, scale)),
      ),
      record: (values) => this.facade.recordPayment(companyId, invoice.id, paymentInput(values)),
    };
    const recorded = await firstValueFrom(
      this.dialog
        .open<PaymentDialog, PaymentDialogData, boolean>(PaymentDialog, {
          data,
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (recorded) {
      this.feedback.success('invoices.payments.recorded');
      changed(invoice);
    }
  }

  /** Pays as much of the invoice from the customer's credit as it holds and the invoice is due. */
  private async applyCredit(
    invoice: InvoiceRow,
    changed: (invoice: InvoiceRow) => void,
  ): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    if (await this.facade.applyCredit(companyId, invoice.id)) {
      this.feedback.success('invoices.payments.credit_applied');
      changed(invoice);
    }
  }

  /** What the customer paid beyond this invoice, kept to their credit (a « trop-perçu »). */
  private async overpay(
    invoice: InvoiceRow,
    changed: (invoice: InvoiceRow) => void,
  ): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    const descriptor = overpaymentForm();
    const recorded = await firstValueFrom(
      this.dialog
        .open<OverpaymentDialog, OverpaymentDialogData, boolean>(OverpaymentDialog, {
          data: {
            subject: documentSubject(invoice),
            descriptor,
            group: buildFormGroup(descriptor, overpaymentValues(this.today())),
            record: (values) =>
              this.facade.overpay(companyId, invoice.id, overpaymentInput(values)),
          },
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (recorded) {
      this.feedback.success('invoices.overpayment.recorded');
      changed(invoice);
    }
  }

  /** An issued document's Factur-X handed over as a file, or what keeps it from being written said in a dialog. */
  private async facturX(invoice: InvoiceRow, format: FacturXFormat): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    const answer = await this.facade.facturX(companyId, invoice.id, format);
    if (answer === null) return;
    if (answer.kind === 'file') {
      this.saver.save(answer.file, answer.filename);
      return;
    }
    this.dialog.open<FacturXRefusalDialog, FacturXRefusalDialogData>(FacturXRefusalDialog, {
      data: { subject: documentSubject(invoice), refusal: answer },
      autoFocus: 'first-tabbable',
    });
  }

  /** A copy of the document as a new draft, which is where the person then continues. */
  private async duplicate(invoice: InvoiceRow): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    // The copy takes the document's place, and is made of what is saved: what is typed on it is asked about first.
    if (!(await firstValueFrom(this.unsaved.confirmLeave()))) return;
    const copy = await this.facade.duplicate(companyId, invoice.id);
    if (copy !== null) {
      this.feedback.success('document.duplicated');
      await this.router.navigate(['/invoices', copy.id]);
    }
  }

  /**
   * « Livrer » drafts a note of every line of goods for what is left of it; « Livrer une partie » asks how much of each
   * first. The note opens next: it is checked and validated there, and moves no stock, since the invoice took the goods
   * out when it was issued.
   */
  private async deliver(invoice: InvoiceRow, part: boolean): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    // The words of the dialog and of the toast, read wherever the invoice is shown.
    await this.texts.open(DELIVERIES_TEXTS);
    const noteId = part
      ? await firstValueFrom(
          this.dialog
            .open<DeliverPartDialog, DeliverPartData, string | null>(DeliverPartDialog, {
              data: {
                subject: documentSubject(invoice),
                lines: invoice.deliveries,
                deliver: (quantities) => this.facade.deliverPart(companyId, invoice.id, quantities),
              },
              autoFocus: 'first-tabbable',
            })
            .afterClosed(),
        )
      : await this.facade.deliver(companyId, invoice.id, null);
    if (!noteId) return;
    this.feedback.success('deliveries.drafted');
    await this.router.navigate(['/delivery-notes', noteId]);
  }

  /** Asks how often and from when, makes it, and offers the recurring invoices in the toast that says so. */
  private async makeRecurring(invoice: InvoiceRow): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    // The schedule's words, read in the dialog wherever the invoice is shown.
    await this.texts.open(SCHEDULE_TEXTS);
    const descriptor = makeRecurringForm(this.format.locale(), this.today());
    const data: MakeRecurringData = {
      subject: documentSubject(invoice),
      descriptor,
      group: buildFormGroup(descriptor, {}),
      title: 'recurring.make.action',
      confirm: 'recurring.make.confirm',
      send: async (values) => {
        try {
          await this.recurring.create(companyId, recurringDraft(invoice.id, values));
        } catch (error) {
          return scheduleNotKept(error, recurringFailure, this.feedback);
        }
        this.feedback.success(
          'recurring.made',
          {},
          { key: 'recurring.open', run: () => void this.router.navigate(['/invoices/recurring']) },
        );
        return { kept: null };
      },
    };
    this.dialog.open<MakeRecurringDialog, MakeRecurringData>(MakeRecurringDialog, {
      data,
      autoFocus: 'first-tabbable',
    });
  }

  /**
   * « Reçu par » put right once the invoice is issued: its page and its up-to-date copy say the new name, its print as
   * issued keeps the one it was issued with.
   */
  private async correctReceiver(
    invoice: InvoiceRow,
    changed: (invoice: InvoiceRow) => void,
  ): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    // What the dialog's save answered, which the toast's « Annuler » undoes.
    const answered: { kept: InvoiceRow | null } = { kept: null };
    const saved = await firstValueFrom(
      this.dialog
        .open<ReceiverDialog, ReceiverDialogData, boolean>(ReceiverDialog, {
          data: {
            subject: documentSubject(invoice),
            title: 'invoices.actions.correct_receiver',
            current: invoice.receivedBy,
            required: invoice.receiverRule === 'required' && goodsLeft(invoice.lines),
            contacts: this.facade.receivers(companyId, invoice.customerId),
            save: async (receivedBy) => {
              const answer = await this.facade.correctReceiver(companyId, invoice.id, receivedBy);
              if (answer !== null && 'kept' in answer) answered.kept = answer.kept;
              return answer;
            },
          },
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (saved !== true) return;
    const now = answered.kept ?? invoice;
    changed(now);
    this.receiverCorrections.say({
      said: 'invoices.receiver_corrected',
      before: invoice.receivedBy,
      now: now.receivedBy,
      correct: (receivedBy) => this.facade.correctReceiver(companyId, invoice.id, receivedBy),
      receiverOf: (kept) => kept.receivedBy,
      kept: changed,
      facade: this.facade,
      errors: 'invoices.errors',
    });
  }

  /** Asks why first: a credit note states its reason when it is drafted (docs/SPEC.md § 7, 2026-09-24 22:51). */
  private async creditNote(invoice: InvoiceRow): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    const data: CreditNoteDialogData = {
      subject: documentSubject(invoice),
      descriptor: creditNoteForm(),
      group: buildFormGroup(creditNoteForm(), { reason: '' }),
      draft: (reason) => this.facade.creditNote(companyId, invoice.id, reason),
    };
    const creditId = await firstValueFrom(
      this.dialog
        .open<CreditNoteDialog, CreditNoteDialogData, string | null>(CreditNoteDialog, {
          data,
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (creditId) await this.router.navigate(['/invoices', creditId]);
  }

  /**
   * Deletes a draft. One offering its delete alone that comes back refused was named since it was read: it is read
   * again, so its abandon is offered. Only an invoice's draft can be named so; a quote's, a note's or an order's never
   * is, which their pages need not read again for.
   */
  private async remove(
    invoice: InvoiceRow,
    gone: () => void,
    changed: (invoice: InvoiceRow) => void,
  ): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    const removed = await this.deletes.remove(companyId, 'invoice', [
      { id: invoice.id, label: invoice.number ?? invoice.customerName },
    ]);
    if (removed) gone();
    else if (!invoice.offersCancel) changed(invoice);
  }

  /** Voids a draft for good; asked first by whoever runs it, from its preview. */
  private async abandon(
    invoice: InvoiceRow,
    changed: (invoice: InvoiceRow) => void,
  ): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.facade.busy()) return;
    const abandoned = await this.facade.cancel(companyId, invoice.id);
    if (abandoned !== null) {
      this.feedback.effect('invoices.cancelled', {}, 'definitif');
      changed(invoice);
      return;
    }
    // Refused for the state it has moved to: the screen reads it again, which takes its own line away.
    const moved = movedOnRefusal(this.facade.error(), this.facade.refusals());
    if (moved === null) return;
    this.facade.clearError();
    changed(invoice);
    sayRefusal(this.feedback, this.translate, moved);
  }
}
