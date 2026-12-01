// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpContextToken, HttpEventType, type HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { catchError, map, throwError } from 'rxjs';
import { SessionData } from './session-data';
import { SessionLeft } from './session-left';

/**
 * Set on `/api/auth/me` alone: its answer is the session as the API holds it, read again after a move it may cross, so
 * it is never dropped. The requests that move the session need no mark: nobody is signed in when a sign-in is asked, a
 * switch and a sign-out name no company path, a company's entry proof names the session's own, and the move each causes
 * comes after its answer.
 */
export const SESSION_ITSELF = new HttpContextToken<boolean>(() => false);

/** The company a request's address names, as the API reads it from its path; null for one naming none. */
const COMPANY_PATH = /^\/api\/companies\/([^/?#]+)\//;

/**
 * An answer is handed over only to the session that asked for it. The facades keep what they read beyond every screen,
 * and `SessionData` forgets it when the session ends or leaves its company; an answer arriving after that wrote the old
 * company's rows, or the person's before, back into what was just forgotten, for the next screens to show. So an
 * answer, a refusal included, is replaced by `SessionLeft` when the person or the company changed while it was on its
 * way, or when its address names a company the session is not in once it answers (a request sent after a switch by a
 * screen still holding the old company). `saidAlready` reads it, so no screen says anything of it. Placed first, so it
 * judges the answer every other interceptor settled on (a request sent again, a proof asked). What is asked with nobody
 * signed in, and `/api/auth/me` (`SESSION_ITSELF`), are never dropped.
 */
export const sessionAnswersInterceptor: HttpInterceptorFn = (request, next) => {
  if (request.context.get(SESSION_ITSELF)) return next(request);
  const session = inject(SessionData);
  const asked = session.now();
  if (asked.person === null) return next(request);
  const named = COMPANY_PATH.exec(request.url)?.[1];
  const company = named === undefined ? null : decodeURIComponent(named);
  const left = (): boolean => {
    const now = session.now();
    return (
      now.person !== asked.person ||
      now.company !== asked.company ||
      (company !== null && now.company !== company)
    );
  };
  return next(request).pipe(
    map((event) => {
      if (event.type === HttpEventType.Response && left()) throw new SessionLeft(request.url);
      return event;
    }),
    catchError((error: unknown) =>
      throwError(() =>
        !(error instanceof SessionLeft) && left() ? new SessionLeft(request.url) : error,
      ),
    ),
  );
};
