// SPDX-License-Identifier: AGPL-3.0-or-later

import { everyTax, everyUnit } from '../shared/documents/retired-choices';
import { FormArray, FormControl, FormGroup, type ValidatorFn, Validators } from '@angular/forms';
import type {
  FieldOption,
  FieldValue,
  FormDescriptor,
  FormField,
  FormValues,
} from '../shared/form/form-types';
import { atScale, decimalsOf, plainDecimal } from '../shared/i18n/format';
import { filterValues, idValues, rangeParams } from '../shared/list/list-filters';
import type { ListDescriptor, ListQuery } from '../shared/list/list-types';
import { AMOUNT_WIDTH } from '../shared/list/list-view';
import type { PickOption } from '../shared/form/pick-field';
import {
  LOT_CODE_LENGTH,
  LOT_CODE_PATTERN,
  type ProductTracking,
} from '../products/products-types';
import { type LineStock, type OnHand, stockOfLines } from '../shared/documents/line-stock';
import type { ReceiverChoice } from '../shared/receivers/receiver';
import {
  type CustomerOption,
  INVOICE_SHOWN_STATUSES,
  type InvoiceInput,
  type InvoiceLine,
  type InvoiceLineInput,
  type InvoiceOptions,
  type InvoiceRow,
  OPERATION_CATEGORIES,
  type InvoiceSearch,
  type InvoiceShownStatus,
  type InvoiceSortKey,
  PAYMENT_METHODS,
  type ProductOption,
  type PaymentInput,
  type InvoiceKind,
  kindOf,
  type PaymentMethod,
  type TaxFamily,
  type TaxOption,
  INVOICE_STATUS_TONES,
} from './invoices-types';
import { typedText } from '../shared/form/typed-text';
import { offeredEstablishments } from '../shared/form/choices/establishment-choices';

const FIELDS = 'invoices.fields';
/** The API's longest line description. */
const DESCRIPTION_MAX = 5000;
/** A quantity as the API takes it: at most ten digits, then at most three decimals. */
const QUANTITY_PATTERN = /^(0|[1-9][0-9]{0,9})([.][0-9]{1,3})?$/;
/** A price as the API takes it: at most ten digits, then at most four decimals. */
const PRICE_PATTERN = /^(0|[1-9][0-9]{0,9})([.][0-9]{1,4})?$/;
/** A discount rate: 0 to 100, at most three decimals. */
const RATE_PATTERN = /^(100([.]0{1,3})?|[1-9]?[0-9]([.][0-9]{1,3})?)$/;
/** An amount as the API takes it: at most twelve digits, then at most three decimals. */
const AMOUNT_PATTERN = '(0|[1-9][0-9]{0,11})([.][0-9]{1,3})?';

/**
 * What a list shows for a document on the company's day `today` (YYYY-MM-DD): an issued or partly paid invoice whose
 * due day has passed is overdue (docs/SPEC.md § 7, 2026-09-16); every other document shows its status.
 */
export function shownStatus(invoice: InvoiceRow, today: string): InvoiceShownStatus {
  const open = invoice.status === 'issued' || invoice.status === 'partially_paid';
  return invoice.type === 'invoice' && open && invoice.dueDate !== null && invoice.dueDate < today
    ? 'overdue'
    : invoice.status;
}

/**
 * Whether a document still has money to collect: an issued or partly paid invoice whose amount due is not zero. A
 * credit note is paid back, never collected. The record page's payment button and the sheet's « Encaisser » both ask
 * it, so the two cannot offer a payment the other would not.
 */
export function stillOwed(invoice: InvoiceRow | null | undefined): boolean {
  if (!invoice || invoice.type === 'credit_note') return false;
  const open = invoice.status === 'issued' || invoice.status === 'partially_paid';
  return open && !/^-?[0.]+$/.test(invoice.amountDue);
}

/** Whether money paid beyond this document may be kept to the customer's credit: an invoice paid in full. */
export function paidInFull(invoice: InvoiceRow | null | undefined): boolean {
  if (!invoice || invoice.type === 'credit_note') return false;
  return invoice.status === 'paid' && /^-?[0.]+$/.test(invoice.amountDue);
}

/** Whole days from the due day to `today` (both YYYY-MM-DD): positive once late, negative while still to come. */
export function daysLate(dueDate: string, today: string): number {
  return Math.round(
    (Date.parse(`${today}T00:00:00Z`) - Date.parse(`${dueDate}T00:00:00Z`)) / 86_400_000,
  );
}

/**
 * How much of a document's net to pay is paid, in whole percent from 0 to 100: a drawing proportion, never a figure
 * read. What is withheld at source is never paid to the company, so it is left out, as the amount due leaves it out.
 */
export function paidShare(invoice: InvoiceRow): number {
  const toPay = Number(invoice.netToPay);
  if (!(toPay > 0)) return 0;
  return Math.min(100, Math.max(0, Math.round((Number(invoice.amountPaid) / toPay) * 100)));
}

const INVOICE_KINDS: readonly InvoiceKind[] = ['invoice', 'deposit', 'credit_note'];
/** The intervals the « Filtres » panel offers, in the order it draws them. */
const INVOICE_INTERVALS: readonly { id: string; kind: 'day' | 'amount'; label: string }[] = [
  { id: 'issueDate', kind: 'day', label: `${FIELDS}.issueDate` },
  { id: 'dueDate', kind: 'day', label: `${FIELDS}.dueDate` },
  { id: 'totalGross', kind: 'amount', label: `${FIELDS}.total` },
  { id: 'amountDue', kind: 'amount', label: `${FIELDS}.amountDue` },
];

const SORT_KEYS: Readonly<Record<string, InvoiceSortKey>> = {
  number: 'number',
  customer: 'customer',
  issueDate: 'issueDate',
  dueDate: 'dueDate',
  status: 'status',
};

/**
 * What the API is asked for the page of documents the list shows. The status filter carries `overdue` straight
 * through: the API answers it against the company's own day, by the rule this file's shownStatus reads on screen.
 */
export function invoiceSearch(query: ListQuery): InvoiceSearch {
  const status = INVOICE_SHOWN_STATUSES.filter((known) =>
    filterValues(query.filters['status']).includes(known),
  );
  const documentType = INVOICE_KINDS.filter((known) =>
    filterValues(query.filters['type']).includes(known),
  );
  const intervals = rangeParams(query.filters, INVOICE_INTERVALS);
  const key = query.sort === null ? undefined : SORT_KEYS[query.sort.column];
  return {
    page: query.pageIndex + 1,
    itemsPerPage: query.pageSize,
    q: query.query,
    status,
    documentType,
    customerIds: idValues(query.filters['customer']),
    intervals,
    order:
      query.sort === null || key === undefined ? null : { key, direction: query.sort.direction },
  };
}

/** A document as the list shows it: with its customer's name and the status shown for it. */
export type InvoiceListRow = InvoiceRow & {
  customer: string;
  shown: InvoiceShownStatus;
  kind: InvoiceKind;
};

/**
 * An issued document names the customer it was issued to; a draft, which has recorded nobody yet, names the customer
 * as the company has it today. Both come off the document itself, so a list never reads the book of customers.
 */
export function invoiceListRows(invoices: readonly InvoiceRow[], today: string): InvoiceListRow[] {
  return invoices.map((invoice) => ({
    ...invoice,
    customer: invoice.recordedCustomerName ?? invoice.customerName,
    shown: shownStatus(invoice, today),
    kind: kindOf(invoice),
  }));
}

export const INVOICES_LIST: ListDescriptor<InvoiceListRow> = {
  id: 'invoices',
  rowId: (row) => row.id,
  // The number opens the invoice, so a middle click and a copied address work (design review finding 1). A draft
  // has no number and its cell shows the word instead, which is what the link then reads.
  link: (row) => ['/invoices', row.id],
  // A phone's card leads with the name, the code under it (design proposal § 4, « Phone card »).
  cardTitle: 'customer',
  cardSubtitle: ['number', 'issueDate'],
  cardAmount: ['amountDue', 'total'],
  cardStatus: 'status',
  defaultSort: { column: 'issueDate', direction: 'desc' },
  // A draft has no number to name its box by: it is named by the customer it is drafted for.
  selection: {
    countKey: 'invoices.selected',
    labelOf: (row) =>
      row.number === null
        ? { key: 'invoices.select_draft', params: { customer: row.customer } }
        : null,
  },
  columns: [
    {
      id: 'number',
      label: `${FIELDS}.number`,
      value: (row) => row.number ?? '',
      sortable: true,
      filterable: true,
      hideable: false,
      width: 190,
    },
    {
      id: 'customer',
      label: `${FIELDS}.customer`,
      value: (row) => row.customer,
      sortable: true,
      filterable: true,
      hideable: false,
      wraps: true,
    },
    {
      id: 'issueDate',
      label: `${FIELDS}.issueDate`,
      value: (row) => row.issueDate ?? '',
      sortable: true,
      width: 126,
    },
    {
      id: 'dueDate',
      priority: 'low',
      label: `${FIELDS}.dueDate`,
      value: (row) => row.dueDate ?? '',
      // A credit note is the company's to pay back, never due by a day.
      shown: (row) => row.type === 'invoice' && row.dueDate !== null,
      sortable: true,
      width: 126,
      // The status says « En retard » once it passes: the day itself is shown on request.
      defaultHidden: true,
    },
    {
      id: 'receivedBy',
      priority: 'low',
      label: `${FIELDS}.receivedBy`,
      value: (row) => row.receivedBy?.name ?? '',
      shown: (row) => row.receivedBy !== null,
      wraps: true,
      // A seventh column the widest page cannot hold beside the six above: shown on request, as the total is.
      defaultHidden: true,
    },
    {
      id: 'total',
      label: `${FIELDS}.total`,
      value: (row) => row.total,
      align: 'end',
      width: AMOUNT_WIDTH,
      // Six columns fill the widest page, and what is left to pay is the one read: the total is shown on request.
      defaultHidden: true,
    },
    {
      id: 'amountDue',
      priority: 'high',
      label: `${FIELDS}.amountDue`,
      value: (row) => row.amountDue,
      shown: (row) =>
        row.type === 'invoice' && row.status !== 'draft' && row.status !== 'cancelled',
      align: 'end',
      width: AMOUNT_WIDTH,
    },
    {
      id: 'status',
      priority: 'high',
      label: `${FIELDS}.status`,
      value: (row) => row.shown,
      sortable: true,
      // « Partiellement payée » in its badge, the longest status in any language, so the status never jumps as the
      // page's rows change and gives no room it does not need away from the customer's name.
      width: 179,
    },
  ],
  ranges: INVOICE_INTERVALS.map(({ id, kind, label }) => ({ id, kind, label })),
  picks: [{ id: 'customer', label: `${FIELDS}.customer`, asked: ['customerId'] }],
  filters: [
    {
      id: 'status',
      label: `${FIELDS}.status`,
      multiple: true,
      value: (row) => row.shown,
      options: INVOICE_SHOWN_STATUSES.map((status) => ({
        value: status,
        label: `invoices.statuses.${status}`,
        tone: INVOICE_STATUS_TONES[status],
      })),
    },
    {
      id: 'type',
      asked: ['documentType'],
      label: `${FIELDS}.type`,
      multiple: true,
      value: (row) => row.kind,
      options: INVOICE_KINDS.map((kind) => ({ value: kind, label: `invoices.types.${kind}` })),
    },
  ],
};

const section = (id: string, fields: FormField[]): FormDescriptor['sections'][number] => ({
  id,
  title: `invoices.sections.${id}`,
  fields,
});

/**
 * The document's header: its establishment among what the company offers, keeping the one a document already names
 * when the company no longer offers it, then its dates, terms, discount and what is printed. The API checks it all
 * again.
 *
 * The CUSTOMER is not a field here: a company's book is not a dropdown, so the page asks for it through a picker
 * beside this form (docs/SPEC.md § 7, 2026-09-17, ruling 3). A descriptor is data — it is stringified to tell one
 * form from another — and a picker needs a function to search with, which is why it cannot live in one.
 */
export function invoiceForm(
  options: InvoiceOptions,
  current: InvoiceRow | null = null,
  asksAttestation = false,
): FormDescriptor {
  const establishmentId = current?.establishmentId ?? null;
  const establishments: FieldOption[] = offeredEstablishments(
    options.establishments,
    establishmentId,
  ).map((establishment) => ({
    value: establishment.id,
    label: `${establishment.code} · ${establishment.name}`,
  }));
  if (
    establishmentId !== null &&
    !establishments.some((option) => option.value === establishmentId)
  ) {
    establishments.push({ value: establishmentId, label: establishmentId, ownWords: true });
  }

  return {
    id: 'invoice',
    sections: [
      section('parties', [
        {
          id: 'establishmentId',
          label: `${FIELDS}.establishmentId`,
          kind: 'select',
          required: true,
          options: establishments,
        },
        {
          id: 'customerReference',
          label: `${FIELDS}.customerReference`,
          kind: 'text',
          maxLength: 64,
          hint: 'invoices.form.reference_hint',
        },
        ...attestationFields(current, asksAttestation),
      ]),
      section('terms', [
        {
          id: 'supplyDate',
          label: `${FIELDS}.supplyDate`,
          kind: 'date',
          hint: 'invoices.form.supply_date_hint',
        },
        {
          id: 'paymentTermsDays',
          label: `${FIELDS}.paymentTermsDays`,
          kind: 'text',
          maxLength: 3,
          pattern: '(0|[1-9][0-9]?|[12][0-9]{2}|3[0-5][0-9]|36[0-5])',
          hint: 'invoices.form.terms_hint',
        },
        // A credit note takes no discount of its own: it gives back its share of its invoice's, which the API works out.
        ...(current?.type === 'credit_note'
          ? []
          : [
              {
                id: 'discountAmount',
                label: `${FIELDS}.discountAmount`,
                kind: 'decimal' as const,
                maxLength: 16,
                pattern: AMOUNT_PATTERN,
                hint: 'invoices.form.discount_hint',
              },
            ]),
        // What the operations are, where the law asks (France): « from the lines » leaves it to the products sold.
        ...(options.operationCategory
          ? [
              {
                id: 'operationCategory',
                label: `${FIELDS}.operationCategory`,
                kind: 'select',
                options: [
                  { value: '', label: 'invoices.operations.from_lines' },
                  ...OPERATION_CATEGORIES.map((category) => ({
                    value: category,
                    label: `invoices.operations.${category}`,
                  })),
                ],
                // A credit note states the operations of the invoice it corrects, which its own lines cannot change.
                ...(current?.type === 'credit_note'
                  ? { readOnly: true, hint: 'invoices.form.operations_credit_note_hint' }
                  : { hint: 'invoices.form.operations_hint' }),
              } satisfies FormField,
            ]
          : []),
      ]),
      section('notes', [
        {
          id: 'notesPrinted',
          label: `${FIELDS}.notesPrinted`,
          kind: 'textarea',
          maxLength: 5000,
          span: 2,
          hint: 'invoices.form.printed_hint',
        },
        {
          id: 'notesInternal',
          label: `${FIELDS}.notesInternal`,
          kind: 'textarea',
          maxLength: 5000,
          span: 2,
          hint: 'invoices.form.internal_hint',
        },
      ]),
    ],
  };
}

/** Whether the form asks the purchase attestation: its customer's regime asks one, or the document keeps one. */
const attested = (current: InvoiceRow | null, asksAttestation: boolean): boolean =>
  asksAttestation || (current?.purchaseAttestationNumber ?? null) !== null;

/**
 * The purchase attestation a customer buying under a regime that asks one hands over (in Tunisia, VAT suspended): its
 * number and its day, both or neither, which the API holds to. Not required: what the law requires of it waits on the
 * accountant. A credit note states its invoice's, which it corrects a sale made under.
 */
function attestationFields(current: InvoiceRow | null, asksAttestation: boolean): FormField[] {
  if (!attested(current, asksAttestation)) return [];
  const fixed = current?.type === 'credit_note' ? { readOnly: true } : {};
  return [
    {
      id: 'purchaseAttestationNumber',
      label: `${FIELDS}.purchaseAttestationNumber`,
      kind: 'text',
      maxLength: 60,
      hint: 'invoices.form.attestation_hint',
      ...fixed,
    },
    {
      id: 'purchaseAttestationDate',
      label: `${FIELDS}.purchaseAttestationDate`,
      kind: 'date',
      ...fixed,
    },
  ];
}

/** Each header field at the document's value; a new invoice starts at the company's default establishment. */
export function invoiceValues(
  row: InvoiceRow | null,
  options: InvoiceOptions,
  asksAttestation = false,
): FormValues {
  const establishment =
    options.establishments.find((each) => each.isDefault) ?? options.establishments[0];
  return {
    establishmentId: row?.establishmentId ?? establishment?.id ?? '',
    customerReference: row?.customerReference ?? '',
    supplyDate: row?.supplyDate ?? '',
    paymentTermsDays:
      row?.paymentTermsDays === null || row === null ? '' : String(row.paymentTermsDays),
    discountAmount:
      row?.discountAmount == null ? '' : atScale(row.discountAmount, options.currencyScale),
    notesPrinted: row?.notesPrinted ?? '',
    notesInternal: row?.notesInternal ?? '',
    operationCategory: row?.operationCategory ?? '',
    // Kept only where the form asks it, or a value with no field reads as a change nobody can see.
    ...(attested(row, asksAttestation)
      ? {
          purchaseAttestationNumber: row?.purchaseAttestationNumber ?? '',
          purchaseAttestationDate: row?.purchaseAttestationDate ?? '',
        }
      : {}),
  };
}

const DOCUMENT_KINDS: readonly TaxOption['kind'][] = ['fixed_document', 'withholding_total'];

const isDocumentTax = (tax: TaxOption): boolean => DOCUMENT_KINDS.includes(tax.kind);

const excludedFor = (customer: CustomerOption | null): readonly TaxFamily[] =>
  customer?.excludedFamilies ?? [];

/**
 * What a new document is charged besides its lines, as the API would charge it when none are named: the company's
 * default fixed charges and withholdings with the customer's own, less the families its regime refuses. The customer
 * is the row the picker answered, which carries both — nothing is looked up in a list here.
 */
export function defaultDocumentTaxes(
  options: InvoiceOptions,
  customer: CustomerOption | null,
): string[] {
  const excluded = excludedFor(customer);
  const chosen = new Set([
    ...options.taxes.filter((tax) => isDocumentTax(tax) && tax.isDefault).map((tax) => tax.id),
    ...(customer?.defaultTaxComponentIds ?? []),
  ]);
  return options.taxes
    .filter((tax) => isDocumentTax(tax) && chosen.has(tax.id) && !excluded.includes(tax.family))
    .map((tax) => tax.id);
}

/** The fixed charges and withholdings a document may carry: those the customer's regime allows, and those it has. */
export function documentTaxOptions(
  options: InvoiceOptions,
  customer: CustomerOption | null,
  chosen: readonly string[],
): TaxOption[] {
  const excluded = excludedFor(customer);
  const documentTaxes = options.taxes.filter(isDocumentTax);
  return [
    ...documentTaxes.filter((tax) => !excluded.includes(tax.family)),
    ...documentTaxes.filter((tax) => excluded.includes(tax.family) && chosen.includes(tax.id)),
    ...options.retiredTaxes.filter((tax) => isDocumentTax(tax) && chosen.includes(tax.id)),
  ];
}

export interface LineControls {
  productId: FormControl<string>;
  /** The product's own words, carried on the line so the picker shows it without reading the catalogue. */
  productReference: FormControl<string>;
  productName: FormControl<string>;
  description: FormControl<string>;
  quantity: FormControl<string>;
  unitId: FormControl<string>;
  unitPriceNet: FormControl<string>;
  discountRate: FormControl<string>;
  /** The discount as an amount off the whole line, asked in place of the rate when `discountKind` says so. */
  discountAmount: FormControl<string>;
  /**
   * What is taken off each unit, asked in place of the line's amount where the company types it per unit: the line's
   * amount is then this times the quantity, which is what is sent.
   */
  discountUnitAmount: FormControl<string>;
  /**
   * Whether the line is discounted by a rate, by an amount off the line or by an amount off each unit: the API takes a
   * rate or the line's amount, never both.
   */
  discountKind: FormControl<DiscountKind>;
  taxComponentIds: FormControl<string[]>;
  sourceDeliveryNoteLineId: FormControl<string>;
  /**
   * On a credit note, the invoice line it gives back, which the API names on each line it copies; '' for none. A line
   * naming one discounted by an amount gives back its share of that discount, worked out by the API.
   */
  creditedLineId: FormControl<string>;
  /** The line of an earlier invoice its goods left with, carried as read; '' for none. */
  leftWithLineId: FormControl<string>;
  /** Whether those goods are taken as already out, so issuing the invoice takes none of them out again. */
  alreadyOut: FormControl<boolean>;
  /** The lot or serial sold; asked only for a product tracked by one (docs/SPEC.md § 7, 2026-09-24 12:40 row 5). */
  lotCode: FormControl<string>;
  /** On a credit note: whether the line's goods come back to stock when it is issued. */
  returned: FormControl<boolean>;
  /** The deposit invoice the line gives back, which the API writes from the deposit; '' for any other line. */
  deductsInvoiceId: FormControl<string>;
  /** The title of the section the line opens, carried as read: this screen does not edit it yet. */
  section: FormControl<string>;
  /** How the line's product is tracked, which decides whether the lot is asked; '' for a line naming no product. */
  productTracking: FormControl<ProductTracking | ''>;
}

export type DiscountKind = 'rate' | 'amount' | 'unit_amount';

export type LineGroup = FormGroup<LineControls>;
export type LinesArray = FormArray<LineGroup>;

/**
 * Whether a line holds what its figures are worked out from: a quantity, a unit, a price and a discount the API would
 * take. Its description is not among them, and a line not ready yet leaves the others' figures alone.
 */
export function figuresReady(line: LineGroup): boolean {
  const { quantity, unitId, unitPriceNet, discountRate, discountAmount, discountUnitAmount } =
    line.controls;
  return (
    [quantity, unitId, unitPriceNet, discountRate, discountAmount, discountUnitAmount].every(
      (control) => !control.invalid,
    ) &&
    !line.hasError('quantityDecimals') &&
    !line.hasError('aboveSource') &&
    !line.hasError('discountAboveLine')
  );
}

/** Whether a line asks which lot or serial it sells: goods already out left under their own, what leaves now has one to name. */
export function namesALot(line: LineGroup): boolean {
  const tracking = line.controls.productTracking.value;
  if (countsAlreadyOut(line) && quantityLeaving(line) === '0') return false;
  return tracking === 'lot' || tracking === 'serial';
}

/** Unlike Validators.required, a value made only of spaces is missing too. */
const notBlank: ValidatorFn = (control) =>
  typedText(String(control.value ?? '')) === '' ? { required: true } : null;

/** The whole trimmed value matches, so a stray space around a number is not a mistake. */
const matches =
  (pattern: RegExp): ValidatorFn =>
  (control) => {
    const value = typedText(String(control.value ?? ''));
    return value === '' || pattern.test(value) ? null : { pattern: true };
  };

const positive: ValidatorFn = (control) => {
  const value = typedText(String(control.value ?? ''));
  return value !== '' && /^[0.]+$/.test(value) ? { positive: true } : null;
};

/** A quantity never finer than its unit counts: no half piece, a kilogram to the gram. */
function fitsUnit(options: InvoiceOptions): ValidatorFn {
  return (control) => {
    const line = control as LineGroup;
    const unit = everyUnit(options).find((each) => each.id === line.controls.unitId.value);
    return unit !== undefined && decimalsOf(typedText(line.controls.quantity.value)) > unit.decimals
      ? { quantityDecimals: true }
      : null;
  };
}

/** What each line taken from a delivery note may invoice at most, as the API answered it; kept off the form's values. */
const SOURCE_LEFT = new WeakMap<LineGroup, string>();

/** The net each line was saved at, kept with the line: one removed or added above it moves its place, not its net. */
const SAVED_NET = new WeakMap<LineGroup, string>();

/** The net a line was saved at; null for one the saved document does not hold. */
export function savedNetOf(line: LineGroup): string | null {
  return SAVED_NET.get(line) ?? null;
}

/**
 * Discounts the lines as the customer now named would be, in place of the one named before. A discount somebody gave
 * stays: one typed here, and one saved that is not the rate the former customer gave (or whose customer was never read).
 */
export function takeCustomerDiscount(
  lines: LinesArray,
  former: CustomerOption | null,
  customer: CustomerOption,
): void {
  const given = former === null ? null : plainDecimal(former.defaultDiscountRate ?? '');
  for (const line of lines.controls) {
    const rate = line.controls.discountRate;
    if (!rate.pristine) continue;
    if (SAVED_NET.has(line) && plainDecimal(rate.value) !== given) continue;
    rate.setValue(plainDecimal(customer.defaultDiscountRate ?? ''));
  }
}

/** The most a line taken from a delivery note may invoice, without its padding zeros; null where nothing caps it. */
export function sourceLeftOf(line: LineGroup): string | null {
  return SOURCE_LEFT.get(line) ?? null;
}

/** Where the goods of a line left before it, as the API answered it; kept off the form's values. */
interface LeftBefore {
  /** What of them the line may count as out already, without its padding zeros. */
  readonly stillOut: string;
  /** The invoice they left with; null when the API did not say its number. */
  readonly invoice: string | null;
}

const LEFT_BEFORE = new WeakMap<LineGroup, LeftBefore & { productId: string; unitId: string }>();

/**
 * Where the goods of a line left before it, while it still names the product and the unit they left as: changed for
 * another, the line sells other goods, which leave with it.
 */
export function leftBefore(line: LineGroup): LeftBefore | null {
  const left = LEFT_BEFORE.get(line);
  return left !== undefined &&
    left.productId === line.controls.productId.value &&
    left.unitId === line.controls.unitId.value
    ? left
    : null;
}

/** The credit lines whose discount is their share of their invoice line's, as the API answered: it follows that line. */
const GIVES_DISCOUNT_BACK = new WeakSet<LineGroup>();

/**
 * Whether a line's discount is worked out by the API, a share of the invoice line it gives back: shown, never typed. The
 * way it is written does not tell: a line sold at a rate may have its own typed as an amount.
 */
export function givesDiscountBack(line: LineGroup): boolean {
  return GIVES_DISCOUNT_BACK.has(line);
}

/** The product of each line read as giving no goods back, a service; picked anew, a product is not known either way. */
const GIVES_NO_GOODS_BACK = new WeakMap<LineGroup, string>();

/**
 * Whether a line of a credit note may say its goods come back to stock: one naming a product the document has not read
 * as a service. One already saying so keeps the choice, which would otherwise stand with no way to take it off.
 */
export function mayComeBack(line: LineGroup): boolean {
  const productId = line.controls.productId.value;
  return (
    productId !== '' &&
    (line.controls.returned.value || GIVES_NO_GOODS_BACK.get(line) !== productId)
  );
}

/** Whether a line takes its goods as already out. */
export function countsAlreadyOut(line: LineGroup): boolean {
  return line.controls.alreadyOut.value && leftBefore(line) !== null;
}

/** What of a line leaves with the invoice: its quantity, less what it takes as already out; as typed where it is none. */
export function quantityLeaving(line: LineGroup): string {
  const quantity = typedText(line.controls.quantity.value);
  const left = countsAlreadyOut(line) ? leftBefore(line) : null;
  if (left === null || !QUANTITY_PATTERN.test(quantity)) return quantity;
  const leaving = thousandths(quantity) - thousandths(left.stillOut);
  return leaving > 0n ? plainDecimal(decimalText(leaving, 3)) : '0';
}

/** A non-negative decimal string as thousandths, so two quantities compare exactly, never as floats. */
function thousandths(value: string): bigint {
  const [whole, fraction = ''] = typedText(value).split('.');
  return BigInt(whole || '0') * 1000n + BigInt((fraction + '000').slice(0, 3));
}

/** A non-negative decimal string as a whole number of units of 10^-`scale`, read exactly. */
function scaled(value: string, scale: number): bigint {
  const [whole, fraction = ''] = typedText(value).split('.');
  return (
    BigInt(whole || '0') * 10n ** BigInt(scale) +
    BigInt((fraction + '0'.repeat(scale)).slice(0, scale))
  );
}

/** An amount the currency counts: at most eleven digits, then no more decimals than the currency has. */
function currencyAmount(scale: number): RegExp {
  return new RegExp(`^(0|[1-9][0-9]{0,10})${scale > 0 ? `([.][0-9]{1,${scale}})?` : ''}$`);
}

/** A non-negative count of 10^-scale as its decimal text, at exactly that scale. */
function decimalText(value: bigint, scale: number): string {
  const digits = value.toString().padStart(scale + 1, '0');
  return scale === 0 ? digits : `${digits.slice(0, -scale)}.${digits.slice(-scale)}`;
}

/**
 * The line's discount for what is taken off each unit: the unit's amount times the quantity, rounded to the currency
 * half away from zero as the API rounds a line; '' while either is not a value the API would take.
 */
export function lineAmountOfUnit(unitAmount: string, quantity: string, scale: number): string {
  const unit = typedText(unitAmount);
  const count = typedText(quantity);
  if (unit === '' || !PRICE_PATTERN.test(unit) || !QUANTITY_PATTERN.test(count)) return '';
  // Thousandths × ten-thousandths: the line's discount exact, to the ten-millionth.
  const step = 10n ** BigInt(7 - scale);
  return decimalText((scaled(count, 3) * scaled(unit, 4) + step / 2n) / step, scale);
}

/**
 * What each unit takes off for a line's whole discount, as finely as a price, or null where none gives that whole
 * back once multiplied and rounded (a millime spread over a thousand units), or there is no quantity to share it by:
 * a line read per unit must send back exactly what it stored.
 */
export function unitAmountOfLine(
  lineAmount: string,
  quantity: string,
  scale: number,
): string | null {
  const count = typedText(quantity);
  if (!QUANTITY_PATTERN.test(count) || scaled(count, 3) === 0n) return null;
  // Ten-millionths over thousandths: ten-thousandths, rounded half up.
  const unit = decimalText(
    (2n * scaled(lineAmount, 7) + scaled(count, 3)) / (2n * scaled(count, 3)),
    4,
  );
  return lineAmountOfUnit(unit, count, scale) === decimalText(scaled(lineAmount, scale), scale)
    ? unit
    : null;
}

/**
 * A stored line read per unit where the company types per unit and a unit's amount gives its whole back; a credit
 * line's discount is its invoice line's share, which the API works out, so it stays the line's.
 */
function storedUnitAmount(line: InvoiceLine | null, options: InvoiceOptions): string | null {
  if (
    options.lineDiscountAmountEntry !== 'per_unit' ||
    line?.discountAmount == null ||
    line.givesDiscountBack
  )
    return null;
  const unit = unitAmountOfLine(
    line.discountAmount,
    plainDecimal(line.quantity),
    options.currencyScale,
  );
  return unit === null ? null : atScale(unit, options.currencyScale);
}

/**
 * A discount given as an amount takes off at most the whole line, quantity × price rounded to the currency as the
 * API rounds it (half away from zero); the API refuses more the same way. Typed per unit, it is the line's amount
 * worked out from it that is held to the line.
 */
function discountWithinLine(options: InvoiceOptions): ValidatorFn {
  return (control) => {
    const line = control as LineGroup;
    const { quantity, unitPriceNet, discountAmount, discountKind } = line.controls;
    if (
      discountKind.value === 'rate' ||
      discountAmount.invalid ||
      typedText(discountAmount.value) === ''
    )
      return null;
    if (
      !QUANTITY_PATTERN.test(typedText(quantity.value)) ||
      !PRICE_PATTERN.test(typedText(unitPriceNet.value))
    )
      return null;
    // Thousandths × ten-thousandths: the line exact, to the ten-millionth.
    const exact = scaled(quantity.value, 3) * scaled(unitPriceNet.value, 4);
    const step = 10n ** BigInt(7 - options.currencyScale);
    const rounded = ((exact + step / 2n) / step) * step;
    return scaled(discountAmount.value, 7) > rounded ? { discountAboveLine: true } : null;
  };
}

/** A line's discount as the API takes it: the rate or the line's amount it is discounted by, the other one null. */
export function lineDiscount(line: {
  discountKind: DiscountKind;
  discountRate: string;
  discountAmount: string;
}): { discountRate: string | null; discountAmount: string | null } {
  const rate = line.discountKind === 'rate' ? typedText(line.discountRate) : '';
  // Per unit, the line's amount is kept worked out from it, and that is what the API takes.
  const amount = line.discountKind === 'rate' ? '' : typedText(line.discountAmount);
  return { discountRate: rate === '' ? null : rate, discountAmount: amount === '' ? null : amount };
}

export type { LineStock, OnHand } from '../shared/documents/line-stock';

/**
 * What each line says of stock, from what the establishment holds of the products whose stock is kept: nothing for a
 * line naming no such product or giving a deposit back. Only a line in its product's stock unit, not taken from a
 * delivery note (which handed the goods over already) nor already out since an invoice credited, takes stock when the invoice is issued, so only such a line is
 * told what the document leaves, and only such lines are taken off it.
 */
export function lineStock(
  lines: LinesArray,
  onHand: ReadonlyMap<string, OnHand>,
): (LineStock | null)[] {
  return stockOfLines(
    lines.controls.map((group) => {
      const line = group.getRawValue();
      const leaving = quantityLeaving(group);
      return {
        productId: line.deductsInvoiceId === '' ? line.productId : '',
        unitId: line.unitId,
        quantity: countsAlreadyOut(group) ? leaving : line.quantity,
        takes:
          line.sourceDeliveryNoteLineId === '' && !(countsAlreadyOut(group) && leaving === '0'),
      };
    }),
    onHand,
  );
}

/** A line taken from a delivery note invoices no more than the note leaves it; the API refuses it the same way. */
const withinSource: ValidatorFn = (control) => {
  const line = control as LineGroup;
  const left = SOURCE_LEFT.get(line);
  const quantity = typedText(line.controls.quantity.value);
  if (left === undefined || !QUANTITY_PATTERN.test(quantity)) return null;
  return thousandths(quantity) > thousandths(left) ? { aboveSource: true } : null;
};

/** One line's controls at its values; a new line counts one of the company's first unit, at the customer's discount. */
export function lineGroup(
  line: InvoiceLine | null,
  options: InvoiceOptions,
  customer: CustomerOption | null,
): LineGroup {
  const unitAmount = storedUnitAmount(line, options);
  const group = new FormGroup<LineControls>(
    {
      productId: new FormControl(line?.productId ?? '', { nonNullable: true }),
      productReference: new FormControl(line?.productReference ?? '', { nonNullable: true }),
      productName: new FormControl(line?.productName ?? '', { nonNullable: true }),
      description: new FormControl(line?.description ?? '', {
        nonNullable: true,
        validators: [notBlank, Validators.maxLength(DESCRIPTION_MAX)],
      }),
      quantity: new FormControl(line === null ? '1' : plainDecimal(line.quantity), {
        nonNullable: true,
        validators: [notBlank, matches(QUANTITY_PATTERN), positive],
      }),
      unitId: new FormControl(line?.unitId ?? options.units[0]?.id ?? '', {
        nonNullable: true,
        validators: [notBlank],
      }),
      unitPriceNet: new FormControl(
        line === null ? '' : atScale(line.unitPriceNet, options.currencyScale),
        { nonNullable: true, validators: [notBlank, matches(PRICE_PATTERN)] },
      ),
      discountRate: new FormControl(
        plainDecimal((line === null ? customer?.defaultDiscountRate : line.discountRate) ?? ''),
        { nonNullable: true, validators: [matches(RATE_PATTERN)] },
      ),
      discountAmount: new FormControl(
        line?.discountAmount == null ? '' : atScale(line.discountAmount, options.currencyScale),
        { nonNullable: true, validators: [matches(currencyAmount(options.currencyScale))] },
      ),
      discountUnitAmount: new FormControl(unitAmount ?? '', {
        nonNullable: true,
        validators: [matches(PRICE_PATTERN)],
      }),
      discountKind: new FormControl<DiscountKind>(
        line?.discountAmount == null ? 'rate' : unitAmount === null ? 'amount' : 'unit_amount',
        { nonNullable: true },
      ),
      taxComponentIds: new FormControl<string[]>(
        line === null
          ? defaultLineTaxes(options, excludedFor(customer))
          : [...line.taxComponentIds],
        { nonNullable: true },
      ),
      sourceDeliveryNoteLineId: new FormControl(line?.sourceDeliveryNoteLineId ?? '', {
        nonNullable: true,
      }),
      creditedLineId: new FormControl(line?.creditedLineId ?? '', { nonNullable: true }),
      leftWithLineId: new FormControl(line?.leftWithLineId ?? '', { nonNullable: true }),
      alreadyOut: new FormControl(line?.alreadyOut ?? false, { nonNullable: true }),
      lotCode: new FormControl(line?.lotCode ?? '', {
        nonNullable: true,
        validators: [Validators.maxLength(LOT_CODE_LENGTH), matches(LOT_CODE_PATTERN)],
      }),
      returned: new FormControl(line?.returned ?? false, { nonNullable: true }),
      deductsInvoiceId: new FormControl(line?.deductsInvoiceId ?? '', { nonNullable: true }),
      section: new FormControl(line?.section ?? '', { nonNullable: true }),
      productTracking: new FormControl<ProductTracking | ''>(line?.productTracking ?? '', {
        nonNullable: true,
      }),
    },
    { validators: [fitsUnit(options), withinSource, discountWithinLine(options)] },
  );
  const { discountKind, discountRate, discountAmount, discountUnitAmount, quantity } =
    group.controls;
  // The other ways of discounting are emptied, so what is sent is never both.
  const others: Record<DiscountKind, FormControl<string>[]> = {
    rate: [discountAmount, discountUnitAmount],
    amount: [discountRate, discountUnitAmount],
    unit_amount: [discountRate, discountAmount],
  };
  discountKind.valueChanges.subscribe((kind) => {
    for (const dropped of others[kind]) {
      dropped.setValue('');
      dropped.markAsPristine();
    }
  });
  // Per unit, the line's amount follows what each unit takes off and the quantity, whichever changes.
  group.valueChanges.subscribe(() => {
    if (discountKind.value !== 'unit_amount') return;
    const whole = lineAmountOfUnit(discountUnitAmount.value, quantity.value, options.currencyScale);
    if (whole !== discountAmount.value) discountAmount.setValue(whole);
  });
  if (line !== null) SAVED_NET.set(group, line.net);
  if (line?.givesDiscountBack === true) GIVES_DISCOUNT_BACK.add(group);
  if (line?.productId != null && !line.takesGoodsBack) {
    GIVES_NO_GOODS_BACK.set(group, line.productId);
  }
  if (line?.leftWithLineId != null) {
    LEFT_BEFORE.set(group, {
      productId: line.productId ?? '',
      unitId: line.unitId,
      stillOut: plainDecimal(line.alreadyOutQuantity ?? '0'),
      invoice: line.leftWithInvoice?.number ?? null,
    });
  }
  if (line?.sourceLeft != null) {
    SOURCE_LEFT.set(group, plainDecimal(line.sourceLeft));
    group.updateValueAndValidity();
  }
  return group;
}

/** The document's lines as controls; a document without lines starts with one to fill in. */
export function linesArray(
  lines: readonly InvoiceLine[],
  options: InvoiceOptions,
  customer: CustomerOption | null,
): LinesArray {
  const groups = lines.map((line) => lineGroup(line, options, customer));
  return new FormArray(groups.length > 0 ? groups : [lineGroup(null, options, customer)]);
}

/** The line taxes a customer may be charged: the company's, less the families its regime refuses. */
export function offeredLineTaxes(
  options: InvoiceOptions,
  excludedFamilies: readonly TaxFamily[],
): TaxOption[] {
  return options.taxes.filter(
    (tax) => tax.kind === 'percentage_line' && !excludedFamilies.includes(tax.family),
  );
}

/**
 * A customer chosen after a line was drawn may be of a regime that refuses what the line carries: those taxes come off,
 * so that the API does not refuse the draft for a box nobody ticked on purpose. Nothing is ever added by a change of
 * customer.
 */
export function dropRefusedLineTaxes(
  line: LineGroup,
  options: InvoiceOptions,
  excludedFamilies: readonly TaxFamily[],
): void {
  if (excludedFamilies.length === 0) return;
  const refused = new Set(
    everyTax(options)
      .filter((tax) => excludedFamilies.includes(tax.family))
      .map((tax) => tax.id),
  );
  const kept = line.controls.taxComponentIds.value.filter((id) => !refused.has(id));
  if (kept.length !== line.controls.taxComponentIds.value.length) {
    line.controls.taxComponentIds.setValue(kept);
  }
}

/**
 * What a new line is charged until a product is picked: the company's default percentage taxes, the VAT a counter sale
 * carries, less the families the customer's regime refuses. The API charges a line that names no product and states no
 * taxes the same, so a free line (labour, a service) is never silently untaxed.
 */
export function defaultLineTaxes(
  options: InvoiceOptions,
  excludedFamilies: readonly TaxFamily[],
): string[] {
  return offeredLineTaxes(options, excludedFamilies)
    .filter((tax) => tax.isDefault)
    .map((tax) => tax.id);
}

/**
 * Fills a line from the product picked on it: its name, unit, price and default line taxes, less those the customer's
 * regime refuses. The quantity and the discount stay; picking no product clears what the line named and leaves the
 * description, which someone may have typed themselves.
 *
 * The product is the row the picker answered, so this reads no catalogue.
 */
export function applyProduct(
  line: LineGroup,
  product: ProductOption | null,
  options: InvoiceOptions,
  excludedFamilies: readonly TaxFamily[],
): void {
  if (product === null) {
    line.patchValue({
      productId: '',
      productReference: '',
      productName: '',
      lotCode: '',
      returned: false,
      productTracking: '',
    });
    return;
  }
  const offered = new Set(offeredLineTaxes(options, excludedFamilies).map((tax) => tax.id));
  // A lot names a batch of one product, and goods coming back were said of one: another product starts without either.
  const sameProduct = line.controls.productId.value === product.id;
  line.patchValue({
    productId: product.id,
    productReference: product.reference,
    productName: product.name,
    description: product.name,
    unitId: product.unitId,
    unitPriceNet: atScale(product.unitPriceNet, options.currencyScale),
    taxComponentIds: product.defaultTaxComponentIds.filter((id) => offered.has(id)),
    lotCode: sameProduct && product.tracking !== 'none' ? line.controls.lotCode.value : '',
    returned: sameProduct && line.controls.returned.value,
    productTracking: product.tracking,
  });
}

/** What the picker shows on a line: the product it names, in its own words, or nothing. */
export function pickedProduct(line: LineGroup): PickOption | null {
  const id = line.controls.productId.value;
  return id === ''
    ? null
    : {
        id,
        code: line.controls.productReference.value,
        name: line.controls.productName.value,
      };
}

/** What the picker shows in the header: the customer, in its own words. */
export function pickedCustomer(customer: CustomerOption | null): PickOption | null {
  return customer === null ? null : { id: customer.id, code: customer.number, name: customer.name };
}

/** The header, the lines and the document taxes as the API takes them: trimmed, an empty field as no value. */
export function invoiceInput(
  values: FormValues,
  lines: LinesArray,
  documentTaxComponentIds: readonly string[],
  customerId: string,
  receivedBy: ReceiverChoice | null = null,
): InvoiceInput {
  const terms = text(values['paymentTermsDays']);
  return {
    customerId,
    establishmentId: text(values['establishmentId']),
    supplyDate: text(values['supplyDate']),
    paymentTermsDays: terms === null ? null : Number(terms),
    customerReference: text(values['customerReference']),
    notesPrinted: text(values['notesPrinted']),
    notesInternal: text(values['notesInternal']),
    discountAmount: text(values['discountAmount']),
    operationCategory:
      OPERATION_CATEGORIES.find((category) => category === values['operationCategory']) ?? null,
    purchaseAttestationNumber: text(values['purchaseAttestationNumber']),
    purchaseAttestationDate: text(values['purchaseAttestationDate']),
    documentTaxComponentIds: [...documentTaxComponentIds],
    lines: lines.controls.map((group) => sentLine(group)),
    receivedBy,
  };
}

/** A line as the API takes it: what its fields no longer ask is not sent. */
function sentLine(group: LineGroup): InvoiceLineInput {
  const line = group.getRawValue();
  const left = leftBefore(group) !== null;
  return {
    productId: line.productId === '' ? null : line.productId,
    description: typedText(line.description),
    quantity: typedText(line.quantity),
    unitId: line.unitId,
    unitPriceNet: typedText(line.unitPriceNet),
    ...lineDiscount(line),
    taxComponentIds: [...line.taxComponentIds],
    sourceDeliveryNoteLineId:
      line.sourceDeliveryNoteLineId === '' ? null : line.sourceDeliveryNoteLineId,
    lotCode: namesALot(group) ? text(line.lotCode) : null,
    // Only goods come back, so a line with no product never says so, whatever was ticked before the product went.
    returned: line.returned && line.productId !== '',
    deductsInvoiceId: line.deductsInvoiceId === '' ? null : line.deductsInvoiceId,
    section: text(line.section),
    creditedLineId: line.creditedLineId === '' ? null : line.creditedLineId,
    leftWithLineId: left ? line.leftWithLineId : null,
    alreadyOut: left && line.alreadyOut,
  };
}

/**
 * Whether lines of goods are handed over by the invoice itself, as the API reads them: a line naming a product, neither
 * taken from a delivery note, which handed those goods over, nor giving a deposit back.
 */
export function handsGoods(
  lines: readonly {
    productId: string | null;
    sourceDeliveryNoteLineId: string | null;
    deductsInvoiceId: string | null;
  }[],
): boolean {
  return lines.some(
    (line) =>
      (line.productId ?? '') !== '' &&
      (line.sourceDeliveryNoteLineId ?? '') === '' &&
      (line.deductsInvoiceId ?? '') === '',
  );
}

/** Whether any goods left with an issued invoice itself: not those an invoice before it had already handed over. A list
 * does not say how many those were; the API then asks for the receiver itself. */
export function goodsLeft(lines: readonly InvoiceLine[]): boolean {
  return handsGoods(
    lines.filter(
      (line) =>
        !line.alreadyOut ||
        (line.alreadyOutQuantity !== null &&
          thousandths(line.quantity) > thousandths(line.alreadyOutQuantity)),
    ),
  );
}

/** The longest reference a payment keeps, as the API's `PaymentDetails::REFERENCE_MAX` counts it. */
export const PAYMENT_REFERENCE_MAX = 64;

/** A payment: its day, amount, method, and the reference and notes kept with it. */
export function paymentForm(): FormDescriptor {
  return {
    id: 'invoice-payment',
    sections: [
      {
        id: 'payment',
        title: 'invoices.payments.record_title',
        fields: [
          { id: 'date', label: 'invoices.payments.date', kind: 'date', required: true },
          {
            id: 'amount',
            label: 'invoices.payments.amount',
            kind: 'decimal',
            required: true,
            maxLength: 16,
            pattern: AMOUNT_PATTERN,
          },
          {
            id: 'method',
            label: 'invoices.payments.method',
            kind: 'select',
            required: true,
            options: PAYMENT_METHODS.map((method) => ({
              value: method,
              label: `invoices.payments.methods.${method}`,
            })),
          },
          {
            id: 'reference',
            label: 'invoices.payments.reference',
            kind: 'text',
            maxLength: PAYMENT_REFERENCE_MAX,
            hint: 'invoices.payments.reference_hint',
          },
          {
            id: 'notes',
            label: 'invoices.payments.notes',
            kind: 'textarea',
            maxLength: 2000,
            span: 2,
          },
        ],
      },
    ],
  };
}

/** The longest reason a credit note states, as the API keeps it. */
export const CREDIT_NOTE_REASON_MAX = 500;

/** Why a credit note corrects its invoice, asked before it is drafted (docs/SPEC.md § 7, 2026-09-24 22:51). */
export function creditNoteForm(): FormDescriptor {
  return {
    id: 'invoice-credit-note',
    sections: [
      {
        id: 'credit-note',
        title: 'invoices.credit_note.title',
        fields: [
          {
            id: 'reason',
            label: 'invoices.credit_note.reason',
            kind: 'textarea',
            required: true,
            maxLength: CREDIT_NOTE_REASON_MAX,
            hint: 'invoices.credit_note.reason_hint',
            span: 2,
          },
        ],
      },
    ],
  };
}

/** A new payment on the company's day, for the whole amount still due, by transfer. */
export function paymentValues(today: string, amountDue: string): FormValues {
  return { date: today, amount: amountDue, method: 'transfer', reference: '', notes: '' };
}

export function paymentInput(values: FormValues): PaymentInput {
  const method = PAYMENT_METHODS.find((each) => each === values['method']) ?? 'other';
  return {
    date: typedText(String(values['date'] ?? '')),
    amount: typedText(String(values['amount'] ?? '')),
    method: method satisfies PaymentMethod,
    reference: text(values['reference']),
    notes: text(values['notes']),
  };
}

function text(value: FieldValue | undefined): string | null {
  const trimmed = typedText(String(value ?? ''));
  return trimmed === '' ? null : trimmed;
}
