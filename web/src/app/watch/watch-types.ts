// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ReadFailure } from '../shared/errors/unknown-refusal';

/** One subject of « À surveiller »: a kind of condition, and how many rows it has (docs/SPEC.md § 7, the subject pages). */
export interface WatchSubject {
  readonly kind: string;
  readonly count: number;
}

/**
 * « À surveiller » in summary: one count per subject the signed-in member may see, most pressing first, and the
 * whole. It carries no row: the home reads it on every load, and a subject's rows come a page at a time.
 */
export interface WatchSummary {
  readonly count: number;
  readonly subjects: readonly WatchSubject[];
  /**
   * In how many seconds to read it again though nothing was written (a draft coming due, an invitation lapsing, the
   * day turning): no change is announced for those, so a screen left open would keep the count it read. Seconds from
   * the answer, never a moment, which this browser's clock would read against its own.
   */
  readonly readAgainIn: number;
}

/** One thing to act on, as the API worked it out: its kind, what it is about and its figures. */
export interface WatchRow {
  readonly kind: string;
  readonly subjectId: string | null;
  readonly params: Readonly<Record<string, string | number>>;
}

/** One page of a subject's rows and how many rows the whole subject holds. */
export interface WatchRowPage {
  readonly rows: readonly WatchRow[];
  readonly total: number;
}

/** Why the summary could not be read. */
export type WatchError = ReadFailure;

/** The API's one answer for a subject that is not there: dealt with, switched off, or not for this role. */
export class WatchSubjectGone extends Error {
  constructor() {
    super('This watch subject is not there.');
  }
}

/**
 * What a condition on this list reads: a change to any of them may add or remove one. Held by the API's
 * `WatchKindsTest` to what each declaration names (`DeclaresWatch::changedBy`): a payment is said as its invoice's
 * change, a cheque or a traite deleted as its own.
 */
export const WATCHED_KINDS = [
  'invoice',
  'payment_instrument',
  'customer',
  'stock',
  'stock_location',
  'delivery_note',
  'purchase_order',
  'quote',
  'product',
  'product_reorder_point',
  'setting',
  'expense',
  'vendor',
  'invitation',
  'company',
  'establishment',
] as const;
