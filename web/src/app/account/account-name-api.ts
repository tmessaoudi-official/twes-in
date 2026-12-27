// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { refusedFor } from '../shared/errors/said-already';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { refusalsIn } from '../shared/form/field-refusals';

export type AccountNameError = 'value_required' | 'too_long' | 'network' | 'invalid';

/** Why the name was kept as it was. */
export class AccountNameRefused extends Error {
  constructor(readonly code: AccountNameError | UnknownRefusal) {
    super(codeText(code));
  }
}

/** The HTTP edge of « Votre nom »: the only code that knows the endpoint. */
@Injectable({ providedIn: 'root' })
export class AccountNameApi {
  private readonly http = inject(HttpClient);

  async save(displayName: string): Promise<void> {
    try {
      await firstValueFrom(this.http.put<void>('/api/auth/account/name', { displayName }));
    } catch (error) {
      throw refusalOf(error);
    }
  }
}

function refusalOf(error: unknown): AccountNameRefused {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return refusedFor(error, new AccountNameRefused(failureOf(error)));
  }
  const reason = refusalsIn(error.error)[0]?.reason;
  const known = reason === 'value_required' || reason === 'too_long' ? reason : null;
  return refusedFor(error, new AccountNameRefused(known ?? unnamedRefusal(error)));
}
