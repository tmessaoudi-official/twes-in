// SPDX-License-Identifier: AGPL-3.0-or-later

import type { PickOption } from '../form/pick-field';
import type { AddToDraft, AddToDrafts } from './add-to-dialog';

/** How many open drafts the picker reads at once: it says how many there are, and reads the next ones on asking. */
export const DRAFTS_SHOWN = 20;

/** The list search that reads a page of one customer's open drafts, or of every customer's. */
export function draftSearch(customerId: string | null, page: number) {
  return {
    page,
    itemsPerPage: DRAFTS_SHOWN,
    q: '',
    status: ['draft' as const],
    customerIds: customerId === null ? [] : [customerId],
    intervals: {},
    order: null,
  };
}

interface DraftRow {
  id: string;
  customerName: string | null;
  customerReference: string | null;
  total: string;
  lines: readonly unknown[];
}

export function draftsOf(page: { rows: readonly DraftRow[]; total: number }): AddToDrafts {
  return { rows: page.rows.map(draftOf), total: page.total };
}

function draftOf(row: DraftRow): AddToDraft {
  return {
    id: row.id,
    customerName: row.customerName,
    customerReference: row.customerReference,
    total: row.total,
    lineCount: row.lines.length,
  };
}

export function customerOf(customer: { id: string; number: string; name: string }): PickOption {
  return { id: customer.id, code: customer.number, name: customer.name };
}
