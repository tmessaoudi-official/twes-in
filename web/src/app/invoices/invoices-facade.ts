// SPDX-License-Identifier: AGPL-3.0-or-later

import { type FormAnswer, LatestRequest, requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import type { ExportFormat } from '../shared/list/export-address';
import { inject, Injectable } from '@angular/core';
import { InvoicesApi, InvoicesRefused, noLongerReadable } from './invoices-api';
import type { PickAsked } from '../shared/form/pick-api';
import type {
  BulkAction,
  BulkCheck,
  BulkPaid,
  BulkPayment,
  BulkPdfFormat,
  CreditExcessTo,
  CustomerOption,
  FacturXAnswer,
  FacturXFormat,
  InvoiceInput,
  InvoiceOptions,
  InvoiceRow,
  InvoiceSearch,
  InvoicesError,
  InvoiceStatusCounts,
  InvoiceSummary,
  IssuePreview,
  OverpaymentInput,
  PaymentInput,
  ProductOption,
} from './invoices-types';
import type { PreviewBody } from '../shared/documents/document-figures';
import { sessionSignal } from '../shared/session/session-data';
import type { ReceiverChoice, ReceiverContact } from '../shared/receivers/receiver';
import type { ProductSelector } from '../shared/unoffered/unoffered-products-api';
import type { NotRead, UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The invoices and credit notes of the company being worked in, the document open on screen and what its form offers. */
@Injectable({ providedIn: 'root' })
export class InvoicesFacade {
  /** The options its product picker is read under (`LineCatalogue`). */
  readonly productSelector: ProductSelector = 'invoice-options';
  private readonly api = inject(InvoicesApi);
  private readonly invoicesSignal = sessionSignal<readonly InvoiceRow[]>([]);
  private readonly optionsSignal = sessionSignal<InvoiceOptions | null>(null);
  private readonly invoiceSignal = sessionSignal<InvoiceRow | null>(null);
  private readonly summarySignal = sessionSignal<InvoiceSummary | null>(null);
  private readonly totalSignal = sessionSignal(0);
  private readonly statusCountsSignal = sessionSignal<InvoiceStatusCounts | null>(null);
  private readonly contexts = new LatestRequest();
  private readonly pages = new LatestRequest();
  private readonly counts = new LatestRequest();
  private readonly summaries = new LatestRequest();
  /** The document open on screen: an answer about another one, a toast's « Annuler » included, leaves it alone. */
  private readonly document = new OpenSubject();
  private readonly state = requestState(codeOf);

  readonly invoices = this.invoicesSignal.asReadonly();
  readonly options = this.optionsSignal.asReadonly();
  /** How many documents the last search found in all, the page shown being one part of them. */
  readonly total = this.totalSignal.asReadonly();
  /** What each status chip of the list would show; null until read, and kept while a new count is on its way. */
  readonly statusCounts = this.statusCountsSignal.asReadonly();
  /** The document open on screen, as the API last answered with it; null while a new one is filled in. */
  readonly invoice = this.invoiceSignal.asReadonly();
  /** The home page's figures; null until read, and again when the read is refused. */
  readonly summary = this.summarySignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  readonly readRefusedFilter = this.state.readRefusedFilter;
  /** Each field the last step was refused on, with why; empty after a step the API took. */
  readonly refusals = this.state.refusals;

  /** What the list screen needs besides its page: the options, for the amounts' currency and the establishments' names. */
  async loadListContext(companyId: string): Promise<void> {
    await this.read(() =>
      this.contexts.take(
        () => this.api.options(companyId),
        (options) => this.optionsSignal.set(options),
      ),
    );
  }

  /**
   * One page of the documents the search finds. Only the latest search's answer is shown: typing sends one search per
   * keystroke and they need not come back in order.
   */
  async loadPage(companyId: string, search: InvoiceSearch): Promise<void> {
    await this.read(() =>
      this.pages.take(
        () => this.api.invoices(companyId, search),
        (page) => {
          this.invoicesSignal.set(page.rows);
          this.totalSignal.set(page.total);
        },
      ),
    );
  }

  /** The chips' counts for the search, the latest search's answer only, as for its page. */
  async loadStatusCounts(companyId: string, search: InvoiceSearch): Promise<void> {
    await this.read(() =>
      this.counts.take(
        () => this.api.statusCounts(companyId, search),
        (counts) => this.statusCountsSignal.set(counts),
      ),
    );
  }

  async loadSummary(companyId: string): Promise<void> {
    this.summarySignal.set(null);
    await this.read(() =>
      this.summaries.take(
        () => this.api.summary(companyId),
        (summary) => this.summarySignal.set(summary),
      ),
    );
  }

  /** The number a draft would carry if issued now, or null when it cannot be said; never an error on screen. */
  async nextNumber(companyId: string, id: string): Promise<IssuePreview | null> {
    try {
      return await this.api.nextNumber(companyId, id);
    } catch {
      // failure-kept: the number is only announced: the invoice takes its own when it is issued.
      return null;
    }
  }

  /** What the document screen needs: the form's options, and the document unless it is new. */
  async loadInvoice(companyId: string, id: string | null): Promise<void> {
    await this.read(() =>
      this.document.open(
        id,
        () =>
          Promise.all([
            this.api.options(companyId),
            id === null ? Promise.resolve(null) : this.api.invoice(companyId, id),
          ]),
        ([options, invoice]) => {
          this.optionsSignal.set(options);
          this.invoiceSignal.set(invoice);
        },
      ),
    );
  }

  /**
   * One document for the list's sheet (docs/SPEC.md § 7, 2026-09-26): it leaves the document open on screen, the
   * screen's busy state and its error alone, since the list stays usable beside it; why, when it
   * cannot be read.
   */
  async peek(companyId: string, id: string): Promise<InvoiceRow | NotRead> {
    try {
      return await this.api.invoice(companyId, id);
    } catch (error) {
      return { failure: failureOf(error) };
    }
  }

  /**
   * The sheet's document read again while it is shown: why, once the API says it can no longer be read, and as it was
   * read on any other failure, which says nothing of the document: one lost for a moment never empties the sheet.
   */
  async peekAgain(companyId: string, shown: InvoiceRow): Promise<InvoiceRow | NotRead> {
    try {
      return await this.api.invoice(companyId, shown.id);
    } catch (error) {
      return noLongerReadable(error) ? { failure: failureOf(error) } : shown;
    }
  }

  /**
   * The few customers or products a person means while typing, and — by id — exactly the records an open document
   * names, still offered or not. A search that fails answers nothing and says so in `error`, rather than reading as
   * "nothing found": what the picker could not ask for is not the same as what does not exist.
   */
  async pickCustomers(companyId: string, asked: PickAsked): Promise<CustomerOption[] | null> {
    return this.pick(() => this.api.pickCustomers(companyId, asked));
  }

  /**
   * The customers an open document names, by id. Null when the read failed, said in `error` as a pick's is: the
   * document still names its customer, so a failure must not read as nobody named.
   */
  async readCustomers(companyId: string, ids: readonly string[]): Promise<CustomerOption[] | null> {
    try {
      return await this.api.pickCustomers(companyId, { ids });
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  async pickProducts(companyId: string, asked: PickAsked): Promise<ProductOption[] | null> {
    return this.pick(() => this.api.pickProducts(companyId, asked));
  }

  /** The customer's contacts « Reçu par » offers; none when they cannot be read, which the screen says. */
  async receivers(companyId: string, customerId: string): Promise<ReceiverContact[]> {
    return (await this.pick(() => this.api.receivers(companyId, customerId))) ?? [];
  }

  /** What the product sells at for that customer and quantity; null where the price cannot be read. */
  async productPrice(
    companyId: string,
    productId: string,
    customerId: string | null,
    quantity: string,
  ) {
    return this.api.productPrice(companyId, productId, customerId, quantity);
  }

  /** The draft as the API kept it, or null with the reason in `error`. */
  async create(companyId: string, input: InvoiceInput): Promise<InvoiceRow | null> {
    return this.step(null, () => this.api.create(companyId, input));
  }

  async revise(
    companyId: string,
    id: string,
    input: InvoiceInput,
    version: number | null,
  ): Promise<InvoiceRow | null> {
    return this.step(id, () => this.api.revise(companyId, id, input, version));
  }

  /**
   * What is typed would come to, or null when the API refuses it as it stands: a draft being typed is often not one
   * yet, so a refusal here is no error to report, and the screen's error is left alone.
   */
  async preview(
    companyId: string,
    id: string | null,
    input: InvoiceInput,
  ): Promise<PreviewBody | null> {
    try {
      return await this.api.preview(companyId, id, input);
    } catch {
      // failure-kept: a draft being typed is often not one yet, and no figure is shown for it.
      return null;
    }
  }

  /**
   * Saves what is on screen, then issues it: a document is never issued with content other than the one shown.
   * `revised` is told once the save is kept, whatever issuing then answers, so the form stands on what was saved.
   */
  async reviseAndIssue(
    companyId: string,
    id: string,
    input: InvoiceInput,
    version: number | null,
    revised: () => void,
    excessTo?: CreditExcessTo,
    confirmedShort = false,
  ): Promise<InvoiceRow | null> {
    return this.step(id, async () => {
      // write-steps: the save, whose outcome is kept and told at once, then the issue, whose refusal is the answer.
      await this.document.act(
        id,
        () => this.api.revise(companyId, id, input, version),
        (invoice) => {
          this.invoiceSignal.set(invoice);
          revised();
        },
      );
      return this.api.issue(companyId, id, excessTo, confirmedShort);
    });
  }

  async cancel(companyId: string, id: string): Promise<InvoiceRow | null> {
    return this.step(id, () => this.api.cancel(companyId, id));
  }

  /**
   * The credit note drafted for an issued invoice, stating why, which becomes the document on screen; asked in a
   * dialog, which says a refusal under its field.
   */
  async creditNote(companyId: string, id: string, reason: string): Promise<FormAnswer<InvoiceRow>> {
    return this.inDialog(id, () => this.api.creditNote(companyId, id, reason));
  }

  /**
   * Who received the goods an issued invoice handed over itself, put right; asked in a dialog, which says a refusal
   * under its field, and answered as the document on screen.
   */
  async correctReceiver(
    companyId: string,
    id: string,
    receivedBy: ReceiverChoice | null,
  ): Promise<FormAnswer<InvoiceRow>> {
    return this.inDialog(id, () => this.api.correctReceiver(companyId, id, receivedBy));
  }

  /**
   * « Livrer » or « Livrer une partie »: a draft delivery note of the issued invoice's goods, every line for what is left
   * of it or only the quantities given by invoice line id; the note's id, or null with the reason in `error`. The page
   * leaves for the note, which is where it is checked and validated.
   */
  async deliver(
    companyId: string,
    id: string,
    quantities: Readonly<Record<string, string>> | null,
  ): Promise<string | null> {
    return this.state.writeAnswer(() => this.api.deliver(companyId, id, quantities));
  }

  /** « Livrer une partie », asked in a dialog, which says a line's refused quantity on its line. */
  async deliverPart(
    companyId: string,
    id: string,
    quantities: Readonly<Record<string, string>>,
  ): Promise<FormAnswer<string>> {
    return this.state.writeOrRefuse(
      () => this.api.deliver(companyId, id, quantities),
      (error) => (error instanceof InvoicesRefused ? error.refusals : []),
    );
  }

  /** A copy of the document as a new draft, which becomes the document on screen. */
  async duplicate(companyId: string, id: string): Promise<InvoiceRow | null> {
    return this.step(id, () => this.api.duplicate(companyId, id));
  }

  /**
   * The payment recorded, with the invoice read again so its amount due and status are the API's; asked in a dialog,
   * which says a refusal under its field.
   */
  async recordPayment(
    companyId: string,
    id: string,
    payment: PaymentInput,
  ): Promise<FormAnswer<void>> {
    return this.dialogPaymentStep(companyId, id, () =>
      this.api.recordPayment(companyId, id, payment),
    );
  }

  /** What the customer has to their credit, or why it could not be read: unread is not « none », and the page says so. */
  async customerCredit(companyId: string, customerId: string): Promise<string | NotRead> {
    try {
      return await this.api.customerCredit(companyId, customerId);
    } catch (error) {
      return { failure: failureOf(error) };
    }
  }

  /** True once applied, with the invoice read again. */
  async applyCredit(companyId: string, id: string): Promise<boolean> {
    return this.paymentStep(companyId, id, () => this.api.applyCredit(companyId, id));
  }

  /** What the customer paid beyond the invoice, kept to their credit; asked in a dialog, as a payment is. */
  async overpay(
    companyId: string,
    id: string,
    overpayment: OverpaymentInput,
  ): Promise<FormAnswer<void>> {
    return this.dialogPaymentStep(companyId, id, () =>
      this.api.overpay(companyId, id, overpayment),
    );
  }

  async deletePayment(companyId: string, id: string, paymentId: string): Promise<boolean> {
    return this.paymentStep(companyId, id, () => this.api.deletePayment(companyId, id, paymentId));
  }

  exportUrl(companyId: string, search: InvoiceSearch, format: ExportFormat): string {
    return this.api.exportUrl(companyId, search, format);
  }

  selectedExportUrl(companyId: string, ids: readonly string[], format: ExportFormat): string {
    return this.api.selectedExportUrl(companyId, ids, format);
  }

  selectedPdfUrl(companyId: string, ids: readonly string[], format: BulkPdfFormat): string {
    return this.api.selectedPdfUrl(companyId, ids, format);
  }

  /** What a bulk action would do with each selected invoice; throws when the API cannot say. */
  bulkCheck(
    companyId: string,
    action: BulkAction,
    ids: readonly string[],
    date: string | null = null,
  ): Promise<BulkCheck> {
    return this.api.bulkCheck(companyId, action, ids, date);
  }

  /** Every payment of a selection or none; throws `InvoicesRefused` with `conflict` once an invoice changed since its check. */
  bulkPay(companyId: string, payment: BulkPayment): Promise<BulkPaid> {
    return this.api.bulkPay(companyId, payment);
  }

  pdfUrl(companyId: string, id: string): string {
    return this.api.pdfUrl(companyId, id);
  }

  pdfCopyUrl(companyId: string, id: string, kind: 'duplicate' | 'current'): string {
    return this.api.pdfCopyUrl(companyId, id, kind);
  }

  /** An issued document's Factur-X, or why it is not written; null when the call failed, with the error said. */
  async facturX(
    companyId: string,
    id: string,
    format: FacturXFormat,
  ): Promise<FacturXAnswer | null> {
    return this.state.writeAnswer(() => this.api.facturX(companyId, id, format));
  }

  clearError(): void {
    this.state.clearError();
  }

  /**
   * A picker's own call: it never marks the screen busy, because a person is typing while it runs. Null when no answer
   * came, which must not read as nothing found.
   */
  private async pick<T>(call: () => Promise<T[]>): Promise<T[] | null> {
    try {
      return await call();
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  private async read(load: () => Promise<unknown>): Promise<void> {
    await this.state.read(load);
  }

  /** A step on the document `id`, null for a new one, whose answer is shown while it is still the one open. */
  private async step(
    id: string | null,
    call: () => Promise<InvoiceRow>,
  ): Promise<InvoiceRow | null> {
    return this.state.writeAnswer(() => this.shown(id, call));
  }

  private shown(id: string | null, call: () => Promise<InvoiceRow>): Promise<InvoiceRow> {
    return this.document.act(
      id,
      call,
      (invoice) => this.invoiceSignal.set(invoice),
      (invoice) => invoice.id,
    );
  }

  /** A payment step a dialog asked for, kept once the API recorded it, with the invoice then read again. */
  private async dialogPaymentStep(
    companyId: string,
    id: string,
    call: () => Promise<void>,
  ): Promise<FormAnswer<void>> {
    return this.state.writeOrRefuse(
      call,
      (error) => (error instanceof InvoicesRefused ? error.refusals : []),
      { reread: () => this.reloadInvoice(companyId, id) },
    );
  }

  /**
   * A step a dialog asked for, whose answer becomes the document on screen: its refusal handed to the dialog, never
   * kept for the page's form.
   */
  private async inDialog(
    id: string,
    call: () => Promise<InvoiceRow>,
  ): Promise<FormAnswer<InvoiceRow>> {
    return this.state.writeOrRefuse(
      () => this.shown(id, call),
      (error) => (error instanceof InvoicesRefused ? error.refusals : []),
    );
  }

  private async paymentStep(
    companyId: string,
    id: string,
    call: () => Promise<void>,
  ): Promise<boolean> {
    return this.state.write(call, {
      reread: () => this.reloadInvoice(companyId, id),
    });
  }

  private async reloadInvoice(companyId: string, id: string): Promise<void> {
    await this.document.again(
      id,
      () => this.api.invoice(companyId, id),
      (invoice) => this.invoiceSignal.set(invoice),
    );
  }
}

function codeOf(error: unknown): InvoicesError | UnknownRefusal {
  return error instanceof InvoicesRefused ? error.code : failureOf(error);
}
