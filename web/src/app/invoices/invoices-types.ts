// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ProductTracking } from '../products/products-types';
import type { StatusTone } from '../shared/theme/accent-theme';
import { type LifecycleStage, tonesOf } from '../shared/theme/lifecycle-tones';
import type { Receiver, ReceiverChoice, ReceiverRule } from '../shared/receivers/receiver';

/** Why the API refused, as the invoices screens translate it. */
export type InvoicesError =
  | 'network'
  | 'not_found'
  /** A cheque or traite stepped on after it was deleted; its invoice is there. */
  | 'instrument_gone'
  | 'conflict'
  /** Saved over a version someone else saved since: nothing was saved, and what they saved is to be merged. */
  | 'record_changed'
  | 'invalid'
  | 'excess_to'
  | 'customer_unavailable'
  | 'period_closed'
  /** Issuing asked what the operations are, which neither a choice nor the lines' products said. */
  | 'missing_operation_category'
  /** A deposit came to more than its quote leaves once the quote's issued deposits are charged. */
  | 'deposit_beyond_quote'
  /** « Livrer » refused a quantity: more than is left of its line of goods. */
  | 'delivery_refused'
  | MentionDatumError
  | PartyIdentityError;

/** A legal mention issuing could not fill, by the setting that fills it (docs/SPEC.md § 7, 2026-09-21 18:30). */
export type MentionDatumError =
  'missing_late_payment_rate' | 'missing_exemption_reference' | 'missing_mention';

/** A party the invoice must name as the law asks, missing what the law asks of it: issuing waits for its profile. */
export type PartyIdentityError = 'missing_seller_identity' | 'missing_customer_identity';

/** Where the part of a credit note that was already paid goes: kept to the customer's credit, or paid back. */
export type CreditExcessTo = 'balance' | 'refund';

/** The two Factur-X files of an issued document: the EN 16931 XML alone, or embedded in its PDF as PDF/A-3. */
export type FacturXFormat = 'pdf' | 'xml';

/**
 * Why the API writes no Factur-X: a draft, a company outside the presets it serves, prices holding their tax, data EN 16931 asks for, or a file
 * the PDF engine made with violations left.
 */
export type FacturXRefusalCode =
  | 'not_issued'
  | 'preset_not_supported'
  | 'prices_include_tax'
  | 'incomplete_document'
  | 'pdf_not_conformant';

/** One datum a document lacks, by its code, with what the screen needs to say which line or field. */
export interface FacturXGap {
  code: string;
  params: Readonly<Record<string, string | number | readonly string[]>>;
}

export type FacturXAnswer =
  | { kind: 'file'; file: Blob; filename: string }
  | {
      kind: 'refused';
      code: FacturXRefusalCode;
      params: Readonly<Record<string, string | number>>;
      gaps: readonly FacturXGap[];
    };

export type InvoiceType = 'invoice' | 'credit_note';
/**
 * The kind a list shows and filters by: the type, with a facture d'acompte told apart from an invoice, since its VAT
 * fell due when it was paid and the final invoice gives it back.
 */
export type InvoiceKind = 'invoice' | 'deposit' | 'credit_note';

export function kindOf(invoice: { type: InvoiceType; deposit: boolean }): InvoiceKind {
  if (invoice.type === 'credit_note') return 'credit_note';
  return invoice.deposit ? 'deposit' : 'invoice';
}

export type InvoiceStatus = 'draft' | 'issued' | 'partially_paid' | 'paid' | 'cancelled';
export const INVOICE_STATUSES: readonly InvoiceStatus[] = [
  'draft',
  'issued',
  'partially_paid',
  'paid',
  'cancelled',
];

/**
 * What a list shows for a document: its status, except that an issued or partly paid invoice whose due day has passed
 * reads as overdue (docs/SPEC.md § 7, 2026-09-16). Overdue is still worked out on screen for the row that is shown,
 * and the API answers it as a status to narrow by, against the company's own day, so that a filtered list is a page
 * of what matches rather than a page filtered after the fact.
 */
export type InvoiceShownStatus = InvoiceStatus | 'overdue';
export const INVOICE_SHOWN_STATUSES: readonly InvoiceShownStatus[] = [
  'draft',
  'issued',
  'overdue',
  'partially_paid',
  'paid',
  'cancelled',
];

/**
 * Where each status stands (design direction § 1.1): a draft not started, an issued document under way, one partly paid
 * waiting on the person, a paid one done, a cancelled one withdrawn, one overdue alarming. The tones derive from it.
 */
export const INVOICE_STATUS_STAGES: Readonly<Record<InvoiceShownStatus, LifecycleStage>> = {
  draft: 'not-started',
  issued: 'under-way',
  partially_paid: 'needs-action',
  paid: 'done',
  cancelled: 'withdrawn',
  overdue: 'alarm',
};

export const INVOICE_STATUS_TONES: Readonly<Record<InvoiceShownStatus, StatusTone>> =
  tonesOf(INVOICE_STATUS_STAGES);

export type TaxFamily = 'vat' | 'levy' | 'stamp' | 'withholding';

export interface InvoiceLine {
  productId: string | null;
  description: string;
  /** A decimal string, "2" or "1.5", never finer than its unit counts. */
  quantity: string;
  unitId: string;
  /** A decimal string with up to four decimals. */
  unitPriceNet: string;
  /** A percentage with up to three decimals; null for none. */
  discountRate: string | null;
  /** The discount as an amount taken off the whole line, in place of a rate; null for none. Never both. */
  discountAmount: string | null;
  taxComponentIds: string[];
  /** The delivery note line this line invoices; a revision may keep or drop it, never add one. */
  sourceDeliveryNoteLineId: string | null;
  /**
   * On a draft invoice's line taken from a delivery note: the most it may invoice, what the note line delivered less
   * what the company's other invoices take (docs/SPEC.md § 7, audit 2026-10-06 A-16). Null otherwise. Read only.
   */
  sourceLeft: string | null;
  /**
   * The product's reference and name as they read today, which is what lets the line be shown without the catalogue.
   * Both null for a line naming no product, or one whose product has since been deleted. Read only: the API fills
   * them from the product the line names and ignores them on the way back.
   */
  productReference: string | null;
  productName: string | null;
  /** How the product's stock is told apart today; null for a line naming no product. Read only. */
  productTracking: ProductTracking | null;
  /** The lot or serial sold, for a product tracked by one (docs/SPEC.md § 7, 2026-09-24 12:40 row 5). */
  lotCode: string | null;
  /** On a credit note's line: its goods came back to stock when the note was issued. */
  returned: boolean;
  /** Whether its goods can come back with the credit note it is on: never a service's, nor a deposit's. Read only. */
  takesGoodsBack: boolean;
  /**
   * The deposit invoice this line gives back. The API writes such a line from the deposit, its net and the taxes the
   * deposit charged, whatever else the screen sends; a screen shows it and may only take it off.
   */
  deductsInvoiceId: string | null;
  /** The title of the section of the document this line opens, which runs to the next titled line; null for none. */
  section: string | null;
  /**
   * On a credit note's line: the invoice line it gives back. Discounted by an amount, that line's discount is given
   * back in shares by quantity, worked out by the API whatever is sent. Null on any other line.
   */
  creditedLineId: string | null;
  /** Whether its discount is such a share, so nobody types it; false on a line sold at a rate. Read only. */
  givesDiscountBack: boolean;
  /**
   * The line of an earlier invoice, credited without its goods coming back, that this one bills again; null for any
   * other line. A revision may keep or drop it, never add it, nor keep it for another product or unit.
   */
  leftWithLineId: string | null;
  /** Whether those goods are taken as already out: issuing the invoice then takes none of them out of stock again. */
  alreadyOut: boolean;
  /**
   * How much of them the line may count as out while the invoice is a draft, and how much of the line was out once it is
   * issued; null for any other line, and in a list. Read only.
   */
  alreadyOutQuantity: string | null;
  /** The invoice they left with; null for any other line, and in a list. Read only. */
  leftWithInvoice: { invoiceId: string; number: string | null } | null;
  /** The line after its own discount, at the currency's scale, worked out by the API. */
  net: string;
}

export type InvoiceLineInput = Omit<
  InvoiceLine,
  | 'net'
  | 'productReference'
  | 'productName'
  | 'productTracking'
  | 'takesGoodsBack'
  | 'givesDiscountBack'
  | 'sourceLeft'
  | 'alreadyOutQuantity'
  | 'leftWithInvoice'
>;

export interface TaxTotal {
  code: string;
  rate: string;
  base: string;
  amount: string;
}

export interface FixedTax {
  code: string;
  amount: string;
}

export type PaymentMethod = 'transfer' | 'cash' | 'check' | 'card' | 'other';
export const PAYMENT_METHODS: readonly PaymentMethod[] = [
  'transfer',
  'cash',
  'check',
  'card',
  'other',
];

export interface Payment {
  id: string;
  date: string;
  amount: string;
  method: PaymentMethod;
  reference: string | null;
  notes: string | null;
  /** Made of the credit kept for the customer rather than of new money: said so in place of its method. */
  fromCredit: boolean;
}

/** Money paid beyond an invoice with nothing left due, kept to the customer's credit (a « trop-perçu »). */
export interface OverpaymentInput {
  date: string;
  amount: string;
  reference: string | null;
  notes: string | null;
}

export interface PaymentInput {
  date: string;
  amount: string;
  method: PaymentMethod;
  reference: string | null;
  notes: string | null;
}

/** What the API sorts invoices by. */
export type InvoiceSortKey = 'number' | 'customer' | 'issueDate' | 'dueDate' | 'status';

/**
 * How many documents each status chip would list, under the list's own words, kind and customer (docs/SPEC.md § 7,
 * 2026-09-26). An overdue document is counted in its status too, as the list shows it under both.
 */
export interface InvoiceStatusCounts {
  all: number;
  statuses: Record<InvoiceShownStatus, number>;
}

/** A draft invoice of a customer another document's lines could be added to instead of starting a new one. */
export interface InvoiceDraftOption {
  id: string;
  /** The draft's total as it stands, the API's decimal string. */
  total: string;
  lineCount: number;
  customerReference: string | null;
}

/** One page of the invoices list as the API searches, narrows and sorts it (docs/SPEC.md § 7, lists at scale). */
export interface InvoiceSearch {
  /** Numbered from 1. */
  page: number;
  itemsPerPage: number;
  /** Words found in the number, the customer's reference, or the customer the document recorded; empty finds all. */
  q: string;
  /** Statuses the document may hold, OR'd; `overdue` is answered against the company's own day. None lists every one. */
  status: readonly InvoiceShownStatus[];
  documentType: readonly InvoiceKind[];
  customerIds: readonly string[];
  /** The ends of the intervals, by `issueDate.from`, `dueDate.to`, `totalGross.min`, `amountDue.max`: each already valid. */
  intervals: Readonly<Record<string, string>>;
  order: { key: InvoiceSortKey; direction: 'asc' | 'desc' } | null;
}

/** What a person does at once to the invoices they selected on a list page. */
export type BulkAction = 'export' | 'pdf' | 'pay';

/** A selection printed as one PDF, or as a zip of one PDF each. */
export type BulkPdfFormat = 'pdf' | 'zip';

/** Why a selected invoice stays out of a bulk action; the screen says it in words. */
export type BulkSkipReason =
  'not_found' | 'draft' | 'cancelled' | 'paid' | 'credit_note' | 'instrument_held' | 'issued_after';

/** One selected invoice and what a bulk action would do with it, as the API checked it before it runs. */
export interface BulkCheckRow {
  id: string;
  number: string | null;
  customerName: string | null;
  included: boolean;
  reason: BulkSkipReason | null;
  /** To pay: what the invoice would receive, all it still owes, as the API's decimal string; null otherwise. */
  amount: string | null;
}

export interface BulkCheck {
  rows: readonly BulkCheckRow[];
  included: number;
  skipped: number;
}

/** « Encaisser » on a selection: the rows a check to pay included, each with its amount, by one method on one day. */
export interface BulkPayment {
  method: PaymentMethod;
  date: string;
  reference: string | null;
  rows: readonly { id: string; amount: string }[];
}

/** What « Encaisser » recorded: how many payments, and their total as the API's decimal string. */
export interface BulkPaid {
  recorded: number;
  total: string;
}

/** A delivery note an invoice's lines were taken from, which the invoice links back to. */
export interface SourceNote {
  deliveryNoteId: string;
  number: string | null;
}

export type InvoiceDelivery = 'none' | 'partly' | 'whole';

/** An issued invoice its notes handed part of the goods over is under way; one handed over whole is done. */
export const INVOICE_DELIVERY_STAGES: Readonly<
  Record<Exclude<InvoiceDelivery, 'none'>, LifecycleStage>
> = {
  partly: 'under-way',
  whole: 'done',
};

export const INVOICE_DELIVERY_TONES = tonesOf(INVOICE_DELIVERY_STAGES);

/** A delivery note handing over an issued invoice's goods, as the invoice lists it. */
export interface InvoiceDeliveryNote {
  deliveryNoteId: string;
  /** Null while it is a draft. */
  number: string | null;
  status: 'draft' | 'validated' | 'delivered' | 'invoiced';
}

/**
 * One line of goods an issued invoice billed, as its deliveries read: what it billed, what its credit notes took back
 * into stock, what notes take (drafts included), what they handed over, and what is left to deliver.
 */
export interface InvoiceLineDelivery {
  lineId: string;
  description: string;
  quantity: string;
  returned: string;
  onNotes: string;
  delivered: string;
  left: string;
}

export interface InvoiceRow {
  id: string;
  /** The version read, which a revision sends back; one saved since is refused as `record_changed`. */
  version: number;
  type: InvoiceType;
  /** The invoice a credit note corrects; null for an invoice. */
  correctsInvoiceId: string | null;
  /** Why a credit note corrects its invoice, stated when it was drafted; null for an invoice. */
  creditNoteReason: string | null;
  /** A facture d'acompte: an invoice of part of a quote, given back on the invoice of the whole. */
  deposit: boolean;
  /** Whether goods of its lines can come back to stock with it: a credit note of an invoice that billed goods. */
  takesGoodsBack: boolean;
  /** The quote it was drafted from, a deposit or the invoice of the whole; null otherwise. */
  quoteId: string | null;
  /**
   * Whether a draft offers to be abandoned beside its delete: false only for a draft nothing names, where the company
   * offers it once a delete would be refused (document.drafts_offer_cancel); true on what is no draft.
   */
  offersCancel: boolean;
  /** The delivery notes its lines were taken from, by number; none for whoever may not open delivery notes. */
  deliveryNotes: SourceNote[];
  /** The notes that are not cancelled handing over its goods once issued, drafts included, oldest first; none unseen. */
  deliveredBy: InvoiceDeliveryNote[];
  /** What those notes past their draft handed over: none, part, or every line of goods whole. */
  delivery: InvoiceDelivery;
  /** Each line of goods it billed, with what is delivered and left; none for a draft, a credit note or unseen. */
  deliveries: InvoiceLineDelivery[];
  /** Null until the document is issued. */
  number: string | null;
  status: InvoiceStatus;
  customerId: string;
  /** The customer's name as the document recorded it when issued; null for a draft, which has recorded nothing. */
  recordedCustomerName: string | null;
  /** The customer as it reads TODAY, so a form shows who the document is for without the company's whole book. */
  customerName: string;
  establishmentId: string | null;
  issueDate: string | null;
  dueDate: string | null;
  supplyDate: string | null;
  paymentTermsDays: number | null;
  customerReference: string | null;
  notesPrinted: string | null;
  notesInternal: string | null;
  /** Who received the goods it hands over itself, as it copied them; null while nobody is named. Fixed once issued. */
  receivedBy: Receiver | null;
  /**
   * Whether the customer's invoices name who received the goods they hand over: never, when wished, or always at issue;
   * null on a row of the list, which does not read it.
   */
  receiverRule: ReceiverRule | null;
  /** The document discount as it was typed; null for none. */
  discountAmount: string | null;
  /**
   * What its operations are, where the law asks: on a draft the category chosen (null: its lines' at issue), on an
   * issued document the one it states; null where the law asks none.
   */
  operationCategory: OperationCategory | null;
  /** The purchase attestation its customer's regime asks for, its number and its day; both null for none. */
  purchaseAttestationNumber: string | null;
  purchaseAttestationDate: string | null;
  /** Whether the company had opted to pay VAT on the débits when it was issued; null on a draft and where the law asks nothing. */
  vatOnDebits: boolean | null;
  /** The fixed charges and withholdings chosen; null takes the company's and the customer's defaults. */
  documentTaxComponentIds: string[] | null;
  lines: InvoiceLine[];
  subtotalNet: string;
  documentDiscount: string;
  /** What the discounts take off together; null on a document issued before it was kept. */
  savings: string | null;
  totalNet: string;
  taxes: TaxTotal[];
  totalTax: string;
  fixedTaxes: FixedTax[];
  total: string;
  withholdings: TaxTotal[];
  /** The total less what is withheld at source: « net à payer », as the API counts it. */
  netToPay: string;
  amountDue: string;
  amountPaid: string;
  amountCredited: string;
  payments: Payment[];
}

export interface InvoiceInput {
  customerId: string;
  establishmentId: string | null;
  supplyDate: string | null;
  paymentTermsDays: number | null;
  customerReference: string | null;
  notesPrinted: string | null;
  notesInternal: string | null;
  discountAmount: string | null;
  /** The category chosen; null to have it worked out at issue from the lines' products. */
  operationCategory: OperationCategory | null;
  /** Both halves or neither; refused for a customer whose regime asks none. */
  purchaseAttestationNumber: string | null;
  purchaseAttestationDate: string | null;
  documentTaxComponentIds: string[] | null;
  lines: InvoiceLineInput[];
  /** Who received the goods it hands over itself, as chosen; sent back as read, the draft keeps them as it copied them. */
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

/** One customer as a picker answers it: what a document header starts from. */
export interface CustomerOption {
  id: string;
  number: string;
  name: string;
  /** The tax families the customer's regime refuses. */
  excludedFamilies: TaxFamily[];
  /** What a new line of this customer's is discounted by; null for nothing. */
  defaultDiscountRate: string | null;
  /** The fixed charges and withholdings the customer is charged besides the company's defaults. */
  defaultTaxComponentIds: string[];
  /**
   * Whether its regime asks for a purchase attestation, which an invoice's form then offers; said by the invoice's
   * picker alone, as no other document keeps one.
   */
  asksPurchaseAttestation?: boolean;
}

/** One product as a picker answers it: what a line starts from. */
export interface ProductOption {
  id: string;
  reference: string;
  name: string;
  unitId: string;
  unitPriceNet: string;
  defaultTaxComponentIds: string[];
  /** Whether a line of it names the lot or serial sold. */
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

export type TaxKind = 'percentage_line' | 'fixed_document' | 'withholding_total';

export interface TaxOption {
  id: string;
  code: string;
  name: string;
  kind: TaxKind;
  family: TaxFamily;
  rate: string | null;
  amount: string | null;
  threshold: string | null;
  isDefault: boolean;
}

/**
 * What the invoice form offers: the company's currency, its establishments, its units and its taxes — what is small,
 * bounded and needed all at once. The customers and the products are NOT here: they are asked for a few at a time
 * through the two pickers (docs/SPEC.md § 7, 2026-09-17, ruling 3).
 */
export interface InvoiceOptions {
  currency: string;
  currencyScale: number;
  establishments: EstablishmentOption[];
  units: UnitOption[];
  /** The units switched off since, which a line written before still names; never offered to another. */
  retiredUnits: UnitOption[];
  taxes: TaxOption[];
  /** The taxes switched off since, which a document written before is still charged; never offered to another. */
  retiredTaxes: TaxOption[];
  /** Whether the company's law asks an invoice what its operations are (France), so the form asks it too. */
  operationCategory: boolean;
  /**
   * How the company types a line's discount given as an amount: for the whole line, or for each unit, which the form
   * multiplies by the quantity. The line keeps the whole line's either way.
   */
  lineDiscountAmountEntry: LineDiscountEntry;
}

export type LineDiscountEntry = 'per_line' | 'per_unit';

/** What an invoice's operations are (CGI ann. II art. 242 nonies A I 8° bis): goods, services or both. */
export type OperationCategory = 'goods' | 'services' | 'both';
export const OPERATION_CATEGORIES: readonly OperationCategory[] = ['goods', 'services', 'both'];

/** What issuing a draft now would give it, said before it is done: its number and what the law asks an invoice to say. */
export interface IssuePreview {
  number: string;
  /** Null where the law asks none, or when nothing says what they are yet. */
  operationCategory: OperationCategory | null;
  /** The taxes at 0 % VAT that would print no exemption, by name; empty where the law asks for none. */
  taxesWithoutExemption: readonly string[];
}

/**
 * Where an amount still due stands against its due day: not yet due, then by days late as the company cuts them, up to
 * three brackets (`late_1` to `late_3`, one fewer for each two equal bounds) and the open one past the last.
 */
export type AgingBucket = 'not_due' | 'late_1' | 'late_2' | 'late_3' | 'late_last';
export const AGING_BUCKETS: readonly AgingBucket[] = [
  'not_due',
  'late_1',
  'late_2',
  'late_3',
  'late_last',
];

/** The days a bracket holds, as its label says them: `from` and `to`, or past `after` for the last. */
export interface AgingDays {
  readonly from?: number;
  readonly to?: number;
  readonly after?: number;
}

export interface AgingAmount {
  readonly bucket: AgingBucket;
  readonly params: AgingDays;
  readonly amount: string;
  readonly count: number;
}

/** An invoice to chase: `daysLate` is negative while its due day is still ahead. */
export interface InvoiceToChase {
  readonly invoiceId: string;
  readonly number: string;
  readonly customerName: string;
  readonly dueDate: string;
  readonly amountDue: string;
  readonly daysLate: number;
}

export interface MonthCollected {
  /** YYYY-MM */
  readonly month: string;
  readonly amount: string;
}

export interface VatCollected {
  readonly code: string;
  readonly rate: string;
  /** The company's name for the tax, which says its rate; null once it no longer has the tax at that rate. */
  readonly name: string | null;
  readonly amount: string;
}

/** What a sale of a product starts at: the net unit price, and the price list that set it, null for the shelf price. */
export interface ResolvedPrice {
  unitPriceNet: string;
  priceListName: string | null;
}

/** The home page's figures of the company's invoices, every one worked out by the API on the company's day. */
export interface InvoiceSummary {
  readonly currency: string;
  readonly currencyScale: number;
  /** The company's day, YYYY-MM-DD. */
  readonly today: string;
  readonly outstanding: string;
  readonly notYetDue: string;
  readonly overdue: string;
  readonly overdueCount: number;
  readonly oldestOverdueDays: number | null;
  readonly aging: readonly AgingAmount[];
  /** The first four; `toChaseCount` and `toChaseAmount` cover them all. */
  readonly toChase: readonly InvoiceToChase[];
  readonly toChaseCount: number;
  readonly toChaseAmount: string;
  /** The last six months, the oldest first. */
  readonly collected: readonly MonthCollected[];
  readonly vat: readonly VatCollected[];
  readonly vatTotal: string;
  /** Before tax, credit notes taken off, so far this month and over the same days of last month. */
  readonly invoicedMonth: string;
  readonly invoicedLastMonth: string;
  readonly collectedMonth: string;
  readonly collectedLastMonth: string;
  /** Over the lines with a frozen cost; null without the cost permission or while no line has one. */
  readonly margin: string | null;
  readonly marginLastMonth: string | null;
  /** What those lines sold for. */
  readonly marginBasis: string | null;
  readonly costsVisible: boolean;
  readonly withheldMonth: string;
  readonly withheldLastMonth: string;
}

/**
 * A stage of the company's reminder calendar the invoice reached: the day it was time to remind the customer, how late
 * the invoice was then, and the draft of the late fee the stage charged, if the company charges one there.
 */
export interface InvoiceReminderRow {
  id: string;
  /** One for the calendar's first stage. */
  stage: number;
  daysLate: number;
  /** The company's day, YYYY-MM-DD. */
  reachedOn: string;
  lateFeeInvoiceId: string | null;
}
