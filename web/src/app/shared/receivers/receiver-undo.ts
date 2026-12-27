// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { Corrections } from '../feedback/corrections';
import type { FormAnswer } from '../feedback/request-state';
import type { KeepsError } from '../feedback/undone-elsewhere';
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
 * the same name typed, or nobody. It is refused when the contact named before is gone, or « Reçu par » was switched off
 * or made required since.
 */
@Injectable({ providedIn: 'root' })
export class ReceiverCorrections {
  private readonly corrections = inject(Corrections);

  say<T>({ correct, receiverOf, ...corrected }: ReceiverCorrected<T>): void {
    this.corrections.say<T, Receiver | null>({
      ...corrected,
      correct: (receiver) => correct(receiverAgain(receiver)),
      valueOf: receiverOf,
      undoRefused: 'receivers.undo_refused',
    });
  }
}

/** Whoever a document named, chosen again: the same contact, or the name as it was typed, added to nothing. */
export function receiverAgain(receiver: Receiver | null): ReceiverChoice | null {
  if (receiver === null) return null;
  return receiver.contactId !== null
    ? { contactId: receiver.contactId, name: null, addToContacts: false }
    : { contactId: null, name: receiver.name, addToContacts: false };
}
