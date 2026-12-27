// SPDX-License-Identifier: AGPL-3.0-or-later

import type { IconName } from '../shared/icons/icons';
import { SCHEDULE_TEXTS } from '../shared/schedule/schedule-texts';

/**
 * The notification centre seen from its components. Built by the API adapter (notifications-api.ts) from the
 * generated OpenAPI types, which nothing else imports.
 */
export type NotificationPayload = Readonly<Record<string, string | number | boolean | null>>;

export interface InboxEntry {
  id: string;
  /** a dotted code such as "invitation.accepted"; translated under notifications.types */
  type: string;
  payload: NotificationPayload;
  companyId: string | null;
  createdAt: string;
  readAt: string | null;
}

export interface InboxPage {
  /** newest first */
  items: readonly InboxEntry[];
  /** every unread notification, not only those in items */
  unread: number;
}

/** The types this client has words for; anything newer is shown with a generic line until it does. */
export const KNOWN_NOTIFICATION_TYPES = [
  'invitation.received',
  'invitation.accepted',
  'membership.role_changed',
  'membership.removed',
  'invitation.expired',
  'stock.delivery_note_lines_left_out',
  'stock.delivery_note_moved_no_stock',
  'stock.invoice_lines_left_out',
  'stock.invoice_moved_no_stock',
  'stock.credit_lines_not_returned',
  'stock.credit_lines_returned',
  'stock.credit_moved_no_stock',
  'stock.document_lines_left_out',
  'stock.document_lines_returned',
  'stock.document_moved_no_stock',
  'stock.count_difference',
  'stock.imported',
  'stock.low',
  'invoice.credit_limit_passed',
  'invoice.reminder_due',
  'invoice.late_fee_drafted',
  'invoice.late_fee_not_drafted',
  'invoice.recurring_drafted',
  'invoice.recurring_stopped',
  'expense.recurring_drafted',
  'expense.recurring_stopped',
  'subscription.payment_declared',
  'subscription.payment_withdrawn',
  'subscription.payment_decided',
  'subscription.set',
  'subscription.stopped',
  'subscription.lapsing',
  'company.closed_down',
  'company.reopened',
  'company.removal_near',
  'company.removal_due',
  'module.arrived',
  'support_access.granted',
  'support_access.ended',
  'data.check_failed',
  'mail.not_sent',
  'signup.awaiting_approval',
  'installation.update_available',
  'installation.rolled_back',
  'installation.update_failed',
  'installation.update_refused',
  'installation.update_behind',
  'installation.unhealthy',
  'installation.backup_failed',
  'installation.backup_stopped',
  'installation.address_moved',
  'installation.clock_off',
  'installation.security_updated',
] as const;

/** "invitation.accepted" → "notifications.types.invitation_accepted"; an unknown type → the generic key. */
export function notificationKey(type: string): string {
  return (KNOWN_NOTIFICATION_TYPES as readonly string[]).includes(type)
    ? `notifications.types.${type.replaceAll('.', '_')}`
    : 'notifications.types.unknown';
}

/**
 * The sentence an entry says: its type's own, or the one its record's variant picks from the payload
 * ("subscription.payment_decided" with `decision: "refused"` → "…subscription_payment_decided_refused").
 */
export function sentenceKey(entry: InboxEntry, record: NotificationRecord): string {
  const base = notificationKey(entry.type);
  const value = record.variant === undefined ? undefined : entry.payload[record.variant.field];
  return typeof value === 'string' && record.variant?.values.includes(value) === true
    ? `${base}_${value}`
    : base;
}

/** The texts part an entry's sentence waits in; null when the language's own file holds it. */
export function sentenceTexts(entry: InboxEntry, record: NotificationRecord): string | null {
  return sentenceKey(entry, record) === notificationKey(entry.type)
    ? null
    : (record.variantTexts ?? null);
}

/** The kind's name where a person chooses how it is told: "stock.low" → "notifications.kinds.stock_low". */
export function notificationKindKey(type: string): string {
  return (KNOWN_NOTIFICATION_TYPES as readonly string[]).includes(type)
    ? `notifications.kinds.${type.replaceAll('.', '_')}`
    : 'notifications.kinds.unknown';
}

/** Where a notification leads: its icon, and the screen of its record in this company with the permission it takes. */
export interface NotificationRecord {
  readonly icon: IconName;
  /** null when there is nothing in this company to open */
  readonly route: string | null;
  readonly permission: string | null;
  /** the payload's amounts, which the words write as the screen writes amounts, at the payload's `scale` */
  readonly amounts?: readonly string[];
  /** the payload's quantities, sent at their column's decimals, which the words write without the zeros that say nothing */
  readonly quantities?: readonly string[];
  /** the payload's field naming the unit the quantities are counted in, written after each: « -3 kg » is not « -3 » pieces */
  readonly unit?: string;
  /**
   * A payload field whose value picks the sentence among the type's own (`<key>_<value>`), such as which answer a
   * payment had; a notice without it, or with a value not listed, says the type's general sentence
   */
  readonly variant?: { readonly field: string; readonly values: readonly string[] };
  /** the texts part the variant's sentences wait in, when they are not in the language's own file */
  readonly variantTexts?: string;
  /** the payload's moments, sent as the company's `YYYY-MM-DD HH:mm`, which the words write in the screen's order of a day */
  readonly moments?: readonly string[];
  /** the payload's days, sent as the company's `YYYY-MM-DD`, written the same way */
  readonly days?: readonly string[];
}

// The money and document events (invoice paid, overdue, payment recorded, delivery note delivered) add their rows here.
const RECORDS = new Map<string, NotificationRecord>([
  // An invitation is to another company, and its link is in the mail alone: nothing here to open either.
  ['invitation.received', { icon: 'mail', route: null, permission: null }],
  ['invitation.accepted', { icon: 'group_add', route: '/members', permission: 'user.read' }],
  // The person's own role changed, or they were taken out of a company: the sentence says it all, and a removed person
  // has nothing left there to open. A built-in role is named through its key, the company's own by its name.
  ['membership.role_changed', { icon: 'manage_accounts', route: null, permission: null }],
  ['membership.removed', { icon: 'person_remove', route: null, permission: null }],
  // An invitation that ran out unused leads to the members, where it is listed as expired and sent again.
  ['invitation.expired', { icon: 'mail', route: '/members', permission: 'user.read' }],
  // A delivery note whose stock did not all move: the movements show what did. One whose stock failed to move waits on
  // « À surveiller », which leads to the document, where it is moved again.
  [
    'stock.delivery_note_lines_left_out',
    { icon: 'inventory_2', route: '/stock/movements', permission: 'stock.read' },
  ],
  [
    'stock.delivery_note_moved_no_stock',
    { icon: 'inventory_2', route: '/watch/stock.move_failed', permission: 'stock.read' },
  ],
  [
    'stock.invoice_lines_left_out',
    { icon: 'inventory_2', route: '/stock/movements', permission: 'stock.read' },
  ],
  [
    'stock.invoice_moved_no_stock',
    { icon: 'inventory_2', route: '/watch/stock.move_failed', permission: 'stock.read' },
  ],
  [
    'stock.credit_lines_not_returned',
    { icon: 'inventory_2', route: '/stock/movements', permission: 'stock.read' },
  ],
  // Its goods came back since: the movements show them.
  [
    'stock.credit_lines_returned',
    { icon: 'inventory_2', route: '/stock/movements', permission: 'stock.read' },
  ],
  [
    'stock.credit_moved_no_stock',
    { icon: 'inventory_2', route: '/watch/stock.move_failed', permission: 'stock.read' },
  ],
  // The same, told to whoever acted on the document without keeping the stock: the sentence names it and says the
  // keepers know, who move it again; there is nothing here for this reader to open.
  ['stock.document_lines_left_out', { icon: 'inventory_2', route: null, permission: null }],
  ['stock.document_lines_returned', { icon: 'inventory_2', route: null, permission: null }],
  ['stock.document_moved_no_stock', { icon: 'inventory_2', route: null, permission: null }],
  // A count that found a difference leads to the movements, where the adjustment it wrote is; a product fallen to its
  // reorder point leads to the stock it is reordered from.
  [
    'stock.count_difference',
    {
      icon: 'inventory_2',
      route: '/stock/movements',
      permission: 'stock.read',
      quantities: ['difference'],
      unit: 'unit',
    },
  ],
  // A file whose counts found differences leads to the movements too, where each count it wrote reads as the import's.
  ['stock.imported', { icon: 'inventory_2', route: '/stock/movements', permission: 'stock.read' }],
  [
    'stock.low',
    {
      icon: 'inventory_2',
      route: '/stock',
      permission: 'stock.read',
      quantities: ['on_hand', 'point'],
      unit: 'unit',
    },
  ],
  // An invoice that took a customer past their credit limit leads to the invoices, where the account is read.
  [
    'invoice.credit_limit_passed',
    {
      icon: 'credit_score',
      route: '/invoices',
      permission: 'invoice.read',
      amounts: ['owed', 'limit'],
    },
  ],
  // A late invoice reached a stage of the reminder calendar: the overdue invoices are where it is chased.
  [
    'invoice.reminder_due',
    {
      icon: 'notifications_active',
      route: '/invoices',
      permission: 'invoice.read',
      amounts: ['amount_due'],
    },
  ],
  // The same, with the late fee the stage charged drafted among the invoices, for a person to issue or cancel.
  [
    'invoice.late_fee_drafted',
    {
      icon: 'notifications_active',
      route: '/invoices',
      permission: 'invoice.read',
      amounts: ['amount_due', 'late_fee'],
    },
  ],
  // A fee the stage charges that could not be drafted (its unit gone, a tax named for it retired, the draft refused):
  // the invoices are where it is drafted by hand, and the reason picks the sentence.
  [
    'invoice.late_fee_not_drafted',
    {
      icon: 'notifications_active',
      route: '/invoices',
      permission: 'invoice.read',
      amounts: ['amount_due', 'late_fee'],
      variant: { field: 'reason', values: ['unit_missing', 'tax_retired', 'refused'] },
    },
  ],
  // A recurring invoice drafted its copy, which waits among the invoices to be issued; or it paused itself because
  // the invoice it copies can no longer be copied, which the recurring invoices show. A model still a draft has no
  // number to be named by, and a stop says what stopped it.
  [
    'invoice.recurring_drafted',
    {
      icon: 'event_repeat',
      route: '/invoices',
      permission: 'invoice.read',
      days: ['dueOn'],
      variant: { field: 'model', values: ['draft'] },
      variantTexts: SCHEDULE_TEXTS,
    },
  ],
  [
    'invoice.recurring_stopped',
    {
      icon: 'event_repeat',
      route: '/invoices/recurring',
      permission: 'invoice.read',
      variant: { field: 'cause', values: ['gone', 'cancelled', 'refused'] },
      variantTexts: SCHEDULE_TEXTS,
    },
  ],
  // A recurring expense drafted its copy, which waits among the expenses to be checked and recorded; or it paused
  // itself because the expense it copies can no longer be copied, which the recurring expenses show.
  [
    'expense.recurring_drafted',
    { icon: 'event_repeat', route: '/expenses', permission: 'expense.read', days: ['dueOn'] },
  ],
  [
    'expense.recurring_stopped',
    {
      icon: 'event_repeat',
      route: '/expenses/recurring',
      permission: 'expense.read',
      variant: { field: 'cause', values: ['gone', 'vendor', 'category', 'tax', 'refused'] },
      variantTexts: SCHEDULE_TEXTS,
    },
  ],
  // An operator's: the company that declared it is not one of theirs, so it leads to the platform queue.
  [
    'subscription.payment_declared',
    {
      icon: 'payments',
      route: '/platform',
      permission: 'platform.licensing.manage',
      amounts: ['amount'],
    },
  ],
  // An operator's too: that payment left the queue, taken back by the company.
  [
    'subscription.payment_withdrawn',
    {
      icon: 'payments',
      route: '/platform',
      permission: 'platform.licensing.manage',
      amounts: ['amount'],
    },
  ],
  // An owner's: what the operator answered about the payment their own company declared.
  [
    'subscription.payment_decided',
    {
      icon: 'payments',
      route: '/company/subscription',
      permission: 'subscription.read',
      amounts: ['amount'],
      variant: { field: 'decision', values: ['confirmed', 'refused'] },
    },
  ],
  // An owner's: an operator set or stopped what their company pays, which the subscription page says.
  [
    'subscription.set',
    { icon: 'card_membership', route: '/company/subscription', permission: 'subscription.read' },
  ],
  [
    'subscription.stopped',
    { icon: 'card_membership', route: '/company/subscription', permission: 'subscription.read' },
  ],
  // An owner's: the time their company paid for ends soon, and the subscription page is where a payment is declared.
  [
    'subscription.lapsing',
    {
      icon: 'card_membership',
      route: '/company/subscription',
      permission: 'subscription.read',
      days: ['covered_until', 'grace_until'],
    },
  ],
  // An owner closed the company down: the notice above every page says until when it is kept and may reopen, and offers it.
  [
    'company.closed_down',
    {
      icon: 'domain_disabled',
      route: '/',
      permission: null,
      moments: ['reopen_until'],
      days: ['retain_until'],
    },
  ],
  [
    'company.reopened',
    { icon: 'business', route: '/company/profile', permission: 'company.settings' },
  ],
  // An owner's: the closed company goes for good soon, and its accounting files are what is still taken from it.
  [
    'company.removal_near',
    {
      icon: 'domain_disabled',
      route: '/accounting-export',
      permission: 'accounting.export',
      days: ['retain_until'],
    },
  ],
  // An operator's: a closed company goes for good soon, seen in the platform's list.
  [
    'company.removal_due',
    {
      icon: 'domain_disabled',
      route: '/platform',
      permission: 'platform.company.approve',
      days: ['retain_until'],
    },
  ],
  // A module the company asked « Me prévenir » for has arrived: switched on from the modules page.
  [
    'module.arrived',
    { icon: 'extension', route: '/company/modules', permission: 'company.settings' },
  ],
  // Another owner opened or closed « Accès du support », or the installation closed it: the page where it is seen, closed,
  // and opened again.
  [
    'support_access.granted',
    {
      icon: 'support_agent',
      route: '/company/support-access',
      permission: 'company.settings',
      moments: ['until'],
    },
  ],
  [
    'support_access.ended',
    {
      icon: 'support_agent',
      route: '/company/support-access',
      permission: 'company.settings',
      moments: ['until'],
      variant: { field: 'cause', values: ['installation', 'installation_unnamed'] },
    },
  ],
  // An operator's, about a company not theirs: the mail says it all, and there is nothing here to open.
  ['data.check_failed', { icon: 'notifications', route: null, permission: null }],
  // An operator's: the platform's page counts the mails that never left and says how to send them again.
  [
    'mail.not_sent',
    {
      icon: 'mail',
      route: '/platform',
      permission: 'platform.messages.read',
      // prettier-ignore
      variant: { field: 'mail', values: ['account_deletion', 'account_deletion_kept', 'company_decision', 'notification', 'security_notice'] },
    },
  ],
  // An operator's: the company waits on the platform's page, where it is approved.
  [
    'signup.awaiting_approval',
    { icon: 'business', route: '/platform', permission: 'platform.company.approve' },
  ],
  // The installation's own (scripts/onprem/twes): an owner asks whoever runs it to apply a release, and an operator
  // reads the mail the script sent with the commands; there is nothing in a company to open for either.
  ['installation.update_available', { icon: 'fiber_new', route: null, permission: null }],
  ['installation.rolled_back', { icon: 'undo', route: null, permission: null }],
  ['installation.update_failed', { icon: 'error', route: null, permission: null }],
  ['installation.update_refused', { icon: 'block', route: null, permission: null }],
  ['installation.update_behind', { icon: 'history', route: null, permission: null }],
  ['installation.unhealthy', { icon: 'sync_problem', route: null, permission: null }],
  ['installation.backup_failed', { icon: 'cloud_off', route: null, permission: null }],
  ['installation.backup_stopped', { icon: 'cloud_off', route: null, permission: null }],
  ['installation.address_moved', { icon: 'smartphone', route: null, permission: null }],
  ['installation.clock_off', { icon: 'schedule', route: null, permission: null }],
  ['installation.security_updated', { icon: 'security', route: null, permission: null }],
]);

export function notificationRecord(type: string): NotificationRecord {
  return RECORDS.get(type) ?? { icon: 'notifications', route: null, permission: null };
}
