// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { refusalsIn } from '../form/field-refusals';

/**
 * The step-up's HTTP edge: whether the API held a change back until the person proves who they are again (docs/SPEC.md
 * § 7, the step-up list).
 * It says so in one of two shapes: an API Platform write answers a 403 violation with that reason, a plain controller or
 * the platform's wall the `error` code. A file download's refusal arrives as a Blob, which `export-api` reads for itself.
 */
export function stepUpAsked(error: unknown): boolean {
  if (!(error instanceof HttpErrorResponse) || error.status !== 403) return false;
  const body: unknown = error.error;
  return (
    (body as { error?: unknown } | null)?.error === 'step_up_required' ||
    refusalsIn(body).some((refusal) => refusal.reason === 'step_up_required')
  );
}
