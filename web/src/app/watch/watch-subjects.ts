// SPDX-License-Identifier: AGPL-3.0-or-later

import { countAddress } from '../inventory/inventory-types';
import type { IconName } from '../shared/icons/icons';
import type { ListColumn, ListDescriptor, RowAction } from '../shared/list/list-types';
import type { MarginBasis } from '../shared/settings/settings-registry';
import type { WatchRowView } from './watch-view';

/**
 * One subject of « À surveiller » as the screen draws it (docs/SPEC.md § 7, the subject pages): its icon on the
 * overview, and the table of what to act on, with the way into each row. Titles and hints are translated under
 * `watch.subjects.<kind>`; the API says which subjects exist, and this says how each looks.
 */
export interface WatchElsewhere {
  readonly link: string;
  readonly label: string;
  readonly query?: Readonly<Record<string, string>>;
}

export interface WatchSubjectView {
  readonly icon: IconName;
  readonly list: ListDescriptor<WatchRowView>;
  /**
   * The screens that hold the whole of what this subject picks from, or what led to it, linked under its title, each
   * narrowed by `query` to what the subject is about (a list's own filters, as its address names them).
   */
  readonly elsewhere?: readonly WatchElsewhere[];
  /**
   * The permission an action of the list needs beyond the subject's own, by action id: a reader who may see the
   * subject but not do it is not offered it, since an action that only refuses is no action. Such a subject has a
   * `hint_reader` text beside its `hint`, which {@link hintKey} shows that reader.
   */
  readonly actionPermissions?: Readonly<Record<string, string>>;
}

/**
 * The list a reader is offered: the subject's, less each action whose permission the reader lacks, and less every link
 * to a page they may not open (`opens`). A subject is seen by the right of what it watches, its rows may lead to another
 * record's page (a product, from the invoices), and a link that answers « not allowed » is no way in: such a row is
 * written without one, judged row by row since one subject may name records of several kinds.
 */
export function permittedList(
  view: WatchSubjectView,
  may: (permission: string) => boolean,
  opens: (commands: readonly unknown[]) => boolean,
): ListDescriptor<WatchRowView> {
  const needs = view.actionPermissions ?? {};
  const { link, actions = [] } = view.list;
  const open = (commands: unknown[] | null | undefined): unknown[] | null =>
    commands && opens(commands) ? commands : null;
  return {
    ...view.list,
    ...(link === undefined ? {} : { link: (row: WatchRowView) => open(link(row)) }),
    actions: actions
      .filter((action) => {
        const permission = needs[action.id];
        return permission === undefined || may(permission);
      })
      .map((action) =>
        action.link === undefined
          ? action
          : {
              ...action,
              shown: (row: WatchRowView) =>
                (action.shown?.(row) ?? true) && open(action.link?.(row)) !== null,
            },
      ),
  };
}

/** The ways elsewhere a reader is offered: those whose screen they may open. */
export function permittedElsewhere(
  view: WatchSubjectView,
  opens: (commands: readonly unknown[]) => boolean,
): readonly WatchElsewhere[] {
  return (view.elsewhere ?? []).filter((way) => opens([way.link]));
}

/** The columns of a margin as a share of the price, and of the same margin as a share of the cost. */
const MARKUP_COLUMNS: Readonly<Record<string, string>> = {
  previousMargin: 'previousMarkup',
  margin: 'markup',
};

/**
 * A subject's table as a reader who reads a margin as a share of the cost sees it: each margin column says the markup,
 * its id kept, so a layout that placed or hid it keeps doing so. A table with no margin is handed back as it is.
 */
export function withMarginBasis(
  list: ListDescriptor<WatchRowView>,
  basis: MarginBasis,
): ListDescriptor<WatchRowView> {
  if (basis === 'margin' || !list.columns.some((column) => column.id in MARKUP_COLUMNS))
    return list;
  return {
    ...list,
    columns: list.columns.map((column) => {
      const markup = MARKUP_COLUMNS[column.id];
      // The markup's words and value in the margin column itself.
      return markup === undefined
        ? column
        : { ...column, label: cell(markup).label, value: cell(markup).value };
    }),
  };
}

/**
 * The hint a reader is shown under a subject's title: its own, or, for a reader who may not do an action the subject
 * asks for (`actionPermissions`), its `hint_reader`, which says who does it rather than telling them to.
 */
export function hintKey(kind: string, may: (permission: string) => boolean): string {
  const needs = Object.values(subjectView(kind)?.actionPermissions ?? {});
  return `watch.subjects.${kind}.${needs.every(may) ? 'hint' : 'hint_reader'}`;
}

const COLUMNS = 'watch.columns';

function cell(
  id: string,
  options: Pick<ListColumn<WatchRowView>, 'align' | 'width' | 'hideable' | 'priority'> = {},
): ListColumn<WatchRowView> {
  return { id, label: `${COLUMNS}.${id}`, value: (view) => view.cells[id] ?? '', ...options };
}

/** What a column of days says, as the row's own signed figure turned the way the column reads. */
function daysColumn(
  id: string,
  label: string,
  turn: (days: number) => number,
): ListColumn<WatchRowView> {
  return {
    id,
    label: `${COLUMNS}.${label}`,
    value: (view) => turn(Number(view.cells['days'] ?? 0)),
    align: 'end',
    width: 150,
  };
}

/** The overdue invoices of one customer: the invoices list reads `status` and `q` from its address. */
const INVOICES_OF_CUSTOMER: RowAction<WatchRowView> = {
  id: 'see-invoices',
  label: 'watch.actions.see_invoices',
  labelParams: (view) => ({ name: String(view.cells['customer'] ?? '') }),
  icon: 'receipt_long',
  link: () => ['/invoices'],
  linkQuery: (view) => ({ status: 'overdue', q: String(view.cells['customer'] ?? '') }),
};

/** The invoice a cheque or traite was received against, where it is deposited and cashed. */
const OPEN_INVOICE: RowAction<WatchRowView> = {
  id: 'open-invoice',
  label: 'watch.actions.open_invoice',
  labelParams: (view) => ({ name: String(view.cells['invoice'] ?? '') }),
  icon: 'receipt_long',
  link: (view) => ['/invoices', view.row.subjectId],
  shown: (view) => view.row.subjectId !== null,
};

/** The delivery note, invoice or credit note whose stock move failed: its page moves it again or says it is settled. */
function failedMoveDocument(view: WatchRowView): unknown[] {
  const move = String(view.row.params['move'] ?? '');
  return [move.startsWith('delivery_note') ? '/delivery-notes' : '/invoices', view.row.subjectId];
}

const OPEN_DOCUMENT: RowAction<WatchRowView> = {
  id: 'open-document',
  label: 'watch.actions.open_document',
  labelParams: (view) => ({ name: String(view.cells['number'] ?? '') }),
  icon: 'sync_problem',
  link: failedMoveDocument,
};

/** The product page, where its stock, its lots and its reorder points are. */
const OPEN_PRODUCT: RowAction<WatchRowView> = {
  id: 'open-product',
  label: 'watch.actions.open_product',
  labelParams: (view) => ({ name: String(view.cells['product'] ?? '') }),
  icon: 'inventory_2',
  link: (view) => ['/products', view.row.subjectId],
  shown: (view) => view.row.subjectId !== null,
};

/** The place's count sheet on the row's product and lot, the one « Compter » the stock tab's rows open too. */
function countAt(view: WatchRowView): ReturnType<typeof countAddress> {
  const lot = view.row.params['lot'];
  return countAddress(
    view.row.subjectId ?? '',
    String(view.row.params['locationId'] ?? ''),
    lot === undefined ? null : String(lot),
  );
}

/**
 * Count mode at the place that went below zero, with a line for the product (and its lot) waiting for what is really
 * there: recording it sets the place to what was found, and the row leaves the subject.
 */
const COUNT_AT_PLACE: RowAction<WatchRowView> = {
  id: 'count',
  label: 'watch.actions.count',
  labelParams: (view) => ({ name: String(view.cells['product'] ?? '') }),
  icon: 'checklist',
  link: (view) => countAt(view).path,
  linkQuery: (view) => countAt(view).query,
  next: () => true,
  shown: (view) => view.row.subjectId !== null && view.row.params['locationId'] !== undefined,
};

/** The draft itself, where its amount is checked against the bill and the expense recorded. */
const OPEN_EXPENSE: RowAction<WatchRowView> = {
  id: 'open-expense',
  label: 'watch.actions.open_expense',
  labelParams: (view) => ({ name: String(view.cells['description'] ?? '') }),
  icon: 'receipt_long',
  link: (view) => ['/expenses', view.row.subjectId],
  shown: (view) => view.row.subjectId !== null,
};

/** The product page, whose notice says the margin before and now and settles it. */
const REVIEW_PRICE: RowAction<WatchRowView> = {
  id: 'review-price',
  label: 'watch.actions.review_price',
  labelParams: (view) => ({ name: String(view.cells['product'] ?? '') }),
  icon: 'sell',
  link: (view) => ['/products', view.row.subjectId],
  shown: (view) => view.row.subjectId !== null,
};

/** The movements page, where a cost reader enters the cost of a receipt left « à compléter ». */
const ENTER_RECEIPT_COST: RowAction<WatchRowView> = {
  id: 'enter-cost',
  label: 'watch.actions.enter_cost',
  labelParams: (view) => ({ name: String(view.cells['product'] ?? '') }),
  icon: 'request_quote',
  link: () => ['/stock/movements'],
  linkQuery: (view) => receiptCostQuery(view),
  shown: (view) => view.row.subjectId !== null,
};

/** The receipt and what it received, which the movements page opens on and asks the cost of. */
function receiptCostQuery(view: WatchRowView): Record<string, string> {
  return {
    productId: String(view.row.params['productId'] ?? ''),
    costOf: view.row.subjectId ?? '',
  };
}

/** The draft, where whoever may validate it reads it through and validates it. */
const OPEN_DELIVERY_NOTE: RowAction<WatchRowView> = {
  id: 'open-delivery-note',
  label: 'watch.actions.open_note',
  labelParams: (view) => ({ name: String(view.cells['customer'] ?? '') }),
  icon: 'fact_check',
  link: (view) => ['/delivery-notes', view.row.subjectId],
  shown: (view) => view.row.subjectId !== null,
};

/** The order, where its goods are received. */
const OPEN_QUOTE: RowAction<WatchRowView> = {
  id: 'open-quote',
  label: 'watch.actions.open_quote',
  labelParams: (view) => ({ name: String(view.cells['number'] ?? '') }),
  icon: 'request_quote',
  link: (view) => ['/quotes', view.row.subjectId],
  shown: (view) => view.row.subjectId !== null,
};

/** A draft its customer's or the company's regime would refuse: its page takes the left-out taxes off. */
function openDraft(id: string, path: string, icon: IconName): RowAction<WatchRowView> {
  return {
    id,
    label: 'watch.actions.open_draft',
    labelParams: (view) => ({ name: String(view.cells['customer'] ?? '') }),
    icon,
    link: (view) => [path, view.row.subjectId],
    shown: (view) => view.row.subjectId !== null,
  };
}

/** The columns of a draft the regime would refuse: whose it is, and the taxes it may not carry. */
function refusedDraft(
  id: string,
  path: string,
  action: RowAction<WatchRowView>,
): ListDescriptor<WatchRowView> {
  return {
    id,
    rowId: (view) => view.id,
    link: (view) => [path, view.row.subjectId],
    linkColumn: 'customer',
    columns: [cell('customer', { hideable: false }), cell('taxes', { priority: 'high' })],
    actions: [action],
  };
}

const RECEIVE_ORDER: RowAction<WatchRowView> = {
  id: 'receive-order',
  label: 'watch.actions.open_order',
  labelParams: (view) => ({ name: String(view.cells['number'] ?? '') }),
  icon: 'move_to_inbox',
  link: (view) => ['/purchases', view.row.subjectId],
  shown: (view) => view.row.subjectId !== null,
};

function productList(
  id: string,
  columns: ListColumn<WatchRowView>[],
): ListDescriptor<WatchRowView> {
  return {
    id: `watch-${id}`,
    rowId: (view) => view.id,
    link: (view) => ['/products', view.row.subjectId],
    linkColumn: 'product',
    columns: [cell('product', { hideable: false }), cell('reference', { width: 140 }), ...columns],
    actions: [OPEN_PRODUCT],
  };
}

/** A vendor's page, where its name and its mark are seen to. */
const OPEN_VENDOR: RowAction<WatchRowView> = {
  id: 'open-vendor',
  label: 'watch.actions.open_vendor',
  labelParams: (view) => ({ name: String(view.cells['vendor'] ?? '') }),
  icon: 'storefront',
  link: (view) => ['/vendors', view.row.subjectId],
  shown: (view) => view.row.subjectId !== null,
};

/** A customer's page, where its numbers and its mark are seen to. */
const OPEN_CUSTOMER: RowAction<WatchRowView> = {
  id: 'open-customer',
  label: 'watch.actions.open_customer',
  labelParams: (view) => ({ name: String(view.cells['customer'] ?? '') }),
  icon: 'contacts',
  link: (view) => ['/customers', view.row.subjectId],
  shown: (view) => view.row.subjectId !== null,
};

/**
 * What a record of a subject lacks, beside its name and number: the reasons are the subject itself and run as long as
 * there are, kept and scrolled to, never given way; the note gives way first.
 */
function checkList(
  id: string,
  subject: 'vendor' | 'customer',
  link: string,
  action: RowAction<WatchRowView>,
): ListDescriptor<WatchRowView> {
  return {
    id: `watch-${id}`,
    rowId: (view) => view.id,
    link: (view) => [link, view.row.subjectId],
    linkColumn: subject,
    columns: [
      cell(subject, { hideable: false }),
      cell('number', { width: 140 }),
      cell('reasons', { priority: 'high', hideable: false }),
      cell('note'),
    ],
    actions: [action],
  };
}

/** Every subject the API can name, in the order the overview lists them when it names several. */
export const WATCH_SUBJECTS: Readonly<Record<string, WatchSubjectView>> = {
  // A draft carrying a tax its customer's regime or the company's own leaves out, after a regime changed: issuing it is
  // refused until the tax is taken off on its page (each kind is what its issue, send or validation refuses).
  'invoices.regime_refuses_tax': {
    icon: 'receipt_long',
    list: refusedDraft(
      'watch-invoices-regime-refuses-tax',
      '/invoices',
      openDraft('open-invoice-draft', '/invoices', 'receipt_long'),
    ),
    actionPermissions: { 'open-invoice-draft': 'invoice.write' },
    elsewhere: [{ link: '/invoices', label: 'watch.elsewhere.drafts', query: { status: 'draft' } }],
  },
  'quote.regime_refuses_tax': {
    icon: 'request_quote',
    list: refusedDraft(
      'watch-quotes-regime-refuses-tax',
      '/quotes',
      openDraft('open-quote-draft', '/quotes', 'request_quote'),
    ),
    elsewhere: [{ link: '/quotes', label: 'watch.elsewhere.drafts', query: { status: 'draft' } }],
  },
  'delivery_note.regime_refuses_tax': {
    icon: 'local_shipping',
    list: refusedDraft('watch-notes-regime-refuses-tax', '/delivery-notes', OPEN_DELIVERY_NOTE),
    actionPermissions: { 'open-delivery-note': 'delivery_note.write' },
    elsewhere: [
      { link: '/delivery-notes', label: 'watch.elsewhere.drafts', query: { status: 'draft' } },
    ],
  },
  'invoices.instruments_due': {
    icon: 'payments',
    list: {
      id: 'watch-instruments-due',
      rowId: (view) => view.id,
      link: (view) => ['/invoices', view.row.subjectId],
      linkColumn: 'invoice',
      // A phone's card leads with the name, the code under it (design proposal § 4, « Phone card »).
      cardTitle: 'customer',
      cardSubtitle: ['invoice', 'kind'],
      cardAmount: ['amount'],
      columns: [
        cell('invoice', { hideable: false }),
        cell('customer'),
        cell('kind', { width: 110 }),
        cell('number', { width: 150 }),
        cell('bank', { width: 150 }),
        cell('amount', { align: 'end', width: 170, priority: 'high' }),
        daysColumn('due_days', 'due_days', (days) => -days),
      ],
      actions: [OPEN_INVOICE],
    },
    actionPermissions: { 'open-invoice': 'payment.write' },
    elsewhere: [{ link: '/instruments', label: 'invoices.portfolio.open' }],
  },
  'invoices.late_customer': {
    icon: 'schedule',
    list: {
      id: 'watch-late-customer',
      rowId: (view) => view.id,
      link: () => ['/invoices'],
      linkQuery: (view) => ({ status: 'overdue', q: String(view.cells['customer'] ?? '') }),
      linkColumn: 'customer',
      columns: [
        cell('customer', { hideable: false }),
        cell('invoices', { align: 'end', width: 110 }),
        cell('amount', { align: 'end', width: 170, priority: 'high' }),
        daysColumn('late_days', 'late_days', (days) => days),
      ],
      actions: [INVOICES_OF_CUSTOMER],
    },
  },
  'invoices.unsold_products': {
    icon: 'sell',
    list: productList('unsold-products', [
      daysColumn('unsold_days', 'unsold_days', (days) => days),
    ]),
  },
  // A place a sale took below zero, reorder point or not: counted there, it leaves by itself.
  'stock.below_zero': {
    icon: 'arrow_downward',
    list: {
      ...productList('below-zero', [
        cell('lot', { width: 140 }),
        cell('establishment'),
        cell('location'),
        cell('onHand', { align: 'end', width: 130, priority: 'high' }),
      ]),
      actions: [COUNT_AT_PLACE, OPEN_PRODUCT],
    },
    actionPermissions: { count: 'stock.write' },
    // The stock tab's own « Sous zéro », which holds exactly these rows, and the sales that took them there.
    elsewhere: [
      { link: '/stock', label: 'watch.elsewhere.below_zero', query: { negative: 'yes' } },
      {
        link: '/stock/movements',
        label: 'watch.elsewhere.sold_without_stock',
        query: { withoutStock: 'yes' },
      },
    ],
  },
  'stock.reorder_point': {
    icon: 'inventory_2',
    list: productList('reorder-point', [
      cell('establishment'),
      cell('onHand', { align: 'end', width: 130, priority: 'high' }),
      cell('point', { align: 'end', width: 130 }),
    ]),
  },
  'stock.running_out': {
    icon: 'hourglass_top',
    list: productList('running-out', [
      cell('onHand', { align: 'end', width: 130, priority: 'high' }),
      daysColumn('days_left', 'days_left', (days) => days),
    ]),
  },
  'stock.lot_expired': {
    icon: 'error',
    list: productList('lot-expired', [
      cell('lot', { width: 140 }),
      cell('quantity', { align: 'end', width: 120, priority: 'high' }),
      cell('expiresOn', { width: 140 }),
      daysColumn('expired_days', 'expired_days', (days) => -days),
    ]),
  },
  // An invitation whose mail failed for good: the person got no link, so the way in is the members page, to invite again.
  'members.invitation_unsent': {
    icon: 'forward_to_inbox',
    list: {
      id: 'watch-invitation-unsent',
      rowId: (view) => view.id,
      link: () => ['/members'],
      linkColumn: 'email',
      columns: [
        cell('email', { hideable: false }),
        cell('role', { width: 180 }),
        cell('invitedOn', { width: 140 }),
        cell('expiresOn', { width: 140 }),
      ],
    },
  },
  // The company's own contact or an establishment's, which hold no mark to take off: corrected on its page, where the
  // same line shows, and gone from here once it is.
  'company.contacts_to_check': {
    icon: 'contacts',
    list: {
      id: 'watch-contacts-to-check',
      rowId: (view) => view.id,
      link: (view) => [
        view.row.params['record'] === 'profile' ? '/company/profile' : '/company/establishments',
      ],
      linkColumn: 'record',
      columns: [cell('record', { hideable: false }), cell('reasons', { priority: 'high' })],
    },
  },
  // A document whose stock did not move when it was kept: moved again on its page.
  'stock.move_failed': {
    icon: 'sync_problem',
    list: {
      id: 'watch-move-failed',
      rowId: (view) => view.id,
      link: failedMoveDocument,
      linkColumn: 'number',
      columns: [
        cell('number', { hideable: false }),
        cell('move', { priority: 'high' }),
        cell('date', { width: 140 }),
      ],
      actions: [OPEN_DOCUMENT],
    },
    actionPermissions: { 'open-document': 'stock.write' },
  },
  'stock.receipt_cost_to_complete': {
    icon: 'request_quote',
    list: {
      id: 'watch-receipt-cost',
      rowId: (view) => view.id,
      link: () => ['/stock/movements'],
      linkQuery: (view) => receiptCostQuery(view),
      linkColumn: 'product',
      columns: [
        cell('product', { hideable: false }),
        cell('reference', { width: 140 }),
        cell('quantity', { align: 'end', width: 120, priority: 'high' }),
        cell('location'),
        cell('receivedOn', { width: 140 }),
      ],
      actions: [ENTER_RECEIPT_COST],
    },
    // Seen by whoever reads costs; entering one writes the receipt's movement.
    actionPermissions: { 'enter-cost': 'stock.write' },
  },
  // A margin a receipt's cost moved under a kept price: settled on the product, beside its form.
  'product.margin_moved': {
    icon: 'sell',
    list: {
      ...productList('margin-moved', [
        cell('previousMargin', { align: 'end', width: 130 }),
        cell('margin', { align: 'end', width: 130, priority: 'high' }),
        cell('cost', { align: 'end', width: 150 }),
        cell('price', { align: 'end', width: 150 }),
      ]),
      actions: [REVIEW_PRICE],
    },
    actionPermissions: { 'review-price': 'product.write' },
  },
  // Marked by a person or lacking what a product needs here: completed on its page, where each reason is named.
  'product.to_check': {
    icon: 'fact_check',
    // What it lacks is the subject itself and runs as long as its reasons: kept and scrolled to, never given way.
    list: productList('to-check', [
      cell('reasons', { priority: 'high', hideable: false }),
      cell('note'),
    ]),
    actionPermissions: { 'open-product': 'product.write' },
  },
  // Marked by a person or named by a file unsure of it: seen to on the vendor's page.
  'vendor.to_check': {
    icon: 'fact_check',
    list: checkList('vendor-to-check', 'vendor', '/vendors', OPEN_VENDOR),
    actionPermissions: { 'open-vendor': 'vendor.write' },
  },
  // Marked by a person or a business without the number its invoices need: completed on the customer's page.
  'customer.to_check': {
    icon: 'fact_check',
    list: checkList('customer-to-check', 'customer', '/customers', OPEN_CUSTOMER),
    actionPermissions: { 'open-customer': 'customer.write' },
  },
  'stock.lot_expiring': {
    icon: 'event_note',
    list: productList('lot-expiring', [
      cell('lot', { width: 140 }),
      cell('quantity', { align: 'end', width: 120, priority: 'high' }),
      cell('expiresOn', { width: 140 }),
      daysColumn('in_days', 'in_days', (days) => days),
    ]),
  },
  // A clerk's draft waiting for whoever may validate it: read through and validated on its page.
  'delivery_note.to_validate': {
    icon: 'local_shipping',
    list: {
      id: 'watch-to-validate',
      rowId: (view) => view.id,
      link: (view) => ['/delivery-notes', view.row.subjectId],
      linkColumn: 'customer',
      columns: [
        cell('customer', { hideable: false }),
        cell('lines', { align: 'end', width: 110 }),
        cell('hours', { align: 'end', width: 170, priority: 'high' }),
      ],
      actions: [OPEN_DELIVERY_NOTE],
    },
    // Seen by whoever may validate; the page's « Valider » also writes the note.
    actionPermissions: { 'open-delivery-note': 'delivery_note.write' },
    elsewhere: [
      { link: '/delivery-notes', label: 'watch.elsewhere.drafts', query: { status: 'draft' } },
    ],
  },
  // A sent quote still unanswered whose validity ends soon or has ended: the customer is called back, then the quote
  // marked accepted or refused on its page.
  'quote.to_follow_up': {
    icon: 'request_quote',
    list: {
      id: 'watch-quotes-to-follow-up',
      rowId: (view) => view.id,
      link: (view) => ['/quotes', view.row.subjectId],
      linkColumn: 'number',
      // A phone's card leads with the name, the code under it (design proposal § 4, « Phone card »).
      cardTitle: 'customer',
      cardSubtitle: ['number', 'validUntil'],
      columns: [
        cell('number', { hideable: false, width: 160 }),
        cell('customer'),
        cell('validUntil', { width: 140 }),
        daysColumn('ends_days', 'ends_days', (days) => -days),
      ],
      actions: [OPEN_QUOTE],
    },
    elsewhere: [
      { link: '/quotes', label: 'watch.elsewhere.sent_quotes', query: { status: 'sent' } },
    ],
  },
  // An order whose goods are due: received on its page, by whoever receives what the shop buys.
  'purchase_order.to_receive': {
    icon: 'shopping_cart',
    list: {
      id: 'watch-to-receive',
      rowId: (view) => view.id,
      link: (view) => ['/purchases', view.row.subjectId],
      linkColumn: 'number',
      // A phone's card leads with the name, the code under it (design proposal § 4, « Phone card »).
      cardTitle: 'vendor',
      cardSubtitle: ['number', 'expectedOn'],
      columns: [
        cell('number', { hideable: false, width: 160 }),
        cell('vendor'),
        cell('expectedOn', { width: 140 }),
        daysColumn('late_days', 'late_days', (days) => days),
      ],
      actions: [RECEIVE_ORDER],
    },
    elsewhere: [
      {
        link: '/purchases',
        label: 'watch.elsewhere.open_orders',
        query: { status: 'sent,partly_received' },
      },
    ],
  },
  // A draft a recurring expense of variable amount made: its amount is checked on the draft, then it is recorded.
  'expenses.amount_to_check': {
    icon: 'receipt_long',
    list: {
      id: 'watch-amount-to-check',
      rowId: (view) => view.id,
      link: (view) => ['/expenses', view.row.subjectId],
      linkColumn: 'description',
      columns: [
        cell('description', { hideable: false }),
        cell('payee'),
        cell('amount', { align: 'end', width: 170, priority: 'high' }),
        cell('date', { width: 140 }),
      ],
      actions: [OPEN_EXPENSE],
    },
    actionPermissions: { 'open-expense': 'expense.write' },
  },
};

/** How a subject looks, or undefined for a kind this screen does not know yet. */
export function subjectView(kind: string): WatchSubjectView | undefined {
  return Object.hasOwn(WATCH_SUBJECTS, kind) ? WATCH_SUBJECTS[kind] : undefined;
}
