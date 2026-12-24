// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest } from '../shared/feedback/request-state';
import { inject, Injectable } from '@angular/core';
import { sessionLeft } from '../shared/errors/said-already';
import { sessionSignal } from '../shared/session/session-data';
import { DocumentDesignApi, PreviewRefused } from './document-design-api';
import type { DocumentDesign, PreviewState } from './document-design-types';

/**
 * The preview of a design while it is chosen: the latest picture asked for, and what became of it. The picture of a
 * design asked for earlier never replaces one asked for later, however the answers arrive.
 */
@Injectable({ providedIn: 'root' })
export class DocumentDesignFacade {
  private readonly api = inject(DocumentDesignApi);
  private readonly pictureSignal = sessionSignal<string | null>(null);
  private readonly stateSignal = sessionSignal<PreviewState>('loading');
  private readonly logoRatioSignal = sessionSignal<number | null>(null);
  private readonly pictures = new LatestRequest();
  private readonly logos = new LatestRequest();

  /** The last picture shown, kept while the next one is on its way. */
  readonly picture = this.pictureSignal.asReadonly();
  readonly state = this.stateSignal.asReadonly();
  /** The logo's width over its height, which a locked size follows; null without a logo. */
  readonly logoRatio = this.logoRatioSignal.asReadonly();

  async loadLogoRatio(companyId: string): Promise<void> {
    try {
      await this.logos.take(
        () => this.api.logoRatio(companyId),
        (ratio) => this.logoRatioSignal.set(ratio),
      );
    } catch {
      // failure-kept: the proportions last read stay, and with none read a size is typed freely.
    }
  }

  /** No picture, and why: what the page says when it has no design to ask for. Drops any answer still on its way. */
  without(why: Exclude<PreviewState, 'loading' | 'ready'>): void {
    this.pictures.next();
    this.pictureSignal.set(null);
    this.stateSignal.set(why);
  }

  async preview(companyId: string, design: DocumentDesign): Promise<void> {
    this.stateSignal.set('loading');
    try {
      await this.pictures.take(
        () => this.api.preview(companyId, design),
        (picture) => {
          this.pictureSignal.set(picture);
          this.stateSignal.set('ready');
        },
      );
    } catch (error) {
      // A refusal for a session that moved is not this one's: the company worked in now shows nothing of it.
      if (sessionLeft(error)) return;
      this.pictureSignal.set(null);
      // answer-order: `take` lets only the latest question's failure through.
      this.stateSignal.set(error instanceof PreviewRefused ? error.state : 'failed');
    }
  }
}
