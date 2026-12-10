// SPDX-License-Identifier: AGPL-3.0-or-later

import { isDemoRefused } from '../demo/demo-refused-interceptor';
import { sessionLapsed } from '../session/session-lapsed';
import { SessionLeft } from '../session/session-left';
import { nothingFoundSaid } from '../submissions/found-nothing-api';
import { submissionProblemOf } from '../submissions/submission-interceptor';
import { isBusy } from './busy-interceptor';
import { isNumberingRefused } from './numbering-refused-interceptor';
import { isStorageFull } from './storage-full-interceptor';

/**
 * The API's answer each feature refusal was built from. Kept beside the refusal rather than as its `Error.cause`: a
 * cause becomes part of the error as everything else sees it (a spec's equality, a log, the client error report, which
 * would then carry an answer's body), while this link serves `saidAlready` alone.
 */
const answers = new WeakMap<Error, unknown>();

/**
 * A feature's refusal built from what the API answered, which it keeps: the code the screen translates is the
 * feature's, while `saidAlready` can still read the answer underneath it.
 */
export function refusedFor<R extends Error>(answer: unknown, refusal: R): R {
  answers.set(refusal, answer);
  return refusal;
}

/**
 * Whether an interceptor has already said this failure in words, wherever it was asked from: the demo's refusal, a
 * write still being made or made with its answer lost, a delete that found nothing there, a full disk, a session that
 * ended while the page was open (said by the sign-in page the shell goes to), and an answer
 * dropped because the session moved while it was on its way (`SessionLeft`, said by nobody). A screen then shows no
 * error of its own, which would say it a second time or, worse, say something else (a 409 read as « someone changed
 * this », a 404 as the whole invoice lost). Read through the answers a refusal was built from.
 */
export function saidAlready(error: unknown): boolean {
  return answersUnder(error).some(
    (seen) =>
      isDemoRefused(seen) ||
      submissionProblemOf(seen) !== null ||
      isBusy(seen) ||
      isNumberingRefused(seen) ||
      isStorageFull(seen) ||
      nothingFoundSaid(seen) ||
      sessionLapsed(seen) ||
      seen instanceof SessionLeft,
  );
}

/**
 * One read of several whose failure only leaves its item out (null), except an answer dropped because the session
 * moved, which goes on: the items already answered belong to the session left, so whatever gathers them reads
 * `sessionLeft` and writes or says none of them, rather than writing the old company's rows into the next one's.
 */
export function orNone<T>(answer: Promise<T>): Promise<T | null> {
  return answer.catch((error: unknown) => {
    if (sessionLeft(error)) throw error;
    return null;
  });
}

/** Whether this failure is an answer dropped because the session moved while it was on its way (`SessionLeft`). */
export function sessionLeft(error: unknown): boolean {
  return answersUnder(error).some((seen) => seen instanceof SessionLeft);
}

/**
 * A failure and the answers it was built from, the failure first: what a reader of the API's own words looks through
 * when a feature's refusal stands in front of them. Four deep at most, so a refusal built from itself ends.
 */
export function answersUnder(error: unknown): readonly unknown[] {
  const seen: unknown[] = [];
  let next: unknown = error;
  for (let depth = 0; depth < 4 && next !== undefined && next !== null; depth++) {
    seen.push(next);
    next = next instanceof Error ? answers.get(next) : undefined;
  }
  return seen;
}
