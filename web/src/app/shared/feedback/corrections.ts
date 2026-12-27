// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import type { FieldRefusal } from '../form/field-refusals';
import { RefusalFigures } from '../form/refusal-figures';
import { refusedError } from '../form/refusal-words';
import { Feedback } from './feedback';
import type { FormAnswer } from './request-state';
import { type KeepsError, saidOfTheOneLeft } from './undone-elsewhere';

/** One value put right on a record already in the books: how it is said, and how « Annuler » puts it back there. */
export interface Correction<T, V> {
  /**
   * The sentence the correction is said in, as a text key: one for both ways, or the one of the value it now holds and
   * the one it held just before, which « Annuler » turns round.
   */
  readonly said: string | ((now: V, before: V) => string);
  /** What the record named before the correction, and what it names now. */
  readonly before: V;
  readonly now: V;
  /** Writes a value on that record, whichever one is open by then. */
  readonly correct: (value: V) => Promise<FormAnswer<T>>;
  /** The value the record the API kept holds. */
  readonly valueOf: (kept: T) => V;
  /** What the screen does of the record put back. */
  readonly kept?: (kept: T) => void;
  /** The toast of a refused « Annuler », as a text key taking `why`. */
  readonly undoRefused: string;
  /** The facade keeping the last failure, and the prefix its codes are worded under. */
  readonly facade: KeepsError;
  readonly errors: string;
}

/**
 * A correction said once made, « Annuler » writing back the value held before; undone, it is said and offered in turn.
 * The toast outlives its page, so all it stands on is the record corrected and what the API answered of it: read off
 * the screen, a second « Annuler » wrote the value of the record opened since. It has no form to hold a refusal either:
 * every failure is a toast, so nobody takes the value for put back.
 */
@Injectable({ providedIn: 'root' })
export class Corrections {
  private readonly feedback = inject(Feedback);
  private readonly translate = inject(TranslateService);
  private readonly figures = inject(RefusalFigures);

  say<T, V>(correction: Correction<T, V>): void {
    const { said, now, before } = correction;
    this.feedback.effect(typeof said === 'string' ? said : said(now, before), {}, 'corrigeable', {
      key: 'receivers.undo',
      run: () => void this.undo(correction),
    });
  }

  private async undo<T, V>(correction: Correction<T, V>): Promise<void> {
    const answer = await correction.correct(correction.before);
    if (answer === null) {
      saidOfTheOneLeft(this.feedback, correction.errors, correction.facade);
    } else if ('refused' in answer) {
      this.sayRefused(correction.undoRefused, answer.refused);
    } else {
      correction.kept?.(answer.kept);
      this.say({
        ...correction,
        before: correction.now,
        now: correction.valueOf(answer.kept),
      });
    }
  }

  /** What the API refused it for, in the refusal's own words. */
  private sayRefused(key: string, refusals: readonly FieldRefusal[]): void {
    const [first] = refusals;
    const why =
      first === undefined ? null : refusedError(this.translate, first, first.params, this.figures);
    this.feedback.failure(key, {
      why: why === null ? '' : this.translate.instant(why.key, why.params),
    });
  }
}
