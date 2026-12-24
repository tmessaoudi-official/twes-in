// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import type { SessionEnd } from './session-end';

/**
 * What a 401 says ended the session it was asked with, null when it merely ended. A new password and the account's own
 * deletion leave nobody signed in to ask whether they went through, so this is how one whose answer was lost is known.
 */
export function sessionEndOf(error: unknown): SessionEnd | null {
  if (!(error instanceof HttpErrorResponse) || error.status !== 401) return null;
  const body = error.error as { done?: unknown; finalAt?: unknown } | null;
  if (body?.done === 'password_changed') return { done: 'password_changed', finalAt: null };
  if (body?.done === 'account_deletion' && typeof body.finalAt === 'string')
    return { done: 'account_deletion', finalAt: body.finalAt };
  return null;
}
