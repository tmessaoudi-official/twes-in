// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { refusedFor } from '../shared/errors/said-already';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf, isUnreachable, unknownRefusal } from '../shared/errors/unknown-refusal-api';
import { refusalsIn } from '../shared/form/field-refusals';

/** Whether the company is open to support, and the windows an owner may open it for. */
export interface SupportAccessState {
  /** ISO moments, null while support may not read the company. */
  readonly startsAt: string | null;
  readonly endsAt: string | null;
  /** What the owner said is wrong when opening it, null when they said nothing or it is closed. */
  readonly reason: string | null;
  /** The one operator it is open to, null while it is open to every operator, or closed. */
  readonly operator: SupportOperator | null;
  /** True when it named an operator whose account was deleted since: it is then open to no one. */
  readonly operatorGone: boolean;
  /** The operators the owner may name: exactly those a grant would let in. */
  readonly operators: readonly SupportOperator[];
  /** The windows offered, in hours. */
  readonly hours: readonly number[];
  /** The window checked first, the operator's (`app.support.default_window_hours`). */
  readonly defaultHours: number;
  /** The longest reason the API keeps, in characters. */
  readonly reasonMax: number;
}

/** A platform operator, by the name the activity log already shows the owner. */
export interface SupportOperator {
  readonly id: string;
  readonly name: string;
}

/** Why the API refused, as the page translates it. */
export type SupportAccessError =
  | 'network'
  | 'not_found'
  | 'owner_only'
  | 'support_window'
  | 'support_reason'
  | 'support_operator'
  | 'step_up_required';

export class SupportAccessRefused extends Error {
  constructor(readonly code: SupportAccessError | UnknownRefusal) {
    super(codeText(code));
  }
}

/**
 * The HTTP edge of « Accès du support ». Its endpoints are a plain controller, outside the OpenAPI document, so the
 * shapes are declared here.
 */
@Injectable({ providedIn: 'root' })
export class SupportAccessApi {
  private readonly http = inject(HttpClient);

  async read(companyId: string): Promise<SupportAccessState> {
    return this.call(() => this.http.get<SupportAccessState>(path(companyId)));
  }

  /**
   * Opens the company to support from now for that many hours, saying what is wrong if the owner wrote it, to the one
   * operator named or to every operator (null); a window still open is replaced.
   */
  async grant(
    companyId: string,
    hours: number,
    reason: string | null,
    operator: string | null,
  ): Promise<SupportAccessState> {
    return this.call(() =>
      this.http.post<SupportAccessState>(path(companyId), { hours, reason, operator }),
    );
  }

  async end(companyId: string): Promise<void> {
    await this.call(() => this.http.delete(path(companyId)));
  }

  private async call<T>(request: () => ReturnType<HttpClient['get']>): Promise<T> {
    try {
      return (await firstValueFrom(request())) as T;
    } catch (error) {
      throw refusal(error);
    }
  }
}

const path = (companyId: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}/support-access`;

function refusal(error: unknown): SupportAccessRefused {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return refusedFor(error, new SupportAccessRefused(failureOf(error)));
  }
  if (error.status === 404) return refusedFor(error, new SupportAccessRefused('not_found'));
  const body: unknown = error.error;
  // The act refused is an `{error}`; the length or what is wrong refused, a violation on its field.
  const code =
    (typeof body === 'object' && body !== null
      ? (body as Record<string, unknown>)['error']
      : null) ?? refusalsIn(body)[0]?.reason;
  return refusedFor(
    error,
    new SupportAccessRefused(
      code === 'owner_only' ||
        code === 'support_window' ||
        code === 'support_reason' ||
        code === 'support_operator' ||
        code === 'step_up_required'
        ? code
        : unknownRefusal(error),
    ),
  );
}
