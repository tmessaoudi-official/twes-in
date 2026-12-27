// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { refusedFor } from '../shared/errors/said-already';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { refusalsIn } from '../shared/form/field-refusals';

/** A change of address asked for and not confirmed yet. */
export interface WaitingEmail {
  readonly email: string;
  readonly expiresAt: string;
}

const KNOWN = [
  'invalid_email',
  'unchanged',
  'step_up_required',
  'too_many_attempts',
  'invalid_code',
  'email_change_over',
  'email_taken',
] as const;

export type AccountEmailError = (typeof KNOWN)[number] | 'network' | 'invalid';

/** Why the address was kept as it was. */
export class AccountEmailRefused extends Error {
  constructor(readonly code: AccountEmailError | UnknownRefusal) {
    super(codeText(code));
  }
}

/** The HTTP edge of « Votre adresse e-mail »: the only code that knows its endpoints. */
@Injectable({ providedIn: 'root' })
export class AccountEmailApi {
  private readonly http = inject(HttpClient);

  /** The change waiting for its code, or null. */
  async waiting(): Promise<WaitingEmail | null> {
    return this.said(
      this.http.get<{ pending: WaitingEmail | null }>('/api/auth/account/email-change'),
    );
  }

  /** Mails a code to the new address; the change waits for it, in place of any asked before. */
  async ask(email: string): Promise<WaitingEmail | null> {
    return this.said(
      this.http.post<{ pending: WaitingEmail | null }>('/api/auth/account/email-change', { email }),
    );
  }

  async confirm(code: string): Promise<void> {
    await this.sent(this.http.post<void>('/api/auth/account/email-change/confirm', { code }));
  }

  /** Nothing waits any more: the code already mailed changes nothing. */
  async takeBack(): Promise<void> {
    await this.sent(this.http.delete<void>('/api/auth/account/email-change'));
  }

  private async said(request: ReturnType<HttpClient['get']>): Promise<WaitingEmail | null> {
    return ((await this.sent(request)) as { pending: WaitingEmail | null }).pending;
  }

  private async sent(request: ReturnType<HttpClient['get']>): Promise<unknown> {
    try {
      return await firstValueFrom(request);
    } catch (error) {
      throw refusalOf(error);
    }
  }
}

function refusalOf(error: unknown): AccountEmailRefused {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return refusedFor(error, new AccountEmailRefused(failureOf(error)));
  }
  // An act refused answers its code, a value refused its reason.
  const said =
    (error.error as { error?: string } | null)?.error ?? refusalsIn(error.error)[0]?.reason;
  const known = KNOWN.find((code) => code === said);
  return refusedFor(error, new AccountEmailRefused(known ?? unnamedRefusal(error)));
}
