// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import { firstValueFrom } from 'rxjs';
import type {
  ApiCompaniesCompanyIdpurchaseOrdersGetCollectionResponse,
  GoodsReceiptGoodsReceiptWriteValidationGoodsReceiptWrite as GoodsReceiptWrite,
  GoodsReceiptPurchaseOrderResourcePurchaseOrderReadValidationGoodsReceiptWrite as GoodsReceiptAnswer,
  PurchaseOrderJsonldPurchaseOrderRead,
  PurchaseOrderNextNumberPurchaseOrderNextNumberRead,
  PurchaseOrderProductPickPurchaseOrderProductPickRead,
  PurchaseOrderPurchaseOrderRead,
  PurchaseOrderPurchaseOrderWriteRecordReviseValidationPurchaseOrderWriteRecordReviseWritable as PurchaseOrderRevise,
  PurchaseOrderPurchaseOrderWriteValidationPurchaseOrderWriteWritable as PurchaseOrderWrite,
  PurchaseOrderReceivingPurchaseOrderReceivingRead,
  PurchaseOrderStatusCountsPurchaseOrderStatusCountsRead,
  PurchaseOrderVendorPickPurchaseOrderVendorPickRead,
  GoodsReceiptGoodsReceiptReceiveValidationGoodsReceiptReceive as GoodsReceiptReceive,
  GoodsReceiptPurchaseOrderResourcePurchaseOrderReadValidationGoodsReceiptReceive as GoodsReceiptCorrected,
  GoodsReceiptPurchaseOrderResourcePurchaseOrderRead as GoodsReceiptCancelled,
  PurchaseReceiverPickPurchaseReceiverPickRead,
} from '../api/types.gen';
import type { ReceiverChoice, ReceiverContact, ReceiverRule } from '../shared/receivers/receiver';
import { isRecordChanged } from '../shared/errors/record-changed';
import { type PickAsked, pickRows } from '../shared/form/pick-api';
import { apiRangeKey } from '../shared/list/list-filters';
import type { ListPage } from '../shared/list/list-types';
import { refusedField } from '../invoices/invoices-api';
import { trackingOf } from '../products/products-types';
import {
  PURCHASE_ORDER_STATUSES,
  type ProductOption,
  type PurchaseOrderInput,
  type PurchaseOrderRow,
  type PurchaseOrderSearch,
  type PurchaseOrderStatusCounts,
  type PurchasesError,
  type ReceiptInput,
  type Receiving,
  type VendorOption,
} from './purchases-types';
import { refusedFor } from '../shared/errors/said-already';
import { typedText } from '../shared/form/typed-text';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/** Thrown when the API refuses; carries the code the UI translates and, for a 422, the field it named. */
export class PurchasesRefused extends Error {
  constructor(
    readonly code: PurchasesError | UnknownRefusal,
    /** `vendorId`, `lines`, `lines[2].lotCode`…: what the API refused, when it named it. */
    readonly field: string | null = null,
    /** Each field a 422 named, with why, which the form says under it. */
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(codeText(code));
  }
}

/** The HTTP edge of the orders to vendors: the only code here that knows endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class PurchasesApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  /** One page of the company's orders, searched, narrowed and sorted by the API. */
  async orders(
    companyId: string,
    search: PurchaseOrderSearch,
  ): Promise<ListPage<PurchaseOrderRow>> {
    return this.guard(async () => {
      const page = await firstValueFrom(
        this.http.get<ApiCompaniesCompanyIdpurchaseOrdersGetCollectionResponse>(
          orderPath(companyId),
          {
            headers: { Accept: 'application/ld+json' },
            params: toSearchParams(search),
          },
        ),
      );
      if (page.totalItems === undefined)
        throw new Error('A page of purchase orders came without its total.');
      return { rows: page.member.map(toOrder), total: page.totalItems };
    });
  }

  /** What each status chip would list under the list's words and vendors. */
  async statusCounts(
    companyId: string,
    search: PurchaseOrderSearch,
  ): Promise<PurchaseOrderStatusCounts> {
    return this.guard(async () => {
      const counts = await firstValueFrom(
        this.http.get<PurchaseOrderStatusCountsPurchaseOrderStatusCountsRead>(
          `${companyPath(companyId)}/purchase-order-status-counts`,
          { params: toCountParams(search) },
        ),
      );
      if (counts.all === undefined || counts.statuses === undefined)
        throw new Error('Status counts came without their figures.');
      return { all: counts.all, statuses: { ...counts.statuses } };
    });
  }

  /**
   * The few vendors or products a person means, or — given ids — exactly the records an order already names, whether
   * or not they are still offered.
   */
  async pickVendors(companyId: string, asked: PickAsked): Promise<VendorOption[]> {
    return this.guard(async () => {
      const rows = await pickRows<PurchaseOrderVendorPickPurchaseOrderVendorPickRead>(
        this.http,
        `${companyPath(companyId)}/purchase-order-options/vendors`,
        asked,
      );
      return rows.map((vendor) => ({
        id: vendor.id ?? '',
        number: vendor.number,
        name: vendor.name,
        active: vendor.active,
      }));
    });
  }

  async pickProducts(companyId: string, asked: PickAsked): Promise<ProductOption[]> {
    return this.guard(async () => {
      const rows = await pickRows<PurchaseOrderProductPickPurchaseOrderProductPickRead>(
        this.http,
        `${companyPath(companyId)}/purchase-order-options/products`,
        asked,
      );
      return rows.map((product) => ({
        id: product.id ?? '',
        reference: product.reference,
        name: product.name,
        unitId: product.unitId,
        unitName: product.unitName,
        tracking: trackingOf(product.tracking),
        goods: product.goods,
        active: product.active,
        costPrice: product.costPrice,
      }));
    });
  }

  async order(companyId: string, id: string): Promise<PurchaseOrderRow> {
    return this.guard(async () =>
      toOrder(
        await firstValueFrom(
          this.http.get<PurchaseOrderPurchaseOrderRead>(orderPath(companyId, id)),
        ),
      ),
    );
  }

  /** Where an order's PDF is downloaded from, with the session the browser already has. */
  pdfUrl(companyId: string, id: string): string {
    return `${orderPath(companyId, id)}/pdf`;
  }

  /** A draft; 422 naming what the API refused. */
  async create(companyId: string, input: PurchaseOrderInput): Promise<PurchaseOrderRow> {
    const body: PurchaseOrderWrite = toBody(input);
    return this.guard(async () =>
      toOrder(
        await firstValueFrom(
          this.http.post<PurchaseOrderPurchaseOrderRead>(orderPath(companyId), body),
        ),
      ),
    );
  }

  /**
   * 409 once the order is no longer a draft; `version` is the one the form was opened at, and a later one saved
   * elsewhere answers `record_changed`.
   */
  async revise(
    companyId: string,
    id: string,
    input: PurchaseOrderInput,
    version: number | null,
  ): Promise<PurchaseOrderRow> {
    const body: PurchaseOrderRevise = { ...toBody(input), version };
    return this.guard(async () =>
      toOrder(
        await firstValueFrom(
          this.http.put<PurchaseOrderPurchaseOrderRead>(orderPath(companyId, id), body),
        ),
      ),
    );
  }

  /**
   * The number a draft would carry if it were sent now, said on the question before sending; null when it cannot be
   * said (the order is no longer a draft, or its establishment cannot number it today), which sending then says.
   */
  async nextNumber(companyId: string, id: string): Promise<string | null> {
    return this.guard(async () => {
      try {
        const answer = await firstValueFrom(
          this.http.get<PurchaseOrderNextNumberPurchaseOrderNextNumberRead>(
            `${companyPath(companyId)}/purchase-orders/${encodeURIComponent(id)}/next-number`,
          ),
        );
        return answer.number;
      } catch (error) {
        if (error instanceof HttpErrorResponse && error.status === 409) return null;
        throw error;
      }
    });
  }

  /** Numbers a draft and records the vendor as it reads now; 409 when it is not a draft, 422 without lines. */
  async send(companyId: string, id: string): Promise<PurchaseOrderRow> {
    return this.step(companyId, id, 'send');
  }

  /** Ends an order short: what came stays, nothing more is expected. */
  async close(companyId: string, id: string): Promise<PurchaseOrderRow> {
    return this.step(companyId, id, 'close');
  }

  /** Withdraws an order nothing came against yet. */
  async cancel(companyId: string, id: string): Promise<PurchaseOrderRow> {
    return this.step(companyId, id, 'cancel');
  }

  /** A copy as a new draft, whatever the order's state; the answer is the copy. */
  async duplicate(companyId: string, id: string): Promise<PurchaseOrderRow> {
    return this.step(companyId, id, 'duplicate');
  }

  /** Where the order's goods are offered to go, read with the right to receive alone. */
  async receiving(companyId: string, id: string): Promise<Receiving> {
    return this.guard(async () => {
      const raw = await firstValueFrom(
        this.http.get<PurchaseOrderReceivingPurchaseOrderReceivingRead>(
          `${orderPath(companyId, id)}/receiving`,
        ),
      );
      if (raw.places === undefined || raw.homes === undefined)
        throw new Error('The receiving answer came without its places.');
      return {
        places: raw.places.map((place) => ({ ...place })),
        homes: Object.fromEntries(raw.homes.map((home) => [home.orderLineId, home.locationId])),
        asksCostBasis: raw.asksCostBasis === true,
      };
    });
  }

  /**
   * Goods that came against the order, put on the shelves when the answer, the order as it now stands, comes back; a
   * line the stock refuses refuses the whole receipt, and the 422 names it.
   */
  async receive(companyId: string, id: string, input: ReceiptInput): Promise<PurchaseOrderRow> {
    const body: GoodsReceiptWrite = {
      receivedOn: input.receivedOn,
      supplierReference: input.supplierReference,
      apply: input.apply,
      lines: input.lines.map((line) => ({ ...line })),
      receivedBy: toReceivedBy(input.receivedBy),
    };
    return this.guard(async () =>
      toOrder(
        await firstValueFrom(
          this.http.post<GoodsReceiptAnswer>(`${orderPath(companyId, id)}/receipts`, body),
        ),
      ),
    );
  }

  /** Who received a receipt's goods, put right, or nobody; 404 for a receipt of another order, 422 under the field. */
  async correctReceiver(
    companyId: string,
    id: string,
    receiptId: string,
    receivedBy: ReceiverChoice | null,
  ): Promise<PurchaseOrderRow> {
    const body: GoodsReceiptReceive = { receivedBy: toReceivedBy(receivedBy) };
    return this.guard(async () =>
      toOrder(
        await firstValueFrom(
          this.http.post<GoodsReceiptCorrected>(
            `${orderPath(companyId, id)}/receipts/${encodeURIComponent(receiptId)}/receiver`,
            body,
          ),
        ),
      ),
    );
  }

  /**
   * A receipt recorded by mistake: its goods leave the shelves and are expected again; 409 naming the goods counted or
   * gone since, or a receipt cancelled already.
   */
  async cancelReceipt(companyId: string, id: string, receiptId: string): Promise<PurchaseOrderRow> {
    return this.guard(async () =>
      toOrder(
        await firstValueFrom(
          this.http.post<GoodsReceiptCancelled>(
            `${orderPath(companyId, id)}/receipts/${encodeURIComponent(receiptId)}/cancel`,
            {},
          ),
        ),
      ),
    );
  }

  /** The company's members a receipt offers as receivers, the person asking first, each in the shared contact shape. */
  async receivers(companyId: string): Promise<ReceiverContact[]> {
    return this.guard(async () => {
      const members = await firstValueFrom(
        this.http.get<PurchaseReceiverPickPurchaseReceiverPickRead[]>(
          `${companyPath(companyId)}/purchase-order-options/receivers`,
        ),
      );
      return members.map((member) => ({ contactId: member.memberId ?? '', name: member.name }));
    });
  }

  private async step(
    companyId: string,
    id: string,
    action: 'send' | 'close' | 'cancel' | 'duplicate',
  ): Promise<PurchaseOrderRow> {
    return this.guard(async () =>
      toOrder(
        await firstValueFrom(
          this.http.post<PurchaseOrderPurchaseOrderRead>(
            `${orderPath(companyId, id)}/${action}`,
            null,
          ),
        ),
      ),
    );
  }

  private async guard<T>(call: () => Promise<T>): Promise<T> {
    try {
      return await call();
    } catch (error) {
      throw refusedFor(
        error,
        new PurchasesRefused(
          codeOf(error),
          error instanceof HttpErrorResponse ? refusedField(error) : null,
          await formRefusalsIn(this.injector, error),
        ),
      );
    }
  }
}

function codeOf(error: unknown): PurchasesError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  switch (error.status) {
    case 404:
      return 'not_found';
    case 409:
      return isRecordChanged(error.error) ? 'record_changed' : 'conflict';
    default:
      // A vendor retired since the order was started, named by the field the API refused.
      return refusedField(error) === 'vendorId' ? 'vendor_unavailable' : unnamedRefusal(error);
  }
}

const companyPath = (companyId: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}`;

const orderPath = (companyId: string, id?: string): string =>
  `${companyPath(companyId)}/purchase-orders${id === undefined ? '' : `/${encodeURIComponent(id)}`}`;

/** Only what the search asks for: an absent parameter is the API's own default, never an empty one. */
function toSearchParams(search: PurchaseOrderSearch): HttpParams {
  let params = new HttpParams().set('page', search.page).set('itemsPerPage', search.itemsPerPage);
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  for (const status of search.status) params = params.append('status[]', status);
  params = narrowing(params, search);
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

/** What narrows a list whatever the status: the vendors and the ends of the intervals, as the API names them. */
function narrowing(params: HttpParams, search: PurchaseOrderSearch): HttpParams {
  let next = params;
  for (const id of search.vendorIds) next = next.append('vendorId[]', id);
  for (const [key, value] of Object.entries(search.intervals)) {
    next = next.set(apiRangeKey(key), value);
  }
  return next;
}

/** The chips narrow by status themselves, and a count has no page or order. */
function toCountParams(search: PurchaseOrderSearch): HttpParams {
  let params = new HttpParams();
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  return narrowing(params, search);
}

function toOrder(
  raw:
    | PurchaseOrderPurchaseOrderRead
    | PurchaseOrderJsonldPurchaseOrderRead
    | GoodsReceiptAnswer
    | GoodsReceiptCorrected
    | GoodsReceiptCancelled,
): PurchaseOrderRow {
  return {
    id: raw.id ?? '',
    version: raw.version ?? 0,
    number: raw.number ?? null,
    status: PURCHASE_ORDER_STATUSES.find((status) => status === raw.status) ?? 'draft',
    vendorId: raw.vendorId ?? '',
    vendorName: raw.vendorName ?? '',
    recordedVendorNumber: raw.vendorSnapshot?.number ?? null,
    establishmentId: raw.establishmentId ?? null,
    issueDate: raw.issueDate ?? null,
    expectedOn: raw.expectedOn ?? null,
    late: raw.late ?? false,
    remarksPrinted: raw.remarksPrinted ?? null,
    notesInternal: raw.notesInternal ?? null,
    lines: (raw.lines ?? []).map((line) => ({
      id: line.id ?? '',
      productId: line.productId,
      productReference: line.productReference ?? '',
      productTracking: line.productTracking == null ? null : trackingOf(line.productTracking),
      description: line.description ?? null,
      quantity: line.quantity,
      unitId: line.unitId ?? '',
      unitCode: line.unitCode ?? '',
      unitName: line.unitName ?? '',
      unitPriceNet: line.unitPriceNet ?? null,
      net: line.net ?? null,
      vendorCode: line.vendorCode ?? null,
      received: line.received ?? '0',
      outstanding: line.outstanding ?? line.quantity,
      receivable: line.receivable ?? line.outstanding ?? line.quantity,
    })),
    totalNet: raw.totalNet ?? null,
    currencyScale: raw.currencyScale ?? 2,
    receipts: (raw.receipts ?? []).map((receipt) => ({
      id: receipt.id,
      receivedOn: receipt.receivedOn,
      supplierReference: receipt.supplierReference,
      receivedBy:
        receipt.receivedBy == null
          ? null
          : { name: receipt.receivedBy.name, contactId: receipt.receivedBy.memberId ?? null },
      receivedByDeletedAccount: receipt.receivedByDeletedAccount,
      cancelledAt: receipt.cancelledAt ?? null,
      lines: receipt.lines.map((line) => ({ ...line })),
    })),
    receivers: raw.receivers ?? null,
    receiverRule: RECEIVER_RULES.find((rule) => rule === raw.receiverRule) ?? null,
    printable: raw.printable === true,
    // An answer that does not say it offers the cancel: none hides an action.
    offersCancel: raw.offersCancel !== false,
  };
}

const RECEIVER_RULES: readonly ReceiverRule[] = ['off', 'optional', 'required'];

/**
 * A receipt's receiver as the API takes it: the member picked (which the shared field holds as a contact), or the name
 * typed. A receipt adds nobody to any list, so the shared field's « add to contacts » is never sent.
 */
function toReceivedBy(
  choice: ReceiverChoice | null,
): { memberId: string } | { name: string } | null {
  if (choice === null) return null;
  if (choice.contactId !== null) return { memberId: choice.contactId };
  return choice.name === null ? null : { name: choice.name };
}

function toBody(input: PurchaseOrderInput): PurchaseOrderWrite {
  return {
    vendorId: input.vendorId,
    establishmentId: input.establishmentId,
    expectedOn: input.expectedOn,
    remarksPrinted: input.remarksPrinted,
    notesInternal: input.notesInternal,
    lines: input.lines.map((line) => ({ ...line })),
  };
}
