// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, inject, Injectable } from '@angular/core';
import { Feedback } from '../feedback/feedback';
import { Session } from '../session/session';
import { StepUp } from '../step-up/step-up';
import { CustomerScreenHold } from './customer-screen-hold';

/**
 * Whether the sign-in is held on the customer screen (docs/SPEC.md § 7, 2026-10-06 19:44): the screen a customer may
 * look at, which shows an allow-list the API itself sends. The API keeps the hold in the session and answers nothing
 * else while it lasts, so every tab of the browser, a new one included, is held with it; this only follows what the
 * API said. Leaving takes the password or a passkey, which the API spends, since a customer looking at the screen
 * would otherwise only have to press a button.
 */
@Injectable({ providedIn: 'root' })
export class CustomerView {
  private readonly session = inject(Session);
  private readonly hold = inject(CustomerScreenHold);
  private readonly stepUp = inject(StepUp);
  private readonly feedback = inject(Feedback);

  readonly active = computed(() => (this.session.me()?.customerScreenCompanyId ?? null) !== null);

  /**
   * Holds the sign-in on the working company's screen; false when there is none or the API would not, which it says,
   * since the screen then goes home: a refusal said already (the demo's) is not said again.
   */
  async on(): Promise<boolean> {
    if (this.active()) return true;
    const company = this.session.me()?.company?.id;
    const held = company === undefined ? false : await this.hold.hold(company);
    if (held === false) this.feedback.failure('customer_screen.hold_failed');
    return held === true;
  }

  /** Leaving takes the password or a passkey; true once it is off, false when the person gave up or the API kept it. */
  async leave(): Promise<boolean> {
    if (!this.active()) return true;
    if (!(await this.stepUp.request())) return false;
    const released = await this.hold.release();
    // The person asked to leave and the screen stays: said, or the button reads as doing nothing.
    if (released === false) this.feedback.failure('customer_screen.release_failed');
    return released === true;
  }
}
