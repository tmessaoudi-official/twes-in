// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { EFFECT_TEXTS, type SaidEffect } from '../../shared/effects/effects';
import { Feedback } from '../../shared/feedback/feedback';
import { FormatFacade } from '../../shared/i18n/format-facade';
import { TextsParts } from '../../shared/i18n/texts-part';
import { CREDIT_GIVEN_BACK, KEPT_ON_CREDIT } from './credit-effects';

/** What each kind is said in: with its figure, and without it. */
const SAID: Readonly<Record<string, readonly [named: string, unnamed: string]>> = {
  [CREDIT_GIVEN_BACK]: ['effects.credit.given_back', 'effects.credit.given_back_unnamed'],
  [KEPT_ON_CREDIT]: ['effects.credit.kept', 'effects.credit.kept_unnamed'],
};

/**
 * Says what moved the customer's credit, after the page's own « Le paiement … est supprimé » or « encaissé »: the
 * balance is on a screen nobody is looking at. Past what a header carries the API folds the kind, which is said
 * without its figure, as several of one kind are.
 */
@Injectable({ providedIn: 'root' })
export class CreditEffectsSaid {
  private readonly feedback = inject(Feedback);
  private readonly format = inject(FormatFacade);
  private readonly texts = inject(TextsParts);

  async said(effects: readonly SaidEffect[]): Promise<void> {
    await this.texts.open(EFFECT_TEXTS);
    for (const [kind, [named, unnamed]] of Object.entries(SAID)) {
      const these = effects.filter((effect) => effect.kind === kind);
      if (these.length === 0) continue;
      const amount = these.length === 1 ? these[0]?.params['amount'] : undefined;
      if (typeof amount === 'string') {
        this.feedback.success(named, { amount: this.format.amount(amount, null) });
      } else {
        this.feedback.success(unnamed, {});
      }
    }
  }
}
