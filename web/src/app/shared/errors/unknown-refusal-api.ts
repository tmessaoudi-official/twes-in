// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { refusalsIn } from '../form/field-refusals';
import { SessionLeft } from '../session/session-left';
import { LoadFailed } from './load-failed';
import { answersUnder } from './said-already';
import { PAGE_FAULT, type UnknownRefusal } from './unknown-refusal';

/**
 * No answer at all, or a gateway answering for an API that is restarting: a lost connection, never a refusal, which
 * every reader of an unknown answer, the activity bar and the phone's pairing read alike. A 503 the API gave naming
 * its reason (the PDF renderer that did not answer, a file it could not prepare) is the API answering, not one of them.
 */
export const UNREACHABLE_STATUSES: ReadonlySet<number> = new Set([0, 502, 503, 504]);

export { LoadFailed, loaded } from './load-failed';

/** Nothing answered, a gateway answered for a restarting API, or a part of the page could not be fetched. */
export function isUnreachable(error: unknown): boolean {
  return (
    error instanceof LoadFailed ||
    (error instanceof HttpErrorResponse &&
      UNREACHABLE_STATUSES.has(error.status) &&
      // A 502 or 504 is the gateway's own; only the API answers 503 naming why.
      !(error.status === 503 && namesItsReason(error.error)))
  );
}

/**
 * The same rule for an answer whose body may still be bytes: a file asked for as a Blob brings its JSON as one, read
 * before the rule, so a renderer that did not answer is never said as the server out of reach.
 */
export async function unreachableAnswer(error: unknown): Promise<boolean> {
  return isUnreachable(await withJsonBody(error));
}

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

/** Whether a body is the API's own answer naming why: an `{error}` code, or a refusal carrying its reason. */
function namesItsReason(body: unknown): boolean {
  if (typeof body !== 'object' || body === null) return false;
  const code = (body as Record<string, unknown>)['error'];
  if (typeof code === 'string' && code !== '') return true;
  return refusalsIn(body).some((refusal) => refusal.reason !== null);
}

/**
 * A failure a reader or a screen has no case of its own for: the network stays the network (an answer for a session
 * that moved is said nowhere, so it reads as one); an answer the API gave is named by its code; anything else is the
 * page's own fault, such as an answer it could not map, reported to the API's error log through the browser's error
 * path and said in its own sentence (`PAGE_FAULT`), never as a server out of reach.
 */
export function failureOf(error: unknown): 'network' | UnknownRefusal {
  // Another feature's refusal is read through the answer it was built from (`refusedFor`): its network stays the
  // network, its answer is named by its code.
  const under = answersUnder(error);
  if (under.some((seen) => isUnreachable(seen) || seen instanceof SessionLeft)) return 'network';
  const answer = under.find((seen) => seen instanceof HttpErrorResponse);
  if (answer instanceof HttpErrorResponse) return unknownRefusal(answer);
  // One with no answer under it says its own code: a fault it read was reported where it was read.
  const code = refusalCode(error);
  if (code !== null)
    return code === 'network' ? 'network' : typeof code === 'string' ? { unknown: code } : code;
  reportedFault(error);
  return { unknown: PAGE_FAULT };
}

/** The code a feature's refusal carries, a word or an answer it had no words for; null for any other failure. */
function refusalCode(error: unknown): string | UnknownRefusal | null {
  if (!(error instanceof Error) || !('code' in error)) return null;
  const code: unknown = error.code;
  if (typeof code === 'string') return code;
  if (
    typeof code === 'object' &&
    code !== null &&
    'unknown' in code &&
    typeof code.unknown === 'string'
  ) {
    return { unknown: code.unknown };
  }
  return null;
}

/**
 * Reports a failure that is neither an answer, the network nor a session that moved, a fault of the page, and says
 * whether it was one: for a reader that keeps its own word for it, as the phone keeps its send through a lost network.
 */
export function reportedFault(error: unknown): boolean {
  if (error instanceof HttpErrorResponse || isUnreachable(error) || error instanceof SessionLeft) {
    return false;
  }
  globalThis.reportError(error);
  return true;
}

/** What an answer named, for a reader that does not know it: its `{error}`, else its first refusal's reason, else its status. */
export function unknownRefusal(error: HttpErrorResponse): UnknownRefusal {
  const body: unknown = error.error;
  const code =
    typeof body === 'object' && body !== null ? (body as Record<string, unknown>)['error'] : null;
  if (typeof code === 'string' && code !== '') return { unknown: code };
  return { unknown: refusalsIn(body)[0]?.reason ?? String(error.status) };
}

/** What was sent, refused: the statuses a reader's own word for a refused value stands for. */
const SENT_REFUSED: ReadonlySet<number> = new Set([400, 422]);

/**
 * A status the reader names no case for, after its own: a value it sent refused is said in the reader's word
 * (`invalid`, or the `refused` of a flow that tells nothing more), any other answer by the code it named, never as
 * that word, which would tell a person to correct what they typed for a refusal of another kind.
 */
export function unnamedRefusal<W extends string = 'invalid'>(
  error: HttpErrorResponse,
  word: W = 'invalid' as W,
): W | UnknownRefusal {
  return SENT_REFUSED.has(error.status) ? word : unknownRefusal(error);
}
