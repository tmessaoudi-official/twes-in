// SPDX-License-Identifier: AGPL-3.0-or-later

import { type FormAnswer, LatestRequest, requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { inject, Injectable } from '@angular/core';
import { ExpensesApi, ExpensesRefused } from './expenses-api';
import { refusedFor } from '../shared/errors/said-already';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { PickAsked } from '../shared/form/pick-api';
import type { ExportFormat } from '../shared/list/export-address';
import type {
  ExpenseAttachment,
  ExpenseCategoryInput,
  ExpenseCategoryRow,
  ExpenseInput,
  ExpenseOptions,
  ExpensePayment,
  ExpenseRow,
  ExpenseSearch,
  ExpensesError,
  ExpenseStatusCounts,
  ExpenseSummary,
  ExpenseVendorOption,
  TejFileAnswer,
} from './expenses-types';
import { sessionSignal } from '../shared/session/session-data';
import type { ReadFailure, UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The expenses of the company being worked in, their categories, and the expense open with its files. */
@Injectable({ providedIn: 'root' })
export class ExpensesFacade {
  private readonly api = inject(ExpensesApi);

  private readonly expensesSignal = sessionSignal<readonly ExpenseRow[]>([]);
  private readonly optionsSignal = sessionSignal<ExpenseOptions | null>(null);
  private readonly expenseSignal = sessionSignal<ExpenseRow | null>(null);
  private readonly attachmentsSignal = sessionSignal<readonly ExpenseAttachment[]>([]);
  private readonly categoriesSignal = sessionSignal<readonly ExpenseCategoryRow[]>([]);
  private readonly totalSignal = sessionSignal(0);
  private readonly statusCountsSignal = sessionSignal<ExpenseStatusCounts | null>(null);
  private readonly summarySignal = sessionSignal<ExpenseSummary | null>(null);
  private readonly pageRequests = new LatestRequest();
  private readonly countsRequests = new LatestRequest();
  private readonly summaries = new LatestRequest();
  private readonly optionReads = new LatestRequest();
  private readonly categoryReads = new LatestRequest();
  /** The expense open on screen: an answer about another one, a toast's « Annuler » included, leaves it alone. */
  private readonly record = new OpenSubject();
  private readonly state = requestState(codeOf);
  private readonly fileRefusalSignal = sessionSignal<FieldRefusal | null>(null);

  readonly expenses = this.expensesSignal.asReadonly();
  /** How many expenses the last search found in all, the page shown being one part of them. */
  readonly total = this.totalSignal.asReadonly();
  /** What each status chip of the list would show; null until read, and kept while a new count is on its way. */
  readonly statusCounts = this.statusCountsSignal.asReadonly();
  /** What the home shows of the expenses; null until read, and kept when a later read fails. */
  readonly summary = this.summarySignal.asReadonly();
  readonly options = this.optionsSignal.asReadonly();
  readonly expense = this.expenseSignal.asReadonly();
  readonly attachments = this.attachmentsSignal.asReadonly();
  readonly categories = this.categoriesSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  readonly readRefusedFilter = this.state.readRefusedFilter;
  /** The fields the last save or recording was refused on, for the form and the bill to say under each. */
  readonly refusals = this.state.refusals;
  /** What the API refused of the file last sent, for the zone that took it to say; null once one is kept. */
  readonly fileRefusal = this.fileRefusalSignal.asReadonly();

  exportUrl(companyId: string, search: ExpenseSearch, format: ExportFormat): string {
    return this.api.exportUrl(companyId, search, format);
  }

  /**
   * One page of the expenses the search finds. Only the latest search's answer is shown: typing sends one search per
   * keystroke and they need not come back in order.
   */
  async loadPage(companyId: string, search: ExpenseSearch): Promise<void> {
    await this.read(() =>
      this.pageRequests.take(
        () => this.api.expenses(companyId, search),
        (page) => {
          this.expensesSignal.set(page.rows);
          this.totalSignal.set(page.total);
        },
      ),
    );
  }

  /** The chips' counts for the search, the latest search's answer only, as for its page. */
  async loadStatusCounts(companyId: string, search: ExpenseSearch): Promise<void> {
    await this.read(() =>
      this.countsRequests.take(
        () => this.api.statusCounts(companyId, search),
        (counts) => this.statusCountsSignal.set(counts),
      ),
    );
  }

  /** Reads what the home shows; answers why it could not, the last summary staying, or null once read. */
  async loadSummary(companyId: string): Promise<ReadFailure | null> {
    try {
      await this.summaries.take(
        () => this.api.summary(companyId),
        (summary) => this.summarySignal.set(summary),
      );
      return null;
    } catch (error) {
      return failureOf(error);
    }
  }

  /**
   * The expense's page is left: what a toast of it still does, a file put back, reads nothing again for the page open
   * now, which would say a failure of that read as its own.
   */
  leaveExpense(): void {
    this.record.close();
  }

  /** An expense is opened: what was refused of a file on the one before, or on an earlier visit, is no longer said. */
  forgetFileRefusal(): void {
    this.fileRefusalSignal.set(null);
  }

  /** What the expense screen needs: its options, and the expense with its files unless it is new. */
  async loadExpense(companyId: string, id: string | null): Promise<void> {
    await this.read(() =>
      this.record.open(
        id,
        () =>
          Promise.all([
            this.api.options(companyId),
            id === null ? Promise.resolve(null) : this.api.expense(companyId, id),
            id === null ? Promise.resolve([]) : this.api.attachments(companyId, id),
          ]),
        ([options, expense, attachments]) => {
          this.optionsSignal.set(options);
          this.expenseSignal.set(expense);
          this.attachmentsSignal.set(attachments);
        },
      ),
    );
  }

  async loadCategories(companyId: string): Promise<void> {
    await this.read(() => this.reloadCategories(companyId));
  }

  /** The expense as the API kept it, or null with the reason in `error`. */
  async createExpense(companyId: string, input: ExpenseInput): Promise<ExpenseRow | null> {
    return this.save(null, () => this.api.createExpense(companyId, input));
  }

  async reviseExpense(
    companyId: string,
    id: string,
    input: ExpenseInput,
    version: number | null,
  ): Promise<ExpenseRow | null> {
    return this.save(id, () => this.api.reviseExpense(companyId, id, input, version));
  }

  async recordExpense(companyId: string, id: string): Promise<ExpenseRow | null> {
    return this.save(id, () => this.api.recordExpense(companyId, id));
  }

  /** The copy, as a new draft dated today, which is where the person then continues. */
  async duplicateExpense(companyId: string, id: string): Promise<ExpenseRow | null> {
    return this.save(id, () => this.api.duplicateExpense(companyId, id));
  }

  async payExpense(
    companyId: string,
    id: string,
    payment: ExpensePayment,
  ): Promise<ExpenseRow | null> {
    return this.save(id, () => this.api.payExpense(companyId, id, payment));
  }

  /**
   * The options alone, for a screen that shows no expense: the list asks whether the company declares to TEJ, and offers
   * its categories as a filter. Read each time it is asked, those held staying meanwhile: a category made or renamed
   * since would not be found in them.
   */
  async loadOptions(companyId: string): Promise<void> {
    try {
      await this.optionReads.take(
        () => this.api.options(companyId),
        (options) => this.optionsSignal.set(options),
      );
    } catch (error) {
      this.state.fail(error);
    }
  }

  /** A month's TEJ file, or why it cannot be written; null when the call failed, with the error said. */
  async tejFile(companyId: string, month: string): Promise<TejFileAnswer | null> {
    return this.state.writeAnswer(() => this.api.tejFile(companyId, month));
  }

  async classifyWithholding(
    companyId: string,
    id: string,
    code: string,
    vendorId: string | null,
  ): Promise<ExpenseRow | null> {
    return this.save(id, () => this.api.classifyWithholding(companyId, id, code, vendorId));
  }

  /**
   * The vendor a paid expense names, put right; asked in a dialog, which says a refusal under its field, and answered as
   * the expense on screen while it is still the one open.
   */
  async correctVendor(
    companyId: string,
    id: string,
    vendorId: string,
  ): Promise<FormAnswer<ExpenseRow>> {
    return this.state.writeOrRefuse(
      () => this.shown(id, () => this.api.correctVendor(companyId, id, vendorId)),
      (error) => (error instanceof ExpensesRefused ? error.refusals : []),
    );
  }

  /**
   * Attaches a file, then reads the expense's files and count again; what the API refused of the file is kept in
   * `fileRefusal` for the zone that took it to say, and nothing is said around it.
   */
  async attach(companyId: string, expenseId: string, file: File): Promise<boolean> {
    this.fileRefusalSignal.set(null);
    const answer = await this.state.writeOrRefuse(
      () => this.api.attach(companyId, expenseId, file),
      (error) => (error instanceof ExpensesRefused ? error.refusals : []),
      { reread: () => this.reloadFiles(companyId, expenseId) },
    );
    if (answer !== null && 'refused' in answer && this.record.isOpen(expenseId))
      // answer-order: said in the files zone of the expense it was sent to, checked open just above.
      this.fileRefusalSignal.set(answer.refused[0] ?? null);
    return answer !== null && 'kept' in answer;
  }

  async detach(companyId: string, expenseId: string, attachmentId: string): Promise<boolean> {
    return this.write(
      () => this.api.detach(companyId, expenseId, attachmentId),
      () => this.reloadFiles(companyId, expenseId),
    );
  }

  /**
   * A file taken off put back where it was: what « Annuler » on its toast does. The toast outlives its page, so the
   * expense is read again only while it is still the one open, and a refusal is returned for the toast to say rather
   * than written on whatever page is open now, with the reason it names. Null once back.
   */
  async restoreAttachment(
    companyId: string,
    expenseId: string,
    attachmentId: string,
  ): Promise<ExpensesRefused | null> {
    try {
      await this.api.restoreAttachment(companyId, expenseId, attachmentId);
    } catch (error) {
      return error instanceof ExpensesRefused
        ? error
        : refusedFor(error, new ExpensesRefused(codeOf(error)));
    }
    if (this.record.isOpen(expenseId)) {
      await this.read(() => this.reloadFiles(companyId, expenseId));
    }
    return null;
  }

  attachmentUrl(companyId: string, expenseId: string, attachmentId: string): string {
    return this.api.attachmentUrl(companyId, expenseId, attachmentId);
  }

  async createCategory(companyId: string, input: ExpenseCategoryInput): Promise<boolean> {
    return this.write(
      () => this.api.createCategory(companyId, input),
      () => this.reloadCategories(companyId),
    );
  }

  async reviseCategory(
    companyId: string,
    id: string,
    input: ExpenseCategoryInput,
    version: number | null,
  ): Promise<boolean> {
    return this.write(
      () => this.api.reviseCategory(companyId, id, input, version),
      () => this.reloadCategories(companyId),
    );
  }

  /**
   * The few vendors a person means while typing, and — by id — the one an expense already names, active or not. A
   * search that fails answers nothing and says so in `error`, rather than reading as "no such vendor".
   */
  async pickVendors(companyId: string, asked: PickAsked): Promise<ExpenseVendorOption[] | null> {
    // A picker never marks the screen busy, because a person is typing while it runs.
    try {
      return await this.api.pickVendors(companyId, asked);
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  clearError(): void {
    this.state.clearError();
  }

  private async reloadFiles(companyId: string, expenseId: string): Promise<void> {
    await this.record.again(
      expenseId,
      () =>
        Promise.all([
          this.api.attachments(companyId, expenseId),
          this.api.expense(companyId, expenseId),
        ]),
      ([attachments, expense]) => {
        this.attachmentsSignal.set(attachments);
        this.expenseSignal.set(expense);
      },
    );
  }

  private async reloadCategories(companyId: string): Promise<void> {
    await this.categoryReads.take(
      () => this.api.categories(companyId),
      (categories) => this.categoriesSignal.set(categories),
    );
  }

  private async read(load: () => Promise<unknown>): Promise<void> {
    await this.state.read(load);
  }

  /** A write on the expense `id`, null for a new one, whose answer is shown while it is still the one open. */
  private async save(
    id: string | null,
    call: () => Promise<ExpenseRow>,
  ): Promise<ExpenseRow | null> {
    return this.state.writeAnswer(() => this.shown(id, call));
  }

  private shown(id: string | null, call: () => Promise<ExpenseRow>): Promise<ExpenseRow> {
    return this.record.act(
      id,
      call,
      (expense) => this.expenseSignal.set(expense),
      (expense) => expense.id,
    );
  }

  /** A write whose refusal, a move the expense's state refuses, is kept with its reason for the page to say. */
  private async write(call: () => Promise<unknown>, reload: () => Promise<void>): Promise<boolean> {
    return this.state.write(call, {
      reread: reload,
    });
  }
}

function codeOf(error: unknown): ExpensesError | UnknownRefusal {
  return error instanceof ExpensesRefused ? error.code : failureOf(error);
}
