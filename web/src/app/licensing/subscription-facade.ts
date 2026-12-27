// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { inject, Injectable } from '@angular/core';
import { AuthFacade } from '../auth/auth-facade';
import { StepUp } from '../shared/step-up/step-up';
import { SubscriptionApi, SubscriptionRefused } from './subscription-api';
import type {
  DeclaredPayment,
  SubscriptionError,
  SubscriptionView,
  WaitingPayment,
} from './subscription-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/**
 * The working company's subscription, and the payments it declares. A declaration changes what the company may do —
 * it holds an unpaid company open — so the signed-in state is read again afterwards and the whole application
 * follows, not only this page.
 */
@Injectable({ providedIn: 'root' })
export class SubscriptionFacade {
  private readonly api = inject(SubscriptionApi);
  private readonly auth = inject(AuthFacade);
  private readonly stepUp = inject(StepUp);
  private readonly subscriptionSignal = sessionSignal<SubscriptionView | null>(null);
  private readonly waitingSignal = sessionSignal<readonly WaitingPayment[]>([]);
  private readonly waitingReadSignal = sessionSignal(false);
  private readonly state = requestState(codeOf);
  private readonly views = new LatestRequest();
  private readonly waitings = new LatestRequest();
  /** Told apart from "not loaded yet": a company licensing does not manage has no subscription at all. */
  private readonly managedSignal = sessionSignal(true);
  /** What the last refused declaration or decision named: each field with why, the request as a whole at ''. */

  readonly subscription = this.subscriptionSignal.asReadonly();
  readonly waiting = this.waitingSignal.asReadonly();
  /** Whether the queue was read at all: before that, an empty one says nothing of who paid. */
  readonly waitingRead = this.waitingReadSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, which « Réessayer » answers; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  readonly managed = this.managedSignal.asReadonly();
  readonly refusals = this.state.refusals;

  async load(companyId: string): Promise<void> {
    await this.state.read(() => this.readView(companyId));
  }

  /** True when the API kept the declaration; the page then shows what it kept. */
  async declare(companyId: string, payment: DeclaredPayment): Promise<boolean> {
    return this.state.write(() => this.api.declare(companyId, payment), {
      reread: () => this.reread(companyId),
    });
  }

  /** True when the API took the declaration back; the page and the session then show what the company may do without it. */
  async withdraw(companyId: string, declarationId: string): Promise<boolean> {
    return this.state.write(() => this.api.withdraw(companyId, declarationId), {
      reread: () => this.reread(companyId),
    });
  }

  /** An operator's queue: every payment waiting for a decision, across all companies. */
  async loadWaiting(): Promise<void> {
    await this.state.read(() => this.readWaiting());
  }

  async confirm(declarationId: string, periods: number, note: string | null): Promise<boolean> {
    return this.decide(() => this.api.confirm(declarationId, periods, note));
  }

  async reject(declarationId: string, note: string | null): Promise<boolean> {
    return this.decide(() => this.api.reject(declarationId, note));
  }

  private async decide(call: () => Promise<unknown>): Promise<boolean> {
    return this.state.write(
      // A decision is a platform write: it waits for the operator to prove who is at the screen (docs/SPEC.md § 7).
      () =>
        this.stepUp.retrying(
          call,
          (error) => error instanceof SubscriptionRefused && error.code === 'step_up_required',
          'step_up.intro_change',
        ),
      {
        reread: async () => {
          // An operator can decide about the company they are themselves working in, and its status, access and
          // subscription are all things the shell reads from the session.
          await this.auth.refresh();
          await this.readWaiting();
        },
      },
    );
  }

  /** What the company may do has just changed, so the session is read again with the subscription. */
  private async reread(companyId: string): Promise<void> {
    // `refresh`, never `load`: the write succeeded, so a moment without the API afterwards must not sign
    // the person out of a session that is still perfectly valid.
    await this.auth.refresh();
    await this.readView(companyId);
  }

  private readView(companyId: string): Promise<boolean> {
    return this.views.take(
      () => this.api.ofCompany(companyId),
      (view) => {
        this.subscriptionSignal.set(view);
        this.managedSignal.set(view !== null);
      },
    );
  }

  private readWaiting(): Promise<boolean> {
    return this.waitings.take(
      () => this.api.waiting(),
      (waiting) => {
        this.waitingSignal.set(waiting);
        this.waitingReadSignal.set(true);
      },
    );
  }
}

function codeOf(error: unknown): SubscriptionError | UnknownRefusal {
  return error instanceof SubscriptionRefused ? error.code : failureOf(error);
}
