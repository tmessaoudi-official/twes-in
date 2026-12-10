// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  HttpErrorResponse,
  type HttpHeaders,
  type HttpInterceptorFn,
  HttpResponse,
} from '@angular/common/http';
import { ErrorHandler, inject, Injectable } from '@angular/core';
import { tap } from 'rxjs';
import { Feedback } from '../feedback/feedback';
import { RequestActivity } from '../feedback/request-activity';
import { EFFECT_SAYERS, EFFECTS_HEADER, type SaidEffect, saidEffects } from './effects';

/**
 * The sayers' turns, across answers: each speaks once the toast on screen has closed, the page's own outcome or the
 * sayer's before it, so a consequence never replaces one not yet read.
 */
@Injectable({ providedIn: 'root' })
export class EffectsInTurn {
  private readonly feedback = inject(Feedback);
  private last: Promise<void> = Promise.resolve();

  /** `say` runs in its turn; what it throws is handed to `failed`, and the turns go on. */
  queue(say: () => void | Promise<void>, failed: (error: unknown) => void): void {
    this.last = this.last
      .then(() => this.feedback.idle())
      .then(say)
      .catch(failed);
  }
}

/**
 * Says what a piece of work did beyond its subject to whoever says each kind, once the requests its answer set off have
 * answered too (the page reading itself again), so the page's own outcome comes first and does not take their place on
 * screen, one toast showing at a time: each sayer in turn, once the toast before it has closed (`EffectsInTurn`). An
 * answer's `X-Effects` comes here through the interceptor; what a job did on the worker, which no answer carries, comes
 * from whoever followed it to its end. A sayer's failure is reported, never the work's.
 */
@Injectable({ providedIn: 'root' })
export class SayEffects {
  private readonly sayers = inject(EFFECT_SAYERS);
  private readonly errors = inject(ErrorHandler);
  private readonly activity = inject(RequestActivity);
  private readonly turns = inject(EffectsInTurn);

  say(effects: readonly SaidEffect[]): void {
    if (effects.length === 0) return;
    void this.activity.settled().then(() => this.inTurn(effects));
  }

  private inTurn(effects: readonly SaidEffect[]): void {
    for (const sayer of this.sayers) {
      const own = effects.filter((effect) => sayer.kinds.includes(effect.kind));
      if (own.length > 0)
        this.turns.queue(
          () => sayer.say(own),
          (error: unknown) => this.errors.handleError(error),
        );
    }
    const unsaid = effects.filter(
      (effect) => !this.sayers.some((sayer) => sayer.kinds.includes(effect.kind)),
    );
    if (unsaid.length > 0) {
      this.errors.handleError(
        new Error(`No screen says ${unsaid.map((effect) => effect.kind).join(', ')}`),
      );
    }
  }
}

/**
 * Hands what a request did beyond its subject to whoever says it, so the person hears it at once whichever page sent
 * the request: no facade has to remember to ask. A refused answer may name effects too, when the request failed after
 * a unit of work had committed.
 */
export const effectsInterceptor: HttpInterceptorFn = (request, next) => {
  const errors = inject(ErrorHandler);
  const effects = inject(SayEffects);
  const hear = (headers: HttpHeaders): void => {
    const header = headers.get(EFFECTS_HEADER);
    if (header === null) return;
    try {
      effects.say(saidEffects(header));
    } catch (error) {
      errors.handleError(error);
    }
  };
  return next(request).pipe(
    tap({
      next: (event) => {
        if (event instanceof HttpResponse) hear(event.headers);
      },
      error: (error: unknown) => {
        if (error instanceof HttpErrorResponse) hear(error.headers);
      },
    }),
  );
};
