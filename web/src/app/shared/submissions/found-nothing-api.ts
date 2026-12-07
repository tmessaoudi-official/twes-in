// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';

/** The deletes said here as no longer there, kept by their answer, so a screen reading one says nothing more. */
const said = new WeakSet<object>();

/**
 * Whether a delete's answer says only that there is nothing there (404 with no code of its own): what the API answers
 * a delete sent again after its first answer was lost, or of a record someone else removed meanwhile. A 404 naming
 * its own code (`session_not_found`, `passkey_not_found`) is its reader's, which has words for it.
 */
export function foundNothing(error: unknown): error is HttpErrorResponse {
  if (!(error instanceof HttpErrorResponse) || error.status !== 404) return false;
  const body: unknown = error.error;
  return !(
    typeof body === 'object' &&
    body !== null &&
    'error' in body &&
    typeof body.error === 'string'
  );
}

/** Keeps a delete's answer as said: `saidAlready` then reads it under every refusal built from it. */
export function sayNothingFound(error: object): void {
  said.add(error);
}

/** Whether this answer is a delete already said as no longer there. */
export function nothingFoundSaid(error: unknown): boolean {
  return typeof error === 'object' && error !== null && said.has(error);
}
