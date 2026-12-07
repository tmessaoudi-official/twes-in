// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { type PasswordResetError, resetErrorOf } from './password-reset-types';
import { refusedFor } from '../shared/errors/said-already';
import { refusalsIn } from '../shared/form/field-refusals';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/** Thrown when the API refuses; carries the code the page translates. */
export class PasswordResetRefused extends Error {
  constructor(readonly code: PasswordResetError | UnknownRefusal) {
    super(codeText(code));
  }
}

/** The HTTP edge of forgot password: the only code here that knows its endpoints. */
@Injectable({ providedIn: 'root' })
export class PasswordResetApi {
  private readonly http = inject(HttpClient);

  /** Asks for a mailed link. The API answers alike whether or not the address has an account. */
  async forgot(email: string, locale: string): Promise<void> {
    await this.send(this.http.post<void>('/api/auth/password/forgot', { email, locale }));
  }

  /** Chooses the new password the link allows; the link is spent by it. */
  async reset(token: string, newPassword: string): Promise<void> {
    await this.send(this.http.post<void>('/api/auth/password/reset', { token, newPassword }));
  }

  private async send(request: ReturnType<HttpClient['post']>): Promise<void> {
    try {
      await firstValueFrom(request);
    } catch (error) {
      if (error instanceof HttpErrorResponse && !isUnreachable(error)) {
        // A refused act answers its code; a value sent refused (the address, the new password), its reason.
        const body = error.error as { error?: string } | null;
        const code = body?.error ?? refusalsIn(body)[0]?.reason ?? undefined;
        throw refusedFor(
          error,
          new PasswordResetRefused(resetErrorOf(code) ?? unnamedRefusal(error, 'refused')),
        );
      }
      throw refusedFor(error, new PasswordResetRefused(failureOf(error)));
    }
  }
}
