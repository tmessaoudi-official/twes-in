// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { restoreRefusalsIn } from '../shared/files/restore-refusals-api';
import { filenameOf } from '../shared/files/save-file';
import { isPeriodClosed } from '../shared/documents/period-closed';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import { isRecordChanged } from '../shared/errors/record-changed';
import type {
  ApiCompaniesCompanyIdexpensesGetCollectionResponse,
  ExpenseAttachmentExpenseAttachmentRead,
  ExpenseCategoryExpenseCategoryRead,
  ExpenseCategoryExpenseCategoryWriteRecordReviseValidationExpenseCategoryWriteRecordRevise as ExpenseCategoryRevise,
  ExpenseCategoryExpenseCategoryWriteValidationExpenseCategoryWrite as ExpenseCategoryExpenseCategoryWrite,
  ExpenseExpensePayValidationExpensePay as ExpenseExpensePay,
  ExpenseExpenseRead,
  ExpenseExpenseWriteRecordReviseValidationExpenseWriteRecordRevise as ExpenseExpenseRevise,
  ExpenseExpenseWriteValidationExpenseWrite as ExpenseExpenseWrite,
  ExpenseJsonldExpenseRead,
  ExpenseOptionsExpenseOptionsRead,
  ExpenseStatusCountsExpenseStatusCountsRead,
  ExpenseSummaryExpenseSummaryRead,
  ExpenseExpenseClassifyValidationExpenseClassify as ExpenseExpenseClassify,
  ExpenseVendorPickExpenseVendorPickRead,
} from '../api/types.gen';
import { type ExportFormat, exportAddress } from '../shared/list/export-address';
import { apiRangeKey } from '../shared/list/list-filters';
import type { ListPage } from '../shared/list/list-types';
import { stepUpAsked } from '../shared/list/export-api';
import { ImportJobs } from '../shared/import/import-jobs';
import { ImportJobsApi } from '../shared/import/import-jobs-api';
import { type PickAsked, pickRows } from '../shared/form/pick-api';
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
  TejRefusalCode,
} from './expenses-types';
import { refusedFor } from '../shared/errors/said-already';
import { typedText } from '../shared/form/typed-text';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/** Thrown when the API refuses; carries the code the UI translates. */
export class ExpensesRefused extends Error {
  constructor(
    readonly code: ExpensesError | UnknownRefusal,
    /** Each field an expense's save or recording was refused on, a line's as `lines[i].amountNet`. */
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(codeText(code));
  }
}

/** What a 409 and a 422 mean for the call that received them. */
interface Refusals {
  conflict: ExpensesError;
  invalid: ExpensesError;
}

const EXPENSE: Refusals = { conflict: 'conflict', invalid: 'invalid' };
// A name already taken is refused on its field, said there as any refused value is.
const CATEGORY: Refusals = { conflict: 'invalid', invalid: 'invalid' };
const FILE: Refusals = { conflict: 'conflict', invalid: 'file_refused' };
const RESTORE: Refusals = { conflict: 'conflict', invalid: 'files_full' };

/** The HTTP edge of the expenses feature: the only code here that knows endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class ExpensesApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  async options(companyId: string): Promise<ExpenseOptions> {
    return this.guard(EXPENSE, async () =>
      toOptions(
        await firstValueFrom(
          this.http.get<ExpenseOptionsExpenseOptionsRead>(path(companyId, 'expense-options')),
        ),
      ),
    );
  }

  /**
   * The few vendors a person means, or — given ids — exactly the one an expense already names, retired or not. The
   * book is never read whole (docs/SPEC.md § 7, 2026-09-17, ruling 3).
   */
  async pickVendors(companyId: string, asked: PickAsked): Promise<ExpenseVendorOption[]> {
    return this.guard(EXPENSE, async () => {
      const rows = await pickRows<ExpenseVendorPickExpenseVendorPickRead>(
        this.http,
        `${path(companyId, 'expense-options')}/vendors`,
        asked,
      );
      return rows.map((vendor) => ({
        id: vendor.id ?? '',
        number: vendor.number,
        name: vendor.name,
        paymentTermsDays: vendor.paymentTermsDays ?? null,
        defaultExpenseCategoryId: vendor.defaultExpenseCategoryId ?? null,
      }));
    });
  }

  /** Where the expenses the search finds are downloaded as a file, every page of them. */
  exportUrl(companyId: string, search: ExpenseSearch, format: ExportFormat): string {
    return exportAddress(companyId, 'expenses', toSearchParams(search), format);
  }

  /** One page of the company's expenses, searched, narrowed and sorted by the API. */
  async expenses(companyId: string, search: ExpenseSearch): Promise<ListPage<ExpenseRow>> {
    return this.guard(EXPENSE, async () => {
      const page = await firstValueFrom(
        this.http.get<ApiCompaniesCompanyIdexpensesGetCollectionResponse>(
          path(companyId, 'expenses'),
          { headers: { Accept: 'application/ld+json' }, params: toSearchParams(search) },
        ),
      );
      if (page.totalItems === undefined)
        throw new Error('A page of expenses came without its total.');
      return { rows: page.member.map(toExpense), total: page.totalItems };
    });
  }

  /** What each status chip would list under the list's words, vendor and category (docs/SPEC.md § 7, 2026-09-26). */
  async statusCounts(companyId: string, search: ExpenseSearch): Promise<ExpenseStatusCounts> {
    return this.guard(EXPENSE, async () => {
      const counts = await firstValueFrom(
        this.http.get<ExpenseStatusCountsExpenseStatusCountsRead>(
          path(companyId, 'expense-status-counts'),
          { params: toCountParams(search) },
        ),
      );
      if (counts.all === undefined || counts.statuses === undefined)
        throw new Error('Status counts came without their figures.');
      return { all: counts.all, statuses: { ...counts.statuses } };
    });
  }

  /** What the home shows: recorded so far this month and over the same days of last month. */
  async summary(companyId: string): Promise<ExpenseSummary> {
    return this.guard(EXPENSE, async () => {
      const raw = await firstValueFrom(
        this.http.get<ExpenseSummaryExpenseSummaryRead>(path(companyId, 'expense-summary')),
      );
      if (
        raw.currency === undefined ||
        raw.currencyScale === undefined ||
        raw.today === undefined ||
        raw.month === undefined ||
        raw.lastMonth === undefined
      )
        throw new Error('The expense summary came without its figures.');
      return {
        currency: raw.currency,
        currencyScale: raw.currencyScale,
        today: raw.today,
        month: raw.month,
        lastMonth: raw.lastMonth,
      };
    });
  }

  async expense(companyId: string, id: string): Promise<ExpenseRow> {
    return this.guard(EXPENSE, async () =>
      toExpense(
        await firstValueFrom(this.http.get<ExpenseExpenseRead>(path(companyId, 'expenses', id))),
      ),
    );
  }

  /** 422 naming the field the API refused. */
  async createExpense(companyId: string, input: ExpenseInput): Promise<ExpenseRow> {
    return this.saving(async () =>
      toExpense(
        await firstValueFrom(
          this.http.post<ExpenseExpenseRead>(path(companyId, 'expenses'), toExpenseBody(input)),
        ),
      ),
    );
  }

  /**
   * 409 once the expense is no longer a draft; `version` is the one the form was opened at, and a later one saved
   * elsewhere answers `record_changed`.
   */
  async reviseExpense(
    companyId: string,
    id: string,
    input: ExpenseInput,
    version: number | null,
  ): Promise<ExpenseRow> {
    const body: ExpenseExpenseRevise = { ...toExpenseBody(input), version };
    return this.saving(async () =>
      toExpense(
        await firstValueFrom(
          this.http.put<ExpenseExpenseRead>(path(companyId, 'expenses', id), body),
        ),
      ),
    );
  }

  /** A copy as a new draft dated today, whatever the expense's state; the answer is the copy. */
  async duplicateExpense(companyId: string, id: string): Promise<ExpenseRow> {
    return this.saving(async () =>
      toExpense(
        await firstValueFrom(
          this.http.post<ExpenseExpenseRead>(`${path(companyId, 'expenses', id)}/duplicate`, null),
        ),
      ),
    );
  }

  /** 422 while the expense has no category. */
  async recordExpense(companyId: string, id: string): Promise<ExpenseRow> {
    return this.saving(async () =>
      toExpense(
        await firstValueFrom(
          this.http.post<ExpenseExpenseRead>(`${path(companyId, 'expenses', id)}/record`, null),
        ),
      ),
    );
  }

  /** 422 for a day before the expense's or after today, or a withholding outside 0 to 100, named on its field. */
  async payExpense(companyId: string, id: string, payment: ExpensePayment): Promise<ExpenseRow> {
    // The code is one of the options the API itself offered; its enum is the API's to enforce (422).
    const body = { ...payment } as ExpenseExpensePay;
    return this.saving(async () =>
      toExpense(
        await firstValueFrom(
          this.http.post<ExpenseExpenseRead>(`${path(companyId, 'expenses', id)}/pay`, body),
        ),
      ),
    );
  }

  /**
   * The TEJ operation of a paid expense, given or changed afterwards, and the vendor of one that names none; 409 unless
   * paid, 422 outside Tunisia.
   */
  async classifyWithholding(
    companyId: string,
    id: string,
    code: string,
    vendorId: string | null,
  ): Promise<ExpenseRow> {
    const body = { withholdingOperationCode: code, vendorId } as ExpenseExpenseClassify;
    return this.guard(EXPENSE, async () =>
      toExpense(
        await firstValueFrom(
          this.http.post<ExpenseExpenseRead>(
            `${path(companyId, 'expenses', id)}/withholding-operation`,
            body,
          ),
        ),
      ),
    );
  }

  /** The vendor a paid expense names, put right; 409 unless paid, 422 on `vendorId` or once the period is closed. */
  async correctVendor(companyId: string, id: string, vendorId: string): Promise<ExpenseRow> {
    return this.saving(async () =>
      toExpense(
        await firstValueFrom(
          this.http.post<ExpenseExpenseRead>(`${path(companyId, 'expenses', id)}/vendor`, {
            vendorId,
          }),
        ),
      ),
    );
  }

  /**
   * A month's TEJ file, `YYYY-MM`, made by the import worker: asked for, waited on as any job, then fetched, so a 422
   * can say in the page which payments hold the month back, when asked and again when fetched if a payment changed
   * meanwhile, and the step-up every export waits for is asked in the page. Any other failure is refused as usual.
   */
  async tejFile(companyId: string, month: string): Promise<TejFileAnswer> {
    const params = new HttpParams().set('month', month);
    let asked: { id: string; file: string };
    try {
      asked = await firstValueFrom(
        this.http.post<{ id: string; file: string }>(
          `${path(companyId, 'exports')}/tej.xml`,
          null,
          {
            params,
          },
        ),
      );
    } catch (error) {
      // Asked for as JSON, the refusal comes read; fetched as a file, it comes as the file would have, a Blob.
      const refusal = tejRefusalIn(error, error instanceof HttpErrorResponse ? error.error : null);
      if (refusal !== null) return refusal;
      if (await stepUpAsked(error)) return { kind: 'step_up' };
      throw refusedFor(error, new ExpensesRefused(codeOf(error, EXPENSE)));
    }
    const jobs = this.injector.get(ImportJobsApi);
    // However the job ended, the file is fetched: what kept it, a payment changed meanwhile, is its answer.
    await this.injector.get(ImportJobs).until(asked.id, () => jobs.read(companyId, asked.id));
    try {
      const response = await firstValueFrom(
        this.http.get(asked.file, { observe: 'response', responseType: 'blob' }),
      );
      return {
        kind: 'file',
        file: response.body ?? new Blob([]),
        filename: filenameOf(response.headers.get('Content-Disposition')) ?? `tej-${month}.xml`,
      };
    } catch (error) {
      if (error instanceof HttpErrorResponse && error.error instanceof Blob) {
        const refusal = tejRefusalIn(error, jsonIn(await error.error.text()));
        if (refusal !== null) return refusal;
      }
      if (await stepUpAsked(error)) return { kind: 'step_up' };
      throw refusedFor(error, new ExpensesRefused(codeOf(error, EXPENSE)));
    }
  }

  async categories(companyId: string): Promise<ExpenseCategoryRow[]> {
    return this.guard(CATEGORY, async () =>
      (
        await firstValueFrom(
          this.http.get<ExpenseCategoryExpenseCategoryRead[]>(
            path(companyId, 'expense-categories'),
          ),
        )
      ).map(toCategory),
    );
  }

  /** 409 for a name another category has; 422 for a parent that would make a cycle. */
  async createCategory(
    companyId: string,
    input: ExpenseCategoryInput,
  ): Promise<ExpenseCategoryRow> {
    const body: ExpenseCategoryExpenseCategoryWrite = { ...input };
    return this.guard(CATEGORY, async () =>
      toCategory(
        await firstValueFrom(
          this.http.post<ExpenseCategoryExpenseCategoryRead>(
            path(companyId, 'expense-categories'),
            body,
          ),
        ),
      ),
    );
  }

  /** `version` is the one the form was opened at: a later one saved elsewhere answers `record_changed`. */
  async reviseCategory(
    companyId: string,
    id: string,
    input: ExpenseCategoryInput,
    version: number | null,
  ): Promise<ExpenseCategoryRow> {
    const body: ExpenseCategoryRevise = { ...input, version };
    return this.guard(CATEGORY, async () =>
      toCategory(
        await firstValueFrom(
          this.http.put<ExpenseCategoryExpenseCategoryRead>(
            path(companyId, 'expense-categories', id),
            body,
          ),
        ),
      ),
    );
  }

  async attachments(companyId: string, expenseId: string): Promise<ExpenseAttachment[]> {
    return this.guard(FILE, async () =>
      (
        await firstValueFrom(
          this.http.get<ExpenseAttachmentExpenseAttachmentRead[]>(
            attachmentsPath(companyId, expenseId),
          ),
        )
      ).map(toAttachment),
    );
  }

  /** A multipart part named `file`; 422 for a file the API does not keep, 413 when the proxy finds it too large. */
  async attach(companyId: string, expenseId: string, file: File): Promise<ExpenseAttachment> {
    const body = new FormData();
    body.append('file', file, file.name);
    try {
      return toAttachment(
        await firstValueFrom(
          this.http.post<ExpenseAttachmentExpenseAttachmentRead>(
            attachmentsPath(companyId, expenseId),
            body,
          ),
        ),
      );
    } catch (error) {
      // What was refused of the file (empty, too large, of a type not taken, one too many), for the zone to say.
      throw refusedFor(
        error,
        new ExpensesRefused(codeOf(error, FILE), await formRefusalsIn(this.injector, error)),
      );
    }
  }

  /** 409 once the expense is recorded: what it rests on stays. */
  async detach(companyId: string, expenseId: string, attachmentId: string): Promise<void> {
    await this.guard(FILE, async () =>
      firstValueFrom(
        this.http.delete(
          `${attachmentsPath(companyId, expenseId)}/${encodeURIComponent(attachmentId)}`,
        ),
      ),
    );
  }

  /** A file taken off put back where it was: 409 once recorded, 422 once the expense holds as many files as it may. */
  async restoreAttachment(
    companyId: string,
    expenseId: string,
    attachmentId: string,
  ): Promise<void> {
    try {
      await firstValueFrom(
        this.http.post(
          `${attachmentsPath(companyId, expenseId)}/${encodeURIComponent(attachmentId)}/restore`,
          null,
        ),
      );
    } catch (error) {
      throw refusedFor(
        error,
        new ExpensesRefused(codeOf(error, RESTORE), await restoreRefusalsIn(this.injector, error)),
      );
    }
  }

  /** Where the browser opens a file: a same-origin address the session cookie reaches. */
  attachmentUrl(companyId: string, expenseId: string, attachmentId: string): string {
    return `${attachmentsPath(companyId, expenseId)}/${encodeURIComponent(attachmentId)}/content`;
  }

  private async guard<T>(refusals: Refusals, call: () => Promise<T>): Promise<T> {
    try {
      return await call();
    } catch (error) {
      // Each field a refusal names, which the page says under that field; a code alone is said above the form.
      throw refusedFor(
        error,
        new ExpensesRefused(codeOf(error, refusals), await formRefusalsIn(this.injector, error)),
      );
    }
  }

  /** An expense's save, recording or payment: the calls whose refusals name the fields of a form and the bill. */
  private async saving<T>(call: () => Promise<T>): Promise<T> {
    try {
      return await call();
    } catch (error) {
      throw refusedFor(
        error,
        new ExpensesRefused(codeOf(error, EXPENSE), await formRefusalsIn(this.injector, error)),
      );
    }
  }
}

function codeOf(error: unknown, refusals: Refusals): ExpensesError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  switch (error.status) {
    case 404:
      return 'not_found';
    case 409:
      return isRecordChanged(error.error) ? 'record_changed' : refusals.conflict;
    case 413:
      return 'file_too_large';
    default:
      return isPeriodClosed(error) ? 'period_closed' : unnamedRefusal(error, refusals.invalid);
  }
}

const path = (companyId: string, collection: string, id?: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}/${collection}${id === undefined ? '' : `/${encodeURIComponent(id)}`}`;

const attachmentsPath = (companyId: string, expenseId: string): string =>
  `${path(companyId, 'expenses', expenseId)}/attachments`;

function toExpense(raw: ExpenseExpenseRead | ExpenseJsonldExpenseRead): ExpenseRow {
  return {
    id: raw.id ?? '',
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
    status: raw.status ?? 'draft',
    date: raw.date ?? '',
    reference: raw.reference ?? null,
    description: raw.description ?? '',
    vendorId: raw.vendorId ?? null,
    vendorName: raw.vendorName ?? null,
    payee: raw.payee ?? null,
    categoryId: raw.categoryId ?? null,
    categoryName: raw.categoryName ?? null,
    lines: (raw.lines ?? []).map((line) => ({
      amountNet: line.amountNet ?? '',
      taxComponentIds: [...(line.taxComponentIds ?? [])],
      taxCodes: [...(line.taxCodes ?? [])],
    })),
    documentTaxComponentIds: [...(raw.documentTaxComponentIds ?? [])],
    printedTaxes: (raw.printedTaxes ?? []).map((tax) => ({ ...tax })),
    taxes: (raw.taxes ?? []).map((tax) => ({ ...tax })),
    amountNet: raw.amountNet ?? '',
    taxAmount: raw.taxAmount ?? '',
    fixedAmount: raw.fixedAmount ?? '',
    amountGross: raw.amountGross ?? '',
    currency: raw.currency ?? '',
    dueDate: raw.dueDate ?? null,
    late: raw.late ?? false,
    paymentMethod: raw.paymentMethod ?? null,
    paidOn: raw.paidOn ?? null,
    withholdingRate: raw.withholdingRate ?? null,
    withholdingAmount: raw.withholdingAmount ?? null,
    withholdingOperationCode: raw.withholdingOperationCode ?? null,
    amountPaid: raw.amountPaid ?? raw.amountGross ?? '',
    suggestedWithholdingRate: raw.suggestedWithholdingRate ?? null,
    notes: raw.notes ?? null,
    attachmentCount: raw.attachmentCount ?? 0,
    amountToCheck: raw.amountToCheck === true,
  };
}

/** Only what the search asks for: an absent parameter is the API's own default, never an empty one. */
function toSearchParams(search: ExpenseSearch): HttpParams {
  let params = new HttpParams().set('page', search.page).set('itemsPerPage', search.itemsPerPage);
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  for (const status of search.status) params = params.append('status[]', status);
  params = narrowing(params, search);
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

/** What narrows the list whatever the status, each as the API names it. */
function narrowing(params: HttpParams, search: ExpenseSearch): HttpParams {
  let next = params;
  for (const method of search.paymentMethods) next = next.append('paymentMethod[]', method);
  if (search.withheld !== null) next = next.set('withheld', search.withheld);
  for (const id of search.vendorIds) next = next.append('vendorId[]', id);
  for (const id of search.categoryIds) next = next.append('categoryId[]', id);
  for (const [key, value] of Object.entries(search.intervals)) {
    next = next.set(apiRangeKey(key), value);
  }
  return next;
}

/** The chips narrow by status themselves, and a count has no page or order. */
function toCountParams(search: ExpenseSearch): HttpParams {
  let params = new HttpParams();
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  return narrowing(params, search);
}

function toExpenseBody(input: ExpenseInput): ExpenseExpenseWrite {
  return {
    ...input,
    lines: input.lines.map((line) => ({
      amountNet: line.amountNet,
      taxComponentIds: [...line.taxComponentIds],
    })),
  };
}

interface RawTejRefusal {
  code: TejRefusalCode;
  params?: Record<string, string | number>;
  expenses?: {
    expenseId: string;
    paidOn: string;
    description: string;
    reference: string | null;
    vendorName: string | null;
    problems: string[];
  }[];
}

/** A body read as JSON, or null for one that is not (a proxy's page). */
function jsonIn(text: string): unknown {
  try {
    return JSON.parse(text) as unknown;
  } catch {
    // failure-kept: a page of the proxy, which the caller reads as an answer with no reason of its own.
    return null;
  }
}

/** TEJ's own refusal, a 422 carrying its code and the payments that stop the month, or null for any other failure. */
function tejRefusalIn(error: unknown, body: unknown): TejFileAnswer | null {
  if (!(error instanceof HttpErrorResponse) || error.status !== 422) return null;
  if (typeof body !== 'object' || body === null) return null;
  // A month the API could not read is a violation on `month`, not TEJ's answer: refused as any other.
  if (typeof (body as { code?: unknown }).code !== 'string') return null;
  return toTejRefusal(body as RawTejRefusal);
}

function toTejRefusal(raw: RawTejRefusal): TejFileAnswer {
  return {
    kind: 'refused',
    code: raw.code,
    params: { ...(raw.params ?? {}) },
    expenses: (raw.expenses ?? []).map((expense) => ({
      id: expense.expenseId,
      paidOn: expense.paidOn,
      description: expense.description,
      reference: expense.reference,
      vendorName: expense.vendorName,
      problems: [...expense.problems],
    })),
  };
}

function toCategory(raw: ExpenseCategoryExpenseCategoryRead): ExpenseCategoryRow {
  return {
    id: raw.id ?? '',
    name: raw.name ?? '',
    parentId: raw.parentId ?? null,
    isActive: raw.isActive ?? true,
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
  };
}

function toAttachment(raw: ExpenseAttachmentExpenseAttachmentRead): ExpenseAttachment {
  return {
    id: raw.id ?? '',
    name: raw.name ?? '',
    mime: raw.mime ?? '',
    size: raw.size ?? 0,
    createdAt: raw.createdAt ?? '',
  };
}

function toOptions(raw: ExpenseOptionsExpenseOptionsRead): ExpenseOptions {
  return {
    currency: raw.currency ?? '',
    currencyScale: raw.currencyScale ?? 2,
    categories: (raw.categories ?? []).map((category) => ({ ...category })),
    taxes: (raw.taxes ?? []).map((tax) => ({ ...tax })),
    charges: (raw.charges ?? []).map((charge) => ({ ...charge })),
    paymentMethods: [...(raw.paymentMethods ?? [])],
    withholdingOperationCodes: (raw.withholdingOperationCodes ?? []).map((each) => ({ ...each })),
    withholdings: (raw.withholdings ?? []).map((each) => ({ ...each })),
  };
}
