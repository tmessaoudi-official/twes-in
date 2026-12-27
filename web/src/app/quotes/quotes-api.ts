// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpContext, HttpErrorResponse, HttpParams } from '@angular/common/http';
import type { PreviewBody } from '../shared/documents/document-figures';
import { leftOf } from '../shared/documents/per-unit';
import { isRecordChanged } from '../shared/errors/record-changed';
import { SILENT } from '../shared/feedback/activity-interceptor';
import { restoreRefusalsIn } from '../shared/files/restore-refusals-api';
import { inject, Injectable, Injector } from '@angular/core';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import { firstValueFrom } from 'rxjs';
import type {
  ApiCompaniesCompanyIdquotesGetCollectionResponse,
  QuoteAttachmentQuoteAttachmentRead,
  QuoteDocumentPreviewDocumentPreviewValidationQuoteWrite,
  QuoteCustomerPickQuoteCustomerPickRead,
  QuoteJsonldQuoteRead,
  QuoteNextNumberQuoteNextNumberRead,
  QuoteOptionsQuoteOptionsRead,
  QuoteProductPickQuoteProductPickRead,
  QuoteQuoteAnswerQuoteRefuseValidationQuoteAnswerQuoteRefuse as QuoteRefuseBody,
  QuoteQuoteAnswerValidationQuoteAnswer as QuoteAcceptBody,
  QuoteQuoteRead,
  QuoteQuoteReceiveValidationQuoteReceive as QuoteReceiveBody,
  QuoteReceiverPickQuoteReceiverPickRead,
  QuoteQuoteWriteRecordReviseValidationQuoteWriteRecordRevise as QuoteReviseBody,
  QuoteQuoteWriteValidationQuoteWrite as QuoteWriteBody,
  QuoteStatusCountsQuoteStatusCountsRead,
} from '../api/types.gen';
import { InvoicesApi, refusedField } from '../invoices/invoices-api';
import type {
  CustomerOption,
  InvoiceDraftOption,
  InvoiceOptions,
  ProductOption,
  ResolvedPrice,
  TaxOption,
  UnitOption,
} from '../invoices/invoices-types';
import { type PickAsked, pickRows } from '../shared/form/pick-api';
import { apiRangeKey } from '../shared/list/list-filters';
import type { ListPage } from '../shared/list/list-types';
import { trackingOf } from '../products/products-types';
import {
  QUOTE_STATUSES,
  type DepositShare,
  type QuoteAnswer,
  type QuoteAttachment,
  type QuoteInput,
  type QuoteRow,
  type QuoteSearch,
  type QuotesError,
  type QuoteStatusCounts,
} from './quotes-types';
import { refusedFor } from '../shared/errors/said-already';
import type { ReceiverChoice, ReceiverContact } from '../shared/receivers/receiver';
import { typedText } from '../shared/form/typed-text';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/** Thrown when the API refuses; carries the code the UI translates. */
export class QuotesRefused extends Error {
  /** `refusals`: each field a 422 named, with why, which the form says under it. */
  constructor(
    readonly code: QuotesError | UnknownRefusal,
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(codeText(code));
  }
}

/** The HTTP edge of the quotes feature: the only code here that knows endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class QuotesApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);
  private readonly invoices = inject(InvoicesApi);

  /**
   * The number a draft would carry if it were sent now, said on the question before sending; null when it cannot be
   * said (the quote is no longer a draft, or its establishment cannot number it today), which sending then says.
   */
  async nextNumber(companyId: string, id: string): Promise<string | null> {
    try {
      const answer = await firstValueFrom(
        this.http.get<QuoteNextNumberQuoteNextNumberRead>(
          `${companyPath(companyId)}/quotes/${encodeURIComponent(id)}/next-number`,
        ),
      );
      return answer.number;
    } catch (error) {
      if (error instanceof HttpErrorResponse && error.status === 409) return null;
      throw refusedFor(error, new QuotesRefused(codeOf(error, undefined)));
    }
  }

  /** What the quote form offers, read with quote.read alone: the currency, establishments, units and taxes. */
  async options(companyId: string): Promise<InvoiceOptions> {
    return this.guard(async () =>
      toOptions(
        await firstValueFrom(
          this.http.get<QuoteOptionsQuoteOptionsRead>(`${companyPath(companyId)}/quote-options`),
        ),
      ),
    );
  }

  async pickCustomers(companyId: string, asked: PickAsked): Promise<CustomerOption[]> {
    return this.guard(async () => {
      const rows = await pickRows<QuoteCustomerPickQuoteCustomerPickRead>(
        this.http,
        `${companyPath(companyId)}/quote-options/customers`,
        asked,
      );
      return rows.map((customer) => ({
        id: customer.id ?? '',
        number: customer.number,
        name: customer.name,
        excludedFamilies: [...customer.excludedFamilies],
        defaultDiscountRate: customer.defaultDiscountRate,
        defaultTaxComponentIds: [...customer.defaultTaxComponentIds],
      }));
    });
  }

  /** None while the company has products off: every line is then written by hand. */
  async pickProducts(companyId: string, asked: PickAsked): Promise<ProductOption[]> {
    return this.guard(async () => {
      const rows = await pickRows<QuoteProductPickQuoteProductPickRead>(
        this.http,
        `${companyPath(companyId)}/quote-options/products`,
        asked,
      );
      return rows.map((product) => ({
        id: product.id ?? '',
        reference: product.reference,
        name: product.name,
        unitId: product.unitId,
        unitPriceNet: product.unitPriceNet,
        defaultTaxComponentIds: [...product.defaultTaxComponentIds],
        tracking: trackingOf(product.tracking),
        active: product.active,
        mainPhotoId: product.mainPhotoId ?? null,
      }));
    });
  }

  /** The price a line starts at for that customer and quantity: the same answer an invoice line reads. */
  async productPrice(
    companyId: string,
    productId: string,
    customerId: string | null,
    quantity: string,
  ): Promise<ResolvedPrice | null> {
    return this.invoices.productPrice(companyId, productId, customerId, quantity);
  }

  /** One page of the company's quotes, searched, narrowed and sorted by the API. */
  async quotes(companyId: string, search: QuoteSearch): Promise<ListPage<QuoteRow>> {
    return this.guard(async () => {
      const page = await firstValueFrom(
        this.http.get<ApiCompaniesCompanyIdquotesGetCollectionResponse>(quotePath(companyId), {
          headers: { Accept: 'application/ld+json' },
          params: toSearchParams(search),
        }),
      );
      if (page.totalItems === undefined)
        throw new Error('A page of quotes came without its total.');
      return { rows: page.member.map(toQuote), total: page.totalItems };
    });
  }

  /** What each status chip would list under the list's words, customers and days. */
  async statusCounts(companyId: string, search: QuoteSearch): Promise<QuoteStatusCounts> {
    return this.guard(async () => {
      const counts = await firstValueFrom(
        this.http.get<QuoteStatusCountsQuoteStatusCountsRead>(
          `${companyPath(companyId)}/quote-status-counts`,
          { params: toCountParams(search) },
        ),
      );
      if (counts.all === undefined || counts.statuses === undefined)
        throw new Error('Status counts came without their figures.');
      return { all: counts.all, statuses: { ...counts.statuses } };
    });
  }

  async quote(companyId: string, id: string): Promise<QuoteRow> {
    return this.guard(async () =>
      toQuote(await firstValueFrom(this.http.get<QuoteQuoteRead>(quotePath(companyId, id)))),
    );
  }

  /** 422 naming what the API refused. */
  async create(companyId: string, input: QuoteInput): Promise<QuoteRow> {
    return this.guard(async () =>
      toQuote(
        await firstValueFrom(this.http.post<QuoteQuoteRead>(quotePath(companyId), toBody(input))),
      ),
    );
  }

  /**
   * 409 once the quote is no longer a draft; `version` is the one the form was opened at, and a later one saved
   * elsewhere answers `record_changed`.
   */
  async revise(
    companyId: string,
    id: string,
    input: QuoteInput,
    version: number | null,
  ): Promise<QuoteRow> {
    const body: QuoteReviseBody = { ...toBody(input), version };
    return this.guard(async () =>
      toQuote(await firstValueFrom(this.http.put<QuoteQuoteRead>(quotePath(companyId, id), body))),
    );
  }

  /** What the quote would come to with what is typed, kept nowhere; quiet, and a refusal is thrown. */
  async preview(companyId: string, id: string | null, input: QuoteInput): Promise<PreviewBody> {
    const path =
      id === null ? `${quotePath(companyId)}/preview` : `${quotePath(companyId, id)}/preview`;
    return firstValueFrom(
      this.http.post<QuoteDocumentPreviewDocumentPreviewValidationQuoteWrite>(path, toBody(input), {
        context: new HttpContext().set(SILENT, true),
      }),
    );
  }

  /** « Marquer envoyé »: numbers the draft and fixes its validity; 409 when it is not one, 422 without lines. */
  async send(companyId: string, id: string): Promise<QuoteRow> {
    return this.step(companyId, id, 'send', null);
  }

  /**
   * The customer's yes, on a day from the issue day to the company's today (empty is today), through whoever answered
   * for them, or nobody.
   */
  async accept(companyId: string, id: string, answer: QuoteAnswer): Promise<QuoteRow> {
    const body: QuoteAcceptBody = {
      answeredOn: day(answer.answeredOn),
      receivedBy: answer.receivedBy ?? null,
    };
    return this.step(companyId, id, 'accept', body);
  }

  /** The customer's no, why when they said, and who answered; the reason never enters the audit trail. */
  async refuse(companyId: string, id: string, answer: QuoteAnswer): Promise<QuoteRow> {
    const reason = typedText(answer.refusalReason ?? '');
    const body: QuoteRefuseBody = {
      answeredOn: day(answer.answeredOn),
      refusalReason: reason === '' ? null : reason,
      receivedBy: answer.receivedBy ?? null,
    };
    return this.step(companyId, id, 'refuse', body);
  }

  /** Who answered an accepted or refused quote, put right, or nobody; the journal keeps the field, never the name. */
  async correctReceiver(
    companyId: string,
    id: string,
    receivedBy: ReceiverChoice | null,
  ): Promise<QuoteRow> {
    const body: QuoteReceiveBody = { receivedBy };
    return this.step(companyId, id, 'receiver', body);
  }

  /** The answer taken back: the quote is sent again, waiting for one; refused while anything made from it stands. */
  async takeAnswerBack(companyId: string, id: string): Promise<QuoteRow> {
    return this.step(companyId, id, 'take-answer-back', null);
  }

  /** The customer's contacts a quote offers to name who answered, under the quote's own permission. */
  async receivers(companyId: string, customerId: string): Promise<ReceiverContact[]> {
    return this.guard(async () => {
      const rows = await firstValueFrom(
        this.http.get<QuoteReceiverPickQuoteReceiverPickRead[]>(
          `${companyPath(companyId)}/quote-options/customers/${customerId}/receivers`,
        ),
      );
      return rows.map((row) => ({ contactId: row.contactId ?? '', name: row.name }));
    });
  }

  /** A copy as a new draft, whatever the quote's state; the answer is the copy. */
  async duplicate(companyId: string, id: string): Promise<QuoteRow> {
    return this.step(companyId, id, 'duplicate', null);
  }

  /** A draft, or a quote sent and not answered yet, is dropped (« classé sans suite »). */
  async cancel(companyId: string, id: string): Promise<QuoteRow> {
    return this.step(companyId, id, 'cancel', null);
  }

  /**
   * Draws a draft deposit invoice from the accepted quote, which the answer lists last among its deposits; 422 when
   * the share is refused or goes beyond what the quote's deposits leave.
   */
  async deposit(companyId: string, id: string, share: DepositShare): Promise<QuoteRow> {
    return this.guard(
      async () =>
        toQuote(
          await firstValueFrom(
            this.http.post<QuoteQuoteRead>(`${quotePath(companyId, id)}/deposit-invoices`, {
              depositPercentage: 'percentage' in share ? share.percentage : null,
              depositAmount: 'amount' in share ? share.amount : null,
            }),
          ),
        ),
      'deposit_refused',
    );
  }

  /**
   * « Livrer » or « Livrer une partie »: a draft delivery note of the accepted quote, of every line for what is left of it,
   * or with `quantities` (by quote line id) of those lines alone; answers the note's id. 409 when the quote is not
   * accepted, is invoiced whole or has nothing left; 422 when its discount on the whole or a deposit keeps it whole, or a
   * quantity is more than is left.
   */
  async deliver(
    companyId: string,
    id: string,
    quantities: Readonly<Record<string, string>> | null,
  ): Promise<string> {
    try {
      const body: { quantities: Record<string, string> | null } = {
        quantities: quantities === null ? null : { ...quantities },
      };
      // The answer is the note as its own screen reads it; only its id is wanted here.
      const note = await firstValueFrom(
        this.http.post<{ id?: string }>(`${quotePath(companyId, id)}/delivery-notes`, body),
      );
      if (note.id === undefined) throw new Error('A delivery note came without its id.');
      return note.id;
    } catch (error) {
      throw refusedFor(
        error,
        new QuotesRefused(deliveryCodeOf(error), await formRefusalsIn(this.injector, error)),
      );
    }
  }

  /** Drafts the accepted quote wholly into a new invoice, which the answer names; 409 when it already stands. */
  async invoice(companyId: string, id: string): Promise<QuoteRow> {
    return this.step(companyId, id, 'invoice', null);
  }

  /**
   * Adds the accepted quote's lines to an open draft of its customer instead, which the answer names; 409 when the quote
   * already stands on an invoice or the draft is one no more.
   */
  async addToInvoice(companyId: string, id: string, invoiceId: string): Promise<QuoteRow> {
    return this.guard(
      async () =>
        toQuote(
          await firstValueFrom(
            this.http.post<QuoteQuoteRead>(
              `${quotePath(companyId, id)}/invoices/${encodeURIComponent(invoiceId)}`,
              null,
            ),
          ),
        ),
      undefined,
      'draft_gone',
    );
  }

  /** The drafts of this customer and establishment a quote could be added to (`InvoicesApi.openDraftsOf`). */
  async draftsOf(
    companyId: string,
    customerId: string,
    establishmentId: string | null,
  ): Promise<InvoiceDraftOption[]> {
    return this.guard(() => this.invoices.openDraftsOf(companyId, customerId, establishmentId));
  }

  /** Where the quote's PDF is downloaded from, with the session the browser already has. */
  pdfUrl(companyId: string, id: string): string {
    return `${quotePath(companyId, id)}/pdf`;
  }

  async attachments(companyId: string, id: string): Promise<QuoteAttachment[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<QuoteAttachmentQuoteAttachmentRead[]>(attachmentsPath(companyId, id)),
        )
      ).map(toAttachment),
    );
  }

  /** A multipart part named `file`, such as the signed copy; 422 for a file the API does not keep. */
  async attach(companyId: string, id: string, file: File): Promise<QuoteAttachment> {
    const body = new FormData();
    body.append('file', file, file.name);
    return this.guard(
      async () =>
        toAttachment(
          await firstValueFrom(
            this.http.post<QuoteAttachmentQuoteAttachmentRead>(
              attachmentsPath(companyId, id),
              body,
            ),
          ),
        ),
      'file_refused',
    );
  }

  async detach(companyId: string, id: string, attachmentId: string): Promise<void> {
    await this.guard(async () =>
      firstValueFrom(
        this.http.delete(`${attachmentsPath(companyId, id)}/${encodeURIComponent(attachmentId)}`),
      ),
    );
  }

  /** A file taken off put back where it was: 422 once the quote holds as many files as it may. */
  async restoreAttachment(companyId: string, id: string, attachmentId: string): Promise<void> {
    try {
      await firstValueFrom(
        this.http.post(
          `${attachmentsPath(companyId, id)}/${encodeURIComponent(attachmentId)}/restore`,
          null,
        ),
      );
    } catch (error) {
      throw refusedFor(
        error,
        new QuotesRefused(
          codeOf(error, 'files_full'),
          await restoreRefusalsIn(this.injector, error),
        ),
      );
    }
  }

  /** Where the browser opens a file: a same-origin address the session cookie reaches. */
  attachmentUrl(companyId: string, id: string, attachmentId: string): string {
    return `${attachmentsPath(companyId, id)}/${encodeURIComponent(attachmentId)}/content`;
  }

  private async step(
    companyId: string,
    id: string,
    action:
      | 'send'
      | 'accept'
      | 'refuse'
      | 'receiver'
      | 'take-answer-back'
      | 'cancel'
      | 'invoice'
      | 'duplicate',
    body: object | null,
  ): Promise<QuoteRow> {
    return this.guard(async () =>
      toQuote(
        await firstValueFrom(
          this.http.post<QuoteQuoteRead>(`${quotePath(companyId, id)}/${action}`, body),
        ),
      ),
    );
  }

  /**
   * `invalid` names what a 422 means here: a file refused when one was sent, else a field. `missing` names what a 404
   * does: the quote, or the draft its path ends with.
   */
  private async guard<T>(
    call: () => Promise<T>,
    invalid?: QuotesError,
    missing: QuotesError = 'not_found',
  ): Promise<T> {
    try {
      return await call();
    } catch (error) {
      throw refusedFor(
        error,
        new QuotesRefused(
          codeOf(error, invalid, missing),
          await formRefusalsIn(this.injector, error),
        ),
      );
    }
  }
}

function codeOf(
  error: unknown,
  invalid: QuotesError | undefined,
  missing: QuotesError = 'not_found',
): QuotesError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) return failureOf(error);
  switch (error.status) {
    case 404:
      return missing;
    case 409:
      return isRecordChanged(error.error) ? 'record_changed' : 'conflict';
    case 413:
      return 'file_refused';
    default:
      // « Facturer » while a deposit drawn from the quote is still a draft.
      if (refusedField(error) === 'deposits') return 'deposit_pending';
      if (invalid !== undefined) return unnamedRefusal(error, invalid);
      // A customer deactivated since the quote was started, named by the field the API refused.
      return refusedField(error) === 'customerId' ? 'customer_unavailable' : unnamedRefusal(error);
  }
}

/** A quote kept whole is named by the field the API refused; any other 422 is a quantity refused. */
function deliveryCodeOf(error: unknown): QuotesError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || error.status !== 422)
    return codeOf(error, undefined);
  const field = refusedField(error);
  return field === 'discountAmount' || field === 'deposits' ? 'delivery_whole' : 'delivery_refused';
}

/** An empty day is the API's own today, sent as no day at all. */
const day = (value: string): string | null => (typedText(value) === '' ? null : typedText(value));

const companyPath = (companyId: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}`;

const quotePath = (companyId: string, id?: string): string =>
  `${companyPath(companyId)}/quotes${id === undefined ? '' : `/${encodeURIComponent(id)}`}`;

const attachmentsPath = (companyId: string, id: string): string =>
  `${quotePath(companyId, id)}/attachments`;

/** Only what the search asks for: an absent parameter is the API's own default, never an empty one. */
function toSearchParams(search: QuoteSearch): HttpParams {
  let params = new HttpParams().set('page', search.page).set('itemsPerPage', search.itemsPerPage);
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  for (const status of search.status) params = params.append('status[]', status);
  params = narrowing(params, search);
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

function narrowing(params: HttpParams, search: QuoteSearch): HttpParams {
  let next = params;
  for (const id of search.customerIds) next = next.append('customerId[]', id);
  for (const [key, value] of Object.entries(search.intervals)) {
    next = next.set(apiRangeKey(key), value);
  }
  return next;
}

/** The chips narrow by status themselves, and a count has no page or order. */
function toCountParams(search: QuoteSearch): HttpParams {
  let params = new HttpParams();
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  return narrowing(params, search);
}

function toQuote(raw: QuoteQuoteRead | QuoteJsonldQuoteRead): QuoteRow {
  return {
    id: raw.id ?? '',
    version: raw.version ?? 0,
    number: raw.number ?? null,
    status: QUOTE_STATUSES.find((status) => status === raw.status) ?? 'draft',
    // An answer that does not say it offers the cancel: none hides an action.
    offersCancel: raw.offersCancel !== false,
    expired: raw.expired ?? false,
    invoiced: raw.invoiced ?? false,
    customerId: raw.customerId ?? '',
    recordedCustomerName: raw.customerSnapshot?.name ?? null,
    customerName: raw.customerName ?? '',
    establishmentId: raw.establishmentId ?? null,
    issueDate: raw.issueDate ?? null,
    validUntil: raw.validUntil ?? null,
    answeredOn: raw.answeredOn ?? null,
    refusalReason: raw.refusalReason ?? null,
    receivedBy: raw.receivedBy?.name
      ? { name: raw.receivedBy.name, contactId: raw.receivedBy.contactId ?? null }
      : null,
    receiverRule: raw.receiverRule ?? null,
    invoiceId: raw.invoiceId ?? null,
    deposits: (raw.deposits ?? []).map(({ invoiceId, number, status, total, stands }) => ({
      invoiceId,
      number: number ?? null,
      status,
      total,
      stands,
    })),
    deliveryNotes: (raw.deliveryNotes ?? []).map(({ deliveryNoteId, number, status }) => ({
      deliveryNoteId,
      number: number ?? null,
      status,
    })),
    delivery: raw.delivery ?? 'none',
    deliveries: (raw.lines ?? []).map((line) => ({
      lineId: line.id ?? '',
      description: line.description ?? line.productName ?? '',
      quantity: line.quantity,
      onNotes: line.onNotes ?? '0',
      delivered: line.delivered ?? '0',
      alreadyOut: line.alreadyOut ?? '0',
      left: leftOf(leftOf(line.quantity, line.onNotes ?? '0'), line.alreadyOut ?? '0'),
    })),
    attachmentCount: raw.attachmentCount ?? 0,
    customerReference: raw.customerReference ?? null,
    notesPrinted: raw.notesPrinted ?? null,
    notesInternal: raw.notesInternal ?? null,
    discountAmount: raw.discountAmount ?? null,
    lines: (raw.lines ?? []).map((line) => ({
      productId: line.productId ?? null,
      description: line.description ?? '',
      quantity: line.quantity,
      unitId: line.unitId ?? '',
      unitPriceNet: line.unitPriceNet ?? '',
      discountRate: line.discountRate ?? null,
      discountAmount: line.discountAmount ?? null,
      taxComponentIds: [...(line.taxComponentIds ?? [])],
      sourceDeliveryNoteLineId: null,
      sourceLeft: null,
      productReference: line.productReference ?? null,
      productName: line.productName ?? null,
      productTracking: null,
      lotCode: null,
      returned: false,
      takesGoodsBack: false,
      deductsInvoiceId: null,
      section: null,
      creditedLineId: null,
      givesDiscountBack: false,
      leftWithLineId: null,
      alreadyOut: false,
      alreadyOutQuantity: null,
      leftWithInvoice: null,
      net: line.net ?? '',
    })),
    subtotalNet: raw.subtotalNet ?? '0',
    documentDiscount: raw.documentDiscount ?? '0',
    savings: raw.savings ?? '0',
    taxes: (raw.taxes ?? []).map(({ code, rate, base, amount }) => ({ code, rate, base, amount })),
    totalTax: raw.totalTax ?? '0',
    total: raw.total ?? '0',
  };
}

function toBody(input: QuoteInput): QuoteWriteBody {
  return {
    ...input,
    lines: input.lines.map((line) => ({ ...line, taxComponentIds: [...line.taxComponentIds] })),
  };
}

function toUnit({
  id,
  code,
  name,
  decimals,
}: NonNullable<QuoteOptionsQuoteOptionsRead['units']>[number]): UnitOption {
  return { id, code, name, decimals };
}

function toTax(tax: NonNullable<QuoteOptionsQuoteOptionsRead['taxes']>[number]): TaxOption {
  return {
    id: tax.id,
    code: tax.code,
    name: tax.name,
    kind: tax.kind,
    family: tax.family,
    rate: tax.rate,
    amount: tax.amount,
    threshold: tax.threshold,
    isDefault: tax.isDefault,
  };
}

function toOptions(raw: QuoteOptionsQuoteOptionsRead): InvoiceOptions {
  return {
    currency: raw.currency ?? '',
    currencyScale: raw.currencyScale ?? 2,
    establishments: (raw.establishments ?? []).map(({ id, code, name, isDefault, isActive }) => ({
      id,
      code,
      name,
      isDefault,
      isActive,
    })),
    units: (raw.units ?? []).map(toUnit),
    retiredUnits: (raw.retiredUnits ?? []).map(toUnit),
    taxes: (raw.taxes ?? []).map(toTax),
    retiredTaxes: (raw.retiredTaxes ?? []).map(toTax),
    // A quote states no category of operations: the invoice it becomes does, when it is issued.
    operationCategory: false,
    lineDiscountAmountEntry: raw.lineDiscountAmountEntry === 'per_unit' ? 'per_unit' : 'per_line',
  };
}

function toAttachment(raw: QuoteAttachmentQuoteAttachmentRead): QuoteAttachment {
  return {
    id: raw.id ?? '',
    name: raw.name ?? '',
    mime: raw.mime ?? '',
    size: raw.size ?? 0,
    createdAt: raw.createdAt ?? '',
  };
}
