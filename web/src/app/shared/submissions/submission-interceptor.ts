// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse, type HttpInterceptorFn, HttpResponse } from '@angular/common/http';
import { inject, Injector } from '@angular/core';
import { tap } from 'rxjs';
import { Feedback } from '../feedback/feedback';
import { TextsParts } from '../i18n/texts-part';
import { LiveChanges } from '../realtime/live-changes';
import { foundNothing, sayNothingFound } from './found-nothing-api';
import {
  SUBMISSION_IN_PROGRESS,
  SUBMISSION_KEY_HEADER,
  SUBMISSION_UNANSWERED,
  SubmissionKeys,
  writeOf,
} from './submission-keys';

/** The words of a delete that found nothing there, opened into the root when one first arrives: the root's texts are near their budget. */
export const DELETE_GONE_TEXTS = 'delete-gone';

/**
 * Names every write this tab sends with a key (`SubmissionKeys`): the same write sent again before the API answered it
 * for good carries the same key, so a payment or a receipt sent twice is made once. The two answers about a key are
 * said here, wherever the write came from: one still being made, and one made whose answer was lost, which the API
 * also answers a change or a delete that committed before its answer failed. A delete that finds nothing there is
 * said here too, as no longer there, and the tab's screens read again.
 */
export const submissionInterceptor: HttpInterceptorFn = (request, next) => {
  if (request.method === 'GET' || request.method === 'HEAD' || !request.url.startsWith('/api/')) {
    return next(request);
  }
  const feedback = inject(Feedback);
  const say = (error: unknown): void => {
    const problem = submissionProblemOf(error);
    if (problem !== null) {
      feedback.notice(
        problem === SUBMISSION_IN_PROGRESS
          ? 'feedback.submission_in_progress'
          : 'feedback.submission_unanswered',
      );
    }
  };
  if (request.method === 'DELETE') {
    const live = inject(LiveChanges);
    const injector = inject(Injector);
    return next(request).pipe(
      tap({
        error: (error: unknown) => {
          say(error);
          // Sent again after its answer was lost, or of a record someone else removed: what was asked is already so.
          // Said once, as no longer there and never as deleted, whatever screen sent it; the tab reads what it shows.
          if (foundNothing(error)) {
            sayNothingFound(error);
            live.readAgain();
            // Asked through the injector once it arrives, never when built: the texts' own request passes through here.
            void injector
              .get(TextsParts)
              .open(DELETE_GONE_TEXTS)
              .finally(() => feedback.notice('delete_gone.said'));
          }
        },
      }),
    );
  }
  if (request.method !== 'POST') return next(request).pipe(tap({ error: say }));
  const keys = inject(SubmissionKeys);
  const write = writeOf(request.urlWithParams, request.body);
  return next(request.clone({ setHeaders: { [SUBMISSION_KEY_HEADER]: keys.keyFor(write) } })).pipe(
    tap({
      next: (event) => {
        if (event instanceof HttpResponse) keys.answered(write);
      },
      error: (error: unknown) => {
        say(error);
        if (!stillUnanswered(error)) keys.answered(write);
      },
    }),
  );
};

/** Whether the write may not have been made or answered yet: no answer at all, a server error, or one still running. */
function stillUnanswered(error: unknown): boolean {
  if (!(error instanceof HttpErrorResponse)) return true;
  return (
    error.status === 0 ||
    error.status >= 500 ||
    submissionProblemOf(error) === SUBMISSION_IN_PROGRESS
  );
}

/** Which of the two answers about a key an error is, or null for any other. */
export function submissionProblemOf(
  error: unknown,
): typeof SUBMISSION_IN_PROGRESS | typeof SUBMISSION_UNANSWERED | null {
  if (!(error instanceof HttpErrorResponse) || error.status !== 409) return null;
  const body: unknown = error.error;
  if (typeof body !== 'object' || body === null || !('type' in body)) return null;
  return body.type === SUBMISSION_IN_PROGRESS || body.type === SUBMISSION_UNANSWERED
    ? body.type
    : null;
}
