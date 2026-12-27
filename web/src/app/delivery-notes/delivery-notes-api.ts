// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpContext, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import { firstValueFrom } from 'rxjs';
import type {
  ApiCompaniesCompanyIddeliveryNotesGetCollectionResponse,
  DeliveryNoteDeliveryNoteDeliverValidationDeliveryNoteDeliver as DeliveryNoteDeliveryNoteDeliver,
  DeliveryNoteDeliveryNoteRead,
  DeliveryNoteDocumentPreviewDocumentPreviewValidationDeliveryNoteWrite as DeliveryNoteDocumentPreview,
  DeliveryNoteDeliveryNoteWriteRecordReviseValidationDeliveryNoteWriteRecordRevise as DeliveryNoteDeliveryNoteRevise,
  DeliveryNoteDeliveryNoteWriteValidationDeliveryNoteWrite as DeliveryNoteDeliveryNoteWrite,
  DeliveryNoteJsonldDeliveryNoteRead,
  DeliveryNoteNextNumberDeliveryNoteNextNumberRead,
  DeliveryNoteCustomerPickDeliveryNoteCustomerPickRead,
  DeliveryNoteOptionsDeliveryNoteOptionsRead,
  DeliveryNoteProductPickDeliveryNoteProductPickRead,
  DeliveryNoteCreditDeliveryNoteCreditRead,
  DeliveryNoteDeliveryNoteReceiveValidationDeliveryNoteReceive as DeliveryNoteDeliveryNoteReceive,
  DeliveryNoteReceiverPickDeliveryNoteReceiverPickRead,
  DeliveryNoteLeftDeliveryNoteLeftRead,
  DeliveryNoteStatusCountsDeliveryNoteStatusCountsRead,
  InvoiceFromDeliveryNotesInvoiceFromDeliveryNotesWriteValidationInvoiceFromDeliveryNotesWrite as InvoiceFromDeliveryNotesInvoiceFromDeliveryNotesWrite,
  InvoiceFromDeliveryNotesInvoiceResourceInvoiceReadValidationInvoiceFromDeliveryNotesWrite as InvoiceFromDeliveryNotesInvoiceResourceInvoiceRead,
  InvoicingCheckInvoicingCheckReadValidationInvoicingCheckWrite as InvoicingCheckRead,
  InvoicingCheckInvoicingCheckWriteValidationInvoicingCheckWrite as InvoicingCheckWrite,
  InvoicesFromDeliveryNotesInvoicesFromDeliveryNotesReadValidationInvoicesFromDeliveryNotesWrite as InvoicesFromDeliveryNotesRead,
  InvoicesFromDeliveryNotesInvoicesFromDeliveryNotesWriteValidationInvoicesFromDeliveryNotesWrite as InvoicesFromDeliveryNotesWrite,
} from '../api/types.gen';
import type { PreviewBody } from '../shared/documents/document-figures';
import type { ReceiverChoice, ReceiverContact } from '../shared/receivers/receiver';
import { isRecordChanged } from '../shared/errors/record-changed';
import { SILENT } from '../shared/feedback/activity-interceptor';
import { type ExportFormat, exportAddress } from '../shared/list/export-address';
import { apiRangeKey } from '../shared/list/list-filters';
import type { ListPage } from '../shared/list/list-types';
import { type PickAsked, pickRows } from '../shared/form/pick-api';
import {
  DELIVERY_NOTE_STATUSES,
  type DeliveryNoteInput,
  type DeliveryNoteOptions,
  type DeliveryNoteRow,
  type DeliveryNoteSearch,
  type DeliveryNoteCredit,
  type DeliveryNoteLeft,
  type DeliveryNoteStatusCounts,
  type DeliveryNotesError,
  type CustomerOption,
  type LineTaxOption,
  type ProductOption,
  type InvoiceDraftOption,
  type InvoicingCheck,
  type UnitOption,
} from './delivery-notes-types';
import { InvoicesApi, refusedField } from '../invoices/invoices-api';
import { trackingOf } from '../products/products-types';
import { refusedFor } from '../shared/errors/said-already';
import { SHORT_SALE_CONFIRMED } from '../inventory/short-sales';
import { typedText } from '../shared/form/typed-text';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/** Thrown when the API refuses; carries the code the UI translates. */
export class DeliveryNotesRefused extends Error {
  /** `refusals`: each field a 422 named, with why, which the form says under it. */
  constructor(
    readonly code: DeliveryNotesError | UnknownRefusal,
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(codeText(code));
  }
}

const LINE_TAX_FAMILIES: readonly LineTaxOption['family'][] = ['vat', 'levy'];

/** The HTTP edge of the delivery notes feature: the only code here that knows endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class DeliveryNotesApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);
  private readonly invoices = inject(InvoicesApi);

  /**
   * The number a draft would carry if it were validated now, said on the question before validating; null when it
   * cannot be said (the note is no longer a draft, or its establishment cannot number it today), which validating then
   * says.
   */
  async nextNumber(companyId: string, id: string): Promise<string | null> {
    try {
      const answer = await firstValueFrom(
        this.http.get<DeliveryNoteNextNumberDeliveryNoteNextNumberRead>(
          `${companyPath(companyId)}/delivery-notes/${encodeURIComponent(id)}/next-number`,
        ),
      );
      return answer.number;
    } catch (error) {
      if (error instanceof HttpErrorResponse && error.status === 409) return null;
      throw refusedFor(error, new DeliveryNotesRefused(codeOf(error)));
    }
  }

  /** What the note form offers: the currency, and the active establishments, units and line taxes. */
  async options(companyId: string): Promise<DeliveryNoteOptions> {
    return this.guard(async () =>
      toOptions(
        await firstValueFrom(
          this.http.get<DeliveryNoteOptionsDeliveryNoteOptionsRead>(
            `${companyPath(companyId)}/delivery-note-options`,
          ),
        ),
      ),
    );
  }

  /**
   * The few customers or products a person means, or — given ids — exactly the records a note already names, whether
   * or not they are still offered. The catalogue is never read whole.
   */
  async pickCustomers(companyId: string, asked: PickAsked): Promise<CustomerOption[]> {
    return this.guard(async () => {
      const rows = await pickRows<DeliveryNoteCustomerPickDeliveryNoteCustomerPickRead>(
        this.http,
        `${companyPath(companyId)}/delivery-note-options/customers`,
        asked,
      );
      return rows.map((customer) => ({
        id: customer.id ?? '',
        number: customer.number,
        name: customer.name,
        excludedFamilies: [...customer.excludedFamilies],
        deliveryAddress: { ...customer.deliveryAddress },
      }));
    });
  }

  async pickProducts(companyId: string, asked: PickAsked): Promise<ProductOption[]> {
    return this.guard(async () => {
      const rows = await pickRows<DeliveryNoteProductPickDeliveryNoteProductPickRead>(
        this.http,
        `${companyPath(companyId)}/delivery-note-options/products`,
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

  /** One page of the company's delivery notes, searched, narrowed and sorted by the API. */
  async notes(companyId: string, search: DeliveryNoteSearch): Promise<ListPage<DeliveryNoteRow>> {
    return this.guard(async () => {
      const page = await firstValueFrom(
        this.http.get<ApiCompaniesCompanyIddeliveryNotesGetCollectionResponse>(
          notePath(companyId),
          {
            headers: { Accept: 'application/ld+json' },
            params: toSearchParams(search),
          },
        ),
      );
      if (page.totalItems === undefined)
        throw new Error('A page of delivery notes came without its total.');
      return { rows: page.member.map(toNote), total: page.totalItems };
    });
  }

  /** Where the delivery notes the search finds are downloaded as a file, every page of them. */
  exportUrl(companyId: string, search: DeliveryNoteSearch, format: ExportFormat): string {
    return exportAddress(companyId, 'delivery-notes', toSearchParams(search), format);
  }

  /** What of the note is still to invoice, line by line: what the company's invoices already take, drafts included. */
  async left(companyId: string, id: string): Promise<DeliveryNoteLeft> {
    return this.guard(async () => {
      const left = await firstValueFrom(
        this.http.get<DeliveryNoteLeftDeliveryNoteLeftRead>(`${notePath(companyId, id)}/left`),
      );
      if (left.lines === undefined) throw new Error('A note came without what is left of it.');
      return { lines: left.lines.map((line) => ({ ...line })) };
    });
  }

  /** What delivering the note would do to its customer's credit limit. */
  async credit(companyId: string, id: string): Promise<DeliveryNoteCredit> {
    return this.guard(async () => {
      const credit = await firstValueFrom(
        this.http.get<DeliveryNoteCreditDeliveryNoteCreditRead>(
          `${notePath(companyId, id)}/credit`,
        ),
      );
      if (credit.limit === undefined || credit.over === undefined)
        throw new Error('A credit position came without its figures.');
      return {
        limit: credit.limit,
        owed: credit.owed ?? '0',
        noteTotal: credit.noteTotal ?? '0',
        afterDelivery: credit.afterDelivery ?? '0',
        over: credit.over,
      };
    });
  }

  /** What each status chip would list under the list's words and customer. */
  async statusCounts(
    companyId: string,
    search: DeliveryNoteSearch,
  ): Promise<DeliveryNoteStatusCounts> {
    return this.guard(async () => {
      const counts = await firstValueFrom(
        this.http.get<DeliveryNoteStatusCountsDeliveryNoteStatusCountsRead>(
          `${companyPath(companyId)}/delivery-note-status-counts`,
          { params: toCountParams(search) },
        ),
      );
      if (counts.all === undefined || counts.statuses === undefined)
        throw new Error('Status counts came without their figures.');
      return { all: counts.all, statuses: { ...counts.statuses } };
    });
  }

  async note(companyId: string, id: string): Promise<DeliveryNoteRow> {
    return this.guard(async () =>
      toNote(
        await firstValueFrom(this.http.get<DeliveryNoteDeliveryNoteRead>(notePath(companyId, id))),
      ),
    );
  }

  /** 422 naming what the API refused. */
  async create(companyId: string, input: DeliveryNoteInput): Promise<DeliveryNoteRow> {
    return this.guard(async () =>
      toNote(
        await firstValueFrom(
          this.http.post<DeliveryNoteDeliveryNoteRead>(notePath(companyId), toBody(input)),
        ),
      ),
    );
  }

  /**
   * 409 once the note is no longer a draft; `version` is the one the form was opened at, and a later one saved
   * elsewhere answers `record_changed`.
   */
  async revise(
    companyId: string,
    id: string,
    input: DeliveryNoteInput,
    version: number | null,
  ): Promise<DeliveryNoteRow> {
    const body: DeliveryNoteDeliveryNoteRevise = { ...toBody(input), version };
    return this.guard(async () =>
      toNote(
        await firstValueFrom(
          this.http.put<DeliveryNoteDeliveryNoteRead>(notePath(companyId, id), body),
        ),
      ),
    );
  }

  /**
   * What the body would come to if it were saved, a new note's or the draft's, kept nowhere: asked as typing rests, so
   * quietly, without the activity bar.
   */
  async preview(
    companyId: string,
    id: string | null,
    input: DeliveryNoteInput,
  ): Promise<PreviewBody> {
    const path =
      id === null ? `${notePath(companyId)}/preview` : `${notePath(companyId, id)}/preview`;
    return this.guard(async () =>
      firstValueFrom(
        this.http.post<DeliveryNoteDocumentPreview>(path, toBody(input), {
          context: new HttpContext().set(SILENT, true),
        }),
      ),
    );
  }

  /**
   * Numbers a draft; 409 when it is not one or its establishment cannot number it, 422 without lines or on a line
   * taking more than the stock recorded, unless the company lets that be confirmed and `confirmedShort` says it was.
   */
  async validate(companyId: string, id: string, confirmedShort = false): Promise<DeliveryNoteRow> {
    return this.step(companyId, id, 'validate', null, confirmedShort);
  }

  /**
   * Numbers a draft and marks it delivered today, both or neither; refused as `validate` refuses. Who received is the
   * draft's, or the one given, which its print then names.
   */
  async validateAndDeliver(
    companyId: string,
    id: string,
    receivedBy: ReceiverChoice | null = null,
    confirmedShort = false,
  ): Promise<DeliveryNoteRow> {
    const body: DeliveryNoteDeliveryNoteReceive = { receivedBy };
    return this.step(companyId, id, 'validate-and-deliver', body, confirmedShort);
  }

  /**
   * Marks a validated note delivered, or records the goods of one invoiced before they left, at a moment written on the company's clock (`YYYY-MM-DDTHH:MM`), or now when
   * it is left out; received by whoever is given, else whoever the draft named.
   */
  async deliver(
    companyId: string,
    id: string,
    delivered: string | null,
    receivedBy: ReceiverChoice | null = null,
  ): Promise<DeliveryNoteRow> {
    const body: DeliveryNoteDeliveryNoteDeliver = { delivered, receivedBy };
    return this.step(companyId, id, 'deliver', body);
  }

  /** Who received a numbered note's goods, put right, or nobody; its issued print stays as it was. */
  async correctReceiver(
    companyId: string,
    id: string,
    receivedBy: ReceiverChoice | null,
  ): Promise<DeliveryNoteRow> {
    const body: DeliveryNoteDeliveryNoteReceive = { receivedBy };
    return this.step(companyId, id, 'receiver', body);
  }

  /** The customer's contacts a note offers to name who received, under the note's own permission. */
  async receivers(companyId: string, customerId: string): Promise<ReceiverContact[]> {
    return this.guard(async () => {
      const rows = await firstValueFrom(
        this.http.get<DeliveryNoteReceiverPickDeliveryNoteReceiverPickRead[]>(
          `${companyPath(companyId)}/delivery-note-options/customers/${customerId}/receivers`,
        ),
      );
      return rows.map((row) => ({ contactId: row.contactId ?? '', name: row.name }));
    });
  }

  async cancel(companyId: string, id: string): Promise<DeliveryNoteRow> {
    return this.step(companyId, id, 'cancel', null);
  }

  /** A copy as a new draft, whatever the note's state; the answer is the copy. */
  async duplicate(companyId: string, id: string): Promise<DeliveryNoteRow> {
    return this.step(companyId, id, 'duplicate', null);
  }

  /** What invoicing the selected notes would do with each, checked by the API before it runs; nothing changes. */
  async invoicingCheck(
    companyId: string,
    deliveryNoteIds: readonly string[],
    invoiceId: string | null = null,
  ): Promise<InvoicingCheck> {
    return this.guard(async () => {
      const body: InvoicingCheckWrite = { deliveryNoteIds: [...deliveryNoteIds], invoiceId };
      const check = await firstValueFrom(
        this.http.post<InvoicingCheckRead>(
          `${companyPath(companyId)}/invoices/from-delivery-notes/check`,
          body,
        ),
      );
      if (
        check.rows === undefined ||
        check.included === undefined ||
        check.skipped === undefined ||
        check.invoices === undefined
      )
        throw new Error('An invoicing check came without its rows.');
      return {
        rows: check.rows.map((row) => ({
          id: row.id,
          number: row.number,
          customerName: row.customerName,
          included: row.outcome === 'included',
          reason: row.reason,
        })),
        included: check.included,
        skipped: check.skipped,
        invoices: check.invoices,
        customerId: check.customerId ?? null,
        establishmentId: check.establishmentId ?? null,
      };
    });
  }

  /**
   * Drafts an invoice from validated or delivered notes of one customer and establishment, and answers its id; 409
   * when a note is not validated or delivered or is already on an invoice, 422 when the notes cannot share one.
   */
  async invoice(
    companyId: string,
    deliveryNoteIds: readonly string[],
    quantities?: Readonly<Record<string, string>>,
    intoDraftId?: string,
  ): Promise<string> {
    const body: InvoiceFromDeliveryNotesInvoiceFromDeliveryNotesWrite = {
      deliveryNoteIds: [...deliveryNoteIds],
      ...(quantities === undefined ? {} : { quantities: { ...quantities } }),
    };
    return this.guard(
      async () => {
        const draft = await firstValueFrom(
          this.http.post<InvoiceFromDeliveryNotesInvoiceResourceInvoiceRead>(
            intoDraftId === undefined
              ? `${companyPath(companyId)}/invoices/from-delivery-notes`
              : `${companyPath(companyId)}/invoices/${encodeURIComponent(intoDraftId)}/delivery-notes`,
            body,
          ),
        );
        return draft.id ?? '';
      },
      intoDraftId === undefined ? 'not_found' : 'draft_gone',
    );
  }

  /**
   * Drafts one invoice for each customer and establishment the notes name, where the company invoices each, and answers
   * their ids in the order of each one's first note; 422 on notes of two customers where it invoices the first alone.
   */
  async invoiceEach(companyId: string, deliveryNoteIds: readonly string[]): Promise<string[]> {
    const body: InvoicesFromDeliveryNotesWrite = { deliveryNoteIds: [...deliveryNoteIds] };
    return this.guard(async () => {
      const drafts = await firstValueFrom(
        this.http.post<InvoicesFromDeliveryNotesRead>(
          `${companyPath(companyId)}/invoices/from-delivery-notes/each`,
          body,
        ),
      );
      if (drafts.invoiceIds === undefined) throw new Error('The drafts came without their ids.');
      return drafts.invoiceIds;
    });
  }

  /** The drafts of this customer and establishment the note could be added to (`InvoicesApi.openDraftsOf`). */
  async draftsOf(
    companyId: string,
    customerId: string,
    establishmentId: string | null,
  ): Promise<InvoiceDraftOption[]> {
    return this.guard(() => this.invoices.openDraftsOf(companyId, customerId, establishmentId));
  }

  /** Where a note's PDF is downloaded from, with the session the browser already has. */
  pdfUrl(companyId: string, id: string): string {
    return `${notePath(companyId, id)}/pdf`;
  }

  /** The delivered note printed again, who received and when, under « Copie — livrée le … ». */
  deliveredCopyUrl(companyId: string, id: string): string {
    return `${notePath(companyId, id)}/pdf/delivered`;
  }

  private async step(
    companyId: string,
    id: string,
    action: 'validate' | 'validate-and-deliver' | 'deliver' | 'receiver' | 'cancel' | 'duplicate',
    body: DeliveryNoteDeliveryNoteDeliver | DeliveryNoteDeliveryNoteReceive | null,
    confirmedShort = false,
  ): Promise<DeliveryNoteRow> {
    const params = confirmedShort
      ? new HttpParams().set(...SHORT_SALE_CONFIRMED)
      : new HttpParams();
    return this.guard(async () =>
      toNote(
        await firstValueFrom(
          this.http.post<DeliveryNoteDeliveryNoteRead>(
            `${notePath(companyId, id)}/${action}`,
            body,
            { params },
          ),
        ),
      ),
    );
  }

  /** `missing` names what a 404 means here: the note, or the draft its path names. */
  private async guard<T>(
    call: () => Promise<T>,
    missing: DeliveryNotesError = 'not_found',
  ): Promise<T> {
    try {
      return await call();
    } catch (error) {
      throw refusedFor(
        error,
        new DeliveryNotesRefused(
          codeOf(error, missing),
          await formRefusalsIn(this.injector, error),
        ),
      );
    }
  }
}

function codeOf(
  error: unknown,
  missing: DeliveryNotesError = 'not_found',
): DeliveryNotesError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  switch (error.status) {
    case 404:
      return missing;
    case 409:
      return isRecordChanged(error.error) ? 'record_changed' : 'conflict';
    default:
      // A customer deactivated since the note was started, named by the field the API refused.
      return refusedField(error) === 'customerId' ? 'customer_unavailable' : unnamedRefusal(error);
  }
}

const companyPath = (companyId: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}`;

const notePath = (companyId: string, id?: string): string =>
  `${companyPath(companyId)}/delivery-notes${id === undefined ? '' : `/${encodeURIComponent(id)}`}`;

/** Only what the search asks for: an absent parameter is the API's own default, never an empty one. */
function toSearchParams(search: DeliveryNoteSearch): HttpParams {
  let params = new HttpParams().set('page', search.page).set('itemsPerPage', search.itemsPerPage);
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  for (const status of search.status) params = params.append('status[]', status);
  params = narrowing(params, search);
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

/** What narrows a list whatever the status: the customers and the ends of the intervals, as the API names them. */
function narrowing(params: HttpParams, search: DeliveryNoteSearch): HttpParams {
  let next = params;
  for (const id of search.customerIds) next = next.append('customerId[]', id);
  for (const [key, value] of Object.entries(search.intervals)) {
    next = next.set(apiRangeKey(key), value);
  }
  return next;
}

/** The chips narrow by status themselves, and a count has no page or order. */
function toCountParams(search: DeliveryNoteSearch): HttpParams {
  let params = new HttpParams();
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  return narrowing(params, search);
}

function toNote(
  raw: DeliveryNoteDeliveryNoteRead | DeliveryNoteJsonldDeliveryNoteRead,
): DeliveryNoteRow {
  return {
    id: raw.id ?? '',
    version: raw.version ?? 0,
    number: raw.number ?? null,
    status: DELIVERY_NOTE_STATUSES.find((status) => status === raw.status) ?? 'draft',
    // An answer that does not say it offers the cancel: none hides an action.
    offersCancel: raw.offersCancel !== false,
    customerId: raw.customerId ?? '',
    establishmentId: raw.establishmentId ?? null,
    recordedCustomerName: raw.customerSnapshot?.name ?? null,
    customerName: raw.customerName ?? '',
    issueDate: raw.issueDate ?? null,
    deliveryDate: raw.deliveryDate ?? null,
    deliveredAt: raw.deliveredAt ?? null,
    deliveryAddress: {
      line1: raw.deliveryAddressLine1 ?? null,
      line2: raw.deliveryAddressLine2 ?? null,
      postalCode: raw.deliveryPostalCode ?? null,
      city: raw.deliveryCity ?? null,
      countryCode: raw.deliveryCountryCode ?? null,
    },
    customerReference: raw.customerReference ?? null,
    remarksPrinted: raw.remarksPrinted ?? null,
    notesInternal: raw.notesInternal ?? null,
    lines: (raw.lines ?? []).map((line) => ({
      productId: line.productId ?? null,
      description: line.description ?? '',
      quantity: line.quantity,
      unitId: line.unitId ?? '',
      unitPriceNet: line.unitPriceNet ?? '',
      taxComponentIds: (line.taxComponentIds ?? []).filter(
        (id): id is string => typeof id === 'string',
      ),
      productReference: line.productReference ?? null,
      productName: line.productName ?? null,
      productTracking: line.productTracking == null ? null : trackingOf(line.productTracking),
      lotCode: line.lotCode ?? null,
      sourceQuoteLineId: line.sourceQuoteLineId ?? null,
      sourceInvoiceLineId: line.sourceInvoiceLineId ?? null,
      discountRate: line.discountRate ?? null,
      discountAmount: line.discountAmount ?? null,
      net: line.net ?? '',
    })),
    subtotalNet: raw.subtotalNet ?? '0',
    taxes: (raw.taxes ?? []).map((tax) => ({
      code: tax.code,
      rate: tax.rate,
      base: tax.base,
      amount: tax.amount,
    })),
    totalTax: raw.totalTax ?? '0',
    total: raw.total ?? '0',
    invoices: (raw.invoices ?? []).map((invoice) => ({
      invoiceId: invoice.invoiceId,
      number: invoice.number,
      status: invoice.status,
    })),
    quote: raw.quote ? { quoteId: raw.quote.quoteId, number: raw.quote.number ?? null } : null,
    invoice: raw.invoice
      ? { invoiceId: raw.invoice.invoiceId, number: raw.invoice.number ?? null }
      : null,
    receivedBy: raw.receivedBy?.name
      ? { name: raw.receivedBy.name, contactId: raw.receivedBy.contactId ?? null }
      : null,
    receiverRule: raw.receiverRule ?? null,
  };
}

function toBody(input: DeliveryNoteInput): DeliveryNoteDeliveryNoteWrite {
  const { deliveryAddress, lines, ...rest } = input;
  return {
    ...rest,
    deliveryAddressLine1: deliveryAddress.line1,
    deliveryAddressLine2: deliveryAddress.line2,
    deliveryPostalCode: deliveryAddress.postalCode,
    deliveryCity: deliveryAddress.city,
    deliveryCountryCode: deliveryAddress.countryCode,
    lines: lines.map((line) => ({ ...line, taxComponentIds: [...line.taxComponentIds] })),
  };
}

function toUnit({
  id,
  code,
  name,
  decimals,
}: NonNullable<DeliveryNoteOptionsDeliveryNoteOptionsRead['units']>[number]): UnitOption {
  return { id, code, name, decimals };
}

/** A line's tax, or nothing for one of a family no line carries. */
function toTaxes(
  tax: NonNullable<DeliveryNoteOptionsDeliveryNoteOptionsRead['taxes']>[number],
): LineTaxOption[] {
  const { id, code, name, rate, entersVatBase, isDefault } = tax;
  const family = LINE_TAX_FAMILIES.find((known) => known === tax.family);
  return family === undefined ? [] : [{ id, code, name, family, rate, entersVatBase, isDefault }];
}

function toOptions(raw: DeliveryNoteOptionsDeliveryNoteOptionsRead): DeliveryNoteOptions {
  return {
    currency: raw.currency ?? '',
    currencyScale: raw.currencyScale ?? 2,
    establishments: (raw.establishments ?? []).map((establishment) => ({
      id: establishment.id,
      code: establishment.code,
      name: establishment.name,
      isDefault: establishment.isDefault,
      isActive: establishment.isActive,
    })),
    units: (raw.units ?? []).map(toUnit),
    retiredUnits: (raw.retiredUnits ?? []).map(toUnit),
    taxes: (raw.taxes ?? []).flatMap(toTaxes),
    retiredTaxes: (raw.retiredTaxes ?? []).flatMap(toTaxes),
  };
}
