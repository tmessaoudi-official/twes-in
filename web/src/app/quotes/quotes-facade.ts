// SPDX-License-Identifier: AGPL-3.0-or-later

import { type FormAnswer, LatestRequest, requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { inject, Injectable } from '@angular/core';
import type {
  CustomerOption,
  InvoiceDraftOption,
  InvoiceOptions,
  ProductOption,
  ResolvedPrice,
} from '../invoices/invoices-types';
import type { LineCatalogue } from '../invoices/line-catalogue';
import type { PickAsked } from '../shared/form/pick-api';
import { QuotesApi, QuotesRefused } from './quotes-api';
import type {
  DepositShare,
  QuoteAnswer,
  QuoteAttachment,
  QuoteInput,
  QuoteRow,
  QuoteSearch,
  QuotesError,
  QuoteStatusCounts,
} from './quotes-types';
import type { PreviewBody } from '../shared/documents/document-figures';
import { sessionSignal } from '../shared/session/session-data';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { ReceiverChoice, ReceiverContact } from '../shared/receivers/receiver';
import type { ProductSelector } from '../shared/unoffered/unoffered-products-api';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import { refusedFor } from '../shared/errors/said-already';

/**
 * The quotes of the company being worked in, the quote open on screen, its files and what its form offers. It is
 * also the quote screen's `LineCatalogue`, so the lines editor asks for products under the quote's permission.
 */
@Injectable({ providedIn: 'root' })
export class QuotesFacade implements LineCatalogue {
  /** The options its product picker is read under (`LineCatalogue`). */
  readonly productSelector: ProductSelector = 'quote-options';
  private readonly api = inject(QuotesApi);
  private readonly quotesSignal = sessionSignal<readonly QuoteRow[]>([]);
  private readonly optionsSignal = sessionSignal<InvoiceOptions | null>(null);
  private readonly quoteSignal = sessionSignal<QuoteRow | null>(null);
  private readonly attachmentsSignal = sessionSignal<readonly QuoteAttachment[]>([]);
  private readonly totalSignal = sessionSignal(0);
  private readonly statusCountsSignal = sessionSignal<QuoteStatusCounts | null>(null);
  private readonly fileRefusalSignal = sessionSignal<FieldRefusal | null>(null);
  private readonly pageRequests = new LatestRequest();
  private readonly countsRequests = new LatestRequest();
  private readonly contexts = new LatestRequest();
  /** The quote open on screen: an answer about another one, a toast's « Annuler » included, leaves it alone. */
  private readonly document = new OpenSubject();
  private readonly state = requestState(codeOf);

  readonly quotes = this.quotesSignal.asReadonly();
  readonly options = this.optionsSignal.asReadonly();
  /** How many quotes the last search found in all, the page shown being one part of them. */
  readonly total = this.totalSignal.asReadonly();
  /** What each status chip of the list would show; null until read. */
  readonly statusCounts = this.statusCountsSignal.asReadonly();
  /** The quote open on screen, as the API last answered with it; null while a new one is filled in. */
  readonly quote = this.quoteSignal.asReadonly();
  /** The files attached to the quote open on screen, such as the copy the customer signed. */
  readonly attachments = this.attachmentsSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  readonly readRefusedFilter = this.state.readRefusedFilter;
  /** Each field the last step was refused on, with why; empty after a step the API took. */
  readonly refusals = this.state.refusals;
  /**
   * What the API refused of the file last sent, the signed copy sent with a yes among them, for the files zone to say;
   * null once one is kept.
   */
  readonly fileRefusal = this.fileRefusalSignal.asReadonly();

  /** What the list needs besides its page: the currency's scale its totals are shown at. */
  async loadListContext(companyId: string): Promise<void> {
    await this.read(() =>
      this.contexts.take(
        () => this.api.options(companyId),
        (options) => this.optionsSignal.set(options),
      ),
    );
  }

  /** One page of the quotes the search finds; only the latest search's answer is shown. */
  async loadPage(companyId: string, search: QuoteSearch): Promise<void> {
    await this.read(() =>
      this.pageRequests.take(
        () => this.api.quotes(companyId, search),
        (page) => {
          this.quotesSignal.set(page.rows);
          this.totalSignal.set(page.total);
        },
      ),
    );
  }

  async loadStatusCounts(companyId: string, search: QuoteSearch): Promise<void> {
    await this.read(() =>
      this.countsRequests.take(
        () => this.api.statusCounts(companyId, search),
        (counts) => this.statusCountsSignal.set(counts),
      ),
    );
  }

  /** The number a draft would carry if sent now, or null when it cannot be said; never an error on screen. */
  async nextNumber(companyId: string, id: string): Promise<string | null> {
    try {
      return await this.api.nextNumber(companyId, id);
    } catch {
      // failure-kept: the number is only announced: the quote takes its own when it is sent.
      return null;
    }
  }

  /**
   * The quote's page is left: what a toast of it still does, a file put back, reads nothing again for the page open
   * now, which would say a failure of that read as its own.
   */
  leaveQuote(): void {
    this.document.close();
  }

  /** A quote is opened: what was refused of a file on the one before, or on an earlier visit, is no longer said. */
  forgetFileRefusal(): void {
    this.fileRefusalSignal.set(null);
  }

  /** What the quote screen needs: the form's options, and the quote and its files unless it is new. */
  async loadQuote(companyId: string, id: string | null): Promise<void> {
    await this.read(() =>
      this.document.open(
        id,
        () =>
          Promise.all([
            this.api.options(companyId),
            id === null ? Promise.resolve(null) : this.api.quote(companyId, id),
            id === null ? Promise.resolve([]) : this.api.attachments(companyId, id),
          ]),
        ([options, quote, attachments]) => {
          this.optionsSignal.set(options);
          this.quoteSignal.set(quote);
          this.attachmentsSignal.set(attachments);
        },
      ),
    );
  }

  /** A search that fails answers nothing and says so in `error`, rather than reading as "nothing found". */
  async pickCustomers(companyId: string, asked: PickAsked): Promise<CustomerOption[] | null> {
    return this.pick(() => this.api.pickCustomers(companyId, asked));
  }

  /**
   * The customers an open quote names, by id. Null when the read failed, said in `error` as a pick's is: the quote
   * still names its customer, so a failure must not read as nobody named.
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

  async productPrice(
    companyId: string,
    productId: string,
    customerId: string | null,
    quantity: string,
  ): Promise<ResolvedPrice | null> {
    return this.api.productPrice(companyId, productId, customerId, quantity);
  }

  /** The draft as the API kept it, or null with the reason in `error`. */
  async create(companyId: string, input: QuoteInput): Promise<QuoteRow | null> {
    return this.step(null, () => this.api.create(companyId, input));
  }

  async revise(
    companyId: string,
    id: string,
    input: QuoteInput,
    version: number | null,
  ): Promise<QuoteRow | null> {
    return this.step(id, () => this.api.revise(companyId, id, input, version));
  }

  /**
   * What is typed would come to, or null when the API refuses it as it stands: a draft being typed is often not one
   * yet, so a refusal here is no error to report, and the screen's error is left alone.
   */
  async preview(
    companyId: string,
    id: string | null,
    input: QuoteInput,
  ): Promise<PreviewBody | null> {
    try {
      return await this.api.preview(companyId, id, input);
    } catch {
      // failure-kept: a draft being typed is often not one yet, and no figure is shown for it.
      return null;
    }
  }

  /**
   * Saves what is on screen, then marks it sent: a quote is never numbered with content other than the one shown.
   * `revised` is told once the save is kept, whatever sending then answers, so the form stands on what was saved.
   */
  async reviseAndSend(
    companyId: string,
    id: string,
    input: QuoteInput,
    version: number | null,
    revised: () => void,
  ): Promise<QuoteRow | null> {
    return this.step(id, async () => {
      // write-steps: the save, whose outcome is kept and told at once, then the sending, whose refusal is the answer.
      await this.document.act(
        id,
        () => this.api.revise(companyId, id, input, version),
        (quote) => {
          this.quoteSignal.set(quote);
          revised();
        },
      );
      return this.api.send(companyId, id);
    });
  }

  /**
   * The customer's yes, then the signed copy when one was given. A file refused after the answer is kept leaves the
   * quote accepted, with the refusal in `error`: the answer is not undone for a scan. Asked in a dialog, which says a
   * refusal of the answer under its field.
   */
  async accept(
    companyId: string,
    id: string,
    answer: QuoteAnswer,
    signed: File | null,
  ): Promise<FormAnswer<QuoteRow>> {
    const accepted = await this.inDialog(id, () => this.api.accept(companyId, id, answer));
    if (accepted !== null && 'kept' in accepted && signed !== null)
      await this.attach(companyId, id, signed);
    return accepted;
  }

  /** The customer's no, asked in a dialog as their yes is. */
  async refuse(companyId: string, id: string, answer: QuoteAnswer): Promise<FormAnswer<QuoteRow>> {
    return this.inDialog(id, () => this.api.refuse(companyId, id, answer));
  }

  /** Who answered, put right on an accepted or refused quote; asked in a dialog, which says a refusal under its field. */
  async correctReceiver(
    companyId: string,
    id: string,
    receivedBy: ReceiverChoice | null,
  ): Promise<FormAnswer<QuoteRow>> {
    return this.inDialog(id, () => this.api.correctReceiver(companyId, id, receivedBy));
  }

  /** The answer taken back, one recorded on the wrong quote or one the customer went back on. */
  async takeAnswerBack(companyId: string, id: string): Promise<QuoteRow | null> {
    return this.step(id, () => this.api.takeAnswerBack(companyId, id));
  }

  /** The customer's contacts « Reçu par » offers; none when they cannot be read, which the screen says. */
  async receivers(companyId: string, customerId: string): Promise<ReceiverContact[]> {
    return (await this.pick(() => this.api.receivers(companyId, customerId))) ?? [];
  }

  async cancel(companyId: string, id: string): Promise<QuoteRow | null> {
    return this.step(id, () => this.api.cancel(companyId, id));
  }

  /** The copy, as a new draft, which is where the person then continues. */
  async duplicate(companyId: string, id: string): Promise<QuoteRow | null> {
    return this.step(id, () => this.api.duplicate(companyId, id));
  }

  /** The accepted quote drafted into a new invoice; the answer names it. */
  async invoice(companyId: string, id: string): Promise<QuoteRow | null> {
    return this.step(id, () => this.api.invoice(companyId, id));
  }

  /** The accepted quote's lines added to an open draft of its customer; the answer names it. */
  async addToInvoice(companyId: string, id: string, invoiceId: string): Promise<QuoteRow | null> {
    return this.step(id, () => this.api.addToInvoice(companyId, id, invoiceId));
  }

  /**
   * The drafts a quote could be added to, null when they could not be read (the reason is in `error`: what could not be
   * asked is not the same as there being nothing to add to). The screen is busy meanwhile, or a second press would ask
   * where it goes twice, or invoice it twice.
   */
  async draftsOf(
    companyId: string,
    customerId: string,
    establishmentId: string | null,
  ): Promise<InvoiceDraftOption[] | null> {
    try {
      return await this.state.marked(() =>
        this.api.draftsOf(companyId, customerId, establishmentId),
      );
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  /** The quote with its new deposit listed last; asked in a dialog, which says a refusal under its field. */
  async deposit(companyId: string, id: string, share: DepositShare): Promise<FormAnswer<QuoteRow>> {
    return this.inDialog(id, () => this.api.deposit(companyId, id, share));
  }

  /**
   * « Livrer » or « Livrer une partie »: a draft delivery note of the accepted quote, every line for what is left of it
   * or only the quantities given by quote line id; the note's id, or null with the reason in `error`. The page leaves
   * for the note, which is where it is checked and validated.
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
      (error) => (error instanceof QuotesRefused ? error.refusals : []),
    );
  }

  /**
   * Attaches a file, then reads the quote's files and count again; what the API refused of the file is kept in
   * `fileRefusal` for the zone to say, and nothing is said around it.
   */
  async attach(companyId: string, id: string, file: File): Promise<boolean> {
    this.fileRefusalSignal.set(null);
    const answer = await this.state.writeOrRefuse(
      () => this.api.attach(companyId, id, file),
      (error) => (error instanceof QuotesRefused ? error.refusals : []),
      { reread: () => this.reloadFiles(companyId, id) },
    );
    if (answer !== null && 'refused' in answer && this.document.isOpen(id))
      // answer-order: said in the files zone of the quote it was sent to, checked open just above.
      this.fileRefusalSignal.set(answer.refused[0] ?? null);
    return answer !== null && 'kept' in answer;
  }

  async detach(companyId: string, id: string, attachmentId: string): Promise<boolean> {
    return this.state.write(() => this.api.detach(companyId, id, attachmentId), {
      reread: () => this.reloadFiles(companyId, id),
    });
  }

  /**
   * A file taken off put back where it was: what « Annuler » on its toast does. The toast outlives its page, so the
   * quote is read again only while it is still the one open, and a refusal is returned for the toast to say rather
   * than written on whatever page is open now, with the reason it names. Null once back.
   */
  async restoreAttachment(
    companyId: string,
    id: string,
    attachmentId: string,
  ): Promise<QuotesRefused | null> {
    try {
      await this.api.restoreAttachment(companyId, id, attachmentId);
    } catch (error) {
      return error instanceof QuotesRefused
        ? error
        : refusedFor(error, new QuotesRefused(codeOf(error)));
    }
    if (this.document.isOpen(id)) await this.read(() => this.reloadFiles(companyId, id));
    return null;
  }

  attachmentUrl(companyId: string, id: string, attachmentId: string): string {
    return this.api.attachmentUrl(companyId, id, attachmentId);
  }

  pdfUrl(companyId: string, id: string): string {
    return this.api.pdfUrl(companyId, id);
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

  /**
   * A step a dialog asked for, whose answer becomes the quote on screen: its refusal handed to the dialog, never kept
   * for the page's form.
   */
  private async inDialog(id: string, call: () => Promise<QuoteRow>): Promise<FormAnswer<QuoteRow>> {
    return this.state.writeOrRefuse(
      () => this.shown(id, call),
      (error) => (error instanceof QuotesRefused ? error.refusals : []),
    );
  }

  /** A step on the quote `id`, null for a new one, whose answer is shown while it is still the one open. */
  private async step(id: string | null, call: () => Promise<QuoteRow>): Promise<QuoteRow | null> {
    return this.state.writeAnswer(() => this.shown(id, call));
  }

  private shown(id: string | null, call: () => Promise<QuoteRow>): Promise<QuoteRow> {
    return this.document.act(
      id,
      call,
      (quote) => this.quoteSignal.set(quote),
      (quote) => quote.id,
    );
  }

  private async reloadFiles(companyId: string, id: string): Promise<void> {
    await this.document.again(
      id,
      () => Promise.all([this.api.attachments(companyId, id), this.api.quote(companyId, id)]),
      ([attachments, quote]) => {
        this.attachmentsSignal.set(attachments);
        this.quoteSignal.set(quote);
      },
    );
  }
}

function codeOf(error: unknown): QuotesError | UnknownRefusal {
  return error instanceof QuotesRefused ? error.code : failureOf(error);
}
