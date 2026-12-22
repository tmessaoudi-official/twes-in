// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { inject, Injectable } from '@angular/core';
import { AuthFacade } from '../auth/auth-facade';
import { InvitationApi, InvitationRefused } from './invitation-api';
import type { InvitationError, InvitationOffer } from './invitation-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The state of one invitation link being looked at, and then used. */
@Injectable({ providedIn: 'root' })
export class InvitationFacade {
  private readonly api = inject(InvitationApi);
  private readonly auth = inject(AuthFacade);
  private readonly offerSignal = sessionSignal<InvitationOffer | null>(null);
  private readonly state = requestState(codeOf);
  private readonly offers = new LatestRequest();

  readonly offer = this.offerSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;

  /**
   * Drops the link last looked at and how it went: this facade outlives the page, so a second link never opens on the
   * first one's company or refusal while it is read.
   */
  forget(): void {
    this.offers.next();
    this.offerSignal.set(null);
    this.state.clearError();
  }

  async load(token: string): Promise<InvitationOffer | null> {
    await this.state.read(
      () =>
        this.offers.take(
          () => this.api.offer(token),
          (offer) => this.offerSignal.set(offer),
        ),
      { failed: () => this.offerSignal.set(null) },
    );
    return this.offerSignal();
  }

  /** An address that has an account accepts with neither a name nor a password: the link proves the address. */
  async accept(
    token: string,
    displayName: string | null = null,
    password: string | null = null,
  ): Promise<boolean> {
    return this.state.write(() => this.api.accept(token, displayName, password), {
      // Accepting creates a membership: without this the new company is missing from the switcher, and a person
      // already signed in lands on a shell that does not know they joined.
      reread: () => this.auth.refresh(),
    });
  }
}

function codeOf(error: unknown): InvitationError | UnknownRefusal {
  return error instanceof InvitationRefused ? error.code : failureOf(error);
}
