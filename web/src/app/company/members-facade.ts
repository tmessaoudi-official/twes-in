// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { AuthFacade } from '../auth/auth-facade';
import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { StepUp } from '../shared/step-up/step-up';
import { CompanyApi, CompanyRefused } from './company-api';
import type { CompanyError, MemberRole, MemberRow } from './company-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/**
 * The member list of one company, and what an administrator does to it: invite, withdraw an invitation, change a
 * role, remove, lift the lock on a member's password.
 */
@Injectable({ providedIn: 'root' })
export class MembersFacade {
  private readonly api = inject(CompanyApi);
  private readonly auth = inject(AuthFacade);
  private readonly stepUp = inject(StepUp);
  private readonly membersSignal = sessionSignal<readonly MemberRow[]>([]);
  private readonly state = requestState(codeOf);
  private readonly reads = new LatestRequest();

  readonly members = this.membersSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;

  clearError(): void {
    this.state.clearError();
  }

  async load(companyId: string): Promise<void> {
    await this.state.read(() => this.read(companyId), {
      failed: () => this.membersSignal.set([]),
    });
  }

  /**
   * Returns the row the API answered with, or null when it refused. The row says whether that address
   * became a member or was sent an invitation, which is the only thing the page needs to know afterwards.
   */
  async add(companyId: string, email: string, role: MemberRole): Promise<MemberRow | null> {
    return this.mutate(companyId, () => this.api.addMember(companyId, email, role));
  }

  /** Another role for a member; their own rights follow at once when it is the person signed in. */
  async changeRole(companyId: string, userId: string, role: MemberRole): Promise<boolean> {
    return (
      (await this.mutate(companyId, () => this.api.changeMemberRole(companyId, userId, role))) !==
      null
    );
  }

  /** The lock on a member's password lifted, the owner's alone. */
  async unlock(companyId: string, userId: string): Promise<boolean> {
    return (await this.mutate(companyId, () => this.api.unlockMember(companyId, userId))) !== null;
  }

  async remove(companyId: string, userId: string): Promise<boolean> {
    return (await this.mutate(companyId, () => this.api.removeMember(companyId, userId))) !== null;
  }

  async withdraw(companyId: string, invitationId: string): Promise<boolean> {
    return (
      (await this.mutate(companyId, () => this.api.withdrawInvitation(companyId, invitationId))) !==
      null
    );
  }

  private read(companyId: string): Promise<boolean> {
    return this.reads.take(
      () => this.api.members(companyId),
      (members) => this.membersSignal.set(members),
    );
  }

  private async mutate<T>(companyId: string, call: () => Promise<T>): Promise<T | null> {
    return this.state.writeAnswer(
      // Adding or removing somebody waits for the person to prove who they are again.
      () =>
        this.stepUp.retrying(
          call,
          (error) => error instanceof CompanyRefused && error.code === 'step_up_required',
          'step_up.intro_sensitive',
        ),
      {
        reread: async () => {
          // What was just written can be this person's OWN rights: the session is read again so the menu, the
          // permission-gated controls and the record bars follow at once. `refresh`, never `load`: a moment without
          // the API after a successful write is not a sign-out.
          await this.auth.refresh();
          // Somebody who gave up reading the members is asked for no list the API would answer as a company not found.
          if (!this.auth.hasPermission('user.read')) return;
          await this.read(companyId);
        },
      },
    );
  }
}

function codeOf(error: unknown): CompanyError | UnknownRefusal {
  return error instanceof CompanyRefused ? error.code : failureOf(error);
}
