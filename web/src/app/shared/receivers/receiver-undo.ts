// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { Feedback } from '../feedback/feedback';
import type { FormAnswer } from '../feedback/request-state';
import { type KeepsError, saidOfTheOneLeft } from '../feedback/undone-elsewhere';
import type { FieldRefusal } from '../form/field-refusals';
import { RefusalFigures } from '../form/refusal-figures';
import { refusedError } from '../form/refusal-words';
import type { Receiver, ReceiverChoice } from './receiver';

/** « Reçu par » put right on one document: how it is said, and how « Annuler » puts it back on that same document. */
export interface ReceiverCorrected<T> {
  /** The sentence the correction is said in, as a text key. */
  readonly said: string;
  /** Who was named before the correction, and who it named. */
  readonly before: Receiver | null;
  readonly now: Receiver | null;
  /** Names someone on that document, whichever one is open by then. */
  readonly correct: (receivedBy: ReceiverChoice | null) => Promise<FormAnswer<T>>;
  /** Who the document the API kept names. */
  readonly receiverOf: (kept: T) => Receiver | null;
  /** What the screen does of the document put back. */
  readonly kept?: (kept: T) => void;
  /** The facade keeping the last failure, and the prefix its codes are worded under. */
  readonly facade: KeepsError;
  readonly errors: string;
}

/**
 * A « Reçu par » correction said once put right, « Annuler » naming again whoever was named before: the same contact,
 * the same name typed, or nobody; undone, it is said and offered in turn. The toast outlives its page, so all it stands
 * on is the document corrected and what the API answered of it: read off the screen, a second « Annuler » named the
 * person of the document opened since. It has no form to hold a refusal either, the contact named before gone, or
 * « Reçu par » switched off or made required since: every failure is a toast, so nobody takes the name for put back.
 */
@Injectable({ providedIn: 'root' })
export class ReceiverCorrections {
  private readonly feedback = inject(Feedback);
  private readonly translate = inject(TranslateService);
  private readonly figures = inject(RefusalFigures);

  say<T>(corrected: ReceiverCorrected<T>): void {
    this.feedback.effect(corrected.said, {}, 'corrigeable', {
      key: 'receivers.undo',
      run: () => void this.undo(corrected),
    });
  }

  private async undo<T>(corrected: ReceiverCorrected<T>): Promise<void> {
    const answer = await corrected.correct(receiverAgain(corrected.before));
    if (answer === null) {
      saidOfTheOneLeft(this.feedback, corrected.errors, corrected.facade);
    } else if ('refused' in answer) {
      this.sayRefused(answer.refused);
    } else {
      corrected.kept?.(answer.kept);
      this.say({
        ...corrected,
        before: corrected.now,
        now: corrected.receiverOf(answer.kept),
      });
    }
  }

  /** What the API refused it for, in the refusal's own words. */
  private sayRefused(refusals: readonly FieldRefusal[]): void {
    const [first] = refusals;
    const why =
      first === undefined ? null : refusedError(this.translate, first, first.params, this.figures);
    this.feedback.failure('receivers.undo_refused', {
      why: why === null ? '' : this.translate.instant(why.key, why.params),
    });
  }
}

/** Whoever a document named, chosen again: the same contact, or the name as it was typed, added to nothing. */
function receiverAgain(receiver: Receiver | null): ReceiverChoice | null {
  if (receiver === null) return null;
  return receiver.contactId !== null
    ? { contactId: receiver.contactId, name: null, addToContacts: false }
    : { contactId: null, name: receiver.name, addToContacts: false };
}
