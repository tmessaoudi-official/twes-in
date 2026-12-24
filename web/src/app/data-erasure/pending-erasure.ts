// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { sessionLeft } from '../shared/errors/said-already';
import { LiveChanges } from '../shared/realtime/live-changes';
import { sessionSignal } from '../shared/session/session-data';
import { DataErasureApi, ErasureRefused, type Erasure } from './data-erasure-api';
import { LatestRequest } from '../shared/feedback/request-state';

/**
 * The company's erasure that may still be undone: what the banner « Annuler l'effacement » offers on every page, and
 * what « Effacer » waits for. Only an owner reads it; the API refuses anybody else.
 */
@Injectable({ providedIn: 'root' })
export class PendingErasure {
  private readonly api = inject(DataErasureApi);
  private readonly live = inject(LiveChanges);
  private readonly erasureSignal = sessionSignal<Erasure | null>(null);
  readonly erasure = this.erasureSignal.asReadonly();
  /** What is written or read elsewhere overtakes a read on its way, which would bring back an erasure undone. */
  private readonly reads = new LatestRequest();

  /**
   * Reads it again. A banner that could not be read keeps what it showed, the network lost or an answer this screen
   * has no words for: the network coming back, or the next change, reads it again.
   */
  async load(companyId: string): Promise<void> {
    try {
      await this.reads.take(
        () => this.api.pending(companyId),
        (erasure) => this.erasureSignal.set(erasure),
      );
    } catch (error) {
      if (sessionLeft(error)) return;
      if (
        !(error instanceof ErasureRefused) ||
        (error.code !== 'network' && typeof error.code === 'string')
      ) {
        this.erasureSignal.set(null);
      }
    }
  }

  /** What another read of it answered, such as the page's counts. */
  shown(erasure: Erasure | null): void {
    this.reads.next();
    this.erasureSignal.set(erasure);
  }

  /** An erasure this tab just made, shown at once; the API's answer told this tab's screens what went. */
  erased(erasure: Erasure): void {
    this.reads.next();
    this.erasureSignal.set(erasure);
  }

  /** @throws ErasureRefused when it can no longer be undone, or something made since stands in its way */
  async undo(companyId: string): Promise<Erasure | null> {
    const erasure = this.erasureSignal();
    if (erasure === null) return null;
    try {
      const undone = await this.api.undo(companyId, erasure.id);
      this.reads.next();
      this.erasureSignal.set(null);
      return undone;
      // session-left: only the API's own codes take the banner down, which a dropped answer never carries.
    } catch (error) {
      if (error instanceof ErasureRefused && error.code === 'erasure_undone') {
        // Undone already, by an earlier sending whose answer was lost or by another owner: what was asked is so, and no
        // answer named to this tab what came back.
        this.reads.next();
        this.erasureSignal.set(null);
        this.live.readAgain();
        return erasure;
      }
      if (error instanceof ErasureRefused && error.code === 'erasure_final') {
        this.erasureSignal.set(null);
      }
      throw error;
    }
  }
}
