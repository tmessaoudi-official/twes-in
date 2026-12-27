// SPDX-License-Identifier: AGPL-3.0-or-later

import type { StatusTone } from '../shared/theme/accent-theme';
import { type LifecycleStage, tonesOf } from '../shared/theme/lifecycle-tones';
import type { ProductTracking } from '../products/products-types';
import type { Receiver, ReceiverChoice, ReceiverRule } from '../shared/receivers/receiver';

/** Why the API refused, as the orders screens translate it. */
export type PurchasesError =
  | 'network'
  | 'not_found'
  /** The order is no longer in the state the step needs: sent, received or closed since it was read. */
  | 'conflict'
  /** Saved over a version someone else saved since: nothing was saved, and what they saved is to be merged. */
  | 'record_changed'
  | 'invalid'
  /** The vendor was retired since the order was started. */
  | 'vendor_unavailable';

export type PurchaseOrderStatus =
  'draft' | 'sent' | 'partly_received' | 'received' | 'closed' | 'cancelled';

/** The sorts the API answers; the total is worked out per row and is not a column it can order by. */
export type PurchaseOrderSortKey = 'number' | 'vendor' | 'issueDate' | 'expectedOn' | 'status';

export const PURCHASE_ORDER_STATUSES: readonly PurchaseOrderStatus[] = [
  'draft',
  'sent',
  'partly_received',
  'received',
  'closed',
  'cancelled',
];

/**
 * What a list or a header shows: a sent or partly received order whose expected day and the company's days of grace
 * have passed reads « En retard », which the API works out and does not store, and finds and counts as one more value of
 * the list's status filter.
 */
export type PurchaseOrderShownStatus = PurchaseOrderStatus | 'late';
export const PURCHASE_ORDER_SHOWN_STATUSES: readonly PurchaseOrderShownStatus[] = [
  'draft',
  'sent',
  'partly_received',
  'late',
  'received',
  'closed',
  'cancelled',
];

/**
 * Where each status stands (design direction § 1.1): a draft is not started, a sent order is under way, one partly
 * received waits for the rest, a late one is an alarm, a received or closed one is done and a cancelled one withdrawn.
 */
export const PURCHASE_ORDER_STATUS_STAGES: Readonly<
  Record<PurchaseOrderShownStatus, LifecycleStage>
> = {
  draft: 'not-started',
  sent: 'under-way',
  partly_received: 'needs-action',
  late: 'alarm',
  received: 'done',
  closed: 'done',
  cancelled: 'withdrawn',
};

export const PURCHASE_ORDER_STATUS_TONES: Readonly<Record<PurchaseOrderShownStatus, StatusTone>> =
  tonesOf(PURCHASE_ORDER_STATUS_STAGES);

/** Whether goods may still be received against an order in this state. */
export function receivable(status: PurchaseOrderStatus): boolean {
  return status === 'sent' || status === 'partly_received';
}

export interface PurchaseOrderLine {
  /** What a receipt names the line by. */
  id: string;
  productId: string;
  /** The product's reference as the line was written. */
  productReference: string;
  /** How the product's stock is told apart today, so a receipt knows whether to name a lot. */
  productTracking: ProductTracking | null;
  description: string | null;
  /** A decimal string with three decimals. */
  quantity: string;
  unitId: string;
  /** The unit's code, C62 for a piece, and its name as the company has it. */
  unitCode: string;
  unitName: string;
  /** What one unit should cost, four decimals; null when unknown or withheld from whoever may not read costs. */
  unitPriceNet: string | null;
  /** The line's net at the currency's scale; null when its price is. */
  net: string | null;
  /** The vendor's own code for the product; null when it has none, or withheld from whoever may not read costs. */
  vendorCode: string | null;
  received: string;
  outstanding: string;
  /** What a receipt may still bring: what is outstanding, plus the company's tolerance above what was ordered. */
  receivable: string;
}

export interface PurchaseOrderLineInput {
  /** The saved line this one stands for, which keeps a price its writer may not read; left out for a new line. */
  id?: string;
  productId: string;
  description: string | null;
  quantity: string;
  /** Left null by whoever may not read costs, which keeps the price a cost reader set. */
  unitPriceNet: string | null;
}

export interface ReceiptLine {
  orderLineId: string;
  locationId: string;
  quantity: string;
  lotCode: string | null;
  lotExpiresOn: string | null;
  /** Null when none was given, or withheld from whoever may not read costs. */
  unitCost: string | null;
}

export interface Receipt {
  id: string;
  receivedOn: string;
  /** When it was cancelled, its goods taken off the shelves and expected again; null while it stands. */
  cancelledAt: string | null;
  supplierReference: string | null;
  /** Who of the shop received the goods, as the receipt copied them; null while nobody is named. */
  receivedBy: Receiver | null;
  /** A member received them whose account was deleted since: the name is forgotten, said as the journal says it. */
  receivedByDeletedAccount: boolean;
  lines: ReceiptLine[];
}

export interface PurchaseOrderRow {
  id: string;
  /** The version read, which a revision sends back; one saved since is refused as `record_changed`. */
  version: number;
  /** Null until the order is sent. */
  number: string | null;
  status: PurchaseOrderStatus;
  vendorId: string;
  /** Who the order goes to: the vendor's name as a draft last read it, or the day the order was sent. */
  vendorName: string;
  /** The vendor's number as the order recorded it when sent; null for a draft. */
  recordedVendorNumber: string | null;
  establishmentId: string | null;
  issueDate: string | null;
  expectedOn: string | null;
  /** Still awaited past its expected day and the company's days of grace, as the API says. */
  late: boolean;
  remarksPrinted: string | null;
  notesInternal: string | null;
  lines: PurchaseOrderLine[];
  /** At the currency's scale; null when a line's price is unknown or withheld. */
  totalNet: string | null;
  /** The decimals the currency is written with: a price shows at it, finer only when the price itself is. */
  currencyScale: number;
  /** Oldest first. */
  receipts: Receipt[];
  /** Who received the order's goods, each receipt's receiver once in the order they came; null for nobody. */
  receivers: string | null;
  /** Whether the company's receipts name who received; null on a list, which records no receipt. */
  receiverRule: ReceiverRule | null;
  /**
   * Whether its reader may download the printed order: always a cost reader, and the others without its prices when
   * the company lets them, so the screen offers only what the PDF answers.
   */
  printable: boolean;
  /**
   * Whether a draft offers its cancel beside its delete: false only for a draft nothing names, where the company offers
   * it once a delete would be refused (document.drafts_offer_cancel); true on what is no draft.
   */
  offersCancel: boolean;
}

export interface PurchaseOrderInput {
  vendorId: string;
  /** Null: the company's default establishment. */
  establishmentId: string | null;
  expectedOn: string | null;
  remarksPrinted: string | null;
  notesInternal: string | null;
  lines: PurchaseOrderLineInput[];
}

export interface PurchaseOrderSearch {
  /** Numbered from 1. */
  page: number;
  itemsPerPage: number;
  /** Words found in the number or the vendor's name; empty finds all. */
  q: string;
  /** Statuses the order may hold, OR'd; none lists every one. */
  status: readonly PurchaseOrderShownStatus[];
  vendorIds: readonly string[];
  /** The ends of the intervals, by `issueDate.from`, `expectedOn.to`: each already valid. */
  intervals: Readonly<Record<string, string>>;
  order: { key: PurchaseOrderSortKey; direction: 'asc' | 'desc' } | null;
}

export interface PurchaseOrderStatusCounts {
  all: number;
  statuses: Record<PurchaseOrderShownStatus, number>;
}

/** One vendor as the order's picker answers it. */
export interface VendorOption {
  id: string;
  number: string;
  name: string;
  /** Whether a new order may still name it. */
  active: boolean;
}

/** One product as the line's picker answers it: what a line starts from. */
export interface ProductOption {
  id: string;
  reference: string;
  name: string;
  unitId: string;
  /** That unit as the company names it, which a line not yet saved shows beside its quantity. */
  unitName: string;
  tracking: ProductTracking;
  /** Whether it is goods: a product an order names may since have become a service, which no new line takes. */
  goods: boolean;
  active: boolean;
  /** What it costs today, the line's price unless the person types another; null for whoever may not read costs. */
  costPrice: string | null;
}

/** A place a receipt may put goods, naming the one it sits under so its path can be written out. */
export interface ReceivingPlace {
  id: string;
  parentId: string | null;
  code: string;
  name: string;
  isDefault: boolean;
}

/** Where a receipt of an order is offered to put its goods, and whether its cost's effect is the person's to say. */
export interface Receiving {
  places: ReceivingPlace[];
  /** Each line's place unless the person says otherwise, by order line id. */
  homes: Readonly<Record<string, string>>;
  asksCostBasis: boolean;
}

/** What a receipt's cost does to the products' cost, where the person says it: the average left, or this cost. */
export type CostBasis = 'average' | 'last';

export interface ReceiptInput {
  receivedOn: string;
  supplierReference: string | null;
  apply: CostBasis | null;
  lines: ReceiptLine[];
  /** A member (in the choice's contact slot) or a name typed; null for nobody. */
  receivedBy: ReceiverChoice | null;
}
