// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  HttpContextToken,
  HttpErrorResponse,
  type HttpInterceptorFn,
  HttpResponse,
} from '@angular/common/http';
import { inject } from '@angular/core';
import { finalize, tap } from 'rxjs';
import { unreachableAnswer } from '../errors/unknown-refusal-api';
import { sessionEndOf } from '../session/session-end-api';
import { markLapsed } from '../session/session-lapsed';
import { RequestActivity } from './request-activity';

/**
 * Marks a request the person did not wait for (a preference written as they click, a background refresh): it never
 * shows the activity bar, though a failure to reach the API is still noticed.
 */
export const SILENT = new HttpContextToken<boolean>(() => false);

/** Reports every API request to RequestActivity: when it starts and ends, and how it failed. */
export const activityInterceptor: HttpInterceptorFn = (request, next) => {
  if (!request.url.startsWith('/api/')) return next(request);
  const activity = inject(RequestActivity);
  const done =
    request.context.get(SILENT) || activity.quiet() ? () => undefined : activity.started();
  return next(request).pipe(
    tap({
      next: (event) => {
        if (event instanceof HttpResponse) activity.reached();
      },
      error: (error: unknown) => {
        if (!(error instanceof HttpErrorResponse)) return;
        if (error.status === 401) activity.heardEnd(sessionEndOf(error));
        if (error.status !== 503) {
          if (activity.failed(error.status, request.url, refusedAs(error))) markLapsed(error);
          return;
        }
        // Only a 503 may be the API naming a part that did not do its work, its body read first (a file's is bytes):
        // no answer, a 502 or a 504 is said at once.
        void unreachableAnswer(error).then((unreachable) => {
          if (unreachable) activity.failed(error.status, request.url, null);
          else activity.reached();
        });
      },
    }),
    finalize(done),
  );
};

/** The code the API's security layer answers a refusal with, null for any other answer. */
function refusedAs(refusal: HttpErrorResponse): string | null {
  const body = refusal.error as { error?: unknown } | null;
  return typeof body?.error === 'string' ? body.error : null;
}
