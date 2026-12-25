// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpContext, HttpErrorResponse, HttpHeaders } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom, type Observable } from 'rxjs';
import type {
  RealtimeToken,
  ScanPairingClaimed,
  ScanPairingEcho,
  ScanPairingOpened,
  ScanPairingRefusal,
} from '../../../api/types.gen';
import { CSRF_HEADER, csrfToken } from '../../session/csrf-token';
import { SILENT } from '../../feedback/activity-interceptor';
import { refusedFor } from '../../errors/said-already';
import { codeText, type UnknownRefusal } from '../../errors/unknown-refusal';
import { isUnreachable, reportedFault, unknownRefusal } from '../../errors/unknown-refusal-api';

export type PairingEcho = ScanPairingEcho;
export type { ScanPairingOpened };

/**
 * Why the API turned a pairing request away, or `network` when it could not be asked. `too_fast`: the API asks for
 * fewer sends a minute, which ends nothing: what it held back is sent again. An answer of the API's that is none of
 * these, a server error, is named by its code (`UnknownRefusal`).
 */
export type PairingRefusal = ScanPairingRefusal['error'] | 'too_fast' | 'network' | UnknownRefusal;

const PAIRING_REFUSALS: readonly ScanPairingRefusal['error'][] = [
  'unknown',
  'claimed',
  'expired',
  'ended',
  'invalid',
];

export class PairingRefused extends Error {
  constructor(readonly reason: PairingRefusal) {
    super(`pairing refused: ${codeText(reason)}`);
  }
}

/** Heartbeats, echoes and a phone's scans are nothing the person waits on: the activity bar leaves them out. */
const BACKGROUND = () => new HttpContext().set(SILENT, true);

/** The header a paired phone presents its key in; it has no session. */
const KEY_HEADER = 'X-Pairing-Key';

/**
 * The phone pairing's API: the computer tab's side, signed in under a company, and the phone's, with its key and no session. Heartbeats and echoes run in the background: they are not
 * something the person did, so the activity bar does not show them.
 */
@Injectable({ providedIn: 'root' })
export class PairingApi {
  private readonly http = inject(HttpClient);

  open(companyId: string): Promise<ScanPairingOpened> {
    return this.call(this.http.post<ScanPairingOpened>(pairings(companyId), null));
  }

  renew(companyId: string, id: string): Promise<void> {
    return this.call(
      this.http.post<void>(`${pairings(companyId)}/${id}/heartbeat`, null, {
        context: BACKGROUND(),
      }),
    );
  }

  end(companyId: string, id: string): Promise<void> {
    return this.call(
      this.http.delete<void>(`${pairings(companyId)}/${id}`, { context: BACKGROUND() }),
    );
  }

  /**
   * The same end, sent as the tab closes: a request the page started normally is cancelled with the page, a keepalive
   * one is let finish. Nothing is awaited and a failure is nothing to tell: the pairing lapses by itself in 90 seconds.
   */
  endOnLeave(companyId: string, id: string): void {
    void fetch(`${pairings(companyId)}/${id}`, {
      method: 'DELETE',
      keepalive: true,
      credentials: 'same-origin',
      headers: { [CSRF_HEADER]: csrfToken() },
    }).catch(() => {
      // failure-kept: the tab is closing: nobody is left to tell, and the pairing lapses without its heartbeat.
    });
  }

  echo(companyId: string, id: string, echo: ScanPairingEcho): Promise<void> {
    return this.call(
      this.http.post<void>(`${pairings(companyId)}/${id}/echo`, echo, { context: BACKGROUND() }),
    );
  }

  claim(link: string): Promise<ScanPairingClaimed> {
    return this.call(this.http.post<ScanPairingClaimed>('/api/scan-pairings/claim', { link }));
  }

  scan(id: string, key: string, code: string, scan: string): Promise<void> {
    return this.call(
      this.http.post<void>(`/api/scan-pairings/${id}/scans`, { code, scan }, phone(key)),
    );
  }

  choose(id: string, key: string, echo: string, choice: string): Promise<void> {
    return this.call(
      this.http.post<void>(`/api/scan-pairings/${id}/choices`, { echo, choice }, phone(key)),
    );
  }

  /** A photo the phone took, beside the id of its own the tab's echo will answer. */
  photo(id: string, key: string, scan: string, photo: Blob): Promise<void> {
    const body = new FormData();
    body.append('file', photo, 'photo.jpg');
    body.append('scan', scan);
    return this.call(this.http.post<void>(`/api/scan-pairings/${id}/photos`, body, phone(key)));
  }

  /** The photo the phone took: handed over once, then once more should its answer have been lost. */
  takePhoto(companyId: string, id: string, photoId: string): Promise<Blob> {
    return this.call(
      this.http.post(
        `${pairings(companyId)}/${id}/photos/${encodeURIComponent(photoId)}/take`,
        null,
        {
          responseType: 'blob',
          context: BACKGROUND(),
        },
      ),
    );
  }

  async realtimeToken(id: string, key: string): Promise<string> {
    const token = await this.call(
      this.http.post<RealtimeToken>(`/api/scan-pairings/${id}/realtime-token`, null, phone(key)),
    );
    return token.token;
  }

  private async call<T>(request: Observable<T>): Promise<T> {
    try {
      return await firstValueFrom(request);
    } catch (error) {
      throw refusedFor(error, new PairingRefused(refusalOf(error)));
    }
  }
}

function pairings(companyId: string): string {
  return `/api/companies/${encodeURIComponent(companyId)}/scan-pairings`;
}

function phone(key: string) {
  return { headers: new HttpHeaders({ [KEY_HEADER]: key }), context: BACKGROUND() };
}

function refusalOf(error: unknown): PairingRefusal {
  // A lost network (no answer, or a gateway answering for an API restarting), which the phone keeps its send through,
  // never a refusal, which would end the pairing.
  // network-kept: the phone keeps its send through anything but a refusal; a fault of the page is reported all the same.
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    reportedFault(error);
    return 'network';
  }
  if (error.status === 429) return 'too_fast';
  const reason: unknown = (error.error as Partial<ScanPairingRefusal> | null)?.error;
  const known = PAIRING_REFUSALS.find((each) => each === reason);
  if (known !== undefined) return known;
  // A code this page has no words for is named as the API wrote it.
  if (typeof reason === 'string' && reason !== '') return { unknown: reason };
  // A server error is the API's answer, named by its code rather than read as a request it found invalid.
  if (error.status >= 500) return unknownRefusal(error);
  return error.status === 404 ? 'unknown' : 'invalid';
}
