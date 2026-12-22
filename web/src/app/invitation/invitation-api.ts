// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import type {
  InvitationInvitationRead,
  InvitationInvitationWriteValidationAccept as InvitationInvitationWrite,
} from '../api/types.gen';
import type { InvitationError, InvitationOffer } from './invitation-types';
import { refusedFor } from '../shared/errors/said-already';
import { refusalsIn } from '../shared/form/field-refusals';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

export class InvitationRefused extends Error {
  constructor(readonly code: InvitationError | UnknownRefusal) {
    super(codeText(code));
  }
}

/** The HTTP edge of the invitation feature. Both calls are made without a session, by design. */
@Injectable({ providedIn: 'root' })
export class InvitationApi {
  private readonly http = inject(HttpClient);

  async offer(token: string): Promise<InvitationOffer> {
    return this.guard(async () => {
      const body = await firstValueFrom(
        this.http.get<InvitationInvitationRead>(`/api/invitations/${encodeURIComponent(token)}`),
      );
      return {
        email: body.email ?? '',
        companyName: body.companyName ?? '',
        roleName: body.roleName ?? '',
        expiresAt: body.expiresAt ?? '',
        hasAccount: body.hasAccount ?? false,
        companyRefused: body.companyRefused ?? false,
        companySuspended: body.companySuspended ?? false,
        companyReason: body.companyReason ?? null,
      };
    });
  }

  /** Creates the account and the membership; the person still has to sign in afterwards. */
  async accept(
    token: string,
    displayName: string | null,
    password: string | null,
  ): Promise<string> {
    // An existing account sends nothing: the API never names nor re-keys an account from a mailed link.
    const details: InvitationInvitationWrite =
      displayName === null || password === null ? {} : { displayName, password };
    return this.guard(async () => {
      const body = await firstValueFrom(
        this.http.post<InvitationInvitationRead>(
          `/api/invitations/${encodeURIComponent(token)}/accept`,
          details,
        ),
      );
      return body.companyName ?? '';
    });
  }

  private async guard<T>(call: () => Promise<T>): Promise<T> {
    try {
      return await call();
    } catch (error) {
      throw refusedFor(error, new InvitationRefused(codeOf(error)));
    }
  }
}

function codeOf(error: unknown): InvitationError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  switch (error.status) {
    case 404:
      return 'not_usable';
    // A refusal names its field: only one of the password is a refused password (a missing name is not), and one of
    // the role says the role it was sent for has gone since, which asking again puts right.
    case 422: {
      const refusals = refusalsIn(error.error);
      const fields = refusals.map((refusal) => refusal.field);
      // Shorter than the length the installation asks (its operator may raise it), or longer than one can be: said as
      // such, never as a breach.
      const length = refusals.find(
        ({ field, reason }) =>
          field === 'password' &&
          (reason === 'password_too_short' || reason === 'password_too_long'),
      );
      if (length !== undefined) {
        return length.reason as 'password_too_short' | 'password_too_long';
      }
      if (fields.includes('password')) {
        return 'password_refused';
      }
      return fields.includes('role') ? 'role_gone' : 'invalid';
    }
    // The link's budget: tried too often from here, which waiting puts right.
    case 429:
      return 'too_many';
    default:
      return unnamedRefusal(error);
  }
}
