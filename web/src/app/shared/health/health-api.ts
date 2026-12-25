// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { catchError, map, Observable, of } from 'rxjs';
import type { Health } from '../../api/types.gen';

export type ApiStatus = 'ok' | 'degraded' | 'unreachable';

/** An address the installation's passkeys work at: the host WebAuthn binds them to there, and the address to open. */
export type PasskeyPlace = Health['passkeys']['places'][number];

/** GET /api/health as the SPA reads it: three words, never an exception. */
@Injectable({ providedIn: 'root' })
export class HealthApi {
  private readonly http = inject(HttpClient);

  status(): Observable<ApiStatus> {
    return this.http.get<Health>('/api/health').pipe(
      map((body): ApiStatus => (body.status === 'ok' ? 'ok' : 'degraded')),
      catchError((error: HttpErrorResponse) =>
        of<ApiStatus>(
          (error.error as Partial<Health> | null)?.status === 'degraded'
            ? 'degraded'
            : 'unreachable',
        ),
      ),
    );
  }

  /**
   * Where passkeys work, as the API says it, a degraded API too, its own address first; none when nobody answered, or
   * when the release before did, which names one address alone: the page is newer than the API while an update goes on.
   */
  passkeys(): Observable<readonly PasskeyPlace[]> {
    return this.http.get<Health>('/api/health').pipe(
      map(placesOf),
      catchError((error: HttpErrorResponse) => of(placesOf(error.error))),
    );
  }
}

function placesOf(body: unknown): readonly PasskeyPlace[] {
  const passkeys = (body as { passkeys?: Partial<Health['passkeys']> } | null)?.passkeys;
  return passkeys?.places ?? [];
}
