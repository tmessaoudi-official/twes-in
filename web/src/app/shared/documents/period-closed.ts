// SPDX-License-Identifier: AGPL-3.0-or-later

import { refusalsIn } from '../form/field-refusals';

/**
 * Whether the API refused a document because the company's books are closed through its day: the refusal's reason is
 * `period_closed`, whichever document it was, so every feature's API adapter reads it the same way. It reads the HTTP
 * error by its shape, since only an adapter imports the HTTP client.
 */
export function isPeriodClosed(error: unknown): boolean {
  if (typeof error !== 'object' || error === null) return false;
  const { status, error: body } = error as { status?: unknown; error?: unknown };
  return status === 422 && refusalsIn(body).some((refusal) => refusal.reason === 'period_closed');
}
