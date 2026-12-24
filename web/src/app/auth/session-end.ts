// SPDX-License-Identifier: AGPL-3.0-or-later

import { effect, inject, Injectable, Injector, untracked } from '@angular/core';
import { Router } from '@angular/router';
import { RequestActivity } from '../shared/feedback/request-activity';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { signInAddress } from '../shared/session/return-to';
import { AuthFacade } from './auth-facade';

/**
 * A session that ended while a page was open (expired, or ended from another device) sends the person back to sign in
 * with a word of why, instead of leaving the page failing one request at a time. Held by the root, so every signed-in
 * page has it: the ones outside the shell (a shut company's, a customer's screen, the second factor) as those inside.
 */
@Injectable({ providedIn: 'root' })
export class SessionEnd {
  private readonly activity = inject(RequestActivity);
  private readonly auth = inject(AuthFacade);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly router = inject(Router);
  private readonly injector = inject(Injector);
  /** Whether the question about a lapsed session over unsaved work is on screen. */
  private asking = false;

  constructor() {
    effect(() => {
      if (!this.activity.sessionExpired()) return;
      untracked(() => this.ended());
    });
  }

  private ended(): void {
    this.activity.acknowledgeExpiry();
    const me = this.auth.me();
    // Signed out meanwhile, the person is already on their way to sign in; and every request the lapsed session sends
    // is refused alike: one question at a time.
    if (me === null || this.asking) return;
    if (this.unsaved.count() > 0 && !me.user.demo) void this.askToSignInAgain();
    else this.toSignIn();
  }

  /** The session is forgotten and the sign-in says why; the page's leave question names the session, not a choice. */
  private toSignIn(): void {
    this.auth.sessionEnded();
    this.unsaved.sessionEnded();
    void this.router.navigateByUrl(signInAddress(this.router.url, true));
  }

  /**
   * The session lapsed over unsaved work: the person is asked before anything is forgotten. A demo visitor's sandbox went
   * with the session, so it is not asked. The question comes with its dialog, which the first page has no room for.
   */
  private async askToSignInAgain(): Promise<void> {
    this.asking = true;
    try {
      const { signInAgainOver } = await import('./sign-in-again-dialog');
      if ((await signInAgainOver(this.injector)) === 'sign_in') this.toSignIn();
    } finally {
      this.asking = false;
    }
  }
}
