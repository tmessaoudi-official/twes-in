// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest } from '../shared/feedback/request-state';
import { type FormAnswer, requestState } from '../shared/feedback/request-state';
import { inject, Injectable } from '@angular/core';
import { SignupApi, SignupRefused } from './signup-api';
import type {
  SignupAvailability,
  SignupCompleted,
  SignupDetails,
  SignupError,
} from './signup-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** Signup as signals: whether it is open, the link being looked at, and how asking and finishing went. */
@Injectable({ providedIn: 'root' })
export class SignupFacade {
  private readonly api = inject(SignupApi);
  private readonly availabilitySignal = sessionSignal<SignupAvailability | null>(null);
  private readonly availabilityUnreadSignal = sessionSignal<SignupError | UnknownRefusal | null>(
    null,
  );
  private readonly linkEmailSignal = sessionSignal<string | null>(null);
  private readonly requestedSignal = sessionSignal(false);
  private readonly completedSignal = sessionSignal<SignupCompleted | null>(null);
  private readonly state = requestState<SignupError | UnknownRefusal>(codeOf);
  private readonly visits = new LatestRequest();

  /** Null until read, and when the API cannot say: neither offered, as it may not exist, nor said to be closed. */
  readonly availability = this.availabilitySignal.asReadonly();
  /** Why it could not be read, null once it was. */
  readonly availabilityUnread = this.availabilityUnreadSignal.asReadonly();
  readonly linkEmail = this.linkEmailSignal.asReadonly();
  readonly requested = this.requestedSignal.asReadonly();
  readonly completed = this.completedSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;

  /**
   * Drops how the last visit ended, its refusal included: this facade outlives the pages that read it, so a page
   * opened again starts on its form, never on a link asked for, a signup finished or a refusal from before.
   */
  forget(): void {
    this.visits.next();
    this.requestedSignal.set(false);
    this.completedSignal.set(null);
    this.linkEmailSignal.set(null);
    this.state.clearError();
  }

  async loadAvailability(): Promise<void> {
    let availability: SignupAvailability | null = null;
    let unread: SignupError | UnknownRefusal | null = null;
    try {
      availability = await this.api.availability();
    } catch (error) {
      unread = codeOf(error);
    }
    // answer-order: the installation's one answer, the same whoever asked it first.
    this.availabilitySignal.set(availability);
    // answer-order: as above.
    this.availabilityUnreadSignal.set(unread);
  }

  async request(email: string, locale: string): Promise<boolean> {
    const latest = this.visits.next();
    return this.run(async () => {
      await this.api.request(email, locale);
      if (latest()) this.requestedSignal.set(true);
      return true;
    }, false);
  }

  async loadLink(token: string): Promise<string | null> {
    this.linkEmailSignal.set(null);
    const latest = this.visits.next();
    return this.run(async () => {
      const email = await this.api.link(token);
      if (!latest()) return null;
      // answer-order: checked just above: a link opened since, or the page left, drops this one's address.
      this.linkEmailSignal.set(email);
      return email;
    }, null);
  }

  /**
   * Makes the account and the company. A refusal naming fields (a company name taken, a password from a breach) is
   * handed back for the form to say under each, and nothing is said around it; any other is the facade's error.
   */
  async complete(token: string, details: SignupDetails): Promise<FormAnswer<SignupCompleted>> {
    return this.state.writeOrRefuse(
      async () => {
        const completed = await this.api.complete(token, details);
        // answer-order: the account just made, which nothing else on the page could have asked for.
        this.completedSignal.set(completed);
        return completed;
      },
      (error) => (error instanceof SignupRefused ? error.refusals : []),
    );
  }

  private async run<T>(call: () => Promise<T>, refused: T): Promise<T> {
    const answer = await this.state.writeAnswer(call);
    return answer === null ? refused : answer;
  }
}

function codeOf(error: unknown): SignupError | UnknownRefusal {
  return error instanceof SignupRefused ? error.code : failureOf(error);
}
