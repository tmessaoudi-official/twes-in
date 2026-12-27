// SPDX-License-Identifier: AGPL-3.0-or-later

import { filterValues, idValues, rangeParams } from '../shared/list/list-filters';
import type { ListDescriptor, ListQuery, ListRangeFilter } from '../shared/list/list-types';
import type { ActivityRow, ActivitySearch } from './activity-types';

/**
 * The kinds of record the journal names, each with its label under `activity.kinds` (the `activity` part): every kind
 * the API declares an action a journal shows on, and no other, as `AuditActionWordsTest` holds them. A kind it no longer
 * knows still shows, under its own code.
 */
export const ACTIVITY_KINDS = [
  'customer',
  'contact',
  'customer_group',
  'product',
  'product_category',
  'price_list',
  'vendor',
  'purchase_order',
  'payment_instrument',
  'recurring_invoice',
  'recurring_expense',
  'quote',
  'invoice',
  'delivery_note',
  'expense',
  'expense_category',
  'stock_location',
  'user',
  'membership',
  'invitation',
  'role',
  'company',
  'establishment',
  'numbering_series',
  'tax_component',
  'unit',
  'custom_field',
  'setting',
  'module',
  'export',
  'support_grant',
  'record_removal',
  'data_erasure',
  'demo_mail',
  'import_run',
  'payment_declaration',
  'product_home_location',
  'product_reorder_point',
  'signup',
  'stock',
  'stock_movement',
  'subscription',
  'text',
  'venue_area',
  'venue_spot',
  'venue_structure',
] as const;

/**
 * The actions the journal says in words, each under `activity.actions.<kind>.<verb>`, written after the person's name:
 * « a émis la facture ». Anything else is shown as the API records it, so a new action is never hidden.
 */
export const ACTIVITY_ACTIONS: readonly string[] = [
  'auth.login',
  'auth.logout',
  'account.lock_lifted',
  'account.sessions_ended_by_owner',
  'company.profile_revised',
  'company.logo_changed',
  'company.logo_removed',
  'company.logo_restored',
  'company.mfa_required_changed',
  'company.closed_down',
  'company.reopened',
  'customer.created',
  'customer.revised',
  'customer.credit_applied',
  'customer.deleted',
  'customer.restored',
  'customer.merged',
  'customer.merge_undone',
  'contact.created',
  'contact.revised',
  'contact.deleted',
  'contact.restored',
  'customer_group.created',
  'customer_group.revised',
  'customer_group.deleted',
  'customer_group.restored',
  'product.created',
  'product.revised',
  'product.photo_added',
  'product.photo_removed',
  'product.photo_restored',
  'product.photo_let_go',
  'product.photos_reordered',
  'product.main_photo_changed',
  'product.deleted',
  'product.restored',
  'product.merged',
  'product.merge_undone',
  'product_category.created',
  'product_category.revised',
  'product_category.deleted',
  'product_category.restored',
  'product_category.merged',
  'product_category.merge_undone',
  'price_list.created',
  'price_list.revised',
  'price_list.deleted',
  'price_list.restored',
  'vendor.created',
  'vendor.revised',
  'vendor.deleted',
  'vendor.restored',
  'vendor.merged',
  'vendor.merge_undone',
  'quote.created',
  'quote.revised',
  'quote.sent',
  'quote.accepted',
  'quote.refused',
  'quote.receiver_corrected',
  'quote.answer_taken_back',
  'quote.cancelled',
  'quote.invoiced',
  'quote.deleted',
  'quote.restored',
  'invoice.created',
  'invoice.revised',
  'invoice.issued',
  'invoice.cancelled',
  'invoice.credited',
  'invoice.receiver_corrected',
  'invoice.deleted',
  'invoice.restored',
  'payment.recorded',
  'payment.deleted',
  'delivery_note.created',
  'delivery_note.revised',
  'delivery_note.validated',
  'delivery_note.delivered',
  'delivery_note.receiver_corrected',
  'delivery_note.cancelled',
  'delivery_note.invoiced',
  'delivery_note.invoice_credited',
  'delivery_note.deleted',
  'delivery_note.restored',
  'expense.created',
  'expense.revised',
  'expense.recorded',
  'expense.paid',
  'expense.deleted',
  'expense.restored',
  'purchase_order.created',
  'purchase_order.revised',
  'purchase_order.sent',
  'purchase_order.received',
  'purchase_order.receiver_corrected',
  'purchase_order.receipt_cancelled',
  'purchase_order.closed',
  'purchase_order.cancelled',
  'purchase_order.deleted',
  'purchase_order.restored',
  'payment_instrument.deleted',
  'payment_instrument.restored',
  'recurring_invoice.deleted',
  'recurring_invoice.restored',
  'recurring_expense.deleted',
  'recurring_expense.restored',
  'expense_category.created',
  'expense_category.revised',
  'expense_category.deleted',
  'expense_category.restored',
  'expense_category.merged',
  'expense_category.merge_undone',
  'stock_location.created',
  'stock_location.revised',
  'stock_location.deleted',
  'stock_location.restored',
  'role.created',
  'role.revised',
  'role.deleted',
  'membership.removed',
  'membership.role_changed',
  'invitation.sent',
  'invitation.accepted',
  'invitation.withdrawn',
  'invitation.expired',
  'setting.changed',
  'setting.reset',
  'module.enabled',
  'module.disabled',
  'export.downloaded',
  'establishment.created',
  'establishment.revised',
  'establishment.deleted',
  'establishment.restored',
  'numbering_series.revised',
  'numbering_series.earlier_day_allowed',
  'numbering_series.earlier_day_ended',
  'tax_component.created',
  'tax_component.revised',
  'unit.created',
  'unit.revised',
  'custom_field.created',
  'custom_field.revised',
  'support_access.granted',
  'support_access.ended',
  'support.entered',
  'support.read',
  'company.approved',
  'company.created',
  'company.period_closed',
  'company.rejected',
  'company.restored',
  'company.suspended',
  'company.suspension_reason_changed',
  'customer.credit_overpaid',
  'data.erased',
  'data.erasure_final',
  'data.erasure_undone',
  'demo.mail_captured',
  'demo.sandbox_claimed',
  'expense.attachment_added',
  'expense.attachment_removed',
  'expense.attachment_restored',
  'expense.vendor_corrected',
  'expense.withholding_classified',
  'import.committed',
  'import.restored',
  'import.undone',
  'instrument.cashed',
  'instrument.deposited',
  'instrument.received',
  'instrument.unpaid',
  'module.interest_recorded',
  'module.interest_withdrawn',
  'password.breach_check_skipped',
  'product_home_location.cleared',
  'product_home_location.set',
  'product_reorder_point.cleared',
  'product_reorder_point.set',
  'quote.attachment_added',
  'quote.attachment_removed',
  'quote.attachment_restored',
  'quote.deposit_drafted',
  'record_removal.final',
  'recurring_expense.created',
  'recurring_expense.drafted',
  'recurring_expense.paused',
  'recurring_expense.revised',
  'recurring_invoice.created',
  'recurring_invoice.drafted',
  'recurring_invoice.paused',
  'recurring_invoice.revised',
  'signup.completed',
  'stock.lot_date_corrected',
  'stock.move_replayed',
  'stock.move_settled',
  'stock_movement.attachment_added',
  'stock_movement.attachment_removed',
  'stock_movement.attachment_restored',
  'subscription.payment_confirmed',
  'subscription.payment_declared',
  'subscription.payment_rejected',
  'subscription.payment_withdrawn',
  'subscription.set',
  'subscription.stopped',
  'text.overridden',
  'text.reset',
  'venue_area.created',
  'venue_area.deleted',
  'venue_area.restored',
  'venue_area.revised',
  'venue_spot.created',
  'venue_spot.deleted',
  'venue_spot.revised',
  'venue_structure.created',
  'venue_structure.deleted',
  'venue_structure.revised',
];

/** The translation key that says an action in words, or null for one said as recorded. */
export function actionKey(action: string): string | null {
  return ACTIVITY_ACTIONS.includes(action) ? `activity.actions.${action}` : null;
}

/** The translation key of a kind of record, or null for a kind not listed. */
export function kindKey(kind: string): string | null {
  return (ACTIVITY_KINDS as readonly string[]).includes(kind) ? `activity.kinds.${kind}` : null;
}

/** Where each kind of record names its fields: the labels of its own form, which the journal reuses. */
const FIELD_LABELS: Readonly<Record<string, string>> = {
  customer: 'customers.fields',
  contact: 'customers.contacts.fields',
  customer_group: 'customers.groups.fields',
  product: 'products.fields',
  product_category: 'products.categories.fields',
  price_list: 'price_lists.fields',
  vendor: 'vendors.fields',
  quote: 'quotes.fields',
  invoice: 'invoices.fields',
  delivery_note: 'delivery_notes.fields',
  expense: 'expenses.fields',
  expense_category: 'expenses.categories.fields',
  stock_location: 'inventory.locations.fields',
  company: 'company.profile.fields',
  establishment: 'company.establishments.fields',
  numbering_series: 'company.numbering.fields',
  custom_field: 'company.custom_fields.fields',
};

/**
 * The translation key that names a field an entry changed: the record's own form label, else the journal's own word
 * for it, else the name as the API recorded it, shown as it is. `has` says whether a key is translated.
 */
export function fieldKey(kind: string, field: string, has: (key: string) => boolean): string {
  const own = FIELD_LABELS[kind];
  for (const key of [
    ...(own === undefined ? [] : [`${own}.${field}`]),
    `activity.field_names.${field}`,
  ]) {
    if (has(key)) return key;
  }
  return field;
}

/** Where a record of the journal opens, for the kinds that have a page of their own. */
const RECORD_ROUTES: Readonly<Record<string, string>> = {
  customer: '/customers',
  product: '/products',
  vendor: '/vendors',
  purchase_order: '/purchases',
  quote: '/quotes',
  invoice: '/invoices',
  delivery_note: '/delivery-notes',
  expense: '/expenses',
};

export function recordLink(row: Pick<ActivityRow, 'entityType' | 'entityId'>): unknown[] | null {
  const route = RECORD_ROUTES[row.entityType];
  return route === undefined || row.entityId === null ? null : [route, row.entityId];
}

const RANGES: ListRangeFilter[] = [{ id: 'at', kind: 'day', label: 'activity.fields.at' }];

// Its search box stands over the columns the API's `q` reads as the page words them, in its reader's language: who did
// it, the action and the kind of record.
export const ACTIVITY_LIST: ListDescriptor<ActivityRow> = {
  id: 'activity',
  rowId: (row) => row.id,
  opensAt: 50,
  defaultSort: { column: 'at', direction: 'desc' },
  columns: [
    {
      id: 'at',
      label: 'activity.fields.at',
      value: (row) => row.at,
      sortable: true,
      hideable: false,
      width: 180,
    },
    {
      id: 'actor',
      label: 'activity.fields.actor',
      value: (row) => row.actorName ?? '',
      hideable: false,
      filterable: true,
      width: 180,
    },
    {
      id: 'action',
      label: 'activity.fields.action',
      value: (row) => row.action,
      hideable: false,
      filterable: true,
    },
    {
      id: 'record',
      label: 'activity.fields.record',
      value: (row) => row.entityType,
      filterable: true,
      // It carries the link that opens the record, and a hidden link is a record nobody can open.
      hideable: false,
    },
    {
      id: 'fields',
      priority: 'low',
      label: 'activity.fields.fields',
      value: (row) => row.fields.join(', '),
      // Drawn through its template, which alone would keep an empty line on a card that changed no field.
      shown: (row) => row.fields.length > 0,
    },
  ],
  filters: [
    {
      id: 'kind',
      asked: ['entityType'],
      label: 'activity.fields.record',
      anyLabel: 'list.filter_any_feminine',
      multiple: true,
      value: (row) => row.entityType,
      options: ACTIVITY_KINDS.map((kind) => ({ value: kind, label: `activity.kinds.${kind}` })),
    },
  ],
  ranges: RANGES,
  picks: [{ id: 'actor', label: 'activity.fields.actor', asked: ['actorId'] }],
};

/**
 * Where a change was made from, a sign-in address the API sends only to a reader holding `audit.address.read`: a
 * field the person cannot read is no column at all, never an empty one, as the products list does with costs.
 */
const ADDRESS_COLUMN: ListDescriptor<ActivityRow>['columns'][number] = {
  id: 'ip',
  label: 'activity.fields.ip',
  value: (row) => row.ip ?? '',
  defaultHidden: true,
  width: 140,
};

/** The journal as this reader is offered it: the sign-in address only to one the API sends it to. */
export function activityList(addresses: boolean): ListDescriptor<ActivityRow> {
  return addresses
    ? { ...ACTIVITY_LIST, columns: [...ACTIVITY_LIST.columns, ADDRESS_COLUMN] }
    : ACTIVITY_LIST;
}

/** What the API is asked for the page of the journal the list shows: every filter is sent, none applied here. */
export function activitySearch(query: ListQuery, entityId: string | null = null): ActivitySearch {
  return {
    page: query.pageIndex + 1,
    itemsPerPage: query.pageSize,
    q: query.query,
    actorIds: idValues(query.filters['actor']),
    entityTypes: filterValues(query.filters['kind']),
    entityId,
    intervals: rangeParams(query.filters, RANGES),
    direction: query.sort?.direction === 'asc' ? 'asc' : 'desc',
  };
}
