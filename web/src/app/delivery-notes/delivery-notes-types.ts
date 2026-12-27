// SPDX-License-Identifier: AGPL-3.0-or-later

import type { StatusTone } from '../shared/theme/accent-theme';
import { type LifecycleStage, tonesOf } from '../shared/theme/lifecycle-tones';
import type { ProductTracking } from '../products/products-types';
import type { Receiver, ReceiverChoice, ReceiverRule } from '../shared/receivers/receiver';

/** Why the API refused, as the delivery notes screens translate it. */
export type DeliveryNotesError =
  | 'network'
  | 'not_found'
  /** The draft invoice the notes were to be added to is gone; the notes themselves are there. */
  | 'draft_gone'
  | 'conflict'
  /** Saved over a version someone else saved since: nothing was saved, and what they saved is to be merged. */
  | 'record_changed'
  | 'invalid'
  | 'customer_unavailable';

export type DeliveryNoteStatus = 'draft' | 'validated' | 'delivered' | 'cancelled' | 'invoiced';
/** The sorts the API answers; the total is worked out per row and is not a column it can order by. */
export type DeliveryNoteSortKey = 'number' | 'customer' | 'issueDate' | 'deliveryDate' | 'status';

export type { InvoiceDraftOption } from '../invoices/invoices-types';

/** Why a selected note stays off the invoice, as the API says it. */
export type InvoicingSkipReason =
  | 'not_found'
  | 'draft'
  | 'cancelled'
  | 'invoiced'
  | 'nothing_left'
  | 'other_customer'
  | 'other_establishment'
  | 'other_tax_basis';

/** One selected note, and whether invoicing the selection takes it. */
export interface InvoicingCheckRow {
  id: string;
  number: string | null;
  customerName: string | null;
  included: boolean;
  reason: InvoicingSkipReason | null;
}

/**
 * What invoicing the selected notes would do, before it runs: how many invoices the ones taken make (one per customer
 * and establishment where the company invoices each), and whose invoice they make when it is one.
 */
export interface InvoicingCheck {
  rows: readonly InvoicingCheckRow[];
  included: number;
  skipped: number;
  invoices: number;
  customerId: string | null;
  establishmentId: string | null;
}

/** What of a delivery note is still to invoice, line by line in the note's own order: the API's decimal strings. */
export interface DeliveryNoteLeft {
  lines: { lineId: string; quantity: string; invoiced: string; left: string }[];
}

/** What delivering a note would do to its customer's credit limit (docs/SPEC.md § 7): the API's decimal strings. */
export interface DeliveryNoteCredit {
  /** Zero is no limit. */
  limit: string;
  owed: string;
  noteTotal: string;
  afterDelivery: string;
  /** Still to deliver, a limit is set and `afterDelivery` passes it: the API decides, in exact decimals. */
  over: boolean;
}

/** What each status chip of the list would show under the same search, as the API counted it. */
export interface DeliveryNoteStatusCounts {
  all: number;
  statuses: Record<DeliveryNoteStatus, number>;
}

/** One page of the delivery notes list as the API searches, narrows and sorts it (docs/SPEC.md § 7). */
export interface DeliveryNoteSearch {
  /** Numbered from 1. */
  page: number;
  itemsPerPage: number;
  /** Words found in the number, the customer's reference, or the customer the note recorded; empty finds all. */
  q: string;
  /** Statuses the note may hold, OR'd; none lists every one. */
  status: readonly DeliveryNoteStatus[];
  customerIds: readonly string[];
  /** The ends of the intervals, by `issueDate.from`, `deliveryDate.to`: each already valid. */
  intervals: Readonly<Record<string, string>>;
  order: { key: DeliveryNoteSortKey; direction: 'asc' | 'desc' } | null;
}

export const DELIVERY_NOTE_STATUSES: readonly DeliveryNoteStatus[] = [
  'draft',
  'validated',
  'delivered',
  'cancelled',
  'invoiced',
];

/**
 * Where each status stands (design direction § 1.1): a draft is not started, a validated note under way, a delivered one
 * waits to be invoiced, an invoiced one is done and a cancelled one withdrawn. The badge's tone derives from it.
 */
export const DELIVERY_NOTE_STATUS_STAGES: Readonly<Record<DeliveryNoteStatus, LifecycleStage>> = {
  draft: 'not-started',
  validated: 'under-way',
  delivered: 'needs-action',
  invoiced: 'done',
  cancelled: 'withdrawn',
};

export const DELIVERY_NOTE_STATUS_TONES: Readonly<Record<DeliveryNoteStatus, StatusTone>> = tonesOf(
  DELIVERY_NOTE_STATUS_STAGES,
);

export type TaxFamily = 'vat' | 'levy' | 'stamp' | 'withholding';

export interface PostalAddress {
  line1: string | null;
  line2: string | null;
  postalCode: string | null;
  city: string | null;
  countryCode: string | null;
}

export interface DeliveryNoteLine {
  productId: string | null;
  description: string;
  /** A decimal string, "2" or "1.5", never finer than its unit counts. */
  quantity: string;
  unitId: string;
  /** A decimal string with up to four decimals. */
  unitPriceNet: string;
  taxComponentIds: string[];
  /**
   * The product's reference and name as they read today, which is what lets the line be shown without the catalogue.
   * Both null for a line naming no product. Read only: the API fills them and ignores them on the way back.
   */
  productReference: string | null;
  productName: string | null;
  /** How the product's stock is told apart today; null for a line naming no product. Read only. */
  productTracking: ProductTracking | null;
  /** The lot or serial handed over, for a product tracked by one. */
  lotCode: string | null;
  /**
   * The accepted quote's line this line delivers, which bills it at the price and discount the customer accepted;
   * absent or null for a line of the note's own. Sent back as read, so a revision keeps the link.
   */
  sourceQuoteLineId?: string | null;
  /**
   * The issued invoice's line whose goods this line hands over: that invoice billed them and took them out of stock,
   * so the line moves no stock and is never invoiced. Absent or null otherwise; sent back as read on a revision.
   */
  sourceInvoiceLineId?: string | null;
  /** The discount its quote's or its invoice's line gives, which its net counts: a rate, or this line's part of an amount. */
  discountRate: string | null;
  discountAmount: string | null;
  /** The line's net amount at the currency's scale, computed by the API on every read. */
  net: string;
}

export type DeliveryNoteLineInput = Omit<
  DeliveryNoteLine,
  'discountRate' | 'discountAmount' | 'net' | 'productReference' | 'productName' | 'productTracking'
>;

export interface TaxTotal {
  code: string;
  rate: string;
  base: string;
  amount: string;
}

/** An invoice taking lines of a note, which the note links to; a draft has no number yet. */
export interface CarryingInvoice {
  invoiceId: string;
  number: string | null;
  status: 'draft' | 'issued' | 'partially_paid' | 'paid';
}

/** The quote a note delivers, as the note names it: by its number, which a sent quote always has. */
export interface DeliveredQuote {
  quoteId: string;
  number: string | null;
}

/** The issued invoice whose goods a note hands over, as the note names it: by its number. */
export interface DeliveredInvoice {
  invoiceId: string;
  number: string | null;
}

/** Whether the note hands over an issued invoice's goods, which that invoice billed: such a note is never invoiced. */
export function deliversInvoice(note: Pick<DeliveryNoteRow, 'lines'> | null | undefined): boolean {
  return (note?.lines ?? []).some((line) => (line.sourceInvoiceLineId ?? '') !== '');
}

/**
 * Invoiced at the counter before the goods left: nothing says they have, and the day expected is not the day they came.
 * What the note's page and the list say instead of a delivery day.
 */
export function invoicedUndelivered(
  note: Pick<DeliveryNoteRow, 'status' | 'deliveredAt'>,
): boolean {
  return note.status === 'invoiced' && note.deliveredAt === null;
}

export interface DeliveryNoteRow {
  id: string;
  /** The version read, which a revision sends back; one saved since is refused as `record_changed`. */
  version: number;
  /** Null until the note is validated. */
  number: string | null;
  status: DeliveryNoteStatus;
  /**
   * Whether a draft offers its cancel beside its delete: false only for a draft nothing names, where the company offers
   * it once a delete would be refused (document.drafts_offer_cancel); true on what is no draft.
   */
  offersCancel: boolean;
  customerId: string;
  establishmentId: string | null;
  /** The customer's name as the note recorded it when validated; null for a draft, which has recorded nothing. */
  recordedCustomerName: string | null;
  /** The customer as it reads TODAY, so a form shows who the note is for without the company's whole book. */
  customerName: string;
  issueDate: string | null;
  /** The day expected, or once delivered the company's day the goods arrived. */
  deliveryDate: string | null;
  /** When the goods arrived, in UTC; null until delivered. */
  deliveredAt: string | null;
  deliveryAddress: PostalAddress;
  customerReference: string | null;
  remarksPrinted: string | null;
  notesInternal: string | null;
  lines: DeliveryNoteLine[];
  subtotalNet: string;
  taxes: TaxTotal[];
  totalTax: string;
  total: string;
  /** The invoices carrying the note, oldest first; none when the person may not open invoices. */
  invoices: CarryingInvoice[];
  /** The accepted quote the note delivers lines of; null when it delivers none, or the person may not open quotes. */
  quote: DeliveredQuote | null;
  /** The issued invoice whose goods it hands over; null when none, or the person may not open invoices. */
  invoice: DeliveredInvoice | null;
  /** Who received the goods, as the note copied them; null while nobody is named. */
  receivedBy: Receiver | null;
  /**
   * Whether the customer's notes name who received: never, when wished, or always at the delivery; null on a row of the
   * list, which does not read it.
   */
  receiverRule: ReceiverRule | null;
}

export interface DeliveryNoteInput {
  customerId: string;
  establishmentId: string | null;
  deliveryDate: string | null;
  deliveryAddress: PostalAddress;
  customerReference: string | null;
  remarksPrinted: string | null;
  notesInternal: string | null;
  lines: DeliveryNoteLineInput[];
  /** Who will receive the goods, as chosen; sent back as read, the note keeps them as it copied them. */
  receivedBy: ReceiverChoice | null;
}

export interface EstablishmentOption {
  id: string;
  code: string;
  name: string;
  isDefault: boolean;
  /** Switched off, it is offered to no other document than those naming it. */
  isActive: boolean;
}

/**
 * One customer as this form's picker answers it. Narrower than the invoices' row of the same name, deliberately: a
 * delivery note charges nothing, so a discount and document taxes are not its business.
 */
export interface CustomerOption {
  id: string;
  number: string;
  name: string;
  /** The tax families the customer's regime refuses on a line. */
  excludedFamilies: TaxFamily[];
  /** Where its goods go: its delivery address, else its billing one, which « Adresse du client » copies. */
  deliveryAddress: PostalAddress;
}

/** One product as the picker answers it: what a line starts from. */
export interface ProductOption {
  id: string;
  reference: string;
  name: string;
  unitId: string;
  unitPriceNet: string;
  defaultTaxComponentIds: string[];
  /** Whether a line of it names the lot or serial handed over. */
  tracking: ProductTracking;
  /** Whether a new line may name it: a product switched off is read by id alone, for what already names it. */
  active: boolean;
  /** The product's main photo, which the line's picker shows beside its words; null when it has none. */
  mainPhotoId: string | null;
}

export interface UnitOption {
  id: string;
  code: string;
  name: string;
  decimals: number;
}

export interface LineTaxOption {
  id: string;
  code: string;
  name: string;
  family: 'vat' | 'levy';
  rate: string;
  entersVatBase: boolean;
  /** One of the company's line defaults, which a new line naming no product starts from. */
  isDefault: boolean;
}

/**
 * What the delivery note form offers: the company's currency, its active establishments, units and line taxes — what
 * is small, bounded and needed all at once. The customers and the products are asked for a few at a time through the
 * two pickers instead.
 */
export interface DeliveryNoteOptions {
  currency: string;
  currencyScale: number;
  establishments: EstablishmentOption[];
  units: UnitOption[];
  /** The units switched off since, which a line written before still names; never offered to another. */
  retiredUnits: UnitOption[];
  taxes: LineTaxOption[];
  /** The taxes switched off since, which a document written before is still charged; never offered to another. */
  retiredTaxes: LineTaxOption[];
}
