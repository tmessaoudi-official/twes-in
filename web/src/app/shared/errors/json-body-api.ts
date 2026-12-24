// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { from, type Observable, of } from 'rxjs';

/**
 * An answer with its body read: a file is asked for as bytes, so its refusal arrives as a Blob of JSON. A body that
 * is not JSON (a gateway's page) is left as it came, and names nothing.
 */
export async function withJsonBody(error: unknown): Promise<unknown> {
  if (!(error instanceof HttpErrorResponse) || !(error.error instanceof Blob)) return error;
  try {
    const body: unknown = JSON.parse(await error.error.text());
    return new HttpErrorResponse({
      error: body,
      headers: error.headers,
      status: error.status,
      statusText: error.statusText,
      url: error.url ?? undefined,
    });
  } catch {
    // failure-kept: a body that is not JSON names no refusal; the answer stays as it came, said by its status.
    return error;
  }
}

/**
 * An answer of the status an interceptor looks for, a refusal's 403 unless it says another, as it reads its code,
 * whatever was asked for. Only a file's waits to be read: any other error is answered at once. The interceptor hands on
 * the error it was given, whose Blob reading here leaves whole.
 */
export function refusalRead(error: unknown, status = 403): Observable<unknown> {
  return error instanceof HttpErrorResponse &&
    error.status === status &&
    error.error instanceof Blob
    ? from(withJsonBody(error))
    : of(error);
}
